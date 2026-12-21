<?php
declare(strict_types=1);

return static function (mysqli $db): void {
    $db->query(<<<'SQL'
CREATE TABLE IF NOT EXISTS `private_files` (
    `file_key` VARCHAR(191) NOT NULL,
    `mime_type` VARCHAR(80) NOT NULL,
    `size_bytes` INT UNSIGNED NOT NULL DEFAULT 0,
    `content` MEDIUMBLOB NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`file_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
};
