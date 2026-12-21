const fs = require('fs');
const p = 'c:/xampp/htdocs/SantaBeachClub-BookingSystem/frontend/rooms.php';
let content = fs.readFileSync(p, 'utf8');

// 1. Update WHERE clause to include 'cottage' and 'villa'
content = content.replace(
    "r.type IN ('beachview_duplex','seaview_duplex','beach_villa','standard_room','standard_king')",
    "r.type IN ('beachview_duplex','seaview_duplex','beach_villa','standard_room','standard_king','cottage','villa')"
);

// 2. Add cottage and villa to type labels
content = content.replace(
    "'standard_king'    => 'Standard Family Room',\n];",
    "'standard_king'    => 'Standard Family Room',\n    'cottage'          => 'Beach Cottage',\n    'villa'            => 'Luxury Villa',\n];"
);

// 3. Add extra person limits
content = content.replace(
    "'standard_king'    => ['adults' => 1, 'children' => 0],\n];",
    "'standard_king'    => ['adults' => 1, 'children' => 0],\n    'cottage'          => ['adults' => 2, 'children' => 1],\n    'villa'            => ['adults' => 4, 'children' => 2],\n];"
);

// 4. Add gradients
content = content.replace(
    "'standard_king'    => 'linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%)',\n];",
    "'standard_king'    => 'linear-gradient(135deg, #4c1d95 0%, #6d28d9 50%, #7c3aed 100%)',\n    'cottage'          => 'linear-gradient(135deg, #0d9488 0%, #14b8a6 50%, #2dd4bf 100%)',\n    'villa'            => 'linear-gradient(135deg, #b45309 0%, #d97706 50%, #f59e0b 100%)',\n];"
);

// 5. Add icons
content = content.replace(
    "'standard_king'    => 'ðŸ‘‘',\n];",
    "'standard_king'    => 'ðŸ‘‘',\n    'cottage'          => 'ðŸ ¡',\n    'villa'            => 'ðŸ –ï¸ ',\n];"
);

// 6. Add fallback photos if not in room_types table
content = content.replace(
    "'standard_king'    => \$db_photos['standard_king']    ?? '',\n];",
    "'standard_king'    => \$db_photos['standard_king']    ?? '',\n    'cottage'          => \$db_photos['cottage']          ?? 'assets/images/resort_bg2.jpg',\n    'villa'            => \$db_photos['villa']            ?? 'assets/images/resort_bg3.jpg',\n];"
);

// 7. Add short descriptions
content = content.replace(
    "'standard_king'    => 'Standard Family Room',\n];",
    "'standard_king'    => 'Standard Family Room',\n    'cottage'          => 'Beach Cottage - Cozy coastal charm steps from the water',\n    'villa'            => 'Luxury Villa - Spacious tropical haven for families and groups',\n];"
);

// 8. Add long descriptions
content = content.replace(
    "'standard_king'    => \"Standard Family Room\\nMaximum of 2 kids for free, 10 years and below.\",\n];",
    "'standard_king'    => \"Standard Family Room\\nMaximum of 2 kids for free, 10 years and below.\",\n    'cottage'          => \"Beach Cottage\\nCharming detached cottage nestled in tropical greenery just moments from the beach.\\nComfortable living area, air conditioning, and a private veranda for island relaxation.\",\n    'villa'            => \"Luxury Villa\\nAn exclusive high-ceiling villa retreat complete with premium bedding, expansive open-air views, private garden patio, and lavish bathroom facilities.\",\n];"
);

// 9. Add modal photos
content = content.replace(
    "'standard_king'    => \$db_modal_photos['standard_king']    ?? (\$type_photos['standard_king']    ? [\$type_photos['standard_king']]    : []),\n];",
    "'standard_king'    => \$db_modal_photos['standard_king']    ?? (\$type_photos['standard_king']    ? [\$type_photos['standard_king']]    : []),\n    'cottage'          => \$db_modal_photos['cottage']          ?? (\$type_photos['cottage']          ? [\$type_photos['cottage']]          : []),\n    'villa'            => \$db_modal_photos['villa']            ?? (\$type_photos['villa']            ? [\$type_photos['villa']]            : []),\n];"
);

// 10. Add beds
content = content.replace(
    "'standard_king'    => '4 single beds',\n];",
    "'standard_king'    => '4 single beds',\n    'cottage'          => '1 queen bed and 1 single bed',\n    'villa'            => '2 queen beds and sofa bed',\n];"
);

// 11. Add extra person rates
content = content.replace(
    "'standard_king'    => 700,\n];",
    "'standard_king'    => 700,\n    'cottage'          => 800,\n    'villa'            => 1000,\n];"
);

// 12. Add breakfast included
content = content.replace(
    "'beach_villa'      => true,\n];",
    "'beach_villa'      => true,\n    'villa'            => true,\n    'cottage'          => true,\n];"
);

// 13. Add amenities
content = content.replace(
    "'standard_king' => [",
    "'cottage' => [\n        'Air conditioning',\n        'Private veranda',\n        'Hot and cold shower',\n        'Toiletries',\n        'Towels provided',\n        'WiFi access',\n        'Daily Mineral Water',\n    ],\n    'villa' => [\n        'Air conditioning',\n        'High ceiling lounge',\n        'Dual vanity bathroom',\n        'Mini Refrigerator',\n        'Pocket garden',\n        'WiFi access',\n        'Daily Mineral Water',\n        'Toiletries',\n        'Towels provided',\n    ],\n    'standard_king' => ["
);

// 14. Add to Room Type select dropdown
content = content.replace(
    "<option value=\"standard_king\"    <?php if(\$filter_type=='standard_king')    echo 'selected'; ?>>Standard Family Room</option>",
    "<option value=\"standard_king\"    <?php if(\$filter_type=='standard_king')    echo 'selected'; ?>>Standard Family Room</option>\n                        <option value=\"cottage\"          <?php if(\$filter_type=='cottage')          echo 'selected'; ?>>Beach Cottage</option>\n                        <option value=\"villa\"            <?php if(\$filter_type=='villa')            echo 'selected'; ?>>Luxury Villa</option>"
);

fs.writeFileSync(p, content, 'utf8');
console.log('Successfully added Cottage and Villa support to rooms.php');
