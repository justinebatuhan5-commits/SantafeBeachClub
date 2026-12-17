<?php
require_once __DIR__ . '/../backend/helpers/auth_check.php';
require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/helpers/checkout_notification_helper.php';
require_once __DIR__ . '/../backend/controllers/checkout_controller.php';

$checkoutData = sfbc_handle_checkout_page($conn, 'checkout', false, true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-circle-32.png?v=3">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/favicon-circle-180.png?v=3">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Check-in / Check-out — Santa Fe Beach Club</title>
    <link rel="stylesheet" href="assets/css/admin.css?v=<?php echo filemtime(__DIR__ . '/assets/css/admin.css'); ?>">
    <link rel="stylesheet" href="assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/assets/css/dashboard.css'); ?>">
    <link rel="stylesheet" href="assets/css/pages/checkout.css?v=<?php echo filemtime(__DIR__ . '/assets/css/pages/checkout.css'); ?>">
    <?php require __DIR__ . '/partials/_responsive.php'; ?>
</head>
<body>
    <?php $active_page = 'checkout'; include __DIR__ . '/partials/_sidebar.php'; ?>

    <main class="main-content">
        <?php
        $page_title = 'Check-in / Check-out';
        $page_subtitle = 'Manage guest arrivals and departures';
        include __DIR__ . '/partials/_page_header.php';
        ?>

        <?php include __DIR__ . '/views/checkout/_checkout_content.php'; ?>
    </main>

    <script src="assets/js/pages/checkout.js?v=<?php echo filemtime(__DIR__ . '/assets/js/pages/checkout.js'); ?>"></script>
</body>
</html>
