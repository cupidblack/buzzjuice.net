<?php
/**
 * Plugin Name: Buzzjuice WooCommerce Coupon Child Codes
 * Description: IAPD-backed child coupon codes, campaign batches, redemption tracking, CSV export and content gates.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Author: Buzzjuice / Koware
 *
 * Install as: wp-content/mu-plugins/bzj-wc_coupons-child_codes.php
 *
 * Core only: no MyCred or RafflePress code or dependency is included.
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'BZJ_WC_CC_LOADED' ) ) {
	return;
}
define( 'BZJ_WC_CC_LOADED', true );

final class BZJ_WC_Coupon_Child_Codes {
	const VERSION       = '1.0.0';
	const SCHEMA        = '1.0.0';
	const SCHEMA_OPTION = 'bzj_wc_cc_schema';
	const NONCE_ACTION  = 'bzj_wc_cc_admin';
	const CHARSET       = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const MAX_BATCH     = 100000;
	const CHUNK_SIZE    = 250;
	const HOLD_MINUTES  = 60;
	const COOKIE_PREFIX = 'bzj_cc_gate_';

	private static $db = null;
	private static $db_error = '';
	private static $cache = array();
	private static $errors = array();
	private static $addon_files_loaded = false;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_install_schema' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_filter( 'woocommerce_coupon_data_tabs', array( __CLASS__, 'coupon_data_tabs' ) );
		add_action( 'woocommerce_coupon_data_panels', array( __CLASS__, 'coupon_data_panels' ), 20, 2 );
		add_action( 'woocommerce_coupon_options_save', array( __CLASS__, 'save_coupon' ), 20, 2 );
		add_action( 'wp_ajax_bzj_wc_cc_generate', array( __CLASS__, 'ajax_generate' ) );
		add_action( 'admin_post_bzj_wc_cc_export', array( __CLASS__, 'export_csv' ) );
		add_action( 'admin_post_bzj_wc_cc_disable', array( __CLASS__, 'disable_codes' ) );
		add_action( 'admin_post_bzj_wc_cc_disable_one', array( __CLASS__, 'disable_one_code' ) );

		// Resolve generated child codes as virtual coupons; parent coupon remains the rule source.
		add_filter( 'woocommerce_get_shop_coupon_data', array( __CLASS__, 'virtual_coupon_data' ), 20, 3 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'validate_coupon' ), 100, 3 );
		add_filter( 'woocommerce_coupon_error', array( __CLASS__, 'coupon_error' ), 100, 3 );

		// Reserve codes when an order is created, then commit/release through the order lifecycle.
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'checkout_order_processed' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'store_api_order_processed' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'commit_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'commit_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'commit_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( __CLASS__, 'extend_order_holds' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'release_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'release_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'refund_order' ), 20, 1 );
		add_action( 'init', array( __CLASS__, 'schedule_cleanup' ) );
		add_action( 'bzj_wc_cc_cleanup_holds', array( __CLASS__, 'cleanup_expired_holds' ) );

		// Optional core content gate. Integrations are deliberately excluded from this file.
		add_shortcode( 'bzj_child_code_gate', array( __CLASS__, 'gate_shortcode' ) );
		add_action( 'admin_post_bzj_wc_cc_unlock', array( __CLASS__, 'handle_gate_unlock' ) );
		add_action( 'admin_post_nopriv_bzj_wc_cc_unlock', array( __CLASS__, 'handle_gate_unlock' ) );
		add_filter( 'the_content', array( __CLASS__, 'filter_gated_content' ), 99 );

		self::load_addons();
	}

	/* ---------------------------------------------------------------------
	 * Database connection and schema
	 * ------------------------------------------------------------------ */

	private static function db() {
		if ( null !== self::$db ) {
			return self::$db ? self::$db : null;
		}
		self::$db = false;
		try {
			if ( ! function_exists( 'get_iapd_db_conn' ) ) {
				$helper = defined( 'BZJ_WC_CC_DB_HELPER' ) ? BZJ_WC_CC_DB_HELPER : ABSPATH . 'shared/db_helpers.php';
				if ( ! is_readable( $helper ) ) {
					throw new RuntimeException( 'Cannot read shared/db_helpers.php at ' . $helper );
				}
				// db_helpers.php loads .env from dirname(__DIR__, 3); prevent its fail-fast exit.
				$env_file = dirname( dirname( $helper ), 3 ) . '/.env';
				if ( ! defined( 'DB_HELPERS_ENV_LOADED' ) && ! is_readable( $env_file ) ) {
					throw new RuntimeException( 'The .env file required by shared/db_helpers.php is not readable.' );
				}
				require_once $helper;
			}
			if ( ! function_exists( 'get_iapd_db_conn' ) ) {
				throw new RuntimeException( 'get_iapd_db_conn() is unavailable.' );
			}
			$conn = get_iapd_db_conn();
			if ( ! ( $conn instanceof mysqli ) || $conn->connect_errno ) {
				throw new RuntimeException( 'The IAPD database connection failed.' );
			}
			$res = $conn->query( 'SELECT DATABASE()' );
			$row = $res ? $res->fetch_row() : null;
			$db_name = $row ? (string) $row[0] : '';
			$expected = defined( 'BZJ_WC_CC_DB_NAME' ) ? BZJ_WC_CC_DB_NAME : 'koware_iapd';
			if ( $db_name !== $expected ) {
				throw new RuntimeException( 'IAPD connection selected ' . $db_name . '; expected ' . $expected . '.' );
			}
			$conn->set_charset( 'utf8mb4' );
			self::$db = $conn;
		} catch ( Throwable $e ) {
			self::$db_error = $e->getMessage();
			self::log( 'Database connection: ' . $e->getMessage() );
		}
		return self::$db ? self::$db : null;
	}

	private static function query( $sql, array $params = array() ) {
		$db = self::db();
		if ( ! $db ) {
			throw new RuntimeException( 'IAPD database unavailable.' );
		}
		$stmt = $db->prepare( $sql );
		if ( ! $stmt ) {
			throw new RuntimeException( 'SQL prepare failed: ' . $db->error );
		}
		if ( $params ) {
			$types = '';
			$bind = array();
			foreach ( $params as $i => $value ) {
				$types .= is_int( $value ) ? 'i' : ( is_float( $value ) ? 'd' : 's' );
				$bind[ $i ] = $params[ $i ];
			}
			$refs = array( $types );
			foreach ( $bind as $i => &$value ) {
				$refs[] = &$value;
			}
			call_user_func_array( array( $stmt, 'bind_param' ), $refs );
		}
		if ( ! $stmt->execute() ) {
			$error = $stmt->error;
			$stmt->close();
			throw new RuntimeException( 'SQL execute failed: ' . $error );
		}
		return $stmt;
	}

	private static function row( $sql, array $params = array() ) {
		$stmt = self::query( $sql, $params );
		$result = $stmt->get_result();
		$row = $result ? $result->fetch_assoc() : null;
		$stmt->close();
		return $row ? $row : null;
	}

	private static function rows( $sql, array $params = array() ) {
		$stmt = self::query( $sql, $params );
		$result = $stmt->get_result();
		$out = array();
		if ( $result ) {
			while ( $row = $result->fetch_assoc() ) {
				$out[] = $row;
			}
		}
		$stmt->close();
		return $out;
	}

	public static function maybe_install_schema() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			return;
		}
		$db = self::db();
		if ( ! $db ) {
			return;
		}
		$tables = array();
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_parents (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			wc_coupon_id BIGINT UNSIGNED NOT NULL,
			parent_code VARCHAR(191) NOT NULL,
			normalized_parent_code VARCHAR(191) NOT NULL,
			enabled TINYINT(1) NOT NULL DEFAULT 0,
			code_format VARCHAR(20) NOT NULL DEFAULT 'suffix',
			code_length SMALLINT UNSIGNED NOT NULL DEFAULT 7,
			code_separator VARCHAR(10) NOT NULL DEFAULT '-',
			code_alphabet VARCHAR(128) NOT NULL DEFAULT '" . self::CHARSET . "',
			max_child_uses INT UNSIGNED NOT NULL DEFAULT 1,
			campaign_name VARCHAR(191) NOT NULL DEFAULT '',
			gated_post_ids TEXT NULL,
			gate_message TEXT NULL,
			gate_consume_use TINYINT(1) NOT NULL DEFAULT 0,
			gate_unlock_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
			refund_policy VARCHAR(20) NOT NULL DEFAULT 'keep_consumed',
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY uq_coupon (wc_coupon_id), KEY idx_enabled (enabled)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_batches (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			batch_code VARCHAR(64) NOT NULL,
			parent_id BIGINT UNSIGNED NOT NULL,
			label VARCHAR(191) NOT NULL DEFAULT '',
			distributor VARCHAR(191) NOT NULL DEFAULT '',
			notes TEXT NULL,
			requested_count INT UNSIGNED NOT NULL DEFAULT 0,
			generated_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY uq_batch_code (batch_code), KEY idx_parent (parent_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_codes (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			parent_id BIGINT UNSIGNED NOT NULL,
			batch_id BIGINT UNSIGNED NOT NULL,
			serial_number BIGINT UNSIGNED NOT NULL,
			child_code VARCHAR(191) NOT NULL,
			normalized_code VARCHAR(191) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'available',
			max_uses INT UNSIGNED NOT NULL DEFAULT 1,
			usage_count INT UNSIGNED NOT NULL DEFAULT 0,
			reserved_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			first_used_at DATETIME NULL,
			last_used_at DATETIME NULL,
			PRIMARY KEY (id), UNIQUE KEY uq_code (normalized_code), UNIQUE KEY uq_parent_serial (parent_id, serial_number),
			KEY idx_parent_batch (parent_id, batch_id), KEY idx_status (status)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_redemptions (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			code_id BIGINT UNSIGNED NOT NULL,
			parent_id BIGINT UNSIGNED NOT NULL,
			order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			customer_email VARCHAR(191) NOT NULL DEFAULT '',
			channel VARCHAR(32) NOT NULL DEFAULT 'woocommerce',
			status VARCHAR(20) NOT NULL DEFAULT 'reserved',
			reservation_key CHAR(36) NOT NULL,
			reserved_at DATETIME NOT NULL,
			reservation_expires_at DATETIME NOT NULL,
			completed_at DATETIME NULL,
			released_at DATETIME NULL,
			PRIMARY KEY (id), KEY idx_order_code (order_id, code_id), UNIQUE KEY uq_reservation (reservation_key),
			KEY idx_code_status (code_id, status), KEY idx_expiry (status, reservation_expires_at), KEY idx_parent (parent_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_audit (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			coupon_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			code_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			batch_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action VARCHAR(48) NOT NULL,
			details TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id), KEY idx_coupon_date (coupon_id, created_at), KEY idx_code (code_id), KEY idx_action (action)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		$tables[] = "CREATE TABLE IF NOT EXISTS iapd_wc_cc_gate_grants (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			page_id BIGINT UNSIGNED NOT NULL,
			code_id BIGINT UNSIGNED NOT NULL,
			token_hash CHAR(64) NOT NULL,
			expires_at DATETIME NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY uq_token (token_hash), KEY idx_page_expiry (page_id, expires_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
		foreach ( $tables as $sql ) {
			if ( ! $db->query( $sql ) ) {
				self::log( 'Schema installation failed: ' . $db->error );
				return;
			}
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
	}

	private static function ready() {
		return get_option( self::SCHEMA_OPTION ) === self::SCHEMA && (bool) self::db();
	}

	private static function log( $message ) {
		error_log( '[BZJ WC Child Codes] ' . $message );
	}

	private static function audit( $action, $coupon_id = 0, $code_id = 0, $batch_id = 0, $details = '' ) {
		try { self::query( 'INSERT INTO iapd_wc_cc_audit (coupon_id,code_id,batch_id,user_id,action,details,created_at) VALUES (?,?,?,?,?,?,?)', array( (int) $coupon_id, (int) $code_id, (int) $batch_id, (int) get_current_user_id(), sanitize_key( $action ), (string) $details, gmdate( 'Y-m-d H:i:s' ) ) ); } catch ( Throwable $e ) { self::log( 'Audit insert failed: ' . $e->getMessage() ); }
	}

	public static function admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::ready() ) {
			$message = self::$db_error ? self::$db_error : 'IAPD schema has not been installed yet. Open a WooCommerce coupon editor as an administrator to initialise it.';
			echo '<div class="notice notice-error"><p><strong>Buzzjuice Child Codes:</strong> ' . esc_html( $message ) . '</p></div>';
		}
	}

	/* ---------------------------------------------------------------------
	 * Coupon editor UI and addon tabs
	 * ------------------------------------------------------------------ */

	public static function coupon_data_tabs( $tabs ) {
		$tabs['bzj_child_codes'] = array(
			'label'    => __( 'Child Codes', 'buzzjuice' ),
			'target'   => 'bzj_child_codes_data',
			'class'    => array(),
			'priority' => 85,
		);
		return $tabs;
	}

	public static function coupon_data_panels( $coupon_id, $coupon ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$parent = self::parent_row( $coupon_id );
		$stats = self::stats( $coupon_id );
		$nonce = wp_create_nonce( self::NONCE_ACTION );
		$addons = apply_filters( 'bzj_wc_cc_addon_tabs', array(), $coupon_id, $coupon );
		?>
		<div id="bzj_child_codes_data" class="panel woocommerce_options_panel hidden">
			<style>.bzj-cc-subnav{display:flex;gap:6px;flex-wrap:wrap;margin:12px;padding:0;border-bottom:1px solid #ccd0d4}.bzj-cc-subnav button{border:1px solid #ccd0d4;border-bottom:0;background:#f6f7f7;padding:8px 12px;cursor:pointer}.bzj-cc-subnav button.active{background:#fff;font-weight:600}.bzj-cc-subpanel{display:none}.bzj-cc-subpanel.active{display:block}.bzj-cc-table{width:calc(100% - 24px);margin:12px;border-collapse:collapse}.bzj-cc-table th,.bzj-cc-table td{padding:7px;border-bottom:1px solid #ddd;text-align:left}.bzj-cc-table code{white-space:nowrap}</style>
			<nav class="bzj-cc-subnav" aria-label="Child code sections">
				<button type="button" class="active" data-bzj-cc-tab="configuration">Configuration</button>
				<button type="button" data-bzj-cc-tab="generation">Generation</button>
				<button type="button" data-bzj-cc-tab="inventory">Inventory &amp; Export</button>
				<button type="button" data-bzj-cc-tab="redemptions">Redemptions</button>
				<button type="button" data-bzj-cc-tab="gates">Content Gates</button>
				<?php if ( is_array( $addons ) ) : foreach ( $addons as $addon_key => $addon ) : if ( empty( $addon['label'] ) || empty( $addon['render'] ) || ! is_callable( $addon['render'] ) ) { continue; } ?><button type="button" data-bzj-cc-tab="addon-<?php echo esc_attr( sanitize_html_class( $addon_key ) ); ?>"><?php echo esc_html( $addon['label'] ); ?></button><?php endforeach; endif; ?>
			</nav>
			<section class="bzj-cc-subpanel active" data-bzj-cc-panel="configuration">
			<div class="options_group">
				<p class="form-field"><strong><?php esc_html_e( 'Child-code campaign', 'buzzjuice' ); ?></strong></p>
				<p class="form-field"><label for="bzj_cc_enabled"><?php esc_html_e( 'Enable child codes', 'buzzjuice' ); ?></label><input type="checkbox" id="bzj_cc_enabled" name="bzj_cc_enabled" value="1" <?php checked( ! empty( $parent['enabled'] ) ); ?> /> <span class="description"><?php esc_html_e( 'When enabled, the parent coupon itself is blocked; customers must use a valid child code.', 'buzzjuice' ); ?></span></p>
				<p class="form-field"><label for="bzj_cc_campaign"><?php esc_html_e( 'Campaign name', 'buzzjuice' ); ?></label><input type="text" class="short" id="bzj_cc_campaign" name="bzj_cc_campaign" value="<?php echo esc_attr( isset( $parent['campaign_name'] ) ? $parent['campaign_name'] : '' ); ?>" /></p>
				<p class="form-field"><label for="bzj_cc_format"><?php esc_html_e( 'Code arrangement', 'buzzjuice' ); ?></label><select id="bzj_cc_format" name="bzj_cc_format"><option value="suffix" <?php selected( isset( $parent['code_format'] ) ? $parent['code_format'] : 'suffix', 'suffix' ); ?>>Suffix (PARENT-IDENTIFIER)</option><option value="prefix" <?php selected( isset( $parent['code_format'] ) ? $parent['code_format'] : 'suffix', 'prefix' ); ?>>Prefix (IDENTIFIER-PARENT)</option><option value="independent" <?php selected( isset( $parent['code_format'] ) ? $parent['code_format'] : 'suffix', 'independent' ); ?>>Independent (IDENTIFIER only)</option></select></p>
				<p class="form-field"><label for="bzj_cc_length"><?php esc_html_e( 'Identifier length', 'buzzjuice' ); ?></label><input type="number" min="4" max="32" class="short" id="bzj_cc_length" name="bzj_cc_length" value="<?php echo esc_attr( isset( $parent['code_length'] ) ? $parent['code_length'] : 7 ); ?>" /></p>
				<p class="form-field"><label for="bzj_cc_separator"><?php esc_html_e( 'Separator', 'buzzjuice' ); ?></label><input type="text" maxlength="10" class="short" id="bzj_cc_separator" name="bzj_cc_separator" value="<?php echo esc_attr( isset( $parent['code_separator'] ) ? $parent['code_separator'] : '-' ); ?>" /><span class="description"><?php esc_html_e( 'Leave empty for gapless codes.', 'buzzjuice' ); ?></span></p>
				<p class="form-field"><label for="bzj_cc_charset"><?php esc_html_e( 'Allowed characters', 'buzzjuice' ); ?></label><input type="text" class="large-text" id="bzj_cc_charset" name="bzj_cc_charset" value="<?php echo esc_attr( isset( $parent['code_alphabet'] ) ? $parent['code_alphabet'] : self::CHARSET ); ?>" /><span class="description"><?php esc_html_e( 'Default excludes visually confusing O/0 and I/1.', 'buzzjuice' ); ?></span></p>
				<p class="form-field"><label for="bzj_cc_max_uses"><?php esc_html_e( 'Uses per child code', 'buzzjuice' ); ?></label><input type="number" min="0" max="1000000" class="short" id="bzj_cc_max_uses" name="bzj_cc_max_uses" value="<?php echo esc_attr( isset( $parent['max_child_uses'] ) ? $parent['max_child_uses'] : 1 ); ?>" /><span class="description"><?php esc_html_e( '1 = single use; 0 = unlimited uses.', 'buzzjuice' ); ?></span></p>
				<p class="form-field"><label for="bzj_cc_refund_policy"><?php esc_html_e( 'Refund policy', 'buzzjuice' ); ?></label><select id="bzj_cc_refund_policy" name="bzj_cc_refund_policy"><option value="keep_consumed" <?php selected( isset( $parent['refund_policy'] ) ? $parent['refund_policy'] : 'keep_consumed', 'keep_consumed' ); ?>>Keep use consumed</option><option value="restore_use" <?php selected( isset( $parent['refund_policy'] ) ? $parent['refund_policy'] : 'keep_consumed', 'restore_use' ); ?>>Restore one use after full order refund</option></select></p>
				<p class="form-field"><strong><?php esc_html_e( 'Generation defaults are saved with the coupon. Saving edits never changes already-issued codes.', 'buzzjuice' ); ?></strong></p>
			</div>
			</section>
			<section class="bzj-cc-subpanel" data-bzj-cc-panel="generation">
			<div class="options_group">
				<h3 style="padding:0 12px"><?php esc_html_e( 'Generate a batch', 'buzzjuice' ); ?></h3>
				<p class="form-field"><label for="bzj_cc_qty"><?php esc_html_e( 'Number of codes', 'buzzjuice' ); ?></label><input type="number" min="1" max="100000" class="short" id="bzj_cc_qty" value="100" /></p>
				<p class="form-field"><label for="bzj_cc_batch_label"><?php esc_html_e( 'Batch label', 'buzzjuice' ); ?></label><input type="text" class="short" id="bzj_cc_batch_label" value="" placeholder="e.g. December service cards" /></p>
				<p class="form-field"><label for="bzj_cc_distributor"><?php esc_html_e( 'Distributor / outlet', 'buzzjuice' ); ?></label><input type="text" class="short" id="bzj_cc_distributor" value="" /></p>
				<p class="form-field"><label for="bzj_cc_notes"><?php esc_html_e( 'Batch notes', 'buzzjuice' ); ?></label><input type="text" class="short" id="bzj_cc_notes" value="" /></p>
				<p class="form-field"><label>&nbsp;</label><button type="button" class="button button-primary" id="bzj_cc_generate" <?php disabled( ! self::ready() || empty( $parent['enabled'] ) ); ?>><?php esc_html_e( 'Generate child codes', 'buzzjuice' ); ?></button> <span id="bzj_cc_progress" aria-live="polite"></span></p>
				<div style="margin:0 12px 15px;background:#eee;height:10px;max-width:480px"><div id="bzj_cc_progress_bar" style="height:10px;width:0;background:#2271b1"></div></div>
				<p class="form-field"><span class="description"><?php esc_html_e( 'Generation is chunked into small requests. A failed browser request can be retried without silently duplicating inserted codes.', 'buzzjuice' ); ?></span></p>
			</div>
			</section>
			<section class="bzj-cc-subpanel" data-bzj-cc-panel="inventory">
			<div class="options_group">
				<h3 style="padding:0 12px"><?php esc_html_e( 'Inventory and export', 'buzzjuice' ); ?></h3>
				<p class="form-field"><strong><?php echo esc_html( number_format_i18n( $stats['generated'] ) ); ?></strong> generated &nbsp; <strong><?php echo esc_html( number_format_i18n( $stats['available'] ) ); ?></strong> available &nbsp; <strong><?php echo esc_html( number_format_i18n( $stats['used'] ) ); ?></strong> used &nbsp; <strong><?php echo esc_html( number_format_i18n( $stats['disabled'] ) ); ?></strong> disabled</p>
				<p class="form-field"><label for="bzj_cc_batch_select"><?php esc_html_e( 'Export batch', 'buzzjuice' ); ?></label><select id="bzj_cc_batch_select"><option value="0">All batches</option><?php foreach ( self::batches( $coupon_id ) as $batch ) : ?><option value="<?php echo esc_attr( $batch['id'] ); ?>"><?php echo esc_html( $batch['batch_code'] . ' — ' . $batch['label'] . ' (' . $batch['generated_count'] . ')' ); ?></option><?php endforeach; ?></select> <a href="<?php echo esc_url( self::export_url( $coupon_id ) ); ?>" id="bzj_cc_export" class="button">Export available for printing</a> <a href="<?php echo esc_url( self::export_url( $coupon_id, true ) ); ?>" id="bzj_cc_export_all" class="button">Export full inventory</a></p>
				<p class="form-field"><span class="description"><?php esc_html_e( 'CSV includes serial number, parent coupon, child code, batch, status, usage limits and QR payload. Exporting does not consume codes.', 'buzzjuice' ); ?></span></p>
			</div>
			<h4 style="padding:0 12px">Recent child codes</h4>
			<table class="bzj-cc-table"><thead><tr><th>Serial</th><th>Code</th><th>Status</th><th>Uses</th><th>Action</th></tr></thead><tbody>
			<?php foreach ( self::inventory_rows( $coupon_id ) as $item ) : ?><tr><td><?php echo esc_html( str_pad( (string) $item['serial_number'], 7, '0', STR_PAD_LEFT ) ); ?></td><td><code><?php echo esc_html( $item['child_code'] ); ?></code></td><td><?php echo esc_html( $item['status'] ); ?></td><td><?php echo esc_html( $item['usage_count'] . ' / ' . ( (int) $item['max_uses'] ? $item['max_uses'] : '∞' ) ); ?></td><td><?php if ( 'available' === $item['status'] ) : ?><a class="button-link-delete" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'bzj_wc_cc_disable_one', 'coupon_id' => (int) $coupon_id, 'code_id' => (int) $item['id'] ), admin_url( 'admin-post.php' ) ), 'bzj_wc_cc_disable_one_' . (int) $coupon_id ) ); ?>" onclick="return confirm('Disable this code?')">Disable</a><?php else : ?>—<?php endif; ?></td></tr><?php endforeach; ?>
			</tbody></table>
			<p style="padding:0 12px 12px"><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'bzj_wc_cc_disable', 'coupon_id' => (int) $coupon_id ), admin_url( 'admin-post.php' ) ), 'bzj_wc_cc_disable_' . (int) $coupon_id ) ); ?>" onclick="return confirm('Disable all remaining available codes for this coupon?')">Disable all available codes</a></p>
			</section>
			<section class="bzj-cc-subpanel" data-bzj-cc-panel="redemptions">
			<h3 style="padding:0 12px">Recent redemptions</h3><table class="bzj-cc-table"><thead><tr><th>Code</th><th>Channel</th><th>Order</th><th>Customer</th><th>Status</th><th>Date</th></tr></thead><tbody>
			<?php foreach ( self::redemption_rows( $coupon_id ) as $redemption ) : ?><tr><td><code><?php echo esc_html( $redemption['child_code'] ); ?></code></td><td><?php echo esc_html( $redemption['channel'] ); ?></td><td><?php echo $redemption['order_id'] ? esc_html( '#' . $redemption['order_id'] ) : '—'; ?></td><td><?php echo esc_html( $redemption['customer_email'] ); ?></td><td><?php echo esc_html( $redemption['status'] ); ?></td><td><?php echo esc_html( $redemption['reserved_at'] ); ?></td></tr><?php endforeach; ?>
			</tbody></table></section>
			<section class="bzj-cc-subpanel" data-bzj-cc-panel="gates">
			<div class="options_group">
				<h3 style="padding:0 12px"><?php esc_html_e( 'Content gates', 'buzzjuice' ); ?></h3>
				<p class="form-field"><label for="bzj_cc_gated_posts"><?php esc_html_e( 'Gated page / post IDs', 'buzzjuice' ); ?></label><input type="text" class="large-text" id="bzj_cc_gated_posts" name="bzj_cc_gated_posts" value="<?php echo esc_attr( isset( $parent['gated_post_ids'] ) ? $parent['gated_post_ids'] : '' ); ?>" placeholder="123,456" /><span class="description"><?php esc_html_e( 'Comma-separated WordPress page or post IDs. Alternatively use [bzj_child_code_gate coupon_id="123"]Protected content[/bzj_child_code_gate]. Include the page ID here for fail-closed behaviour during an IAPD outage.', 'buzzjuice' ); ?></span></p>
				<p class="form-field"><label for="bzj_cc_gate_message"><?php esc_html_e( 'Gate message', 'buzzjuice' ); ?></label><textarea class="large-text" rows="3" id="bzj_cc_gate_message" name="bzj_cc_gate_message"><?php echo esc_textarea( isset( $parent['gate_message'] ) ? $parent['gate_message'] : 'Enter your service-card code to access this content.' ); ?></textarea></p>
				<p class="form-field"><label for="bzj_cc_gate_days"><?php esc_html_e( 'Access duration (days)', 'buzzjuice' ); ?></label><input type="number" min="1" max="3650" class="short" id="bzj_cc_gate_days" name="bzj_cc_gate_days" value="<?php echo esc_attr( isset( $parent['gate_unlock_days'] ) ? $parent['gate_unlock_days'] : 30 ); ?>" /></p>
				<p class="form-field"><label for="bzj_cc_gate_consume">Consume a use to unlock</label><input type="checkbox" id="bzj_cc_gate_consume" name="bzj_cc_gate_consume" value="1" <?php checked( ! empty( $parent['gate_consume_use'] ) ); ?> /></p>
			</div>
			</section>
			<?php if ( is_array( $addons ) ) : foreach ( $addons as $addon_key => $addon ) : if ( empty( $addon['label'] ) || empty( $addon['render'] ) || ! is_callable( $addon['render'] ) ) { continue; } ?>
			<section class="bzj-cc-subpanel" data-bzj-cc-panel="addon-<?php echo esc_attr( sanitize_html_class( $addon_key ) ); ?>"><div class="options_group bzj-cc-addon-panel"><h3 style="padding:0 12px"><?php echo esc_html( $addon['label'] ); ?></h3><?php call_user_func( $addon['render'], $coupon_id, $coupon ); ?></div></section>
			<?php endforeach; endif; ?>
			<input type="hidden" name="bzj_cc_admin_nonce" value="<?php echo esc_attr( $nonce ); ?>" />
			<script>
			(function(){
			 var b=document.getElementById('bzj_cc_generate'); if(!b)return;
			 var nav=document.querySelectorAll('#bzj_child_codes_data [data-bzj-cc-tab]'); var panels=document.querySelectorAll('#bzj_child_codes_data [data-bzj-cc-panel]'); nav.forEach(function(btn){btn.addEventListener('click',function(){nav.forEach(function(x){x.classList.remove('active');});panels.forEach(function(x){x.classList.remove('active');});btn.classList.add('active');var target=document.querySelector('#bzj_child_codes_data [data-bzj-cc-panel="'+btn.getAttribute('data-bzj-cc-tab')+'"]');if(target)target.classList.add('active');});});
			 var ajaxUrl=<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
			 var nonce=<?php echo wp_json_encode( $nonce ); ?>;
			 var couponId=<?php echo (int) $coupon_id; ?>;
			 var remaining=0,total=0,batchId=0,generated=0;
			 function chunk(){
			  var fd=new FormData(); fd.append('action','bzj_wc_cc_generate'); fd.append('nonce',nonce); fd.append('coupon_id',couponId); fd.append('quantity',Math.min(<?php echo (int) self::CHUNK_SIZE; ?>,remaining)); fd.append('total',total); fd.append('batch_id',batchId); fd.append('label',document.getElementById('bzj_cc_batch_label').value); fd.append('distributor',document.getElementById('bzj_cc_distributor').value); fd.append('notes',document.getElementById('bzj_cc_notes').value);
			  fetch(ajaxUrl,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(r){
			   if(!r.success){document.getElementById('bzj_cc_progress').textContent=(r.data&&r.data.message)?r.data.message:'Generation failed';b.disabled=false;return;}
			   batchId=r.data.batch_id; generated+=r.data.generated; remaining-=r.data.generated;
			   var pct=total?Math.min(100,Math.round(generated/total*100)):100; document.getElementById('bzj_cc_progress_bar').style.width=pct+'%'; document.getElementById('bzj_cc_progress').textContent=generated+' / '+total+' generated';
			   if(remaining>0 && r.data.generated>0){chunk();}else{document.getElementById('bzj_cc_progress').textContent='Completed: '+generated+' codes. Reload this coupon to refresh inventory.';b.disabled=false;}
			  }).catch(function(){document.getElementById('bzj_cc_progress').textContent='Network error. Reload and inspect the batch before retrying.';b.disabled=false;});
			 }
			 b.addEventListener('click',function(){var q=parseInt(document.getElementById('bzj_cc_qty').value||'0',10);if(q<1||q><?php echo (int) self::MAX_BATCH; ?>){alert('Enter between 1 and <?php echo (int) self::MAX_BATCH; ?> codes.');return;} total=q;remaining=q;generated=0;batchId=0;b.disabled=true;document.getElementById('bzj_cc_progress_bar').style.width='0%';chunk();});
			 var batch=document.getElementById('bzj_cc_batch_select'),link=document.getElementById('bzj_cc_export'); if(batch&&link){batch.addEventListener('change',function(){var u=new URL(link.href);u.searchParams.set('batch_id',batch.value);link.href=u.toString();var all=document.getElementById('bzj_cc_export_all');if(all){var a=new URL(all.href);a.searchParams.set('batch_id',batch.value);all.href=a.toString();}});}
			})();
			</script>
		</div>
		<?php
	}

	public static function save_coupon( $coupon_id, $coupon ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['bzj_cc_admin_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bzj_cc_admin_nonce'] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! self::ready() || ! $coupon instanceof WC_Coupon ) {
			return;
		}
		$coupon_id = absint( $coupon_id );
		$old_parent = self::parent_row( $coupon_id );
		$parent_code = (string) $coupon->get_code( 'edit' );
		$format = isset( $_POST['bzj_cc_format'] ) ? sanitize_key( wp_unslash( $_POST['bzj_cc_format'] ) ) : 'suffix';
		if ( ! in_array( $format, array( 'suffix', 'prefix', 'independent' ), true ) ) { $format = 'suffix'; }
		$length = isset( $_POST['bzj_cc_length'] ) ? max( 4, min( 32, absint( $_POST['bzj_cc_length'] ) ) ) : 7;
		$separator = isset( $_POST['bzj_cc_separator'] ) ? substr( preg_replace( '/[^A-Za-z0-9_-]/', '', wp_unslash( $_POST['bzj_cc_separator'] ) ), 0, 10 ) : '-';
		$charset = isset( $_POST['bzj_cc_charset'] ) ? self::sanitize_charset( wp_unslash( $_POST['bzj_cc_charset'] ) ) : self::CHARSET;
		$max_uses = isset( $_POST['bzj_cc_max_uses'] ) ? min( 1000000, absint( $_POST['bzj_cc_max_uses'] ) ) : 1;
		$campaign = isset( $_POST['bzj_cc_campaign'] ) ? sanitize_text_field( wp_unslash( $_POST['bzj_cc_campaign'] ) ) : '';
		$gated = isset( $_POST['bzj_cc_gated_posts'] ) ? implode( ',', array_slice( array_unique( array_filter( array_map( 'absint', explode( ',', wp_unslash( $_POST['bzj_cc_gated_posts'] ) ) ) ) ), 0, 100 ) ) : '';
		$gate_message = isset( $_POST['bzj_cc_gate_message'] ) ? wp_kses_post( wp_unslash( $_POST['bzj_cc_gate_message'] ) ) : '';
		$gate_days = isset( $_POST['bzj_cc_gate_days'] ) ? max( 1, min( 3650, absint( $_POST['bzj_cc_gate_days'] ) ) ) : 30;
		$gate_consume = isset( $_POST['bzj_cc_gate_consume'] ) ? 1 : 0;
		$refund_policy = isset( $_POST['bzj_cc_refund_policy'] ) ? sanitize_key( wp_unslash( $_POST['bzj_cc_refund_policy'] ) ) : 'keep_consumed';
		if ( ! in_array( $refund_policy, array( 'keep_consumed', 'restore_use' ), true ) ) { $refund_policy = 'keep_consumed'; }
		$enabled = isset( $_POST['bzj_cc_enabled'] ) ? 1 : 0;
		$now = gmdate( 'Y-m-d H:i:s' );
		self::query(
			"INSERT INTO iapd_wc_cc_parents (wc_coupon_id,parent_code,normalized_parent_code,enabled,code_format,code_length,code_separator,code_alphabet,max_child_uses,campaign_name,gated_post_ids,gate_message,gate_consume_use,gate_unlock_days,refund_policy,created_at,updated_at)
			 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
			 ON DUPLICATE KEY UPDATE parent_code=VALUES(parent_code),normalized_parent_code=VALUES(normalized_parent_code),enabled=VALUES(enabled),code_format=VALUES(code_format),code_length=VALUES(code_length),code_separator=VALUES(code_separator),code_alphabet=VALUES(code_alphabet),max_child_uses=VALUES(max_child_uses),campaign_name=VALUES(campaign_name),gated_post_ids=VALUES(gated_post_ids),gate_message=VALUES(gate_message),gate_consume_use=VALUES(gate_consume_use),gate_unlock_days=VALUES(gate_unlock_days),refund_policy=VALUES(refund_policy),updated_at=VALUES(updated_at)",
			array( $coupon_id, $parent_code, self::normalize( $parent_code ), $enabled, $format, $length, $separator, $charset, $max_uses, $campaign, $gated, $gate_message, $gate_consume, $gate_days, $refund_policy, $now, $now )
		);
		update_post_meta( $coupon_id, '_bzj_wc_cc_enabled', $enabled );
		$old_gate_ids = $old_parent && ! empty( $old_parent['gated_post_ids'] ) ? array_map( 'absint', explode( ',', $old_parent['gated_post_ids'] ) ) : array();
		$new_gate_ids = $enabled && $gated ? array_map( 'absint', explode( ',', $gated ) ) : array();
		foreach ( array_diff( $old_gate_ids, $new_gate_ids ) as $old_gate_id ) { if ( (int) get_post_meta( $old_gate_id, '_bzj_wc_cc_gate_parent', true ) === $coupon_id ) { delete_post_meta( $old_gate_id, '_bzj_wc_cc_gate_parent' ); delete_post_meta( $old_gate_id, '_bzj_wc_cc_gate_message' ); delete_post_meta( $old_gate_id, '_bzj_wc_cc_gate_days' ); } }
		foreach ( $new_gate_ids as $gate_id ) { update_post_meta( $gate_id, '_bzj_wc_cc_gate_parent', $coupon_id ); update_post_meta( $gate_id, '_bzj_wc_cc_gate_message', $gate_message ); update_post_meta( $gate_id, '_bzj_wc_cc_gate_days', $gate_days ); }
		if ( self::parent_has_codes( $coupon_id ) ) { update_post_meta( $coupon_id, '_bzj_wc_cc_has_codes', 1 ); }
		self::audit( 'settings_saved', $coupon_id, 0, 0, wp_json_encode( array( 'enabled' => $enabled, 'format' => $format, 'length' => $length, 'max_uses' => $max_uses ) ) );
		unset( self::$cache[ 'p' . $coupon_id ] );
	}

	private static function parent_row_by_coupon( $coupon_id ) {
		return self::ready() ? self::row( 'SELECT * FROM iapd_wc_cc_parents WHERE wc_coupon_id=? LIMIT 1', array( absint( $coupon_id ) ) ) : null;
	}

	private static function parent_row( $coupon_id ) {
		$key = 'p' . absint( $coupon_id );
		if ( ! array_key_exists( $key, self::$cache ) ) {
			self::$cache[ $key ] = self::ready() ? self::row( 'SELECT * FROM iapd_wc_cc_parents WHERE wc_coupon_id=? LIMIT 1', array( absint( $coupon_id ) ) ) : null;
		}
		return self::$cache[ $key ];
	}

	private static function parent_has_codes( $coupon_id ) {
		if ( get_post_meta( $coupon_id, '_bzj_wc_cc_has_codes', true ) ) { return true; }
		if ( ! self::ready() ) { return false; }
		$parent = self::row( 'SELECT id FROM iapd_wc_cc_parents WHERE wc_coupon_id=? LIMIT 1', array( absint( $coupon_id ) ) );
		if ( ! $parent ) { return false; }
		$row = self::row( 'SELECT id FROM iapd_wc_cc_codes WHERE parent_id=? LIMIT 1', array( (int) $parent['id'] ) );
		if ( $row ) { update_post_meta( $coupon_id, '_bzj_wc_cc_has_codes', 1 ); return true; }
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Code generation
	 * ------------------------------------------------------------------ */

	public static function ajax_generate() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 ); }
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! self::ready() ) { wp_send_json_error( array( 'message' => 'IAPD database is unavailable or schema is not installed.' ), 500 ); }
		$coupon_id = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0;
		$qty = isset( $_POST['quantity'] ) ? min( self::CHUNK_SIZE, max( 1, absint( $_POST['quantity'] ) ) ) : self::CHUNK_SIZE;
		$total = isset( $_POST['total'] ) ? min( self::MAX_BATCH, max( 1, absint( $_POST['total'] ) ) ) : $qty;
		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		$parent = self::parent_row( $coupon_id );
		$coupon = new WC_Coupon( $coupon_id );
		if ( ! $parent || ! $coupon->get_id() || empty( $parent['enabled'] ) ) { wp_send_json_error( array( 'message' => 'Save and enable Child Codes on this coupon before generating.' ), 400 ); }
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$distributor = isset( $_POST['distributor'] ) ? sanitize_text_field( wp_unslash( $_POST['distributor'] ) ) : '';
		$notes = isset( $_POST['notes'] ) ? sanitize_text_field( wp_unslash( $_POST['notes'] ) ) : '';
		$db = self::db();
		$now = gmdate( 'Y-m-d H:i:s' );
		if ( ! $batch_id ) {
			$batch_code = 'CC-' . gmdate( 'ymd' ) . '-' . strtoupper( wp_generate_password( 6, false, false ) );
			self::query( 'INSERT INTO iapd_wc_cc_batches (batch_code,parent_id,label,distributor,notes,requested_count,generated_count,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?)', array( $batch_code, (int) $parent['id'], $label, $distributor, $notes, $total, 0, get_current_user_id(), $now ) );
			$batch_id = (int) $db->insert_id;
		} else {
			$batch = self::row( 'SELECT id,parent_id,batch_code FROM iapd_wc_cc_batches WHERE id=?', array( $batch_id ) );
			if ( ! $batch || (int) $batch['parent_id'] !== (int) $parent['id'] ) { wp_send_json_error( array( 'message' => 'Invalid generation batch.' ), 400 ); }
			$batch_code = $batch['batch_code'];
		}
		$serial = 1;
		$generated = 0;
		$attempts = 0;
		$alphabet = self::sanitize_charset( $parent['code_alphabet'] );
		$length = max( 4, min( 32, (int) $parent['code_length'] ) );
		$existing_count = self::row( 'SELECT COUNT(*) AS n FROM iapd_wc_cc_codes WHERE parent_id=?', array( (int) $parent['id'] ) );
		$keyspace = pow( strlen( $alphabet ), $length );
		if ( $keyspace < 2 * ( (int) $existing_count['n'] + $total ) ) { wp_send_json_error( array( 'message' => 'The selected identifier length and alphabet are too small for this campaign quantity. Increase the length or character set.' ), 400 ); }
		$old_parent = self::parent_row( $coupon_id );
		$parent_code = (string) $coupon->get_code( 'edit' );
		$max_uses = (int) $parent['max_child_uses'];
		$db->begin_transaction();
		try {
			// Serial allocation and insertion are serialized per parent campaign.
			$lock = self::row( 'SELECT id FROM iapd_wc_cc_parents WHERE id=? FOR UPDATE', array( (int) $parent['id'] ) );
			$max_serial_row = self::row( 'SELECT COALESCE(MAX(serial_number),0) AS n FROM iapd_wc_cc_codes WHERE parent_id=?', array( (int) $parent['id'] ) );
			$serial = (int) $max_serial_row['n'] + 1;
			while ( $generated < $qty && $attempts < ( $qty * 12 + 100 ) ) {
				$attempts++;
				$identifier = self::random_identifier( $length, $alphabet );
				$code = self::build_code( $parent_code, $identifier, $parent['code_format'], $parent['code_separator'] );
				$norm = self::normalize( $code );
				if ( $norm === self::normalize( $parent_code ) ) { continue; }
				if ( function_exists( 'wc_get_coupon_id_by_code' ) && wc_get_coupon_id_by_code( $code ) ) { continue; }
				try {
					self::query( 'INSERT INTO iapd_wc_cc_codes (parent_id,batch_id,serial_number,child_code,normalized_code,status,max_uses,usage_count,reserved_count,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)', array( (int) $parent['id'], $batch_id, $serial, $code, $norm, 'available', $max_uses, 0, 0, $now ) );
					$serial++;
					$generated++;
				} catch ( Throwable $e ) {
					// A unique-index collision is expected occasionally; retry with a fresh identifier.
					if ( false === stripos( $e->getMessage(), 'Duplicate' ) && false === stripos( $e->getMessage(), '1062' ) ) { throw $e; }
				}
			}
			if ( $generated ) { self::query( 'UPDATE iapd_wc_cc_batches SET generated_count=generated_count+? WHERE id=?', array( $generated, $batch_id ) ); }
			$db->commit();
		} catch ( Throwable $e ) {
			$db->rollback();
			self::log( 'Generation failed: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => 'Generation stopped: ' . $e->getMessage() ), 500 );
		}
		if ( $generated ) { update_post_meta( $coupon_id, '_bzj_wc_cc_has_codes', 1 ); self::audit( 'codes_generated', $coupon_id, 0, $batch_id, wp_json_encode( array( 'generated' => $generated, 'requested_total' => $total ) ) ); do_action( 'bzj_wc_cc_codes_generated', $coupon_id, $batch_id, $generated ); }
		wp_send_json_success( array( 'batch_id' => $batch_id, 'batch_code' => $batch_code, 'generated' => $generated ) );
	}

	private static function sanitize_charset( $charset ) {
		$charset = preg_replace( '/[^A-Za-z0-9]/', '', (string) $charset );
		$charset = implode( '', array_unique( str_split( $charset ) ) );
		return strlen( $charset ) >= 2 ? $charset : self::CHARSET;
	}

	private static function random_identifier( $length, $alphabet ) {
		$out = '';
		$max = strlen( $alphabet ) - 1;
		for ( $i = 0; $i < $length; $i++ ) { $out .= $alphabet[ random_int( 0, $max ) ]; }
		return $out;
	}

	private static function build_code( $parent, $identifier, $format, $separator ) {
		if ( 'independent' === $format ) { return $identifier; }
		if ( 'prefix' === $format ) { return $identifier . $separator . $parent; }
		return $parent . $separator . $identifier;
	}

	private static function normalize( $code ) {
		$code = trim( (string) $code );
		if ( function_exists( 'wc_format_coupon_code' ) ) { $code = wc_format_coupon_code( $code ); }
		return strtoupper( $code );
	}

	/* ---------------------------------------------------------------------
	 * Virtual coupons and validation
	 * ------------------------------------------------------------------ */

	private static function code_row( $code ) {
		if ( ! self::ready() ) { return null; }
		return self::row( 'SELECT c.*,p.wc_coupon_id,p.enabled AS parent_enabled,p.parent_code,p.refund_policy FROM iapd_wc_cc_codes c INNER JOIN iapd_wc_cc_parents p ON p.id=c.parent_id WHERE c.normalized_code=? LIMIT 1', array( self::normalize( $code ) ) );
	}

	public static function virtual_coupon_data( $coupon_data, $code, $coupon ) {
		if ( false !== $coupon_data || ! is_string( $code ) || '' === trim( $code ) || ! self::ready() ) { return $coupon_data; }
		$row = self::code_row( $code );
		if ( ! $row ) { return $coupon_data; }
		$parent = new WC_Coupon( (int) $row['wc_coupon_id'] );
		if ( ! $parent->get_id() || 'publish' !== $parent->get_status() ) {
			self::$errors[ self::normalize( $code ) ] = 'This child code belongs to an inactive parent coupon.';
			return false;
		}
		$data = $parent->get_data();
		unset( $data['id'], $data['date_created'], $data['date_modified'], $data['meta_data'], $data['used_by'] );
		$data['code'] = $code;
		$data['virtual'] = true;
		// Child uses are enforced in IAPD, not by WooCommerce's parent usage counters.
		$data['usage_count'] = 0;
		$data['usage_limit'] = 0;
		$data['usage_limit_per_user'] = 0;
		return $data;
	}

	public static function validate_coupon( $valid, $coupon, $discounts ) {
		if ( ! $valid || ! ( $coupon instanceof WC_Coupon ) ) { return $valid; }
		$code = (string) $coupon->get_code();
		$norm = self::normalize( $code );
		if ( $coupon->get_id() > 0 && ! $coupon->get_virtual() ) {
			if ( self::parent_has_codes( $coupon->get_id() ) && (int) get_post_meta( $coupon->get_id(), '_bzj_wc_cc_enabled', true ) === 1 ) {
				self::$errors[ $norm ] = 'This coupon requires a full, valid child code.';
				return false;
			}
			return $valid;
		}
		$row = self::code_row( $code );
		if ( ! $row ) { return $valid; }
		if ( empty( $row['parent_enabled'] ) || 'disabled' === $row['status'] ) {
			self::$errors[ $norm ] = 'This child code or its campaign is disabled.';
			return false;
		}
		if ( 'used' === $row['status'] || ( (int) $row['max_uses'] > 0 && (int) $row['usage_count'] + (int) $row['reserved_count'] >= (int) $row['max_uses'] ) ) {
			self::$errors[ $norm ] = 'This child code has reached its permitted usage limit.';
			return false;
		}
		$parent_coupon = new WC_Coupon( (int) $row['wc_coupon_id'] );
		if ( ! $parent_coupon->get_id() || 'publish' !== $parent_coupon->get_status() ) {
			self::$errors[ $norm ] = 'The parent coupon is no longer active.';
			return false;
		}
		$global_limit = (int) $parent_coupon->get_usage_limit();
		if ( $global_limit > 0 && (int) $parent_coupon->get_usage_count() + self::reserved_for_parent( (int) $row['parent_id'] ) >= $global_limit ) {
			self::$errors[ $norm ] = 'The parent coupon campaign has reached its overall usage limit.';
			return false;
		}
		$per_user_limit = (int) $parent_coupon->get_usage_limit_per_user();
		if ( $per_user_limit > 0 ) {
			$user_id = (int) get_current_user_id();
			$user = $user_id ? get_userdata( $user_id ) : false;
			$email = $user ? (string) $user->user_email : '';
			if ( $user_id || $email ) {
				$used = self::parent_used_by_customer( $parent_coupon, $user_id, $email );
				$reserved = self::reserved_for_customer( (int) $row['parent_id'], $user_id, $email );
				if ( $used + $reserved >= $per_user_limit ) {
					self::$errors[ $norm ] = 'You have reached the usage limit for this coupon campaign.';
					return false;
				}
			}
		}
		return $valid;
	}

	public static function coupon_error( $message, $error_code, $coupon ) {
		if ( $coupon instanceof WC_Coupon ) {
			$key = self::normalize( $coupon->get_code() );
			if ( isset( self::$errors[ $key ] ) ) { return self::$errors[ $key ]; }
		}
		return $message;
	}

	/* ---------------------------------------------------------------------
	 * Order reservation / redemption lifecycle
	 * ------------------------------------------------------------------ */

	public static function checkout_order_processed( $order_id, $posted_data = array(), $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		self::reserve_order( $order );
	}

	public static function store_api_order_processed( $order ) {
		self::reserve_order( $order instanceof WC_Order ? $order : wc_get_order( $order ) );
	}

	private static function reserved_for_parent( $parent_id ) {
		$row = self::row( "SELECT COUNT(*) AS n FROM iapd_wc_cc_redemptions WHERE parent_id=? AND status='reserved'", array( (int) $parent_id ) );
		return $row ? (int) $row['n'] : 0;
	}

	private static function reserved_for_customer( $parent_id, $user_id, $email ) {
		if ( $user_id && $email ) {
			$row = self::row( "SELECT COUNT(*) AS n FROM iapd_wc_cc_redemptions WHERE parent_id=? AND status='reserved' AND (user_id=? OR customer_email=?)", array( (int) $parent_id, (int) $user_id, (string) $email ) );
		} elseif ( $user_id ) {
			$row = self::row( "SELECT COUNT(*) AS n FROM iapd_wc_cc_redemptions WHERE parent_id=? AND status='reserved' AND user_id=?", array( (int) $parent_id, (int) $user_id ) );
		} elseif ( $email ) {
			$row = self::row( "SELECT COUNT(*) AS n FROM iapd_wc_cc_redemptions WHERE parent_id=? AND status='reserved' AND customer_email=?", array( (int) $parent_id, (string) $email ) );
		} else { return 0; }
		return $row ? (int) $row['n'] : 0;
	}

	private static function parent_used_by_customer( $coupon, $user_id, $email ) {
		$used_by = $coupon->get_used_by();
		$count = 0;
		foreach ( (array) $used_by as $used ) {
			$used = (string) $used;
			if ( ( $user_id && $used === (string) $user_id ) || ( $email && 0 === strcasecmp( $used, $email ) ) ) { $count++; }
		}
		return $count;
	}

	private static function reserve_order( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_id() || ! self::ready() ) { return; }
		$db = self::db();
		$order_id = (int) $order->get_id();
		$user_id = (int) $order->get_customer_id();
		$email = sanitize_email( $order->get_billing_email() );
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			$code = (string) $item->get_code();
			$row = self::code_row( $code );
			if ( ! $row ) { continue; }
			$existing = self::row( "SELECT id FROM iapd_wc_cc_redemptions WHERE order_id=? AND code_id=? AND status IN ('reserved','completed') LIMIT 1", array( $order_id, (int) $row['id'] ) );
			if ( $existing ) { continue; }
			$db->begin_transaction();
			try {
				$parent_lock = self::row( 'SELECT id,enabled FROM iapd_wc_cc_parents WHERE id=? FOR UPDATE', array( (int) $row['parent_id'] ) );
				$parent_coupon = new WC_Coupon( (int) $row['wc_coupon_id'] );
				$parent_limit = $parent_coupon->get_id() ? (int) $parent_coupon->get_usage_limit() : 0;
				$per_user_limit = $parent_coupon->get_id() ? (int) $parent_coupon->get_usage_limit_per_user() : 0;
				$parent_over_limit = $parent_limit > 0 && (int) $parent_coupon->get_usage_count() + self::reserved_for_parent( (int) $row['parent_id'] ) >= $parent_limit;
				$user_over_limit = false;
				if ( $per_user_limit > 0 && ( $user_id || $email ) ) {
					$user_over_limit = self::parent_used_by_customer( $parent_coupon, $user_id, $email ) + self::reserved_for_customer( (int) $row['parent_id'], $user_id, $email ) >= $per_user_limit;
				}
				$code_lock = self::row( 'SELECT id,max_uses,usage_count,reserved_count,status FROM iapd_wc_cc_codes WHERE id=? FOR UPDATE', array( (int) $row['id'] ) );
				if ( ! $parent_lock || empty( $parent_lock['enabled'] ) || $parent_over_limit || $user_over_limit || ! $code_lock || 'disabled' === $code_lock['status'] || ( (int) $code_lock['max_uses'] > 0 && (int) $code_lock['usage_count'] + (int) $code_lock['reserved_count'] >= (int) $code_lock['max_uses'] ) ) {
					$db->rollback();
					$order->add_order_note( 'Child code ' . $code . ' could not be reserved because it is unavailable. The order requires review.' );
					$order->update_status( 'failed' );
					return;
				}
				self::query( 'UPDATE iapd_wc_cc_codes SET reserved_count=reserved_count+1 WHERE id=?', array( (int) $row['id'] ) );
				$key = wp_generate_uuid4();
				$now = gmdate( 'Y-m-d H:i:s' );
				$expires = gmdate( 'Y-m-d H:i:s', time() + self::HOLD_MINUTES * MINUTE_IN_SECONDS );
				self::query( "INSERT INTO iapd_wc_cc_redemptions (code_id,parent_id,order_id,user_id,customer_email,channel,status,reservation_key,reserved_at,reservation_expires_at) VALUES (?,?,?,?,?,'woocommerce','reserved',?,?,?)", array( (int) $row['id'], (int) $row['parent_id'], $order_id, $user_id, $email, $key, $now, $expires ) );
				$db->commit();
			} catch ( Throwable $e ) {
				$db->rollback();
				self::log( 'Order reservation failed for order ' . $order_id . ': ' . $e->getMessage() );
				$order->add_order_note( 'Child-code reservation failed. Order requires administrator review.' );
				$order->update_status( 'failed' );
				return;
			}
		}
	}

	public static function commit_order( $order_id ) {
		$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::ready() ) { return; }
		self::reserve_order( $order ); // Re-reserve if an abandoned/expired hold was released before payment.
		$rows = self::rows( "SELECT * FROM iapd_wc_cc_redemptions WHERE order_id=? AND status='reserved'", array( (int) $order->get_id() ) );
		foreach ( $rows as $redemption ) {
			$db = self::db();
			$db->begin_transaction();
			try {
				$r = self::row( 'SELECT * FROM iapd_wc_cc_redemptions WHERE id=? FOR UPDATE', array( (int) $redemption['id'] ) );
				if ( ! $r || 'reserved' !== $r['status'] ) { $db->commit(); continue; }
				self::query( 'UPDATE iapd_wc_cc_codes SET reserved_count=GREATEST(reserved_count-1,0),usage_count=usage_count+1,first_used_at=COALESCE(first_used_at,?),last_used_at=?,status=IF(max_uses>0 AND usage_count+1>=max_uses,\'used\',\'available\') WHERE id=?', array( gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s' ), (int) $r['code_id'] ) );
				self::query( "UPDATE iapd_wc_cc_redemptions SET status='completed',completed_at=? WHERE id=?", array( gmdate( 'Y-m-d H:i:s' ), (int) $r['id'] ) );
				$db->commit();
				$parent_ref = self::row( 'SELECT wc_coupon_id FROM iapd_wc_cc_parents WHERE id=?', array( (int) $r['parent_id'] ) );
				$parent_coupon = $parent_ref ? new WC_Coupon( (int) $parent_ref['wc_coupon_id'] ) : false;
				if ( $parent_coupon && $parent_coupon->get_id() ) {
					$parent_coupon->increase_usage_count( $r['customer_email'] ? $r['customer_email'] : $r['user_id'], $order );
				}
				self::audit( 'redemption_completed', $parent_ref ? (int) $parent_ref['wc_coupon_id'] : 0, (int) $r['code_id'], 0, 'Order ' . (int) $order->get_id() );
				do_action( 'bzj_wc_cc_redemption_completed', $r, $order );
			} catch ( Throwable $e ) {
				$db->rollback();
				self::log( 'Commit failed for redemption ' . $redemption['id'] . ': ' . $e->getMessage() );
			}
		}
	}

	public static function extend_order_holds( $order_id ) {
		$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );
		if ( $order_id && self::ready() ) { self::query( "UPDATE iapd_wc_cc_redemptions SET reservation_expires_at=? WHERE order_id=? AND status='reserved'", array( gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ), $order_id ) ); }
	}

	public static function release_order( $order_id ) {
		$order_id = $order_id instanceof WC_Order ? $order_id->get_id() : absint( $order_id );
		if ( ! $order_id || ! self::ready() ) { return; }
		$rows = self::rows( "SELECT id FROM iapd_wc_cc_redemptions WHERE order_id=? AND status='reserved'", array( $order_id ) );
		foreach ( $rows as $row ) { self::release_redemption( (int) $row['id'] ); }
	}

	private static function release_redemption( $redemption_id ) {
		$db = self::db();
		if ( ! $db || ! $redemption_id ) { return; }
		$db->begin_transaction();
		try {
			$r = self::row( 'SELECT id,code_id,status FROM iapd_wc_cc_redemptions WHERE id=? FOR UPDATE', array( (int) $redemption_id ) );
			if ( ! $r || 'reserved' !== $r['status'] ) { $db->commit(); return; }
			self::query( 'UPDATE iapd_wc_cc_codes SET reserved_count=GREATEST(reserved_count-1,0) WHERE id=?', array( (int) $r['code_id'] ) );
			self::query( "UPDATE iapd_wc_cc_redemptions SET status='released',released_at=UTC_TIMESTAMP() WHERE id=? AND status='reserved'", array( (int) $r['id'] ) );
			$db->commit();
		} catch ( Throwable $e ) { $db->rollback(); self::log( 'Reservation release failed: ' . $e->getMessage() ); }
	}

	public static function refund_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::ready() ) { return; }
		$redemptions = self::rows( "SELECT r.id FROM iapd_wc_cc_redemptions r INNER JOIN iapd_wc_cc_parents p ON p.id=r.parent_id WHERE r.order_id=? AND r.status='completed' AND p.refund_policy='restore_use'", array( (int) $order_id ) );
		foreach ( $redemptions as $item ) {
			$db = self::db(); $db->begin_transaction();
			try {
				$r = self::row( 'SELECT r.*,p.wc_coupon_id,p.refund_policy FROM iapd_wc_cc_redemptions r INNER JOIN iapd_wc_cc_parents p ON p.id=r.parent_id WHERE r.id=? FOR UPDATE', array( (int) $item['id'] ) );
				if ( ! $r || 'completed' !== $r['status'] || 'restore_use' !== $r['refund_policy'] ) { $db->commit(); continue; }
				self::query( "UPDATE iapd_wc_cc_codes SET usage_count=GREATEST(usage_count-1,0),status=IF(max_uses>0 AND usage_count-1<max_uses,'available',status) WHERE id=?", array( (int) $r['code_id'] ) );
				self::query( "UPDATE iapd_wc_cc_redemptions SET status='refunded' WHERE id=? AND status='completed'", array( (int) $r['id'] ) );
				$db->commit();
				$parent_coupon = new WC_Coupon( (int) $r['wc_coupon_id'] );
				if ( $parent_coupon->get_id() ) { $parent_coupon->decrease_usage_count( $r['customer_email'] ? $r['customer_email'] : $r['user_id'] ); }
				do_action( 'bzj_wc_cc_redemption_refunded', $r, $order );
			} catch ( Throwable $e ) { $db->rollback(); self::log( 'Refund reversal failed: ' . $e->getMessage() ); }
		}
	}

	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( 'bzj_wc_cc_cleanup_holds' ) ) { wp_schedule_event( time() + 300, 'hourly', 'bzj_wc_cc_cleanup_holds' ); }
	}

	public static function cleanup_expired_holds() {
		if ( ! self::ready() ) { return; }
		$rows = self::rows( "SELECT id FROM iapd_wc_cc_redemptions WHERE status='reserved' AND reservation_expires_at < UTC_TIMESTAMP() LIMIT 500" );
		foreach ( $rows as $r ) { self::release_redemption( (int) $r['id'] ); }
	}

	/* ---------------------------------------------------------------------
	 * Content gating
	 * ------------------------------------------------------------------ */

	public static function gate_shortcode( $atts, $content = null ) {
		$page_id = get_the_ID();
		if ( ! $page_id ) { return ''; }
		if ( self::has_gate_grant( $page_id ) ) { return do_shortcode( (string) $content ); }
		$parent = self::gate_parent_for_page( $page_id );
		$atts = shortcode_atts( array( 'coupon_id' => 0 ), $atts, 'bzj_child_code_gate' );
		if ( ! $parent && absint( $atts['coupon_id'] ) && self::ready() ) { $parent = self::parent_row_by_coupon( absint( $atts['coupon_id'] ) ); }
		if ( ! $parent || empty( $parent['enabled'] ) ) { return do_shortcode( (string) $content ); }
		return self::gate_form( $page_id, $parent );
	}

	public static function filter_gated_content( $content ) {
		if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) { return $content; }
		$page_id = get_the_ID();
		$parent = self::gate_parent_for_page( $page_id );
		if ( ! $parent || self::has_gate_grant( $page_id ) ) { return $content; }
		return self::gate_form( $page_id, $parent );
	}

	private static function gate_parent_for_page( $page_id ) {
		if ( ! self::ready() ) {
			$parent_coupon_id = absint( get_post_meta( $page_id, '_bzj_wc_cc_gate_parent', true ) );
			if ( $parent_coupon_id ) { return array( 'enabled' => 1, 'gate_message' => get_post_meta( $page_id, '_bzj_wc_cc_gate_message', true ), 'gate_unlock_days' => (int) get_post_meta( $page_id, '_bzj_wc_cc_gate_days', true ), 'wc_coupon_id' => $parent_coupon_id ); }
			return null;
		}
		$parents = self::rows( 'SELECT * FROM iapd_wc_cc_parents WHERE enabled=1 AND gated_post_ids IS NOT NULL AND gated_post_ids<>\'\'' );
		foreach ( $parents as $parent ) {
			$ids = array_map( 'absint', explode( ',', (string) $parent['gated_post_ids'] ) );
			if ( in_array( (int) $page_id, $ids, true ) ) { return $parent; }
		}
		return null;
	}

	private static function gate_form( $page_id, $parent ) {
		$message = ! empty( $parent['gate_message'] ) ? wp_kses_post( $parent['gate_message'] ) : 'Enter your service-card code to access this content.';
		$html = '<div class="bzj-child-code-gate"><p>' . $message . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="bzj_wc_cc_unlock"><input type="hidden" name="page_id" value="' . (int) $page_id . '"><input type="hidden" name="coupon_id" value="' . (int) ( isset( $parent['wc_coupon_id'] ) ? $parent['wc_coupon_id'] : 0 ) . '">';
		$html .= wp_nonce_field( 'bzj_wc_cc_unlock_' . (int) $page_id . '_' . (int) ( isset( $parent['wc_coupon_id'] ) ? $parent['wc_coupon_id'] : 0 ), '_wpnonce', true, false );
		$html .= '<label for="bzj_cc_gate_code">Service-card code</label> <input id="bzj_cc_gate_code" name="child_code" type="text" required autocomplete="off"> <button type="submit">Unlock content</button></form></div>';
		return $html;
	}

	public static function handle_gate_unlock() {
		$page_id = isset( $_POST['page_id'] ) ? absint( $_POST['page_id'] ) : 0;
		$requested_coupon_id = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0;
		if ( ! $page_id || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bzj_wc_cc_unlock_' . $page_id . '_' . $requested_coupon_id ) ) { wp_die( 'Invalid access request.' ); }
		$parent = self::gate_parent_for_page( $page_id );
		if ( ! $parent && $requested_coupon_id && self::ready() ) { $parent = self::parent_row_by_coupon( $requested_coupon_id ); }
		$code = isset( $_POST['child_code'] ) ? sanitize_text_field( wp_unslash( $_POST['child_code'] ) ) : '';
		$row = $code ? self::code_row( $code ) : null;
		$gate_valid = (bool) apply_filters( 'bzj_wc_cc_gate_code_valid', (bool) ( $parent && $row && (int) $row['parent_id'] === (int) $parent['id'] && ! empty( $row['parent_enabled'] ) && 'disabled' !== $row['status'] && ( (int) $row['max_uses'] === 0 || (int) $row['usage_count'] + (int) $row['reserved_count'] < (int) $row['max_uses'] ) ), $row, $page_id );
		if ( ! $gate_valid ) {
			wp_safe_redirect( add_query_arg( 'bzj_gate', 'invalid', get_permalink( $page_id ) ) ); exit;
		}
		if ( ! empty( $parent['gate_consume_use'] ) ) {
			$db = self::db(); $db->begin_transaction();
			try {
				self::row( 'SELECT id FROM iapd_wc_cc_parents WHERE id=? FOR UPDATE', array( (int) $row['parent_id'] ) );
				if ( ! empty( $parent['gate_consume_use'] ) ) {
					$gate_coupon = new WC_Coupon( (int) $row['wc_coupon_id'] );
					$global_limit = $gate_coupon->get_id() ? (int) $gate_coupon->get_usage_limit() : 0;
					$per_user_limit = $gate_coupon->get_id() ? (int) $gate_coupon->get_usage_limit_per_user() : 0;
					if ( $global_limit > 0 && (int) $gate_coupon->get_usage_count() + self::reserved_for_parent( (int) $row['parent_id'] ) >= $global_limit ) { throw new RuntimeException( 'Parent coupon usage limit reached.' ); }
					if ( $per_user_limit > 0 && get_current_user_id() && self::parent_used_by_customer( $gate_coupon, get_current_user_id(), '' ) + self::reserved_for_customer( (int) $row['parent_id'], get_current_user_id(), '' ) >= $per_user_limit ) { throw new RuntimeException( 'Customer coupon usage limit reached.' ); }
				}
				$locked = self::row( 'SELECT * FROM iapd_wc_cc_codes WHERE id=? FOR UPDATE', array( (int) $row['id'] ) );
				if ( ! $locked || 'disabled' === $locked['status'] || ( (int) $locked['max_uses'] > 0 && (int) $locked['usage_count'] + (int) $locked['reserved_count'] >= (int) $locked['max_uses'] ) ) { throw new RuntimeException( 'Code unavailable.' ); }
				self::query( 'UPDATE iapd_wc_cc_codes SET usage_count=usage_count+1,first_used_at=COALESCE(first_used_at,UTC_TIMESTAMP()),last_used_at=UTC_TIMESTAMP(),status=IF(max_uses>0 AND usage_count+1>=max_uses,\'used\',\'available\') WHERE id=?', array( (int) $row['id'] ) );
				$key = wp_generate_uuid4(); $now = gmdate( 'Y-m-d H:i:s' );
				self::query( "INSERT INTO iapd_wc_cc_redemptions (code_id,parent_id,order_id,user_id,customer_email,channel,status,reservation_key,reserved_at,reservation_expires_at,completed_at) VALUES (?,?,0,?,?, 'content_gate','completed',?,?,?,?)", array( (int) $row['id'], (int) $row['parent_id'], get_current_user_id(), '', $key, $now, $now, $now ) );
				$db->commit();
				$gate_parent_coupon = new WC_Coupon( (int) $row['wc_coupon_id'] );
				if ( $gate_parent_coupon->get_id() ) { $gate_parent_coupon->increase_usage_count( get_current_user_id() ); }
			} catch ( Throwable $e ) { $db->rollback(); wp_safe_redirect( add_query_arg( 'bzj_gate', 'unavailable', get_permalink( $page_id ) ) ); exit; }
		}
		$token = bin2hex( random_bytes( 32 ) ); $expires = time() + max( 1, (int) $parent['gate_unlock_days'] ) * DAY_IN_SECONDS;
		self::query( 'INSERT INTO iapd_wc_cc_gate_grants (page_id,code_id,token_hash,expires_at,created_at) VALUES (?,?,?,?,?)', array( $page_id, (int) $row['id'], hash( 'sha256', $token ), gmdate( 'Y-m-d H:i:s', $expires ), gmdate( 'Y-m-d H:i:s' ) ) );
		do_action( 'bzj_wc_cc_gate_unlocked', $row, $page_id, $expires );
		setcookie( self::COOKIE_PREFIX . $page_id, $token, array( 'expires' => $expires, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		wp_safe_redirect( get_permalink( $page_id ) ); exit;
	}

	private static function has_gate_grant( $page_id ) {
		if ( ! self::ready() ) { return false; }
		$name = self::COOKIE_PREFIX . absint( $page_id );
		if ( empty( $_COOKIE[ $name ] ) ) { return false; }
		$hash = hash( 'sha256', sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
		return (bool) self::row( 'SELECT id FROM iapd_wc_cc_gate_grants WHERE page_id=? AND token_hash=? AND expires_at>UTC_TIMESTAMP() LIMIT 1', array( absint( $page_id ), $hash ) );
	}

	/* ---------------------------------------------------------------------
	 * CSV export, disable action, inventory summaries
	 * ------------------------------------------------------------------ */

	private static function stats( $coupon_id ) {
		$out = array( 'generated' => 0, 'available' => 0, 'used' => 0, 'disabled' => 0 );
		if ( ! self::ready() ) { return $out; }
		$parent = self::parent_row( $coupon_id ); if ( ! $parent ) { return $out; }
		$row = self::row( "SELECT COUNT(*) generated,SUM(status='available') available,SUM(status='used') used,SUM(status='disabled') disabled FROM iapd_wc_cc_codes WHERE parent_id=?", array( (int) $parent['id'] ) );
		if ( $row ) { foreach ( $out as $k => $v ) { $out[ $k ] = (int) $row[ $k ]; } }
		return $out;
	}

	private static function batches( $coupon_id ) {
		$parent = self::parent_row( $coupon_id );
		return ( $parent && self::ready() ) ? self::rows( 'SELECT * FROM iapd_wc_cc_batches WHERE parent_id=? ORDER BY id DESC LIMIT 100', array( (int) $parent['id'] ) ) : array();
	}

	private static function inventory_rows( $coupon_id ) {
		$parent = self::parent_row( $coupon_id );
		return ( $parent && self::ready() ) ? self::rows( 'SELECT id,serial_number,child_code,status,max_uses,usage_count FROM iapd_wc_cc_codes WHERE parent_id=? ORDER BY id DESC LIMIT 30', array( (int) $parent['id'] ) ) : array();
	}

	private static function redemption_rows( $coupon_id ) {
		$parent = self::parent_row( $coupon_id );
		return ( $parent && self::ready() ) ? self::rows( 'SELECT r.channel,r.order_id,r.customer_email,r.status,r.reserved_at,c.child_code FROM iapd_wc_cc_redemptions r INNER JOIN iapd_wc_cc_codes c ON c.id=r.code_id WHERE r.parent_id=? ORDER BY r.id DESC LIMIT 30', array( (int) $parent['id'] ) ) : array();
	}

	private static function csv_cell( $value ) {
		$value = (string) $value;
		if ( preg_match( '/^[\s]*[=+@\-]/', $value ) ) { $value = "'" . $value; }
		return $value;
	}

	private static function export_url( $coupon_id, $include_all = false ) {
		$args = array( 'action' => 'bzj_wc_cc_export', 'coupon_id' => absint( $coupon_id ) );
		if ( $include_all ) { $args['include_all'] = 1; }
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'bzj_wc_cc_export_' . absint( $coupon_id ) );
	}

	public static function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Permission denied.' ); }
		$coupon_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
		check_admin_referer( 'bzj_wc_cc_export_' . $coupon_id );
		if ( ! self::ready() ) { wp_die( 'IAPD database unavailable.' ); }
		$parent = self::parent_row( $coupon_id ); if ( ! $parent ) { wp_die( 'Child-code campaign not found.' ); }
		$batch_id = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0;
		$filename = 'buzzjuice-child-codes-coupon-' . $coupon_id . ( $batch_id ? '-batch-' . $batch_id : '' ) . '-' . gmdate( 'Ymd-His' ) . '.csv';
		nocache_headers(); header( 'Content-Type: text/csv; charset=utf-8' ); header( 'Content-Disposition: attachment; filename=' . $filename );
		$out = fopen( 'php://output', 'w' ); fwrite( $out, "\xEF\xBB\xBF" ); self::audit( 'csv_exported', $coupon_id, 0, $batch_id, empty( $_GET['include_all'] ) ? 'Available codes export' : 'Full inventory export' );
		fputcsv( $out, array( 'serial_number', 'parent_coupon', 'child_code', 'campaign', 'batch_code', 'distributor', 'batch_notes', 'status', 'max_uses', 'usage_count', 'qr_payload' ) );
		$sql = 'SELECT c.serial_number,c.child_code,c.status,c.max_uses,c.usage_count,b.batch_code,b.distributor,b.notes,p.parent_code,p.campaign_name FROM iapd_wc_cc_codes c INNER JOIN iapd_wc_cc_batches b ON b.id=c.batch_id INNER JOIN iapd_wc_cc_parents p ON p.id=c.parent_id WHERE c.parent_id=?';
		$params = array( (int) $parent['id'] );
		if ( $batch_id ) { $sql .= ' AND c.batch_id=?'; $params[] = $batch_id; }
		if ( empty( $_GET['include_all'] ) ) { $sql .= " AND c.status='available'"; }
		$sql .= ' ORDER BY c.serial_number ASC';
		$stmt = self::query( $sql, $params ); $result = $stmt->get_result();
		if ( $result ) { while ( $r = $result->fetch_assoc() ) {
			$serial = str_pad( (string) $r['serial_number'], 7, '0', STR_PAD_LEFT );
			fputcsv( $out, array( self::csv_cell( $serial ), self::csv_cell( $r['parent_code'] ), self::csv_cell( $r['child_code'] ), self::csv_cell( $r['campaign_name'] ), self::csv_cell( $r['batch_code'] ), self::csv_cell( $r['distributor'] ), self::csv_cell( $r['notes'] ), self::csv_cell( $r['status'] ), self::csv_cell( $r['max_uses'] ), self::csv_cell( $r['usage_count'] ), self::csv_cell( $r['child_code'] ) ) );
		} }
		$stmt->close(); fclose( $out ); exit;
	}

	public static function disable_one_code() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Permission denied.' ); }
		$coupon_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
		$code_id = isset( $_GET['code_id'] ) ? absint( $_GET['code_id'] ) : 0;
		check_admin_referer( 'bzj_wc_cc_disable_one_' . $coupon_id );
		$parent = self::parent_row( $coupon_id );
		if ( $parent && $code_id && self::ready() ) { self::query( "UPDATE iapd_wc_cc_codes SET status='disabled' WHERE id=? AND parent_id=? AND status='available'", array( $code_id, (int) $parent['id'] ) ); self::audit( 'code_disabled', $coupon_id, $code_id ); }
		wp_safe_redirect( get_edit_post_link( $coupon_id, 'url' ) ); exit;
	}

	public static function disable_codes() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Permission denied.' ); }
		$coupon_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
		check_admin_referer( 'bzj_wc_cc_disable_' . $coupon_id );
		if ( self::ready() ) {
			$parent = self::parent_row( $coupon_id );
			if ( $parent ) { $changed = self::query( "UPDATE iapd_wc_cc_codes SET status='disabled' WHERE parent_id=? AND status='available'", array( (int) $parent['id'] ) ); $count = $changed->affected_rows; $changed->close(); self::audit( 'available_codes_disabled', $coupon_id, 0, 0, 'Count: ' . $count ); }
		}
		wp_safe_redirect( get_edit_post_link( $coupon_id, 'url' ) ); exit;
	}

	/* ---------------------------------------------------------------------
	 * Addon discovery contract
	 * ------------------------------------------------------------------ */

	private static function load_addons() {
		if ( self::$addon_files_loaded || ! defined( 'WPMU_PLUGIN_DIR' ) ) { return; }
		self::$addon_files_loaded = true;
		$pattern = trailingslashit( WPMU_PLUGIN_DIR ) . 'bzj-wc_coupons-child_codes-addon_*.php';
		$files = glob( $pattern );
		if ( ! is_array( $files ) ) { return; }
		foreach ( $files as $file ) {
			if ( realpath( $file ) === realpath( __FILE__ ) ) { continue; }
			require_once $file;
		}
	}

	/**
	 * Addons may register coupon-editor panels through the `bzj_wc_cc_addon_tabs` filter.
	 * Return: [ 'my_addon' => [ 'label' => 'My Addon', 'render' => callable ] ].
	 * Addons own dependency checks, persistence, validation and all integration behaviour.
	 */
}

BZJ_WC_Coupon_Child_Codes::init();
