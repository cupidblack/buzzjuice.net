<?php
/**
 * Buzzjuice Payment Gateway Bridge compatibility shim.
 *
 * The old remote-API synchronizer has been retired. The v18 MU engine is
 * now the sole WooCommerce payment fulfillment authority.
 *
 * This shim exists only so legacy code that calls
 * bluecrown_affiliatewp_post_checkout_verification() does not fatal during
 * migration. It installs no WooCommerce hooks and performs no side effects.
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bluecrown_affiliatewp_post_checkout_verification')) {
    function bluecrown_affiliatewp_post_checkout_verification($orderId) {
        if (!class_exists('BZJ_PGB_Bootstrap')) {
            return false;
        }
        try {
            return BZJ_PGB_Bootstrap::instance()->fulfill_order((int)$orderId, 'legacy_compatibility_shim');
        } catch (Throwable $e) {
            return false;
        }
    }
}
