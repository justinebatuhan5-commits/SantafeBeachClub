<?php
declare(strict_types=1);

/**
 * Add composite indexes for availability, booking financial lookups,
 * and refund reconciliation queries (HAG-11 / HAG-20).
 */
return static function (mysqli $db): void {
    $schema = (string)($db->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
    if ($schema === '') {
        throw new RuntimeException('No active database selected for composite indexes migration.');
    }

    $hasColumns = static function (string $table, array $columns) use ($db, $schema): bool {
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $sql = "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name IN ({$placeholders})";
        $stmt = $db->prepare($sql);
        $types = 'ss' . str_repeat('s', count($columns));
        $params = array_merge([$schema, $table], $columns);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $count = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        return $count === count($columns);
    };

    $addIndexIfMissing = static function (string $table, string $indexName, array $columns) use ($db, $schema, $hasColumns): void {
        if (!$hasColumns($table, $columns)) {
            return;
        }
        $check = $db->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = ? LIMIT 1');
        $check->bind_param('sss', $schema, $table, $indexName);
        $check->execute();
        $exists = (bool)$check->get_result()->fetch_row();
        $check->close();
        if (!$exists) {
            $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $columns));
            $db->query("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$colList})");
        }
    };

    $addIndexIfMissing('rooms', 'idx_rooms_type_status', ['type', 'status']);
    $addIndexIfMissing('bookings', 'idx_bookings_room_status_dates', ['room_id', 'status', 'check_in', 'check_out']);
    $addIndexIfMissing('bookings', 'idx_bookings_room_type_status_dates', ['room_type_id', 'status', 'check_in', 'check_out']);
    $addIndexIfMissing('payments', 'idx_payments_booking_status_purpose_id', ['booking_id', 'status', 'purpose', 'id']);
    $addIndexIfMissing('refund_requests', 'idx_refund_requests_payment_reconciliation', ['payment_id', 'reconciliation_required']);
};
