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

var_dump($cost['nights'] === 3);
var_dump($cost['total_amount'] > 0);
var_dump(isset($cost['extra_adult_fee']));
var_dump(($cost['nights'] === 3 && $cost['total_amount'] > 0 && isset($cost['extra_adult_fee'])));
