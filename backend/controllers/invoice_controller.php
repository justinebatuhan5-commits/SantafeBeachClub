<?php
require_once __DIR__ . '/../helpers/balance_payment_helper.php';
/**
 * Controller for frontend/invoice.php
 */

function sfbc_handle_invoice_page(mysqli $conn): array
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $ref = trim($_GET['ref'] ?? '');
    $token = trim($_GET['token'] ?? '');

    $booking_id = 0;
    if (preg_match('/^REF-(\d+)$/i', $ref, $m)) {
        $booking_id = (int)$m[1];
    } elseif (is_numeric($ref)) {
        $booking_id = (int)$ref;
    }

    if ($booking_id <= 0) {
        http_response_code(400);
        die("Invalid booking reference.");
    }

    // Check admin authentication or valid token / session
    $isAdmin = isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
    $isGuest = isset($_SESSION['verified_guest_booking_id']) && (int)$_SESSION['verified_guest_booking_id'] === $booking_id;

    $stmt = $conn->prepare("
        SELECT b.*,
               DATEDIFF(b.check_out, b.check_in)  AS nights_calc,
               d.category AS discount_category,
               d.state AS discount_state,
               d.original_centavos,
               d.total_centavos
        FROM bookings b
        LEFT JOIN booking_discounts d ON d.booking_id = b.id
        WHERE b.id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $booking_id);
    $stmt->execute();
    $booking = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$booking) {
        http_response_code(404);
        die("Booking record not found.");
    }

    // Validate access token if not logged in as admin or session guest
    if (!$isAdmin && !$isGuest) {
        $checkinToken = $booking['checkin_token'] ?? '';
        $cancelToken = $booking['cancellation_token'] ?? '';
        if (empty($token) || (!hash_equals($checkinToken, $token) && !hash_equals($cancelToken, $token))) {
            http_response_code(403);
            die("Unauthorized access to this invoice.");
        }
    }

    $financial = sf_booking_financials($conn, $booking_id);

    $pay_stmt = $conn->prepare("SELECT status AS payment_status, payment_method AS payment_method_detail, transaction_id, paid_at FROM payments WHERE booking_id = ? AND status = 'verified' ORDER BY id DESC LIMIT 1");
    $pay_stmt->bind_param("i", $booking_id);
    $pay_stmt->execute();
    $latest_payment = $pay_stmt->get_result()->fetch_assoc();
    $pay_stmt->close();

    $booking['deposit_paid'] = $financial['amount_paid'];
    $booking['payment_status'] = $latest_payment['payment_status'] ?? null;
    $booking['payment_method_detail'] = $latest_payment['payment_method_detail'] ?? null;
    $booking['transaction_id'] = $latest_payment['transaction_id'] ?? null;
    $booking['paid_at'] = $latest_payment['paid_at'] ?? null;

    $booking_ref   = 'REF-' . str_pad($booking['id'], 3, '0', STR_PAD_LEFT);
    $nights        = max(1, (int)($booking['nights_calc'] ?? $booking['nights'] ?? 1));
    $deposit_paid  = (float)($booking['deposit_paid'] ?? 0);
    $discount_amt  = (float)($booking['discount_amount'] ?? 0);
    $extra_adults = max(0, (int)($booking['extra_adults'] ?? 0));
    $extra_children = max(0, (int)($booking['extra_children'] ?? 0));
    $included_guests = max(0, (int)$booking['guests_count'] - $extra_adults - $extra_children);
    $discount_category = strtolower((string)($booking['discount_category'] ?? ''));
    $discount_label = $discount_category === 'senior' ? 'Senior Citizen Discount (20%)'
        : ($discount_category === 'pwd' ? 'PWD Discount (20%)' : 'Promo Discount');
    $total_amount = $financial['total_cost'];
    $remaining_balance = $financial['balance_due'];
    $fullPayment = $financial['full_payment'];
    if (isset($booking['original_centavos']) && $total_amount !== null) {
        $discount_amt = max(0, (float)$booking['original_centavos'] / 100 - $total_amount);
    }

    $checkin_fmt = date('D, F j, Y', strtotime($booking['check_in']));
    $checkout_fmt = date('D, F j, Y', strtotime($booking['check_out']));
    $created_fmt = date('F j, Y g:i A', strtotime($booking['created_at'] ?? 'now'));

    // Check-in QR Code Generation
    $base_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
              . '://' . $_SERVER['HTTP_HOST']
              . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
    $checkin_url = $base_url . '/checkin.php?ref=' . urlencode($booking_ref) . '&token=' . urlencode($booking['checkin_token'] ?? '');

    $qr_src = sf_checkin_pass($booking, $checkin_url);
    $balanceDeadline = sf_balance_deadline_label($conn, $booking);

    $autoPrint = isset($_GET['print']) && $_GET['print'] == '1';

    $stayHours = sf_guest_stay_hours($conn);
    return compact(
        'stayHours',
        'booking',
        'booking_ref',
        'nights',
        'deposit_paid',
        'discount_amt',
        'extra_adults',
        'extra_children',
        'included_guests',
        'discount_label',
        'total_amount',
        'remaining_balance',
        'checkin_fmt',
        'checkout_fmt',
        'created_fmt',
        'qr_src',
        'balanceDeadline',
        'fullPayment',
        'autoPrint'
    );
}
