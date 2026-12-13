<?php
declare(strict_types=1);

/**
 * voice_assistant_api.php — Native PHP API Endpoint for Santa Fe Beach Club Real-Time AI Voice Assistant
 *
 * Actions (POST JSON):
 *  - start_session : Mint a single-use, server-constrained Gemini Live ephemeral token
 *  - execute_tool  : Run an allowlisted read-only MySQL resort tool requested by Gemini Live
 *  - log_turn      : Persist PII-masked voice transcripts to chatbot_messages (syncs with Text Mode & Admin)
 *  - end_session   : Mark clean voice session teardown
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/security_headers.php';
require_once __DIR__ . '/../helpers/csrf_helper.php';
require_once __DIR__ . '/../helpers/rate_limiter.php';
require_once __DIR__ . '/../services/voice_assistant_service.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, private');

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

// Enforce CSRF validation (X-CSRF-Token header or body token)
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

$action = trim((string)($input['action'] ?? ''));

try {
    if ($action === 'start_session') {
        RateLimiter::enforce($conn, 'voice_session_start', 15, 600);

        $language = isset($input['language']) ? trim((string)$input['language']) : '';
        $resumptionHandle = isset($input['resumption_handle']) ? trim((string)$input['resumption_handle']) : null;

        $res = sf_voice_mint_ephemeral_token($conn, $language, $resumptionHandle);
        if (empty($res['success'])) {
            $code = (string)($res['code'] ?? '');
            http_response_code($code === 'not_configured' ? 503 : ($code === 'disabled' ? 503 : 502));
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'execute_tool') {
        RateLimiter::enforce($conn, 'voice_tool', 60, 60);

        $toolName = trim((string)($input['name'] ?? ''));
        $args = isset($input['args']) && is_array($input['args']) ? $input['args'] : [];

        if ($toolName === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Tool name is required.']);
            exit;
        }

        $res = sf_voice_execute_tool($conn, $toolName, $args);
        if (empty($res['success'])) {
            http_response_code(400);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'log_turn') {
        RateLimiter::enforce($conn, 'voice_transcript', 60, 60);

        $role = trim((string)($input['role'] ?? ''));
        $text = (string)($input['text'] ?? '');
        $language = isset($input['language']) ? trim((string)$input['language']) : null;

        if (!in_array($role, ['user', 'model'], true)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid transcript role.']);
            exit;
        }

        $res = sf_voice_log_turn($conn, $role, $text, $language);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'transcribe_audio') {
        RateLimiter::enforce($conn, 'voice_transcribe', 30, 60);

        $audioBase64 = (string)($input['audio_base64'] ?? '');
        $mimeType = (string)($input['mime_type'] ?? 'audio/webm');
        $language = isset($input['language']) ? trim((string)$input['language']) : null;

        $res = sf_voice_transcribe_audio($audioBase64, $mimeType, $language);
        if (empty($res['success'])) {
            $code = (string)($res['code'] ?? '');
            http_response_code(in_array($code, ['invalid_mime', 'empty_audio', 'audio_too_short', 'audio_too_large'], true) ? 400 : ($code === 'not_configured' ? 503 : 502));
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'end_session') {
        RateLimiter::enforce($conn, 'voice_end', 30, 60);
        $res = sf_voice_end_session($conn);
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unsupported voice API action.']);
} catch (Throwable $e) {
    error_log('Voice Assistant API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'The voice concierge is temporarily unavailable. Please try again or switch to Text Mode.',
    ]);
}
