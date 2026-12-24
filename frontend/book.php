<?php
require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/helpers/security_headers.php';
require_once __DIR__ . '/../backend/helpers/csrf_helper.php';
require_once __DIR__ . '/../backend/helpers/stay_photos.php';
require_once __DIR__ . '/../backend/controllers/booking_controller.php';

$bookView = sfbc_handle_book_page($conn);
extract($bookView, EXTR_SKIP);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-circle-32.png?v=3">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/favicon-circle-180.png?v=3">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Complete Reservation - Santa Fe Beach Club</title>
    <meta name="csrf-token" content="<?php echo htmlspecialchars(get_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="assets/css/tailwind.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/tailwind.css'); ?>">
    <link rel="stylesheet" href="assets/css/styles.css?v=<?php echo (int) @filemtime(__DIR__ . '/assets/css/styles.css'); ?>">
    <link rel="stylesheet" href="assets/css/book.css?v=<?php echo (int) @filemtime(__DIR__ . '/assets/css/book.css'); ?>">
    <script src="assets/js/security.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/js/security.js'); ?>" defer></script>
    <script src="assets/js/site-dialog.js?v=1"></script>
    <?php require __DIR__ . '/partials/_responsive.php'; ?>
    <link rel="stylesheet" href="assets/css/mobile-guest.css?v=<?= filemtime(__DIR__ . '/assets/css/mobile-guest.css') ?>" media="screen and (max-width: 767px)">
</head>
<body class="booking-flow-page">

    <?php
    $headerRoomsUrl = !empty($checkin) && !empty($checkout)
        ? 'rooms?' . http_build_query(['checkin' => $checkin, 'checkout' => $checkout, 'guests' => (int)($guests ?? 1)]) . '#room-choice'
        : 'rooms';
    ?>
    <!-- Header -->
    <header class="main-header">
        <div class="bk-brand-group">
            <a href="index" class="logo-link">
                <img src="assets/logo.jpg" alt="Santa Fe Beach Club" class="bk-brand-logo-img">
                <span>Santa Fe Beach Club</span>
            </a>
            <span class="bk-secure-pill">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                Secure Reservation
            </span>
        </div>
        <div class="bk-header-actions">
            <a href="<?php echo htmlspecialchars($headerRoomsUrl, ENT_QUOTES, 'UTF-8'); ?>" class="bk-mobile-back">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg>
                Rooms
            </a>
            <button type="button" class="bk-nav-toggle" aria-expanded="false" aria-controls="bk-checkout-nav" aria-label="Toggle navigation">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
        </div>
        <nav class="nav-menu" id="bk-checkout-nav" aria-label="Checkout navigation">
            <ul>
                <li><a href="<?php echo htmlspecialchars($headerRoomsUrl, ENT_QUOTES, 'UTF-8'); ?>">Rooms</a></li>
                <li><a href="contact">Contact</a></li>
                <li><a href="my_booking">Manage Booking</a></li>
            </ul>
        </nav>
    </header>

    <?php if ($step === 4 && $success): ?>
        <?php include __DIR__ . '/views/book/step4_success.php'; ?>
    <?php else: ?>

    <?php
    $roomTitle = ucwords(strtolower(explode(' · ', $accommodation_name, 2)[0]));
    $roomNumber = explode(' · ', $accommodation_name, 2)[1] ?? '';
    $roomDisplay = htmlspecialchars($roomTitle) . ($roomNumber !== '' ? ' &middot; ' . htmlspecialchars($roomNumber) : '');
    $roomsUrl = 'rooms?' . http_build_query(['checkin' => $checkin, 'checkout' => $checkout, 'guests' => $guests]) . '#room-choice';
    ?>
    <main class="bk-layout">
        <nav class="bk-progress" aria-label="Booking progress">
            <?php foreach ([1 => 'Your stay', 2 => 'Guest details', 3 => 'Payment'] as $number => $title): ?>
                <?php if ($number > 1): ?><div class="bk-line" aria-hidden="true"></div><?php endif; ?>
                <div class="bk-step <?= $step === $number ? 'bk-step--active' : ($step > $number ? 'bk-step--done' : '') ?>"
                     <?= $step === $number ? 'aria-current="step"' : '' ?>>
                    <span class="bk-step-num"><?= $step > $number ? '&#10003;' : $number ?></span>
                    <span class="bk-step-label"><?= $title ?></span>
                </div>
            <?php endforeach; ?>
        </nav>

        <?php if (!empty($error)): ?>
            <div class="bk-error-banner" role="alert">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <?php if ($step === 2 || $step === 3): ?>
            <a class="stay-review" href="#stay-summary" style="display:none">
                <span>
                    <strong><?= $roomDisplay ?></strong>
                    <?= htmlspecialchars($checkin_fmt . ' – ' . $checkout_fmt, ENT_QUOTES, 'UTF-8') ?>
                </span>
                <span>View total</span>
            </a>
        <?php endif; ?>
        <div class="bk-columns">
            <div class="bk-main" id="booking-details">
                <form method="POST" action="book" enctype="multipart/form-data">
                    <?php echo csrf_field(); ?>
                    <?php
                    if ($step === 1) {
                        include __DIR__ . '/views/book/step1_room.php';
                    } elseif ($step === 2) {
                        include __DIR__ . '/views/book/step2_guest.php';
                    } elseif ($step === 3) {
                        include __DIR__ . '/views/book/step3_payment.php';
                    }
                    ?>
                </form>
            </div>

            <?php include __DIR__ . '/views/book/_summary_sidebar.php'; ?>
        </div>
    </main>

    <?php endif; ?>

    <?php include __DIR__ . '/views/book/_modals.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js"></script>
    <script>
    window.SFBC_BOOK_CONFIG = <?php echo json_encode([
        'bookingIdPadded' => str_pad((string) $booking_id, 3, '0', STR_PAD_LEFT),
        'roomType'        => $room_type,
        'checkin'         => $checkin,
        'checkout'        => $checkout,
        'checkinYear'     => (int) date('Y', strtotime($checkin)),
        'checkinMonth'    => (int) date('n', strtotime($checkin)),
        'guests'          => (int) $guests,
        'extraAdults'     => (int) $extra_adults,
        'applicationPath' => $bookingApplicationPath,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES); ?>;
    </script>
    <script src="assets/js/pages/book.js?v=<?php echo (int) @filemtime(__DIR__ . '/assets/js/pages/book.js'); ?>"></script>

    <?php include __DIR__ . '/partials/_chatbot_widget.php'; ?>
</body>
</html>
