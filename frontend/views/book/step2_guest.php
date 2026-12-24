<!-- STEP 2: GUEST DETAILS -->
<div class="bk-card">
    <h1 class="bk-card-title">Guest details</h1>
    <p class="guest-help">We&rsquo;ll send your booking confirmation to this email address.</p>

    <div class="bk-form-grid">
        <div class="bk-form-group">
            <label for="guest-first_name">First name <span class="req">*</span></label>
            <input type="text" id="guest-first_name" autocomplete="given-name" name="first_name" placeholder="First name" required data-validate="name" data-label="First name" style="text-transform: capitalize;" value="<?php echo htmlspecialchars($_SESSION['guest_first_name'] ?? ''); ?>">
        </div>
        <div class="bk-form-group">
            <label for="guest-last_name">Last name <span class="req">*</span></label>
            <input type="text" id="guest-last_name" autocomplete="family-name" name="last_name" placeholder="Last name" required data-validate="name" data-label="Last name" style="text-transform: capitalize;" value="<?php echo htmlspecialchars($_SESSION['guest_last_name'] ?? ''); ?>">
        </div>

        <div class="bk-form-group">
            <label for="guest-email">Email <span class="req">*</span></label>
            <input type="email" id="guest-email" autocomplete="email" name="email" placeholder="Email" required data-validate="email" data-label="Email address" value="<?php echo htmlspecialchars($_SESSION['guest_email'] ?? ''); ?>">
        </div>
        <div class="bk-form-group">
            <label for="guest-email_confirm">Confirm email <span class="req">*</span></label>
            <input type="email" id="guest-email_confirm" autocomplete="off" name="email_confirm" placeholder="Confirm email" required data-validate="email" data-label="Email confirmation" value="<?php echo htmlspecialchars($_SESSION['guest_email'] ?? ''); ?>">
        </div>

        <?php
        $country_calling_codes = sf_get_country_calling_codes();
        $phone_codes           = sf_get_distinct_calling_codes();
        $selected_country      = $_SESSION['guest_country'] ?? '';
        $is_foreign_country    = ($selected_country !== '' && $selected_country !== 'Philippines');
        $selected_country_info = ($selected_country && isset($country_calling_codes[$selected_country]))
            ? $country_calling_codes[$selected_country]
            : ['code' => '+63', 'flag' => 'PH'];
        $selected_phone_code   = $_SESSION['guest_phone_code'] ?? $selected_country_info['code'];
        ?>
        <div class="bk-form-group">
            <label for="guest-country">Country / Region <span class="req">*</span></label>
            <select id="guest-country" autocomplete="country-name" name="country" required data-label="Country / Region">
                <option value="">Select country / region</option>
                <?php
                foreach (sfbc_get_booking_countries() as $country):
                    $sel  = ($selected_country === $country) ? 'selected' : '';
                    $info = $country_calling_codes[$country] ?? ['code' => '+63', 'flag' => 'PH'];
                    echo "<option value=\"" . htmlspecialchars($country) . "\" data-dial-code=\"" . htmlspecialchars($info['code']) . "\" data-flag=\"" . htmlspecialchars($info['flag']) . "\" {$sel}>" . htmlspecialchars($country) . "</option>\n";
                endforeach;
                ?>
            </select>
        </div>
        <div class="bk-form-group">
            <label for="guest-phone" id="bkPhoneLabel"><?php if ($is_foreign_country): ?>Contact / WhatsApp Number <span style="font-weight:500; opacity:0.65;">(Optional)</span><?php else: ?>Contact Number <span class="req">*</span><?php endif; ?></label>
            <div class="bk-input-combo">
                <select name="phone_code" class="bk-select-phone" aria-label="Country Code">
                    <?php
                    foreach ($phone_codes as $item):
                        $sel = ($selected_phone_code === $item['code']) ? 'selected' : '';
                        echo "<option value=\"" . htmlspecialchars($item['code']) . "\" data-flag=\"" . htmlspecialchars($item['flag']) . "\" {$sel}>" . htmlspecialchars($item['display']) . "</option>\n";
                    endforeach;
                    ?>
                </select>
                <input type="tel" id="guest-phone" autocomplete="tel-national" name="phone" placeholder="<?php echo ($selected_phone_code === '+63') ? '09171234567' : 'e.g. 12345678'; ?>" <?php echo $is_foreign_country ? '' : 'required'; ?> data-validate="phone" data-label="Contact Number" value="<?php echo htmlspecialchars($_SESSION['guest_phone'] ?? ''); ?>">
            </div>
            <small id="bkPhoneHint" style="display:block; margin-top:0.35rem; color:#6b7280; font-size:0.78rem;"><?php echo $is_foreign_country ? 'Optional if your SIM has no roaming in the Philippines (passes &amp; OTPs are sent by Email). You may enter a WhatsApp or local PH (+63) number.' : 'Required for local guests (e.g. 09171234567).'; ?></small>
        </div>

        <div class="bk-form-group">
            <label for="guest-eta">Estimated arrival time <span class="req">*</span></label>
            <?php
                $renderEtaOptions = (!empty($eta_options) && is_array($eta_options))
                    ? $eta_options
                    : (function_exists('sf_booking_eta_catalog') ? sf_booking_eta_catalog() : [
                        '14:00' => '02:00 PM (Standard Check-in)',
                        '15:00' => '03:00 PM',
                        '16:00' => '04:00 PM',
                        '17:00' => '05:00 PM',
                        '18:00' => '06:00 PM',
                        '20:00' => '08:00 PM (Late Arrival)',
                        '22:00' => '10:00 PM+ (Late Night Arrival)',
                    ]);
                $renderSelectedEta = (isset($selected_eta) && isset($renderEtaOptions[$selected_eta]))
                    ? (string) $selected_eta
                    : (string) array_key_first($renderEtaOptions);
            ?>
            <select id="guest-eta" name="eta" required data-label="Estimated Arrival Time">
                <?php foreach ($renderEtaOptions as $etaValue => $etaLabel): ?>
                    <option value="<?php echo htmlspecialchars((string) $etaValue, ENT_QUOTES, 'UTF-8'); ?>" <?php echo ($renderSelectedEta === (string) $etaValue) ? 'selected' : ''; ?>><?php echo htmlspecialchars((string) $etaLabel, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!empty($is_same_day_checkin)): ?>
                <small style="display:block; margin-top:0.35rem; color:#6b7280; font-size:0.78rem;">Same-day check-in: past arrival times for today are hidden.</small>
            <?php endif; ?>
        </div>

        <div class="bk-form-group" style="grid-column: 1 / -1;">
            <label for="guest-comments">Special requests (optional)</label>
            <textarea id="guest-comments" name="comments" placeholder="Let us know if you need anything for your stay" rows="3"><?php echo htmlspecialchars($_SESSION['guest_comments'] ?? ''); ?></textarea>
        </div>
    </div>
</div>
<div class="bk-actions">
    <a href="book?step=1" class="btn-bk-back">&larr; Back</a>
    <input type="hidden" name="action" value="go_step_3">
    <?php include __DIR__ . '/_mobile_amounts.php'; ?>
    <button type="submit" class="btn-bk-next">Review &amp; payment &rarr;</button>
</div>
