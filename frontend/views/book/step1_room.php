<?php
$fallback = sfbc_room_fallback_galleries()[$room_type][0] ?? 'assets/hero-slide-4-hd.png';
$photo = sfbc_resolve_room_photo($room_photo, $fallback);
?>
<section class="bk-card stay-confirm">
    <img data-fallback="<?= htmlspecialchars($fallback) ?>" class="stay-cover" src="<?= htmlspecialchars($photo, ENT_QUOTES) ?>" alt="">
    <div class="stay-content">
        <div class="stay-heading">
            <h1><?= htmlspecialchars($roomTitle) ?></h1>
            <?php if ($available_rooms !== null): ?>
                <span class="stay-stock <?= $available_rooms === 0 ? 'sold-out' : '' ?>">
                    <?= $available_rooms === 0 ? 'Sold out for these dates' : 'Available' ?>
                </span>
            <?php endif; ?>
        </div>
        <p class="stay-occupancy">
            <?= $roomNumber !== '' ? htmlspecialchars($roomNumber) . ' &middot; ' : '' ?>
            <?= (int)$guests_total ?> guest<?= $guests_total == 1 ? '' : 's' ?>
            <?php if ($has_breakfast): ?> &middot; Breakfast included<?php endif; ?>
        </p>
        <?php if ($extra_adults || $extra_children): ?>
            <p>Includes <?= (int)$extra_adults ?> extra adult<?= $extra_adults == 1 ? '' : 's' ?> and <?= (int)$extra_children ?> <?= $extra_children == 1 ? 'child' : 'children' ?>.</p>
        <?php endif; ?>
        <div class="stay-edit-row">
            <div>
                <strong><?= htmlspecialchars($checkin_fmt) ?> &ndash; <?= htmlspecialchars($checkout_fmt) ?></strong>
                <span><?= (int)$nights ?> night<?= $nights == 1 ? '' : 's' ?></span>
            </div>
            <button type="button" id="openAvailabilityCalBtn">Change dates</button>
            <button type="button" id="editRoomBtn">Edit room &amp; guests</button>
        </div>
    </div>
</section>

<details class="bk-card promo-entry" <?= $applied_promo_code || isset($_POST['apply_promo']) ? 'open' : '' ?>>
    <summary>Have a promo code?</summary>
    <div class="promo-controls">
        <input type="text" name="promo_code" aria-label="Promo code" placeholder="Enter code" value="<?= htmlspecialchars($applied_promo_code ?? '') ?>">
        <button type="submit" name="apply_promo" value="1">Apply</button>
        <?php if ($applied_promo_code): ?>
            <button type="submit" name="remove_promo" value="1">Remove</button>
        <?php endif; ?>
    </div>
    <?php if ($applied_promo_code && $discount_amount > 0): ?>
        <p role="status">You saved &#8369;<?= number_format($discount_amount, 2) ?>.</p>
    <?php elseif (isset($_POST['apply_promo'])): ?>
        <p role="status">This code didn&rsquo;t reduce your total. Check the code and your stay dates.</p>
    <?php endif; ?>
</details>

<div class="bk-actions">
    <a href="<?= htmlspecialchars($roomsUrl) ?>" class="btn-bk-back">&larr; Back</a>
    <input type="hidden" name="action" value="go_step_2">
    <?php include __DIR__ . '/_mobile_amounts.php'; ?>
    <button type="submit" class="btn-bk-next" <?php echo ($available_rooms === 0) ? 'disabled' : ''; ?>>Continue to guest details &rarr;</button>
</div>
