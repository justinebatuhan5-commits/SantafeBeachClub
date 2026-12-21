<?php
/**
 * Controller for frontend/refund_request_form.php
 */

require_once __DIR__ . '/../services/refund_service.php';

function sfbc_handle_refund_request_page(mysqli $conn): array
{
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start();
    }

    $success_message = '';
    $error_message = '';
    $submitted_ref = '';
    $submitted_email = '';
    $booking = null;
    $refund_breakdown = null;

    $schema_name = '';
    if ($schema_result = $conn->query('SELECT DATABASE()')) {
        $schema_row = $schema_result->fetch_row();
        $schema_name = is_array($schema_row) ? (string)($schema_row[0] ?? '') : '';
    }
    $refund_preference_ready = false;
    if ($schema_name !== '') {
        try {
            $preference_check = $conn->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=? AND table_name='refund_requests' AND column_name='preferred_refund_method'");
            if ($preference_check) {
                $preference_check->bind_param('s', $schema_name);
                $preference_check->execute();
                $pref_row = $preference_check->get_result()->fetch_row();
                $refund_preference_ready = ((int)($pref_row[0] ?? 0) >= 1);
                $preference_check->close();
            }
        } catch (\Throwable $e) {
            $refund_preference_ready = false;
        }
    }
    $refund_methods = sf_refund_method_settings($conn);

    // Get booking from token (same as cancel_booking.php)
    $token = trim($_REQUEST['token'] ?? '');

    if ($token) {
        $extraCols = sf_refund_column_exists($conn, 'bookings', 'cancellation_refund_percentage')
            ? ', cancelled_at, cancellation_policy_name, cancellation_deadline_at, cancellation_refund_percentage'
            : (sf_refund_column_exists($conn, 'bookings', 'cancelled_at') ? ', cancelled_at' : '');
        $stmt = $conn->prepare("
            SELECT id, guest_name, guest_email, accommodation_name,
                   check_in, check_out, status, cancellation_token{$extraCols}
            FROM bookings
            WHERE cancellation_token = ?
            LIMIT 1
        ");
        $stmt->bind_param("s", $token);
        $stmt->execute();
        $booking = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($booking) {
            // Query all verified payments via single-table query (TiDB safe, no correlated subqueries).
            $pay_stmt = $conn->prepare("
                SELECT id AS payment_id, amount, payment_method
                FROM payments
                WHERE booking_id = ? AND status = 'verified'
                ORDER BY paid_at DESC, id DESC
            ");
            $booking_id = (int)$booking['id'];
            $pay_stmt->bind_param("i", $booking_id);
            $pay_stmt->execute();
            $pay_res = $pay_stmt->get_result();
            $verified_payments = [];
            while ($prow = $pay_res->fetch_assoc()) {
                $verified_payments[] = $prow;
            }
            $pay_stmt->close();

            $latest_payment = $verified_payments[0] ?? null;
            $total_verified_amount = 0.0;
            foreach ($verified_payments as $vp) {
                $total_verified_amount += (float)($vp['amount'] ?? 0);
            }

            $booking['payment_id'] = $latest_payment['payment_id'] ?? null;
            $booking['amount'] = !empty($verified_payments) ? round($total_verified_amount, 2) : null;
            $booking['payment_method'] = $latest_payment['payment_method'] ?? null;
            $booking['verified_payments'] = $verified_payments;

            // Compute full breakdown when real DB tables are present.
            if (!empty($verified_payments)) {
                $policy = sf_refund_evaluate_policy($booking);
                $pct = (int)($policy['refund_percentage'] ?? 0);
                $eligible = round(($total_verified_amount * $pct) / 100, 2);
                $refund_breakdown = [
                    'policy'          => $policy,
                    'total_paid'      => round($total_verified_amount, 2),
                    'eligible_refund' => $eligible,
                    'refund_fee'      => round(max(0.0, $total_verified_amount - $eligible), 2),
                    'payment_count'   => count($verified_payments),
                ];
            }
        }

        if (!$booking) {
            $error_message = 'Invalid or expired booking link. Please access this page using the link provided in your booking confirmation email.';
        } elseif ($booking['status'] === 'Checked In' || $booking['status'] === 'Checked Out') {
            $error_message = 'Cannot request a refund after check-in has commenced.';
        }
    }

    $requestPaymentMethod = (string)($booking['payment_method'] ?? '');
    $verifiedPaymentsList = $booking['verified_payments'] ?? [];
    $originalUsesPayMongo = stripos($requestPaymentMethod, 'PayMongo') !== false;
    $hasNonGcashPayMongo = ($originalUsesPayMongo && stripos($requestPaymentMethod, 'GCash') === false);
    foreach ($verifiedPaymentsList as $vp) {
        $pm = (string)($vp['payment_method'] ?? '');
        if (stripos($pm, 'PayMongo') !== false) {
            $originalUsesPayMongo = true;
            if (stripos($pm, 'GCash') === false) {
                $hasNonGcashPayMongo = true;
            }
        }
    }
    $originalRefundAvailable = !$originalUsesPayMongo || $refund_methods['paymongo'];
    $manualGcashAllowed = !$hasNonGcashPayMongo;
    $manualRefundAvailable = $refund_preference_ready && $refund_methods['manual_gcash'] && $manualGcashAllowed;
    $hasAvailableRefundMethod = $originalRefundAvailable || $manualRefundAvailable;

    // Handle refund request submission
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_refund_request']) && $booking && !$error_message) {
        $reason = trim($_POST['reason'] ?? '');
        $preferred_method = in_array(($_POST['preferred_refund_method'] ?? ''), ['original_source', 'manual_gcash'], true)
            ? $_POST['preferred_refund_method'] : 'original_source';
        $requested_by = (string)$booking['guest_name'];

        if (empty($reason)) {
            $error_message = 'Please provide a reason for your refund request.';
        } elseif ($preferred_method === 'original_source' && !$originalRefundAvailable) {
            $error_message = 'PayMongo refunds are temporarily unavailable. Please select an available refund method.';
        } elseif ($preferred_method === 'manual_gcash' && !$manualRefundAvailable) {
            $error_message = 'Manual GCash refunds are temporarily unavailable for this payment.';
        } elseif (!$hasAvailableRefundMethod) {
            $error_message = 'Refund requests are temporarily unavailable because all eligible refund methods are disabled.';
        } else {
            try {
                $created = sf_refund_submit_request(
                    $conn,
                    (int)$booking['id'],
                    $reason,
                    $preferred_method,
                    'guest',
                    $requested_by
                );

                // Send deduplicated confirmation email to guest
                if (!empty($booking['guest_email'])) {
                    sf_refund_send_notification_once(
                        $conn,
                        (int)$created['refund_request_id'],
                        'requested',
                        (string)$booking['guest_email'],
                        static fn() => sendRefundRequestConfirmationEmail(
                            (string)$booking['guest_email'],
                            (string)$booking['guest_name'],
                            'REF-' . str_pad((string)$booking['id'], 3, '0', STR_PAD_LEFT),
                            (float)$created['net_refund'],
                            $reason
                        )
                    );
                }

                $success_message = 'Your refund request has been submitted! Our management team will review it and notify you within 24 hours.';
                $submitted_ref   = 'REF-' . str_pad((string)$booking['id'], 3, '0', STR_PAD_LEFT);
                $submitted_email = (string)$booking['guest_email'];
                $booking = null; // clear form
            } catch (Throwable $e) {
                $error_message = 'An error occurred: ' . $e->getMessage();
            }
        }
    }

    return compact(
        'success_message',
        'error_message',
        'submitted_ref',
        'submitted_email',
        'booking',
        'refund_breakdown',
        'refund_preference_ready',
        'refund_methods',
        'token',
        'originalRefundAvailable',
        'manualGcashAllowed',
        'manualRefundAvailable',
        'hasAvailableRefundMethod'
    );
}
