<?php
require_once __DIR__ . '/../backend/helpers/session_init.php';
$role = $_SESSION['admin_role'] ?? $_SESSION['mfa_pending_admin_role'] ?? null;
$sessionSource = (string)($_SESSION['login_source'] ?? '');
$portalParam = strtolower(trim((string)($_GET['portal'] ?? '')));
$cookiePortal = strtolower(trim((string)($_COOKIE['sfbc_login_portal'] ?? '')));
$referer = strtolower((string)($_SERVER['HTTP_REFERER'] ?? ''));

if ($sessionSource === 'admin' || $role === 'admin') {
    $source = 'admin';
} elseif ($sessionSource === 'reception' || $sessionSource === 'staff') {
    $source = 'reception';
} elseif ($portalParam === 'admin' || $cookiePortal === 'admin' || strpos($referer, '/admin_') !== false) {
    $source = 'admin';
} else {
    $source = 'reception';
}

if (isset($_SESSION['admin_logged_in']) && isset($_SESSION['admin_username'])) {
    require_once __DIR__ . '/../backend/config/db.php';
    require_once __DIR__ . '/../backend/helpers/admin_session_helper.php';
    admin_session_revoke_current($conn);
    log_activity($conn, $_SESSION['admin_username'], 'Logout', 'Logged out');
}

session_unset();
session_destroy();

$isTimeout = isset($_GET['timeout']) && $_GET['timeout'] == '1';
$dest = ($source === 'admin') ? 'admin_login' : 'staff_login';
if ($isTimeout) {
    $dest .= '?timeout=1';
}
header("Location: $dest");
exit;
