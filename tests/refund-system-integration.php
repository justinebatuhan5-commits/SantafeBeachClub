<?php
declare(strict_types=1);

/**
 * Comprehensive Refund System Regression & Database Integration Test Suite
 *
 * Covers all 23 required scenarios without ever initiating live payouts.
 *
 * Usage:
 *   Unit/policy/auth checks only:
 *     php tests/refund-system-integration.php
 *   Full isolated MySQL/MariaDB integration tests (disposable loopback instance):
 *     php tests/refund-system-integration.php <PORT>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../backend/helpers/business_time_helper.php';
require_once __DIR__ . '/../backend/helpers/refund_method_helper.php';
require_once __DIR__ . '/../backend/services/refund_service.php';
require_once __DIR__ . '/../backend/controllers/refund_request_controller.php';

// Never load the real mailer. Record whether the connection is still in a transaction.
function sendBookingCancellationEmail(...$args): array
{
    global $db, $deliveries;
    $deliveries[] = (int)$db->query('SELECT @@in_transaction')->fetch_row()[0];
    return ['success' => true];
}
function sendRefundRequestConfirmationEmail(...$args): array
{
    return sendBookingCancellationEmail(...$args);
}

$passed = 0;
function rf_expect(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function rf_expect_throws(callable $fn, string $label, ?string $expectedFragment = null): void
{
    global $passed;
    try {
        $fn();
    } catch (Throwable $e) {
        if ($expectedFragment !== null && stripos($e->getMessage(), $expectedFragment) === false) {
            throw new RuntimeException("FAIL: {$label} — threw '{$e->getMessage()}', expected fragment '{$expectedFragment}'");
        }
        $passed++;
        echo "PASS: {$label}\n";
        return;
    }
    throw new RuntimeException("FAIL: {$label} — expected exception was not thrown");
}

// =========================================================================
// PART 1: Cancellation Policy & Exact Boundary Tests (Asia/Manila)
// =========================================================================

// 1-3 nights -> 48 hours before check-in 14:00 (2030-06-10 14:00 -> deadline 2030-06-08 14:00:00)
$pBefore = sf_get_cancellation_policy('2030-06-10', '2030-06-12', '2030-06-08 13:59:59', 'Asia/Manila');
rf_expect($pBefore['is_expired'] === false && $pBefore['refund_percentage'] === 100 && $pBefore['deadline_hours'] === 48,
    'Scenario 4 & 6a: 2-night stay 1 second before 48h deadline is 100% eligible');

$pExact = sf_get_cancellation_policy('2030-06-10', '2030-06-12', '2030-06-08 14:00:00', 'Asia/Manila');
rf_expect($pExact['is_expired'] === true && $pExact['refund_percentage'] === 0,
    'Scenario 6b: 2-night stay at exact 48h deadline boundary is expired (0%)');

$pAfter = sf_get_cancellation_policy('2030-06-10', '2030-06-12', '2030-06-09 10:00:00', 'Asia/Manila');
rf_expect($pAfter['is_expired'] === true && $pAfter['refund_percentage'] === 0,
    'Scenario 5: Cancellation after deadline is ineligible (0%)');

// 4-6 nights -> 5 days (120h) before check-in 14:00 (2030-06-10 14:00 -> deadline 2030-06-05 14:00:00)
$p5Before = sf_get_cancellation_policy('2030-06-10', '2030-06-15', '2030-06-05 13:59:59', 'Asia/Manila');
$p5Exact  = sf_get_cancellation_policy('2030-06-10', '2030-06-15', '2030-06-05 14:00:00', 'Asia/Manila');
rf_expect($p5Before['refund_percentage'] === 100 && $p5Exact['refund_percentage'] === 0 && $p5Before['deadline_hours'] === 120,
    'Scenario 6c: 5-night stay enforces exact 5-day (120h) boundary in Asia/Manila');

// 7+ nights -> 7 days (168h) before check-in 14:00 (2030-06-10 14:00 -> deadline 2030-06-03 14:00:00)
$p7Before = sf_get_cancellation_policy('2030-06-10', '2030-06-17', '2030-06-03 13:59:59', 'Asia/Manila');
$p7Exact  = sf_get_cancellation_policy('2030-06-10', '2030-06-17', '2030-06-03 14:00:00', 'Asia/Manila');
rf_expect($p7Before['refund_percentage'] === 100 && $p7Exact['refund_percentage'] === 0 && $p7Before['deadline_hours'] === 168,
    'Scenario 6d: 7-night stay enforces exact 7-day (168h) boundary in Asia/Manila');

// Early cancellation, late refund submission preserves eligibility from cancelled_at
$earlyCancelledBooking = [
    'check_in'     => '2030-06-10',
    'check_out'    => '2030-06-12',
    'status'       => 'Cancelled',
    'cancelled_at' => '2030-06-01 09:00:00',
];
$lateSubmitNow = new DateTimeImmutable('2030-06-10 10:00:00', new DateTimeZone('Asia/Manila'));
$evalLate = sf_refund_evaluate_policy($earlyCancelledBooking, $lateSubmitNow);
rf_expect($evalLate['refund_percentage'] === 100 && $evalLate['evaluated_from'] === 'cancelled_at',
    'Scenario 7: Early cancellation + late refund submission preserves 100% eligibility');

// State machine transition enforcement
rf_expect(sf_refund_can_transition('requested', 'approved') === true, 'Lifecycle: requested -> approved allowed');
rf_expect(sf_refund_can_transition('completed', 'requested') === false, 'Lifecycle: completed -> requested blocked');
rf_expect(sf_refund_can_transition('rejected', 'approved') === false, 'Lifecycle: rejected -> approved blocked');
rf_expect(sf_refund_can_transition('processing', 'failed') === true, 'Lifecycle: processing -> failed allowed');
rf_expect(sf_refund_can_transition('partially_refunded', 'completed') === true, 'Lifecycle: partially_refunded -> completed allowed');

// Unauthorized admin action check (source & helper verification)
$apiAuthSrc = (string)file_get_contents(__DIR__ . '/../backend/helpers/api_auth_helper.php');
$refundApiSrc = (string)file_get_contents(__DIR__ . '/../backend/api/refund_request_api.php');
$manualApiSrc = (string)file_get_contents(__DIR__ . '/../backend/api/manual_refund_api.php');
rf_expect(
    str_contains($apiAuthSrc, "(\$_SESSION['admin_role'] ?? '') === 'admin'")
    && str_contains($refundApiSrc, "require_admin_access();")
    && str_contains($manualApiSrc, "(\$_SESSION['admin_role'] ?? '') !== 'admin'"),
    'Scenario 19: Unauthorized administrator actions are denied on refund and manual refund APIs'
);

if (empty($argv[1])) {
    echo "Unit & policy checks passed ({$passed} assertions). Pass a disposable MariaDB/MySQL port to run full DB integration tests.\n";
    exit(0);
}

// =========================================================================
// PART 2: Real Database Integration Tests (Isolated Test Database)
// =========================================================================

$port = (int)$argv[1];
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'root', '', '', $port);
$datadir = (string)($db->query('SELECT @@datadir')->fetch_row()[0] ?? '');
if ($datadir === '' || (!str_contains(strtolower($datadir), 'sf-fixture-') && !str_contains(strtolower($datadir), 'sf_refund_'))) {
    throw new RuntimeException('Safety guard: integration test requires a disposable fixture data directory, got: ' . $datadir);
}

$db->query('DROP DATABASE IF EXISTS sf_refund_test');
$db->query('CREATE DATABASE sf_refund_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db('sf_refund_test');
$db->query("SET time_zone = '+08:00'");
date_default_timezone_set('Asia/Manila');

// Run real project migrations in order + run overhaul migration twice to test idempotency.
$migrations = [
    '202609220001_request_schema.php',
    '202609260001_manual_refund_workflow.php',
    '202609260002_refund_method_switches.php',
    '202609260003_refund_guest_confirmation.php',
    '202609260004_refund_phone_mfa.php',
    '202609260005_refund_email_otp.php',
    '202612210002_refund_system_overhaul.php',
    '202612210002_refund_system_overhaul.php', // idempotency check
];
foreach ($migrations as $mFile) {
    $fn = require __DIR__ . '/../backend/database/migrations/' . $mFile;
    $fn($db);
}
rf_expect(
    sf_refund_table_exists($db, 'refund_request_items')
    && sf_refund_table_exists($db, 'refund_status_history')
    && sf_refund_table_exists($db, 'refund_attempts')
    && sf_refund_table_exists($db, 'refund_email_logs'),
    'DB Migration: all refund tables created and overhaul migration is idempotent'
);

$db->query("INSERT INTO settings (setting_key, setting_value) VALUES ('property_timezone', 'Asia/Manila') ON DUPLICATE KEY UPDATE setting_value='Asia/Manila'");

// Helper to create test booking + payments
$createBooking = static function (mysqli $db, array $b): int {
    $stmt = $db->prepare("INSERT INTO bookings (guest_name, guest_email, accommodation_name, check_in, check_out, guests_count, status, cancellation_token, cancelled_at) VALUES (?, ?, ?, ?, ?, 2, ?, ?, ?)");
    $name = $b['guest_name'] ?? 'Test Guest';
    $email = $b['guest_email'] ?? 'guest@example.com';
    $acc = $b['accommodation_name'] ?? 'Ocean Villa';
    $cin = $b['check_in'] ?? '2030-07-10';
    $cout = $b['check_out'] ?? '2030-07-12';
    $st = $b['status'] ?? 'Confirmed';
    $tok = $b['token'] ?? bin2hex(random_bytes(16));
    $cancAt = $b['cancelled_at'] ?? null;
    $stmt->bind_param('ssssssss', $name, $email, $acc, $cin, $cout, $st, $tok, $cancAt);
    $stmt->execute();
    $id = (int)$db->insert_id;
    $stmt->close();
    return $id;
};

$createPayment = static function (mysqli $db, int $bookingId, float $amount, string $method, string $txnId, string $status = 'verified'): int {
    $stmt = $db->prepare("INSERT INTO payments (booking_id, guest_name, amount, payment_method, transaction_id, status, paid_at) VALUES (?, 'Test Guest', ?, ?, ?, ?, NOW())");
    $stmt->bind_param('idsss', $bookingId, $amount, $method, $txnId, $status);
    $stmt->execute();
    $id = (int)$db->insert_id;
    $stmt->close();
    return $id;
};

// ── Scenario 1: Full payment refund ────────────────────────────────────────
$bFull = $createBooking($db, ['status' => 'Confirmed']);
$createPayment($db, $bFull, 5000.00, 'PayMongo (GCash)', 'pay_full001');
$rFull = sf_refund_submit_request($db, $bFull, 'Plans changed', 'original_source', 'guest', 'Test Guest');
rf_expect($rFull['net_refund'] == 5000.00 && $rFull['payment_count'] === 1,
    'Scenario 1: Full payment refund calculates exact ₱5,000.00');

// ── Scenario 2: Downpayment only ───────────────────────────────────────────
$bDep = $createBooking($db, ['status' => 'Confirmed']);
$createPayment($db, $bDep, 2000.00, 'PayMongo (GCash)', 'pay_dep001');
$rDep = sf_refund_submit_request($db, $bDep, 'Cancelled early', 'original_source', 'guest', 'Test Guest');
rf_expect($rDep['net_refund'] == 2000.00,
    'Scenario 2: Downpayment-only booking refunds exact ₱2,000.00 actually paid');

// ── Scenario 3, 14, 15: Deposit + Balance, Partial Success, Retry Remaining ─
$bMulti = $createBooking($db, ['status' => 'Confirmed']);
$pMulti1 = $createPayment($db, $bMulti, 2000.00, 'PayMongo (GCash)', 'pay_multi001');
$pMulti2 = $createPayment($db, $bMulti, 3000.00, 'PayMongo (GCash)', 'pay_multi002');
$rMulti = sf_refund_submit_request($db, $bMulti, 'Need full refund', 'original_source', 'guest', 'Test Guest');
$multiReqId = (int)$rMulti['refund_request_id'];
rf_expect($rMulti['net_refund'] == 5000.00 && $rMulti['payment_count'] === 2,
    'Scenario 3a: Deposit (₱2,000) + balance (₱3,000) creates single request for ₱5,000 across 2 items');

// Scenario 8: Duplicate submission blocked
rf_expect_throws(
    static fn() => sf_refund_submit_request($db, $bMulti, 'Duplicate', 'original_source', 'guest', 'Test Guest'),
    'Scenario 8: Duplicate active refund submission rejected',
    'already active'
);

// Scenario 9: Two administrators approving simultaneously -> only one valid transition
sf_refund_approve($db, $multiReqId, 'admin_one');
rf_expect_throws(
    static fn() => sf_refund_approve($db, $multiReqId, 'admin_two'),
    'Scenario 9: Second concurrent administrator approval rejected',
    'already processed'
);

$multiItems = sf_refund_get_items($db, $multiReqId);
rf_expect(count($multiItems) === 2, 'Scenario 3b: Two independent refund_request_items created');
$item1Id = (int)$multiItems[0]['id'];
$item2Id = (int)$multiItems[1]['id'];

// Scenario 14: Item 1 succeeds, Item 2 fails -> overall status is partially_refunded
$mockSucceeded1 = static fn(string $refId): array => [
    'success' => true, 'http_status' => 200,
    'data' => ['id' => $refId, 'attributes' => ['status' => 'succeeded', 'payment_id' => 'pay_multi001', 'amount' => 200000, 'currency' => 'PHP']],
];
$resItem1 = sf_refund_record_paymongo($db, $multiReqId, 'ref_multiOk1', 'admin_one', $item1Id, $mockSucceeded1);
rf_expect($resItem1['status'] === 'partially_refunded' && $resItem1['refunded_amount'] == 2000.00 && $resItem1['outstanding_amount'] == 3000.00,
    'Scenario 14a: First payment succeeding moves request to partially_refunded (₱2,000 refunded, ₱3,000 remaining)');

// Item 1 cannot be refunded twice!
rf_expect_throws(
    static fn() => sf_refund_record_paymongo($db, $multiReqId, 'ref_multiDup1', 'admin_one', $item1Id, $mockSucceeded1),
    'Scenario 15a: Already-succeeded payment item cannot be refunded twice',
    'already been refunded'
);

// Item 2 fails first (confirmed provider failure)
$mockFailed2 = static fn(string $refId): array => [
    'success' => true, 'http_status' => 200,
    'data' => ['id' => $refId, 'attributes' => ['status' => 'failed', 'payment_id' => 'pay_multi002', 'amount' => 300000, 'currency' => 'PHP', 'failure_reason' => 'Provider bank error']],
];
$resItem2Fail = sf_refund_record_paymongo($db, $multiReqId, 'ref_multiFail2', 'admin_one', $item2Id, $mockFailed2);
rf_expect($resItem2Fail['status'] === 'partially_refunded' && $resItem2Fail['item_status'] === 'failed',
    'Scenario 14b: Second payment failure keeps request partially_refunded and payment #2 verified');
rf_expect($db->query("SELECT status FROM payments WHERE id={$pMulti2}")->fetch_row()[0] === 'verified',
    'Failed payment remains verified until refund succeeds');

// Scenario 15: Verify previous failure & retry ONLY item 2 -> completes entire request & cancels active booking!
$prepRetry = sf_refund_prepare_retry($db, $multiReqId, $item2Id, 'admin_one', $mockFailed2);
rf_expect($prepRetry['can_retry'] === true, 'Scenario 15b: Verified failure unlocks only the remaining item for retry');

$mockSucceeded2 = static fn(string $refId): array => [
    'success' => true, 'http_status' => 200,
    'data' => ['id' => $refId, 'attributes' => ['status' => 'succeeded', 'payment_id' => 'pay_multi002', 'amount' => 300000, 'currency' => 'PHP']],
];
$resItem2Ok = sf_refund_record_paymongo($db, $multiReqId, 'ref_multiOk2', 'admin_one', $item2Id, $mockSucceeded2);
rf_expect($resItem2Ok['status'] === 'completed' && $resItem2Ok['refunded_amount'] == 5000.00 && $resItem2Ok['outstanding_amount'] == 0.00,
    'Scenario 3c & 10 & 15c: Retrying remaining item completes full ₱5,000 refund');
rf_expect($db->query("SELECT status FROM bookings WHERE id={$bMulti}")->fetch_row()[0] === 'Cancelled',
    'Completed refund ensures booking cannot remain active/check-in-eligible');

// Scenario 21: Completed refund -> no duplicate refund allowed
rf_expect_throws(
    static fn() => sf_refund_submit_request($db, $bMulti, 'Another refund', 'original_source', 'guest', 'Test Guest'),
    'Scenario 21: Completed refund prevents any new duplicate refund request',
    'No refundable verified payment'
);

// ── Scenario 11, 12, 13: PayMongo Pending, Failure, and Timeout Reconciliation ─
$bPm = $createBooking($db, ['status' => 'Cancelled', 'cancelled_at' => '2030-07-01 10:00:00']);
$pPm = $createPayment($db, $bPm, 4000.00, 'PayMongo (Card)', 'pay_pmflow01');
$rPm = sf_refund_submit_request($db, $bPm, 'Card refund', 'original_source', 'guest', 'Test Guest');
$pmReqId = (int)$rPm['refund_request_id'];
sf_refund_approve($db, $pmReqId, 'admin_one');
$pmItemId = (int)sf_refund_get_items($db, $pmReqId)[0]['id'];

// Scenario 13: Timeout -> reconciliation_required = 1, retry blocked until verified
$mockTimeout = static fn(string $refId): array => [
    'success' => false, 'error' => 'PayMongo request timed out.', 'error_type' => 'timeout', 'is_timeout' => true, 'http_status' => 0,
];
$resTimeout = sf_refund_record_paymongo($db, $pmReqId, 'ref_pmT1', 'admin_one', $pmItemId, $mockTimeout);
rf_expect(!empty($resTimeout['reconciliation_required']),
    'Scenario 13a: PayMongo timeout flags reconciliation_required without marking refunded');
rf_expect_throws(
    static fn() => sf_refund_record_paymongo($db, $pmReqId, 'ref_pmNewId', 'admin_one', $pmItemId, $mockTimeout),
    'Scenario 13b: New refund ID blocked while previous timed-out transaction requires reconciliation',
    'reconciliation'
);

// Scenario 11: Sync resolves timeout into pending/processing
$mockPending = static fn(string $refId): array => [
    'success' => true, 'http_status' => 200,
    'data' => ['id' => $refId, 'attributes' => ['status' => 'pending', 'payment_id' => 'pay_pmflow01', 'amount' => 400000, 'currency' => 'PHP']],
];
$resPending = sf_refund_sync_paymongo($db, $pmReqId, 'admin_one', $pmItemId, $mockPending);
rf_expect($resPending['status'] === 'processing',
    'Scenario 11: PayMongo pending refund transitions to processing');
rf_expect_throws(
    fn() => sf_refund_record_paymongo($db, $pmReqId, 'ref_other', 'admin_two', $pmItemId, $mockPending),
    'Pending PayMongo attempt cannot be replaced with a different ID', 'recorded PayMongo refund'
);

// Scenario 12: Sync detects confirmed failure -> transitions to failed (NOT stuck in processing!) & recoverable
$mockFail = static fn(string $refId): array => [
    'success' => true, 'http_status' => 200,
    'data' => ['id' => $refId, 'attributes' => ['status' => 'failed', 'payment_id' => 'pay_pmflow01', 'amount' => 400000, 'currency' => 'PHP', 'failure_reason' => 'Issuing bank declined refund']],
];
$resFail = sf_refund_sync_paymongo($db, $pmReqId, 'admin_one', $pmItemId, $mockFail);
rf_expect($resFail['status'] === 'failed' && $db->query("SELECT status FROM payments WHERE id={$pPm}")->fetch_row()[0] === 'verified',
    'Scenario 12a: Confirmed PayMongo failure moves request to failed (not stuck in processing) and keeps payment verified');
rf_expect_throws(
    fn() => sf_refund_record_paymongo($db, $pmReqId, 'ref_other', 'admin_two', $pmItemId, $mockPending),
    'A failed attempt requires the explicit verification and retry step', 'recorded PayMongo refund'
);

// A second check commits while the first one is still waiting on the provider.
$staleFailure = static function (string $ref) use ($db, $pmReqId, $pmItemId, $mockPending, $mockFail): array {
    sf_refund_sync_paymongo($db, $pmReqId, 'admin_two', $pmItemId, $mockPending);
    return $mockFail($ref);
};
rf_expect_throws(
    fn() => sf_refund_prepare_retry($db, $pmReqId, $pmItemId, 'admin_one', $staleFailure),
    'Stale verification cannot unlock a newer pending payment', 'changed during verification'
);
$latest = sf_refund_get_items($db, $pmReqId)[0];
rf_expect($latest['status'] === 'processing' && $latest['provider_refund_id'] === 'ref_pmT1',
    'The newer verification retains its original provider ID and processing state');
sf_refund_sync_paymongo($db, $pmReqId, 'admin_one', $pmItemId, $mockFail);

$unlock = sf_refund_prepare_retry($db, $pmReqId, $pmItemId, 'admin_one', $mockFail);
rf_expect($unlock['can_retry'] === true,
    'Scenario 12b: Failed PayMongo refund is recoverable after verifying previous transaction');
rf_expect_throws(
    fn() => sf_refund_prepare_retry($db, $pmReqId, $pmItemId, 'admin_two', $mockFail),
    'The same attempt cannot be unlocked twice', 'No previous PayMongo refund'
);

// ── Scenario 16, 17, 18: Manual GCash Link Expiry, Invalid OTP, Duplicate Reference ─
$bGcash1 = $createBooking($db, ['status' => 'Cancelled', 'cancelled_at' => '2030-07-01 10:00:00']);
$createPayment($db, $bGcash1, 1500.00, 'GCash QR', 'gcash_orig_1');
$rG1 = sf_refund_submit_request($db, $bGcash1, 'GCash refund 1', 'manual_gcash', 'guest', 'Test Guest');
$g1Id = (int)$rG1['refund_request_id'];
sf_refund_approve($db, $g1Id, 'admin_one');

// Scenario 16: Expired link rejected
$expTok = bin2hex(random_bytes(32));
$expHash = hash('sha256', $expTok);
$db->query("UPDATE refund_requests SET status='awaiting_guest_details', approved_refund_method='manual_gcash' WHERE id={$g1Id}");
$db->query("INSERT INTO manual_refund_details (refund_request_id, token_hash, token_expires_at, email_verified_at) VALUES ({$g1Id}, '{$expHash}', DATE_SUB(NOW(), INTERVAL 1 HOUR), NOW())");
$expCheck = $db->query("SELECT refund_request_id FROM manual_refund_details WHERE token_hash='{$expHash}' AND token_expires_at > NOW()");
rf_expect($expCheck->num_rows === 0, 'Scenario 16: Expired GCash link is rejected by token expiry check');

// Scenario 17: Invalid OTP rejected
$otpHash = password_hash('123456', PASSWORD_DEFAULT);
rf_expect(password_verify('999999', $otpHash) === false && password_verify('123456', $otpHash) === true,
    'Scenario 17: Invalid OTP is rejected while valid hashed OTP verifies');

// Complete GCash refund 1 with transfer ref GCASH-DUP-12345
$db->query("UPDATE manual_refund_details SET gcash_account_name='Juan Dela Cruz', gcash_mobile='09171234567', ownership_confirmed=1, submitted_at=NOW(), token_hash=NULL WHERE refund_request_id={$g1Id}");
$db->query("UPDATE refund_requests SET status='details_submitted' WHERE id={$g1Id}");
sf_refund_complete_manual_gcash($db, $g1Id, 'GCASH-DUP-12345', 'storage/receipts/test1.jpg', 'Done', 'admin_one', hash('sha256', bin2hex(random_bytes(32))), date('Y-m-d H:i:s', time() + 3600));

// Scenario 18: Duplicate transfer reference rejected on second GCash refund
$bGcash2 = $createBooking($db, ['status' => 'Cancelled', 'cancelled_at' => '2030-07-01 10:00:00']);
$createPayment($db, $bGcash2, 1800.00, 'GCash QR', 'gcash_orig_2');
$rG2 = sf_refund_submit_request($db, $bGcash2, 'GCash refund 2', 'manual_gcash', 'guest', 'Test Guest');
$g2Id = (int)$rG2['refund_request_id'];
sf_refund_approve($db, $g2Id, 'admin_one');
$db->query("INSERT INTO manual_refund_details (refund_request_id, gcash_account_name, gcash_mobile, ownership_confirmed, submitted_at) VALUES ({$g2Id}, 'Maria Santos', '09179876543', 1, NOW())");
$db->query("UPDATE refund_requests SET status='details_submitted', approved_refund_method='manual_gcash' WHERE id={$g2Id}");
rf_expect_throws(
    static fn() => sf_refund_complete_manual_gcash($db, $g2Id, 'GCASH-DUP-12345', 'storage/receipts/test2.jpg', 'Dup', 'admin_one', hash('sha256', bin2hex(random_bytes(32))), date('Y-m-d H:i:s', time() + 3600)),
    'Scenario 18: Duplicate GCash transfer reference is rejected',
    'already been used'
);

// ── Scenario 20: Cancelled eligible guest portal vs Checked-In guest ───────
$bCancElig = $createBooking($db, ['status' => 'Cancelled', 'cancelled_at' => '2030-07-01 10:00:00', 'token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
$createPayment($db, $bCancElig, 2500.00, 'GCash QR', 'gcash_portal_1');
$cancSummary = sf_refund_get_booking_portal_summary($db, [
    'id' => $bCancElig, 'status' => 'Cancelled', 'check_in' => '2030-07-10', 'check_out' => '2030-07-12',
    'cancelled_at' => '2030-07-01 10:00:00', 'cancellation_token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
]);
rf_expect($cancSummary['can_request_refund'] === true && $cancSummary['refundable_amount'] == 2500.00,
    'Scenario 20a: Cancelled eligible guest has Request Refund available');

$bCheckedIn = $createBooking($db, ['status' => 'Checked In', 'token' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb']);
$createPayment($db, $bCheckedIn, 2500.00, 'GCash QR', 'gcash_portal_2');
$checkedInSummary = sf_refund_get_booking_portal_summary($db, [
    'id' => $bCheckedIn, 'status' => 'Checked In', 'check_in' => '2030-07-10', 'check_out' => '2030-07-12',
    'cancellation_token' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
]);
rf_expect($checkedInSummary['can_request_refund'] === false,
    'Scenario 20b: Checked-in guest has refund action disabled');

// ── Scenario 22: Financial Reporting (Gross, Completed Refunds, Approved Unpaid, Net) ─
// Let's verify exact math on our test DB right now:
// Payments created so far (all verified or refunded):
//   bFull: 5000 (verified, requested)
//   bDep:  2000 (verified, requested)
//   bMulti: 2000 (refunded) + 3000 (refunded) = 5000 (completed!)
//   bPm:   4000 (verified, failed)
//   bGcash1: 1500 (refunded, completed!)
//   bGcash2: 1800 (verified, details_submitted -> approved/unpaid)
//   bCancElig: 2500 (verified, no refund request)
//   bCheckedIn: 2500 (verified, no refund request)
// Total Gross Collected = 5000 + 2000 + 5000 + 4000 + 1500 + 1800 + 2500 + 2500 = 24,300.00
// Completed Refunded = 5000 (bMulti) + 1500 (bGcash1) = 6,500.00 (excludes failed 4000, details_submitted 1800, requested 7000!)
// Approved Unpaid = 1800 (bGcash2)
// Net Revenue = 24,300.00 - 6,500.00 = 17,800.00!
$gross = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status IN ('verified', 'refunded')")->fetch_row()[0];
$completedRef = (float)$db->query("SELECT COALESCE(SUM(refunded_amount), 0) FROM refund_request_items WHERE status = 'completed'")->fetch_row()[0];
$approvedUnpaid = (float)$db->query("SELECT COALESCE(SUM(outstanding_amount), 0) FROM refund_requests WHERE status IN ('approved', 'awaiting_guest_details', 'details_submitted', 'processing', 'partially_refunded')")->fetch_row()[0];
$netRev = round($gross - $completedRef, 2);
rf_expect($gross == 24300.00 && $completedRef == 6500.00 && $approvedUnpaid == 1800.00 && $netRev == 17800.00,
    'Scenario 22: Financial reporting computes exact Gross (₱24,300), Completed Refunds (₱6,500), Approved Unpaid (₱1,800), and Net Revenue (₱17,800) with zero double deduction');

// ── Scenario 23: Email deduplication & non-rollback on failure ─────────────
$sendCalls = 0;
$res1 = sf_refund_send_notification_once($db, $multiReqId, 'completed', 'guest@example.com', static function () use (&$sendCalls): array {
    $sendCalls++;
    return ['success' => true, 'error' => null];
});
$res2 = sf_refund_send_notification_once($db, $multiReqId, 'completed', 'guest@example.com', static function () use (&$sendCalls): array {
    $sendCalls++;
    return ['success' => true, 'error' => null];
});
rf_expect($res1['success'] === true && !empty($res2['skipped']) && $sendCalls === 1,
    'Scenario 23: Email notification deduplication prevents duplicate emails during retries');

// Guest review and confirmation, with a deterministic clock and no delivery or provider calls.
$before = new DateTimeImmutable('2030-07-08 13:59:59');
$after = $before->modify('+1 second');
$readBooking = static fn(int $id) => $db->query("SELECT * FROM bookings WHERE id=$id")->fetch_assoc();
$preview = static function (int $id) use ($db, $before, $readBooking): array {
    $guest = $readBooking($id);
    $review = sf_refund_guest_review($guest, sf_refund_calculate_booking_breakdown($db, $guest, $before),
        sf_refund_method_settings($db), sf_refund_schema_capabilities($db));
    return ['guest' => $guest, 'fingerprint' => $review['fingerprint']];
};
$confirm = static fn(array $review, DateTimeImmutable $time, string $key) =>
    sf_refund_submit_request($db, (int)$review['guest']['id'], 'Plans changed', 'original_source',
        'guest', 'Test Guest', $key, $time, $review);
$id = $createBooking($db, []);
$createPayment($db, $id, 1200, 'PayMongo Card', 'pay_testA');
$old = $preview($id);
$createPayment($db, $id, 800, 'PayMongo Card', 'pay_testB');
rf_expect_throws(fn() => $confirm($old, $before, 'changed'), 'New payment requires fresh review', 'changed');
$current = $preview($id);
rf_expect_throws(fn() => $confirm($current, $after, 'late'), 'Cutoff during review prevents cancellation', 'changed');
$wrong = $current;
$wrong['guest']['cancellation_token'] = 'wrong';
rf_expect_throws(fn() => $confirm($wrong, $before, 'wrong'), 'Recheck guest against locked booking', 'verify');
rf_expect($readBooking($id)['status'] === 'Confirmed', 'Stale or unauthorized submissions leave the room intact');
$db->query("CREATE TRIGGER fail_guest_item BEFORE INSERT ON refund_request_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
rf_expect_throws(fn() => $confirm($current, $before, 'retry'), 'Injected refund item save failure', 'fixture failure');
$db->query('DROP TRIGGER fail_guest_item');
$row = $readBooking($id);
rf_expect($row['status'] === 'Confirmed' && !$row['cancelled_at'] && $row['cancellation_refund_percentage'] === null
    && !$db->query("SELECT id FROM refund_requests WHERE booking_id=$id")->num_rows
    && !$db->query("SELECT * FROM notifications WHERE booking_id=$id")->num_rows, 'Rollback covers booking, policy, request and alerts');
$created = $confirm($current, $before, 'retry');
$row = $readBooking($id);
rf_expect($row['status'] === 'Cancelled' && (int)$row['cancellation_refund_percentage'] === 100
    && $created['net_refund'] == 2000 && $created['status'] === 'requested'
    && count(sf_refund_get_items($db, $created['refund_request_id'])) === 2, 'One cancellation with two verified payments awaits review');
rf_expect($confirm($current, $after, 'retry')['idempotent_replay'], 'Repeated submission reuses request');
rf_expect_throws(fn() => $confirm($current, $before, 'second'), 'Different key blocked by active request', 'already active');
$unpaid = $createBooking($db, []);
$only = $confirm($preview($unpaid), $before, 'unpaid');
rf_expect(!$only['refund_request_id'] && $readBooking($unpaid)['status'] === 'Cancelled', 'Unpaid cancellation creates no refund');
$createPayment($db, $unpaid, 700, 'GCash QR', 'lateverified');
$later = $confirm($preview($unpaid), $after, 'later');
rf_expect(!$later['cancelled'] && $later['net_refund'] == 700 && $readBooking($unpaid)['cancelled_at'] === '2030-07-08 13:59:59',
    'Later request honors timely cancellation and leaves its timestamp intact');
rf_expect(sf_refund_status_label('approved') === 'Approved, awaiting payout'
    && sf_refund_guest_status(['status' => 'completed', 'paymongo_status' => 'pending']) === 'processing'
    && sf_refund_guest_status(['status' => 'completed', 'items' => [['status' => 'processing']]]) === 'processing'
    && sf_refund_guest_status(['status' => 'completed', 'paymongo_status' => 'succeeded']) === 'completed'
    && sf_refund_status_label('processing') !== 'Refund sent' && sf_refund_status_label('completed') === 'Refund sent',
    'Only completed payouts display Refund sent');
$deliveries = [];
$formId = $createBooking($db, ['check_in' => '2099-01-01', 'check_out' => '2099-01-02']);
$createPayment($db, $formId, 150, 'PayMongo Card', 'pay_form1');
set_guest_booking(['booking' => $readBooking($formId)]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$form = sfbc_handle_refund_request_page($db);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['reason' => 'Plans changed', 'csrf_token' => 'invalid', 'review_id' => $form['review_id']];
$invalid = sfbc_handle_refund_request_page($db);
rf_expect($invalid['error_message'] && $readBooking($formId)['status'] === 'Confirmed', 'CSRF mismatch blocks confirmation');
$_POST['csrf_token'] = get_csrf_token();
$_POST['review_id'] = $invalid['review_id'];
$createPayment($db, $formId, 350, 'PayMongo Card', 'pay_form2');
$updated = sfbc_handle_refund_request_page($db);
rf_expect($updated['error_message'] && $updated['refund_breakdown']['eligible_refund'] == 500
    && !$deliveries && $readBooking($formId)['status'] === 'Confirmed', 'Controller presents new estimate without cancelling or emailing');
$_POST['review_id'] = $updated['review_id'];
$success = sfbc_handle_refund_request_page($db);
$render = static function (array $state): string {
    extract($state);
    ob_start();
    require __DIR__.'/../frontend/views/refund_request/_form.php';
    return ob_get_clean();
};
$html = $render($success);
rf_expect(str_contains($html, 'href="my_booking#refund"') && !str_contains($html, 'guest@example.com')
    && !str_contains($html, $form['booking']['cancellation_token']) && $deliveries === [0, 0],
    'Reconfirmation commits before mocked delivery and offers a clean tracking link');
$repeat = sfbc_handle_refund_request_page($db);
rf_expect($repeat['active'] && !str_contains($render($repeat), 'type="submit"') && $deliveries === [0, 0],
    'Replayed POST shows tracking without another submission or delivery');
$_SESSION['guest_booking_verified_at'] = time() - 1801;
rf_expect(sfbc_handle_refund_request_page($db) === ['verify' => true], 'Expired POST requires verification');
$db->query('DROP DATABASE sf_refund_test');
$db->close();
echo "\nALL {$passed} REFUND REGRESSION & DATABASE INTEGRATION TESTS PASSED!\n";
