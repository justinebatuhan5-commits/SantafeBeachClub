<?php
declare(strict_types=1);

return static function (mysqli $db): void {
    $schema = (string)($db->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
    if ($schema === '') {
        throw new RuntimeException('No active database selected for refund overhaul migration.');
    }

    $addColumns = static function (string $table, array $columns) use ($db, $schema): void {
        $check = $db->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=? AND table_name=? AND column_name=? LIMIT 1');
        foreach ($columns as $column => $definition) {
            $check->bind_param('sss', $schema, $table, $column);
            $check->execute();
            if (!$check->get_result()->fetch_row()) {
                $db->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        }
        $check->close();
    };

    $addIndexIfMissing = static function (string $table, string $indexName, string $ddl) use ($db, $schema): void {
        $check = $db->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=? AND table_name=? AND index_name=? LIMIT 1');
        $check->bind_param('sss', $schema, $table, $indexName);
        $check->execute();
        $exists = (bool)$check->get_result()->fetch_row();
        $check->close();
        if (!$exists) {
            $db->query($ddl);
        }
    };

    // 1. Preserve cancellation policy snapshot on bookings when cancellation occurs.
    $addColumns('bookings', [
        'cancellation_policy_name'       => 'VARCHAR(150) DEFAULT NULL',
        'cancellation_deadline_at'       => 'DATETIME DEFAULT NULL',
        'cancellation_refund_percentage' => 'TINYINT UNSIGNED DEFAULT NULL',
    ]);

    // 2. Extend refund_requests for multi-payment totals, partial refunds, failure tracking, and idempotency.
    $addColumns('refund_requests', [
        'total_paid_amount'          => 'DECIMAL(10,2) DEFAULT NULL',
        'previously_refunded_amount' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'refunded_amount'            => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'outstanding_amount'         => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'policy_name'                => 'VARCHAR(150) DEFAULT NULL',
        'policy_refund_percentage'   => 'TINYINT UNSIGNED DEFAULT NULL',
        'cancelled_at_snapshot'      => 'DATETIME DEFAULT NULL',
        'failure_reason'             => 'TEXT DEFAULT NULL',
        'reconciliation_required'    => 'TINYINT(1) NOT NULL DEFAULT 0',
        'idempotency_key'            => 'VARCHAR(100) DEFAULT NULL',
        'last_notified_event'        => 'VARCHAR(60) DEFAULT NULL',
    ]);

    // Add unique index on paymongo_refund_id (NULLs are permitted multiple times in MySQL/TiDB).
    $addIndexIfMissing(
        'refund_requests',
        'uq_refund_requests_paymongo_refund_id',
        'ALTER TABLE refund_requests ADD UNIQUE KEY uq_refund_requests_paymongo_refund_id (paymongo_refund_id)'
    );
    $addIndexIfMissing(
        'refund_requests',
        'uq_refund_requests_idempotency_key',
        'ALTER TABLE refund_requests ADD UNIQUE KEY uq_refund_requests_idempotency_key (idempotency_key)'
    );

    // 3. Individual payment refund items under a single refund request.
    $db->query("CREATE TABLE IF NOT EXISTS refund_request_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        refund_request_id INT NOT NULL,
        booking_id INT NOT NULL,
        payment_id INT NOT NULL,
        refund_method VARCHAR(30) NOT NULL DEFAULT 'original_source',
        payment_amount DECIMAL(10,2) NOT NULL,
        eligible_amount DECIMAL(10,2) NOT NULL,
        refund_amount DECIMAL(10,2) NOT NULL,
        refunded_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        status VARCHAR(30) NOT NULL DEFAULT 'pending',
        provider_payment_id VARCHAR(100) DEFAULT NULL,
        provider_refund_id VARCHAR(100) DEFAULT NULL,
        provider_status VARCHAR(50) DEFAULT NULL,
        transfer_reference VARCHAR(100) DEFAULT NULL,
        failure_reason TEXT DEFAULT NULL,
        reconciliation_required TINYINT(1) NOT NULL DEFAULT 0,
        attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
        last_attempt_at DATETIME DEFAULT NULL,
        completed_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_refund_item_provider_refund (provider_refund_id),
        INDEX idx_refund_items_request (refund_request_id),
        INDEX idx_refund_items_booking (booking_id),
        INDEX idx_refund_items_payment (payment_id),
        INDEX idx_refund_items_status (status)
    ) ENGINE=InnoDB");

    // 4. Full status lifecycle history for audit trail and guest/admin timeline.
    $db->query("CREATE TABLE IF NOT EXISTS refund_status_history (
        id INT AUTO_INCREMENT PRIMARY KEY,
        refund_request_id INT NOT NULL,
        refund_item_id INT DEFAULT NULL,
        from_status VARCHAR(30) DEFAULT NULL,
        to_status VARCHAR(30) NOT NULL,
        actor VARCHAR(100) NOT NULL DEFAULT 'system',
        actor_role VARCHAR(30) NOT NULL DEFAULT 'system',
        note TEXT DEFAULT NULL,
        metadata_json TEXT DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_refund_history_request (refund_request_id, created_at),
        INDEX idx_refund_history_item (refund_item_id)
    ) ENGINE=InnoDB");

    // 5. Provider / manual refund processing & verification attempts log.
    $db->query("CREATE TABLE IF NOT EXISTS refund_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        refund_request_id INT NOT NULL,
        refund_item_id INT DEFAULT NULL,
        attempt_no INT UNSIGNED NOT NULL DEFAULT 1,
        channel VARCHAR(30) NOT NULL DEFAULT 'paymongo',
        action VARCHAR(40) NOT NULL,
        idempotency_key VARCHAR(100) DEFAULT NULL,
        provider_refund_id VARCHAR(100) DEFAULT NULL,
        provider_status VARCHAR(50) DEFAULT NULL,
        http_status SMALLINT UNSIGNED DEFAULT NULL,
        outcome VARCHAR(30) NOT NULL,
        error_message TEXT DEFAULT NULL,
        response_excerpt TEXT DEFAULT NULL,
        actor VARCHAR(100) NOT NULL DEFAULT 'system',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_refund_attempts_request (refund_request_id, created_at),
        INDEX idx_refund_attempts_item (refund_item_id),
        INDEX idx_refund_attempts_provider (provider_refund_id)
    ) ENGINE=InnoDB");

    // 6. Email notification deduplication log so retries never send duplicate emails.
    $db->query("CREATE TABLE IF NOT EXISTS refund_email_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        refund_request_id INT NOT NULL,
        event_key VARCHAR(80) NOT NULL,
        recipient_email VARCHAR(150) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'sent',
        error_message TEXT DEFAULT NULL,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_refund_email_event (refund_request_id, event_key),
        INDEX idx_refund_email_request (refund_request_id)
    ) ENGINE=InnoDB");

    // 7. Backfill outstanding_amount / refunded_amount for existing historical rows without altering historical net_refund.
    $db->query("UPDATE refund_requests
        SET refunded_amount = CASE WHEN status = 'completed' THEN net_refund ELSE refunded_amount END,
            outstanding_amount = CASE
                WHEN status IN ('completed', 'rejected') THEN 0.00
                ELSE GREATEST(0.00, net_refund - refunded_amount)
            END,
            total_paid_amount = COALESCE(total_paid_amount, refund_amount + refund_fee)
        WHERE total_paid_amount IS NULL OR (status = 'completed' AND refunded_amount = 0 AND net_refund > 0)");
};
