<?php
declare(strict_types=1);

/**
 * pin_helper.php — 6-Digit Staff Security PIN Helper
 *
 * Manages hashed 6-digit PINs for administrators and receptionists:
 *  - Required on trusted-device re-logins (when Email OTP is bypassed)
 *  - Used to unlock after 15-minute idle timeout without re-entering password
 *  - Locks account after 5 consecutive failed attempts (unlockable by Admin in Staff Management)
 */

require_once __DIR__ . '/rate_limiter.php';
require_once __DIR__ . '/security_logger.php';

const SFBC_PIN_MAX_ATTEMPTS = 5;

function sfbc_pin_is_valid_format(string $pin): bool
{
    return preg_match('/^[0-9]{6}$/', $pin) === 1;
}

function sfbc_pin_table(string $userType): string
{
    return ($userType === 'admin') ? 'administrators' : 'receptionists';
}

function sfbc_pin_has_configured(mysqli $conn, int $userId, string $userType): bool
{
    if ($userId < 1) {
        return false;
    }
    $table = sfbc_pin_table($userType);
    $stmt = $conn->prepare("SELECT security_pin_hash FROM `{$table}` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return !empty($row['security_pin_hash']);
}

function sfbc_pin_set(mysqli $conn, int $userId, string $userType, string $pin): bool
{
    if ($userId < 1 || !sfbc_pin_is_valid_format($pin)) {
        return false;
    }
    $table = sfbc_pin_table($userType);
    $hash = password_hash($pin, PASSWORD_BCRYPT);
    $stmt = $conn->prepare("UPDATE `{$table}` SET security_pin_hash = ?, pin_failed_attempts = 0, pin_updated_at = NOW() WHERE id = ?");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('si', $hash, $userId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function sfbc_pin_clear(mysqli $conn, int $userId, string $userType): bool
{
    if ($userId < 1) {
        return false;
    }
    $table = sfbc_pin_table($userType);
    $stmt = $conn->prepare("UPDATE `{$table}` SET security_pin_hash = NULL, pin_failed_attempts = 0, pin_updated_at = NULL WHERE id = ?");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Verify a 6-digit security PIN for an admin or receptionist.
 * Locks the account after 5 consecutive wrong attempts.
 *
 * @return array{success:bool, locked:bool, attempts_left:int, message:string}
 */
function sfbc_pin_verify(mysqli $conn, int $userId, string $userType, string $pin, string $username = ''): array
{
    $table = sfbc_pin_table($userType);
    $lockStatus = RateLimiter::checkAccountLockout($conn, $userId, $table);
    if ($lockStatus['locked']) {
        return [
            'success' => false,
            'locked' => true,
            'attempts_left' => 0,
            'message' => 'This account is locked due to too many failed attempts. Please contact an administrator to unlock it.',
        ];
    }

    if (!sfbc_pin_is_valid_format($pin)) {
        return [
            'success' => false,
            'locked' => false,
            'attempts_left' => SFBC_PIN_MAX_ATTEMPTS,
            'message' => 'Please enter a valid 6-digit PIN.',
        ];
    }

    $stmt = $conn->prepare("SELECT username, security_pin_hash, pin_failed_attempts FROM `{$table}` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return [
            'success' => false,
            'locked' => false,
            'attempts_left' => 0,
            'message' => 'Unable to verify PIN right now.',
        ];
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || empty($row['security_pin_hash'])) {
        return [
            'success' => false,
            'locked' => false,
            'attempts_left' => 0,
            'message' => 'No security PIN is configured for this account.',
        ];
    }

    $acctName = $username !== '' ? $username : (string)($row['username'] ?? '');

    if (password_verify($pin, (string)$row['security_pin_hash'])) {
        $upd = $conn->prepare("UPDATE `{$table}` SET pin_failed_attempts = 0, failed_login_count = 0, locked_until = NULL WHERE id = ?");
        if ($upd) {
            $upd->bind_param('i', $userId);
            $upd->execute();
            $upd->close();
        }
        return [
            'success' => true,
            'locked' => false,
            'attempts_left' => SFBC_PIN_MAX_ATTEMPTS,
            'message' => 'PIN verified.',
        ];
    }

    $newAttempts = (int)($row['pin_failed_attempts'] ?? 0) + 1;
    if ($newAttempts >= SFBC_PIN_MAX_ATTEMPTS) {
        $lockUntil = date('Y-m-d H:i:s', strtotime('+10 years'));
        $upd = $conn->prepare("UPDATE `{$table}` SET pin_failed_attempts = ?, failed_login_count = ?, locked_until = ? WHERE id = ?");
        if ($upd) {
            $upd->bind_param('iisi', $newAttempts, $newAttempts, $lockUntil, $userId);
            $upd->execute();
            $upd->close();
        }
        SecurityLogger::log(
            $conn,
            'PIN_LOCKED_OUT',
            "Account locked after " . SFBC_PIN_MAX_ATTEMPTS . " failed PIN attempts: {$acctName}",
            SecurityLogger::LEVEL_WARNING,
            $acctName
        );
        return [
            'success' => false,
            'locked' => true,
            'attempts_left' => 0,
            'message' => 'Account locked after 5 incorrect PIN attempts. Ask an administrator to unlock it in Staff Management.',
        ];
    }

    $upd = $conn->prepare("UPDATE `{$table}` SET pin_failed_attempts = ? WHERE id = ?");
    if ($upd) {
        $upd->bind_param('ii', $newAttempts, $userId);
        $upd->execute();
        $upd->close();
    }

    $remaining = SFBC_PIN_MAX_ATTEMPTS - $newAttempts;
    SecurityLogger::log(
        $conn,
        'PIN_VERIFY_FAILED',
        "Incorrect security PIN for {$acctName} ({$remaining} attempt(s) left)",
        SecurityLogger::LEVEL_WARNING,
        $acctName
    );

    return [
        'success' => false,
        'locked' => false,
        'attempts_left' => $remaining,
        'message' => "Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . " remaining before account lock.",
    ];
}
