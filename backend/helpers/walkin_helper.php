<?php
require_once __DIR__ . '/date_helper.php';

function sf_create_walkin(mysqli $conn, array $input): string
{
    $guest_name = trim($input['guest_name'] ?? '');
    $guest_email = trim($input['guest_email'] ?? '');
    $guest_phone = trim($input['guest_phone'] ?? '');
    $guest_country = trim($input['guest_country'] ?? 'Philippines');
    if ($guest_country === '') {
        $guest_country = 'Philippines';
    }
    $guest_country = substr($guest_country, 0, 100);
    $guest_type = trim($input['guest_type'] ?? 'Walk-in');
    $room_id = intval($input['room_id'] ?? 0);
    $check_in = trim($input['check_in'] ?? date('Y-m-d'));
    $check_out = trim($input['check_out'] ?? date('Y-m-d', strtotime('+1 day')));
    $guests_count = max(1, intval($input['guests_count'] ?? 1));
    $payment_method = trim($input['payment_method'] ?? 'Front Desk Cash');
    $amount_tendered = isset($input['amount_tendered']) && $input['amount_tendered'] !== '' ? floatval($input['amount_tendered']) : 0;
    $ref_no = trim($input['reference_number'] ?? '');

    $start = sf_parse_exact_date($check_in);
    $end = sf_parse_exact_date($check_out);
    if (!$start || !$end || $end <= $start || !$guest_name || $room_id <= 0) {
        throw new DomainException('Select a guest, room and valid stay dates.');
    }
    $conn->begin_transaction();
    try {
        $r_stmt = $conn->prepare("SELECT r.*, rt.id as room_type_id FROM rooms r LEFT JOIN room_types rt ON r.type = rt.name WHERE r.id = ? FOR UPDATE");
        $r_stmt->bind_param("i", $room_id);
        $r_stmt->execute();
        $room_info = $r_stmt->get_result()->fetch_assoc();
        $r_stmt->close();

        if (!$room_info || $room_info['status'] === 'maintenance') {
            throw new DomainException('This room is unavailable.');
        }
        // Lock the room first, as in guest checkout. A locking read sees the latest committed stay.
        $busy = $conn->prepare("SELECT id FROM bookings WHERE room_id = ?
            AND status IN ('Pending Payment','Pending','Confirmed','Checked In')
            AND check_in < ? AND check_out > ? LIMIT 1 FOR UPDATE");
        $busy->bind_param('iss', $room_id, $check_out, $check_in);
        $busy->execute();
        if ($busy->get_result()->fetch_row()) {
            throw new DomainException('This room is booked for one or more selected nights. Choose another room or dates.');
        }
        $nights = $start->diff($end)->days;
        $price_per_night = floatval($room_info['price_per_night']);
        $total_cost = $nights * $price_per_night;
        $accommodation_name = $room_info['name'];
        $room_type_id = $room_info['room_type_id'] ?? null;

        $change_amount = max(0, $amount_tendered - $total_cost);
        if ($payment_method !== 'Front Desk Cash') {
            $amount_tendered = $total_cost;
            $change_amount = 0;
        }

        $checkin_token = bin2hex(random_bytes(16));
        $cancellation_token = bin2hex(random_bytes(16));
        $eta = date('H:i');

        $b_stmt = $conn->prepare("
            INSERT INTO bookings (guest_name, guest_email, guest_phone, guest_country, guest_type, room_type_id, room_id, accommodation_name, check_in, check_out, guests_count, eta, status, payment_method, checkin_token, cancellation_token, quoted_total)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Checked In', ?, ?, ?, ?)
        ");
        $b_stmt->bind_param(
            "sssssiisssissssd",
            $guest_name,
            $guest_email,
            $guest_phone,
            $guest_country,
            $guest_type,
            $room_type_id,
            $room_id,
            $accommodation_name,
            $check_in,
            $check_out,
            $guests_count,
            $eta,
            $payment_method,
            $checkin_token,
            $cancellation_token,
            $total_cost
        );
        $b_stmt->execute();
        $booking_id = $conn->insert_id;
        $b_stmt->close();

        $u_stmt = $conn->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?");
        $u_stmt->bind_param("i", $room_id);
        $u_stmt->execute();
        $u_stmt->close();

        $txn_id = (!empty($ref_no) && $payment_method !== 'Front Desk Cash') ? $ref_no : 'TXN-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $p_stmt = $conn->prepare("INSERT INTO payments (booking_id, guest_name, guest_email, amount, payment_method, transaction_id, status, accounting_status, amount_tendered, change_amount) VALUES (?, ?, ?, ?, ?, ?, 'verified', 'deferred', ?, ?)");
        $p_stmt->bind_param("issdssdd", $booking_id, $guest_name, $guest_email, $total_cost, $payment_method, $txn_id, $amount_tendered, $change_amount);
        $p_stmt->execute();
        $p_stmt->close();

        $notif_title = 'New Walk-in Check-in';
        $notif_type = 'success';
        $notif_message = 'Walk-in guest ' . htmlspecialchars($guest_name) . ' checked into ' . htmlspecialchars($accommodation_name) . ' for ' . $nights . ' night(s). ₱' . number_format($total_cost, 2) . ' collected via ' . $payment_method . '.';
        $n_stmt = $conn->prepare("INSERT INTO notifications (title, message, type, booking_id) VALUES (?, ?, ?, ?)");
        $n_stmt->bind_param("sssi", $notif_title, $notif_message, $notif_type, $booking_id);
        $n_stmt->execute();
        $n_stmt->close();

        $print_params = "&print_rcpt=1&bid=" . urlencode($booking_id) . "&txn=" . urlencode($txn_id) . "&method=" . urlencode($payment_method) . "&amount=" . urlencode($total_cost) . "&tendered=" . urlencode($amount_tendered) . "&change=" . urlencode($change_amount);
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
    log_activity($conn, $_SESSION['admin_username'] ?? 'Reception', 'Walk-in Check-in', 'Checked in walk-in booking #' . $booking_id);
    return $print_params;
}

function sf_handle_walkin(mysqli $conn): void
{
    require_csrf_token();
    try {
        $params = sf_create_walkin($conn, $_POST);
    } catch (DomainException $error) {
        http_response_code(409);
        exit(htmlspecialchars($error->getMessage()));
    }
    header('Location: admin_checkin?success=walkin' . $params);
    exit;
}
