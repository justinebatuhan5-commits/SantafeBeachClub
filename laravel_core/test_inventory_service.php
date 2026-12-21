<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\Room;
use App\Models\RoomType;
use App\Services\AccommodationService;

$service = new AccommodationService();

echo "=== Accommodation Service Availability Check for 30 Units ===\n";
foreach (['standard_room', 'cottage', 'villa'] as $slug) {
    $rt = RoomType::where('name', $slug)->first();
    $usable = $service->getUsableCapacity($slug);
    $availableNextMonth = $service->getAvailableRooms($rt->id, '2026-12-10', '2026-12-15');
    echo "Type: {$slug} (Catalog Total: {$rt->total_rooms}) | Usable: {$usable} | Available Dec 10-15: {$availableNextMonth}\n";
}
