<?php
declare(strict_types=1);

return static function (mysqli $db): void {
    foreach (['administrators', 'receptionists'] as $table) {
        $cols = [];
        $res = $db->query("SHOW COLUMNS FROM `{$table}`");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $cols[(string)$row['Field']] = true;
            }
        }

        if (!isset($cols['security_pin_hash'])) {
            $db->query("ALTER TABLE `{$table}` ADD COLUMN security_pin_hash VARCHAR(255) DEFAULT NULL AFTER password");
        }
        if (!isset($cols['pin_failed_attempts'])) {
            $db->query("ALTER TABLE `{$table}` ADD COLUMN pin_failed_attempts INT NOT NULL DEFAULT 0 AFTER failed_login_count");
        }
        if (!isset($cols['pin_updated_at'])) {
            $db->query("ALTER TABLE `{$table}` ADD COLUMN pin_updated_at DATETIME DEFAULT NULL AFTER security_pin_hash");
        }
    }
};
