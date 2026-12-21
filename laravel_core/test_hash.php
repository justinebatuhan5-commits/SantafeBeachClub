<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;

$admin = DB::table('administrators')->first();
echo "Admin username: {$admin->username}\n";
echo "Admin password hash prefix: " . substr($admin->password, 0, 15) . "\n";

$rec = DB::table('receptionists')->first();
echo "Receptionist username: {$rec->username}\n";
echo "Receptionist password hash prefix: " . substr($rec->password, 0, 15) . "\n";
