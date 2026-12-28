<?php
if (!defined('ABSPATH')) {
    exit;
}

final class BZJ_PGB_Bootstrap {
    private static $instance;
    private $logger;
    private $database;
    private $currency;
    private $order;
    private $streams;
    private $fulfillment;

    public static function instance() {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->logger = new BZJ_PGB_Logger('class-pgb-bootstrap');
        $this->database = new BZJ_PGB_Database(new BZJ_PGB_Logger('class-pgb-database'));
        $this->currency = new BZJ_PGB_Currency(new BZJ_PGB_Logger('class-pgb-currency'));
        $this->order = new BZJ_PGB_Order(new BZJ_PGB_Logger('class-pgb-order'), $this->currency, $this->database);
        $this->streams = new BZJ_PGB_Streams(new BZJ_PGB_Logger('class-pgb-streams'), $this->database);
        $this->fulfillment = new BZJ_PGB_Fulfillment(new BZJ_PGB_Logger('class-pgb-fulfillment'), $this->database, $this->streams, $this->order);
    }

    public function init() {
        if (!class_exists('WooCommerce')) {
            $this->logger->log('woocommerce_not_loaded', array(), true);
            return;
        }
        try {
            $this->database->ensure_integrity();
            $this->scan_components();
            $this->load_components();
            $this->register_hooks();
            $this->logger->log('bootstrap_ready', array('version' => BZJ_PGB_Config::VERSION));
        } catch (Throwable $e) {
            $this->logger->log('bootstrap_failed', array('error' => $e->getMessage()), true);
        }
    }

    private function register_hooks() {
        add_action('template_redirect', array($this, 'handle_handoff'), 1);
        add_action('woocommerce_payment_complete', array($this, 'payment_complete'), 999, 1);
        add_action('woocommerce_order_status_processing', array($this, 'order_status_retry'), 999, 1);
        add_action('woocommerce_order_status_completed', array($this, 'order_status_retry'), 999, 1);
        add_action('woocommerce_subscription_status_active', array($this, 'subscription_active_retry'), 999, 1);
        add_action('woocommerce_thankyou', array($this, 'thankyou_retry_guard'), 999, 1);
        add_action('bzj_pgb_retry_order', array($this, 'cron_retry'), 10, 1);
        add_action('admin_menu', array($this, 'register_admin_menu'), 999);
        add_action('admin_init', array($this, 'register_settings'));
        add_action('wp_ajax_bzj_pgb_retry_order', array($this, 'ajax_retry_order'));
        add_action('wp_ajax_bzj_pgb_check_schema', array($this, 'ajax_check_schema'));
    }

    public function handle_handoff() {
        if (!isset($_GET['bzj_pgb']) || $_GET['bzj_pgb'] !== 'checkout') {
            return;
        }
        nocache_headers();
        if (!BZJ_PGB_Config::get('enabled', true)) {
            wp_die(esc_html__('Buzzjuice payments are temporarily unavailable.', 'buzzjuice'), 503);
        }
        $requestId = isset($_GET['request_id']) ? sanitize_text_field(wp_unslash($_GET['request_id'])) : '';
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
        $signature = isset($_GET['sig']) ? sanitize_text_field(wp_unslash($_GET['sig'])) : '';

        if ($requestId === '' || $token === '' || $signature === '') {
            wp_die(esc_html__('Invalid payment handoff.', 'buzzjuice'), 400);
        }
        $secret = BZJ_PGB_Config::handoff_secret();
        if ($secret === '') {
            $this->logger->log('handoff_secret_missing', array('request_id' => $requestId), true);
            wp_die(esc_html__('Payment handoff is not configured.', 'buzzjuice'), 503);
        }
        $expected = bzj_pgb_sign_handoff($requestId, $token, $secret);
        if (!hash_equals($expected, $signature)) {
            $this->logger->log('handoff_signature_invalid', array('request_id' => $requestId), true);
            wp_die(esc_html__('Invalid payment handoff signature.', 'buzzjuice'), 403);
        }
        if (!is_user_logged_in()) {
            $loginUrl = wp_login_url(add_query_arg(array('bzj_pgb'=>'checkout','request_id'=>$requestId,'token'=>$token,'sig'=>$signature), home_url('/')));
            wp_safe_redirect($loginUrl);
            exit;
        }

        try {
            $this->database->ensure_integrity();
            $row = $this->database->get_by_request($requestId);
            if (!$row) {
                wp_die(esc_html__('The payment request could not be found.', 'buzzjuice'), 404);
            }
            if (!hash_equals((string)$row['token_hash'], bzj_pgb_hash_token($token))) {
                wp_die(esc_html__('Invalid payment handoff token.', 'buzzjuice'), 403);
            }
            if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
                $this->database->update_intent($requestId, array('status'=>'expired','fulfillment_status'=>'failed','last_error'=>'Payment handoff expired','updated_at'=>gmdate('Y-m-d H:i:s')));
                wp_die(esc_html__('This payment request has expired. Please start the payment again.', 'buzzjuice'), 410);
            }
            if ((int)$row['wp_user_id'] !== (int)get_current_user_id()) {
                $this->logger->log('handoff_user_mismatch', array('request_id'=>$requestId,'expected_wp_user_id'=>(int)$row['wp_user_id'],'actual_wp_user_id'=>(int)get_current_user_id()), true);
                wp_die(esc_html__('This payment request belongs to another account.', 'buzzjuice'), 403);
            }

            $result = $this->order->get_or_create($row);
            $this->logger->log('handoff_checkout_redirect', array('request_id'=>$requestId,'woo_order_id'=>$result['order']->get_id(),'created'=>$result['created']));
            wp_safe_redirect($result['checkout_url']);
            exit;
        } catch (Throwable $e) {
            $this->logger->log('handoff_failed', array('request_id'=>$requestId,'error'=>$e->getMessage()), true);
            wp_die(esc_html__('Unable to prepare the WooCommerce checkout. Please try again.', 'buzzjuice'), 500);
        }
    }

    public function fulfill_order($orderId, $source = 'bootstrap_proxy') {
        return $this->fulfillment->process_order((int)$orderId, $source);
    }

    public function payment_complete($orderId) {
        $this->fulfillment->process_order($orderId, 'woocommerce_payment_complete');
    }

    public function order_status_retry($orderId) {
        $this->fulfillment->process_order($orderId, 'woocommerce_status');
    }

    public function subscription_active_retry($subscriptionId) {
        $subscription = wcs_get_subscription($subscriptionId);
        if ($subscription instanceof WC_Subscription) {
            $this->fulfillment->process_subscription($subscription);
        }
    }

    public function thankyou_retry_guard($orderId) {
        $order = wc_get_order($orderId);
        if (!$order || (string)$order->get_meta('_buzzjuice_origin', true) !== 'streams') {
            return;
        }
        if ($order->is_paid() && empty($order->get_meta('_bzj_pgb_fulfillment_completed_at', true))) {
            $this->logger->log('thankyou_detected_unfulfilled_order', array('woo_order_id'=>$orderId));
            $this->fulfillment->process_order($orderId, 'woocommerce_thankyou_retry_guard');
        }
    }

    public function cron_retry($orderId) {
        $this->fulfillment->retry_scheduled((int)$orderId);
    }

    private function scan_components() {
        $files = array_merge(
            glob(trailingslashit(BZJ_PGB_PATH) . 'addons/pgb-addons-*.php') ?: array(),
            glob(trailingslashit(BZJ_PGB_PATH) . 'int/pgb-int-*.php') ?: array(),
            glob(trailingslashit(BZJ_PGB_PATH) . 'integrations/pgb-int-*.php') ?: array()
        );
        sort($files);
        $parts = array();
        foreach ($files as $file) {
            if (!is_file($file)) continue;
            $parts[] = basename($file) . ':' . sha1_file($file);
        }
        $fingerprint = sha1(implode('|', $parts));
        $previous = (string) BZJ_PGB_Config::get('component_fingerprint', '');
        if ($previous === '' || !hash_equals($previous, $fingerprint)) {
            $this->database->ensure_integrity(true);
            BZJ_PGB_Config::set('component_fingerprint', $fingerprint);
            $this->logger->log('component_fingerprint_changed', array('component_count'=>count($files)));
            do_action('bzj_pgb_component_scan_changed', $files, $fingerprint, $previous);
        }
    }

    private function load_components() {
        $files = array_merge(
            glob(trailingslashit(BZJ_PGB_PATH) . 'addons/pgb-addons-*.php') ?: array(),
            glob(trailingslashit(BZJ_PGB_PATH) . 'int/pgb-int-*.php') ?: array(),
            glob(trailingslashit(BZJ_PGB_PATH) . 'integrations/pgb-int-*.php') ?: array()
        );
        sort($files);
        foreach ($files as $file) {
            if (is_file($file)) {
                require_once $file;
            }
        }
    }

    public function register_admin_menu() {
        $parentSlug = 'buzzjuice';
        $parentExists = false;
        global $menu;
        if (is_array($menu)) {
            foreach ($menu as $entry) {
                $slug = isset($entry[2]) ? (string)$entry[2] : '';
                $label = isset($entry[0]) ? wp_strip_all_tags((string)$entry[0]) : '';
                if ($slug === 'buzzjuice' || stripos($label, 'Buzzjuice') !== false) {
                    $parentSlug = $slug !== '' ? $slug : 'buzzjuice';
                    $parentExists = true;
                    break;
                }
            }
        }
        if (!$parentExists) {
            add_menu_page('Buzzjuice', 'Buzzjuice', 'manage_options', $parentSlug, array($this,'render_admin_fallback'), 'dashicons-networking', 58);
        }
        add_submenu_page($parentSlug, 'Payment Gateways', 'Payment Gateways', 'manage_options', 'bzj-payment-gateways', array($this,'render_admin_page'));
    }

    public function register_settings() {
        $keys = array('enabled','debug_logging','handoff_ttl','currency_conversion','subscriptions','affiliate_wp','jewel_affiliate','jewel_rebate_rate','auto_repair_subscription_products','sync_wp_role','retry_max_attempts');
        foreach ($keys as $key) {
            register_setting('bzj_pgb_settings', BZJ_PGB_Config::OPTION_PREFIX . $key, array($this,'sanitize_setting'));
        }
    }

    public function sanitize_setting($value) {
        return is_array($value) ? array_map('sanitize_text_field', $value) : (is_numeric($value) ? $value : sanitize_text_field((string)$value));
    }

    public function render_admin_fallback() {
        echo '<div class="wrap"><h1>Buzzjuice</h1><p>Payment Gateway Bridge is installed.</p></div>';
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) return;
        $this->database->ensure_integrity();
        $health = $this->diagnostics();
        ?>
        <div class="wrap">
            <h1>Buzzjuice &rsaquo; Payment Gateways</h1>
            <p>Buzzjuice Payment Gateway Bridge <strong>v<?php echo esc_html(BZJ_PGB_Config::VERSION); ?></strong>.</p>
            <form method="post" action="options.php">
                <?php settings_fields('bzj_pgb_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Enable bridge</th><td><label><input type="hidden" name="bzj_pgb_enabled" value="0"><input type="checkbox" name="bzj_pgb_enabled" value="1" <?php checked(BZJ_PGB_Config::get('enabled', true), true); ?>> Enabled</label></td></tr>
                    <tr><th scope="row">Debug logging</th><td><label><input type="hidden" name="bzj_pgb_debug_logging" value="0"><input type="checkbox" name="bzj_pgb_debug_logging" value="1" <?php checked(BZJ_PGB_Config::get('debug_logging', false), true); ?>> Enabled</label></td></tr>
                    <tr><th scope="row">Handoff TTL</th><td><input type="number" min="60" max="7200" name="bzj_pgb_handoff_ttl" value="<?php echo esc_attr(BZJ_PGB_Config::get('handoff_ttl',900)); ?>"> seconds</td></tr>
                    <tr><th scope="row">WOOCS conversion</th><td><label><input type="hidden" name="bzj_pgb_currency_conversion" value="0"><input type="checkbox" name="bzj_pgb_currency_conversion" value="1" <?php checked(BZJ_PGB_Config::get('currency_conversion', true), true); ?>> Convert Streams currency into current WooCommerce currency</label></td></tr>
                    <tr><th scope="row">Subscriptions</th><td><label><input type="hidden" name="bzj_pgb_subscriptions" value="0"><input type="checkbox" name="bzj_pgb_subscriptions" value="1" <?php checked(BZJ_PGB_Config::get('subscriptions', true), true); ?>> Enable WooCommerce Subscriptions handling</label></td></tr>
                    <tr><th scope="row">AffiliateWP</th><td><label><input type="hidden" name="bzj_pgb_affiliate_wp" value="0"><input type="checkbox" name="bzj_pgb_affiliate_wp" value="1" <?php checked(BZJ_PGB_Config::get('affiliate_wp', true), true); ?>> Process AffiliateWP after payment</label></td></tr>
                    <tr><th scope="row">Jewel affiliate</th><td><label><input type="hidden" name="bzj_pgb_jewel_affiliate" value="0"><input type="checkbox" name="bzj_pgb_jewel_affiliate" value="1" <?php checked(BZJ_PGB_Config::get('jewel_affiliate', false), true); ?>> Enable Jewel integration adapter</label></td></tr>
                    <tr><th scope="row">Jewel rebate rate</th><td><input type="number" min="0" max="100" step="0.0001" name="bzj_pgb_jewel_rebate_rate" value="<?php echo esc_attr(BZJ_PGB_Config::get('jewel_rebate_rate',0)); ?>"> %</td></tr>
                    <tr><th scope="row">Auto-repair subscription products</th><td><label><input type="hidden" name="bzj_pgb_auto_repair_subscription_products" value="0"><input type="checkbox" name="bzj_pgb_auto_repair_subscription_products" value="1" <?php checked(BZJ_PGB_Config::get('auto_repair_subscription_products', true), true); ?>> Convert legacy variable products when valid subscription metadata exists</label></td></tr>
                    <tr><th scope="row">Sync WordPress role</th><td><label><input type="hidden" name="bzj_pgb_sync_wp_role" value="0"><input type="checkbox" name="bzj_pgb_sync_wp_role" value="1" <?php checked(BZJ_PGB_Config::get('sync_wp_role', false), true); ?>> Apply configured Buzzjuice membership role for PRO purchases</label></td></tr>
                    <tr><th scope="row">Retry attempts</th><td><input type="number" min="1" max="25" name="bzj_pgb_retry_max_attempts" value="<?php echo esc_attr(BZJ_PGB_Config::get('retry_max_attempts',10)); ?>"></td></tr>
                </table>
                <?php submit_button('Save Payment Gateway Settings'); ?>
            </form>

            <h2>Diagnostics</h2>
            <table class="widefat striped" style="max-width:900px"><tbody>
            <?php foreach ($health as $label => $value): ?><tr><td style="width:280px"><strong><?php echo esc_html($label); ?></strong></td><td><?php echo esc_html($value); ?></td></tr><?php endforeach; ?>
            </tbody></table>
            <p style="margin-top:16px"><button class="button" id="bzj-pgb-check-schema">Recheck bridge database</button></p>
            <script>
            (function(){var b=document.getElementById('bzj-pgb-check-schema');if(!b)return;b.addEventListener('click',function(){b.disabled=true;fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'action=bzj_pgb_check_schema&_ajax_nonce=<?php echo esc_js(wp_create_nonce('bzj_pgb_check_schema')); ?>'}).then(function(r){return r.json()}).then(function(x){alert(x.data&&x.data.message?x.data.message:'Done');location.reload();}).catch(function(){alert('Schema check failed.');}).finally(function(){b.disabled=false;});});})();
            </script>
        </div>
        <?php
    }

    private function diagnostics() {
        $woo = class_exists('WooCommerce') ? WC()->version : 'Not loaded';
        $wcs = function_exists('wcs_get_subscriptions_for_order') ? 'Available' : 'Not available';
        $affiliate = function_exists('affwp_add_referral') ? 'Available' : 'Not available';
        global $WOOCS;
        $woocs = is_object($WOOCS) ? 'Loaded' : 'Not loaded';
        $db = 'Connected';
        try { $this->database->connection()->ping(); } catch (Throwable $e) { $db = 'Error: ' . $e->getMessage(); }
        return array(
            'Bridge status' => BZJ_PGB_Config::get('enabled', true) ? 'Enabled' : 'Disabled',
            'WooCommerce' => $woo,
            'WooCommerce Subscriptions' => $wcs,
            'AffiliateWP' => $affiliate,
            'WOOCS' => $woocs,
            'Streams DB' => $db,
            'Bridge table' => $this->database->table_name(),
            'Handoff secret' => BZJ_PGB_Config::handoff_secret() !== '' ? 'Configured in environment' : 'MISSING',
            'Debug logging' => BZJ_PGB_Config::get('debug_logging', false) ? 'Enabled' : 'Disabled',
        );
    }

    public function ajax_retry_order() {
        check_ajax_referer('bzj_pgb_retry_order');
        if (!current_user_can('manage_woocommerce')) wp_send_json_error(array('message'=>'Permission denied.'),403);
        $orderId = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $ok = $this->fulfillment->process_order($orderId, 'admin_retry');
        wp_send_json_success(array('processed'=>(bool)$ok));
    }

    public function ajax_check_schema() {
        check_ajax_referer('bzj_pgb_check_schema');
        if (!current_user_can('manage_options')) wp_send_json_error(array('message'=>'Permission denied.'),403);
        try {
            $this->database->ensure_integrity(true);
            wp_send_json_success(array('message'=>'Buzzjuice payment bridge database integrity check completed successfully.'));
        } catch (Throwable $e) {
            $this->logger->log('ajax_schema_check_failed', array('error'=>$e->getMessage()), true);
            wp_send_json_error(array('message'=>$e->getMessage()),500);
        }
    }
}
