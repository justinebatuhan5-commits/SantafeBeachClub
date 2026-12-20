<?php
// Guest pages only. Templates stay inert until the phone layout is active.
$mobileBase = htmlspecialchars($nav_base ?? '', ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="<?= $mobileBase ?>assets/css/mobile-guest.css?v=<?= filemtime(__DIR__ . '/../assets/css/mobile-guest.css') ?>" media="screen and (max-width: 767px)">
<template id="guest-mobile-template">
    <nav class="stay-dock" aria-label="Guest shortcuts">
        <a href="<?= $mobileBase ?>index" <?= $active_nav === 'home' ? 'aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10 12 3l9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z"/></svg>Home
        </a>
        <a href="<?= $mobileBase ?>rooms" <?= $active_nav === 'rooms' ? 'aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 20V9q0-4 4-4h10q4 0 4 4v11M2 18v-4q0-2 2-2h16q2 0 2 2v4ZM6 12V9h5v3m2 0V9h5v3"/></svg>Rooms
        </a>
        <a href="<?= $mobileBase ?>location" <?= $active_nav === 'location' ? 'aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10q0 5-8 12Q4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>Location
        </a>
        <button type="button" data-more aria-haspopup="dialog" aria-controls="stay-menu" aria-expanded="false"
                <?= in_array($active_nav, ['gallery', 'my_booking', 'contact'], true) ? 'aria-current="true"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/></svg>More
        </button>
    </nav>
    <dialog id="stay-menu" class="stay-menu" aria-label="More">
        <nav aria-label="All guest pages">
            <a href="<?= $mobileBase ?>index" <?= $active_nav === 'home' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10 12 3l9 7v10a1 1 0 0 1-1 1h-5v-7H9v7H4a1 1 0 0 1-1-1Z"/></svg>Home
            </a>
            <a href="<?= $mobileBase ?>rooms" <?= $active_nav === 'rooms' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 20V9q0-4 4-4h10q4 0 4 4v11M2 18v-4q0-2 2-2h16q2 0 2 2v4ZM6 12V9h5v3m2 0V9h5v3"/></svg>Rooms
            </a>
            <a href="<?= $mobileBase ?>gallery" <?= $active_nav === 'gallery' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8" cy="8" r="1.5"/><path d="m3 17 5-5 4 4 4-6 5 6"/></svg>Gallery
            </a>
            <a href="<?= $mobileBase ?>location" <?= $active_nav === 'location' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10q0 5-8 12Q4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>Location
            </a>
            <a href="<?= $mobileBase ?>contact" <?= $active_nav === 'contact' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 19l-5 3 1-6a9 9 0 1 1 4 3ZM8 9h8m-8 4h5"/></svg>Contact
            </a>
            <a href="<?= $mobileBase ?>my_booking" <?= $active_nav === 'my_booking' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="16" rx="3"/><path d="M8 3v4m8-4v4M4 10h16M9 15l2 2 4-4"/></svg>Manage Booking
            </a>
        </nav>
        <form method="dialog">
            <a class="stay-menu-book" href="<?= $mobileBase ?>rooms#room-choice">
                Book Your Stay <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h18m-7-7 7 7-7 7"/></svg>
            </a>
            <button aria-label="Close menu" autofocus>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M6 18 18 6"/></svg>
            </button>
        </form>
    </dialog>
</template>
<script src="<?= $mobileBase ?>assets/js/mobile-guest.js?v=<?= filemtime(__DIR__ . '/../assets/js/mobile-guest.js') ?>" defer></script>
