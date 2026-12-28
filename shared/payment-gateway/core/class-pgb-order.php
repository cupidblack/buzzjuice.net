<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Order {
    private $logger;
    private $currency;
    private $database;

    public function __construct(BZJ_PGB_Logger $logger, BZJ_PGB_Currency $currency, BZJ_PGB_Database $database) {
        $this->logger = $logger;
        $this->currency = $currency;
        $this->database = $database;
    }

    public function get_or_create($row) {
        if (!empty($row['woo_order_id'])) {
            $existing = wc_get_order((int) $row['woo_order_id']);
            if ($existing) {
                $checkout = $existing->get_checkout_payment_url(false);
                $this->database->update_intent($row['request_id'], array(
                    'checkout_url' => $checkout,
                    'status' => 'checkout',
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ));
                return array('order' => $existing, 'checkout_url' => $checkout, 'created' => false);
            }
            $this->logger->log('stale_woo_order_reference', array('request_id' => $row['request_id'], 'woo_order_id' => $row['woo_order_id']));
        }

        $resolved = $this->resolve_product($row);
        $product = $resolved['product'];
        $productId = $resolved['parent_id'];
        $variationId = $resolved['variation_id'];

        if ((string) $row['transaction_kind'] === 'PRO' && BZJ_PGB_Config::get('subscriptions', true)) {
            $this->ensure_subscription_product($productId, $variationId, $product);
        }

        $sourceCurrency = strtoupper((string) $row['source_currency']);
        $targetCurrency = $this->currency->get_current_currency();
        $sourceTotal = (float) $row['source_total'];
        $sourceUnit = (float) $row['source_unit_price'];
        $targetTotal = $this->currency->convert($sourceTotal, $sourceCurrency, $targetCurrency);
        $targetUnit = $this->currency->convert($sourceUnit, $sourceCurrency, $targetCurrency);

        $order = wc_create_order(array(
            'customer_id' => (int) $row['wp_user_id'],
            'created_via' => 'buzzjuice-pgb',
        ));
        if (is_wp_error($order)) {
            throw new RuntimeException('WooCommerce could not create the order: ' . $order->get_error_message());
        }
        if (!($order instanceof WC_Order)) {
            throw new RuntimeException('WooCommerce order creation returned an invalid object.');
        }

        $order->set_currency($targetCurrency);
        $this->populate_customer_details($order, $row);

        $item = new WC_Order_Item_Product();
        $item->set_product($product);
        $item->set_quantity(max(1, (int) $row['quantity']));
        $item->set_subtotal((float) $targetTotal);
        $item->set_total((float) $targetTotal);
        $item->set_subtotal_tax(0);
        $item->set_total_tax(0);
        if ($variationId > 0 && $item->get_variation_id() === 0) {
            $item->set_variation_id($variationId);
        }
        $item->add_meta_data('_bzj_source_unit_price', wc_format_decimal($sourceUnit, 8), true);
        $item->add_meta_data('_bzj_source_total', wc_format_decimal($sourceTotal, 8), true);
        $item->add_meta_data('_bzj_source_currency', $sourceCurrency, true);
        $item->add_meta_data('_bzj_request_id', $row['request_id'], true);
        $order->add_item($item);

        $this->set_order_meta($order, $row, $productId, $variationId, $sourceTotal, $targetTotal, $sourceCurrency, $targetCurrency);
        $order->calculate_totals(false);
        $order->add_order_note('Created by Buzzjuice Payment Gateway Bridge v18.0.0. Awaiting customer payment.');
        $order->save();

        $checkout = $order->get_checkout_payment_url(false);
        $this->database->update_intent($row['request_id'], array(
            'product_id' => $productId,
            'variation_id' => $variationId,
            'target_currency' => $targetCurrency,
            'target_total' => $targetTotal,
            'woo_order_id' => $order->get_id(),
            'checkout_url' => $checkout,
            'status' => 'checkout',
            'payment_status' => 'pending',
            'fulfillment_status' => 'pending',
            'last_error' => null,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ));

        $this->logger->log('woo_order_created', array(
            'request_id' => $row['request_id'],
            'woo_order_id' => $order->get_id(),
            'product_id' => $productId,
            'variation_id' => $variationId,
            'currency' => $targetCurrency,
            'total' => $targetTotal,
        ));

        return array('order' => $order, 'checkout_url' => $checkout, 'created' => true, 'target_unit' => $targetUnit);
    }

    private function resolve_product($row) {
        $configuredId = !empty($row['product_id']) ? (int) $row['product_id'] : 0;
        if ($configuredId <= 0) {
            throw new RuntimeException('No WooCommerce product mapping exists for this payment intent.');
        }
        $configured = wc_get_product($configuredId);
        if (!$configured) {
            throw new RuntimeException("Configured WooCommerce product {$configuredId} was not found.");
        }

        $variationId = !empty($row['variation_id']) ? (int) $row['variation_id'] : 0;
        $parentId = $configuredId;
        $product = $configured;

        if ($configured->is_type('variation')) {
            $variationId = $configured->get_id();
            $parentId = $configured->get_parent_id();
            $parent = $parentId ? wc_get_product($parentId) : false;
            if (!$parent) {
                throw new RuntimeException('Configured WooCommerce variation has no valid parent product.');
            }
            $product = $configured;
        } elseif ($configured->is_type(array('variable','variable-subscription'))) {
            if ($variationId <= 0) {
                throw new RuntimeException('A variation is required for the configured variable product.');
            }
            $variation = wc_get_product($variationId);
            if (!$variation || !$variation->is_type('variation')) {
                throw new RuntimeException('The requested variation does not exist.');
            }
            if ((int) $variation->get_parent_id() !== $parentId) {
                throw new RuntimeException('The requested variation does not belong to the configured parent product.');
            }
            $product = $variation;
        }

        return array('product' => $product, 'parent_id' => $parentId, 'variation_id' => $variationId);
    }

    private function ensure_subscription_product($parentId, $variationId, WC_Product $product) {
        if (!class_exists('WC_Subscriptions_Product')) {
            throw new RuntimeException('WooCommerce Subscriptions is required for PRO payments.');
        }
        $checkId = $variationId > 0 ? $variationId : $parentId;
        $isSubscription = WC_Subscriptions_Product::is_subscription($checkId);
        if ($isSubscription) {
            return;
        }
        if (!BZJ_PGB_Config::get('auto_repair_subscription_products', true)) {
            throw new RuntimeException('Configured PRO product is not a WooCommerce subscription product.');
        }

        $period = get_post_meta($checkId, '_subscription_period', true);
        $interval = (int) get_post_meta($checkId, '_subscription_interval', true);
        $length = (int) get_post_meta($checkId, '_subscription_length', true);
        if ($period === '' && $parentId !== $checkId) {
            $period = get_post_meta($parentId, '_subscription_period', true);
        }
        if ($interval <= 0 && $parentId !== $checkId) {
            $interval = (int) get_post_meta($parentId, '_subscription_interval', true);
        }
        if ($length <= 0 && $parentId !== $checkId) {
            $length = (int) get_post_meta($parentId, '_subscription_length', true);
        }
        if ($period === '' || $interval <= 0) {
            throw new RuntimeException('PRO product lacks subscription period/interval metadata; it was not auto-converted.');
        }

        $targetId = $parentId;
        $terms = wp_get_object_terms($targetId, 'product_type', array('fields' => 'slugs'));
        if (!is_wp_error($terms) && !in_array('variable-subscription', $terms, true) && $variationId > 0) {
            wp_set_object_terms($targetId, 'variable-subscription', 'product_type', false);
            clean_post_cache($targetId);
            $this->logger->log('subscription_product_parent_repaired', array('parent_id' => $targetId));
        }

        if ($variationId > 0) {
            update_post_meta($variationId, '_subscription_period', $period);
            update_post_meta($variationId, '_subscription_interval', $interval);
            if ($length > 0) {
                update_post_meta($variationId, '_subscription_length', $length);
            }
            update_post_meta($variationId, '_subscription_period_interval', $interval . ' ' . $period);
            clean_post_cache($variationId);
        } else {
            wp_set_object_terms($targetId, 'subscription', 'product_type', false);
            update_post_meta($targetId, '_subscription_period', $period);
            update_post_meta($targetId, '_subscription_interval', $interval);
            if ($length > 0) update_post_meta($targetId, '_subscription_length', $length);
            update_post_meta($targetId, '_subscription_period_interval', $interval . ' ' . $period);
            clean_post_cache($targetId);
        }

        $reloaded = wc_get_product($checkId);
        if (!$reloaded || !WC_Subscriptions_Product::is_subscription($checkId)) {
            throw new RuntimeException('PRO product could not be converted into a valid WooCommerce subscription product.');
        }
    }

    private function populate_customer_details(WC_Order $order, array $row) {
        $payload = array();
        if (!empty($row['payload_json'])) {
            $decoded = json_decode($row['payload_json'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        $billing = isset($payload['billing']) && is_array($payload['billing']) ? $payload['billing'] : array();
        $user = get_user_by('id', (int) $row['wp_user_id']);

        $map = array(
            'first_name' => $billing['first_name'] ?? ($user ? get_user_meta($user->ID, 'first_name', true) : ''),
            'last_name' => $billing['last_name'] ?? ($user ? get_user_meta($user->ID, 'last_name', true) : ''),
            'company' => $billing['company'] ?? '',
            'address_1' => $billing['address_1'] ?? '',
            'address_2' => $billing['address_2'] ?? '',
            'city' => $billing['city'] ?? '',
            'state' => $billing['state'] ?? '',
            'postcode' => $billing['postcode'] ?? '',
            'country' => $billing['country'] ?? '',
            'email' => $billing['email'] ?? ($user ? $user->user_email : ''),
            'phone' => $billing['phone'] ?? '',
        );
        foreach ($map as $field => $value) {
            if ($value === '') continue;
            $setter = 'set_billing_' . $field;
            if (method_exists($order, $setter)) {
                $order->{$setter}($value);
            }
        }
    }

    private function set_order_meta(WC_Order $order, array $row, $productId, $variationId, $sourceTotal, $targetTotal, $sourceCurrency, $targetCurrency) {
        $meta = array(
            '_buzzjuice_origin' => 'streams',
            '_bzj_pgb_version' => BZJ_PGB_Config::VERSION,
            '_bzj_pgb_request_id' => $row['request_id'],
            '_bzj_wow_user_id' => (int) $row['wo_user_id'],
            '_bzj_wp_user_id' => (int) $row['wp_user_id'],
            '_bzj_transaction_kind' => (string) $row['transaction_kind'],
            '_bzj_streams_currency' => $sourceCurrency,
            '_bzj_streams_amount' => wc_format_decimal($sourceTotal, 8),
            '_bzj_woo_currency' => $targetCurrency,
            '_bzj_woo_amount' => wc_format_decimal($targetTotal, 8),
            '_bzj_streams_product_id' => (int) $productId,
            '_bzj_streams_variation_id' => (int) $variationId,
            'wow_post_id' => !empty($row['wow_post_id']) ? (int) $row['wow_post_id'] : '',
            'wow_user_id' => (int) $row['wo_user_id'],
            'userid' => (int) $row['wo_user_id'],
            'qdw_order_id' => !empty($row['qdw_order_id']) ? (string) $row['qdw_order_id'] : '',
        );
        foreach ($meta as $key => $value) {
            if ($value === '' || $value === null) continue;
            $order->update_meta_data($key, $value);
        }
    }
}
