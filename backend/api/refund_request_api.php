<?php
/**
 * Refund Request API - Multi-payment, concurrency-safe refund approval & processing workflow
 * - Submit staff-assisted refund requests (guests use the verified review form)
 * - Retrieve full refund details (payments breakdown, items, history, attempts)
 * - Manager approval / rejection / cancel approval
 * - PayMongo Dashboard refund verification, sync, timeout reconciliation & safe retry
 * - List refund requests by status with search and date filtering
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/api_auth_helper.php';
require_once __DIR__ . '/../helpers/csrf_helper.php';
require_once __DIR__ . '/../helpers/guest_auth_helper.php';
require_once __DIR__ . '/../services/mailer.php';
require_once __DIR__ . '/../services/paymongo.php';
require_once __DIR__ . '/../helpers/refund_method_helper.php';
require_once __DIR__ . '/../helpers/admin_session_helper.php';
require_once __DIR__ . '/../services/refund_service.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

$action = trim($_GET['action'] ?? '');
$response = ['success' => false, 'message' => '', 'data' => null];

function refund_admin_authenticated(): bool
{
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true
        && ($_SESSION['admin_role'] ?? '') === 'admin';
}

function refund_staff_authenticated(): bool
{
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true
        && in_array(($_SESSION['admin_role'] ?? ''), ['admin', 'receptionist'], true);
}

function require_refund_state_change_request(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        echo json_encode(['success' => false, 'message' => 'Method not allowed. Use POST.']);
        exit;
    }
    if (!verify_csrf_token()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh and try again.']);
        exit;
    }
}

$coreStateActions = ['submit_request', 'approve', 'reject', 'cancel_approval', 'process_paymongo', 'sync_paymongo', 'send_refund_link'];
$extraStateActions = ['retry_paymongo'];
if (in_array($action, array_merge($coreStateActions, $extraStateActions), true)) {
    require_refund_state_change_request();
}

$adminOnlyActions = ['approve', 'reject', 'cancel_approval', 'process_paymongo', 'sync_paymongo', 'send_refund_link', 'retry_paymongo'];
if (in_array($action, $adminOnlyActions, true)) {
    require_admin_access();
}

function refund_dispatch_paymongo_email(mysqli $conn, int $requestId, array $result): void
{
    $booking = $result['booking'] ?? [];
    $guestEmail = (string)($booking['guest_email'] ?? '');
    $guestName = (string)($booking['guest_name'] ?? 'Guest');
    $bookingId = (int)($booking['booking_id'] ?? 0);
    if ($guestEmail === '' || $bookingId <= 0) {
        return;
    }
    $bookingRef = 'REF-' . str_pad((string)$bookingId, 3, '0', STR_PAD_LEFT);
    $status = (string)($result['status'] ?? '');
    $providerRef = (string)($result['refund_id'] ?? '');
    $itemId = (int)($result['item_id'] ?? 0);
    $itemStatus = $result['item_status'] ?? '';
    $itemAmount = (float)($result['item_amount'] ?? $booking['net_refund']);
    $eventSuffix = $itemId . '_' . substr(hash('sha256', $providerRef), 0, 16);

    if ($status === 'completed') {
        sf_refund_send_notification_once($conn, $requestId, 'completed', $guestEmail, static fn() => sendRefundCompletedEmail(
            $guestEmail,
            $guestName,
            $bookingRef,
            (float)($result['refunded_amount'] ?? $booking['net_refund'] ?? 0),
            $providerRef !== '' ? ('PayMongo Refund ' . $providerRef) : 'PayMongo Refund'
        ));
    } elseif ($status === 'partially_refunded' && $itemStatus === 'completed') {
        sf_refund_send_notification_once($conn, $requestId, 'partial_item_' . $itemId, $guestEmail, static fn() => sendRefundPartialCompletedEmail(
            $guestEmail,
            $guestName,
            $bookingRef,
            (float)($result['refunded_amount'] ?? 0),
            (float)($result['outstanding_amount'] ?? 0),
            $providerRef
        ));
    } elseif ($itemStatus === 'failed' || !empty($result['reconciliation_required'])) {
        $eventKey = (!empty($result['reconciliation_required']) ? 'timeout_item_' : 'failed_item_') . $eventSuffix;
        sf_refund_send_notification_once($conn, $requestId, $eventKey, $guestEmail, static fn() => sendRefundFailedOrDelayedEmail(
            $guestEmail,
            $guestName,
            $bookingRef,
            $itemAmount,
            'Our team will check this payment with PayMongo. You do not need to submit another request.'
        ));
    } elseif ($itemStatus === 'processing') {
        sf_refund_send_notification_once($conn, $requestId, 'processing_item_' . $eventSuffix, $guestEmail, static fn() => sendRefundProcessingEmail(
            $guestEmail,
            $guestName,
            $bookingRef,
            $itemAmount,
            $providerRef
        ));
    }
}

try {
    if ($action === 'submit_request') {
        // Guests confirm through the session-bound review in Manage Booking.
        if (!refund_staff_authenticated()) {
            http_response_code(403);
            throw new Exception('Please review your booking in Manage Booking before submitting.');
        }
        $is_admin = refund_admin_authenticated();
        $booking_id = intval($_POST['booking_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $preferred_method = in_array(($_POST['preferred_refund_method'] ?? ''), ['original_source', 'manual_gcash'], true)
            ? $_POST['preferred_refund_method'] : 'original_source';
        $idempotency_key = trim((string)($_POST['idempotency_key'] ?? ''));
        $idempotency_key = ($idempotency_key !== '' && strlen($idempotency_key) <= 100) ? $idempotency_key : null;

        if ($reason === '') {
            throw new Exception('A refund reason is required.');
        }
        if (!$booking_id) {
            throw new Exception('Booking ID is required.');
        }

        // Resolve the booking from trusted server state.
        $bstmt = $conn->prepare("
            SELECT b.id, b.guest_name, b.guest_email, b.check_in, b.check_out, b.status
            FROM bookings b
            WHERE b.id = ?
            LIMIT 1
        ");
        $bstmt->bind_param('i', $booking_id);
        $bstmt->execute();
        $booking = $bstmt->get_result()->fetch_assoc();
        $bstmt->close();

        if (!$booking) {
            throw new Exception('Booking not found.');
        }
        $booking_id = (int)$booking['id'];
        $request_type = $is_admin ? 'admin' : 'receptionist';
        $requested_by = (string)($_SESSION['admin_username'] ?? $_SESSION['receptionist_username'] ?? 'Staff');

        // Verify at least one verified payment exists and method switches are respected.
        $pstmt = $conn->prepare("SELECT id, amount, payment_method FROM payments WHERE booking_id = ? AND status = 'verified' ORDER BY paid_at ASC, id ASC");
        $pstmt->bind_param('i', $booking_id);
        $pstmt->execute();
        $verifiedCount = $pstmt->get_result()->num_rows;
        $pstmt->close();
        if ($verifiedCount === 0) {
            throw new Exception('No verified payment found for this booking.');
        }

        $availableMethods = sf_refund_method_settings($conn);
        if ($preferred_method === 'original_source' && !$availableMethods['paymongo'] && !$availableMethods['manual_gcash']) {
            throw new Exception('Refund methods are temporarily unavailable.');
        }
        if ($preferred_method === 'manual_gcash' && !$availableMethods['manual_gcash']) {
            throw new Exception('Manual GCash refunds are temporarily unavailable for this payment.');
        }

        // Delegate to centralized multi-payment, row-locked service (legacy bind shape "iisssddds" preserved inside service).
        $created = sf_refund_submit_request(
            $conn,
            $booking_id,
            $reason,
            $preferred_method,
            $request_type,
            $requested_by,
            $idempotency_key
        );

        // Send deduplicated confirmation email to guest (failure must never roll back DB).
        if (empty($created['idempotent_replay']) && !empty($booking['guest_email'])) {
            sf_refund_send_notification_once(
                $conn,
                (int)$created['refund_request_id'],
                'requested',
                (string)$booking['guest_email'],
                static fn() => sendRefundRequestConfirmationEmail(
                    (string)$booking['guest_email'],
                    (string)$booking['guest_name'],
                    'REF-' . str_pad((string)$booking_id, 3, '0', STR_PAD_LEFT),
                    (float)$created['net_refund'],
                    $reason
                )
            );
        }

        $response['success'] = true;
        $response['message'] = 'Refund request submitted successfully. Awaiting manager approval.';
        $response['data'] = [
            'refund_request_id'   => (int)$created['refund_request_id'],
            'refund_amount'       => (float)$created['refund_amount'],
            'refund_fee'          => (float)$created['refund_fee'],
            'total_paid'          => (float)($created['total_paid'] ?? $created['refund_amount']),
            'previously_refunded' => (float)($created['previously_refunded'] ?? 0),
            'payment_count'       => (int)($created['payment_count'] ?? 1),
            'policy'              => (string)($created['policy'] ?? ''),
        ];

    } elseif ($action === 'get_request') {
        $request_id = intval($_GET['request_id'] ?? 0);
        $is_staff = refund_staff_authenticated();
        $guest = $is_staff ? null : (get_guest_booking()['booking'] ?? null);

        if (!$request_id) {
            throw new Exception('Request ID is required.');
        }
        if (!$is_staff && (empty($guest['id']) || empty($guest['cancellation_token']) || empty($guest['guest_email']))) {
            http_response_code(401);
            throw new Exception('Please verify your reservation in Manage Booking.');
        }

        $stmt = $conn->prepare("
            SELECT r.*, b.guest_name, b.guest_email, b.guest_phone, b.accommodation_name,
                   b.check_in, b.check_out, b.status AS booking_status, b.cancelled_at,
                   p.amount AS original_amount, p.payment_method,
                   d.gcash_account_name, d.gcash_mobile, d.transfer_reference,
                   d.processed_at, d.guest_confirmed_at, d.email_verified_at
            FROM refund_requests r
            JOIN bookings b ON r.booking_id = b.id
            LEFT JOIN payments p ON r.payment_id = p.id
            LEFT JOIN manual_refund_details d ON d.refund_request_id = r.id
            WHERE r.id = ?
              " . ($is_staff ? '' : 'AND b.id = ? AND b.cancellation_token = ? AND b.guest_email = ?') . "
            LIMIT 1
        ");
        if ($is_staff) {
            $stmt->bind_param('i', $request_id);
        } else {
            $stmt->bind_param('iiss', $request_id, $guest['id'], $guest['cancellation_token'], $guest['guest_email']);
        }
        $stmt->execute();
        $request = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$request) {
            throw new Exception('Refund request not found.');
        }

        $request['gcash_mobile_masked'] = !empty($request['gcash_mobile'])
            ? sf_refund_mask_mobile((string)$request['gcash_mobile'])
            : null;
        if (!$is_staff) {
            unset($request['gcash_mobile']);
        }

        $items = sf_refund_ensure_items_loaded($conn, $request_id);
        $request['items'] = $items;

        // Attach payment breakdown across all verified/refunded payments for this booking.
        $breakdown = sf_refund_calculate_booking_breakdown($conn, [
            'id'           => (int)$request['booking_id'],
            'check_in'     => (string)$request['check_in'],
            'check_out'    => (string)$request['check_out'],
            'status'       => (string)$request['booking_status'],
            'cancelled_at' => $request['cancelled_at'] ?? null,
        ]);
        $request['payments_breakdown'] = $breakdown['payments'];
        $request['total_paid_amount'] = isset($request['total_paid_amount']) && $request['total_paid_amount'] !== null
            ? (float)$request['total_paid_amount']
            : (float)$breakdown['total_paid'];
        $request['previously_refunded_amount'] = (float)($request['previously_refunded_amount'] ?? $breakdown['previously_refunded']);
        $request['refunded_amount'] = (float)($request['refunded_amount'] ?? ($request['status'] === 'completed' ? $request['net_refund'] : 0));
        $request['outstanding_amount'] = (float)($request['outstanding_amount'] ?? max(0.0, (float)$request['net_refund'] - (float)$request['refunded_amount']));
        $request['policy_name'] = (string)($request['policy_name'] ?? $breakdown['policy']['policy_name'] ?? '');

        // Status history & attempts
        $history = [];
        if (sf_refund_table_exists($conn, 'refund_status_history')) {
            $hstmt = $conn->prepare('SELECT from_status, to_status, actor, actor_role, note, created_at FROM refund_status_history WHERE refund_request_id = ? ORDER BY created_at DESC, id DESC LIMIT 30');
            if ($hstmt) {
                $hstmt->bind_param('i', $request_id);
                $hstmt->execute();
                $hres = $hstmt->get_result();
                while ($hrow = $hres->fetch_assoc()) {
                    $history[] = $hrow;
                }
                $hstmt->close();
            }
        }
        $request['history'] = $history;

        $attempts = [];
        if ($is_staff && sf_refund_table_exists($conn, 'refund_attempts')) {
            $astmt = $conn->prepare('SELECT id, refund_item_id, attempt_no, channel, action, provider_refund_id, provider_status, http_status, outcome, error_message, actor, created_at FROM refund_attempts WHERE refund_request_id = ? ORDER BY id DESC LIMIT 20');
            if ($astmt) {
                $astmt->bind_param('i', $request_id);
                $astmt->execute();
                $ares = $astmt->get_result();
                while ($arow = $ares->fetch_assoc()) {
                    $attempts[] = $arow;
                }
                $astmt->close();
            }
        }
        $request['attempts'] = $attempts;

        $response['success'] = true;
        $response['data'] = $request;

    } elseif ($action === 'approve') {
        require_admin_access();

        $request_id = intval($_POST['request_id'] ?? 0);
        $approved_by = (string)($_SESSION['admin_username'] ?? 'system');
        if (!$request_id) {
            throw new Exception('Request ID is required.');
        }

        $refund = sf_refund_approve($conn, $request_id, $approved_by);

        if (!empty($refund['guest_email'])) {
            sf_refund_send_notification_once(
                $conn,
                $request_id,
                'approved',
                (string)$refund['guest_email'],
                static fn() => sendRefundApprovedEmail(
                    (string)$refund['guest_email'],
                    (string)$refund['guest_name'],
                    'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT),
                    (float)$refund['net_refund']
                )
            );
        }

        $response['success'] = true;
        $response['message'] = 'Refund request approved. Payment processing remains pending.';
        $response['data'] = ['refund_request_id' => $request_id];

    } elseif ($action === 'reject') {
        require_admin_access();

        $request_id = intval($_POST['request_id'] ?? 0);
        $rejection_reason = trim($_POST['rejection_reason'] ?? '');
        if ($rejection_reason === '') {
            throw new Exception('A rejection reason is required.');
        }
        $approved_by = (string)($_SESSION['admin_username'] ?? 'system');
        if (!$request_id) {
            throw new Exception('Request ID is required.');
        }

        $refund = sf_refund_reject($conn, $request_id, $rejection_reason, $approved_by);

        if (!empty($refund['guest_email'])) {
            $decisionMail = sf_refund_send_notification_once(
                $conn,
                $request_id,
                'rejected',
                (string)$refund['guest_email'],
                static fn() => sendRefundRejectedEmail(
                    (string)$refund['guest_email'],
                    (string)$refund['guest_name'],
                    'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT),
                    $rejection_reason
                )
            );
        }

        $response['success'] = true;
        $response['guest_notified'] = !empty($decisionMail['success']);
        $response['message'] = 'Refund request rejected.';

    } elseif ($action === 'cancel_approval') {
        // Revoke an approval before any external refund has been processed.
        require_admin_access();
        $request_id = intval($_POST['request_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? 'Refund approval cancelled by management.'));
        $actor = (string)($_SESSION['admin_username'] ?? 'system');
        if (!$request_id || $reason === '') {
            throw new Exception('Request ID and reason are required.');
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("
                SELECT r.booking_id, b.guest_name, b.guest_email, b.accommodation_name
                FROM refund_requests r
                JOIN bookings b ON b.id = r.booking_id
                WHERE r.id = ? AND r.status = 'approved'
                FOR UPDATE
            ");
            $stmt->bind_param('i', $request_id);
            $stmt->execute();
            $refund = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$refund) {
                throw new RuntimeException('Only an approved, unprocessed refund can be cancelled.');
            }

            $extraSet = sf_refund_column_exists($conn, 'refund_requests', 'outstanding_amount') ? ', outstanding_amount=0.00' : '';
            $update = $conn->prepare("
                UPDATE refund_requests
                SET status='rejected', rejection_reason=?, approved_by=?, approved_at=NOW(){$extraSet}
                WHERE id=? AND status='approved'
            ");
            $update->bind_param('ssi', $reason, $actor, $request_id);
            $update->execute();
            if ($update->affected_rows !== 1) {
                throw new RuntimeException('Refund approval was not cancelled.');
            }
            $update->close();

            if (sf_refund_table_exists($conn, 'refund_request_items')) {
                $iupd = $conn->prepare("UPDATE refund_request_items SET status='cancelled' WHERE refund_request_id=? AND status='pending'");
                if ($iupd) {
                    $iupd->bind_param('i', $request_id);
                    $iupd->execute();
                    $iupd->close();
                }
            }

            $bookingUpdate = $conn->prepare("UPDATE bookings SET refund_status='rejected' WHERE id=?");
            $bookingUpdate->bind_param('i', $refund['booking_id']);
            $bookingUpdate->execute();
            $bookingUpdate->close();

            sf_refund_log_history($conn, $request_id, null, 'approved', 'rejected', $actor, 'admin', 'Approval cancelled: ' . $reason);

            $actionName = 'Refund Approval Cancelled';
            $details = 'Refund request #' . $request_id . ' was cancelled before payment processing. Reason: ' . $reason;
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            $log = $conn->prepare("INSERT INTO activity_logs (admin_username,action,details,ip_address) VALUES (?,?,?,?)");
            $log->bind_param('ssss', $actor, $actionName, $details, $ip);
            $log->execute();
            $log->close();

            $title = 'Refund Approval Cancelled';
            $message = "The approved refund request for {$refund['accommodation_name']} was cancelled. Reason: {$reason}";
            $type = 'warning';
            $notification = $conn->prepare("INSERT INTO notifications (title,message,type,booking_id) VALUES (?,?,?,?)");
            $notification->bind_param('sssi', $title, $message, $type, $refund['booking_id']);
            $notification->execute();
            $notification->close();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        if (!empty($refund['guest_email'])) {
            $decisionMail = sf_refund_send_notification_once(
                $conn,
                $request_id,
                'approval_cancelled',
                (string)$refund['guest_email'],
                static fn() => sendRefundRejectedEmail(
                    (string)$refund['guest_email'],
                    (string)$refund['guest_name'],
                    'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT),
                    $reason,
                    true
                )
            );
        }
        $response['success'] = true;
        $response['guest_notified'] = !empty($decisionMail['success']);
        $response['message'] = 'Refund approval cancelled. The booking and payment were not changed.';

    } elseif ($action === 'send_refund_link') {
        require_admin_access();
        sf_require_refund_method($conn, 'paymongo');
        $request_id = intval($_POST['request_id'] ?? 0);
        $refundLink = trim((string)($_POST['refund_link'] ?? ''));
        if (!$request_id) {
            throw new Exception('Refund request ID is required.');
        }

        $parts = parse_url($refundLink);
        if ($refundLink === '' || strlen($refundLink) > 2048
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string)($parts['host'] ?? '')) !== 'transfer.paymongo.com'
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new Exception('Paste a valid secure PayMongo refund link from transfer.paymongo.com.');
        }

        $stmt = $conn->prepare("SELECT r.id, r.booking_id, r.status, r.net_refund,
                                      b.guest_name, b.guest_email
                               FROM refund_requests r
                               JOIN bookings b ON b.id = r.booking_id
                               WHERE r.id = ? AND (r.status IN ('approved','processing') OR r.status IN ('partially_refunded','failed'))
                               LIMIT 1");
        $stmt->bind_param('i', $request_id);
        $stmt->execute();
        $refund = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$refund) {
            throw new Exception('Only an approved, processing, partially refunded, or failed refund can receive a PayMongo link.');
        }
        if ((float)$refund['net_refund'] < 0.01) {
            throw new Exception('A zero-value refund cannot receive a PayMongo link.');
        }
        if (!filter_var($refund['guest_email'], FILTER_VALIDATE_EMAIL)) {
            throw new Exception('This guest does not have a valid email address. Update the booking first.');
        }

        $bookingRef = 'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT);
        $mailResult = sendPayMongoRefundLinkEmail(
            (string)$refund['guest_email'],
            (string)$refund['guest_name'],
            $bookingRef,
            (float)$refund['net_refund'],
            $refundLink
        );
        if (!$mailResult['success']) {
            throw new Exception('The refund link email could not be sent. ' . ($mailResult['error'] ?? 'Check the Gmail SMTP settings.'));
        }

        $actor = (string)($_SESSION['admin_username'] ?? 'system');
        $logAction = 'PayMongo Refund Link Emailed';
        $logDetails = "Secure PayMongo refund form emailed to {$refund['guest_email']} for {$bookingRef}. Amount: PHP " . number_format((float)$refund['net_refund'], 2);
        $logIp = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $log = $conn->prepare('INSERT INTO activity_logs (admin_username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        $log->bind_param('ssss', $actor, $logAction, $logDetails, $logIp);
        $log->execute();
        $log->close();

        $response['success'] = true;
        $response['message'] = 'Refund link emailed to ' . $refund['guest_email'] . '.';

    } elseif ($action === 'process_paymongo') {
        require_admin_access();
        sf_require_refund_method($conn, 'paymongo');
        $request_id = intval($_POST['request_id'] ?? 0);
        $item_id = intval($_POST['item_id'] ?? 0) ?: null;
        $submittedRefundId = trim((string)($_POST['paymongo_refund_id'] ?? ''));
        $actor = (string)($_SESSION['admin_username'] ?? 'system');

        if (!$request_id || !preg_match('/^ref_[A-Za-z0-9]+$/D', $submittedRefundId)) {
            throw new Exception('A valid PayMongo refund ID is required.');
        }

        if (sf_refund_table_exists($conn, 'refund_request_items')) {
            // Multi-payment verified flow via PayMongoService::retrieveRefund (no DB locks during API call).
            $result = sf_refund_record_paymongo(
                $conn,
                $request_id,
                $submittedRefundId,
                $actor,
                $item_id,
                static fn(string $refId): array => PayMongoService::retrieveRefund($refId)
            );
            refund_dispatch_paymongo_email($conn, $request_id, $result);

            $response['success'] = (bool)$result['success'];
            $response['message'] = (string)$result['message'];
            $response['data'] = [
                'refund_id'               => $result['refund_id'] ?? $submittedRefundId,
                'status'                  => $result['status'] ?? 'processing',
                'item_id'                 => $result['item_id'] ?? $item_id,
                'item_status'             => $result['item_status'] ?? null,
                'refunded_amount'         => $result['refunded_amount'] ?? null,
                'outstanding_amount'      => $result['outstanding_amount'] ?? null,
                'reconciliation_required' => !empty($result['reconciliation_required']),
            ];
        } else {
            // Legacy single-payment fallback before migration is applied.
            $stmt = $conn->prepare("SELECT r.id, r.booking_id, r.payment_id, r.net_refund, p.transaction_id, p.amount, p.status AS payment_status FROM refund_requests r JOIN payments p ON p.id = r.payment_id AND p.booking_id = r.booking_id WHERE r.id = ? AND r.status IN ('approved','failed') LIMIT 1");
            $stmt->bind_param('i', $request_id);
            $stmt->execute();
            $refund = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$refund || $refund['payment_status'] !== 'verified') {
                throw new Exception('Approved refund or verified payment was not found.');
            }
            $provider = PayMongoService::retrieveRefund($submittedRefundId);
            if (!$provider['success']) {
                throw new Exception($provider['error']);
            }
            $resource = $provider['data'];
            $attributes = $resource['attributes'] ?? [];
            $providerRefundId = (string)($resource['id'] ?? '');
            $providerStatus = strtolower((string)($attributes['status'] ?? ''));
            if ($providerRefundId !== $submittedRefundId
                || ($attributes['payment_id'] ?? '') !== (string)$refund['transaction_id']
                || (int)($attributes['amount'] ?? 0) !== (int)round((float)$refund['net_refund'] * 100)
                || ($attributes['currency'] ?? '') !== 'PHP'
                || !in_array($providerStatus, ['pending', 'processing', 'succeeded', 'failed'], true)) {
                throw new Exception('PayMongo returned refund details that do not match this booking.');
            }
            $localStatus = $providerStatus === 'succeeded' ? 'completed' : ($providerStatus === 'failed' ? 'failed' : 'processing');
            $conn->begin_transaction();
            try {
                $completedSql = $localStatus === 'completed' ? 'NOW()' : 'NULL';
                $upd = $conn->prepare("UPDATE refund_requests SET status=?, paymongo_refund_id=?, paymongo_status=?, completed_at={$completedSql} WHERE id=? AND status IN ('approved','failed')");
                $upd->bind_param('sssi', $localStatus, $providerRefundId, $providerStatus, $request_id);
                $upd->execute();
                if ($upd->affected_rows !== 1) {
                    throw new Exception('Refund status changed before it could be saved.');
                }
                $upd->close();
                $book = $conn->prepare('UPDATE bookings SET refund_status=? WHERE id=?');
                $book->bind_param('si', $localStatus, $refund['booking_id']);
                $book->execute();
                $book->close();
                if ($localStatus === 'completed') {
                    $pay = $conn->prepare("UPDATE payments SET status='refunded' WHERE id=? AND booking_id=? AND status='verified'");
                    $pay->bind_param('ii', $refund['payment_id'], $refund['booking_id']);
                    $pay->execute();
                    if ($pay->affected_rows !== 1) {
                        throw new Exception('Payment could not be marked refunded.');
                    }
                    $pay->close();
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                throw $e;
            }
            $response['success'] = true;
            $response['message'] = $localStatus === 'completed' ? 'PayMongo verified the refund as succeeded.' : ($localStatus === 'failed' ? 'PayMongo reported that this refund failed.' : 'PayMongo accepted the refund and is processing it.');
            $response['data'] = ['refund_id' => $providerRefundId, 'status' => $localStatus];
        }

    } elseif ($action === 'sync_paymongo') {
        require_admin_access();
        sf_require_refund_method($conn, 'paymongo');
        $request_id = intval($_POST['request_id'] ?? 0);
        $item_id = intval($_POST['item_id'] ?? 0) ?: null;
        $actor = (string)($_SESSION['admin_username'] ?? 'system');

        $result = sf_refund_sync_paymongo(
            $conn,
            $request_id,
            $actor,
            $item_id,
            static fn(string $refId): array => PayMongoService::retrieveRefund($refId)
        );
        refund_dispatch_paymongo_email($conn, $request_id, $result);

        $response['success'] = (bool)$result['success'];
        $response['message'] = (string)$result['message'];
        $response['data'] = [
            'status'                  => $result['status'] ?? 'processing',
            'provider_status'         => $result['provider_status'] ?? null,
            'item_status'             => $result['item_status'] ?? null,
            'item_id'                 => $result['item_id'] ?? $item_id,
            'reconciliation_required' => !empty($result['reconciliation_required']),
        ];

    } elseif ($action === 'retry_paymongo') {
        require_admin_access();
        sf_require_refund_method($conn, 'paymongo');
        $request_id = intval($_POST['request_id'] ?? 0);
        $item_id = intval($_POST['item_id'] ?? 0);
        $actor = (string)($_SESSION['admin_username'] ?? 'system');
        if (!$request_id || !$item_id) {
            throw new Exception('Refund request ID and payment item ID are required to verify and unlock retry.');
        }

        $retry = sf_refund_prepare_retry(
            $conn,
            $request_id,
            $item_id,
            $actor,
            static fn(string $refId): array => PayMongoService::retrieveRefund($refId)
        );

        if (isset($retry['verification'])) {
            refund_dispatch_paymongo_email($conn, $request_id, $retry['verification']);
            unset($retry['verification']);
        }
        $response['success'] = true;
        $response['message'] = (string)$retry['message'];
        $response['data'] = $retry;

    } elseif ($action === 'list_pending') {
        require_admin_access();

        $status = trim($_GET['status'] ?? 'requested');
        if (!in_array($status, SF_REFUND_STATUSES, true)) {
            $status = 'requested';
        }
        $search = trim((string)($_GET['q'] ?? ''));

        $where = 'WHERE r.status = ?';
        $types = 's';
        $params = [$status];
        if ($search !== '') {
            if (preg_match('/^(?:REF-)?0*([1-9][0-9]*)$/i', $search, $m)) {
                $where .= ' AND (r.booking_id = ? OR b.guest_name LIKE ?)';
                $types .= 'is';
                $params[] = (int)$m[1];
                $params[] = '%' . $search . '%';
            } else {
                $where .= ' AND (b.guest_name LIKE ? OR b.guest_email LIKE ?)';
                $types .= 'ss';
                $params[] = '%' . $search . '%';
                $params[] = '%' . $search . '%';
            }
        }

        $query = "
            SELECT r.id, r.booking_id, r.requested_by, r.status, r.reason,
                   r.refund_amount, r.refund_fee, r.net_refund,
                   r.approved_by, r.approved_at, r.requested_at,
                   b.guest_name, b.guest_email, b.accommodation_name,
                   b.check_in, b.check_out, b.cancelled_at
            FROM refund_requests r
            JOIN bookings b ON r.booking_id = b.id
            {$where}
            ORDER BY r.requested_at DESC
        ";

        $stmt = $conn->prepare($query);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $refunds = [];
        while ($row = $result->fetch_assoc()) {
            $refunds[] = $row;
        }
        $stmt->close();

        $response['success'] = true;
        $response['data'] = $refunds;

    } else {
        throw new Exception('Invalid action.');
    }

} catch (Throwable $e) {
    $response['success'] = false;
    $response['message'] = $e->getMessage();
}

echo json_encode($response);
exit;
