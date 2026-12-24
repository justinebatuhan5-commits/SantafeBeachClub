<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../backend/services/refund_service.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if ($argc === 1) {
    echo "Fixture helper only. Run node tests/guest-refund-e2e.cjs <disposable MariaDB port>.\n";
    exit;
}
$port = filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
if (!$port || !isset($argv[2])) {
    throw new InvalidArgumentException('Explicit fixture port and action required.');
}
$db = new mysqli('127.0.0.1', 'root', '', '', $port);
if (!str_contains(strtolower($db->query('SELECT @@datadir')->fetch_row()[0]), 'sf-fixture-')) {
    throw new RuntimeException('Expected a disposable MariaDB data directory.');
}
$action = $argv[2];
if (in_array($action, ['staff', 'expire'], true)
    && (session_save_path() !== '.' || !str_starts_with(basename(getcwd()), 'sf-guest-')
        || realpath(dirname(getcwd())) !== realpath(sys_get_temp_dir()))) {
    throw new RuntimeException('Fixture sessions require the isolated browser test directory.');
}
if ($action === 'seed') {
    $db->query('CREATE DATABASE sf_guest_e2e CHARACTER SET utf8mb4');
    $db->select_db('sf_guest_e2e');
    foreach (glob(__DIR__ . '/../backend/database/migrations/*.php') as $path) {
        if (preg_match('/request_schema|balance_deadline|refund|booking_quote|admin_session_security|private_files_storage/', basename($path))) {
            (require $path)($db);
        }
    }
    $db->query("INSERT INTO bookings (id, guest_name,guest_email,accommodation_name,check_in,check_out,guests_count,
        status,cancellation_token,checkin_token,quoted_total)
        VALUES (501,'Fixture Guest','guest@example.test','Fixture Villa','2099-07-10','2099-07-12',2,
        'Confirmed',LOWER(REPLACE(UUID(),'-','')),LOWER(REPLACE(UUID(),'-','')),5000)");
    $db->query("INSERT INTO payments (booking_id,guest_name,amount,payment_method,transaction_id,status,paid_at)
        VALUES (501,'Fixture Guest',2000,'PayMongo Card','pay_down','verified',NOW()),
               (501,'Fixture Guest',3000,'PayMongo Card','pay_balance','verified',NOW())");
    if (($argv[3] ?? '') === 'gcash') {
        $db->query("UPDATE payments SET payment_method='GCash QR' WHERE booking_id=501");
    }
    exit;
}
$db->select_db('sf_guest_e2e');
if ($action === 'staff') {
    require_once __DIR__ . '/../backend/helpers/admin_session_helper.php';
    session_start();
    $_SESSION['admin_logged_in'] = true;
    $_SESSION['admin_role'] = 'admin';
    $_SESSION['admin_username'] = 'Fixture Admin';
    admin_session_register($db, 1, 'admin', 'Fixture Admin');
    echo session_id();
    session_write_close();
    exit;
}
if ($action === 'expire') {
    if (!preg_match('/^[a-zA-Z0-9,-]+$/D', $argv[3])) {
        throw new RuntimeException('Invalid fixture session');
    }
    session_id($argv[3]);
    session_start();
    if (($_SESSION['guest_booking']['booking']['id'] ?? 0) != 501) {
        throw new RuntimeException('Expected verified fixture session');
    }
    $_SESSION['guest_booking_verified_at'] = time() - 1801;
    session_write_close();
    exit;
}
$rows = $db->query("SELECT r.id,r.status,r.net_refund,b.status AS booking FROM refund_requests r
    JOIN bookings b ON b.id=r.booking_id WHERE r.booking_id=501")->fetch_all(MYSQLI_ASSOC);
if (count($rows) !== 1 || $rows[0]['booking'] !== 'Cancelled' || (float)$rows[0]['net_refund'] !== 5000.0) {
    throw new RuntimeException('Expected one combined cancellation and refund');
}
$id = (int)$rows[0]['id'];
$items = sf_refund_get_items($db, $id);
if (count($items) !== 2) {
    throw new RuntimeException('Expected separate refund items');
}
if ($action === 'declined') {
    if ($rows[0]['status'] !== 'rejected' || array_column($items, 'status') !== ['cancelled','cancelled']
        || array_column($items, 'payment_status') !== ['verified','verified']
        || $db->query("SELECT id FROM refund_requests WHERE outstanding_amount<>0 OR refunded_amount<>0 OR completed_at IS NOT NULL")->num_rows
        || $db->query("SELECT file_key FROM private_files")->num_rows
        || $db->query("SELECT id FROM refund_status_history WHERE to_status='rejected'")->num_rows !== 1) {
        throw new RuntimeException('Expected one decision with no payouts or receipt');
    }
    exit;
}
if ($action === 'confirmed') {
    $details = $db->query("SELECT * FROM manual_refund_details WHERE refund_request_id=$id")->fetch_assoc();
    if (empty($details['guest_confirmed_at']) || $details['confirmation_token_hash'] !== null
        || !$details['ownership_confirmed'] || !$details['email_verified_at']
        || $details['transfer_reference'] !== 'MOCK-501'
        || $db->query("SELECT id FROM payments WHERE booking_id=501 AND status='refunded'")->num_rows !== 2
        || $db->query("SELECT file_key FROM private_files WHERE mime_type='image/png'")->num_rows !== 1
        || $db->query("SELECT title FROM notifications WHERE booking_id=501 AND title='Guest Confirmed Refund Receipt'")->num_rows !== 1) {
        throw new RuntimeException('Expected one confirmed manual payout and private receipt');
    }
    exit;
}
if ($action === 'inspect') {
    echo json_encode([
        'payments' => array_column($items, 'payment_status'),
        'totals' => $db->query("SELECT refunded_amount, outstanding_amount FROM refund_requests WHERE id=$id")->fetch_assoc(),
    ], JSON_THROW_ON_ERROR);
    exit;
}
throw new RuntimeException('Unknown fixture action');
