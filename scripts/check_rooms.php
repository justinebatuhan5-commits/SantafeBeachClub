<?php
require 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/backend/config/db.php';
$res = $conn->query('SELECT id, room_number, name, type, price_per_night, capacity FROM rooms ORDER BY CAST(room_number AS UNSIGNED) ASC');
$rows = $res->fetch_all(MYSQLI_ASSOC);
foreach ($rows as $r) {
    echo "#{$r['room_number']} - {$r['name']} [{$r['type']}] - ₱{$r['price_per_night']} (Cap: {$r['capacity']})\n";
}
