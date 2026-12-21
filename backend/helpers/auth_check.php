<?php
// Enforce strict, secure, and HttpOnly session cookies for token storage
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '', // Default domain
    'secure' => $isHttps, // Automatically true in production over HTTPS
    'httponly' => true, // Prevent JavaScript access to session cookie (mitigates XSS)
    'samesite' => 'Lax' // Mitigate CSRF
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Load Security Headers and CSRF Helper
require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/csrf_helper.php';

// Enforce strict no-cache on sensitive authenticated pages (Checklist 10)
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

$is_api_request = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
                   (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
                   (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/backend/api/') !== false);

if (isset($_SESSION['mfa_pending_admin_id']) && (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true)) {
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'MFA verification required', 'redirect' => 'verify_otp']);
        exit;
    }
    header('Location: verify_otp');
    exit;
}

if (!empty($_SESSION['pin_pending_admin_id']) && (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true)) {
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Security PIN verification required', 'redirect' => 'verify_pin']);
        exit;
    }
    header('Location: verify_pin');
    exit;
}

$sfbcResolveLoginDest = static function (): string {
    $source = (string)($_SESSION['login_source'] ?? '');
    if ($source === 'admin') {
        return 'admin_login';
    }
    if ($source === 'reception' || $source === 'staff') {
        return 'staff_login';
    }
    if (($_SESSION['admin_role'] ?? '') === 'admin') {
        return 'admin_login';
    }
    $scriptBase = strtolower(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')));
    if (strpos($scriptBase, 'admin_') === 0) {
        return 'admin_login';
    }
    if (($_COOKIE['sfbc_login_portal'] ?? '') === 'admin') {
        return 'admin_login';
    }
    return 'staff_login';
};

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    $loginDest = $sfbcResolveLoginDest();
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Authentication required', 'redirect' => $loginDest]);
        exit;
    }
    header('Location: ' . $loginDest);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/admin_session_helper.php';
if (!admin_session_validate($conn)) {
    $loginDest = $sfbcResolveLoginDest();
    session_unset();
    session_destroy();
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'This session was signed out remotely.', 'redirect' => $loginDest]);
        exit;
    }
    header('Location: ' . $loginDest . '?revoked=1');
    exit;
}

// ── Absolute Session Lifetime Check (8 hours = 28800 seconds) ───────────
$absolute_limit = 28800;
if (isset($_SESSION['session_start_time']) && (time() - $_SESSION['session_start_time'] > $absolute_limit)) {
    $role   = $_SESSION['admin_role'] ?? 'receptionist';
    $source = $_SESSION['login_source'] ?? ($role === 'admin' ? 'admin' : 'reception');

    session_unset();
    session_destroy();

    $dest = ($source === 'admin') ? 'admin_login?timeout=1' : 'staff_login?timeout=1';
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Session expired, please log in again', 'redirect' => $dest]);
        exit;
    }
    header("Location: $dest");
    exit;
}

// ── Idle PIN Lock Check ───────────────────────────────────────────────────
if (!empty($_SESSION['pin_locked'])) {
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Session locked due to inactivity. Enter your 6-digit PIN to unlock.', 'redirect' => 'verify_pin?mode=unlock']);
        exit;
    }
    header('Location: verify_pin?mode=unlock');
    exit;
}

// ── Inactivity Timeout Check (15 minutes = 900 seconds) ─────────────────
$inactivity_limit = 900;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $inactivity_limit)) {
    require_once __DIR__ . '/pin_helper.php';
    $uid = (int)($_SESSION['admin_account_id'] ?? 0);
    $utype = (string)($_SESSION['admin_user_type'] ?? (($_SESSION['admin_role'] ?? '') === 'admin' ? 'admin' : 'receptionist'));

    if (sfbc_pin_has_configured($conn, $uid, $utype)) {
        $_SESSION['pin_locked'] = true;
        $_SESSION['pin_mode'] = 'unlock';
        if (!$is_api_request && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
            $_SESSION['pin_return_url'] = (string)($_SERVER['REQUEST_URI'] ?? '');
        }
        if ($is_api_request) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Session locked due to inactivity. Enter your 6-digit PIN to unlock.', 'redirect' => 'verify_pin?mode=unlock']);
            exit;
        }
        header('Location: verify_pin?mode=unlock');
        exit;
    }

    // Session expired due to inactivity (no PIN set)
    $role = $_SESSION['admin_role'] ?? 'receptionist';
    $source = $_SESSION['login_source'] ?? ($role === 'admin' ? 'admin' : 'reception');

    session_unset();
    session_destroy();

    $dest = ($source === 'admin') ? 'admin_login?timeout=1' : 'staff_login?timeout=1';
    if ($is_api_request) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Session timed out due to inactivity', 'redirect' => $dest]);
        exit;
    }
    header("Location: $dest");
    exit;
}
$_SESSION['last_activity'] = time();
