<?php
require_once __DIR__ . '/../backend/helpers/admin_auth_check.php';

$admin = $_SESSION['admin_username'] ?? 'Admin';
$adminCssVersion = file_exists(__DIR__ . '/assets/css/admin.css') ? filemtime(__DIR__ . '/assets/css/admin.css') : 1;
$cssVersion = file_exists(__DIR__ . '/assets/css/pages/admin-reports.css') ? filemtime(__DIR__ . '/assets/css/pages/admin-reports.css') : 1;
$securityJsVersion = file_exists(__DIR__ . '/assets/js/security.js') ? filemtime(__DIR__ . '/assets/js/security.js') : 1;
$jsVersion = file_exists(__DIR__ . '/assets/js/pages/admin-reports.js') ? filemtime(__DIR__ . '/assets/js/pages/admin-reports.js') : 1;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-circle-32.png?v=3">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/favicon-circle-180.png?v=3">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Financial &amp; Occupancy Reports — Santa Fe Beach Club</title>
    <link rel="stylesheet" href="assets/css/admin.css?v=<?php echo $adminCssVersion; ?>">
    <link rel="stylesheet" href="assets/css/pages/admin-reports.css?v=<?php echo $cssVersion; ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <?php require __DIR__ . '/partials/_responsive.php'; ?>
</head>
<body>
    <?php $active_page = 'reports'; include __DIR__ . '/partials/_sidebar.php'; ?>

    <main class="admin-main">
        <?php
        $page_title = 'Financial & Business Reports';
        $page_subtitle = 'Audit trails, income performance, and guest volume metrics';
        include __DIR__ . '/partials/_page_header.php';
        ?>

        <div class="admin-body">
            <?php include __DIR__ . '/views/admin_reports/_report_sections.php'; ?>
        </div>
    </main>

    <script src="assets/js/security.js?v=<?php echo $securityJsVersion; ?>"></script>
    <script src="assets/js/pages/admin-reports.js?v=<?php echo $jsVersion; ?>"></script>
</body>
</html>
