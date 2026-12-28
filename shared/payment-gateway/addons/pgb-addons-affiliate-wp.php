<?php
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('BZJ_PGB_Affiliate_WP_Addon')) {
final class BZJ_PGB_Affiliate_WP_Addon {
    private static $logger;

    public static function boot() {
        self::$logger = new BZJ_PGB_Logger('pgb-addons-affiliate-wp');
        add_action('bzj_pgb_fulfill_order', array(__CLASS__, 'process'), 20, 4);
    }

    public static function process($orderId, WC_Order $order, array $row, $subscriptionId = 0) {
        if (!BZJ_PGB_Config::get('affiliate_wp', true)) {
            return;
        }
        if (!function_exists('affiliate_wp')) {
            self::$logger->log('affiliatewp_not_loaded', array('woo_order_id'=>$orderId));
            return;
        }
        if ((string)$order->get_meta('_bzj_affiliate_fulfilled', true) === 'yes') {
            return;
        }

        $affiliateId = self::resolve_affiliate((int)$row['wp_user_id'], (string)$order->get_billing_email());
        if ($affiliateId <= 0) {
            $order->update_meta_data('_bzj_affiliate_fulfilled', 'no_affiliate');
            $order->save();
            self::$logger->log('no_affiliate_found', array('woo_order_id'=>$orderId,'wp_user_id'=>(int)$row['wp_user_id']));
            return;
        }

        $customerId = self::resolve_customer((int)$row['wp_user_id'], (string)$order->get_billing_email());
        if ($customerId <= 0) {
            throw new RuntimeException('AffiliateWP customer could not be resolved.');
        }
        self::ensure_lifetime_customer($customerId, $affiliateId, (int)$row['wp_user_id'], (string)$order->get_billing_email());

        $referral = self::get_existing_referral($affiliateId, (string)$orderId);
        if ($referral) {
            $order->update_meta_data('_bzj_affiliate_referral_id', (int)$referral->referral_id);
            $order->update_meta_data('_bzj_affiliate_fulfilled', 'yes');
            $order->save();
            self::$logger->log('affiliate_referral_already_exists', array('woo_order_id'=>$orderId,'affiliate_id'=>$affiliateId,'referral_id'=>(int)$referral->referral_id));
            return;
        }

        $commission = self::calculate_commission($affiliateId, $order);
        if ($commission <= 0) {
            $order->update_meta_data('_bzj_affiliate_fulfilled', 'no_commission');
            $order->save();
            self::$logger->log('affiliate_commission_zero', array('woo_order_id'=>$orderId,'affiliate_id'=>$affiliateId));
            return;
        }

        $status = 'unpaid';
        $reference = (string)$orderId;
        $description = 'Buzzjuice WooCommerce order #' . $orderId;
        $context = 'woocommerce';
        $args = array(
            'affiliate_id' => $affiliateId,
            'customer_id' => $customerId,
            'amount' => affwp_format_amount($commission),
            'description' => $description,
            'reference' => $reference,
            'context' => $context,
            'status' => $status,
            'campaign' => '',
            'visit_id' => 0,
            'products' => wp_json_encode(self::line_items_for_log($order)),
        );

        $before = self::affiliate_unpaid_earnings($affiliateId);
        $referralId = function_exists('affwp_add_referral') ? affwp_add_referral($args) : 0;
        if (!$referralId) {
            throw new RuntimeException('AffiliateWP referral creation failed.');
        }
        $after = self::affiliate_unpaid_earnings($affiliateId);
        if ($after < ($before + $commission - 0.0001) && function_exists('affwp_increase_affiliate_unpaid_earnings')) {
            // Strict compatibility fallback retained from the working bridge:
            // only use it when AffiliateWP did not actually account for the referral.
            affwp_increase_affiliate_unpaid_earnings($affiliateId, $commission);
            self::$logger->log('affiliate_unpaid_fallback_applied', array('woo_order_id'=>$orderId,'affiliate_id'=>$affiliateId,'commission'=>$commission));
        }

        $order->update_meta_data('_bzj_affiliate_referral_id', (int)$referralId);
        $order->update_meta_data('_bzj_affiliate_id', (int)$affiliateId);
        $order->update_meta_data('_bzj_affiliate_customer_id', (int)$customerId);
        $order->update_meta_data('_bzj_affiliate_commission', wc_format_decimal($commission, 8));
        $order->update_meta_data('_bzj_affiliate_fulfilled', 'yes');
        $order->save();
        self::$logger->log('affiliate_referral_created', array('woo_order_id'=>$orderId,'affiliate_id'=>$affiliateId,'customer_id'=>$customerId,'referral_id'=>(int)$referralId,'commission'=>$commission,'subscription_id'=>(int)$subscriptionId));
    }

    private static function resolve_customer($wpUserId, $email) {
        global $wpdb;
        $table = $wpdb->prefix . 'affiliate_wp_customers';
        $id = (int)$wpdb->get_var($wpdb->prepare("SELECT customer_id FROM {$table} WHERE user_id=%d ORDER BY customer_id ASC LIMIT 1", $wpUserId));
        if ($id > 0) return $id;
        if ($email !== '') {
            $id = (int)$wpdb->get_var($wpdb->prepare("SELECT customer_id FROM {$table} WHERE email=%s ORDER BY customer_id ASC LIMIT 1", $email));
            if ($id > 0) return $id;
        }
        if (function_exists('affwp_add_customer')) {
            $created = affwp_add_customer(array('user_id'=>$wpUserId,'email'=>$email));
            if (!is_wp_error($created)) {
                $id = (int)$created;
                if ($id > 0) return $id;
            }
        }
        return 0;
    }

    private static function resolve_affiliate($wpUserId, $email) {
        global $wpdb;
        $customerId = self::resolve_customer($wpUserId, $email);
        if ($customerId <= 0) return 0;

        $lifetime = $wpdb->prefix . 'affiliate_wp_lifetime_customers';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $lifetime));
        if ($exists === $lifetime) {
            $affiliate = (int)$wpdb->get_var($wpdb->prepare("SELECT affiliate_id FROM {$lifetime} WHERE customer_id=%d ORDER BY lifetime_customer_id ASC LIMIT 1", $customerId));
            if ($affiliate > 0) return $affiliate;
        }

        $meta = $wpdb->prefix . 'affiliate_wp_customermeta';
        $metaExists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $meta));
        if ($metaExists === $meta) {
            foreach (array('affiliate_id','referring_affiliate_id') as $key) {
                $affiliate = (int)$wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$meta} WHERE customer_id=%d AND meta_key=%s ORDER BY meta_id DESC LIMIT 1", $customerId, $key));
                if ($affiliate > 0) return $affiliate;
            }
        }

        if (function_exists('affwp_get_affiliate_id')) {
            $candidate = (int)affwp_get_affiliate_id($email);
            if ($candidate > 0) return $candidate;
        }
        return 0;
    }

    private static function ensure_lifetime_customer($customerId, $affiliateId, $wpUserId, $email) {
        global $wpdb;
        $table = $wpdb->prefix . 'affiliate_wp_lifetime_customers';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if ($exists !== $table) return;

        $columns = array();
        $result = $wpdb->get_results("SHOW COLUMNS FROM {$table}", ARRAY_A);
        foreach ((array)$result as $column) $columns[$column['Field']] = true;
        if (!isset($columns['customer_id'], $columns['affiliate_id'])) return;
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (customer_id, affiliate_id) VALUES (%d,%d)", $customerId, $affiliateId));
    }

    private static function calculate_commission($affiliateId, WC_Order $order) {
        $commission = 0.0;
        foreach ($order->get_items('line_item') as $item) {
            if (!($item instanceof WC_Order_Item_Product)) continue;
            $lineTotal = (float)$item->get_total();
            $product = $item->get_product();
            if (!$product) continue;
            $override = self::product_rate_override($product->get_id());
            if ($override !== null) {
                $commission += self::apply_rate($lineTotal, $override['rate'], $override['type'], (float)$item->get_quantity());
            } else {
                $rate = function_exists('affwp_get_affiliate_rate') ? (float)affwp_get_affiliate_rate($affiliateId) : (float)self::default_rate();
                $type = function_exists('affwp_get_affiliate_rate_type') ? (string)affwp_get_affiliate_rate_type($affiliateId) : (string)self::default_rate_type();
                $commission += self::apply_rate($lineTotal, $rate, $type, (float)$item->get_quantity());
            }
        }
        return round(max(0, $commission), 4);
    }

    private static function product_rate_override($productId) {
        foreach (array('_affiliate_rate','affiliate_rate','_commission_rate') as $key) {
            $value = get_post_meta($productId, $key, true);
            if ($value !== '' && is_numeric($value)) {
                $type = '';
                foreach (array('_affiliate_rate_type','affiliate_rate_type','_commission_rate_type') as $typeKey) {
                    $type = (string)get_post_meta($productId, $typeKey, true);
                    if ($type !== '') break;
                }
                return array('rate'=>(float)$value,'type'=>$type !== '' ? $type : 'percentage');
            }
        }
        return null;
    }

    private static function default_rate() {
        $settings = get_option('affwp_settings', array());
        return isset($settings['rate']) && is_numeric($settings['rate']) ? (float)$settings['rate'] : 0;
    }

    private static function default_rate_type() {
        $settings = get_option('affwp_settings', array());
        return isset($settings['rate_type']) ? (string)$settings['rate_type'] : 'percentage';
    }

    private static function apply_rate($lineTotal, $rate, $type, $quantity) {
        if ($lineTotal <= 0 || $rate <= 0) return 0;
        $type = strtolower(trim($type));
        if (in_array($type, array('flat','flat_per_product','flat_per_order'), true)) {
            if ($type === 'flat_per_order') return $rate;
            return $rate * max(1, $quantity);
        }
        return $lineTotal * ($rate / 100);
    }

    private static function affiliate_unpaid_earnings($affiliateId) {
        if (function_exists('affwp_get_affiliate_unpaid_earnings')) {
            return (float)affwp_get_affiliate_unpaid_earnings($affiliateId);
        }
        global $wpdb;
        $table = $wpdb->prefix . 'affiliate_wp_affiliates';
        return (float)$wpdb->get_var($wpdb->prepare("SELECT unpaid_earnings FROM {$table} WHERE affiliate_id=%d LIMIT 1", $affiliateId));
    }

    private static function get_existing_referral($affiliateId, $reference) {
        global $wpdb;
        $table = $wpdb->prefix . 'affiliate_wp_referrals';
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE affiliate_id=%d AND reference=%s AND context='woocommerce' ORDER BY referral_id ASC LIMIT 1", $affiliateId, $reference));
        return $row ?: null;
    }

    private static function line_items_for_log(WC_Order $order) {
        $items=array();
        foreach($order->get_items('line_item') as $item){
            $product=$item->get_product();
            $items[]=array('product_id'=>$product?(int)$product->get_id():0,'quantity'=>(int)$item->get_quantity(),'total'=>(float)$item->get_total());
        }
        return $items;
    }
}

BZJ_PGB_Affiliate_WP_Addon::boot();
}
