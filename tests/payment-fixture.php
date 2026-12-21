<?php
// Both payment suites create connection-local tables before calling this.
function payment_fixture_columns(mysqli $db): void
{
    $db->query("CREATE TEMPORARY TABLE settings (setting_key VARCHAR(100),setting_value VARCHAR(100))");
    $db->query("ALTER TABLE bookings ADD quoted_total DECIMAL(14,2), ADD balance_status VARCHAR(30),
        ADD balance_due_at DATETIME, ADD balance_grace_expires_at DATETIME, ADD balance_paid_at DATETIME");
}
