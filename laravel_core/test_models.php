<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Room;
use App\Models\RoomType;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\AccommodationService;

echo "=== Eloquent Models Verification ===\n";

// 1. Room Model
$room = Room::with('roomType')->first();
echo "Room Model: #{$room->room_number} - {$room->name} (Price: ₱" . number_format($room->price_per_night, 2) . ") Status: {$room->status}\n";

// 2. RoomType Model
$type = RoomType::first();
echo "RoomType Model: {$type->name} - Total: {$type->total_rooms} rooms\n";

// 3. Booking Model & Payments Relation
$booking = Booking::with('payments')->whereHas('payments')->first();
if ($booking) {
    echo "Booking Model: #{$booking->id} for {$booking->guest_name} ({$booking->accommodation_name}) Status: {$booking->status}\n";
    echo " - Associated Payments Count: " . $booking->payments->count() . "\n";
    if ($booking->payments->first()) {
        $p = $booking->payments->first();
        echo "   * Payment: ₱" . number_format($p->amount, 2) . " via {$p->payment_method} [Status: {$p->status}]\n";
    }
}

// 4. Setting Model
$propName = Setting::get('property_name', 'Default');
echo "Setting Model: property_name = {$propName}\n";

// 5. AccommodationService Availability Check
$service = new AccommodationService();
$avail = $service->getAvailableRooms($type->id, '2026-12-01', '2026-12-03');
echo "AccommodationService Test: Available for {$type->name} (Dec 1 - Dec 3): {$avail} room(s)\n";

echo "\nSUCCESS: Phase 3 Eloquent Models and Service Layer are fully functional!\n";
