<?php
declare(strict_types=1);

/**
 * Self-contained PHP CLI HTTP & unit test for balance payment and discount portal guards.
 *
 * Exercises:
 * 1. HTTP runtime behavior of frontend/balance_payment.php and frontend/discount_booking.php
 *    under offline DB (503 safe handling without fatal errors) and, when a local DB is
 *    reachable, live HTTP 404/200 responses for missing/invalid tokens.
 * 2. In-process (zero-DB) controller tests for backend/controllers/balance_payment_controller.php
 *    and backend/controllers/discount_booking_controller.php (missing/invalid token, quote_review,
 *    token fragment bootstrap, and missing session token 403).
 * 3. Helper edge cases in backend/helpers/balance_payment_helper.php (overdue vs on-time
 *    deadline math, zero/negative balance clamping, status transitions).
 * 4. Discount portal token fragment link generation and expired hold guard checks in
 *    backend/services/discount_service.php.
 *
 * Usage:
 *   php tests/balance-payment-http.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$passed = 0;

function bp_expect(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function bp_free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("Unable to allocate ephemeral port: {$errstr} ({$errno})");
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $pos = strrpos($name, ':');
    if ($pos === false) {
        throw new RuntimeException("Unexpected socket name: {$name}");
    }
    return (int)substr($name, $pos + 1);
}

/**
 * @param array<string, string> $envOverrides
 * @return array{proc: resource, pipes: array<int, resource>, port: int}
 */
function bp_start_server(string $docroot, array $envOverrides): array
{
    $port = bp_free_port();
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    foreach ($envOverrides as $k => $v) {
        $env[$k] = $v;
    }

    $cmd = [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($cmd, $descriptors, $pipes, $docroot, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start PHP built-in HTTP server');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($conn)) {
            fclose($conn);
            return ['proc' => $proc, 'pipes' => $pipes, 'port' => $port];
        }
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $stderr = stream_get_contents($pipes[2]);
            proc_close($proc);
            throw new RuntimeException("PHP server exited prematurely: {$stderr}");
        }
        usleep(50000);
    }

    proc_terminate($proc);
    proc_close($proc);
    throw new RuntimeException("Timed out waiting for PHP server on 127.0.0.1:{$port}");
}

/**
 * @param array{proc: resource, pipes: array<int, resource>, port: int} $server
 */
function bp_stop_server(array $server): void
{
    @proc_terminate($server['proc']);
    foreach ($server['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            @fclose($pipe);
        }
    }
    @proc_close($server['proc']);
}

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function bp_http_get(int $port, string $path): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'timeout' => 5,
            'follow_location' => 0,
        ],
    ]);

    $url = "http://127.0.0.1:{$port}{$path}";
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException("HTTP request failed: GET {$url}");
    }

    $respHeaders = $http_response_header ?? [];
    $status = 0;
    $parsedHeaders = [];
    foreach ($respHeaders as $i => $line) {
        if ($i === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int)$m[1];
            continue;
        }
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $k = strtolower(trim(substr($line, 0, $colon)));
            $v = trim(substr($line, $colon + 1));
            $parsedHeaders[$k] = $v;
        }
    }

    return [
        'status' => $status,
        'headers' => $parsedHeaders,
        'body' => $raw,
    ];
}

function bp_assert_no_php_fatal(string $body, string $label): void
{
    $hasFatal = (bool)preg_match('/\b(Fatal error|Parse error|Uncaught (?:Error|Exception|Throwable)|Stack trace:)\b/i', $body);
    bp_expect(!$hasFatal, "{$label}: no PHP fatal/parse/uncaught error in response");
}

/**
 * Run a short PHP script in an isolated CLI subprocess so header()/http_response_code()/exit()
 * in controllers can be asserted cleanly without affecting the parent test runner.
 *
 * @return array{exit_code: int, stdout: string, stderr: string}
 */
function bp_run_php_isolated(string $docroot, string $code): array
{
    $cmd = [PHP_BINARY, '-d', 'display_errors=1', '-r', $code];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, $docroot);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn isolated PHP process');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    return [
        'exit_code' => $exitCode,
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
}

/**
 * Minimal zero-DB mysqli/mysqli_stmt/mysqli_result mocks for unit-testing helper & controller
 * logic without a MySQL server.
 */
class BpMockResult
{
    /** @var array<int, array<string, mixed>> */
    private array $rows;
    private int $index = 0;

    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    /** @return array<string, mixed>|null */
    public function fetch_assoc(): ?array
    {
        if (!isset($this->rows[$this->index])) {
            return null;
        }
        return $this->rows[$this->index++];
    }

    /** @return array<int, mixed>|null */
    public function fetch_row(): ?array
    {
        $assoc = $this->fetch_assoc();
        return $assoc === null ? null : array_values($assoc);
    }
}

class BpMockStmt
{
    /** @var callable */
    private $executor;
    private string $sql;
    /** @var array<int, mixed> */
    private array $params = [];
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    public function __construct(string $sql, callable $executor)
    {
        $this->sql = $sql;
        $this->executor = $executor;
    }

    public function bind_param(string $types, mixed &...$vars): bool
    {
        $this->params = [];
        foreach ($vars as $v) {
            $this->params[] = $v;
        }
        return true;
    }

    public function execute(): bool
    {
        $res = ($this->executor)($this->sql, $this->params);
        $this->rows = is_array($res) ? $res : [];
        return true;
    }

    public function get_result(): BpMockResult
    {
        return new BpMockResult($this->rows);
    }

    public function close(): true
    {
        return true;
    }
}

class BpMockMysqli extends mysqli
{
    /** @var callable */
    private $handler;
    /** @var array<int, array{sql: string, params: array<int, mixed>}> */
    public array $queries = [];

    public function __construct(callable $handler)
    {
        // Intentionally skip parent::__construct() so no TCP/socket DB connection is made.
        $this->handler = $handler;
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query): BpMockStmt|false
    {
        return new BpMockStmt($query, function (string $sql, array $params): array {
            $this->queries[] = ['sql' => $sql, 'params' => $params];
            $out = ($this->handler)($sql, $params);
            return is_array($out) ? $out : [];
        });
    }

    #[\ReturnTypeWillChange]
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): BpMockResult|bool
    {
        $this->queries[] = ['sql' => $query, 'params' => []];
        $out = ($this->handler)($query, []);
        if (is_array($out)) {
            return new BpMockResult($out);
        }
        return true;
    }
}

$docroot = realpath(__DIR__ . '/..');
if ($docroot === false) {
    throw new RuntimeException('Unable to resolve repository root');
}

// =========================================================================
// 1. HTTP runtime tests against frontend/balance_payment.php & discount_booking.php
//    with unreachable DB (zero-DB CI mode -> safe 503 without fatal errors)
// =========================================================================
$offlineServer = bp_start_server($docroot, [
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '65500',
    'DB_USER' => 'root',
    'DB_PASS' => '',
    'DB_NAME' => 'santafe_beach_club',
]);

try {
    $resMissing = bp_http_get($offlineServer['port'], '/frontend/balance_payment.php');
    bp_expect($resMissing['status'] === 503, 'Offline DB balance_payment.php (missing token) returns 503');
    bp_expect(str_contains($resMissing['body'], 'MySQL Database Offline'), 'Offline DB balance_payment.php renders safe offline page');
    bp_assert_no_php_fatal($resMissing['body'], 'Offline DB balance_payment.php (missing token)');

    $resInvalid = bp_http_get($offlineServer['port'], '/frontend/balance_payment.php?token=invalid-token-value');
    bp_expect($resInvalid['status'] === 503, 'Offline DB balance_payment.php (invalid token) returns 503');
    bp_assert_no_php_fatal($resInvalid['body'], 'Offline DB balance_payment.php (invalid token)');

    $resDiscount = bp_http_get($offlineServer['port'], '/frontend/discount_booking.php?token=invalid');
    bp_expect($resDiscount['status'] === 503, 'Offline DB discount_booking.php (invalid token) returns 503');
    bp_assert_no_php_fatal($resDiscount['body'], 'Offline DB discount_booking.php (invalid token)');
} finally {
    bp_stop_server($offlineServer);
}

// Gated live-DB HTTP test: only runs if local MySQL is reachable on 3307 or 3306
$liveDbAvailable = false;
foreach ([3307, 3306] as $probePort) {
    $sock = @fsockopen('127.0.0.1', $probePort, $errno, $errstr, 0.25);
    if (is_resource($sock)) {
        fclose($sock);
        $liveDbAvailable = true;
        break;
    }
}

if ($liveDbAvailable) {
    $liveServer = bp_start_server($docroot, []);
    try {
        $resLiveMissing = bp_http_get($liveServer['port'], '/frontend/balance_payment.php');
        if ($resLiveMissing['status'] === 404) {
            bp_expect(
                str_contains($resLiveMissing['body'], 'This balance-payment link is invalid or the booking is no longer active.'),
                'Live DB balance_payment.php (missing token) returns 404 with safe error message'
            );
            bp_assert_no_php_fatal($resLiveMissing['body'], 'Live DB balance_payment.php (missing token)');

            $resLiveInvalid = bp_http_get($liveServer['port'], '/frontend/balance_payment.php?token=not-a-valid-token');
            bp_expect($resLiveInvalid['status'] === 404, 'Live DB balance_payment.php (invalid token) returns 404');
            bp_assert_no_php_fatal($resLiveInvalid['body'], 'Live DB balance_payment.php (invalid token)');

            $resLiveDiscountBootstrap = bp_http_get($liveServer['port'], '/frontend/discount_booking.php');
            bp_expect(
                $resLiveDiscountBootstrap['status'] === 200
                && str_contains($resLiveDiscountBootstrap['body'], 'discount-access.js'),
                'Live DB discount_booking.php (no booking id) serves fragment access bootstrap'
            );

            $resLiveDiscountBadTok = bp_http_get($liveServer['port'], '/frontend/discount_booking.php?token=invalid');
            bp_expect(
                $resLiveDiscountBadTok['status'] === 404
                && str_contains($resLiveDiscountBadTok['body'], 'This private booking link is invalid.'),
                'Live DB discount_booking.php (invalid token) returns 404'
            );
        } else {
            echo "SKIP: Live MySQL port open but DB bootstrap returned HTTP {$resLiveMissing['status']}\n";
        }
    } finally {
        bp_stop_server($liveServer);
    }
} else {
    echo "SKIP: Local MySQL not running; gated live-DB HTTP checks skipped cleanly for CI\n";
}

// =========================================================================
// 2. Zero-DB isolated controller tests for balance_payment_controller.php
//    and discount_booking_controller.php
// =========================================================================
$mockBootstrap = <<<'PHP'
class BpIsoResult {
    private array $rows;
    private int $idx = 0;
    public function __construct(array $rows) { $this->rows = array_values($rows); }
    public function fetch_assoc(): ?array { return $this->rows[$this->idx++] ?? null; }
}
class BpIsoStmt {
    private string $sql;
    private $fn;
    private array $params = [];
    private array $rows = [];
    public function __construct(string $sql, callable $fn) { $this->sql = $sql; $this->fn = $fn; }
    public function bind_param(string $t, mixed &...$v): bool { $this->params = $v; return true; }
    public function execute(): bool { $this->rows = ($this->fn)($this->sql, $this->params); return true; }
    public function get_result(): BpIsoResult { return new BpIsoResult($this->rows); }
    public function close(): true { return true; }
}
class BpIsoDb extends mysqli {
    private $fn;
    public int $prepareCalls = 0;
    public function __construct(callable $fn) { $this->fn = $fn; }
    #[\ReturnTypeWillChange]
    public function prepare(string $q): BpIsoStmt|false {
        $this->prepareCalls++;
        return new BpIsoStmt($q, $this->fn);
    }
    #[\ReturnTypeWillChange]
    public function query(string $q, int $m = MYSQLI_STORE_RESULT): BpIsoResult|bool {
        $r = ($this->fn)($q, []);
        return is_array($r) ? new BpIsoResult($r) : true;
    }
}
PHP;

// 2a. Missing token -> 404, no DB queries
$isoMissing = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/helpers/balance_payment_helper.php';
require 'backend/controllers/balance_payment_controller.php';
ini_set('session.save_path', sys_get_temp_dir());
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$db = new BpIsoDb(fn() => []);
$res = sfbc_handle_balance_payment_page($db);
echo json_encode([
    'code' => http_response_code(),
    'prepareCalls' => $db->prepareCalls,
    'res' => $res,
]);
PHP);
$dataMissing = json_decode($isoMissing['stdout'], true);
bp_expect(
    $isoMissing['exit_code'] === 0
    && is_array($dataMissing)
    && $dataMissing['code'] === 404
    && $dataMissing['prepareCalls'] === 0
    && $dataMissing['res']['booking'] === null
    && $dataMissing['res']['deadline'] === '—'
    && $dataMissing['res']['error'] === 'This balance-payment link is invalid or the booking is no longer active.',
    'Controller returns 404 and skips DB query for missing token'
);

// 2b. Malformed token -> 404, no DB queries
$isoBadTok = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/helpers/balance_payment_helper.php';
require 'backend/controllers/balance_payment_controller.php';
ini_set('session.save_path', sys_get_temp_dir());
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['token' => 'INVALID_TOKEN_123!'];
$_POST = [];
$db = new BpIsoDb(fn() => []);
$res = sfbc_handle_balance_payment_page($db);
echo json_encode([
    'code' => http_response_code(),
    'prepareCalls' => $db->prepareCalls,
    'error' => $res['error'],
    'booking' => $res['booking'],
]);
PHP);
$dataBadTok = json_decode($isoBadTok['stdout'], true);
bp_expect(
    $isoBadTok['exit_code'] === 0
    && is_array($dataBadTok)
    && $dataBadTok['code'] === 404
    && $dataBadTok['prepareCalls'] === 0
    && $dataBadTok['booking'] === null,
    'Controller rejects malformed non-32-hex token with 404 without querying DB'
);

// 2c. Valid-format 32-hex token not in DB -> 404
$isoUnknownHex = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/helpers/balance_payment_helper.php';
require 'backend/controllers/balance_payment_controller.php';
ini_set('session.save_path', sys_get_temp_dir());
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['token' => str_repeat('a', 32)];
$_POST = [];
$db = new BpIsoDb(fn() => []);
$res = sfbc_handle_balance_payment_page($db);
echo json_encode([
    'code' => http_response_code(),
    'prepareCalls' => $db->prepareCalls,
    'error' => $res['error'],
    'booking' => $res['booking'],
]);
PHP);
$dataUnknownHex = json_decode($isoUnknownHex['stdout'], true);
bp_expect(
    $isoUnknownHex['exit_code'] === 0
    && is_array($dataUnknownHex)
    && $dataUnknownHex['code'] === 404
    && $dataUnknownHex['prepareCalls'] === 1
    && $dataUnknownHex['booking'] === null
    && $dataUnknownHex['error'] === 'This balance-payment link is invalid or the booking is no longer active.',
    'Controller returns 404 for unknown 32-hex token'
);

// 2d. Booking with null total_cost (quote_review) -> safe review message, booking nulled
$isoQuoteReview = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/helpers/balance_payment_helper.php';
require 'backend/controllers/balance_payment_controller.php';
ini_set('session.save_path', sys_get_temp_dir());
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['token' => str_repeat('b', 32)];
$_POST = [];
$db = new BpIsoDb(function (string $sql): array {
    if (str_contains($sql, 'FROM bookings WHERE cancellation_token=')) {
        return [['id' => 42]];
    }
    if (str_contains($sql, 'SELECT setting_value FROM settings')) {
        return [['setting_value' => 'Asia/Manila']];
    }
    if (str_contains($sql, 'FROM bookings b')) {
        return [[
            'id' => 42,
            'check_in' => '2027-06-01',
            'check_out' => '2027-06-03',
            'eta' => '14:00',
            'total_cost' => null,
            'initial_amount' => null,
            'amount_paid' => 0,
            'balance_due_at' => null,
            'balance_grace_expires_at' => null,
            'balance_status' => 'quote_review',
        ]];
    }
    return [];
});
$res = sfbc_handle_balance_payment_page($db);
echo json_encode([
    'code' => http_response_code(),
    'error' => $res['error'],
    'booking' => $res['booking'],
]);
PHP);
$dataQuoteReview = json_decode($isoQuoteReview['stdout'], true);
bp_expect(
    $isoQuoteReview['exit_code'] === 0
    && is_array($dataQuoteReview)
    && $dataQuoteReview['booking'] === null
    && $dataQuoteReview['error'] === 'Stay total needs front-desk review. Please contact us before paying.',
    'Controller blocks payment when total_cost is null (quote_review)'
);

// 2e. Discount portal controller: GET without booking ID returns needsAccessBootstrap
$isoDiscBootstrap = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/services/discount_service.php';
require 'backend/controllers/discount_booking_controller.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
$db = new BpIsoDb(fn() => []);
$res = sfbc_handle_discount_booking_page($db);
echo json_encode(['res' => $res, 'prepareCalls' => $db->prepareCalls]);
PHP);
$dataDiscBootstrap = json_decode($isoDiscBootstrap['stdout'], true);
bp_expect(
    $isoDiscBootstrap['exit_code'] === 0
    && ($dataDiscBootstrap['res']['needsAccessBootstrap'] ?? false) === true
    && $dataDiscBootstrap['prepareCalls'] === 0,
    'Discount controller requests fragment access bootstrap when booking id is absent'
);

// 2f. Discount portal controller: invalid token returns 404
$isoDiscBadTok = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/services/discount_service.php';
require 'backend/controllers/discount_booking_controller.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['token' => 'not-64-hex'];
$_POST = [];
$db = new BpIsoDb(fn() => []);
sfbc_handle_discount_booking_page($db);
PHP);
bp_expect(
    $isoDiscBadTok['exit_code'] === 0
    && str_contains($isoDiscBadTok['stdout'], 'This private booking link is invalid.'),
    'Discount controller rejects non-64-hex token safely'
);

// 2g. Discount portal controller: booking id without matching session token returns 403
$isoDiscNoSess = bp_run_php_isolated($docroot, $mockBootstrap . <<<'PHP'
require 'backend/services/discount_service.php';
require 'backend/controllers/discount_booking_controller.php';
ini_set('session.save_path', sys_get_temp_dir());
session_start();
$_SESSION = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['booking' => '99'];
$_POST = [];
$db = new BpIsoDb(fn() => []);
sfbc_handle_discount_booking_page($db);
PHP);
bp_expect(
    $isoDiscNoSess['exit_code'] === 0
    && str_contains($isoDiscNoSess['stdout'], 'Open the private link sent to your booking email to access this page.'),
    'Discount controller blocks direct ?booking= access without session token'
);

// =========================================================================
// 3. Helper edge cases in backend/helpers/balance_payment_helper.php
// =========================================================================
require_once $docroot . '/backend/helpers/balance_payment_helper.php';

$helperState = [
    'total_cost' => 5000.00,
    'amount_paid' => 2500.00,
    'initial_amount' => 2500.00,
    'check_in' => '2027-05-10',
    'check_out' => '2027-05-12',
    'eta' => '14:00',
    'balance_due_at' => '2027-05-09 14:00:00',
    'balance_grace_expires_at' => '2027-05-09 20:00:00',
    'balance_status' => 'balance_pending',
];

$helperDb = new BpMockMysqli(function (string $sql, array $params) use (&$helperState): array {
    if (str_contains($sql, "setting_key = 'property_timezone'")) {
        return [['setting_value' => 'Asia/Manila']];
    }
    if (str_contains($sql, 'SELECT setting_value FROM settings WHERE setting_key=?')) {
        $key = $params[0] ?? '';
        if ($key === 'balance_due_hours_before_checkin') {
            return [['setting_value' => '24']];
        }
        if ($key === 'balance_grace_period_hours') {
            return [['setting_value' => '6']];
        }
        return [];
    }
    if (str_contains($sql, 'FROM bookings b')) {
        return [[
            'id' => 1,
            'check_in' => $helperState['check_in'],
            'check_out' => $helperState['check_out'],
            'eta' => $helperState['eta'],
            'total_cost' => $helperState['total_cost'],
            'initial_amount' => $helperState['initial_amount'],
            'amount_paid' => $helperState['amount_paid'],
            'balance_due_at' => $helperState['balance_due_at'],
            'balance_grace_expires_at' => $helperState['balance_grace_expires_at'],
            'balance_status' => $helperState['balance_status'],
        ]];
    }
    return [];
});

// 3a. Deadline math: 24h before 2027-05-10 14:00 + 6h grace
$deadlines = sf_balance_deadlines($helperDb, '2027-05-10', '14:00');
bp_expect(
    $deadlines['due']->format('Y-m-d H:i:s') === '2027-05-09 14:00:00'
    && $deadlines['grace']->format('Y-m-d H:i:s') === '2027-05-09 20:00:00'
    && $deadlines['due']->getTimezone()->getName() === 'Asia/Manila',
    'sf_balance_deadlines computes 24h due and 6h grace in Asia/Manila'
);

// 3b. Invalid ETA falls back to 14:00
$fallbackDeadlines = sf_balance_deadlines($helperDb, '2027-05-10', 'invalid');
bp_expect(
    $fallbackDeadlines['due']->format('Y-m-d H:i:s') === '2027-05-09 14:00:00',
    'sf_balance_deadlines falls back to 14:00 when ETA is invalid'
);

// 3c. Checkout terms: on-time vs overdue relative to cutoff
$tzManila = new DateTimeZone('Asia/Manila');
$onTimeTerms = sf_checkout_terms($helperDb, '2027-05-10', '14:00', new DateTimeImmutable('2027-05-09 13:59:59', $tzManila));
$exactCutoffTerms = sf_checkout_terms($helperDb, '2027-05-10', '14:00', new DateTimeImmutable('2027-05-09 14:00:00', $tzManila));
$overdueTerms = sf_checkout_terms($helperDb, '2027-05-10', '14:00', new DateTimeImmutable('2027-05-09 14:00:01', $tzManila));
bp_expect($onTimeTerms['full'] === false, 'sf_checkout_terms allows deposit 1s before cutoff');
bp_expect($exactCutoffTerms['full'] === false, 'sf_checkout_terms allows deposit at exact cutoff');
bp_expect($overdueTerms['full'] === true, 'sf_checkout_terms requires full payment 1s after cutoff');

// 3d. Initial centavos rounding & zero edge case
bp_expect(sf_initial_centavos(100001, false) === 50001, 'sf_initial_centavos rounds odd centavos up for 50% deposit');
bp_expect(sf_initial_centavos(100001, true) === 100001, 'sf_initial_centavos collects full amount when full=true');
bp_expect(sf_initial_centavos(0, false) === 0, 'sf_initial_centavos handles zero total');

// 3e. Zero balance and negative (overpaid) balance clamping
$helperState['total_cost'] = 5000.00;
$helperState['amount_paid'] = 5000.00;
$zeroBal = sf_booking_financials($helperDb, 1);
bp_expect($zeroBal !== null && $zeroBal['balance_due'] === 0.0, 'sf_booking_financials returns 0.0 when paid in full');

$helperState['amount_paid'] = 6500.00;
$negBal = sf_booking_financials($helperDb, 1);
bp_expect($negBal !== null && $negBal['balance_due'] === 0.0, 'sf_booking_financials clamps overpaid/negative balance to 0.0');

$refreshedOverpaid = sf_refresh_balance_status($helperDb, 1);
bp_expect($refreshedOverpaid['balance_status'] === 'paid', 'sf_refresh_balance_status marks overpaid booking as paid');

// 3f. On-time vs overdue vs cancellation_review status transitions
$nowManila = new DateTimeImmutable('now', $tzManila);
$helperState['total_cost'] = 5000.00;
$helperState['amount_paid'] = 2500.00;

// On-time: due in +2 hours, grace in +8 hours
$helperState['balance_due_at'] = $nowManila->modify('+2 hours')->format('Y-m-d H:i:s');
$helperState['balance_grace_expires_at'] = $nowManila->modify('+8 hours')->format('Y-m-d H:i:s');
bp_expect(
    sf_refresh_balance_status($helperDb, 1)['balance_status'] === 'balance_pending',
    'sf_refresh_balance_status keeps balance_pending before due deadline'
);

// Overdue: due 1 hour ago, grace in +5 hours
$helperState['balance_due_at'] = $nowManila->modify('-1 hour')->format('Y-m-d H:i:s');
$helperState['balance_grace_expires_at'] = $nowManila->modify('+5 hours')->format('Y-m-d H:i:s');
bp_expect(
    sf_refresh_balance_status($helperDb, 1)['balance_status'] === 'overdue',
    'sf_refresh_balance_status marks booking overdue between due and grace expiration'
);

// Grace expired: due 7 hours ago, grace 1 hour ago
$helperState['balance_due_at'] = $nowManila->modify('-7 hours')->format('Y-m-d H:i:s');
$helperState['balance_grace_expires_at'] = $nowManila->modify('-1 hour')->format('Y-m-d H:i:s');
bp_expect(
    sf_refresh_balance_status($helperDb, 1)['balance_status'] === 'cancellation_review',
    'sf_refresh_balance_status marks booking cancellation_review after grace expires'
);

// Zero paid: deposit_pending
$helperState['amount_paid'] = 0.00;
bp_expect(
    sf_refresh_balance_status($helperDb, 1)['balance_status'] === 'deposit_pending',
    'sf_refresh_balance_status marks unpaid booking as deposit_pending'
);

// =========================================================================
// 4. Discount portal token fragment & expired hold guard checks (zero-DB)
// =========================================================================
require_once $docroot . '/backend/services/discount_service.php';

$savedPublicUrl = getenv('PUBLIC_APP_URL');
try {
    putenv('PUBLIC_APP_URL=https://santafebeachclub.example');
    $token64 = str_repeat('c', 64);
    $link = discount_link(['token' => $token64]);
    bp_expect(
        str_contains($link, '/frontend/discount_booking.php#access=' . $token64)
        && !str_contains($link, '?token='),
        'discount_link uses #access= URL fragment and never exposes ?token= query parameter'
    );
} finally {
    putenv($savedPublicUrl === false ? 'PUBLIC_APP_URL' : 'PUBLIC_APP_URL=' . $savedPublicUrl);
}

$discountAccessJs = file_get_contents($docroot . '/frontend/assets/js/pages/discount-access.js');
bp_expect(
    is_string($discountAccessJs)
    && str_contains($discountAccessJs, 'location.hash')
    && str_contains($discountAccessJs, 'history.replaceState')
    && str_contains($discountAccessJs, '/^[a-f0-9]{64}$/'),
    'discount-access.js extracts #access= fragment, strips URL hash, and validates 64-hex token'
);

// Expired hold guard in discount_locked()
$holdScenario = [
    'booking_status' => 'Pending Payment',
    'discount_state' => 'Awaiting Deposit',
    'hold_until' => date('Y-m-d H:i:s', time() - 3600),
];
$discountDb = new BpMockMysqli(function (string $sql) use (&$holdScenario): array {
    if (str_contains($sql, 'FROM bookings WHERE id=?')) {
        return [[
            'id' => 77,
            'status' => $holdScenario['booking_status'],
            'room_id' => 1,
            'check_in' => '2027-07-01',
            'check_out' => '2027-07-03',
            'guests_count' => 2,
        ]];
    }
    if (str_contains($sql, 'FROM booking_discounts WHERE booking_id=?')) {
        return [[
            'booking_id' => 77,
            'state' => $holdScenario['discount_state'],
            'hold_until' => $holdScenario['hold_until'],
            'room_id' => 1,
            'check_in' => '2027-07-01',
            'check_out' => '2027-07-03',
            'guests_count' => 2,
        ]];
    }
    return [];
});

// 4a. Past hold_until on non-confirmed discount throws expired hold error
$expiredThrew = false;
try {
    discount_locked($discountDb, 77);
} catch (RuntimeException $e) {
    $expiredThrew = str_contains($e->getMessage(), 'The room hold has expired.');
}
bp_expect($expiredThrew, 'discount_locked rejects unconfirmed discount with expired hold_until');

// 4b. Expired state throws ended hold error
$holdScenario['discount_state'] = 'Expired';
$holdScenario['hold_until'] = date('Y-m-d H:i:s', time() + 3600);
$endedThrew = false;
try {
    discount_locked($discountDb, 77);
} catch (RuntimeException $e) {
    $endedThrew = str_contains($e->getMessage(), 'This room hold has ended.');
}
bp_expect($endedThrew, 'discount_locked rejects discount in Expired state');

// 4c. Confirmed booking bypasses hold_until check
$holdScenario['booking_status'] = 'Confirmed';
$holdScenario['discount_state'] = 'Confirmed';
$holdScenario['hold_until'] = date('Y-m-d H:i:s', time() - 86400);
$lockedConfirmed = discount_locked($discountDb, 77);
bp_expect(
    ($lockedConfirmed['discount']['state'] ?? '') === 'Confirmed',
    'discount_locked allows Confirmed discount even when hold_until is in the past'
);

echo "All {$passed} balance-payment HTTP and guard checks passed.\n";
