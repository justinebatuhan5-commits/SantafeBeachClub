<?php
declare(strict_types=1);

/**
 * Self-contained PHP CLI HTTP integration test for backend/api/paymongo_webhook.php.
 *
 * Spawns PHP's built-in HTTP server against the repository root with controlled
 * environment variables so every pre-DB guard (405, 400 empty body, 503 missing
 * config, 401 bad signature, 400 malformed JSON) is exercised over real HTTP
 * without requiring a MySQL server.
 *
 * Usage:
 *   php tests/paymongo-webhook-http.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$passed = 0;

function pm_http_expect(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

function pm_http_free_port(): int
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
function pm_http_start_server(string $docroot, array $envOverrides): array
{
    $port = pm_http_free_port();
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
function pm_http_stop_server(array $server): void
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
 * @param array<string, string> $headers
 * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
 */
function pm_http_request(int $port, string $method, string $path, string $body = '', array $headers = []): array
{
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = "{$name}: {$value}";
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);

    $url = "http://127.0.0.1:{$port}{$path}";
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException("HTTP request failed: {$method} {$url}");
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
        'json' => json_decode($raw, true),
    ];
}

function pm_sign_payload(string $payload, string $secret, bool $liveMode = false, ?string $timestamp = null): string
{
    $ts = $timestamp ?? (string)time();
    $sig = hash_hmac('sha256', $ts . '.' . $payload, $secret);
    return $liveMode ? "t={$ts},te=,li={$sig}" : "t={$ts},te={$sig},li=";
}

$docroot = realpath(__DIR__ . '/..');
if ($docroot === false) {
    throw new RuntimeException('Unable to resolve repository root');
}

$endpoint = '/backend/api/paymongo_webhook.php';
$webhookSecret = 'whsec_test_http_fixture_secret';
$testApiKey = 'sk_test_http_fixture_key';

// 1. Server with valid PayMongo test configuration
$server = pm_http_start_server($docroot, [
    'PAYMONGO_WEBHOOK_SECRET' => $webhookSecret,
    'PAYMONGO_SECRET_KEY' => $testApiKey,
]);

try {
    // 405 on GET
    $resGet = pm_http_request($server['port'], 'GET', $endpoint);
    pm_http_expect(
        $resGet['status'] === 405
        && ($resGet['headers']['allow'] ?? '') === 'POST'
        && ($resGet['json']['error'] ?? '') === 'Method not allowed',
        'GET returns 405 Method not allowed with Allow: POST'
    );

    // 400 on empty POST body
    $resEmpty = pm_http_request($server['port'], 'POST', $endpoint, '');
    pm_http_expect(
        $resEmpty['status'] === 400 && ($resEmpty['json']['error'] ?? '') === 'No payload received',
        'Empty POST returns 400 No payload received'
    );

    // 401 on missing signature header
    $samplePayload = '{"data":{"attributes":{"type":"payment.paid"}}}';
    $resNoSig = pm_http_request($server['port'], 'POST', $endpoint, $samplePayload, [
        'Content-Type' => 'application/json',
    ]);
    pm_http_expect(
        $resNoSig['status'] === 401 && ($resNoSig['json']['error'] ?? '') === 'Invalid webhook signature',
        'POST without Paymongo-Signature returns 401 Invalid webhook signature'
    );

    // 401 on bad signature
    $badSig = pm_sign_payload($samplePayload, 'wrong_secret', false);
    $resBadSig = pm_http_request($server['port'], 'POST', $endpoint, $samplePayload, [
        'Content-Type' => 'application/json',
        'Paymongo-Signature' => $badSig,
    ]);
    pm_http_expect(
        $resBadSig['status'] === 401 && ($resBadSig['json']['error'] ?? '') === 'Invalid webhook signature',
        'POST with bad Paymongo-Signature returns 401 Invalid webhook signature'
    );

    // 401 on live signature when configured in test mode
    $liveSig = pm_sign_payload($samplePayload, $webhookSecret, true);
    $resModeMismatch = pm_http_request($server['port'], 'POST', $endpoint, $samplePayload, [
        'Content-Type' => 'application/json',
        'Paymongo-Signature' => $liveSig,
    ]);
    pm_http_expect(
        $resModeMismatch['status'] === 401 && ($resModeMismatch['json']['error'] ?? '') === 'Invalid webhook signature',
        'POST with live signature under sk_test_ key returns 401 Invalid webhook signature'
    );

    // 400 on malformed JSON with valid signature
    $malformedJson = '{"data": [unclosed';
    $validSigMalformed = pm_sign_payload($malformedJson, $webhookSecret, false);
    $resMalformed = pm_http_request($server['port'], 'POST', $endpoint, $malformedJson, [
        'Content-Type' => 'application/json',
        'Paymongo-Signature' => $validSigMalformed,
    ]);
    pm_http_expect(
        $resMalformed['status'] === 400 && ($resMalformed['json']['error'] ?? '') === 'Invalid JSON payload',
        'POST with valid signature and malformed JSON returns 400 Invalid JSON payload'
    );
} finally {
    pm_http_stop_server($server);
}

// 2. 503 when PAYMONGO_WEBHOOK_SECRET is missing
$serverNoWebhookSecret = pm_http_start_server($docroot, [
    'PAYMONGO_WEBHOOK_SECRET' => '',
    'PAYMONGO_SECRET_KEY' => $testApiKey,
]);
try {
    $payload = '{"data":{"attributes":{"type":"payment.paid"}}}';
    $res = pm_http_request($serverNoWebhookSecret['port'], 'POST', $endpoint, $payload, [
        'Content-Type' => 'application/json',
        'Paymongo-Signature' => pm_sign_payload($payload, $webhookSecret, false),
    ]);
    pm_http_expect(
        $res['status'] === 503 && ($res['json']['error'] ?? '') === 'Webhook verification is not configured',
        'POST when PAYMONGO_WEBHOOK_SECRET is missing returns 503'
    );
} finally {
    pm_http_stop_server($serverNoWebhookSecret);
}

// 3. 503 when PAYMONGO_SECRET_KEY is missing or invalid
$serverNoApiKey = pm_http_start_server($docroot, [
    'PAYMONGO_WEBHOOK_SECRET' => $webhookSecret,
    'PAYMONGO_SECRET_KEY' => '',
]);
try {
    $payload = '{"data":{"attributes":{"type":"payment.paid"}}}';
    $res = pm_http_request($serverNoApiKey['port'], 'POST', $endpoint, $payload, [
        'Content-Type' => 'application/json',
        'Paymongo-Signature' => pm_sign_payload($payload, $webhookSecret, false),
    ]);
    pm_http_expect(
        $res['status'] === 503 && ($res['json']['error'] ?? '') === 'Webhook verification is not configured',
        'POST when PAYMONGO_SECRET_KEY is missing returns 503'
    );
} finally {
    pm_http_stop_server($serverNoApiKey);
}

echo "All {$passed} PayMongo webhook HTTP integration checks passed.\n";
