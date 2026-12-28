<?php
/**
 * Buzzjuice Payment Gateway Bridge client protocol.
 *
 * This file is framework-agnostic and may be loaded from Buzzjuice Streams
 * without WordPress. It contains the handoff protocol, signing helpers and
 * shared Streams bridge-table schema.
 */

if (!function_exists('bzj_pgb_normalize_string')) {
    function bzj_pgb_normalize_string($value, $maxLength = 255) {
        $value = trim((string) $value);
        if ($maxLength > 0 && strlen($value) > $maxLength) {
            $value = substr($value, 0, $maxLength);
        }
        return $value;
    }
}

if (!function_exists('bzj_pgb_normalize_currency')) {
    function bzj_pgb_normalize_currency($currency) {
        $currency = strtoupper(preg_replace('/[^A-Z0-9_\-]/', '', (string) $currency));
        return $currency !== '' ? substr($currency, 0, 12) : '';
    }
}

if (!function_exists('bzj_pgb_random_token')) {
    function bzj_pgb_random_token($bytes = 32) {
        try {
            return bin2hex(random_bytes(max(16, (int) $bytes)));
        } catch (Throwable $e) {
            return hash('sha256', uniqid('', true) . mt_rand() . microtime(true));
        }
    }
}

if (!function_exists('bzj_pgb_sign_handoff')) {
    function bzj_pgb_sign_handoff($requestId, $token, $secret) {
        return hash_hmac('sha256', (string) $requestId . '|' . (string) $token, (string) $secret);
    }
}

if (!function_exists('bzj_pgb_hash_token')) {
    function bzj_pgb_hash_token($token) {
        return hash('sha256', (string) $token);
    }
}

if (!function_exists('bzj_pgb_ensure_streams_table')) {
    function bzj_pgb_ensure_streams_table(mysqli $db, $tableName, callable $logger = null) {
        $tableName = preg_replace('/[^A-Za-z0-9_]/', '', (string) $tableName);
        if ($tableName === '') {
            throw new RuntimeException('Invalid payment gateway bridge table name.');
        }

        $createSql = "CREATE TABLE IF NOT EXISTS `{$tableName}` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `request_id` VARCHAR(64) NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `signature_hash` CHAR(64) NOT NULL,
            `wp_user_id` BIGINT UNSIGNED NOT NULL,
            `wo_user_id` BIGINT UNSIGNED NOT NULL,
            `transaction_kind` VARCHAR(32) NOT NULL,
            `product_id` BIGINT UNSIGNED NULL,
            `variation_id` BIGINT UNSIGNED NULL,
            `product_name` VARCHAR(255) NULL,
            `quantity` INT UNSIGNED NOT NULL DEFAULT 1,
            `source_unit_price` DECIMAL(20,8) NOT NULL DEFAULT 0,
            `source_total` DECIMAL(20,8) NOT NULL DEFAULT 0,
            `source_currency` VARCHAR(12) NOT NULL,
            `product_owner_id` BIGINT UNSIGNED NULL,
            `wow_post_id` BIGINT UNSIGNED NULL,
            `qdw_order_id` VARCHAR(128) NULL,
            `address_id` BIGINT UNSIGNED NULL,
            `target_currency` VARCHAR(12) NULL,
            `target_total` DECIMAL(20,8) NULL,
            `woo_order_id` BIGINT UNSIGNED NULL,
            `woo_subscription_id` BIGINT UNSIGNED NULL,
            `checkout_url` TEXT NULL,
            `status` VARCHAR(32) NOT NULL DEFAULT 'pending',
            `payment_status` VARCHAR(32) NOT NULL DEFAULT 'pending',
            `fulfillment_status` VARCHAR(32) NOT NULL DEFAULT 'pending',
            `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
            `last_error` TEXT NULL,
            `payload_json` LONGTEXT NULL,
            `expires_at` DATETIME NOT NULL,
            `streams_fulfilled_at` DATETIME NULL,
            `affiliate_fulfilled_at` DATETIME NULL,
            `jewel_fulfilled_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_request_id` (`request_id`),
            UNIQUE KEY `uq_token_hash` (`token_hash`),
            KEY `idx_wp_user_id` (`wp_user_id`),
            KEY `idx_wo_user_id` (`wo_user_id`),
            KEY `idx_woo_order_id` (`woo_order_id`),
            KEY `idx_status` (`status`),
            KEY `idx_fulfillment_status` (`fulfillment_status`),
            KEY `idx_expires_at` (`expires_at`),
            KEY `idx_updated_at` (`updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        if (!$db->query($createSql)) {
            throw new RuntimeException('Unable to create payment gateway bridge table: ' . $db->error);
        }

        $required = array(
            'signature_hash' => "ADD COLUMN `signature_hash` CHAR(64) NOT NULL AFTER `token_hash`",
            'target_currency' => "ADD COLUMN `target_currency` VARCHAR(12) NULL AFTER `address_id`",
            'target_total' => "ADD COLUMN `target_total` DECIMAL(20,8) NULL AFTER `target_currency`",
            'woo_subscription_id' => "ADD COLUMN `woo_subscription_id` BIGINT UNSIGNED NULL AFTER `woo_order_id`",
            'attempts' => "ADD COLUMN `attempts` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `fulfillment_status`",
            'last_error' => "ADD COLUMN `last_error` TEXT NULL AFTER `attempts`",
            'payload_json' => "ADD COLUMN `payload_json` LONGTEXT NULL AFTER `last_error`",
            'streams_fulfilled_at' => "ADD COLUMN `streams_fulfilled_at` DATETIME NULL AFTER `expires_at`",
            'affiliate_fulfilled_at' => "ADD COLUMN `affiliate_fulfilled_at` DATETIME NULL AFTER `streams_fulfilled_at`",
            'jewel_fulfilled_at' => "ADD COLUMN `jewel_fulfilled_at` DATETIME NULL AFTER `affiliate_fulfilled_at`",
            'updated_at' => "ADD COLUMN `updated_at` DATETIME NOT NULL AFTER `created_at`",
        );

        $existing = array();
        $result = $db->query("SHOW COLUMNS FROM `{$tableName}`");
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $existing[$row['Field']] = true;
            }
            $result->free();
        }

        foreach ($required as $column => $ddl) {
            if (!isset($existing[$column])) {
                if (!$db->query("ALTER TABLE `{$tableName}` {$ddl}")) {
                    throw new RuntimeException("Unable to add missing bridge-table column {$column}: " . $db->error);
                }
                if ($logger) {
                    $logger('schema_column_added', array('column' => $column));
                }
            }
        }

        $indexes = array(
            'uq_request_id' => "UNIQUE KEY `uq_request_id` (`request_id`)",
            'uq_token_hash' => "UNIQUE KEY `uq_token_hash` (`token_hash`)",
            'idx_wp_user_id' => "KEY `idx_wp_user_id` (`wp_user_id`)",
            'idx_wo_user_id' => "KEY `idx_wo_user_id` (`wo_user_id`)",
            'idx_woo_order_id' => "KEY `idx_woo_order_id` (`woo_order_id`)",
            'idx_status' => "KEY `idx_status` (`status`)",
            'idx_fulfillment_status' => "KEY `idx_fulfillment_status` (`fulfillment_status`)",
            'idx_expires_at' => "KEY `idx_expires_at` (`expires_at`)",
            'idx_updated_at' => "KEY `idx_updated_at` (`updated_at`)",
        );
        foreach ($indexes as $indexName => $indexDdl) {
            $indexExists = false;
            $idxResult = $db->query("SHOW INDEX FROM `{$tableName}` WHERE Key_name='" . $db->real_escape_string($indexName) . "'");
            if ($idxResult) {
                $indexExists = $idxResult->num_rows > 0;
                $idxResult->free();
            }
            if (!$indexExists) {
                if (!$db->query("ALTER TABLE `{$tableName}` ADD {$indexDdl}")) {
                    throw new RuntimeException("Unable to add missing bridge-table index {$indexName}: " . $db->error);
                }
            }
        }

        return true;
    }
}
