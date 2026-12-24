<?php
// Guest pages only. Keeps mobile search/layout enhancements while using the top hamburger menu.
$mobileBase = htmlspecialchars($nav_base ?? '', ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $mobileBase ?>assets/css/mobile-guest.css?v=<?= filemtime(__DIR__ . '/../assets/css/mobile-guest.css') ?>" media="screen and (max-width: 767px)">
<script src="<?= $mobileBase ?>assets/js/mobile-guest.js?v=<?= filemtime(__DIR__ . '/../assets/js/mobile-guest.js') ?>" defer></script>
