<?php
/**
 * Controller for authentication, OTP verification, password recovery, and step-up re-auth pages.
 */

function sfbc_is_ajax_request(): bool
{
    return (isset($_POST['ajax']) && $_POST['ajax'] === '1')
        || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
}

function sfbc_send_json_and_exit(array $payload): void
{
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit;
}

/**
 * Shared login controller for frontend/staff_login.php and frontend/admin_login.php.
 */
function sfbc_handle_portal_login_page(mysqli $conn, string $portal): array
{
    if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
        $dest = ($_SESSION['admin_role'] ?? 'receptionist') === 'admin' ? 'admin_dashboard' : 'dashboard';
        header("Location: $dest");
        exit;
    }

    $configs = [
        'staff' => [
            'table' => 'receptionists',
            'role' => 'receptionist',
            'userType' => 'receptionist',
            'loginSource' => 'reception',
            'recaptchaAction' => 'staff_login',
            'rateKey' => 'login_attempt',
            'redirectDest' => 'dashboard',
            'pageSlug' => 'staff_login',
            'checkPortalLock' => true,
            'lockLabel' => 'Receptionist logged in via 24h trusted device bypass',
            'trustedLogAction' => 'Login Trusted Device',
            'trustedLogEvent' => 'Receptionist logged in via trusted device (MFA skipped)',
            'mfaLogEvent' => 'OTP dispatched for Receptionist MFA (step 2)',
            'badPwEventPrefix' => 'Failed login attempt (bad password) for user: ',
            'unknownUserEventPrefix' => 'Failed login attempt (unknown username): ',
            'lockPermMsg' => 'Access Denied: This staff account has been administrative-locked / suspended by the Resort Administrator. Please contact management.',
            'lockTempPrefix' => 'Account Temporarily Locked: Exceeded maximum allowed login attempts. For security reasons, please wait ',
            'lockTempSuffix' => ' minute(s) before trying again.',
            'rateFailMsg' => 'Login rate limit exceeded',
            'recaptchaFailPrefix' => 'reCAPTCHA failed on staff login (score: ',
            'csrfFailMsg' => 'CSRF verification failed on login attempt',
        ],
        'admin' => [
            'table' => 'administrators',
            'role' => 'admin',
            'userType' => 'admin',
            'loginSource' => 'admin',
            'recaptchaAction' => 'admin_login',
            'rateKey' => 'login_attempt_admin',
            'redirectDest' => 'admin_dashboard',
            'pageSlug' => 'admin_login',
            'checkPortalLock' => false,
            'lockLabel' => 'Logged in via 24h trusted device bypass',
            'trustedLogAction' => 'Login Trusted Device',
            'trustedLogEvent' => 'Admin logged in via trusted device (MFA skipped)',
            'mfaLogEvent' => 'OTP dispatched for administrator MFA',
            'badPwEventPrefix' => 'Failed admin login (bad password) for user: ',
            'unknownUserEventPrefix' => 'Failed admin login (unknown username): ',
            'lockPermMsg' => 'Access denied: This administrator account has been locked or suspended. Please contact the system administrator.',
            'lockTempPrefix' => 'Account Temporarily Locked: Exceeded maximum allowed login attempts. Please wait ',
            'lockTempSuffix' => ' minute(s) before trying again.',
            'rateFailMsg' => 'Admin login rate limit exceeded',
            'recaptchaFailPrefix' => 'reCAPTCHA failed on admin login (score: ',
            'csrfFailMsg' => 'CSRF verification failed on admin login attempt',
        ],
    ];

    $cfg = $configs[$portal] ?? $configs['staff'];
    $error = '';
    $is_ajax = sfbc_is_ajax_request();

    $isStaffPortalLocked = false;
    $staffPortalLockMsg = '';

    if ($cfg['checkPortalLock']) {
        $portalLockQuery = $conn->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('staff_portal_locked', 'staff_portal_locked_msg')");
        $portalSettings = [];
        if ($portalLockQuery) {
            while ($row = $portalLockQuery->fetch_assoc()) {
                $portalSettings[$row['setting_key']] = $row['setting_value'];
            }
        }
        $isStaffPortalLocked = ($portalSettings['staff_portal_locked'] ?? '0') === '1';
        $staffPortalLockMsg = !empty($portalSettings['staff_portal_locked_msg'])
            ? $portalSettings['staff_portal_locked_msg']
            : 'Front Desk Reception Portal is currently locked for system maintenance. Please contact the Resort Administrator.';
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($cfg['checkPortalLock'] && $isStaffPortalLocked) {
            $error = $staffPortalLockMsg;
            if ($is_ajax) {
                sfbc_send_json_and_exit(['success' => false, 'message' => $error, 'portal_locked' => true]);
            }
        } else {
            $recaptchaToken = $_POST['g-recaptcha-response'] ?? '';
            $recaptchaResult = recaptcha_verify($recaptchaToken, $cfg['recaptchaAction']);
            if (!$recaptchaResult['success']) {
                $error = 'Security check failed. Please refresh and try again.';
                SecurityLogger::log($conn, 'RECAPTCHA_FAIL', $cfg['recaptchaFailPrefix'] . $recaptchaResult['score'] . ')', SecurityLogger::LEVEL_WARNING);
                if ($is_ajax) {
                    sfbc_send_json_and_exit(['success' => false, 'message' => $error]);
                }
            } else {
                $rateStatus = RateLimiter::check($conn, $cfg['rateKey'], 5, 900);
                if (!$rateStatus['allowed']) {
                    $error = "Too many failed login attempts. Please wait {$rateStatus['retry_after']} seconds before trying again.";
                    SecurityLogger::log($conn, 'RATE_LIMIT_TRIGGER', $cfg['rateFailMsg'], SecurityLogger::LEVEL_WARNING);
                    if ($is_ajax) {
                        sfbc_send_json_and_exit(['success' => false, 'message' => $error]);
                    }
                } elseif (!verify_csrf_token()) {
                    $error = 'Security validation failed (Invalid or expired CSRF token). Please refresh and try again.';
                    SecurityLogger::log($conn, 'CSRF_MISMATCH', $cfg['csrfFailMsg'], SecurityLogger::LEVEL_WARNING);
                    if ($is_ajax) {
                        sfbc_send_json_and_exit(['success' => false, 'message' => $error]);
                    }
                } else {
                    $username = Validator::sanitize($_POST['username'] ?? '');
                    $password = $_POST['password'] ?? '';

                    if (!empty($username) && !empty($password)) {
                        $table = $cfg['table'];
                        $stmt = $conn->prepare("SELECT id, username, password, email FROM `{$table}` WHERE LOWER(username) = LOWER(?) LIMIT 1");
                        $stmt->bind_param("s", $username);
                        $stmt->execute();
                        $result = $stmt->get_result();

                        if ($row = $result->fetch_assoc()) {
                            $username = (string) ($row['username'] ?? $username);
                            $lockStatus = RateLimiter::checkAccountLockout($conn, (int)$row['id'], $table);
                            if ($lockStatus['locked']) {
                                if (!empty($lockStatus['is_permanent'])) {
                                    $error = $cfg['lockPermMsg'];
                                } else {
                                    $mins = (int)ceil($lockStatus['seconds_remaining'] / 60);
                                    $error = $cfg['lockTempPrefix'] . $mins . $cfg['lockTempSuffix'];
                                }
                                SecurityLogger::log($conn, 'ACCOUNT_LOCKED', "Locked account login attempt for user: {$username}", SecurityLogger::LEVEL_WARNING, $username);
                                if ($is_ajax) {
                                    sfbc_send_json_and_exit(['success' => false, 'message' => $error]);
                                }
                            } elseif (pw_verify($password, $row['password'])) {
                                if (pw_needs_rehash($row['password'])) {
                                    $newHash = pw_hash($password);
                                    $upd = $conn->prepare("UPDATE `{$table}` SET password = ? WHERE id = ?");
                                    $upd->bind_param("si", $newHash, $row['id']);
                                    $upd->execute();
                                    $upd->close();
                                }

                                if (is_device_trusted((int)$row['id'], $cfg['userType'], $conn)) {
                                    require_once dirname(__DIR__) . '/helpers/pin_helper.php';
                                    if (sfbc_pin_has_configured($conn, (int)$row['id'], $cfg['userType'])) {
                                        session_regenerate_id(true);

                                        $_SESSION['pin_pending_admin_id']       = (int)$row['id'];
                                        $_SESSION['pin_pending_admin_username'] = $username;
                                        $_SESSION['pin_pending_admin_role']     = $cfg['role'];
                                        $_SESSION['pin_pending_admin_usertype'] = $cfg['userType'];
                                        $_SESSION['pin_mode']                   = 'login';
                                        $_SESSION['login_source']               = $cfg['loginSource'];
                                        sfbc_set_login_portal_cookie($cfg['loginSource']);

                                        RateLimiter::clearFailedLogins($conn, (int)$row['id'], $table);
                                        SecurityLogger::log($conn, 'MFA_PIN_REQUIRED', "Trusted device requires 6-digit security PIN ({$cfg['userType']})", SecurityLogger::LEVEL_INFO, $username);

                                        if ($is_ajax) {
                                            sfbc_send_json_and_exit([
                                                'success'  => true,
                                                'mfa'      => true,
                                                'pin'      => true,
                                                'redirect' => 'verify_pin'
                                            ]);
                                        }

                                        header('Location: verify_pin');
                                        exit;
                                    }

                                    session_regenerate_id(true);
                                    $_SESSION['admin_logged_in']    = true;
                                    $_SESSION['admin_username']     = $username;
                                    $_SESSION['admin_role']         = $cfg['role'];
                                    $_SESSION['login_source']       = $cfg['loginSource'];
                                    $_SESSION['session_start_time'] = time();
                                    $_SESSION['last_activity']      = time();
                                    sfbc_set_login_portal_cookie($cfg['loginSource']);
                                    admin_session_register($conn, (int)$row['id'], $cfg['userType'], $username);

                                    remember_trusted_device((int)$row['id'], $cfg['userType'], $conn);

                                    RateLimiter::clearFailedLogins($conn, (int)$row['id'], $table);
                                    log_activity($conn, $username, $cfg['trustedLogAction'], $cfg['lockLabel']);
                                    SecurityLogger::log($conn, 'LOGIN_SUCCESS_TRUSTED_DEVICE', $cfg['trustedLogEvent'], SecurityLogger::LEVEL_INFO, $username);

                                    if ($is_ajax) {
                                        sfbc_send_json_and_exit([
                                            'success' => true,
                                            'redirect' => $cfg['redirectDest']
                                        ]);
                                    }

                                    header('Location: ' . $cfg['redirectDest']);
                                    exit;
                                }

                                require_once dirname(__DIR__) . '/helpers/otp_helper.php';
                                require_once dirname(__DIR__) . '/services/mailer.php';

                                $adminEmail = $row['email'] ?? null;
                                if (empty($adminEmail)) {
                                    $adminEmail = $username;
                                }

                                $rawOtp = otp_generate();
                                otp_store_for_admin((int)$row['id'], $rawOtp, $conn, $cfg['userType']);
                                $sendResult = otp_send_email($adminEmail, $rawOtp, $username);

                                session_regenerate_id(true);

                                $_SESSION['mfa_pending_admin_id']       = (int)$row['id'];
                                $_SESSION['mfa_pending_admin_username'] = $username;
                                $_SESSION['mfa_pending_admin_role']     = $cfg['role'];
                                $_SESSION['mfa_pending_admin_usertype'] = $cfg['userType'];
                                $_SESSION['mfa_pending_email_hint']     = substr($adminEmail, 0, 3) . '***' . strstr($adminEmail, '@');
                                $_SESSION['otp_sent_at']                = time();
                                $_SESSION['login_source']               = $cfg['loginSource'];
                                sfbc_set_login_portal_cookie($cfg['loginSource']);

                                RateLimiter::clearFailedLogins($conn, (int)$row['id'], $table);
                                SecurityLogger::log($conn, 'MFA_OTP_SENT', $cfg['mfaLogEvent'], SecurityLogger::LEVEL_INFO, $username);

                                if ($is_ajax) {
                                    sfbc_send_json_and_exit([
                                        'success' => true,
                                        'mfa' => true,
                                        'redirect' => 'verify_otp'
                                    ]);
                                }

                                header("Location: verify_otp");
                                exit;
                            } else {
                                RateLimiter::hit($conn, $cfg['rateKey']);
                                RateLimiter::recordFailedLogin($conn, (int)$row['id'], 5, 15, $table);
                                $error = 'Invalid username or password.';
                                SecurityLogger::log($conn, 'FAILED_LOGIN', $cfg['badPwEventPrefix'] . $username, SecurityLogger::LEVEL_WARNING, $username);
                            }
                        } else {
                            RateLimiter::hit($conn, $cfg['rateKey']);
                            $error = 'Invalid username or password.';
                            SecurityLogger::log($conn, 'FAILED_LOGIN', $cfg['unknownUserEventPrefix'] . $username, SecurityLogger::LEVEL_WARNING, $username);
                        }
                        $stmt->close();
                    } else {
                        $error = 'Please enter both username and password.';
                    }
                }
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit([
                'success' => false,
                'message' => $error
            ]);
        }
    }

    return compact('error', 'isStaffPortalLocked', 'staffPortalLockMsg');
}

function sfbc_set_login_portal_cookie(string $loginSource): void
{
    if (headers_sent()) {
        return;
    }
    $portal = ($loginSource === 'admin') ? 'admin' : 'staff';
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? 80) == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    setcookie('sfbc_login_portal', $portal, [
        'expires'  => time() + (86400 * 30),
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function sfbc_handle_verify_otp_page(mysqli $conn): array
{
    if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
        $dest = ($_SESSION['admin_role'] ?? 'receptionist') === 'admin' ? 'admin_dashboard' : 'dashboard';
        header("Location: $dest");
        exit;
    }

    $loginSource = $_SESSION['login_source']
        ?? (($_SESSION['mfa_pending_admin_role'] ?? '') === 'admin' ? 'admin' : ($_COOKIE['sfbc_login_portal'] ?? 'staff'));
    $loginPage   = ($loginSource === 'admin') ? 'admin_login' : 'staff_login';

    if (!isset($_SESSION['mfa_pending_admin_id'])) {
        header("Location: $loginPage");
        exit;
    }

    $adminId   = (int)$_SESSION['mfa_pending_admin_id'];
    $username  = $_SESSION['mfa_pending_admin_username'] ?? 'Admin';
    $role      = $_SESSION['mfa_pending_admin_role'] ?? 'receptionist';
    $userType  = $_SESSION['mfa_pending_admin_usertype'] ?? ($role === 'admin' ? 'admin' : 'receptionist');
    $userTable = ($userType === 'receptionist') ? 'receptionists' : 'administrators';
    $emailHint = $_SESSION['mfa_pending_email_hint'] ?? 'your registered email';

    $error = '';
    $isOtpExpired = false;
    $is_ajax = sfbc_is_ajax_request();
    $otpExpiryTotalSeconds = (defined('OTP_EXPIRY_MINUTES') ? (int)OTP_EXPIRY_MINUTES : 10) * 60;
    $resendCooldownTotalSeconds = defined('OTP_RESEND_COOLDOWN') ? (int)OTP_RESEND_COOLDOWN : 60;

    if (isset($_POST['action']) && $_POST['action'] === 'resend') {
        if (!verify_csrf_token()) {
            $res = ['success' => false, 'message' => 'Security token invalid. Please refresh.'];
        } else {
            $lastSent = (int)($_SESSION['otp_sent_at'] ?? 0);
            $elapsed = time() - $lastSent;
            if ($elapsed < $resendCooldownTotalSeconds) {
                $wait = $resendCooldownTotalSeconds - $elapsed;
                $res = [
                    'success' => false,
                    'message' => "Please wait {$wait} seconds before requesting a new code.",
                    'resend_cooldown' => $wait,
                ];
            } else {
                $stmt = $conn->prepare("SELECT email FROM `{$userTable}` WHERE id = ?");
                $stmt->bind_param('i', $adminId);
                $stmt->execute();
                $emailRes = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $targetEmail = !empty($emailRes['email']) ? $emailRes['email'] : $username;

                $newOtp = otp_generate();
                otp_store_for_admin($adminId, $newOtp, $conn, $userType);
                $sendRes = otp_send_email($targetEmail, $newOtp, $username);

                $_SESSION['otp_sent_at'] = time();
                SecurityLogger::log($conn, 'MFA_OTP_RESEND', "User requested OTP resend ({$userType})", SecurityLogger::LEVEL_INFO, $username);

                if ($sendRes['success']) {
                    $freshRemaining = otp_get_admin_remaining_seconds($adminId, $conn, $userType);
                    $res = [
                        'success' => true,
                        'message' => 'A new 6-digit code has been sent to your email.',
                        'expires_in' => $freshRemaining > 0 ? $freshRemaining : $otpExpiryTotalSeconds,
                        'resend_cooldown' => $resendCooldownTotalSeconds,
                    ];
                } else {
                    $res = ['success' => false, 'message' => 'Failed to send email. Please try again later.'];
                }
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit($res);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!isset($_POST['action']) || $_POST['action'] === 'verify')) {
        if (!verify_csrf_token()) {
            $error = 'Security validation failed (Invalid or expired CSRF token).';
            SecurityLogger::log($conn, 'CSRF_MISMATCH', 'CSRF verification failed on OTP verify', SecurityLogger::LEVEL_WARNING);
        } else {
            $otp = trim($_POST['otp'] ?? '');

            if (empty($otp)) {
                $error = 'Please enter the 6-digit verification code.';
            } elseif (!preg_match('/^[0-9]{6}$/', $otp)) {
                $error = 'Verification code must be exactly 6 numeric digits.';
            } else {
                $verify = otp_verify_admin($adminId, $otp, $conn, $userType);

                if ($verify['success']) {
                    session_regenerate_id(true);

                    $_SESSION['admin_logged_in']    = true;
                    $_SESSION['admin_username']     = $username;
                    $_SESSION['admin_role']         = $role;
                    $_SESSION['session_start_time'] = time();
                    $_SESSION['last_activity']      = time();
                    admin_session_register($conn, $adminId, $userType, $username);

                    remember_trusted_device($adminId, $userType, $conn);

                    unset($_SESSION['mfa_pending_admin_id']);
                    unset($_SESSION['mfa_pending_admin_username']);
                    unset($_SESSION['mfa_pending_admin_role']);
                    unset($_SESSION['mfa_pending_email_hint']);
                    unset($_SESSION['otp_sent_at']);

                    log_activity($conn, $username, 'Login MFA', 'Completed 2FA verification successfully');
                    SecurityLogger::log($conn, 'LOGIN_SUCCESS_MFA', "Admin completed MFA and logged in ({$role})", SecurityLogger::LEVEL_INFO, $username);

                    $dest = $role === 'admin' ? 'admin_dashboard' : 'dashboard';

                    if ($is_ajax) {
                        sfbc_send_json_and_exit([
                            'success' => true,
                            'redirect' => $dest
                        ]);
                    }

                    header("Location: $dest");
                    exit;
                } else {
                    if ($verify['reason'] === 'locked_out') {
                        unset($_SESSION['mfa_pending_admin_id']);
                        SecurityLogger::log($conn, 'MFA_LOCKOUT', "MFA locked out due to max failed attempts for user: {$username}", SecurityLogger::LEVEL_WARNING, $username);
                        $error = 'Maximum verification attempts exceeded. Please sign in again.';
                        if ($is_ajax) {
                            sfbc_send_json_and_exit(['success' => false, 'message' => $error, 'redirect' => $loginPage]);
                        }
                        header("Location: $loginPage");
                        exit;
                    } elseif ($verify['reason'] === 'expired_or_not_found') {
                        $isOtpExpired = true;
                        $error = 'Verification code expired or not found. Please click "Resend Code".';
                    } else {
                        $rem = $verify['remaining'] ?? 0;
                        $error = "Invalid code. {$rem} attempt(s) remaining.";
                        SecurityLogger::log($conn, 'MFA_FAILED_ATTEMPT', "Failed MFA OTP attempt for user: {$username}", SecurityLogger::LEVEL_WARNING, $username);
                    }
                }
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit([
                'success' => false,
                'message' => $error,
                'expired' => $isOtpExpired,
            ]);
        }
    }

    $otpRemainingSeconds = otp_get_admin_remaining_seconds($adminId, $conn, $userType);
    $lastSentAt = (int)($_SESSION['otp_sent_at'] ?? 0);
    $resendRemainingSeconds = $lastSentAt > 0
        ? max(0, $resendCooldownTotalSeconds - (time() - $lastSentAt))
        : 0;

    return compact(
        'loginSource',
        'loginPage',
        'emailHint',
        'error',
        'otpRemainingSeconds',
        'otpExpiryTotalSeconds',
        'resendRemainingSeconds',
        'resendCooldownTotalSeconds'
    );
}

function sfbc_handle_forgot_password_page(mysqli $conn): array
{
    if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true
        || empty($_SESSION['admin_role']) || $_SESSION['admin_role'] !== 'admin') {
        http_response_code(404);
        header('Location: admin_login');
        exit;
    }

    $portal = isset($_GET['portal']) && $_GET['portal'] === 'admin' ? 'admin' : 'staff';
    $error = '';
    $success = '';
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token()) {
            $error = 'Invalid security token. Please refresh the page.';
        } else {
            $recaptchaToken = $_POST['g-recaptcha-response'] ?? '';
            $recaptchaResult = recaptcha_verify($recaptchaToken, 'forgot_password');

            if (!$recaptchaResult['success']) {
                $error = !empty($recaptchaResult['error'])
                    ? 'Security check failed: ' . $recaptchaResult['error']
                    : 'Automated bot activity detected. Please try again.';
            } else {
                $email = trim($_POST['email'] ?? '');

                if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Please enter a valid email address.';
                } else {
                    $user = null;
                    $foundUserType = null;

                    $lookups = [
                        'admin' => 'administrators',
                        'receptionist' => 'receptionists',
                    ];

                    if ($portal === 'admin') {
                        $lookups = ['admin' => 'administrators'];
                    }

                    foreach ($lookups as $uType => $tableName) {
                        $stmt = $conn->prepare("SELECT id, username, email FROM `{$tableName}` WHERE email = ? OR username = ? LIMIT 1");
                        if ($stmt) {
                            $stmt->bind_param('ss', $email, $email);
                            $stmt->execute();
                            $row = $stmt->get_result()->fetch_assoc();
                            $stmt->close();
                            if ($row) {
                                $user = $row;
                                $foundUserType = $uType;
                                break;
                            }
                        }
                    }

                    if ($user) {
                        $recipientEmail = !empty($user['email']) && filter_var($user['email'], FILTER_VALIDATE_EMAIL)
                            ? $user['email']
                            : (filter_var($user['username'], FILTER_VALIDATE_EMAIL) ? $user['username'] : '');

                        if ($recipientEmail) {
                            $rawToken = pwd_reset_create_token((int)$user['id'], $conn, $_SERVER['REMOTE_ADDR'] ?? '', $foundUserType);

                            $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443 ? 'https://' : 'http://';
                            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                            $pathDir = rtrim(dirname($_SERVER['REQUEST_URI'] ?? '/frontend/'), '/\\');
                            $resetUrl = $protocol . $host . $pathDir . '/reset_password?token=' . urlencode($rawToken);

                            $displayName = !empty($user['username']) ? explode('@', $user['username'])[0] : 'Staff Member';
                            pwd_reset_send_email($recipientEmail, ucfirst($displayName), $resetUrl);
                        }
                    }

                    $success = 'If an account exists with that email, we have sent password reset instructions to your inbox.';
                }
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit([
                'success' => empty($error),
                'message' => $error ?: $success
            ]);
        }
    }

    return compact('portal', 'error', 'success');
}

function sfbc_handle_reset_password_page(mysqli $conn): array
{
    if (isset($_GET['token']) && $_GET['token'] !== '') {
        $_SESSION['pwd_reset_token'] = trim($_GET['token']);
        header('Location: reset_password');
        exit;
    }

    $rawToken = trim($_SESSION['pwd_reset_token'] ?? $_POST['token'] ?? '');
    $verification = pwd_reset_verify_token($rawToken, $conn);

    $error = '';
    $success = '';
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token()) {
            $error = 'Invalid security token. Please refresh the page.';
        } elseif (!$verification['valid']) {
            $error = $verification['error'];
        } else {
            $newPassword = $_POST['password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            $result = pwd_reset_complete($rawToken, $newPassword, $confirmPassword, $conn);
            if ($result['success']) {
                $success = $result['message'];
                unset($_SESSION['pwd_reset_token']);
            } else {
                $error = $result['message'];
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit([
                'success' => empty($error),
                'message' => $error ?: $success,
                'error'   => $error,
                'role'    => $verification['role'] ?? 'admin'
            ]);
        }
    }

    return compact('rawToken', 'verification', 'error', 'success');
}

function sfbc_handle_admin_reauth_page(mysqli $conn): array
{
    $allowedReturns = ['admin_refunds', 'settings', 'admin_sessions'];
    $return = (string)($_GET['return'] ?? $_POST['return'] ?? 'admin_refunds');
    if (!in_array($return, $allowedReturns, true)) {
        $return = 'admin_refunds';
    }
    $error = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_csrf_token();
        $password = (string)($_POST['password'] ?? '');
        $username = (string)($_SESSION['admin_username'] ?? '');
        $stmt = $conn->prepare('SELECT password FROM administrators WHERE username=? LIMIT 1');
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row && pw_verify($password, (string)$row['password'])) {
            admin_session_revoke_current($conn);
            $_SESSION['password_confirmed_at'] = time();
            session_regenerate_id(true);
            admin_session_register($conn, (int)$_SESSION['admin_account_id'], 'admin', $username);
            SecurityLogger::log($conn, 'STEP_UP_AUTH_SUCCESS', 'Password confirmed for a sensitive administrator action.', SecurityLogger::LEVEL_INFO, $username);
            header('Location: ' . $return . (str_starts_with($return, 'settings') ? '?tab=property' : ''));
            exit;
        }
        $error = 'Password is incorrect.';
        SecurityLogger::log($conn, 'STEP_UP_AUTH_FAILED', 'Incorrect password during step-up authentication.', SecurityLogger::LEVEL_WARNING, $username);
    }

    return compact('return', 'error');
}

function sfbc_sanitize_pin_return_url(?string $rawUrl, string $fallback): string
{
    $url = trim((string)$rawUrl);
    if ($url === '' || str_contains($url, 'verify_pin') || str_contains($url, 'logout')) {
        return $fallback;
    }
    $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
    $query = (string)(parse_url($url, PHP_URL_QUERY) ?? '');
    $base = basename($path);
    if ($base === '' || !preg_match('/^[a-zA-Z0-9_\-]+\.php$|^[a-zA-Z0-9_\-]+$/', $base)) {
        return $fallback;
    }
    $base = preg_replace('/\.php$/', '', $base) ?? $base;
    return $query !== '' ? ($base . '?' . $query) : $base;
}

function sfbc_handle_verify_pin_page(mysqli $conn): array
{
    require_once dirname(__DIR__) . '/helpers/pin_helper.php';
    require_once dirname(__DIR__) . '/helpers/admin_session_helper.php';
    require_once dirname(__DIR__) . '/helpers/device_trust_helper.php';

    $isUnlockMode = (
        isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true
        && !empty($_SESSION['pin_locked'])
    );
    $isLoginMode = (
        !empty($_SESSION['pin_pending_admin_id'])
        && (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true)
    );

    if (isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true && !$isUnlockMode) {
        $dest = ($_SESSION['admin_role'] ?? 'receptionist') === 'admin' ? 'admin_dashboard' : 'dashboard';
        header("Location: {$dest}");
        exit;
    }

    if (!$isUnlockMode && !$isLoginMode) {
        $src = $_SESSION['login_source'] ?? ($_COOKIE['sfbc_login_portal'] ?? 'staff');
        header('Location: ' . ($src === 'admin' ? 'admin_login' : 'staff_login'));
        exit;
    }

    if ($isUnlockMode) {
        $userId      = (int)($_SESSION['admin_account_id'] ?? 0);
        $username    = (string)($_SESSION['admin_username'] ?? 'Staff');
        $role        = (string)($_SESSION['admin_role'] ?? 'receptionist');
        $userType    = (string)($_SESSION['admin_user_type'] ?? ($role === 'admin' ? 'admin' : 'receptionist'));
        $loginSource = (string)($_SESSION['login_source'] ?? ($role === 'admin' ? 'admin' : 'reception'));
        $mode        = 'unlock';
    } else {
        $userId      = (int)($_SESSION['pin_pending_admin_id'] ?? 0);
        $username    = (string)($_SESSION['pin_pending_admin_username'] ?? 'Staff');
        $role        = (string)($_SESSION['pin_pending_admin_role'] ?? 'receptionist');
        $userType    = (string)($_SESSION['pin_pending_admin_usertype'] ?? ($role === 'admin' ? 'admin' : 'receptionist'));
        $loginSource = (string)($_SESSION['login_source'] ?? ($role === 'admin' ? 'admin' : 'reception'));
        $mode        = 'login';
    }

    $defaultDest = ($role === 'admin') ? 'admin_dashboard' : 'dashboard';
    $loginPage   = ($loginSource === 'admin') ? 'admin_login' : 'staff_login';
    $error       = '';
    $is_ajax     = sfbc_is_ajax_request();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token()) {
            $error = 'Security validation failed (Invalid or expired CSRF token).';
            SecurityLogger::log($conn, 'CSRF_MISMATCH', 'CSRF verification failed on PIN verify', SecurityLogger::LEVEL_WARNING, $username);
        } else {
            $pin = trim((string)($_POST['pin'] ?? ''));
            $verify = sfbc_pin_verify($conn, $userId, $userType, $pin, $username);

            if ($verify['success']) {
                session_regenerate_id(true);

                if ($mode === 'login') {
                    $_SESSION['admin_logged_in']    = true;
                    $_SESSION['admin_username']     = $username;
                    $_SESSION['admin_role']         = $role;
                    $_SESSION['session_start_time'] = time();
                    $_SESSION['last_activity']      = time();
                    admin_session_register($conn, $userId, $userType, $username);
                    remember_trusted_device($userId, $userType, $conn);

                    unset(
                        $_SESSION['pin_pending_admin_id'],
                        $_SESSION['pin_pending_admin_username'],
                        $_SESSION['pin_pending_admin_role'],
                        $_SESSION['pin_pending_admin_usertype'],
                        $_SESSION['pin_mode']
                    );

                    log_activity($conn, $username, 'Login Security PIN', 'Verified 6-digit PIN on trusted device');
                    SecurityLogger::log($conn, 'LOGIN_SUCCESS_PIN', "User logged in with 6-digit PIN ({$userType})", SecurityLogger::LEVEL_INFO, $username);
                    $redirect = $defaultDest;
                } else {
                    $_SESSION['last_activity'] = time();
                    $returnUrl = sfbc_sanitize_pin_return_url($_SESSION['pin_return_url'] ?? '', $defaultDest);
                    unset($_SESSION['pin_locked'], $_SESSION['pin_mode'], $_SESSION['pin_return_url']);
                    admin_session_register($conn, $userId, $userType, $username);

                    log_activity($conn, $username, 'Session Unlocked', 'Unlocked idle session with 6-digit PIN');
                    SecurityLogger::log($conn, 'IDLE_UNLOCK_PIN', "Idle session unlocked via 6-digit PIN ({$userType})", SecurityLogger::LEVEL_INFO, $username);
                    $redirect = $returnUrl;
                }

                if ($is_ajax) {
                    sfbc_send_json_and_exit(['success' => true, 'redirect' => $redirect]);
                }

                header("Location: {$redirect}");
                exit;
            }

            $error = $verify['message'];
            if (!empty($verify['locked'])) {
                session_unset();
                session_destroy();
                if ($is_ajax) {
                    sfbc_send_json_and_exit([
                        'success'  => false,
                        'locked'   => true,
                        'message'  => $error,
                        'redirect' => $loginPage,
                    ]);
                }
            }
        }

        if ($is_ajax) {
            sfbc_send_json_and_exit([
                'success' => false,
                'message' => $error,
            ]);
        }
    }

    return compact('username', 'role', 'userType', 'loginSource', 'loginPage', 'mode', 'error');
}
