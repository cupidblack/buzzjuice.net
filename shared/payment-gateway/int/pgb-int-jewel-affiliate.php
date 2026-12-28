<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('BZJ_PGB_Jewel_Affiliate_Integration')) {
final class BZJ_PGB_Jewel_Affiliate_Integration {
    private static $logger;

    public static function boot() {
        self::$logger = new BZJ_PGB_Logger('pgb-int-jewel-affiliate');
        add_action('bzj_pgb_fulfill_order', array(__CLASS__, 'process'), 30, 4);
    }

    public static function process($orderId, WC_Order $order, array $row, $subscriptionId = 0) {
        if (!BZJ_PGB_Config::get('jewel_affiliate', false)) return;
        if ((string)$order->get_meta('_bzj_jewel_fulfilled', true) === 'yes') return;

        $baseAmount = (float)$row['source_total'];
        $defaultRate = (float)BZJ_PGB_Config::get('jewel_rebate_rate', 0);
        $rate = (float)apply_filters('bzj_pgb_jewel_rebate_rate', $defaultRate, $order, $row);
        $rebate = (float)apply_filters('bzj_pgb_jewel_rebate_amount', max(0, $baseAmount * ($rate / 100)), $baseAmount, $rate, $order, $row);

        if (function_exists('bzj_jewel_affiliate_apply_rebate')) {
            $result = bzj_jewel_affiliate_apply_rebate(array(
                'woo_order_id'=>$orderId,
                'wp_user_id'=>(int)$row['wp_user_id'],
                'wo_user_id'=>(int)$row['wo_user_id'],
                'affiliate_id'=>(int)$order->get_meta('_bzj_affiliate_id', true),
                'amount'=>$rebate,
                'currency'=>$row['source_currency'],
                'request_id'=>$row['request_id'],
                'subscription_id'=>(int)$subscriptionId,
            ));
            if ($result === false) throw new RuntimeException('Jewel affiliate rebate handler rejected the order.');
            $order->update_meta_data('_bzj_jewel_rebate', wc_format_decimal($rebate, 8));
            $order->update_meta_data('_bzj_jewel_fulfilled', 'yes');
            $order->save();
            self::$logger->log('jewel_rebate_applied', array('woo_order_id'=>$orderId,'rebate'=>$rebate,'rate'=>$rate));
            return;
        }

        // The legacy Streams webhook is an HTTP endpoint, not a reusable service.
        // We deliberately do not include/execute it because doing so could execute
        // request handling code in a WordPress context. Expose the old business
        // logic through bzj_jewel_affiliate_apply_rebate() before enabling this integration.
        $order->update_meta_data('_bzj_jewel_fulfilled', 'pending_handler');
        $order->save();
        self::$logger->log('jewel_handler_missing', array('woo_order_id'=>$orderId,'rebate_calculated'=>$rebate,'rate'=>$rate), true);
    }
}
BZJ_PGB_Jewel_Affiliate_Integration::boot();
}
