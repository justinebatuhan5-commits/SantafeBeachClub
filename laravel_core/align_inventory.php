<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Room;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;

echo "=== Aligning 30 Accommodation Units Inventory ===\n";

DB::transaction(function() {
    // 1. Ensure Room Types exist: Standard Room, Cottage, Villa
    $typesConfig = [
        'standard_room' => ['name' => 'Standard Room', 'total_rooms' => 15, 'price' => 3450.00],
        'cottage'       => ['name' => 'Cottage',       'total_rooms' => 10, 'price' => 4500.00],
        'villa'         => ['name' => 'Villa',         'total_rooms' => 5,  'price' => 7900.00],
    ];

    foreach ($typesConfig as $slug => $cfg) {
        $rt = RoomType::where('name', $slug)->first();
        if (!$rt) {
            $rt = RoomType::create([
                'name' => $slug,
                'total_rooms' => $cfg['total_rooms'],
                'price' => $cfg['price'],
                'image_url' => 'assets/images/resort_bg1.jpg',
            ]);
            echo "Created Room Type: {$slug} ({$cfg['name']})\n";
        } else {
            $rt->total_rooms = $cfg['total_rooms'];
            if ($rt->price <= 10.00) { // fix test price if any
                $rt->price = $cfg['price'];
            }
            $rt->save();
            echo "Updated Room Type: {$slug} -> Total: {$cfg['total_rooms']}, Price: ₱{$rt->price}\n";
        }
    }

    // 2. Align Standard Rooms (15 units: 101 to 115)
    // Note: Rooms 107, 108, 109, 110 are already standard_room.
    for ($num = 101; $num <= 115; $num++) {
        $roomNumStr = (string)$num;
        $existing = Room::where('room_number', $roomNumStr)->first();
        if (!$existing) {
            Room::create([
                'room_number'     => $roomNumStr,
                'name'            => "Standard Room {$roomNumStr}",
                'type'            => 'standard_room',
                'price_per_night' => 3450.00,
                'capacity'        => 2,
                'status'          => 'ready',
            ]);
            echo "Added Standard Room #{$roomNumStr}\n";
        } else {
            // If already existing with standard_room type, update pricing if was 10.00
            if ($existing->type === 'standard_room' && $existing->price_per_night <= 10.00) {
                $existing->price_per_night = 3450.00;
                $existing->save();
                echo "Updated Standard Room #{$roomNumStr} price to 3450.00\n";
            }
        }
    }

    // 3. Align Cottages (10 units: 201 to 210)
    for ($num = 201; $num <= 210; $num++) {
        $roomNumStr = (string)$num;
        $existing = Room::where('room_number', $roomNumStr)->first();
        if (!$existing) {
            Room::create([
                'room_number'     => $roomNumStr,
                'name'            => "Beach Cottage {$roomNumStr}",
                'type'            => 'cottage',
                'price_per_night' => 4500.00,
                'capacity'        => 3,
                'status'          => 'ready',
            ]);
            echo "Added Beach Cottage #{$roomNumStr}\n";
        }
    }

    // 4. Align Villas (5 units: 301 to 305)
    for ($num = 301; $num <= 305; $num++) {
        $roomNumStr = (string)$num;
        $existing = Room::where('room_number', $roomNumStr)->first();
        if (!$existing) {
            Room::create([
                'room_number'     => $roomNumStr,
                'name'            => "Luxury Villa {$roomNumStr}",
                'type'            => 'villa',
                'price_per_night' => 7900.00,
                'capacity'        => 4,
                'status'          => 'ready',
            ]);
            echo "Added Luxury Villa #{$roomNumStr}\n";
        }
    }
});

echo "\n=== Inventory Summary After Alignment ===\n";
$allRooms = Room::all();
echo "Total Physical Units: " . $allRooms->count() . "\n";
$grouped = Room::select('type', DB::raw('count(*) as count'))->groupBy('type')->get();
foreach ($grouped as $g) {
    echo " - {$g->type}: {$g->count} units\n";
}
