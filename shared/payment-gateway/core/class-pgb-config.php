<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Config {
    const VERSION = '18.0.0';
    const OPTION_PREFIX = 'bzj_pgb_';

    public static function path() {
        return BZJ_PGB_PATH;
    }

    public static function get($key, $default = null) {
        $defaults = self::defaults();
        if (array_key_exists($key, $defaults)) {
            $default = $defaults[$key];
        }
        return get_option(self::OPTION_PREFIX . $key, $default);
    }

    public static function set($key, $value) {
        return update_option(self::OPTION_PREFIX . $key, $value, false);
    }

    public static function defaults() {
        return array(
            'enabled' => true,
            'debug_logging' => false,
            'handoff_ttl' => 900,
            'currency_conversion' => true,
            'subscriptions' => true,
            'affiliate_wp' => true,
            'jewel_affiliate' => false,
            'jewel_rebate_rate' => 0,
            'auto_repair_subscription_products' => true,
            'sync_wp_role' => false,
            'post_thankyou_redirect' => false,
            'retry_max_attempts' => 10,
            'component_fingerprint' => '',
            'streams_table' => 'Wo_BZJ_PGB_Orders',
        );
    }

    public static function streams_table() {
        $table = (string) self::get('streams_table', 'Wo_BZJ_PGB_Orders');
        $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        return $table !== '' ? $table : 'Wo_BZJ_PGB_Orders';
    }

    public static function handoff_secret() {
        $secret = getenv('BZJ_PGB_HANDOFF_SECRET');
        if ($secret === false || trim($secret) === '') {
            return '';
        }
        return trim($secret);
    }

    public static function sanitize_boolean($value) {
        return !empty($value);
    }
}
