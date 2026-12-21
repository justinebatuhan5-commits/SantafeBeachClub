<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Room;
use App\Models\RoomType;
use App\Models\Booking;
use Illuminate\Support\Facades\DB;

echo "=== Current Room Inventory Audit ===\n";
$rooms = Room::orderBy('room_number')->get();
echo "Total Physical Rooms: " . $rooms->count() . "\n";
foreach ($rooms as $r) {
    $activeBooking = Booking::where('room_id', $r->id)->whereIn('status', ['Confirmed', 'Checked In'])->first();
    $bookingInfo = $activeBooking ? "[Linked to Booking #{$activeBooking->id} - {$activeBooking->guest_name}]" : "[No active booking]";
    echo "ID: {$r->id} | #{$r->room_number} | {$r->name} | Type: {$r->type} | ₱" . number_format($r->price_per_night, 2) . " | Cap: {$r->capacity} | Status: {$r->status} {$bookingInfo}\n";
}

echo "\n=== Room Types ===\n";
$types = RoomType::all();
foreach ($types as $t) {
    echo "ID: {$t->id} | Name: {$t->name} | Total: {$t->total_rooms} | Price: ₱" . number_format($t->price, 2) . "\n";
}
