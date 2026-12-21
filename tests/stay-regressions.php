<?php
// CLI only. Use a disposable loopback MariaDB instance with a fresh data directory.
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit("Usage: php tests/stay-regressions.php PORT\n");
require_once __DIR__ . '/../backend/helpers/room_status_helper.php';
require_once __DIR__ . '/../backend/helpers/balance_payment_helper.php';
require_once __DIR__ . '/../backend/helpers/walkin_helper.php';
require_once __DIR__ . '/../backend/controllers/checkout_controller.php';

session_start();
function log_activity(...$args): void {}
function expectStay(bool $ok, string $case): void {
    if (!$ok) throw new RuntimeException($case);
    echo "PASS $case\n";
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'root', '', '', (int)$argv[1]);
if (!str_contains($db->query('SELECT @@datadir')->fetch_row()[0], 'sf-fixture-')) {
    throw new RuntimeException('Requires a disposable sf-fixture- database directory');
}
$db->query('CREATE DATABASE sf_test');
$db->select_db('sf_test');
$db->query("CREATE TABLE bookings (id INT AUTO_INCREMENT PRIMARY KEY, room_id INT, room_type_id INT,
    guest_name TEXT, guest_email TEXT, guest_phone TEXT, guest_country TEXT, guest_type TEXT,
    check_in DATE, check_out DATE, guests_count INT, accommodation_name TEXT, eta TEXT, status TEXT,
    payment_method TEXT, checkin_token TEXT, cancellation_token TEXT, promo_code TEXT, balance_status TEXT,
    balance_due_at DATETIME, balance_grace_expires_at DATETIME, balance_paid_at DATETIME) ENGINE=InnoDB");
$migrate = require __DIR__ . '/../backend/database/migrations/202612210001_booking_quote.php';
$migrate($db);
$migrate($db);
$db->query("CREATE TABLE rooms (id INT PRIMARY KEY, name TEXT, type TEXT, status TEXT, price_per_night DECIMAL(12,2)) ENGINE=InnoDB");
$db->query("INSERT INTO rooms VALUES (1,'Room 101','standard_room','ready',1000)");
$db->query("CREATE TABLE room_types (id INT, name TEXT)");
$db->query("CREATE TABLE payments (id INT AUTO_INCREMENT PRIMARY KEY, booking_id INT, guest_name TEXT,
    guest_email TEXT, amount DECIMAL(12,2), payment_method TEXT, transaction_id TEXT, status TEXT,
    accounting_status TEXT DEFAULT 'deferred', amount_tendered DECIMAL(12,2), change_amount DECIMAL(12,2)) ENGINE=InnoDB");
$db->query("CREATE TABLE notifications (title TEXT, message TEXT, type TEXT, booking_id INT)");
$db->query("CREATE TABLE booking_discounts (booking_id INT, total_centavos INT)");
$db->query("CREATE TABLE settings (setting_key TEXT, setting_value TEXT)");
$db->query("INSERT INTO settings VALUES ('property_timezone','Asia/Manila'),('balance_due_hours_before_checkin','30')");
$db->query("CREATE TABLE pricing_rules (is_active INT, room_type TEXT, rule_type TEXT, days_of_week TEXT,
    start_date DATE, end_date DATE, adjustment_type TEXT, adjustment_value INT, title TEXT)");
$db->query("INSERT INTO pricing_rules VALUES (1,'all','weekend','6',NULL,NULL,'percent',10,'Saturday'),
    (1,'all','date_range',NULL,'2030-01-05','2030-01-06','flat',50,'Season')");
$db->query("CREATE TABLE promotions (code TEXT,title TEXT,is_active INT,valid_from DATE,valid_until DATE,
    usage_limit INT,discount_type TEXT,discount_value INT)");
$db->query("INSERT INTO promotions VALUES ('SAVE','SAVE',1,'2000-01-01','2099-01-01',NULL,'percent',10)");
$price = calculateStayPricing($db, 'standard_room','2030-01-05','2030-01-07','SAVE',3,1);
$quote = $price['total_amount'];
expectStay($quote == 2610 && $price['deposit_amount'] == 1305, 'weekend, seasonal rate, extra adult and promotion');
$db->query("INSERT INTO bookings (room_id, check_in, check_out, eta, status, quoted_total)
    VALUES (1,'2030-01-05','2030-01-07','15:00','Confirmed',$quote),(NULL,'2030-02-01','2030-02-02',NULL,'Pending',NULL)");
$db->query("INSERT INTO payments (booking_id,amount,status) VALUES (1,1305,'verified'),(1,100,'verified'),(1,500,'pending'),(1,90,'refunded')");
$db->query("UPDATE rooms SET price_per_night=9999");
expectStay(sf_booking_financials($db,1)['balance_due'] == 1205, 'rate edit does not change quote, only verified payments count');
expectStay(sf_refresh_balance_status($db,2)['balance_status'] === 'quote_review', 'missing quote requires review');
$db->query("INSERT INTO booking_discounts VALUES (2,123456)");
expectStay(sf_booking_financials($db,2)['balance_due'] == 1234.56, 'historical discount quote');
$now = new DateTimeImmutable('2030-01-02 12:00', new DateTimeZone('Asia/Manila'));
foreach (['2030-01-02','2030-01-05'] as $date) {
    $due = sf_balance_deadlines($db,$date,'15:00')['due'];
    $sameDay = $date === $now->format('Y-m-d');
    $stay = calculateStayPricing($db,'standard_room',$date,date('Y-m-d',strtotime("$date +1 day")), eta:'15:00', now:$now);
    expectStay(($due < $now) === $sameDay && $due->format('H:i e') === '09:00 Asia/Manila'
        && $stay['deposit_amount'] == ($sameDay ? $stay['total_amount'] : $stay['total_amount']/2)
        && $stay['remaining_balance'] == ($sameDay ? 0 : $stay['total_amount']/2), "configured payment schedule for $date");
}
$cutoff = new DateTimeImmutable('2030-01-04 09:00:00', new DateTimeZone('Asia/Manila'));
foreach ([-1, 0, 1] as $seconds) {
    $instant = $cutoff->modify("$seconds seconds");
    $quoteAtTime = calculateStayPricing($db,'standard_room','2030-01-05','2030-01-07','SAVE',3,1,0,'15:00',$instant);
    $full = $seconds > 0;
    expectStay($quoteAtTime['full_payment'] === $full
        && $quoteAtTime['deposit_amount'] == round($quoteAtTime['total_amount'] / ($full ? 1 : 2), 2)
        && $quoteAtTime['balance_deadline'] === 'Jan 4, 2030 9:00 AM Asia/Manila', "checkout at cutoff offset $seconds seconds");
}
expectStay(!sf_checkout_terms($db,'2030-01-05','18:00',$instant)['full'], 'later ETA moves the cutoff');
expectStay(sf_initial_centavos(10001,false) === 5001 && sf_initial_centavos(10001,true) === 10001, 'centavo rounding');
sf_initialize_balance_deadline($db,1);
$db->query("UPDATE settings SET setting_value='24' WHERE setting_key='balance_due_hours_before_checkin'");
sf_initialize_balance_deadline($db,1);
expectStay(sf_balance_deadline_label($db,sf_booking_financials($db,1)) === 'Jan 4, 2030 9:00 AM Asia/Manila','saved deadline remains stable');
$walk = fn($from,$to) => sf_create_walkin($db,['guest_name'=>'Fixture','room_id'=>1,'check_in'=>$from,'check_out'=>$to,'amount_tendered'=>50000]);
foreach (['Pending Payment','Pending','Confirmed','Checked In'] as $state) {
    $db->query("UPDATE bookings SET status='$state' WHERE id=1");
    try { $walk('2030-01-04','2030-01-06'); throw new RuntimeException('Overlap accepted'); }
    catch (DomainException $e) { expectStay(str_contains($e->getMessage(),'booked'),"overlap against $state"); }
}
$walk('2030-01-03','2030-01-05');
$walk('2030-01-07','2030-01-08');
expectStay((int)$db->query('SELECT COUNT(*) FROM bookings')->fetch_row()[0] === 4, 'back-to-back stays on both sides');
try { $walk('2030-01-07','2030-01-09'); throw new RuntimeException('Overlapping walk-ins accepted'); }
catch (DomainException $e) { expectStay(str_contains($e->getMessage(),'booked'),'overlapping staff walk-in'); }
$db->query("CREATE TRIGGER reject_update BEFORE UPDATE ON payments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
try { sfbc_checkout_stay($db,3); throw new RuntimeException('Accounting failure ignored'); }
catch (mysqli_sql_exception $e) { expectStay(sf_booking_financials($db,3)['status']==='Checked In','accounting failure rolls back checkout'); }
$db->query('DROP TRIGGER reject_update');
foreach ([3=>'admin_checkout',4=>'checkout'] as $id=>$route) {
    $source = file_get_contents(__DIR__ . "/../frontend/$route.php");
    expectStay(str_contains($source, "sfbc_handle_checkout_page(\$conn, '$route',"), "$route uses shared controller");
    $db->query("INSERT INTO payments (booking_id,amount,status) VALUES ($id,1,'pending'),($id,1,'refunded')");
    sfbc_checkout_stay($db,$id);
    $rows = $db->query("SELECT status FROM payments WHERE booking_id=$id AND accounting_status='earned'")->fetch_all();
    expectStay($rows === [['verified']] && sf_booking_financials($db,$id)['status']==='Checked Out', "$route earns only verified payments");
}
// Use the actual guest controller with no room_types row, so no external PDO lookup is needed.
putenv('DB_HOST=127.0.0.1');
putenv('DB_PORT=' . $argv[1]);
putenv('DB_NAME=sf_test');
require_once __DIR__ . '/../backend/controllers/booking_controller.php';
$db->query('ALTER TABLE rooms ADD room_number INT');
$db->query("INSERT INTO rooms VALUES (2,'Standard','standard_room','ready',2000,202)");
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = $_REQUEST = ['room_id'=>2,'room_type'=>'standard_room','extra_adults'=>1,'extra_children'=>2,
    'checkin'=>'2030-01-08','checkout'=>'2030-01-09','guests'=>2];
foreach ([1,2,3] as $step) {
    if ($step > 1) $_GET = $_REQUEST = ['step'=>$step];
    $view = sfbc_handle_book_page($db);
    expectStay(str_contains($view['accommodation_name'],'Room 202') && $view['extra_adults'] === 1
        && $view['extra_children'] === 2 && $view['total_amount'] == 2700, "exact room and extras at step $step");
}
function renderSchedule(array $view): string {
    extract($view);
    ob_start();
    include __DIR__ . '/../frontend/views/book/step3_payment.php';
    return ob_get_clean();
}
$advanceHtml = renderSchedule($view);
expectStay(str_contains($advanceHtml,'Pay a 50% deposit') && str_contains($advanceHtml,'Balance due ')
    && str_contains($advanceHtml,'name="reviewed_amount" value="135000"'), 'advance checkout shows 50% and deadline');
$today = sf_get_current_business_datetime($db);
$_GET = $_REQUEST = ['step'=>3,'checkin'=>$today->format('Y-m-d'),'checkout'=>$today->modify('+1 day')->format('Y-m-d')];
$lateView = sfbc_handle_book_page($db);
$lateHtml = renderSchedule($lateView);
expectStay($lateView['fullPayment'] && $lateView['deposit_amount'] == $lateView['total_amount']
    && str_contains($lateHtml,'Full payment due now') && !str_contains($lateHtml,'50% deposit')
    && !str_contains($lateHtml,'Balance due ') && str_contains($lateHtml,'data-regular="0.00"'), 'same-day checkout shows full payment and zero remaining');
require_once __DIR__ . '/../backend/helpers/csrf_helper.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = [];
$_POST = $_REQUEST = ['action'=>'confirm_booking','reviewed_amount'=>(int)round($lateView['total_amount']*50),'csrf_token'=>get_csrf_token()];
$count = $db->query('SELECT COUNT(*) FROM payments')->fetch_row()[0];
$review = sfbc_handle_book_page($db);
expectStay($review['step'] === 3 && str_contains($review['error'],'amount has changed')
    && $db->query('SELECT COUNT(*) FROM payments')->fetch_row()[0] === $count, 'stale deposit review blocked before payment creation');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = $_REQUEST = [];
require_once __DIR__ . '/../backend/controllers/invoice_controller.php';
$db->query("ALTER TABLE booking_discounts ADD category TEXT, ADD state TEXT, ADD original_centavos INT");
$db->query("ALTER TABLE payments ADD paid_at DATETIME");
$db->query("UPDATE bookings SET checkin_token='fixture' WHERE id=1");
$_SERVER['HTTP_HOST'] = 'localhost';
$_GET = ['ref'=>'REF-001','token'=>'fixture'];
foreach (['Pending','Pending Payment','Confirmed','Cancelled'] as $status) {
    $db->query("UPDATE bookings SET status='$status' WHERE id=1");
    $invoice = sfbc_handle_invoice_page($db);
    expectStay($invoice['total_amount'] == 2610 && $invoice['remaining_balance'] == 1205
        && ($invoice['qr_src'] !== '') === ($status === 'Confirmed'), "voucher balance and pass for $status");
    $pass = sf_checkin_pass(['status'=>$status,'checkin_token'=>'test'],'test');
    expectStay(str_starts_with($pass, 'data:image/png;base64,iVBOR') === ($status === 'Confirmed'), "pass visibility for $status");
}
