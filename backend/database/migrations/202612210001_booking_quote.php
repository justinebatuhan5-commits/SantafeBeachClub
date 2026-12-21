<?php
declare(strict_types=1);

return static function (mysqli $db): void {
    if (!$db->query("SHOW COLUMNS FROM bookings LIKE 'quoted_total'")->num_rows) {
        $db->query('ALTER TABLE bookings ADD quoted_total DECIMAL(14,2) NULL');
    }
    // No rate or deposit based backfill. Discount records have their own saved total.
};
