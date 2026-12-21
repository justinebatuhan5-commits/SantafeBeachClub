<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\RoomType;
use App\Services\AccommodationService;
use App\Services\ReservationService;

$accomService = new AccommodationService();
$resService = new ReservationService($accomService);
$rt = RoomType::where('name', 'standard_room')->first();
$cost = $resService->calculateStayCost($rt->id, '2026-12-20', '2026-12-23', 1, 0, 'WELCOME10');

echo "Cost output:\n";
print_r($cost);
