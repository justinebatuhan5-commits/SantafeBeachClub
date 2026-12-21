<?php
$estimated = round($pricing['subtotal'] * .8, 2);
?>
<div class="bk-mobile-amounts" aria-live="polite">
    <?php foreach (['Stay total' => [$total_amount, $estimated], 'Due now' => [$deposit_amount, 0], 'Remaining' => [$total_amount - $deposit_amount, $estimated]] as $label => [$standard, $discounted]): ?>
        <span><?= $label ?><strong data-regular="<?= number_format($standard, 2) ?>" data-estimate="<?= number_format($discounted, 2) ?>">₱<?= number_format($standard, 2) ?></strong></span>
    <?php endforeach; ?>
</div>
