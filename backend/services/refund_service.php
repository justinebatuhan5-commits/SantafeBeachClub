<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers/business_time_helper.php';
require_once __DIR__ . '/../helpers/refund_method_helper.php';

/**
 * Centralized Refund Business Logic Service
 *
 * Single source of truth for:
 * - Multi-payment refund calculation (in integer centavos)
 * - Cancellation policy & deadline evaluation using server-recorded cancelled_at (Asia/Manila)
 * - Server-enforced lifecycle state machine
 * - Concurrency-safe transactions, row locking, and idempotency
 * - Per-payment PayMongo verification, sync, timeout reconciliation, and partial-failure retry
 * - Manual GCash completion across one or more eligible payments
 * - Guest portal summary & timeline
 * - Deduplicated email notifications (never rolling back committed financial updates)
 */

const SF_REFUND_STATUSES = [
    'requested',
    'approved',
    'rejected',
    'awaiting_guest_details',
    'details_submitted',
    'processing',
    'partially_refunded',
    'failed',
    'completed',
];

const SF_REFUND_ACTIVE_STATUSES = [
    'requested',
    'approved',
    'awaiting_guest_details',
    'details_submitted',
    'processing',
    'partially_refunded',
    'failed',
];

const SF_REFUND_ALLOWED_TRANSITIONS = [
    'requested'              => ['approved', 'rejected'],
    'approved'               => ['rejected', 'awaiting_guest_details', 'processing', 'partially_refunded', 'failed', 'completed'],
    'awaiting_guest_details' => ['awaiting_guest_details', 'details_submitted', 'rejected'],
    'details_submitted'      => ['processing', 'partially_refunded', 'failed', 'completed'],
    'processing'             => ['processing', 'partially_refunded', 'failed', 'completed'],
    'partially_refunded'     => ['processing', 'partially_refunded', 'failed', 'completed', 'awaiting_guest_details', 'details_submitted'],
    'failed'                 => ['approved', 'processing', 'partially_refunded', 'failed', 'completed', 'awaiting_guest_details'],
    'completed'              => [],
    'rejected'               => [],
];

function sf_refund_to_centavos(float|int|string|null $amount): int
{
    if ($amount === null || $amount === '') {
        return 0;
    }
    return (int)round(((float)$amount) * 100);
}

function sf_refund_from_centavos(int $centavos): float
{
    return round($centavos / 100, 2);
}

function sf_refund_now_manila(?mysqli $conn = null): DateTimeImmutable
{
    $tzName = SF_DEFAULT_PROPERTY_TIMEZONE;
    if ($conn !== null) {
        try {
            $tzName = sf_get_property_timezone_setting($conn);
        } catch (Throwable $e) {
            $tzName = SF_DEFAULT_PROPERTY_TIMEZONE;
        }
    }
    return new DateTimeImmutable('now', new DateTimeZone($tzName));
}

function sf_refund_now_sql(?mysqli $conn = null): string
{
    return sf_refund_now_manila($conn)->format('Y-m-d H:i:s');
}

function sf_refund_table_exists(mysqli $conn, string $table): bool
{
    $safe = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    if ($safe === '') {
        return false;
    }
    try {
        $res = $conn->query("SHOW TABLES LIKE '{$safe}'");
        return (bool)($res && isset($res->num_rows) && $res->num_rows > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function sf_refund_column_exists(mysqli $conn, string $table, string $column): bool
{
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $safeCol = preg_replace('/[^a-zA-Z0-9_]/', '', $column);
    if ($safeTable === '' || $safeCol === '') {
        return false;
    }
    try {
        $res = $conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeCol}'");
        return (bool)($res && isset($res->num_rows) && $res->num_rows > 0);
    } catch (Throwable $e) {
        return false;
    }
}

function sf_refund_schema_capabilities(mysqli $conn): array
{
    return [
        'items_table'          => sf_refund_table_exists($conn, 'refund_request_items'),
        'history_table'        => sf_refund_table_exists($conn, 'refund_status_history'),
        'attempts_table'       => sf_refund_table_exists($conn, 'refund_attempts'),
        'email_logs_table'     => sf_refund_table_exists($conn, 'refund_email_logs'),
        'manual_details_table' => sf_refund_table_exists($conn, 'manual_refund_details'),
        'preferred_method_col' => sf_refund_column_exists($conn, 'refund_requests', 'preferred_refund_method'),
        'overhaul_cols'        => sf_refund_column_exists($conn, 'refund_requests', 'outstanding_amount'),
        'booking_policy_cols'  => sf_refund_column_exists($conn, 'bookings', 'cancellation_refund_percentage'),
    ];
}

function sf_refund_can_transition(string $fromStatus, string $toStatus): bool
{
    if (!isset(SF_REFUND_ALLOWED_TRANSITIONS[$fromStatus])) {
        return false;
    }
    return in_array($toStatus, SF_REFUND_ALLOWED_TRANSITIONS[$fromStatus], true);
}

function sf_refund_assert_transition(string $fromStatus, string $toStatus): void
{
    if (!sf_refund_can_transition($fromStatus, $toStatus)) {
        throw new RuntimeException("Invalid refund status transition from '{$fromStatus}' to '{$toStatus}'.");
    }
}

function sf_refund_status_label(string $status): string
{
    return match ($status) {
        'requested'              => 'Under review',
        'approved'               => 'Approved, awaiting payout',
        'rejected'               => 'Not approved',
        'awaiting_guest_details' => 'Action needed',
        'details_submitted'      => 'Approved, awaiting payout',
        'processing'             => 'Processing',
        'partially_refunded'     => 'Partially Refunded',
        'failed'                 => 'Delayed / failed',
        'completed'              => 'Refund sent',
        default                  => ucfirst(str_replace('_', ' ', $status)),
    };
}

// A stale parent row must not report a sent refund during provider reconciliation.
function sf_refund_guest_status(array $request): string
{
    $status = (string)$request['status'];
    if ($status !== 'completed') {
        return $status;
    }
    if (!empty($request['reconciliation_required']) || in_array($request['paymongo_status'] ?? '', ['pending', 'processing'], true)) {
        return 'processing';
    }
    foreach ($request['items'] ?? [] as $item) {
        if ($item['status'] !== 'completed' || in_array($item['provider_status'] ?? '', ['pending', 'processing'], true)) {
            return 'processing';
        }
    }
    return 'completed';
}

function sf_refund_mask_mobile(?string $mobile): string
{
    $digits = preg_replace('/\D+/', '', (string)$mobile);
    if ($digits === '' || strlen($digits) < 6) {
        return $digits !== '' ? str_repeat('•', strlen($digits)) : '—';
    }
    return substr($digits, 0, 2) . '•• •••• ' . substr($digits, -3);
}

/**
 * Evaluate the applicable cancellation policy and refund eligibility for a booking.
 *
 * For already-cancelled bookings, uses the stored cancellation snapshot when available,
 * or falls back to evaluating against the server-recorded `cancelled_at` timestamp (never submission time).
 */
function sf_refund_evaluate_policy(array $booking, ?DateTimeImmutable $now = null): array
{
    $checkIn = (string)($booking['check_in'] ?? '');
    $checkOut = (string)($booking['check_out'] ?? '');
    $status = (string)($booking['status'] ?? '');
    $cancelledAt = trim((string)($booking['cancelled_at'] ?? ''));

    if ($status === 'Cancelled' && $cancelledAt !== '') {
        $computed = sf_get_cancellation_policy($checkIn, $checkOut, $cancelledAt, SF_DEFAULT_PROPERTY_TIMEZONE);
        if (isset($booking['cancellation_refund_percentage']) && $booking['cancellation_refund_percentage'] !== null && $booking['cancellation_refund_percentage'] !== '') {
            $storedPct = max(0, min(100, (int)$booking['cancellation_refund_percentage']));
            $computed['refund_percentage'] = $storedPct;
            $computed['is_expired'] = ($storedPct <= 0);
        }
        if (!empty($booking['cancellation_policy_name'])) {
            $computed['policy_name'] = (string)$booking['cancellation_policy_name'];
        }
        if (!empty($booking['cancellation_deadline_at'])) {
            $computed['deadline_datetime'] = (string)$booking['cancellation_deadline_at'];
            try {
                $dt = new DateTimeImmutable((string)$booking['cancellation_deadline_at'], new DateTimeZone(SF_DEFAULT_PROPERTY_TIMEZONE));
                $computed['deadline_timestamp'] = $dt->getTimestamp();
                $computed['deadline_formatted'] = $dt->format('M j, Y \a\t g:i A');
            } catch (Throwable $e) {
                // Keep computed deadline if stored value is malformed.
            }
        }
        $computed['evaluated_from'] = 'cancelled_at';
        return $computed;
    }

    $refTime = $now ? $now->setTimezone(new DateTimeZone(SF_DEFAULT_PROPERTY_TIMEZONE))->format('Y-m-d H:i:s') : null;
    $computed = sf_get_cancellation_policy($checkIn, $checkOut, $refTime, SF_DEFAULT_PROPERTY_TIMEZONE);
    $computed['evaluated_from'] = 'current_time';
    return $computed;
}

/**
 * Persist the server-side cancellation policy snapshot on a booking when it is cancelled.
 */
function sf_refund_record_cancellation_snapshot(mysqli $conn, int $bookingId, string $checkIn, string $checkOut, ?string $cancelledAt = null): array
{
    $ts = $cancelledAt ?: sf_refund_now_sql($conn);
    $policy = sf_get_cancellation_policy($checkIn, $checkOut, $ts, SF_DEFAULT_PROPERTY_TIMEZONE);
    if (sf_refund_column_exists($conn, 'bookings', 'cancellation_refund_percentage')) {
        $stmt = $conn->prepare('UPDATE bookings SET cancellation_policy_name = COALESCE(cancellation_policy_name, ?), cancellation_deadline_at = COALESCE(cancellation_deadline_at, ?), cancellation_refund_percentage = COALESCE(cancellation_refund_percentage, ?) WHERE id = ?');
        if ($stmt) {
            $policyName = (string)$policy['policy_name'];
            $deadlineDt = (string)$policy['deadline_datetime'];
            $pct = (int)$policy['refund_percentage'];
            $stmt->bind_param('ssii', $policyName, $deadlineDt, $pct, $bookingId);
            $stmt->execute();
            $stmt->close();
        }
    }
    return $policy;
}

/**
 * Retrieve all payments for a booking and calculate exact multi-payment refund breakdown.
 */
function sf_refund_calculate_booking_breakdown(mysqli $conn, array $booking, ?DateTimeImmutable $now = null): array
{
    $bookingId = (int)($booking['id'] ?? 0);
    $caps = sf_refund_schema_capabilities($conn);
    $policy = sf_refund_evaluate_policy($booking, $now);
    $refundPct = (int)($policy['refund_percentage'] ?? 0);

    // Fetch all verified and refunded payments (single-table query, TiDB safe).
    $payments = [];
    if ($bookingId > 0) {
        $hasPurpose = sf_refund_column_exists($conn, 'payments', 'purpose');
        $hasPaidAt = sf_refund_column_exists($conn, 'payments', 'paid_at');
        $purposeSelect = $hasPurpose ? 'purpose' : "'payment' AS purpose";
        $paidAtSelect = $hasPaidAt ? 'paid_at' : 'NULL AS paid_at';
        $orderBy = $hasPaidAt ? 'ORDER BY paid_at ASC, id ASC' : 'ORDER BY id ASC';
        $stmt = $conn->prepare("SELECT id, booking_id, amount, payment_method, transaction_id, status, {$purposeSelect}, {$paidAtSelect} FROM payments WHERE booking_id = ? AND status IN ('verified', 'refunded') {$orderBy}");
        $stmt->bind_param('i', $bookingId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $payments[] = $row;
        }
        $stmt->close();
    }

    // Previously refunded amounts per payment from completed refund_request_items (if available).
    $refundedByPayment = [];
    if ($bookingId > 0 && $caps['items_table']) {
        $istmt = $conn->prepare("SELECT payment_id, COALESCE(SUM(refunded_amount), 0) AS total_refunded FROM refund_request_items WHERE booking_id = ? AND status = 'completed' GROUP BY payment_id");
        if ($istmt) {
            $istmt->bind_param('i', $bookingId);
            $istmt->execute();
            $ires = $istmt->get_result();
            while ($irow = $ires->fetch_assoc()) {
                $refundedByPayment[(int)$irow['payment_id']] = sf_refund_to_centavos($irow['total_refunded']);
            }
            $istmt->close();
        }
    }

    $totalPaidCentavos = 0;
    $previouslyRefundedCentavos = 0;
    $verifiedRemainingCentavos = 0;
    $eligiblePayments = [];
    $allPaymentBreakdown = [];
    $hasPayMongo = false;
    $hasNonGcashPayMongo = false;
    $hasManualEligible = false;

    foreach ($payments as $p) {
        $pid = (int)$p['id'];
        $amtCentavos = max(0, sf_refund_to_centavos($p['amount'] ?? 0));
        if ($amtCentavos <= 0) {
            continue;
        }
        $totalPaidCentavos += $amtCentavos;

        $pStatus = strtolower((string)($p['status'] ?? ''));
        $trackedRefunded = $refundedByPayment[$pid] ?? 0;
        if ($pStatus === 'refunded') {
            $prevForPayment = max($trackedRefunded, $amtCentavos);
        } else {
            $prevForPayment = min($amtCentavos, $trackedRefunded);
        }
        $previouslyRefundedCentavos += $prevForPayment;

        $remainingForPayment = ($pStatus === 'verified') ? max(0, $amtCentavos - $prevForPayment) : 0;
        $method = (string)($p['payment_method'] ?? '');
        $isPayMongo = stripos($method, 'PayMongo') !== false;
        $isGcash = stripos($method, 'GCash') !== false;

        $entry = [
            'payment_id'             => $pid,
            'amount'                 => sf_refund_from_centavos($amtCentavos),
            'amount_centavos'        => $amtCentavos,
            'previously_refunded'    => sf_refund_from_centavos($prevForPayment),
            'remaining_centavos'     => $remainingForPayment,
            'remaining_amount'       => sf_refund_from_centavos($remainingForPayment),
            'payment_method'         => $method,
            'transaction_id'         => (string)($p['transaction_id'] ?? ''),
            'status'                 => $pStatus,
            'purpose'                => (string)($p['purpose'] ?? 'payment'),
            'paid_at'                => $p['paid_at'] ?? null,
            'is_paymongo'            => $isPayMongo,
            'manual_gcash_allowed'   => (!$isPayMongo || $isGcash),
        ];
        $allPaymentBreakdown[] = $entry;

        if ($remainingForPayment > 0) {
            $verifiedRemainingCentavos += $remainingForPayment;
            $itemRefundCentavos = (int)round(($remainingForPayment * $refundPct) / 100);
            $itemRefundCentavos = min($remainingForPayment, max(0, $itemRefundCentavos));
            $entry['eligible_refund_centavos'] = $itemRefundCentavos;
            $entry['eligible_refund_amount'] = sf_refund_from_centavos($itemRefundCentavos);
            $eligiblePayments[] = $entry;

            if ($isPayMongo) {
                $hasPayMongo = true;
                if (!$isGcash) {
                    $hasNonGcashPayMongo = true;
                }
            }
            if (!$isPayMongo || $isGcash) {
                $hasManualEligible = true;
            }
        }
    }

    // Legacy completed refund_requests fallback when items_table has no rows yet.
    if ($bookingId > 0 && $previouslyRefundedCentavos === 0) {
        $lres = $conn->prepare("SELECT COALESCE(SUM(net_refund), 0) AS legacy_ref FROM refund_requests WHERE booking_id = ? AND status = 'completed'");
        if ($lres) {
            $lres->bind_param('i', $bookingId);
            $lres->execute();
            $legacyCentavos = sf_refund_to_centavos($lres->get_result()->fetch_assoc()['legacy_ref'] ?? 0);
            $lres->close();
            if ($legacyCentavos > 0) {
                $previouslyRefundedCentavos = min($totalPaidCentavos, $legacyCentavos);
            }
        }
    }

    $maxRemainingCap = max(0, $totalPaidCentavos - $previouslyRefundedCentavos);
    $eligibleRefundCentavos = 0;
    foreach ($eligiblePayments as $ep) {
        $eligibleRefundCentavos += (int)$ep['eligible_refund_centavos'];
    }
    $eligibleRefundCentavos = min($eligibleRefundCentavos, $maxRemainingCap, $verifiedRemainingCentavos);
    $refundFeeCentavos = max(0, $verifiedRemainingCentavos - $eligibleRefundCentavos);

    $manualGcashAllowed = $hasManualEligible && !$hasNonGcashPayMongo;

    return [
        'policy'                         => $policy,
        'refund_percentage'              => $refundPct,
        'payments'                       => $allPaymentBreakdown,
        'eligible_payments'              => $eligiblePayments,
        'primary_payment_id'             => !empty($eligiblePayments) ? (int)$eligiblePayments[0]['payment_id'] : (!empty($allPaymentBreakdown) ? (int)$allPaymentBreakdown[0]['payment_id'] : null),
        'primary_payment_method'         => !empty($eligiblePayments) ? (string)$eligiblePayments[0]['payment_method'] : (!empty($allPaymentBreakdown) ? (string)$allPaymentBreakdown[0]['payment_method'] : ''),
        'total_paid_centavos'            => $totalPaidCentavos,
        'total_paid'                     => sf_refund_from_centavos($totalPaidCentavos),
        'previously_refunded_centavos'   => $previouslyRefundedCentavos,
        'previously_refunded'            => sf_refund_from_centavos($previouslyRefundedCentavos),
        'verified_remaining_centavos'    => $verifiedRemainingCentavos,
        'verified_remaining'             => sf_refund_from_centavos($verifiedRemainingCentavos),
        'eligible_refund_centavos'       => $eligibleRefundCentavos,
        'eligible_refund'                => sf_refund_from_centavos($eligibleRefundCentavos),
        'refund_fee_centavos'            => $refundFeeCentavos,
        'refund_fee'                     => sf_refund_from_centavos($refundFeeCentavos),
        'has_paymongo'                   => $hasPayMongo,
        'has_non_gcash_paymongo'         => $hasNonGcashPayMongo,
        'manual_gcash_allowed'           => $manualGcashAllowed,
    ];
}

function sf_refund_log_history(
    mysqli $conn,
    int $requestId,
    ?int $itemId,
    ?string $fromStatus,
    string $toStatus,
    string $actor,
    string $actorRole = 'admin',
    ?string $note = null,
    ?array $metadata = null
): void {
    if (!sf_refund_table_exists($conn, 'refund_status_history')) {
        return;
    }
    $metaJson = $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null;
    $stmt = $conn->prepare('INSERT INTO refund_status_history (refund_request_id, refund_item_id, from_status, to_status, actor, actor_role, note, metadata_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    if ($stmt) {
        $stmt->bind_param('iissssss', $requestId, $itemId, $fromStatus, $toStatus, $actor, $actorRole, $note, $metaJson);
        $stmt->execute();
        $stmt->close();
    }
}

function sf_refund_log_attempt(
    mysqli $conn,
    int $requestId,
    ?int $itemId,
    string $channel,
    string $action,
    string $outcome,
    string $actor,
    ?string $providerRefundId = null,
    ?string $providerStatus = null,
    ?int $httpStatus = null,
    ?string $errorMessage = null,
    ?string $responseExcerpt = null,
    ?string $idempotencyKey = null
): void {
    if (!sf_refund_table_exists($conn, 'refund_attempts')) {
        return;
    }
    $attemptNo = 1;
    $cstmt = $conn->prepare('SELECT COUNT(*) FROM refund_attempts WHERE refund_request_id = ? AND (? IS NULL OR refund_item_id = ?)');
    if ($cstmt) {
        $cstmt->bind_param('iii', $requestId, $itemId, $itemId);
        $cstmt->execute();
        $attemptNo = ((int)($cstmt->get_result()->fetch_row()[0] ?? 0)) + 1;
        $cstmt->close();
    }
    if ($responseExcerpt !== null && strlen($responseExcerpt) > 1000) {
        $responseExcerpt = substr($responseExcerpt, 0, 1000);
    }
    $stmt = $conn->prepare('INSERT INTO refund_attempts (refund_request_id, refund_item_id, attempt_no, channel, action, idempotency_key, provider_refund_id, provider_status, http_status, outcome, error_message, response_excerpt, actor) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    if ($stmt) {
        $stmt->bind_param('iiisssssissss', $requestId, $itemId, $attemptNo, $channel, $action, $idempotencyKey, $providerRefundId, $providerStatus, $httpStatus, $outcome, $errorMessage, $responseExcerpt, $actor);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Send a refund email at most once per (refund_request_id, event_key).
 * Delivery errors are logged and NEVER reverse committed financial state.
 */
function sf_refund_send_notification_once(
    mysqli $conn,
    int $requestId,
    string $eventKey,
    string $recipientEmail,
    callable $sender
): array {
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'skipped' => true, 'error' => 'Invalid recipient email.'];
    }
    $hasLogTable = sf_refund_table_exists($conn, 'refund_email_logs');
    if ($hasLogTable) {
        $check = $conn->prepare('SELECT status FROM refund_email_logs WHERE refund_request_id = ? AND event_key = ? LIMIT 1');
        if ($check) {
            $check->bind_param('is', $requestId, $eventKey);
            $check->execute();
            $existing = $check->get_result()->fetch_assoc();
            $check->close();
            if ($existing && ($existing['status'] ?? '') === 'sent') {
                return ['success' => true, 'skipped' => true, 'error' => null];
            }
        }
    }

    try {
        $result = $sender();
        $ok = (bool)($result['success'] ?? false);
        $err = $ok ? null : (string)($result['error'] ?? 'Email delivery failed.');
    } catch (Throwable $e) {
        $ok = false;
        $err = $e->getMessage();
    }

    if ($hasLogTable) {
        $status = $ok ? 'sent' : 'failed';
        $ins = $conn->prepare('INSERT INTO refund_email_logs (refund_request_id, event_key, recipient_email, status, error_message) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), error_message = VALUES(error_message), sent_at = CURRENT_TIMESTAMP');
        if ($ins) {
            $ins->bind_param('issss', $requestId, $eventKey, $recipientEmail, $status, $err);
            $ins->execute();
            $ins->close();
        }
    }
    if ($ok && sf_refund_column_exists($conn, 'refund_requests', 'last_notified_event')) {
        $upd = $conn->prepare('UPDATE refund_requests SET last_notified_event = ? WHERE id = ?');
        if ($upd) {
            $upd->bind_param('si', $eventKey, $requestId);
            $upd->execute();
            $upd->close();
        }
    }

    return ['success' => $ok, 'skipped' => false, 'error' => $err];
}

function sf_refund_guest_matches(array $booking, array $guest): bool
{
    return (int)$booking['id'] === (int)($guest['id'] ?? 0)
        && !empty($guest['guest_email'])
        && strcasecmp((string)$booking['guest_email'], $guest['guest_email']) === 0
        && !empty($guest['cancellation_token'])
        && hash_equals((string)$booking['cancellation_token'], $guest['cancellation_token']);
}

// Use the same decision on display and under lock. Exclude the ticking countdown.
function sf_refund_guest_review(array $booking, array $breakdown, array $settings, array $caps): array
{
    $cancel = in_array($booking['status'], ['Pending Payment', 'Pending', 'Confirmed'], true);
    $policy = $breakdown['policy'];
    $methods = [
        'original_source' => !$breakdown['has_paymongo'] || $settings['paymongo'],
        'manual_gcash' => $caps['preferred_method_col'] && $settings['manual_gcash'] && $breakdown['manual_gcash_allowed'],
    ];
    $refund = $breakdown['eligible_refund_centavos'] > 0 && in_array(true, $methods, true);
    $allowed = $cancel ? !$policy['is_expired'] : ($booking['status'] === 'Cancelled' && $refund);
    $fingerprint = hash('sha256', serialize([
        (int)$booking['id'], $booking['status'], $booking['accommodation_name'], $booking['check_in'], $booking['check_out'],
        $booking['cancelled_at'] ?? null, $policy['deadline_datetime'], $breakdown['refund_percentage'],
        $breakdown['payments'], $breakdown['previously_refunded_centavos'], $breakdown['refund_fee_centavos'],
        $breakdown['eligible_refund_centavos'], $methods, $allowed, $refund,
    ]));
    return compact('cancel', 'refund', 'allowed', 'methods', 'fingerprint');
}

// Staff alerts become visible only on commit.
function sf_refund_cancel_guest_booking(mysqli $conn, array $booking, string $reason, string $ts): void
{
    $id = (int)$booking['id'];
    if (!sf_refund_column_exists($conn, 'bookings', 'cancellation_refund_percentage')) {
        throw new RuntimeException('Cancellation policy migration required.');
    }
    $stmt = $conn->prepare("UPDATE bookings SET status='Cancelled', cancelled_at=?, cancellation_reason=?
        WHERE id=? AND status IN ('Pending Payment','Pending','Confirmed')");
    $stmt->bind_param('ssi', $ts, $reason, $id);
    $stmt->execute();
    if ($stmt->affected_rows !== 1) {
        throw new RuntimeException('Booking changed during cancellation.');
    }
    $stmt->close();
    sf_refund_record_cancellation_snapshot($conn, $id, $booking['check_in'], $booking['check_out'], $ts);
    $message = sprintf('%s cancelled REF-%03d (%s, %s to %s). Reason: %s', $booking['guest_name'], $id,
        $booking['accommodation_name'], $booking['check_in'], $booking['check_out'], $reason);
    $stmt = $conn->prepare("INSERT INTO notifications (title,message,type,booking_id) VALUES ('Guest Cancelled Booking',?,'alert',?)");
    $stmt->bind_param('si', $message, $id);
    $stmt->execute();
    $stmt->close();
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $stmt = $conn->prepare("INSERT INTO activity_logs (admin_username,action,details,ip_address) VALUES ('Guest Self-Service','Booking Cancelled (Guest)',?,?)");
    $stmt->bind_param('ss', $message, $ip);
    $stmt->execute();
    $stmt->close();
}

/**
 * Submit a new refund request safely with transaction + row lock on the booking.
 */
function sf_refund_submit_request(
    mysqli $conn,
    int $bookingId,
    string $reason,
    string $preferredMethod,
    string $requestType,
    string $requestedBy,
    ?string $idempotencyKey = null,
    ?DateTimeImmutable $now = null,
    ?array $guestReview = null
): array {
    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('A refund reason is required.');
    }
    $preferredMethod = in_array($preferredMethod, ['original_source', 'manual_gcash'], true)
        ? $preferredMethod
        : 'original_source';

    $caps = sf_refund_schema_capabilities($conn);
    $cancel = false;

    $conn->begin_transaction();
    try {
        // Lock the booking row to prevent concurrent duplicate refund submissions.
        $extraCols = $caps['booking_policy_cols']
            ? ', cancellation_policy_name, cancellation_deadline_at, cancellation_refund_percentage'
            : '';
        $bstmt = $conn->prepare("SELECT id, guest_name, guest_email, accommodation_name, check_in, check_out, status, cancellation_token, cancelled_at{$extraCols} FROM bookings WHERE id = ? LIMIT 1 FOR UPDATE");
        $bstmt->bind_param('i', $bookingId);
        $bstmt->execute();
        $booking = $bstmt->get_result()->fetch_assoc();
        $bstmt->close();

        if (!$booking) {
            throw new RuntimeException('Booking not found.');
        }
        if (in_array((string)$booking['status'], ['Checked In', 'Checked Out'], true)) {
            throw new RuntimeException('Cannot request a refund after check-in has commenced.');
        }

        if ($guestReview !== null && !sf_refund_guest_matches($booking, $guestReview['guest'])) {
            throw new RuntimeException('Please verify your booking again.');
        }

        // Idempotency check if caller supplied a key.
        if ($idempotencyKey !== null && $idempotencyKey !== '' && $caps['overhaul_cols']) {
            $idStmt = $conn->prepare('SELECT id, status, refund_amount, refund_fee, net_refund, policy_name FROM refund_requests WHERE idempotency_key = ? AND booking_id = ? LIMIT 1 FOR UPDATE');
            $idStmt->bind_param('si', $idempotencyKey, $bookingId);
            $idStmt->execute();
            $idem = $idStmt->get_result()->fetch_assoc();
            $idStmt->close();
            if ($idem) {
                $conn->commit();
                return [
                    'refund_request_id' => (int)$idem['id'],
                    'status'            => (string)$idem['status'],
                    'refund_amount'     => (float)$idem['refund_amount'],
                    'refund_fee'        => (float)$idem['refund_fee'],
                    'net_refund'        => (float)$idem['net_refund'],
                    'policy'            => (string)($idem['policy_name'] ?? ''),
                    'idempotent_replay' => true,
                    'booking'           => $booking,
                ];
            }
        }

        // Enforce one active refund request per booking.
        $activePlaceholders = "'" . implode("','", SF_REFUND_ACTIVE_STATUSES) . "'";
        $chk = $conn->prepare("SELECT id, status FROM refund_requests WHERE booking_id = ? AND status IN ({$activePlaceholders}) LIMIT 1 FOR UPDATE");
        $chk->bind_param('i', $bookingId);
        $chk->execute();
        $existing = $chk->get_result()->fetch_assoc();
        $chk->close();
        if ($existing) {
            throw new RuntimeException('A refund request is already active for this booking (Status: ' . $existing['status'] . ').');
        }

        // Acquire payment locks before taking a consistent read or sampling the cutoff.
        $lock = $conn->prepare('SELECT id FROM payments WHERE booking_id = ? FOR UPDATE');
        $lock->bind_param('i', $bookingId);
        $lock->execute();
        $lock->close();
        $availableMethods = sf_refund_method_settings($conn);
        $now ??= new DateTimeImmutable('now', new DateTimeZone(SF_DEFAULT_PROPERTY_TIMEZONE));
        $breakdown = sf_refund_calculate_booking_breakdown($conn, $booking, $now);
        if ($guestReview !== null) {
            $review = sf_refund_guest_review($booking, $breakdown, $availableMethods, $caps);
            if (!$review['allowed'] || !hash_equals($review['fingerprint'], $guestReview['fingerprint'])) {
                throw new DomainException('The booking or estimate changed. Review the updated details before confirming.');
            }
            if ($review['refund'] && !$review['methods'][$preferredMethod]) {
                throw new DomainException('Please choose an available refund method.');
            }
            $cancel = $review['cancel'];
            if ($cancel) {
                $ts = $now->setTimezone(new DateTimeZone(SF_DEFAULT_PROPERTY_TIMEZONE))->format('Y-m-d H:i:s');
                sf_refund_cancel_guest_booking($conn, $booking, $reason, $ts);
                $booking['status'] = 'Cancelled';
                $booking['cancelled_at'] = $ts;
                if (!$review['refund']) {
                    $conn->commit();
                    return ['booking' => $booking, 'cancelled' => true, 'refund_request_id' => null];
                }
            }
        }
        if (empty($breakdown['eligible_payments']) || $breakdown['verified_remaining_centavos'] <= 0) {
            throw new RuntimeException('No refundable verified payment found for this booking.');
        }

        if ($preferredMethod === 'original_source' && $breakdown['has_paymongo'] && !$availableMethods['paymongo']) {
            throw new RuntimeException('PayMongo refunds are temporarily unavailable. Select another available refund method.');
        }
        if ($preferredMethod === 'manual_gcash' && (!$availableMethods['manual_gcash'] || !$breakdown['manual_gcash_allowed'])) {
            throw new RuntimeException('Manual GCash refunds are temporarily unavailable for this payment.');
        }

        if ($breakdown['eligible_refund_centavos'] < 1) {
            throw new RuntimeException('This cancellation policy produces a zero refund. No refund request can be created.');
        }

        $primaryPaymentId = (int)$breakdown['primary_payment_id'];
        $refundAmount = (float)$breakdown['eligible_refund'];
        $refundFee = (float)$breakdown['refund_fee'];
        $netRefund = $refundAmount;
        $totalPaid = (float)$breakdown['total_paid'];
        $prevRefunded = (float)$breakdown['previously_refunded'];
        $policyName = (string)($breakdown['policy']['policy_name'] ?? '');
        $policyPct = (int)($breakdown['refund_percentage'] ?? 0);
        $cancelledSnapshot = !empty($booking['cancelled_at']) ? (string)$booking['cancelled_at'] : null;

        if ($caps['overhaul_cols'] && $caps['preferred_method_col']) {
            $ins = $conn->prepare("INSERT INTO refund_requests
                (booking_id, payment_id, requested_by, request_type, status, reason, refund_amount, refund_fee, net_refund, preferred_refund_method, total_paid_amount, previously_refunded_amount, refunded_amount, outstanding_amount, policy_name, policy_refund_percentage, cancelled_at_snapshot, idempotency_key)
                VALUES (?, ?, ?, ?, 'requested', ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?)");
            $ins->bind_param(
                'iisssdddsdddsiss',
                $bookingId,
                $primaryPaymentId,
                $requestedBy,
                $requestType,
                $reason,
                $refundAmount,
                $refundFee,
                $netRefund,
                $preferredMethod,
                $totalPaid,
                $prevRefunded,
                $netRefund,
                $policyName,
                $policyPct,
                $cancelledSnapshot,
                $idempotencyKey
            );
        } elseif ($caps['preferred_method_col']) {
            $ins = $conn->prepare("INSERT INTO refund_requests (booking_id,payment_id,requested_by,request_type,status,reason,refund_amount,refund_fee,net_refund,preferred_refund_method) VALUES (?,?,?,?,'requested',?,?,?,?,?)");
            $ins->bind_param('iisssddds', $bookingId, $primaryPaymentId, $requestedBy, $requestType, $reason, $refundAmount, $refundFee, $netRefund, $preferredMethod);
        } else {
            $ins = $conn->prepare("INSERT INTO refund_requests (booking_id,payment_id,requested_by,request_type,status,reason,refund_amount,refund_fee,net_refund) VALUES (?,?,?,?,'requested',?,?,?,?)");
            $ins->bind_param('iisssddd', $bookingId, $primaryPaymentId, $requestedBy, $requestType, $reason, $refundAmount, $refundFee, $netRefund);
        }
        $ins->execute();
        $refundRequestId = (int)$conn->insert_id;
        $ins->close();
        if ($refundRequestId <= 0) {
            throw new RuntimeException('Failed to create refund request.');
        }

        // Insert per-payment refund items so multi-payment bookings (e.g. downpayment + balance) are tracked independently.
        if ($caps['items_table']) {
            $itemIns = $conn->prepare("INSERT INTO refund_request_items
                (refund_request_id, booking_id, payment_id, refund_method, payment_amount, eligible_amount, refund_amount, refunded_amount, status, provider_payment_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, 'pending', ?)");
            foreach ($breakdown['eligible_payments'] as $ep) {
                $epRefund = (float)$ep['eligible_refund_amount'];
                if ($epRefund < 0.01) {
                    continue;
                }
                $epPaymentId = (int)$ep['payment_id'];
                $epMethod = $ep['is_paymongo'] && $preferredMethod === 'original_source' ? 'paymongo' : ($preferredMethod === 'manual_gcash' ? 'manual_gcash' : 'original_source');
                $epAmt = (float)$ep['amount'];
                $epEligible = (float)$ep['remaining_amount'];
                $epProviderPayId = preg_match('/^pay_[A-Za-z0-9]+$/D', (string)$ep['transaction_id']) ? (string)$ep['transaction_id'] : null;
                $itemIns->bind_param('iiisddds', $refundRequestId, $bookingId, $epPaymentId, $epMethod, $epAmt, $epEligible, $epRefund, $epProviderPayId);
                $itemIns->execute();
            }
            $itemIns->close();
        }

        $upd = $conn->prepare("UPDATE bookings SET refund_request_id = ?, refund_status = 'requested' WHERE id = ?");
        $upd->bind_param('ii', $refundRequestId, $bookingId);
        $upd->execute();
        $upd->close();

        sf_refund_log_history(
            $conn,
            $refundRequestId,
            null,
            null,
            'requested',
            $requestedBy,
            $requestType,
            'Refund request submitted (' . count($breakdown['eligible_payments']) . ' payment(s), PHP ' . number_format($netRefund, 2) . ').',
            ['policy' => $policyName, 'refund_percentage' => $policyPct, 'payment_count' => count($breakdown['eligible_payments'])]
        );

        $bookingRef = 'REF-' . str_pad((string)$bookingId, 3, '0', STR_PAD_LEFT);
        $notifTitle = 'Refund Request Submitted';
        $notifMsg = "{$booking['guest_name']} requested a refund for {$bookingRef}. Eligible amount: PHP " . number_format($netRefund, 2) . " (Total paid: PHP " . number_format($totalPaid, 2) . ", Policy: {$policyName})";
        $notifType = 'alert';
        $nstmt = $conn->prepare('INSERT INTO notifications (title, message, type, booking_id) VALUES (?, ?, ?, ?)');
        if ($nstmt) {
            $nstmt->bind_param('sssi', $notifTitle, $notifMsg, $notifType, $bookingId);
            $nstmt->execute();
            $nstmt->close();
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $logAction = 'Refund Request Submitted';
        $logDetails = "{$bookingRef} - Reason: {$reason}. Eligible: PHP " . number_format($netRefund, 2) . " across " . count($breakdown['eligible_payments']) . " payment(s) (Policy: {$policyName})";
        $lstmt = $conn->prepare('INSERT INTO activity_logs (admin_username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($lstmt) {
            $lstmt->bind_param('ssss', $requestedBy, $logAction, $logDetails, $ip);
            $lstmt->execute();
            $lstmt->close();
        }

        $conn->commit();

        return [
            'refund_request_id' => $refundRequestId,
            'status'            => 'requested',
            'refund_amount'     => $refundAmount,
            'refund_fee'        => $refundFee,
            'net_refund'        => $netRefund,
            'total_paid'        => $totalPaid,
            'previously_refunded' => $prevRefunded,
            'payment_count'     => count($breakdown['eligible_payments']),
            'policy'            => $policyName,
            'idempotent_replay' => false,
            'cancelled'         => $cancel,
            'booking'           => $booking,
        ];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
}

/**
 * Ensure a refund request has refund_request_items populated (backfills legacy single-payment requests).
 */
function sf_refund_ensure_items_loaded(mysqli $conn, int $requestId): array
{
    if (!sf_refund_table_exists($conn, 'refund_request_items')) {
        return [];
    }
    $items = sf_refund_get_items($conn, $requestId);
    if (!empty($items)) {
        return $items;
    }

    // Legacy backfill for requests created before migration.
    $stmt = $conn->prepare('SELECT r.id, r.booking_id, r.payment_id, r.net_refund, r.status, r.paymongo_refund_id, r.paymongo_status, r.completed_at, p.amount, p.payment_method, p.transaction_id FROM refund_requests r LEFT JOIN payments p ON p.id = r.payment_id WHERE r.id = ? LIMIT 1');
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$req || empty($req['payment_id'])) {
        return [];
    }

    $itemStatus = match ((string)$req['status']) {
        'completed'  => 'completed',
        'processing' => 'processing',
        'failed'     => 'failed',
        default      => 'pending',
    };
    $refundedAmt = $itemStatus === 'completed' ? (float)$req['net_refund'] : 0.00;
    $pMethod = (string)($req['payment_method'] ?? '');
    $rMethod = stripos($pMethod, 'PayMongo') !== false ? 'paymongo' : 'original_source';
    $payAmt = (float)($req['amount'] ?? $req['net_refund']);
    $netRef = (float)$req['net_refund'];
    $provPay = preg_match('/^pay_[A-Za-z0-9]+$/D', (string)($req['transaction_id'] ?? '')) ? (string)$req['transaction_id'] : null;
    $provRef = !empty($req['paymongo_refund_id']) ? (string)$req['paymongo_refund_id'] : null;
    $provStat = !empty($req['paymongo_status']) ? (string)$req['paymongo_status'] : null;
    $compAt = !empty($req['completed_at']) ? (string)$req['completed_at'] : null;

    $ins = $conn->prepare('INSERT INTO refund_request_items (refund_request_id, booking_id, payment_id, refund_method, payment_amount, eligible_amount, refund_amount, refunded_amount, status, provider_payment_id, provider_refund_id, provider_status, completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    if ($ins) {
        $bid = (int)$req['booking_id'];
        $pid = (int)$req['payment_id'];
        $ins->bind_param('iiisddddsssss', $requestId, $bid, $pid, $rMethod, $payAmt, $payAmt, $netRef, $refundedAmt, $itemStatus, $provPay, $provRef, $provStat, $compAt);
        $ins->execute();
        $ins->close();
    }

    return sf_refund_get_items($conn, $requestId);
}

function sf_refund_get_items(mysqli $conn, int $requestId): array
{
    if (!sf_refund_table_exists($conn, 'refund_request_items')) {
        return [];
    }
    $hasPaidAt = sf_refund_column_exists($conn, 'payments', 'paid_at');
    $hasPurpose = sf_refund_column_exists($conn, 'payments', 'purpose');
    $paidAtSel = $hasPaidAt ? 'p.paid_at' : 'NULL AS paid_at';
    $purposeSel = $hasPurpose ? 'p.purpose' : "'payment' AS purpose";
    $stmt = $conn->prepare("SELECT i.*, p.payment_method, p.transaction_id, p.status AS payment_status, {$paidAtSel}, {$purposeSel}
        FROM refund_request_items i
        LEFT JOIN payments p ON p.id = i.payment_id
        WHERE i.refund_request_id = ?
        ORDER BY i.id ASC");
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/**
 * Recompute aggregate parent refund_requests status & totals from refund_request_items.
 * Must be called inside an active transaction while parent row is locked FOR UPDATE.
 */
function sf_refund_recompute_parent_state(mysqli $conn, int $requestId, int $bookingId): array
{
    $items = sf_refund_get_items($conn, $requestId);
    if (empty($items)) {
        return ['status' => 'processing', 'refunded_amount' => 0.0, 'outstanding_amount' => 0.0];
    }

    $totalTargetCentavos = 0;
    $totalRefundedCentavos = 0;
    $completedCount = 0;
    $processingCount = 0;
    $failedCount = 0;
    $pendingCount = 0;
    $reconcileCount = 0;
    $failureNotes = [];
    $latestProviderRefundId = null;
    $latestProviderStatus = null;

    foreach ($items as $item) {
        $target = sf_refund_to_centavos($item['refund_amount']);
        $refunded = sf_refund_to_centavos($item['refunded_amount']);
        $totalTargetCentavos += $target;
        $st = (string)$item['status'];

        if ($st === 'completed') {
            $completedCount++;
            $totalRefundedCentavos += max($refunded, $target);
        } elseif ($st === 'processing') {
            $processingCount++;
        } elseif ($st === 'failed') {
            $failedCount++;
            if (!empty($item['failure_reason'])) {
                $failureNotes[] = 'Payment #' . $item['payment_id'] . ': ' . $item['failure_reason'];
            }
        } else {
            $pendingCount++;
        }

        if (!empty($item['reconciliation_required'])) {
            $reconcileCount++;
        }
        if (!empty($item['provider_refund_id'])) {
            $latestProviderRefundId = (string)$item['provider_refund_id'];
            $latestProviderStatus = (string)($item['provider_status'] ?? '');
        }
    }

    $outstandingCentavos = max(0, $totalTargetCentavos - $totalRefundedCentavos);
    $itemCount = count($items);

    if ($completedCount === $itemCount && $outstandingCentavos === 0) {
        $newStatus = 'completed';
    } elseif ($completedCount > 0 && $outstandingCentavos > 0) {
        $newStatus = 'partially_refunded';
    } elseif ($failedCount > 0 && $processingCount === 0) {
        $newStatus = 'failed';
    } elseif ($processingCount > 0 || $reconcileCount > 0) {
        $newStatus = 'processing';
    } else {
        $newStatus = 'approved';
    }

    $refundedAmt = sf_refund_from_centavos($totalRefundedCentavos);
    $outstandingAmt = sf_refund_from_centavos($outstandingCentavos);
    $reconcileFlag = $reconcileCount > 0 ? 1 : 0;
    $failureSummary = !empty($failureNotes) ? implode(' | ', $failureNotes) : null;
    $completedSql = $newStatus === 'completed' ? 'COALESCE(completed_at, NOW())' : 'NULL';

    if (sf_refund_column_exists($conn, 'refund_requests', 'outstanding_amount')) {
        $upd = $conn->prepare("UPDATE refund_requests
            SET status = ?, refunded_amount = ?, outstanding_amount = ?, paymongo_status = COALESCE(?, paymongo_status),
                failure_reason = ?, reconciliation_required = ?, completed_at = {$completedSql}
            WHERE id = ?");
        $upd->bind_param('sddssii', $newStatus, $refundedAmt, $outstandingAmt, $latestProviderStatus, $failureSummary, $reconcileFlag, $requestId);
    } else {
        $upd = $conn->prepare("UPDATE refund_requests SET status = ?, paymongo_status = COALESCE(?, paymongo_status), completed_at = {$completedSql} WHERE id = ?");
        $upd->bind_param('ssi', $newStatus, $latestProviderStatus, $requestId);
    }
    $upd->execute();
    $upd->close();

    // Sync booking refund_status; if fully completed, ensure an active booking cannot remain check-in-eligible.
    if ($newStatus === 'completed') {
        $bupd = $conn->prepare("UPDATE bookings
            SET refund_status = 'completed',
                status = CASE WHEN status IN ('Pending', 'Pending Payment', 'Confirmed') THEN 'Cancelled' ELSE status END,
                cancelled_at = CASE WHEN status IN ('Pending', 'Pending Payment', 'Confirmed') AND cancelled_at IS NULL THEN NOW() ELSE cancelled_at END,
                cancellation_reason = CASE WHEN status IN ('Pending', 'Pending Payment', 'Confirmed') AND (cancellation_reason IS NULL OR cancellation_reason = '') THEN 'Cancelled upon completed refund' ELSE cancellation_reason END
            WHERE id = ?");
        $bupd->bind_param('i', $bookingId);
        $bupd->execute();
        $bupd->close();
    } else {
        $bupd = $conn->prepare('UPDATE bookings SET refund_status = ? WHERE id = ?');
        $bupd->bind_param('si', $newStatus, $bookingId);
        $bupd->execute();
        $bupd->close();
    }

    return [
        'status'                  => $newStatus,
        'refunded_amount'         => $refundedAmt,
        'outstanding_amount'      => $outstandingAmt,
        'completed_items'         => $completedCount,
        'total_items'             => $itemCount,
        'failed_items'            => $failedCount,
        'reconciliation_required' => $reconcileFlag === 1,
        'failure_reason'          => $failureSummary,
        'latest_provider_refund'  => $latestProviderRefundId,
    ];
}

/**
 * Approve a pending refund request with transaction + row lock.
 */
function sf_refund_approve(mysqli $conn, int $requestId, string $actor): array
{
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT r.*, b.guest_name, b.guest_email, b.accommodation_name
            FROM refund_requests r
            JOIN bookings b ON b.id = r.booking_id
            WHERE r.id = ?
            LIMIT 1 FOR UPDATE");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $refund = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$refund) {
            throw new RuntimeException('Refund request not found.');
        }
        $currentStatus = (string)$refund['status'];
        if ($currentStatus !== 'requested') {
            throw new RuntimeException('Refund request was already processed (Current status: ' . $currentStatus . ').');
        }
        sf_refund_assert_transition($currentStatus, 'approved');
        if ((float)$refund['net_refund'] < 0.01) {
            throw new RuntimeException('A zero-value refund cannot be approved.');
        }

        $upd = $conn->prepare("UPDATE refund_requests SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'requested'");
        $upd->bind_param('si', $actor, $requestId);
        $upd->execute();
        if ($upd->affected_rows !== 1) {
            $upd->close();
            throw new RuntimeException('Refund request could not be approved because its status changed concurrently.');
        }
        $upd->close();

        $bupd = $conn->prepare("UPDATE bookings SET refund_status = 'approved' WHERE id = ?");
        $bupd->bind_param('i', $refund['booking_id']);
        $bupd->execute();
        $bupd->close();

        sf_refund_ensure_items_loaded($conn, $requestId);
        sf_refund_log_history($conn, $requestId, null, 'requested', 'approved', $actor, 'admin', 'Refund request approved by administrator.');

        $bookingRef = 'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT);
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $logAction = 'Refund Approved';
        $logDetails = "Refund request #{$requestId} for booking {$bookingRef} approved. Amount: PHP " . number_format((float)$refund['net_refund'], 2);
        $log = $conn->prepare('INSERT INTO activity_logs (admin_username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($log) {
            $log->bind_param('ssss', $actor, $logAction, $logDetails, $ip);
            $log->execute();
            $log->close();
        }

        $notifTitle = 'Refund Request Approved';
        $notifMsg = "Your refund request for {$refund['accommodation_name']} has been approved for PHP " . number_format((float)$refund['net_refund'], 2) . '. Payment processing is pending and the front desk will notify you when the refund has actually been issued.';
        $notifType = 'success';
        $notif = $conn->prepare('INSERT INTO notifications (title, message, type, booking_id) VALUES (?, ?, ?, ?)');
        if ($notif) {
            $notif->bind_param('sssi', $notifTitle, $notifMsg, $notifType, $refund['booking_id']);
            $notif->execute();
            $notif->close();
        }

        $conn->commit();
        return $refund;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
}

/**
 * Reject a pending refund request with transaction + row lock.
 */
function sf_refund_reject(mysqli $conn, int $requestId, string $rejectionReason, string $actor): array
{
    $rejectionReason = trim($rejectionReason);
    if ($rejectionReason === '') {
        $rejectionReason = 'No reason provided';
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT r.*, b.guest_name, b.guest_email, b.accommodation_name
            FROM refund_requests r
            JOIN bookings b ON b.id = r.booking_id
            WHERE r.id = ?
            LIMIT 1 FOR UPDATE");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $refund = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$refund) {
            throw new RuntimeException('Refund request not found.');
        }
        $currentStatus = (string)$refund['status'];
        if ($currentStatus !== 'requested') {
            throw new RuntimeException('Refund request was already processed (Current status: ' . $currentStatus . ').');
        }
        sf_refund_assert_transition($currentStatus, 'rejected');

        $extraSet = sf_refund_column_exists($conn, 'refund_requests', 'outstanding_amount') ? ', outstanding_amount = 0.00' : '';
        $upd = $conn->prepare("UPDATE refund_requests SET status = 'rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ?{$extraSet} WHERE id = ? AND status = 'requested'");
        $upd->bind_param('ssi', $actor, $rejectionReason, $requestId);
        $upd->execute();
        if ($upd->affected_rows !== 1) {
            $upd->close();
            throw new RuntimeException('Refund request could not be rejected because its status changed concurrently.');
        }
        $upd->close();

        if (sf_refund_table_exists($conn, 'refund_request_items')) {
            $iupd = $conn->prepare("UPDATE refund_request_items SET status = 'cancelled' WHERE refund_request_id = ? AND status = 'pending'");
            if ($iupd) {
                $iupd->bind_param('i', $requestId);
                $iupd->execute();
                $iupd->close();
            }
        }

        $bupd = $conn->prepare("UPDATE bookings SET refund_status = 'rejected' WHERE id = ?");
        $bupd->bind_param('i', $refund['booking_id']);
        $bupd->execute();
        $bupd->close();

        sf_refund_log_history($conn, $requestId, null, 'requested', 'rejected', $actor, 'admin', 'Rejected: ' . $rejectionReason);

        $bookingRef = 'REF-' . str_pad((string)$refund['booking_id'], 3, '0', STR_PAD_LEFT);
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $logAction = 'Refund Rejected';
        $logDetails = "Refund request #{$requestId} for booking {$bookingRef} rejected. Reason: {$rejectionReason}";
        $log = $conn->prepare('INSERT INTO activity_logs (admin_username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($log) {
            $log->bind_param('ssss', $actor, $logAction, $logDetails, $ip);
            $log->execute();
            $log->close();
        }

        $notifTitle = 'Refund Request Rejected';
        $notifMsg = "Your refund request for {$refund['accommodation_name']} has been rejected. Reason: {$rejectionReason}";
        $notifType = 'warning';
        $notif = $conn->prepare('INSERT INTO notifications (title, message, type, booking_id) VALUES (?, ?, ?, ?)');
        if ($notif) {
            $notif->bind_param('sssi', $notifTitle, $notifMsg, $notifType, $refund['booking_id']);
            $notif->execute();
            $notif->close();
        }

        $conn->commit();
        return $refund;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
}

/**
 * Verify and record a PayMongo refund ID for a specific payment item (or the next pending PayMongo item).
 * Does NOT hold database locks during the external PayMongo API call.
 */
function sf_refund_record_paymongo(
    mysqli $conn,
    int $requestId,
    string $submittedRefundId,
    string $actor,
    ?int $itemId = null,
    ?callable $providerFetcher = null
): array {
    $submittedRefundId = trim($submittedRefundId);
    if (!preg_match('/^ref_[A-Za-z0-9]+$/D', $submittedRefundId)) {
        throw new RuntimeException('A valid PayMongo refund ID (ref_...) is required.');
    }

    // Phase A: Read & validate without holding locks during external HTTP call.
    $stmt = $conn->prepare("SELECT r.*, b.guest_name, b.guest_email, b.accommodation_name
        FROM refund_requests r
        JOIN bookings b ON b.id = r.booking_id
        WHERE r.id = ? LIMIT 1");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $refund = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$refund || !in_array((string)$refund['status'], ['approved', 'processing', 'partially_refunded', 'failed'], true)) {
        throw new RuntimeException('Refund request is not eligible for PayMongo verification.');
    }

    $items = sf_refund_ensure_items_loaded($conn, $requestId);
    $targetItem = null;
    foreach ($items as $it) {
        if ($itemId !== null && $itemId > 0) {
            if ((int)$it['id'] === $itemId) {
                $targetItem = $it;
                break;
            }
        } else {
            if (in_array((string)$it['status'], ['pending', 'failed'], true)) {
                $targetItem = $it;
                break;
            }
        }
    }

    if (!$targetItem) {
        throw new RuntimeException('No remaining uncompleted payment item was found for this refund request.');
    }
    if ((string)$targetItem['status'] === 'completed') {
        throw new RuntimeException('This payment item has already been refunded and cannot be refunded twice.');
    }
    if (!empty($targetItem['reconciliation_required']) && !empty($targetItem['provider_refund_id']) && $targetItem['provider_refund_id'] !== $submittedRefundId) {
        throw new RuntimeException('A previous PayMongo attempt requires reconciliation first. Verify the existing transaction before recording a new refund ID.');
    }
    if (!empty($targetItem['provider_refund_id']) && $targetItem['provider_refund_id'] !== $submittedRefundId) {
        throw new RuntimeException('Verify the recorded PayMongo refund and unlock a confirmed failure before entering another ID.');
    }
    if ((string)($targetItem['payment_status'] ?? '') !== 'verified') {
        throw new RuntimeException('The target payment is no longer in verified status.');
    }

    // Prevent duplicate provider refund IDs across all requests/items.
    $dupStmt = $conn->prepare('SELECT id, refund_request_id FROM refund_request_items WHERE provider_refund_id = ? AND id <> ? LIMIT 1');
    if ($dupStmt) {
        $tid = (int)$targetItem['id'];
        $dupStmt->bind_param('si', $submittedRefundId, $tid);
        $dupStmt->execute();
        $dup = $dupStmt->get_result()->fetch_assoc();
        $dupStmt->close();
        if ($dup) {
            throw new RuntimeException('This PayMongo refund ID has already been recorded on another refund item.');
        }
    }

    $expectedPaymentId = (string)($targetItem['provider_payment_id'] ?: ($targetItem['transaction_id'] ?? ''));
    $expectedCentavos = sf_refund_to_centavos($targetItem['refund_amount']);
    $paymentAmtCentavos = sf_refund_to_centavos($targetItem['payment_amount']);
    if (!preg_match('/^pay_[A-Za-z0-9]+$/D', $expectedPaymentId) || $expectedCentavos < 100 || $expectedCentavos > $paymentAmtCentavos) {
        throw new RuntimeException('The stored PayMongo payment ID or refund amount for this payment item is invalid.');
    }

    // Phase B: External provider verification (NO DB transaction/locks held!).
    $fetcher = $providerFetcher ?? static fn(string $refId): array => PayMongoService::retrieveRefund($refId);
    $provider = $fetcher($submittedRefundId);

    if (empty($provider['success'])) {
        $isTimeout = !empty($provider['is_timeout']) || ($provider['error_type'] ?? '') === 'timeout';
        $httpStatus = isset($provider['http_status']) ? (int)$provider['http_status'] : null;
        $errMsg = (string)($provider['error'] ?? 'Could not verify PayMongo refund.');

        if ($isTimeout) {
            // Timeout: mark reconciliation_required, do NOT mark confirmed failed and do NOT refund payment.
            $conn->begin_transaction();
            try {
                $lockedReq = sf_refund_lock_paymongo_attempt($conn, $requestId, $targetItem);
                $tid = (int)$targetItem['id'];
                $iupd = $conn->prepare("UPDATE refund_request_items SET provider_refund_id = COALESCE(provider_refund_id, ?), reconciliation_required = 1, attempt_count = attempt_count + 1, last_attempt_at = NOW(), failure_reason = ? WHERE id = ? AND status <> 'completed'");
                $iupd->bind_param('ssi', $submittedRefundId, $errMsg, $tid);
                $iupd->execute();
                $iupd->close();

                $rollup = sf_refund_recompute_parent_state($conn, $requestId, (int)$lockedReq['booking_id']);

                sf_refund_log_attempt($conn, $requestId, $tid, 'paymongo', 'record_paymongo', 'timeout', $actor, $submittedRefundId, null, $httpStatus, $errMsg);
                sf_refund_log_history($conn, $requestId, $tid, $lockedReq['status'], $rollup['status'], $actor, 'admin', 'PayMongo timeout — reconciliation required before retry: ' . $errMsg);
                $conn->commit();
            } catch (Throwable $e) {
                try { $conn->rollback(); } catch (Throwable $ignored) {}
                throw $e;
            }
            return [
                'success'                 => false,
                'reconciliation_required' => true,
                'status'                  => $rollup['status'],
                'booking'                 => $refund,
                'refund_id'               => $submittedRefundId,
                'item_amount'             => (float)$targetItem['refund_amount'],
                'item_id'                 => (int)$targetItem['id'],
                'message'                 => 'PayMongo timed out. Reconciliation is required before retrying to prevent duplicate payouts.',
            ];
        }

        sf_refund_log_attempt($conn, $requestId, (int)$targetItem['id'], 'paymongo', 'record_paymongo', 'rejected', $actor, $submittedRefundId, null, $httpStatus, $errMsg);
        throw new RuntimeException($errMsg);
    }

    $resource = $provider['data'] ?? [];
    $attributes = $resource['attributes'] ?? [];
    $providerRefundId = (string)($resource['id'] ?? '');
    $providerStatus = strtolower((string)($attributes['status'] ?? ''));
    $providerPaymentId = (string)($attributes['payment_id'] ?? '');
    $providerAmount = (int)($attributes['amount'] ?? 0);
    $providerCurrency = strtoupper((string)($attributes['currency'] ?? ''));
    $providerFailReason = (string)($attributes['failure_reason'] ?? $attributes['notes'] ?? 'PayMongo reported that this refund failed.');

    if ($providerRefundId !== $submittedRefundId
        || $providerPaymentId !== $expectedPaymentId
        || $providerAmount !== $expectedCentavos
        || $providerCurrency !== 'PHP'
        || !in_array($providerStatus, ['pending', 'processing', 'succeeded', 'failed'], true)) {
        sf_refund_log_attempt($conn, $requestId, (int)$targetItem['id'], 'paymongo', 'record_paymongo', 'mismatch', $actor, $submittedRefundId, $providerStatus, (int)($provider['http_status'] ?? 200), 'PayMongo refund attributes did not match expected payment/amount/currency.');
        throw new RuntimeException('PayMongo returned refund details that do not match this payment item (expected payment ' . $expectedPaymentId . ' and PHP ' . number_format($expectedCentavos / 100, 2) . ').');
    }

    // Phase C: Commit verified provider state inside a short transaction with FOR UPDATE locks.
    $conn->begin_transaction();
    try {
        $lockedReq = sf_refund_lock_paymongo_attempt($conn, $requestId, $targetItem);
        $prevReqStatus = (string)$lockedReq['status'];

        $tid = (int)$targetItem['id'];
        $lockedItem = $targetItem;

        $itemNewStatus = match ($providerStatus) {
            'succeeded' => 'completed',
            'failed'    => 'failed',
            default     => 'processing',
        };
        $itemRefundedAmt = $itemNewStatus === 'completed' ? (float)$lockedItem['refund_amount'] : 0.00;
        $itemFailure = $itemNewStatus === 'failed' ? $providerFailReason : null;
        $compSql = $itemNewStatus === 'completed' ? 'NOW()' : 'NULL';

        $iupd = $conn->prepare("UPDATE refund_request_items
            SET status = ?, refund_method = 'paymongo', refunded_amount = ?, provider_refund_id = ?, provider_status = ?,
                failure_reason = ?, reconciliation_required = 0, attempt_count = attempt_count + 1, last_attempt_at = NOW(), completed_at = {$compSql}
            WHERE id = ? AND status <> 'completed'");
        $iupd->bind_param('sdsssi', $itemNewStatus, $itemRefundedAmt, $providerRefundId, $providerStatus, $itemFailure, $tid);
        $iupd->execute();
        if ($iupd->affected_rows !== 1) {
            $iupd->close();
            throw new RuntimeException('Refund item status changed before it could be saved.');
        }
        $iupd->close();

        // Store primary paymongo_refund_id on refund_requests if not set yet (backward compatibility).
        if (empty($lockedReq['paymongo_refund_id'])) {
            $prupd = $conn->prepare('UPDATE refund_requests SET paymongo_refund_id = ?, paymongo_status = ? WHERE id = ? AND paymongo_refund_id IS NULL');
            $prupd->bind_param('ssi', $providerRefundId, $providerStatus, $requestId);
            $prupd->execute();
            $prupd->close();
        }

        // Only mark the specific payment as 'refunded' when its refund actually SUCCEEDED.
        if ($itemNewStatus === 'completed') {
            $pid = (int)$lockedItem['payment_id'];
            $bid = (int)$lockedReq['booking_id'];
            $pay = $conn->prepare("UPDATE payments SET status = 'refunded' WHERE id = ? AND booking_id = ? AND status = 'verified'");
            $pay->bind_param('ii', $pid, $bid);
            $pay->execute();
            if ($pay->affected_rows !== 1) {
                $pay->close();
                throw new RuntimeException('Payment #' . $pid . ' could not be marked refunded.');
            }
            $pay->close();
        }

        $rollup = sf_refund_recompute_parent_state($conn, $requestId, (int)$lockedReq['booking_id']);
        $newReqStatus = (string)$rollup['status'];

        sf_refund_log_attempt($conn, $requestId, $tid, 'paymongo', 'record_paymongo', $itemNewStatus, $actor, $providerRefundId, $providerStatus, (int)($provider['http_status'] ?? 200), $itemFailure, json_encode($attributes, JSON_UNESCAPED_SLASHES));
        sf_refund_log_history($conn, $requestId, $tid, $prevReqStatus, $newReqStatus, $actor, 'admin', "PayMongo refund {$providerRefundId} for payment #{$lockedItem['payment_id']} verified as {$providerStatus}.");

        $bookingRef = 'REF-' . str_pad((string)$lockedReq['booking_id'], 3, '0', STR_PAD_LEFT);
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $logAction = match ($itemNewStatus) {
            'completed' => 'PayMongo Refund Verified (Succeeded)',
            'failed'    => 'PayMongo Refund Failed',
            default     => 'PayMongo Refund Processing',
        };
        $logDetails = "{$bookingRef} item #{$tid} (Payment #{$lockedItem['payment_id']}): {$providerRefundId} -> {$providerStatus}. Overall status: {$newReqStatus}.";
        $log = $conn->prepare('INSERT INTO activity_logs (admin_username, action, details, ip_address) VALUES (?, ?, ?, ?)');
        if ($log) {
            $log->bind_param('ssss', $actor, $logAction, $logDetails, $ip);
            $log->execute();
            $log->close();
        }

        $conn->commit();

        return [
            'success'            => true,
            'refund_id'          => $providerRefundId,
            'provider_status'    => $providerStatus,
            'item_id'            => $tid,
            'item_status'        => $itemNewStatus,
            'item_amount'        => (float)$lockedItem['refund_amount'],
            'status'             => $newReqStatus,
            'refunded_amount'    => $rollup['refunded_amount'],
            'outstanding_amount' => $rollup['outstanding_amount'],
            'booking'            => $refund,
            'message'            => match ($itemNewStatus) {
                'completed' => $newReqStatus === 'completed'
                    ? 'PayMongo verified all payment refunds as succeeded.'
                    : 'Payment refund succeeded. Other payments still need processing.',
                'failed' => 'PayMongo reported that this payment refund failed. Verify the failure before retrying.',
                default => 'PayMongo is processing this payment refund.',
            },
        ];
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
}

// Do not apply a stale provider response after a retry, another sync or an approval change.
function sf_refund_lock_paymongo_attempt(mysqli $conn, int $requestId, array $item): array
{
    $stmt = $conn->prepare('SELECT id, booking_id, status, paymongo_refund_id FROM refund_requests WHERE id=? FOR UPDATE');
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $request = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$request || !in_array($request['status'], ['approved', 'processing', 'partially_refunded', 'failed'], true)) {
        throw new RuntimeException('The request is no longer eligible for PayMongo verification.');
    }
    $stmt = $conn->prepare('SELECT * FROM refund_request_items WHERE id=? AND refund_request_id=? FOR UPDATE');
    $stmt->bind_param('ii', $item['id'], $requestId);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    foreach (['status', 'provider_refund_id', 'attempt_count', 'payment_id', 'provider_payment_id', 'refund_amount'] as $field) {
        if (!$current || $current[$field] !== $item[$field]) {
            throw new RuntimeException('This payment changed during verification. Refresh the request before continuing.');
        }
    }
    return $request;
}

/**
 * Sync / reconcile existing PayMongo refund item(s) for a refund request.
 * Handles processing -> completed / partially_refunded / failed, and resolves timeout reconciliation flags.
 */
function sf_refund_sync_paymongo(
    mysqli $conn,
    int $requestId,
    string $actor,
    ?int $itemId = null,
    ?callable $providerFetcher = null
): array {
    $stmt = $conn->prepare("SELECT r.*, b.guest_name, b.guest_email, b.accommodation_name
        FROM refund_requests r
        JOIN bookings b ON b.id = r.booking_id
        WHERE r.id = ? LIMIT 1");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $refund = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$refund || !in_array((string)$refund['status'], ['processing', 'partially_refunded', 'failed', 'approved'], true)) {
        throw new RuntimeException('No processing or reconcilable PayMongo refund was found.');
    }

    $items = sf_refund_ensure_items_loaded($conn, $requestId);
    $toSync = [];
    foreach ($items as $it) {
        if ($itemId !== null && $itemId > 0) {
            if ((int)$it['id'] === $itemId) {
                $toSync[] = $it;
            }
        } elseif (!empty($it['provider_refund_id']) && in_array((string)$it['status'], ['processing', 'failed', 'pending'], true)) {
            $toSync[] = $it;
        }
    }

    if (empty($toSync)) {
        throw new RuntimeException('No PayMongo refund transaction ID is recorded to verify yet.');
    }

    $lastResult = null;
    foreach ($toSync as $it) {
        if (empty($it['provider_refund_id'])) {
            continue;
        }
        $lastResult = sf_refund_record_paymongo($conn, $requestId, (string)$it['provider_refund_id'], $actor, (int)$it['id'], $providerFetcher);
    }

    if ($lastResult === null) {
        throw new RuntimeException('No PayMongo refund transaction ID is recorded to verify.');
    }
    return $lastResult;
}

/**
 * Prepare a failed/timed-out item for retry ONLY after verifying the previous provider transaction
 * did not succeed or stay pending. Prevents duplicate payouts!
 */
function sf_refund_prepare_retry(
    mysqli $conn,
    int $requestId,
    int $itemId,
    string $actor,
    ?callable $providerFetcher = null
): array {
    $items = sf_refund_ensure_items_loaded($conn, $requestId);
    $target = null;
    foreach ($items as $it) {
        if ((int)$it['id'] === $itemId) {
            $target = $it;
            break;
        }
    }
    if (!$target) {
        throw new RuntimeException('Refund item not found.');
    }
    if ((string)$target['status'] === 'completed') {
        throw new RuntimeException('This payment item is already completed and cannot be retried.');
    }

    if (empty($target['provider_refund_id'])) {
        throw new RuntimeException('No previous PayMongo refund is recorded for this payment.');
    }
    // Recheck the stored ID. A previous failure can resolve to pending or succeeded.
    $sync = sf_refund_record_paymongo($conn, $requestId, $target['provider_refund_id'], $actor, $itemId, $providerFetcher);
    if (($sync['item_status'] ?? '') !== 'failed') {
        return [
            'can_retry' => false,
            'verification' => $sync,
            'item_id' => $itemId,
            'item_status' => $sync['item_status'] ?? null,
            'reconciliation_required' => !empty($sync['reconciliation_required']),
            'status' => $sync['status'],
            'message' => ($sync['item_status'] ?? '') === 'processing'
                ? 'Previous PayMongo refund is still processing. Retry is blocked to prevent duplicate payouts.'
                : $sync['message'],
        ];
    }
    // Clear only the attempt just verified, never a newer failure.
    $conn->begin_transaction();
    try {
        $rrow = $conn->prepare('SELECT booking_id, status FROM refund_requests WHERE id = ? FOR UPDATE');
        $rrow->bind_param('i', $requestId);
        $rrow->execute();
        $req = $rrow->get_result()->fetch_assoc();
        $rrow->close();
        if (!$req || !in_array($req['status'], ['failed', 'processing', 'partially_refunded'], true)) {
            throw new RuntimeException('This request is no longer eligible for retry.');
        }
        $stmt = $conn->prepare("UPDATE refund_request_items
            SET status = 'pending', provider_refund_id = NULL, provider_status = NULL, failure_reason = NULL
            WHERE id = ? AND refund_request_id = ? AND status = 'failed' AND provider_refund_id = ?
              AND provider_status = 'failed' AND reconciliation_required = 0 AND attempt_count = ?");
        $attempt = (int)$target['attempt_count'] + 1;
        $stmt->bind_param('iisi', $itemId, $requestId, $target['provider_refund_id'], $attempt);
        $stmt->execute();
        if ($stmt->affected_rows !== 1) {
            throw new RuntimeException('The payment changed before retry could be unlocked.');
        }
        $stmt->close();

        // Keep the old reference in the attempts log, not on the active card.
        $clear = $conn->prepare('UPDATE refund_requests SET paymongo_refund_id=NULL, paymongo_status=NULL WHERE id=? AND paymongo_refund_id=?');
        $clear->bind_param('is', $requestId, $target['provider_refund_id']);
        $clear->execute();
        $clear->close();

        sf_refund_log_history($conn, $requestId, $itemId, (string)$req['status'], (string)$req['status'], $actor, 'admin', "Verified previous failure for item #{$itemId}; unlocked for retry.");
        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        throw $e;
    }

    return [
        'can_retry' => true,
        'item_id'   => $itemId,
        'status'    => (string)($req['status'] ?? 'failed'),
        'message'   => 'Previous failure verified. You may now record a new PayMongo refund ID for this remaining payment item.',
    ];
}

/**
 * Complete a manual GCash refund across all remaining eligible items of a refund request.
 * Prevents duplicate transfer references, preserves atomicity, and marks all refunded payments cleanly.
 */
function sf_refund_complete_manual_gcash(
    mysqli $conn,
    int $requestId,
    string $reference,
    string $receiptPath,
    string $notes,
    string $actor,
    string $confirmationHash,
    string $confirmationExpires
): array {
    $reference = strtoupper(trim($reference));
    if (!preg_match('/^[A-Z0-9][A-Z0-9 -]{5,99}$/', $reference)) {
        throw new RuntimeException('Enter a valid GCash transfer reference.');
    }

    $conn->begin_transaction();
    try {
        // Explicit duplicate transfer reference check before update.
        $dup = $conn->prepare('SELECT refund_request_id FROM manual_refund_details WHERE transfer_reference = ? AND refund_request_id <> ? LIMIT 1');
        $dup->bind_param('si', $reference, $requestId);
        $dup->execute();
        if ($dup->get_result()->fetch_assoc()) {
            $dup->close();
            throw new RuntimeException('This GCash transfer reference has already been used for another refund.');
        }
        $dup->close();

        $stmt = $conn->prepare("SELECT r.id, r.booking_id, r.payment_id, r.net_refund, r.status, b.guest_name, b.guest_email
            FROM refund_requests r
            JOIN manual_refund_details d ON d.refund_request_id = r.id
            JOIN bookings b ON b.id = r.booking_id
            WHERE r.id = ? AND r.status = 'details_submitted' AND d.submitted_at IS NOT NULL
            FOR UPDATE");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $refund = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$refund) {
            throw new RuntimeException('Submitted manual refund details were not found or already processed.');
        }

        $detail = $conn->prepare('UPDATE manual_refund_details SET transfer_reference = ?, receipt_path = ?, processed_by = ?, processed_at = NOW(), notes = ?, confirmation_token_hash = ?, confirmation_token_expires_at = ?, guest_confirmed_at = NULL WHERE refund_request_id = ? AND processed_at IS NULL');
        $detail->bind_param('ssssssi', $reference, $receiptPath, $actor, $notes, $confirmationHash, $confirmationExpires, $requestId);
        $detail->execute();
        if ($detail->affected_rows !== 1) {
            $detail->close();
            throw new RuntimeException('This refund was already processed.');
        }
        $detail->close();

        $items = sf_refund_ensure_items_loaded($conn, $requestId);
        $bid = (int)$refund['booking_id'];
        $completedPaymentIds = [];

        if (!empty($items)) {
            $iupd = $conn->prepare("UPDATE refund_request_items SET status = 'completed', refund_method = 'manual_gcash', refunded_amount = refund_amount, transfer_reference = ?, reconciliation_required = 0, attempt_count = attempt_count + 1, last_attempt_at = NOW(), completed_at = NOW() WHERE id = ? AND status <> 'completed'");
            $pupd = $conn->prepare("UPDATE payments SET status = 'refunded' WHERE id = ? AND booking_id = ? AND status = 'verified'");
            foreach ($items as $it) {
                if ((string)$it['status'] === 'completed') {
                    continue;
                }
                $tid = (int)$it['id'];
                $pid = (int)$it['payment_id'];
                $iupd->bind_param('si', $reference, $tid);
                $iupd->execute();
                if ($iupd->affected_rows !== 1) {
                    throw new RuntimeException('Failed to complete refund item #' . $tid . '.');
                }
                $pupd->bind_param('ii', $pid, $bid);
                $pupd->execute();
                if ($pupd->affected_rows !== 1) {
                    throw new RuntimeException('Payment #' . $pid . ' could not be marked refunded.');
                }
                $completedPaymentIds[] = $pid;
            }
            $iupd->close();
            $pupd->close();
            $rollup = sf_refund_recompute_parent_state($conn, $requestId, $bid);
        } else {
            $extraSet = sf_refund_column_exists($conn, 'refund_requests', 'outstanding_amount')
                ? ', refunded_amount = net_refund, outstanding_amount = 0.00'
                : '';
            $statusUpd = $conn->prepare("UPDATE refund_requests SET status = 'completed', completed_at = NOW(){$extraSet} WHERE id = ? AND status = 'details_submitted'");
            $statusUpd->bind_param('i', $requestId);
            $statusUpd->execute();
            if ($statusUpd->affected_rows !== 1) {
                $statusUpd->close();
                throw new RuntimeException('Refund request could not be completed.');
            }
            $statusUpd->close();

            $bookUpd = $conn->prepare("UPDATE bookings SET refund_status = 'completed', status = CASE WHEN status IN ('Pending', 'Pending Payment', 'Confirmed') THEN 'Cancelled' ELSE status END, cancelled_at = CASE WHEN status IN ('Pending', 'Pending Payment', 'Confirmed') AND cancelled_at IS NULL THEN NOW() ELSE cancelled_at END WHERE id = ?");
            $bookUpd->bind_param('i', $bid);
            $bookUpd->execute();
            $bookUpd->close();

            $payUpd = $conn->prepare("UPDATE payments SET status = 'refunded' WHERE id = ? AND booking_id = ? AND status = 'verified'");
            $pid = (int)$refund['payment_id'];
            $payUpd->bind_param('ii', $pid, $bid);
            $payUpd->execute();
            if ($payUpd->affected_rows !== 1) {
                $payUpd->close();
                throw new RuntimeException('The payment could not be marked refunded.');
            }
            $payUpd->close();
            $completedPaymentIds[] = $pid;
            $rollup = ['status' => 'completed', 'refunded_amount' => (float)$refund['net_refund'], 'outstanding_amount' => 0.0];
        }

        sf_refund_log_attempt($conn, $requestId, null, 'manual_gcash', 'complete_manual', 'completed', $actor, $reference, 'succeeded', null, null, null);
        sf_refund_log_history($conn, $requestId, null, 'details_submitted', 'completed', $actor, 'admin', 'Manual GCash transfer completed (Ref: ' . $reference . ', payments: ' . implode(', ', $completedPaymentIds) . ').');

        $conn->commit();

        $refund['completed_payment_ids'] = $completedPaymentIds;
        $refund['rollup'] = $rollup;
        return $refund;
    } catch (Throwable $e) {
        try {
            $conn->rollback();
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
}

/**
 * Build complete guest portal refund summary, eligibility, breakdown, and timeline for My Booking.
 */
function sf_refund_get_booking_portal_summary(mysqli $conn, array $booking): array
{
    $bookingId = (int)($booking['id'] ?? 0);
    $bkStatus = (string)($booking['status'] ?? '');
    $caps = sf_refund_schema_capabilities($conn);
    $breakdown = sf_refund_calculate_booking_breakdown($conn, $booking);

    $requests = [];
    if ($bookingId > 0) {
        $extraCols = $caps['overhaul_cols']
            ? ', r.total_paid_amount, r.previously_refunded_amount, r.refunded_amount, r.outstanding_amount, r.policy_name, r.policy_refund_percentage, r.failure_reason, r.reconciliation_required'
            : '';
        $manualSelect = $caps['manual_details_table']
            ? ', d.gcash_account_name, d.gcash_mobile, d.transfer_reference, d.submitted_at AS details_submitted_at, d.processed_at AS manual_processed_at, d.guest_confirmed_at, d.token_expires_at'
            : '';
        $manualJoin = $caps['manual_details_table'] ? 'LEFT JOIN manual_refund_details d ON d.refund_request_id = r.id' : '';
        $stmt = $conn->prepare("SELECT r.id, r.booking_id, r.status, r.reason, r.refund_amount, r.refund_fee, r.net_refund, r.rejection_reason, r.paymongo_refund_id, r.paymongo_status, r.requested_at, r.approved_at, r.completed_at{$extraCols}{$manualSelect}
            FROM refund_requests r
            {$manualJoin}
            WHERE r.booking_id = ?
            ORDER BY r.id DESC");
        if ($stmt) {
            $stmt->bind_param('i', $bookingId);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $row['items'] = $caps['items_table'] ? sf_refund_get_items($conn, (int)$row['id']) : [];
                $row['status'] = sf_refund_guest_status($row);
                $row['gcash_mobile_masked'] = !empty($row['gcash_mobile']) ? sf_refund_mask_mobile((string)$row['gcash_mobile']) : null;
                $requests[] = $row;
            }
            $stmt->close();
        }
    }

    $latestRequest = $requests[0] ?? null;
    $activeRequest = null;
    foreach ($requests as $req) {
        if (in_array((string)$req['status'], SF_REFUND_ACTIVE_STATUSES, true)) {
            $activeRequest = $req;
            break;
        }
    }

    $timeline = [];
    if ($latestRequest && $caps['history_table']) {
        $hstmt = $conn->prepare('SELECT from_status, to_status, actor, actor_role, note, created_at FROM refund_status_history WHERE refund_request_id = ? ORDER BY created_at ASC, id ASC');
        if ($hstmt) {
            $rid = (int)$latestRequest['id'];
            $hstmt->bind_param('i', $rid);
            $hstmt->execute();
            $hres = $hstmt->get_result();
            while ($hrow = $hres->fetch_assoc()) {
                if ($hrow['to_status'] === 'completed' && $latestRequest['status'] !== 'completed') {
                    continue;
                }
                $timeline[] = $hrow;
            }
            $hstmt->close();
        }
    }

    // Refund eligibility:
    // - Never allowed for Checked In or Checked Out.
    // - Allowed for Cancelled (if eligible under cancelled_at policy) and pre-arrival Pending/Confirmed bookings with verified payment > 0.
    // - Never allowed if an active request exists or if remaining refundable amount < 0.01.
    $statusAllowsRefund = in_array($bkStatus, ['Pending Payment', 'Pending', 'Confirmed', 'Cancelled'], true);
    $hasRemainingRefund = $breakdown['eligible_refund_centavos'] >= 1;
    $hasRefundToken = !empty($booking['cancellation_token']);
    $canRequestRefund = $statusAllowsRefund && $hasRemainingRefund && $hasRefundToken && ($activeRequest === null);

    $refundedAmount = $latestRequest && isset($latestRequest['refunded_amount'])
        ? max((float)$latestRequest['refunded_amount'], (float)$breakdown['previously_refunded'])
        : (float)$breakdown['previously_refunded'];
    $outstandingRefund = $latestRequest && in_array((string)$latestRequest['status'], SF_REFUND_ACTIVE_STATUSES, true)
        ? (isset($latestRequest['outstanding_amount']) ? (float)$latestRequest['outstanding_amount'] : max(0.0, (float)$latestRequest['net_refund'] - $refundedAmount))
        : (!$latestRequest && $canRequestRefund ? (float)$breakdown['eligible_refund'] : 0.0);

    $partialProgress = null;
    if ($latestRequest && !empty($latestRequest['items'])) {
        $totalItems = count($latestRequest['items']);
        $completedItems = 0;
        foreach ($latestRequest['items'] as $it) {
            if (($it['status'] ?? '') === 'completed') {
                $completedItems++;
            }
        }
        $partialProgress = [
            'completed_items' => $completedItems,
            'total_items'     => $totalItems,
            'percent'         => $totalItems > 0 ? (int)round(($completedItems / $totalItems) * 100) : 0,
        ];
    }

    return [
        'breakdown'            => $breakdown,
        'policy'               => $breakdown['policy'],
        'can_request_refund'   => $canRequestRefund,
        'status_allows_refund' => $statusAllowsRefund,
        'active_request'       => $activeRequest,
        'latest_request'       => $latestRequest,
        'requests'             => $requests,
        'timeline'             => $timeline,
        'total_paid'           => (float)$breakdown['total_paid'],
        'refundable_amount'    => $latestRequest ? (float)$latestRequest['net_refund'] : (float)$breakdown['eligible_refund'],
        'deductions'           => $latestRequest ? (float)$latestRequest['refund_fee'] : (float)$breakdown['refund_fee'],
        'refunded_amount'      => round($refundedAmount, 2),
        'outstanding_refund'   => round($outstandingRefund, 2),
        'partial_progress'     => $partialProgress,
    ];
}
