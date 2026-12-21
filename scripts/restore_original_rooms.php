<?php
require 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/backend/config/db.php';

echo "=== Restoring Original Rooms in Database ===\n";

$conn->begin_transaction();

try {
    // 1. Restore Rooms 101 to 106 back to their original names, types, capacities, and rates
    $original_rooms = [
        '101' => ['name' => 'Beachview Duplex 101',      'type' => 'beachview_duplex', 'price' => 6900.00, 'capacity' => 2],
        '102' => ['name' => 'Seaview Duplex 102',        'type' => 'seaview_duplex',   'price' => 7900.00, 'capacity' => 2],
        '103' => ['name' => 'Beach Villa 103',          'type' => 'beach_villa',      'price' => 7900.00, 'capacity' => 4],
        '104' => ['name' => 'Beach Villa 104',          'type' => 'beach_villa',      'price' => 7900.00, 'capacity' => 4],
        '105' => ['name' => 'Beach Villa 105',          'type' => 'beach_villa',      'price' => 7900.00, 'capacity' => 4],
        '106' => ['name' => 'Standard Family Room 106',  'type' => 'standard_king',    'price' => 4300.00, 'capacity' => 4],
    ];

    foreach ($original_rooms as $num => $r) {
        $stmt = $conn->prepare("UPDATE rooms SET name = ?, type = ?, price_per_night = ?, capacity = ? WHERE room_number = ?");
        $stmt->bind_param("ssdis", $r['name'], $r['type'], $r['price'], $r['capacity'], $num);
        $stmt->execute();
        echo "Restored Room #{$num} -> {$r['name']} ({$r['type']}) - ₱{$r['price']}\n";
    }

    // 2. Keep 107-115 as Standard Rooms (₱3,450, capacity 2)
    // 3. Keep 201-210 as Beach Cottages (₱4,500, capacity 3)
    // 4. Keep 301-305 as Luxury Villas (₱7,900, capacity 4)

    // 5. Update room_types counts
    $counts = [
        'beachview_duplex' => 1,
        'seaview_duplex'   => 1,
        'beach_villa'      => 3,
        'standard_king'    => 1,
        'standard_room'    => 9,  // 107 to 115
        'cottage'          => 10, // 201 to 210
        'villa'            => 5,  // 301 to 305
    ];

    foreach ($counts as $tname => $count) {
        $stmt = $conn->prepare("UPDATE room_types SET total_rooms = ? WHERE name = ?");
        $stmt->bind_param("is", $count, $tname);
        $stmt->execute();
    }

    $conn->commit();
    echo "\nAll room types and rooms successfully restored!\n";

} catch (Exception $e) {
    $conn->rollback();
    echo "Error: " . $e->getMessage() . "\n";
}
