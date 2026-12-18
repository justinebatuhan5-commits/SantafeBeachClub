<?php
/**
 * api_heartbeat.php — Session Keepalive & Activity Pulse Endpoint
 * Santa Fe Beach Club
 */

require_once __DIR__ . '/../helpers/session_init.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/admin_session_helper.php';
require_once __DIR__ . '/../helpers/pin_helper.php';

header('Content-Type: application/json; charset=utf-8');

// Check if user is authenticated and session is not revoked
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true || !admin_session_validate($conn)) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'authenticated' => false,
        'message' => 'Session expired or invalid'
    ]);
    exit;
}

if (!empty($_SESSION['pin_locked'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'authenticated' => true,
        'locked' => true,
        'redirect' => 'verify_pin?mode=unlock',
        'message' => 'Session is locked. Enter your 6-digit PIN to unlock.'
    ]);
    exit;
}

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? ''));
if ($action === 'idle_lock') {
    $uid = (int)($_SESSION['admin_account_id'] ?? 0);
    $utype = (string)($_SESSION['admin_user_type'] ?? (($_SESSION['admin_role'] ?? '') === 'admin' ? 'admin' : 'receptionist'));
    if (sfbc_pin_has_configured($conn, $uid, $utype)) {
        $_SESSION['pin_locked'] = true;
        $_SESSION['pin_mode'] = 'unlock';
        $returnUrl = trim((string)($_POST['return_url'] ?? ''));
        if ($returnUrl !== '' && strpos($returnUrl, 'verify_pin') === false && strpos($returnUrl, 'logout') === false) {
            $_SESSION['pin_return_url'] = $returnUrl;
        }
        echo json_encode([
            'success' => true,
            'authenticated' => true,
            'locked' => true,
            'redirect' => 'verify_pin?mode=unlock'
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'authenticated' => true,
        'locked' => false,
        'redirect' => 'logout.php?timeout=1'
    ]);
    exit;
}

// Refresh session activity timestamp
$_SESSION['last_activity'] = time();

echo json_encode([
    'success' => true,
    'authenticated' => true,
    'last_activity' => $_SESSION['last_activity'],
    'role' => $_SESSION['admin_role'] ?? 'receptionist'
]);
