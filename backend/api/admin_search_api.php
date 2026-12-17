<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../helpers/api_auth_helper.php';
require_once __DIR__ . '/../helpers/rate_limiter.php';
require_once __DIR__ . '/../helpers/validator_helper.php';

require_api_auth($conn, 'receptionist');
RateLimiter::enforce($conn, 'admin_search', 120, 60);
$isAdmin = (($_SESSION['admin_role'] ?? '') === 'admin');
$reservationsPage = $isAdmin ? 'admin_reservations' : 'reservations';

header('Content-Type: application/json; charset=utf-8');

$q = Validator::sanitize($_GET['q'] ?? '');

if ($q === '') {
    echo json_encode([]);
    exit;
}

$like = '%' . $q . '%';
$normalizedId = preg_replace('/^(?:REF-|#)\s*/i', '', $q);
$normalizedId = ltrim((string)$normalizedId, '0');
$idLike = ($normalizedId !== '' && ctype_digit($normalizedId)) ? '%' . $normalizedId . '%' : $like;
$items = [];

// 1. Search bookings (guest name, email, phone, accommodation, #ID, REF-XXX)
$booking_stmt = $conn->prepare("
    SELECT id, guest_name, accommodation_name, check_in, status
    FROM bookings
    WHERE guest_name LIKE ?
       OR accommodation_name LIKE ?
       OR guest_email LIKE ?
       OR guest_phone LIKE ?
       OR CAST(id AS CHAR) LIKE ?
    ORDER BY id DESC
    LIMIT 10
");
$booking_stmt->bind_param("sssss", $like, $like, $like, $like, $idLike);
if ($booking_stmt->execute()) {
    $res = $booking_stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $checkInTs = !empty($r['check_in']) ? strtotime($r['check_in']) : false;
        $checkInLabel = $checkInTs ? date('M j, Y', $checkInTs) : 'TBD';
        $items[] = [
            'type'   => 'booking',
            'id'     => $r['id'],
            'name'   => $r['guest_name'],
            'sub'    => $r['accommodation_name'] . ' · Check-in: ' . $checkInLabel,
            'status' => $r['status'],
            'url'    => $reservationsPage . '?search=' . rawurlencode('#' . $r['id']),
        ];
    }
}
$booking_stmt->close();

// 2. Search rooms
$room_stmt = $conn->prepare("
    SELECT room_number, name, type, status
    FROM rooms
    WHERE name LIKE ? OR type LIKE ? OR room_number LIKE ?
    ORDER BY room_number ASC
    LIMIT 10
");
$room_stmt->bind_param("sss", $like, $like, $like);
if ($room_stmt->execute()) {
    $res = $room_stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $items[] = [
            'type'   => 'room',
            'id'     => $r['room_number'],
            'name'   => $r['name'],
            'sub'    => ucwords(str_replace('_', ' ', $r['type'])),
            'status' => $r['status'],
            'url'    => $isAdmin
                ? ('accommodations#room-' . rawurlencode((string)$r['room_number']))
                : ('reservations?search=' . rawurlencode((string)$r['name'])),
        ];
    }
}
$room_stmt->close();

echo json_encode($items);
