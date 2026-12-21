<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

echo "=== Testing Laravel DB Connection ===\n";
try {
    $dbName = DB::select('SELECT DATABASE() as db')[0]->db;
    echo "Connected to database: $dbName\n";
    $roomCount = DB::table('rooms')->count();
    echo "Rooms in database: $roomCount\n";
    $bookingCount = DB::table('bookings')->count();
    echo "Bookings in database: $bookingCount\n";
    $paymentCount = DB::table('payments')->count();
    echo "Payments in database: $paymentCount\n";

    echo "\nSample Rooms fetched via Laravel DB Facade:\n";
    $rooms = DB::table('rooms')->take(3)->get();
    foreach ($rooms as $r) {
        echo " - Room #{$r->room_number}: {$r->name} ({$r->type}) - ₱" . number_format($r->price_per_night, 2) . " [Status: {$r->status}]\n";
    }

    echo "\nSUCCESS: Laravel can communicate directly with the existing Santa Fe Beach Club database!\n";
} catch (\Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
