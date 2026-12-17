<?php
declare(strict_types=1);

/**
 * staff_voice_api.php — Authenticated Staff Live Voice AI API Endpoint
 *
 * Protected by:
 *  - auth_check.php (authenticated staff session + MFA + timeout)
 *  - rbac_helper.php (requires 'admin' or 'receptionist')
 *  - csrf_helper.php (CSRF verification)
 *  - rate_limiter.php (per-IP/session rate limiting)
 *
 * Actions (POST JSON):
 *  - start_session    : Mint a server-constrained Gemini Live ephemeral token (same natural voice as AI Concierge)
 *  - query_operations : Execute a read-only staff operational query via sf_staff_assistant_send_message()
 */

require_once __DIR__ . '/../helpers/auth_check.php';
require_once __DIR__ . '/../helpers/rbac_helper.php';
require_once __DIR__ . '/../helpers/rate_limiter.php';
require_once __DIR__ . '/../services/staff_voice_service.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');

RBAC::requireRole(['admin', 'receptionist']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$input = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$csrfToken = isset($input['csrf_token']) ? (string)$input['csrf_token'] : null;
if (!verify_csrf_token($csrfToken)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'code'    => 'csrf_invalid',
        'error'   => 'Security validation failed (invalid or expired CSRF token). Please refresh the page.',
    ]);
    exit;
}

$role = RBAC::getCurrentRole();
$username = (string)($_SESSION['admin_username'] ?? $role);
$action = trim((string)($input['action'] ?? ''));

try {
    if ($action === 'start_session') {
        RateLimiter::enforce($conn, 'staff_voice_session_start', 20, 600);

        $language = isset($input['language']) ? trim((string)$input['language']) : '';
        $resumptionHandle = isset($input['resumption_handle']) ? trim((string)$input['resumption_handle']) : null;
        $currentPage = isset($input['current_page']) ? trim((string)$input['current_page']) : '';
        if (mb_strlen($currentPage) > 120) {
            $currentPage = mb_substr($currentPage, 0, 120);
        }

        $res = sf_staff_voice_mint_ephemeral_token($conn, $role, $username, $language, $resumptionHandle, $currentPage);
        if (empty($res['success'])) {
            $code = (string)($res['code'] ?? '');
            http_response_code($code === 'not_configured' ? 503 : ($code === 'rate_limited' ? 429 : 502));
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'query_operations') {
        RateLimiter::enforce($conn, 'staff_voice_ops_query', 40, 60);

        $question = trim((string)($input['question'] ?? ''));
        $question = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $question) ?? '';
        if ($question === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Question is required.']);
            exit;
        }
        if (mb_strlen($question) > 400) {
            $question = mb_substr($question, 0, 400);
        }

        $res = sf_staff_assistant_send_message($conn, $question, $role, $username);
        echo json_encode([
            'success' => !empty($res['success']) || !empty($res['reply']),
            'reply'   => (string)($res['reply'] ?? $res['error'] ?? 'No data found.'),
            'tool'    => $res['tool'] ?? null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unsupported staff voice API action.']);
} catch (Throwable $e) {
    error_log('Staff Voice API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Staff Voice AI is temporarily unavailable. Please try again.',
    ]);
}
