<?php
/**
 * Plugin Name: Buzzjuice Payment Gateway Bridge
 * Description: Durable local WooCommerce payment engine for Buzzjuice Streams (WoWonder).
 * Version: 18.0.0
 * Author: Buzzjuice
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('BZJ_PGB_VERSION')) define('BZJ_PGB_VERSION', '18.0.0');
if (!defined('BZJ_PGB_PATH')) define('BZJ_PGB_PATH', wp_normalize_path(ABSPATH . 'shared/payment-gateway'));

if (!is_dir(BZJ_PGB_PATH)) {
    return;
}

require_once BZJ_PGB_PATH . '/core/class-pgb-config.php';
require_once BZJ_PGB_PATH . '/pgb-client.php';
require_once ABSPATH . 'shared/db_helpers.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-logger.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-database.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-currency.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-order.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-streams.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-fulfillment.php';
require_once BZJ_PGB_PATH . '/core/class-pgb-bootstrap.php';

add_action('plugins_loaded', function () {
    BZJ_PGB_Bootstrap::instance()->init();
}, 999);
