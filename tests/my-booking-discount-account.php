<?php
declare(strict_types=1);

$source = file_get_contents(__DIR__ . '/../backend/helpers/balance_payment_helper.php')
    . file_get_contents(__DIR__ . '/../frontend/my_booking.php')
    . "\n" . file_get_contents(__DIR__ . '/../backend/controllers/my_booking_controller.php')
    . "\n" . file_get_contents(__DIR__ . '/../frontend/views/my_booking/_portal_dashboard.php');
if ($source === false) throw new RuntimeException('Unable to read My Booking page.');

if (str_contains($source, "header('Location: discount_booking.php?booking='")) {
    throw new RuntimeException('Senior/PWD bookings are still forcibly redirected out of My Booking.');
}
foreach (['original_centavos', 'total_centavos', 'deposit_centavos', 'sf_booking_financials($conn', "status='verified'", 'Manage Discount &amp; Payment'] as $fragment) {
    if (!str_contains($source, $fragment)) {
        throw new RuntimeException("Missing discounted-account integration: {$fragment}");
    }
}

echo "Senior/PWD bookings remain in My Booking with authoritative discount totals.\n";
