<?php
$isAdminPortal    = (($loginSource ?? 'staff') === 'admin');
$isUnlockMode     = (($mode ?? 'login') === 'unlock');
$portalSubtitle   = $isAdminPortal ? 'Administrator Portal' : 'Front Desk Operations';
$returnPortalName = $isAdminPortal ? 'Executive Login' : 'Front Desk Login';
$shortName        = explode('@', (string)($username ?? 'Staff'))[0];
?>
    <div id="authLoader" class="auth-loader-screen" aria-hidden="true">
        <div class="loader-ring-box">
            <div class="loader-ring"></div>
            <img src="assets/images/sf_logo.jpg" alt="Santa Fe Beach Club" class="loader-logo">
        </div>
        <p class="loader-caption"><?php echo $isUnlockMode ? 'Unlocking Session...' : 'Verifying Security PIN...'; ?></p>
    </div>

    <div class="bg-backdrop" aria-hidden="true"></div>
    <div class="bg-overlay" aria-hidden="true"></div>

    <main class="otp-wrapper">
        <div class="otp-brand-row">
            <div class="otp-brand">
                <img src="assets/images/sf_logo.jpg" alt="Santa Fe Beach Club" class="otp-brand-logo">
                <div class="otp-brand-text">
                    <span class="otp-brand-name">Santa Fe Beach Club</span>
                    <span class="otp-brand-sub"><?php echo $portalSubtitle; ?></span>
                </div>
            </div>
            <span class="otp-portal-pill">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                </svg>
                <?php echo $isUnlockMode ? 'Idle Lock' : 'Security PIN'; ?>
            </span>
        </div>

        <header class="otp-header">
            <h1 class="form-title"><?php echo $isUnlockMode ? 'Session Locked' : 'Enter Security PIN'; ?></h1>
            <p class="form-subtitle">
                <?php if ($isUnlockMode): ?>
                    Your session locked after inactivity. Enter your 6-digit PIN to resume as<br>
                <?php else: ?>
                    Trusted device recognized. Enter your 6-digit security PIN for<br>
                <?php endif; ?>
                <span class="email-highlight"><?php echo htmlspecialchars((string)$shortName, ENT_QUOTES, 'UTF-8'); ?></span>
            </p>
        </header>

        <div id="msgContainer">
            <?php if (!empty($error)): ?>
                <div class="error"><?php echo htmlspecialchars((string)$error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
        </div>

        <form id="pinForm" method="POST" action="verify_pin<?php echo $isUnlockMode ? '?mode=unlock' : ''; ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="ajax" value="1">
            <input type="hidden" id="fullPin" name="pin" value="">

            <div class="otp-inputs">
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 1" autofocus required>
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 2" required>
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 3" required>
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 4" required>
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 5" required>
                <input type="password" maxlength="1" class="otp-digit pin-digit" pattern="[0-9]" inputmode="numeric" autocomplete="off" aria-label="PIN Digit 6" required>
            </div>

            <button type="submit" id="verifyPinBtn" class="btn-verify">
                <span><?php echo $isUnlockMode ? 'Unlock Session' : 'Verify PIN & Sign In'; ?></span>
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="5" y1="12" x2="19" y2="12"></line>
                    <polyline points="12 5 19 12 12 19"></polyline>
                </svg>
            </button>
        </form>

        <footer class="otp-footer">
            <div class="resend-section">
                <button type="button" id="togglePinVisibilityBtn" class="btn-link">Show PIN digits</button>
            </div>
            <a href="logout" class="back-link">&larr; <?php echo $isUnlockMode ? 'Sign out & switch account' : ('Cancel and return to ' . $returnPortalName); ?></a>
        </footer>
    </main>
