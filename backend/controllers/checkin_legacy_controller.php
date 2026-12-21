<?php
/**
 * Legacy POST compatibility handler for frontend/checkin.php.
 *
 * Reception and admin GET traffic redirects to admin_checkin.
 */

/**
 * Handles legacy POST check-in actions if submitted to frontend/checkin.php.
 */
function sfbc_handle_legacy_checkin_post(mysqli $conn): void
{
    require_csrf_token();
    $action = $_POST['action'] ?? '';

    if ($action === 'checkin') {
        $bookingId = intval($_POST['booking_id'] ?? 0);
        $serverFinancials = sf_booking_financials($conn, $bookingId);
        if (!$serverFinancials || !in_array($serverFinancials['status'], ['Pending', 'Confirmed'], true)) {
            http_response_code(409);
            exit('Booking is not eligible for check-in.');
        }

        if (!isset($serverFinancials['balance_due'])) {
            http_response_code(409);
            exit('Stay total needs front-desk review before check-in.');
        }
        $serverBalanceDue = (float)$serverFinancials['balance_due'];
        $discountCheckin = pm_query($conn, 'SELECT * FROM booking_discounts WHERE booking_id=?', [$bookingId])->get_result()->fetch_assoc();
        if ($discountCheckin && ($discountCheckin['state'] !== 'Confirmed' || discount_due($conn, $discountCheckin) > 0)) {
            header('Location: discount_requests.php?booking=' . $bookingId);
            exit;
        }
        if ($discountCheckin) {
            $_POST['collect_payment'] = '0';
        }
        if (!$discountCheckin && $serverBalanceDue > 0.009 && ($_POST['collect_payment'] ?? '') !== '1') {
            http_response_code(409);
            exit('The remaining balance must be paid before check-in.');
        }

        $printParams = '';
        if (isset($_POST['collect_payment']) && $_POST['collect_payment'] === '1') {
            $paymentMethod = $_POST['payment_method'] ?? 'Front Desk Cash';
            $balanceAmount = $serverBalanceDue;
            $amountTendered = isset($_POST['amount_tendered']) && $_POST['amount_tendered'] !== '' ? floatval($_POST['amount_tendered']) : $balanceAmount;
            $changeAmount = isset($_POST['change_amount']) && $_POST['change_amount'] !== '' ? floatval($_POST['change_amount']) : 0;
            $refNo = trim($_POST['reference_number'] ?? '');

            if ($balanceAmount > 0) {
                $gStmt = $conn->prepare("SELECT guest_name, guest_email FROM bookings WHERE id = ?");
                $gStmt->bind_param("i", $bookingId);
                $gStmt->execute();
                $gRes = $gStmt->get_result()->fetch_assoc();
                $gStmt->close();

                if ($gRes) {
                    $guestName = $gRes['guest_name'];
                    $guestEmail = $gRes['guest_email'];
                    $txnId = (!empty($refNo) && $paymentMethod !== 'Front Desk Cash') ? $refNo : 'TXN-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

                    $pStmt = $conn->prepare("INSERT INTO payments (booking_id, guest_name, guest_email, amount, payment_method, transaction_id, status, accounting_status, amount_tendered, change_amount, purpose) VALUES (?, ?, ?, ?, ?, ?, 'verified', 'deferred', ?, ?, 'balance')");
                    $pStmt->bind_param("issdssdd", $bookingId, $guestName, $guestEmail, $balanceAmount, $paymentMethod, $txnId, $amountTendered, $changeAmount);
                    $pStmt->execute();
                    $pStmt->close();

                    $printParams = "&print_rcpt=1&bid=" . urlencode((string)$bookingId) . "&txn=" . urlencode($txnId) . "&method=" . urlencode($paymentMethod) . "&amount=" . urlencode((string)$balanceAmount) . "&tendered=" . urlencode((string)$amountTendered) . "&change=" . urlencode((string)$changeAmount);

                    $notifTitle = 'Balance Payment Collected';
                    $notifType = 'info';
                    $notifMessage = 'Collected remaining balance of ₱' . number_format($balanceAmount, 2) . ' via ' . $paymentMethod . ' for guest ' . htmlspecialchars($guestName) . ' (REF-' . str_pad((string)$bookingId, 3, '0', STR_PAD_LEFT) . ') at check-in.';

                    $nStmt = $conn->prepare("INSERT INTO notifications (title, message, type, booking_id) VALUES (?, ?, ?, ?)");
                    $nStmt->bind_param("sssi", $notifTitle, $notifMessage, $notifType, $bookingId);
                    $nStmt->execute();
                    $nStmt->close();
                }
            }
        }

        $stmt = $conn->prepare("UPDATE bookings SET status = 'Checked In' WHERE id = ?");
        $stmt->bind_param("i", $bookingId);
        $stmt->execute();
        $stmt->close();
        sf_refresh_balance_status($conn, $bookingId);

        $roomStmt = $conn->prepare("SELECT room_id FROM bookings WHERE id = ?");
        $roomStmt->bind_param("i", $bookingId);
        $roomStmt->execute();
        $roomQuery = $roomStmt->get_result();
        if ($roomQuery && $roomQuery->num_rows > 0) {
            $roomId = (int)$roomQuery->fetch_assoc()['room_id'];
            if ($roomId > 0) {
                $uStmt = $conn->prepare("UPDATE rooms SET status = 'occupied' WHERE id = ?");
                $uStmt->bind_param("i", $roomId);
                $uStmt->execute();
                $uStmt->close();
            }
        }
        $roomStmt->close();

        $adminUser = $_SESSION['admin_username'] ?? 'System';
        log_activity($conn, $adminUser, 'Check-in Guest', 'Checked in booking ID #' . $bookingId);

        if (isset($_POST['format']) && $_POST['format'] === 'json') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit;
        }

        header("Location: admin_checkin?success=1" . $printParams);
        exit;
    }

    if ($action === 'walkin_checkin') {
        require_once __DIR__ . '/../helpers/walkin_helper.php';
        sf_handle_walkin($conn);
    }
}
