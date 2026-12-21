<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Room;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;

DB::transaction(function() {
    // 1. Standard Rooms 101-106 were legacy duplex/king labels.
    // Convert 101, 102, 103, 104, 105, 106 to Standard Rooms 101-106 or add 116-121
    // Let's ensure exactly:
    // - 15 Standard Rooms (Rooms 101 to 115)
    // - 10 Cottages (Rooms 201 to 210)
    // - 5 Villas (Rooms 301 to 305)
    // Total = 30 units exactly!

    // Standard Rooms 101-115
    for ($i = 101; $i <= 115; $i++) {
        $num = (string)$i;
        Room::updateOrCreate(
            ['room_number' => $num],
            [
                'name'            => "Standard Room {$num}",
                'type'            => 'standard_room',
                'price_per_night' => 3450.00,
                'capacity'        => 2,
                'status'          => ($num === '103' ? 'maintenance' : 'ready'),
            ]
        );
    }

    // Cottages 201-210
    for ($i = 201; $i <= 210; $i++) {
        $num = (string)$i;
        Room::updateOrCreate(
            ['room_number' => $num],
            [
                'name'            => "Beach Cottage {$num}",
                'type'            => 'cottage',
                'price_per_night' => 4500.00,
                'capacity'        => 3,
                'status'          => 'ready',
            ]
        );
    }

    // Villas 301-305
    for ($i = 301; $i <= 305; $i++) {
        $num = (string)$i;
        Room::updateOrCreate(
            ['room_number' => $num],
            [
                'name'            => "Luxury Villa {$num}",
                'type'            => 'villa',
                'price_per_night' => 7900.00,
                'capacity'        => 4,
                'status'          => 'ready',
            ]
        );
    }

    // Update Room Types catalog counts and rates
    RoomType::updateOrCreate(['name' => 'standard_room'], ['total_rooms' => 15, 'price' => 3450.00, 'image_url' => 'assets/images/resort_bg1.jpg']);
    RoomType::updateOrCreate(['name' => 'cottage'],       ['total_rooms' => 10, 'price' => 4500.00, 'image_url' => 'assets/images/resort_bg2.jpg']);
    RoomType::updateOrCreate(['name' => 'villa'],         ['total_rooms' => 5,  'price' => 7900.00, 'image_url' => 'assets/images/resort_bg3.jpg']);
});

echo "=== Final 30 Inventory Breakdown ===\n";
$all = Room::orderBy('room_number')->get();
echo "Total Physical Accommodation Units: " . $all->count() . "\n";
$counts = Room::select('type', DB::raw('count(*) as c'))->groupBy('type')->get();
foreach ($counts as $row) {
    echo " - " . ucfirst($row->type) . ": {$row->c} rooms\n";
}
