<?php
require 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/backend/config/db.php';

$res = $conn->query("
    SELECT DISTINCT accommodation_name, room_id, count(*) as count 
    FROM bookings 
    GROUP BY accommodation_name, room_id
");
$rows = $res->fetch_all(MYSQLI_ASSOC);
foreach ($rows as $r) {
    echo "Bookings: [Room ID: {$r['room_id']}] {$r['accommodation_name']} ({$r['count']} bookings)\n";
}
