<?php
require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

echo "=== Administrator Columns ===\n";
print_r(Schema::getColumnListing('administrators'));

echo "=== Receptionist Columns ===\n";
print_r(Schema::getColumnListing('receptionists'));

$admins = DB::table('administrators')->get();
echo "Admins found: " . $admins->count() . "\n";
foreach ($admins as $a) {
    echo "Admin: ID={$a->id}, Username={$a->username}\n";
}

$recs = DB::table('receptionists')->get();
echo "Receptionists found: " . $recs->count() . "\n";
foreach ($recs as $r) {
    echo "Receptionist: ID={$r->id}, Username={$r->username}\n";
}
