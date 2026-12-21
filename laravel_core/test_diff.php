<?php
require __DIR__ . '/vendor/autoload.php';
use Carbon\Carbon;
$startDate = Carbon::parse('2026-12-20');
$endDate = Carbon::parse('2026-12-23');
$nights = $startDate->diffInDays($endDate);
echo "diffInDays: ";
var_dump($nights);
