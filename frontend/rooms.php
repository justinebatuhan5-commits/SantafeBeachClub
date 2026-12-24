<?php
require_once __DIR__ . '/../backend/helpers/security_headers.php';
require_once __DIR__ . '/../backend/helpers/csrf_helper.php';
require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/helpers/cloudinary_helper.php';
require_once __DIR__ . '/../backend/controllers/rooms_controller.php';

extract(sfbc_handle_rooms_page($conn), EXTR_SKIP);
$stayHours = sf_guest_stay_hours($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-circle-32.png?v=3">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/favicon-circle-180.png?v=3">
<?php
$_sf_scheme       = (isset($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] === "on") ? "https" : "http";
$_sf_raw_host     = trim((string) ($_SERVER["HTTP_HOST"] ?? ""));
$_sf_allowed_hosts = ["localhost", "127.0.0.1", "[::1]"];
if (!empty($_SERVER["SERVER_NAME"]) && $_SERVER["SERVER_NAME"] !== "_" && $_SERVER["SERVER_NAME"] !== "*") {
    $_sf_allowed_hosts[] = strtolower(trim((string) $_SERVER["SERVER_NAME"]));
}
$_sf_public_url = getenv("PUBLIC_APP_URL") ?: ($_ENV["PUBLIC_APP_URL"] ?? "");
if ($_sf_public_url !== "") {
    $_sf_public_host = parse_url($_sf_public_url, PHP_URL_HOST);
    if (is_string($_sf_public_host) && $_sf_public_host !== "") {
        $_sf_allowed_hosts[] = strtolower($_sf_public_host);
    }
}
$_sf_host_valid = (bool) preg_match('/^(?:[a-zA-Z0-9.-]+|\[[0-9a-fA-F:]+\])(?::\d{1,5})?$/', $_sf_raw_host);
$_sf_host_name  = strtolower((string) preg_replace('/:\d+$/', '', $_sf_raw_host));
$_sf_host       = ($_sf_host_valid && in_array($_sf_host_name, $_sf_allowed_hosts, true)) ? $_sf_raw_host : "localhost";
$_sf_dir        = rtrim(str_replace("/frontend", "", dirname($_SERVER["SCRIPT_NAME"])), "/");
$SF_BASE_URL    = $_sf_scheme . "://" . $_sf_host . $_sf_dir;
?>
<script>var SF_BASE_URL = <?php echo json_encode($SF_BASE_URL, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rooms &amp; Accommodations &ndash; Santa Fe Beach Club</title>
    <link rel="stylesheet" href="assets/css/tailwind.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/tailwind.css'); ?>">
    <link rel="stylesheet" href="assets/css/styles.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/styles.css'); ?>">
    <link rel="stylesheet" href="assets/css/navbar.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/navbar.css'); ?>">
    <link rel="stylesheet" href="assets/css/rooms.css?v=<?php echo (int) filemtime(__DIR__ . '/assets/css/rooms.css'); ?>">
<?php require __DIR__ . '/partials/_responsive.php'; ?>
</head>
<body class="rooms-page">

    <!-- Header -->
    <?php $active_nav = 'rooms'; require __DIR__ . '/partials/_navbar.php'; ?>

    <?php require __DIR__ . '/views/rooms/_search_bar.php'; ?>

    <!-- Interactive Guest Availability Calendar -->
    <?php require __DIR__ . '/partials/_rooms_calendar.php'; ?>

    <!-- Main Content + Sidebar -->
    <div class="rooms-layout" id="room-choice">

        <!-- Rooms Main Column -->
        <main class="rooms-main">
            <div class="catalog-heading">
                <h2>Choose your room</h2>
                <?php if (!empty($avail_by_type)): ?>
                <p>Select a room number to see your total for <?= (int)$nights ?> night<?= $nights == 1 ? '' : 's' ?>.</p>
                <?php endif; ?>
            </div>
            <?php if (empty($avail_by_type)): ?>
                <div class="rooms-empty">
                    <div class="empty-icon empty-icon--vector" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></div>
                    <h3>No rooms available for your selection</h3>
                    <p>Try adjusting your dates, guest count, or room type to find available accommodations.</p>
                    <a href="rooms" class="btn-reset">View All Rooms</a>
                </div>
            <?php else: ?>
                <div class="stay-options">
                    <?php foreach ($avail_by_type as $type_key => $type_rooms): ?>
                        <?php require __DIR__ . '/views/rooms/_available_room_card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($unavail_by_type)): ?>
                <div class="catalog-heading">
                    <h2>Unavailable for these dates</h2>
                </div>
                <?php foreach ($unavail_by_type as $type_key => $type_rooms): ?>
                    <?php require __DIR__ . '/views/rooms/_unavailable_room_card.php'; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </main>

        <?php require __DIR__ . '/views/rooms/_summary_sidebar.php'; ?>

    <?php require __DIR__ . '/views/rooms/_modals.php'; ?>

    <?php require __DIR__ . '/partials/_footer.php'; ?>

    <script>
    window.SFBC_ROOMS_CONFIG = {
        fullPayment: <?= json_encode($fullPayment) ?>,
        extraPersonLimits: <?php echo json_encode($extra_person_limits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        hotelData: {
            checkin: <?php echo xss_json($filter_checkin); ?>,
            checkout: <?php echo xss_json($filter_checkout); ?>,
            nights: <?php echo (int)$nights; ?>,
            guests: <?php echo (int)$filter_guests; ?>,
            rooms: <?php echo xss_json($all_rooms_list); ?>,
            bookings: <?php echo xss_json($all_cal_bookings); ?>
        }
    };
    </script>
    <script src="assets/js/pages/rooms.js?v=<?php echo (int) filemtime(__DIR__ . '/assets/js/pages/rooms.js'); ?>"></script>
</body>
</html>
