<?php
require_once __DIR__ . '/../helpers/csrf_helper.php';
require_once __DIR__ . '/../helpers/guest_auth_helper.php';
require_once __DIR__ . '/../services/refund_service.php';

function sfbc_guest_review_state(mysqli $conn, array $guest): array
{
    $stmt = $conn->prepare('SELECT * FROM bookings WHERE id = ?');
    $stmt->bind_param('i', $guest['id']);
    $stmt->execute();
    $booking = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$booking || !sf_refund_guest_matches($booking, $guest)) {
        clear_guest_booking();
        return ['verify' => true];
    }
    $summary = sf_refund_get_booking_portal_summary($conn, $booking);
    $refund_breakdown = $summary['breakdown'];
    $caps = sf_refund_schema_capabilities($conn);
    $review = sf_refund_guest_review($booking, $refund_breakdown, sf_refund_method_settings($conn), $caps);
    $tracking = $summary['latest_request'] !== null;
    if ($summary['active_request']) {
        $review['allowed'] = false;
    }
    $review_id = bin2hex(random_bytes(24));
    $_SESSION['refund_review'] = ['id' => $review_id, 'fingerprint' => $review['fingerprint']];
    return compact('booking', 'refund_breakdown', 'review', 'review_id', 'tracking') + [
        'active' => (bool)$summary['active_request'],
        'originalRefundAvailable' => $review['methods']['original_source'],
        'manualRefundAvailable' => $review['methods']['manual_gcash'],
        'manualGcashAllowed' => $refund_breakdown['manual_gcash_allowed'],
        'refund_preference_ready' => $caps['preferred_method_col'],
        'hasAvailableRefundMethod' => in_array(true, $review['methods'], true),
    ];
}

function sfbc_handle_refund_request_page(mysqli $conn): array
{
    $guest = get_guest_booking()['booking'] ?? null;
    if (!$guest) {
        return ['verify' => true];
    }
    if (isset($_GET['token']) && !hash_equals((string)($guest['cancellation_token'] ?? ''), (string)$_GET['token'])) {
        return ['error_message' => 'This link does not match your verified booking. Sign out in Manage Booking and verify the correct reservation.',
            'success_message' => '', 'booking' => null];
    }
    $defaults = ['error_message' => '', 'success_message' => '', 'reason' => ''];
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return sfbc_guest_review_state($conn, $guest) + $defaults;
    }

    $saved = $_SESSION['refund_review'] ?? null;
    $reason = trim((string)($_POST['reason'] ?? ''));
    $method = $_POST['preferred_refund_method'] ?? 'original_source';
    if (!verify_csrf_token() || !$saved || !hash_equals($saved['id'], (string)($_POST['review_id'] ?? ''))) {
        $error_message = 'This review expired. Please check the details and confirm again.';
    } elseif ($reason === '' || mb_strlen($reason) > 255) {
        $error_message = 'Please enter a reason of up to 255 characters.';
    } elseif (!in_array($method, ['manual_gcash', 'original_source'], true)) {
        $error_message = 'Please choose an available refund method.';
    } else {
        unset($_SESSION['refund_review']);
        try {
            $created = sf_refund_submit_request($conn, (int)$guest['id'], $reason, $method, 'guest',
                $guest['guest_name'], $saved['id'], null, ['guest' => $guest, 'fingerprint' => $saved['fingerprint']]);
        } catch (DomainException $e) {
            $error_message = $e->getMessage();
        } catch (Throwable $e) {
            error_log('Guest review failed: ' . $e->getMessage());
            $error_message = 'We could not confirm this request. Check the current booking details before trying again.';
        }
        if (isset($created)) {
            $booking = $created['booking'];
            $submitted_ref = sprintf('REF-%03d', $booking['id']);
            $tracking = !empty($created['refund_request_id']);
            $success_message = !empty($created['cancelled']) ? 'Your room has been cancelled. ' : '';
            if ($tracking) {
                $success_message .= 'Staff will review your refund request before any payout.';
            }
            // Delivery failures cannot turn a committed submission into a failed one.
            if (empty($created['idempotent_replay'])) {
                try {
                    if (!empty($created['cancelled'])) {
                        sendBookingCancellationEmail($booking['guest_email'], $booking['guest_name'], $submitted_ref,
                            $booking['accommodation_name'], $booking['check_in'], $booking['check_out'], $reason);
                    }
                    if ($tracking) {
                        sf_refund_send_notification_once($conn, $created['refund_request_id'], 'requested', $booking['guest_email'],
                            static fn() => sendRefundRequestConfirmationEmail($booking['guest_email'], $booking['guest_name'],
                                $submitted_ref, $created['net_refund'], $reason));
                    }
                } catch (Throwable $e) {
                    error_log('Guest confirmation delivery failed: ' . $e->getMessage());
                }
            }
            return compact('submitted_ref', 'success_message', 'tracking') + $defaults;
        }
    }
    return sfbc_guest_review_state($conn, $guest) + compact('error_message', 'reason') + $defaults;
}
