<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Fulfillment {
    private $logger;
    private $database;
    private $streams;
    private $orderService;

    public function __construct(BZJ_PGB_Logger $logger, BZJ_PGB_Database $database, BZJ_PGB_Streams $streams, BZJ_PGB_Order $orderService) {
        $this->logger = $logger;
        $this->database = $database;
        $this->streams = $streams;
        $this->orderService = $orderService;
    }

    public function process_order($orderId, $source = 'hook') {
        $order = wc_get_order($orderId);
        if (!$order) {
            $this->logger->log('fulfillment_order_not_found', array('woo_order_id' => (int)$orderId), true);
            return false;
        }
        if ((string) $order->get_meta('_buzzjuice_origin', true) !== 'streams') {
            return false;
        }
        if ((string) $order->get_meta('_bzj_pgb_fulfillment_in_progress', true) === 'yes') {
            $this->logger->log('fulfillment_reentrant_call_skipped', array('woo_order_id'=>$orderId));
            return true;
        }
        $requestId = (string) $order->get_meta('_bzj_pgb_request_id', true);
        if ($requestId === '') {
            $this->logger->log('fulfillment_missing_request_id', array('woo_order_id' => $order->get_id()), true);
            return false;
        }

        $this->database->ensure_integrity();
        $row = $this->database->get_by_request($requestId);
        if (!$row) {
            $this->logger->log('fulfillment_intent_not_found', array('woo_order_id' => $order->get_id(), 'request_id' => $requestId), true);
            return false;
        }
        if ((string)$row['fulfillment_status'] === 'completed') {
            return true;
        }
        if (!$this->database->acquire_lock($requestId)) {
            $this->logger->log('fulfillment_lock_busy', array('request_id' => $requestId, 'woo_order_id' => $order->get_id()));
            return false;
        }

        try {
            $this->database->increment_attempts($requestId);
            $row = $this->database->get_by_request($requestId);
            $this->database->update_intent($requestId, array(
                'status' => 'processing',
                'payment_status' => $order->is_paid() ? 'paid' : (string)$order->get_status(),
                'fulfillment_status' => 'processing',
                'last_error' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));

            $order->update_meta_data('_bzj_pgb_fulfillment_in_progress', 'yes');
            $order->save();

            if (!$order->is_paid()) {
                $this->database->update_intent($requestId, array('status' => 'checkout', 'fulfillment_status' => 'pending', 'updated_at' => gmdate('Y-m-d H:i:s')));
                $order->delete_meta_data('_bzj_pgb_fulfillment_in_progress');
                $order->save();
                return false;
            }

            $subscriptionId = $this->ensure_subscription($row, $order);
            if (empty($order->get_meta('_bzj_streams_fulfilled', true))) {
                $this->streams->fulfill($row, $order);
                $order->update_meta_data('_bzj_streams_fulfilled', 'yes');
                $order->save();
            }
            if (!empty($subscriptionId)) {
                $this->database->update_intent($requestId, array('woo_subscription_id' => $subscriptionId, 'updated_at' => gmdate('Y-m-d H:i:s')));
            }

            do_action('bzj_pgb_fulfill_order', $order->get_id(), $order, $row, $subscriptionId);

            $order->update_meta_data('_bzj_pgb_fulfillment_completed_at', gmdate('c'));
            $order->delete_meta_data('_bzj_pgb_fulfillment_in_progress');
            $order->save();
            $this->database->update_intent($requestId, array(
                'status' => 'completed',
                'payment_status' => 'paid',
                'fulfillment_status' => 'completed',
                'last_error' => null,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ));
            $order->add_order_note('Buzzjuice Payment Gateway Bridge fulfillment completed.');
            $this->logger->log('fulfillment_completed', array('woo_order_id' => $order->get_id(), 'request_id' => $requestId, 'subscription_id' => $subscriptionId, 'source' => $source));
            return true;
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $this->logger->log('fulfillment_failed', array('woo_order_id' => $order->get_id(), 'request_id' => $requestId, 'source' => $source, 'error' => $message), true);
            try {
                $this->database->update_intent($requestId, array(
                    'status' => 'failed',
                    'payment_status' => $order->is_paid() ? 'paid' : (string)$order->get_status(),
                    'fulfillment_status' => 'failed',
                    'last_error' => $message,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
            } catch (Throwable $dbError) {
                $this->logger->log('fulfillment_failure_status_update_failed', array('request_id' => $requestId, 'error' => $dbError->getMessage()), true);
            }
            $order->add_order_note('Buzzjuice fulfillment requires retry: ' . $message);
            $order->delete_meta_data('_bzj_pgb_fulfillment_in_progress');
            $order->save();
            $this->schedule_retry($order->get_id(), (int) ($row['attempts'] ?? 0));
            return false;
        } finally {
            $this->database->release_lock($requestId);
        }
    }

    public function retry_scheduled($orderId) {
        return $this->process_order($orderId, 'cron_retry');
    }

    public function process_subscription(WC_Subscription $subscription) {
        $parentId = (int) $subscription->get_parent_id();
        if ($parentId > 0) {
            return $this->process_order($parentId, 'subscription_active');
        }
        return false;
    }

    private function ensure_subscription(array $row, WC_Order $order) {
        if (strtoupper((string)$row['transaction_kind']) !== 'PRO' || !BZJ_PGB_Config::get('subscriptions', true)) {
            return 0;
        }
        if (!function_exists('wcs_get_subscriptions_for_order') || !function_exists('wcs_create_subscription') || !class_exists('WC_Subscriptions_Product')) {
            throw new RuntimeException('WooCommerce Subscriptions is not available for a PRO order.');
        }

        $existing = wcs_get_subscriptions_for_order($order, array('order_type' => 'parent'));
        if (is_array($existing) && !empty($existing)) {
            foreach ($existing as $subscription) {
                if ($subscription instanceof WC_Subscription) {
                    if ($subscription->get_status() !== 'active' && $order->is_paid()) {
                        $subscription->update_status('active', 'Activated by Buzzjuice Payment Gateway Bridge.');
                    }
                    return (int) $subscription->get_id();
                }
            }
        }

        $item = null;
        foreach ($order->get_items('line_item') as $candidate) {
            if ($candidate instanceof WC_Order_Item_Product) {
                $item = $candidate;
                break;
            }
        }
        if (!$item) {
            throw new RuntimeException('Unable to find the PRO product line item in the WooCommerce order.');
        }
        $product = $item->get_product();
        if (!$product) {
            throw new RuntimeException('Unable to load the PRO product from the order.');
        }
        $checkId = $product->is_type('variation') ? $product->get_id() : $product->get_id();
        if (!WC_Subscriptions_Product::is_subscription($checkId)) {
            if ($product->get_parent_id() > 0) {
                $checkId = $product->get_parent_id();
            }
        }
        if (!WC_Subscriptions_Product::is_subscription($checkId)) {
            throw new RuntimeException('The purchased PRO line item is not a valid subscription product.');
        }

        $period = WC_Subscriptions_Product::get_period($checkId);
        $interval = (int) WC_Subscriptions_Product::get_interval($checkId);
        if ($period === '' || $interval <= 0) {
            throw new RuntimeException('The PRO subscription product has an invalid billing schedule.');
        }

        $subscription = wcs_create_subscription(array(
            'order_id' => $order->get_id(),
            'customer_id' => $order->get_customer_id(),
            'billing_period' => $period,
            'billing_interval' => $interval,
            'created_via' => 'buzzjuice-pgb',
            'start_date' => gmdate('Y-m-d H:i:s'),
        ));
        if (is_wp_error($subscription)) {
            throw new RuntimeException('Subscription creation failed: ' . $subscription->get_error_message());
        }
        if (!($subscription instanceof WC_Subscription)) {
            throw new RuntimeException('Subscription creation returned an invalid object.');
        }

        if (function_exists('wcs_copy_order_address')) {
            wcs_copy_order_address($order, $subscription, 'billing');
            wcs_copy_order_address($order, $subscription, 'shipping');
        } else {
            $this->copy_subscription_addresses($order, $subscription);
        }
        $subscription->set_currency($order->get_currency());
        $subscription->set_payment_method($order->get_payment_method());
        $subscription->set_payment_method_title($order->get_payment_method_title());

        $subItem = new WC_Order_Item_Product();
        $subItem->set_product($product);
        $subItem->set_quantity($item->get_quantity());
        $subItem->set_subtotal((float)$item->get_subtotal());
        $subItem->set_total((float)$item->get_total());
        $subItem->set_subtotal_tax((float)$item->get_subtotal_tax());
        $subItem->set_total_tax((float)$item->get_total_tax());
        if ($product->is_type('variation')) {
            $subItem->set_variation_id($product->get_id());
        }
        $subscription->add_item($subItem);
        $subscription->update_meta_data('_bzj_pgb_request_id', $row['request_id']);
        $subscription->update_meta_data('_bzj_pgb_parent_order_id', $order->get_id());
        $subscription->update_meta_data('_bzj_wow_user_id', (int)$row['wo_user_id']);
        $subscription->update_meta_data('_buzzjuice_origin', 'streams');
        $subscription->calculate_totals(false);
        if (method_exists($subscription, 'update_dates')) {
            $nextPayment = strtotime('+' . $interval . ' ' . $period, current_time('timestamp', true));
            if ($nextPayment !== false) {
                $subscription->update_dates(array('next_payment' => gmdate('Y-m-d H:i:s', $nextPayment)));
            }
            $length = (int) WC_Subscriptions_Product::get_length($checkId);
            if ($length > 0) {
                $endTimestamp = strtotime('+' . ($length * $interval) . ' ' . $period, current_time('timestamp', true));
                if ($endTimestamp !== false) {
                    $subscription->update_dates(array('end' => gmdate('Y-m-d H:i:s', $endTimestamp)));
                }
            }
        }
        $subscription->save();

        if ($order->is_paid()) {
            $subscription->update_status('active', 'Activated by Buzzjuice Payment Gateway Bridge.');
        }
        return (int) $subscription->get_id();
    }

    private function copy_subscription_addresses(WC_Order $order, WC_Subscription $subscription) {
        foreach (array('billing','shipping') as $type) {
            foreach (array('first_name','last_name','company','address_1','address_2','city','state','postcode','country','email','phone') as $field) {
                $getter = "get_{$type}_{$field}";
                $setter = "set_{$type}_{$field}";
                if (method_exists($order, $getter) && method_exists($subscription, $setter)) {
                    $subscription->{$setter}($order->{$getter}());
                }
            }
        }
    }

    private function schedule_retry($orderId, $attempts) {
        if (!function_exists('wp_schedule_single_event')) return;
        $max = (int) BZJ_PGB_Config::get('retry_max_attempts', 10);
        if ($attempts >= $max) return;
        $delay = min(3600, max(60, 60 * max(1, $attempts + 1)));
        if (!wp_next_scheduled('bzj_pgb_retry_order', array((int)$orderId))) {
            wp_schedule_single_event(time() + $delay, 'bzj_pgb_retry_order', array((int)$orderId));
        }
    }
}
