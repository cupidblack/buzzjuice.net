<?php
/**
 * Plugin Name: BZJ IAPD WooCommerce Child Coupons
 * Description: Unique child codes for WooCommerce coupons: generation, redemption, service-card CSV export, myCred points and content gating. Stored in koware_iapd.
 * Version:     2.0.0
 * Requires PHP: 7.4
 * Author:      Buzzjuice / Koware
 *
 * Install as: wp-content/mu-plugins/bzj-iapd-woocommerce-child-coupons.php
 *
 * Optional wp-config.php constants:
 *   BZJ_CC_DB_HELPER  Absolute path to db_helpers.php (default: ABSPATH . 'shared/db_helpers.php').
 *   BZJ_CC_DB_NAME    Required IAPD database name (default: koware_iapd).
 *
 * Model: one campaign row per parent coupon, one indexed row per child code, and one
 * redemption row per use. Every change to usage happens inside a transaction that first
 * locks the campaign row, so limits cannot be oversold and lock order is always
 * campaign -> code -> redemption.
 */

defined( 'ABSPATH' ) || exit;

// Guard with a constant: PHP declares the class at compile time, so class_exists() would always be true here.
if ( defined( 'BZJ_CC_LOADED' ) ) {
	return;
}
define( 'BZJ_CC_LOADED', true );

final class BZJ_Child_Codes {

	const SCHEMA      = '2.0.0';
	const OPT_SCHEMA  = 'bzj_cc_schema';
	const SLUG        = 'bzj-child-codes';
	const CHARSET     = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const CHUNK       = 1000;
	const MAX_BATCH   = 100000;
	const HOLD_MIN    = 60;          // Minutes a pending order holds a code.
	const HOLD_ONHOLD = 43200;       // Minutes an on-hold (e.g. bank transfer) order holds it.
	const REF         = 'bzj_child_code';
	const REF_UNDO    = 'bzj_child_code_reversal';

	private static $conn      = null;   // null = not tried, false = failed.
	private static $db_error  = '';
	private static $cache     = array();
	private static $reasons   = array();
	private static $resolving = false;

	/* =====================================================================
	 * 1. HOOKS
	 * =================================================================== */

	public static function init() {
		$c = __CLASS__;

		add_action( 'admin_menu', array( $c, 'admin_menu' ), 999 );
		add_action( 'admin_notices', array( $c, 'admin_notices' ) );

		foreach ( array( 'install', 'export', 'bulk', 'batch_disable', 'retry_points' ) as $a ) {
			add_action( 'admin_post_bzj_cc_' . $a, array( $c, 'handle_' . $a ) );
		}

		// Coupon editor.
		add_filter( 'woocommerce_coupon_data_tabs', array( $c, 'coupon_tab' ) );
		add_action( 'woocommerce_coupon_data_panels', array( $c, 'coupon_panel' ), 10, 2 );
		add_action( 'woocommerce_coupon_options_save', array( $c, 'save_coupon' ), 20, 2 );
		add_action( 'wp_ajax_bzj_cc_generate', array( $c, 'ajax_generate' ) );
		add_action( 'wp_ajax_bzj_cc_search_content', array( $c, 'ajax_search_content' ) );
		add_action( 'before_delete_post', array( $c, 'on_delete_post' ) );

		// Redemption.
		add_filter( 'woocommerce_get_shop_coupon_data', array( $c, 'virtual_coupon' ), 20, 3 );
		add_filter( 'woocommerce_coupon_is_valid', array( $c, 'coupon_is_valid' ), 100, 3 );
		add_filter( 'woocommerce_coupon_error', array( $c, 'coupon_error' ), 100, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( $c, 'classic_checkout' ), 5, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $c, 'blocks_checkout' ), 5, 1 );
		add_action( 'woocommerce_before_pay_action', array( $c, 'pay_page' ), 5, 1 );
		add_action( 'template_redirect', array( $c, 'link_apply' ), 5 );
		add_action( 'woocommerce_add_to_cart', array( $c, 'apply_pending_code' ), 100, 0 );

		// Order lifecycle.
		add_action( 'woocommerce_payment_complete', array( $c, 'commit_order' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( $c, 'commit_order' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $c, 'commit_order' ), 20 );
		add_action( 'woocommerce_order_status_on-hold', array( $c, 'extend_holds' ), 20 );
		add_action( 'woocommerce_order_status_cancelled', array( $c, 'cancel_order' ), 20 );
		add_action( 'woocommerce_order_status_failed', array( $c, 'release_order' ), 20 );
		add_action( 'woocommerce_trash_order', array( $c, 'release_order' ), 20 );
		add_action( 'woocommerce_before_delete_order', array( $c, 'release_order' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( $c, 'refund_order' ), 20 );

		// Points form and content gates (hooked even if IAPD is down: gates stay locked).
		add_shortcode( 'bzj_redeem_code', array( $c, 'redeem_shortcode' ) );
		add_shortcode( 'bzj_iapd_redeem_code', array( $c, 'redeem_shortcode' ) );
		add_shortcode( 'bzj_content_gate', array( $c, 'gate_shortcode' ) );
		add_action( 'admin_post_bzj_cc_redeem', array( $c, 'handle_redeem' ) );
		add_action( 'admin_post_bzj_cc_unlock', array( $c, 'handle_unlock' ) );
		add_action( 'admin_post_nopriv_bzj_cc_unlock', array( $c, 'handle_unlock' ) );
		add_filter( 'the_content', array( $c, 'gate_content' ), 999 );
		add_filter( 'get_the_excerpt', array( $c, 'gate_excerpt' ), 999, 2 );
		add_action( 'template_redirect', array( $c, 'gate_nocache' ) );
		add_action( 'rest_api_init', array( $c, 'rest_init' ) );
	}

	/* =====================================================================
	 * 2. IAPD DATABASE
	 * =================================================================== */

	private static function db() {
		if ( null !== self::$conn ) {
			return self::$conn ? self::$conn : null;
		}
		self::$conn = false;

		try {
			if ( ! function_exists( 'get_iapd_db_conn' ) ) {
				$helper = defined( 'BZJ_CC_DB_HELPER' ) ? BZJ_CC_DB_HELPER : ABSPATH . 'shared/db_helpers.php';
				if ( ! is_readable( $helper ) ) {
					throw new RuntimeException( 'db_helpers.php not found at ' . $helper );
				}
				// The helper calls exit() if its .env is missing, so check first (same path it uses).
				$env = dirname( dirname( $helper ), 3 ) . '/.env';
				if ( ! defined( 'DB_HELPERS_ENV_LOADED' ) && ! is_readable( $env ) ) {
					throw new RuntimeException( 'The .env file used by db_helpers.php is not readable.' );
				}
				require_once $helper;
			}
			if ( ! function_exists( 'get_iapd_db_conn' ) ) {
				throw new RuntimeException( 'get_iapd_db_conn() is not defined.' );
			}
			$conn = get_iapd_db_conn();
			if ( ! $conn instanceof mysqli || $conn->connect_errno ) {
				throw new RuntimeException( 'Cannot connect to the IAPD database.' );
			}
			$res  = $conn->query( 'SELECT DATABASE()' );
			$name = $res ? (string) $res->fetch_row()[0] : '';
			$want = defined( 'BZJ_CC_DB_NAME' ) ? BZJ_CC_DB_NAME : 'koware_iapd';
			if ( $name !== $want ) {
				throw new RuntimeException( sprintf( 'IAPD connection uses "%s" but "%s" is required.', $name, $want ) );
			}
			self::$conn = $conn;
		} catch ( Throwable $e ) {
			self::$db_error = $e->getMessage();
			self::log( $e->getMessage() );
		}

		return self::$conn ? self::$conn : null;
	}

	private static function ready() {
		return get_option( self::OPT_SCHEMA ) === self::SCHEMA && null !== self::db();
	}

	/** Prepared statement. Throws on any failure. */
	private static function q( $sql, array $params = array() ) {
		$db = self::db();
		if ( ! $db ) {
			throw new RuntimeException( 'IAPD database unavailable.' );
		}
		$stmt = $db->prepare( $sql );
		if ( ! $stmt ) {
			throw new RuntimeException( 'SQL prepare: ' . $db->error );
		}
		if ( $params ) {
			$types = '';
			foreach ( $params as $p ) {
				$types .= is_int( $p ) ? 'i' : ( is_float( $p ) ? 'd' : 's' );
			}
			$params = array_values( $params );
			$stmt->bind_param( $types, ...$params );
		}
		if ( ! $stmt->execute() ) {
			throw new RuntimeException( 'SQL execute: ' . $stmt->error );
		}
		return $stmt;
	}

	private static function rows( $sql, array $p = array() ) {
		$stmt = self::q( $sql, $p );
		$res  = $stmt->get_result();
		$out  = $res ? $res->fetch_all( MYSQLI_ASSOC ) : array();
		$stmt->close();
		return $out;
	}

	private static function row( $sql, array $p = array() ) {
		$r = self::rows( $sql, $p );
		return $r ? $r[0] : null;
	}

	private static function val( $sql, array $p = array() ) {
		$r = self::row( $sql, $p );
		return $r ? reset( $r ) : null;
	}

	private static function run( $sql, array $p = array() ) {
		$stmt = self::q( $sql, $p );
		$n    = $stmt->affected_rows;
		$stmt->close();
		return $n;
	}

	private static function tx( callable $fn ) {
		$db = self::db();
		if ( ! $db || ! $db->begin_transaction() ) {
			throw new RuntimeException( 'Cannot start an IAPD transaction.' );
		}
		try {
			$out = $fn();
			if ( ! $db->commit() ) {
				throw new RuntimeException( 'IAPD commit failed.' );
			}
			return $out;
		} catch ( Throwable $e ) {
			$db->rollback();
			throw $e;
		}
	}

	private static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	private static function log( $msg ) {
		error_log( '[BZJ child codes] ' . $msg );
	}

	private static function audit( $action, $coupon_id = 0, $details = '' ) {
		try {
			self::run(
				'INSERT INTO iapd_cc_audit (action, coupon_id, user_id, details, created_at) VALUES (?,?,?,?,?)',
				array( $action, (int) $coupon_id, (int) get_current_user_id(), (string) $details, self::now() )
			);
		} catch ( Throwable $e ) {
			self::log( 'Audit failed: ' . $e->getMessage() );
		}
	}

	private static function schema() {
		$end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
		return array(
			"CREATE TABLE IF NOT EXISTS iapd_cc_campaigns (
				coupon_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
				parent_code VARCHAR(100) NOT NULL,
				name VARCHAR(191) NOT NULL DEFAULT '',
				enabled TINYINT NOT NULL DEFAULT 0,
				mode VARCHAR(20) NOT NULL DEFAULT 'checkout',
				format VARCHAR(12) NOT NULL DEFAULT 'suffix',
				code_length SMALLINT UNSIGNED NOT NULL DEFAULT 7,
				sep VARCHAR(5) NOT NULL DEFAULT '-',
				charset VARCHAR(64) NOT NULL,
				max_uses INT UNSIGNED NOT NULL DEFAULT 1,
				stacking TINYINT NOT NULL DEFAULT 0,
				refund_policy VARCHAR(10) NOT NULL DEFAULT 'keep',
				points_type VARCHAR(60) NOT NULL DEFAULT '',
				points_op VARCHAR(6) NOT NULL DEFAULT 'credit',
				points_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
				points_entry VARCHAR(191) NOT NULL DEFAULT '',
				points_reverse TINYINT NOT NULL DEFAULT 0,
				qr_url VARCHAR(255) NOT NULL DEFAULT '',
				baseline_uses INT UNSIGNED NOT NULL DEFAULT 0,
				redeemed_count INT UNSIGNED NOT NULL DEFAULT 0,
				next_serial BIGINT UNSIGNED NOT NULL DEFAULT 1,
				updated_at DATETIME NOT NULL
			)" . $end,
			"CREATE TABLE IF NOT EXISTS iapd_cc_batches (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				coupon_id BIGINT UNSIGNED NOT NULL,
				requested INT UNSIGNED NOT NULL,
				generated INT UNSIGNED NOT NULL DEFAULT 0,
				max_uses INT UNSIGNED NOT NULL DEFAULT 1,
				expires_at DATETIME NULL,
				distributor VARCHAR(191) NOT NULL DEFAULT '',
				notes VARCHAR(255) NOT NULL DEFAULT '',
				created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				KEY idx_coupon (coupon_id)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS iapd_cc_codes (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				coupon_id BIGINT UNSIGNED NOT NULL,
				batch_id BIGINT UNSIGNED NOT NULL,
				code VARCHAR(100) NOT NULL,
				code_key VARCHAR(100) NOT NULL,
				serial BIGINT UNSIGNED NOT NULL,
				status VARCHAR(10) NOT NULL DEFAULT 'active',
				max_uses INT UNSIGNED NOT NULL DEFAULT 1,
				use_count INT UNSIGNED NOT NULL DEFAULT 0,
				expires_at DATETIME NULL,
				exported_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				last_used_at DATETIME NULL,
				UNIQUE KEY uniq_code (code_key),
				UNIQUE KEY uniq_serial (coupon_id, serial),
				KEY idx_coupon_id (coupon_id, id),
				KEY idx_batch (batch_id)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS iapd_cc_redemptions (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				code_id BIGINT UNSIGNED NOT NULL,
				coupon_id BIGINT UNSIGNED NOT NULL,
				channel VARCHAR(10) NOT NULL,
				order_id BIGINT UNSIGNED NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				email VARCHAR(191) NOT NULL DEFAULT '',
				status VARCHAR(10) NOT NULL,
				expires_at DATETIME NULL,
				points_status VARCHAR(12) NOT NULL DEFAULT 'none',
				points_type VARCHAR(60) NOT NULL DEFAULT '',
				points_op VARCHAR(6) NOT NULL DEFAULT '',
				points_amount DECIMAL(20,6) NOT NULL DEFAULT 0,
				points_error VARCHAR(255) NOT NULL DEFAULT '',
				points_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				UNIQUE KEY uniq_code_order (code_id, order_id),
				KEY idx_code_status (code_id, status),
				KEY idx_coupon_status (coupon_id, status, expires_at),
				KEY idx_order (order_id),
				KEY idx_user (user_id),
				KEY idx_points (points_status)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS iapd_cc_audit (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				action VARCHAR(40) NOT NULL,
				coupon_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				details TEXT NOT NULL,
				created_at DATETIME NOT NULL,
				KEY idx_coupon (coupon_id)
			)" . $end,
		);
	}

	public static function handle_install() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Permission denied.', 403 );
		}
		check_admin_referer( 'bzj_cc_install' );
		try {
			foreach ( self::schema() as $sql ) {
				self::run( $sql );
			}
			update_option( self::OPT_SCHEMA, self::SCHEMA );
			self::audit( 'schema_installed', 0, self::SCHEMA );
			self::back( 'Database tables installed.' );
		} catch ( Throwable $e ) {
			self::back( 'Installation failed: ' . $e->getMessage(), true );
		}
	}

	/* =====================================================================
	 * 3. LOOKUPS
	 * =================================================================== */

	private static function key( $code ) {
		$code = trim( (string) $code );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $code, 'UTF-8' ) : strtolower( $code );
	}

	private static function campaign( $coupon_id ) {
		return self::row( 'SELECT * FROM iapd_cc_campaigns WHERE coupon_id = ?', array( (int) $coupon_id ) );
	}

	/** Child code joined with its campaign, or null. */
	private static function find( $code, $fresh = false ) {
		$key = self::key( $code );
		if ( '' === $key || strlen( $key ) > 100 || ! self::ready() ) {
			return null;
		}
		if ( $fresh || ! array_key_exists( $key, self::$cache ) ) {
			try {
				self::$cache[ $key ] = self::row(
					'SELECT c.id, c.coupon_id, c.code, c.serial, c.status, c.max_uses, c.use_count, c.expires_at,
					        p.enabled, p.mode, p.stacking, p.baseline_uses, p.redeemed_count, p.refund_policy,
					        p.points_type, p.points_op, p.points_amount, p.points_entry
					 FROM iapd_cc_codes c
					 INNER JOIN iapd_cc_campaigns p ON p.coupon_id = c.coupon_id
					 WHERE c.code_key = ?',
					array( $key )
				);
			} catch ( Throwable $e ) {
				self::log( $e->getMessage() );
				return null;
			}
		}
		return self::$cache[ $key ];
	}

	private static function has_codes( $coupon_id ) {
		if ( self::ready() ) {
			try {
				return (int) self::val( 'SELECT next_serial FROM iapd_cc_campaigns WHERE coupon_id = ?', array( (int) $coupon_id ) ) > 1;
			} catch ( Throwable $e ) {
				self::log( $e->getMessage() );
			}
		}
		return (bool) get_post_meta( $coupon_id, '_bzj_cc_has_codes', true );
	}

	/** The real parent coupon, bypassing our virtual resolution. */
	private static function parent_coupon( $coupon_id ) {
		self::$resolving = true;
		try {
			$coupon = new WC_Coupon( (int) $coupon_id );
		} finally {
			self::$resolving = false;
		}
		return $coupon;
	}

	/* =====================================================================
	 * 4. COUPON EDITOR
	 * =================================================================== */

	public static function coupon_tab( $tabs ) {
		$tabs['bzj_cc'] = array(
			'label'  => 'Child codes',
			'target' => 'bzj_cc_panel',
			'class'  => array(),
		);
		return $tabs;
	}

	private static function defaults() {
		return array(
			'enabled' => 0, 'name' => '', 'mode' => 'checkout', 'format' => 'suffix', 'code_length' => 7,
			'sep' => '-', 'charset' => self::CHARSET, 'max_uses' => 1, 'stacking' => 0, 'refund_policy' => 'keep',
			'points_type' => '', 'points_op' => 'credit', 'points_amount' => 0, 'points_entry' => '',
			'points_reverse' => 0, 'qr_url' => '',
		);
	}

	private static function gate_config( $coupon_id ) {
		$cfg = get_post_meta( $coupon_id, '_bzj_cc_gate_cfg', true );
		return array_merge(
			array( 'message' => 'This content needs an access code.', 'days' => 30, 'consume' => 1 ),
			is_array( $cfg ) ? $cfg : array()
		);
	}

	public static function coupon_panel( $coupon_id, $coupon ) {
		echo '<div id="bzj_cc_panel" class="panel woocommerce_options_panel">';

		if ( ! self::ready() ) {
			printf(
				'<p>Child codes are unavailable: %s</p></div>',
				self::$db_error
					? esc_html( self::$db_error )
					: 'the database tables are not installed yet. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Install them</a>.'
			);
			return;
		}

		try {
			$row     = self::campaign( $coupon_id );
			$v       = array_merge( self::defaults(), $row ? $row : array() );
			$stats   = self::stats( $coupon_id );
			$batches = self::rows( 'SELECT * FROM iapd_cc_batches WHERE coupon_id = ? ORDER BY id DESC LIMIT 20', array( (int) $coupon_id ) );
		} catch ( Throwable $e ) {
			echo '<p>' . esc_html( $e->getMessage() ) . '</p></div>';
			return;
		}

		$check = function ( $key, $label, $value, $desc ) {
			woocommerce_wp_checkbox( array(
				'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label,
				'value' => $value ? 'yes' : 'no', 'description' => $desc,
			) );
		};
		$text = function ( $key, $label, $value, $desc = '', $type = 'text', $attrs = array() ) {
			woocommerce_wp_text_input( array(
				'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label, 'value' => (string) $value,
				'description' => $desc, 'desc_tip' => false, 'type' => $type, 'custom_attributes' => $attrs,
				'data_type' => '',
			) );
		};
		$select = function ( $key, $label, $value, $options ) {
			woocommerce_wp_select( array(
				'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label,
				'value' => $value, 'options' => $options,
			) );
		};

		wp_nonce_field( 'bzj_cc_save', 'bzj_cc_nonce' );

		echo '<div class="options_group">';
		$check( 'enabled', 'Enable child codes', $v['enabled'], 'Once codes exist the parent code alone is permanently refused.' );
		$text( 'name', 'Campaign name', $v['name'] );
		$select( 'mode', 'Codes are used for', $v['mode'], array(
			'checkout'        => 'Checkout discount',
			'checkout_points' => 'Checkout discount + points',
			'points'          => 'Points only (shortcode form)',
			'access'          => 'Content access only',
		) );
		$select( 'format', 'Arrangement', $v['format'], array(
			'suffix'      => 'Suffix: A1B2-XXXXXXX',
			'prefix'      => 'Prefix: XXXXXXX-A1B2',
			'independent' => 'Independent: XXXXXXX',
		) );
		$text( 'sep', 'Separator', $v['sep'], 'Up to 5 of - _ . ~ (leave empty for gapless).', 'text', array( 'maxlength' => 5 ) );
		$text( 'code_length', 'Random length', $v['code_length'], '', 'number', array( 'min' => 4, 'max' => 32 ) );
		$text( 'charset', 'Characters', $v['charset'], 'Letters and digits. Codes are not case sensitive.' );
		$text( 'max_uses', 'Uses per code', $v['max_uses'], '0 = unlimited.', 'number', array( 'min' => 0 ) );
		$check( 'stacking', 'Allow stacking', $v['stacking'], 'Allow several codes of this coupon in one order.' );
		$select( 'refund_policy', 'Refund or cancel after payment', $v['refund_policy'], array(
			'keep'    => 'Code stays used (recommended for printed cards)',
			'restore' => 'Give the use back',
		) );
		$text( 'qr_url', 'QR link page', $v['qr_url'], 'Optional page URL. The export adds ?bzj_code=CODE for QR printing.', 'url' );
		echo '</div>';

		echo '<div class="options_group">';
		$types = array( '' => 'No points' );
		if ( function_exists( 'mycred_get_types' ) ) {
			$types += (array) mycred_get_types( true );
		} elseif ( $v['points_type'] ) {
			$types[ $v['points_type'] ] = $v['points_type'] . ' (myCred inactive)';
		}
		$select( 'points_type', 'myCred point type', $v['points_type'], $types );
		$select( 'points_op', 'Points operation', $v['points_op'], array( 'credit' => 'Credit the user', 'debit' => 'Debit the user' ) );
		$text( 'points_amount', 'Points amount', (float) $v['points_amount'], '', 'number', array( 'min' => 0, 'step' => 'any' ) );
		$text( 'points_entry', 'Points log entry', $v['points_entry'] );
		$check( 'points_reverse', 'Reverse on refund', $v['points_reverse'], 'Undo the points if the order is refunded or cancelled.' );
		echo '</div>';

		$cfg   = self::gate_config( $coupon_id );
		$gated = array_map( 'absint', (array) get_post_meta( $coupon_id, '_bzj_cc_gate_posts', true ) );
		echo '<div class="options_group">';
		echo '<p class="form-field"><label>Gated content</label><select class="wc-product-search" multiple style="width:50%" name="bzj_cc[gate_posts][]" data-action="bzj_cc_search_content" data-placeholder="Search pages, posts, courses&hellip;" data-minimum_input_length="2">';
		foreach ( array_filter( $gated ) as $pid ) {
			if ( get_post( $pid ) ) {
				printf( '<option value="%d" selected>%s</option>', $pid, esc_html( self::post_label( $pid ) ) );
			}
		}
		echo '</select></p>';
		$text( 'gate_message', 'Gate message', $cfg['message'] );
		$text( 'gate_days', 'Access lasts (days)', $cfg['days'], '', 'number', array( 'min' => 1, 'max' => 3650 ) );
		$check( 'gate_consume', 'Unlocking uses the code', $cfg['consume'], 'Otherwise a valid code unlocks without using up a use.' );
		echo '</div>';

		echo '<div class="options_group">';
		$text( 'generate', 'Generate new codes', '', 'Number to create when you save this coupon.', 'number', array( 'min' => 0, 'max' => self::MAX_BATCH ) );
		$text( 'batch_max_uses', 'Uses for this batch', '', 'Empty = the value above.', 'number', array( 'min' => 0 ) );
		$text( 'batch_expires', 'Batch expiry', '', 'Optional. The coupon expiry still applies.', 'date' );
		$text( 'distributor', 'Distributor / outlet', '' );
		$text( 'notes', 'Batch notes', '' );
		echo '</div>';

		echo '<div class="options_group" style="padding:0 12px 12px">';
		printf(
			'<p>Generated: <b>%d</b> &nbsp; Available: <b>%d</b> &nbsp; Used up: <b>%d</b> &nbsp; Disabled: <b>%d</b></p>',
			$stats['total'], $stats['available'], $stats['used'], $stats['disabled']
		);

		$pending = array();
		foreach ( $batches as $b ) {
			if ( (int) $b['generated'] < (int) $b['requested'] ) {
				$pending[] = array( 'id' => (int) $b['id'], 'requested' => (int) $b['requested'] );
			}
		}
		if ( $pending ) {
			echo '<p><progress id="bzj_cc_bar" max="100" value="0" style="width:300px"></progress> <span id="bzj_cc_msg">Generating&hellip; keep this page open.</span></p>';
		}

		if ( $stats['total'] ) {
			echo '<p><a class="button button-primary" href="' . esc_url( self::export_url( $coupon_id, 0, 'new' ) ) . '">Export new codes for printing</a> ';
			echo '<a class="button" href="' . esc_url( self::export_url( $coupon_id, 0, 'available' ) ) . '">Reprint all available</a> ';
			echo '<a class="button" href="' . esc_url( self::export_url( $coupon_id, 0, 'all', 'full' ) ) . '">Full inventory</a> ';
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . (int) $coupon_id ) ) . '">Manage codes</a></p>';
		}

		if ( $batches ) {
			echo '<table class="widefat striped"><thead><tr><th>Batch</th><th>Codes</th><th>Distributor</th><th>Expires (UTC)</th><th></th></tr></thead><tbody>';
			foreach ( $batches as $b ) {
				printf(
					'<tr><td>%d</td><td>%d / %d</td><td>%s</td><td>%s</td><td><a href="%s">Export</a></td></tr>',
					(int) $b['id'], (int) $b['generated'], (int) $b['requested'], esc_html( $b['distributor'] ),
					esc_html( (string) $b['expires_at'] ), esc_url( self::export_url( $coupon_id, (int) $b['id'], 'available' ) )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';

		if ( $pending ) {
			?>
			<script>
			jQuery(function ($) {
				var queue = <?php echo wp_json_encode( $pending ); ?>;
				var nonce = <?php echo wp_json_encode( wp_create_nonce( 'bzj_cc_generate' ) ); ?>;
				function next() {
					if (!queue.length) {
						$('#bzj_cc_msg').text('Done. Reload the page to export.');
						$('#bzj_cc_bar').val(100);
						return;
					}
					$.post(ajaxurl, {action: 'bzj_cc_generate', nonce: nonce, batch_id: queue[0].id})
						.done(function (r) {
							if (!r.success) { $('#bzj_cc_msg').text(r.data); return; }
							$('#bzj_cc_bar').val(100 * r.data.generated / r.data.requested);
							$('#bzj_cc_msg').text(r.data.generated + ' of ' + r.data.requested);
							if (r.data.done) { queue.shift(); }
							next();
						})
						.fail(function () { $('#bzj_cc_msg').text('Interrupted. Reload the page to resume.'); });
				}
				next();
			});
			</script>
			<?php
		}
	}

	private static function post_label( $pid ) {
		$type = get_post_type_object( get_post_type( $pid ) );
		return wp_strip_all_tags( get_the_title( $pid ) ) . ' (' . ( $type ? $type->labels->singular_name : '' ) . ' #' . $pid . ')';
	}

	public static function ajax_search_content() {
		check_ajax_referer( 'search-products', 'security' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( -1 );
		}
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'], $types['product'] );
		$found = get_posts( array(
			's'           => isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '',
			'post_type'   => array_values( $types ),
			'post_status' => array( 'publish', 'private' ),
			'numberposts' => 30,
			'fields'      => 'ids',
		) );
		$out = array();
		foreach ( $found as $pid ) {
			$out[ $pid ] = self::post_label( $pid );
		}
		wp_send_json( $out );
	}

	private static function error_notice( $msg ) {
		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			WC_Admin_Meta_Boxes::add_error( 'Child codes: ' . $msg );
		}
	}

	public static function save_coupon( $coupon_id, $coupon ) {
		if ( ! isset( $_POST['bzj_cc'], $_POST['bzj_cc_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bzj_cc_nonce'] ) ), 'bzj_cc_save' )
			|| ! current_user_can( 'manage_woocommerce' ) || ! self::ready() ) {
			return;
		}
		$in  = (array) wp_unslash( $_POST['bzj_cc'] );
		$str = function ( $k, $d = '' ) use ( $in ) {
			return isset( $in[ $k ] ) && is_scalar( $in[ $k ] ) ? sanitize_text_field( (string) $in[ $k ] ) : $d;
		};
		$one = function ( $k, array $allowed ) use ( $str ) {
			$v = $str( $k );
			return in_array( $v, $allowed, true ) ? $v : $allowed[0];
		};

		// Gates live in post meta so they stay locked if IAPD is unreachable.
		$old = array_filter( array_map( 'absint', (array) get_post_meta( $coupon_id, '_bzj_cc_gate_posts', true ) ) );
		$new = isset( $in['gate_posts'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) $in['gate_posts'] ) ) ) ) : array();
		foreach ( array_diff( $old, $new ) as $pid ) {
			delete_post_meta( $pid, '_bzj_cc_gate', $coupon_id );
		}
		foreach ( array_diff( $new, $old ) as $pid ) {
			add_post_meta( $pid, '_bzj_cc_gate', (int) $coupon_id );
		}
		update_post_meta( $coupon_id, '_bzj_cc_gate_posts', $new );
		update_post_meta( $coupon_id, '_bzj_cc_gate_cfg', array(
			'message' => $str( 'gate_message' ),
			'days'    => max( 1, min( 3650, (int) $str( 'gate_days', '30' ) ) ),
			'consume' => isset( $in['gate_consume'] ) ? 1 : 0,
		) );

		try {
			$existing = self::campaign( $coupon_id );
			$enabled  = isset( $in['enabled'] ) ? 1 : 0;
			if ( ! $existing && ! $enabled ) {
				if ( (int) $str( 'generate' ) > 0 ) {
					self::error_notice( 'tick "Enable child codes" to generate codes.' );
				}
				return;
			}

			$charset = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $str( 'charset' ) ) );
			$charset = implode( '', array_unique( str_split( $charset ) ) );
			if ( strlen( $charset ) < 8 ) {
				$charset = self::CHARSET;
			}

			$d = array(
				'coupon_id'      => (int) $coupon_id,
				'parent_code'    => strtoupper( $coupon->get_code() ),
				'name'           => substr( $str( 'name' ), 0, 190 ),
				'enabled'        => $enabled,
				'mode'           => $one( 'mode', array( 'checkout', 'checkout_points', 'points', 'access' ) ),
				'format'         => $one( 'format', array( 'suffix', 'prefix', 'independent' ) ),
				'code_length'    => max( 4, min( 32, (int) $str( 'code_length', '7' ) ) ),
				'sep'            => substr( preg_replace( '/[^\-_.~]/', '', $str( 'sep' ) ), 0, 5 ),
				'charset'        => $charset,
				'max_uses'       => max( 0, (int) $str( 'max_uses', '1' ) ),
				'stacking'       => isset( $in['stacking'] ) ? 1 : 0,
				'refund_policy'  => $one( 'refund_policy', array( 'keep', 'restore' ) ),
				'points_type'    => sanitize_key( $str( 'points_type' ) ),
				'points_op'      => $one( 'points_op', array( 'credit', 'debit' ) ),
				'points_amount'  => max( 0.0, (float) $str( 'points_amount' ) ),
				'points_entry'   => substr( $str( 'points_entry' ), 0, 190 ),
				'points_reverse' => isset( $in['points_reverse'] ) ? 1 : 0,
				'qr_url'         => substr( esc_url_raw( $str( 'qr_url' ) ), 0, 255 ),
				'updated_at'     => self::now(),
			);

			$cols    = array_keys( $d );
			$updates = array();
			foreach ( array_slice( $cols, 1 ) as $col ) {
				$updates[] = "$col = VALUES($col)";
			}
			self::run(
				'INSERT INTO iapd_cc_campaigns (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '?' ) ) . ')
				 ON DUPLICATE KEY UPDATE ' . implode( ',', $updates ),
				array_values( $d )
			);
			self::audit( 'campaign_saved', $coupon_id );

			if ( in_array( $d['mode'], array( 'points', 'checkout_points' ), true ) && ( ! $d['points_type'] || $d['points_amount'] <= 0 ) ) {
				self::error_notice( 'choose a point type and an amount above zero, or codes in this mode will not adjust points.' );
			}

			$qty = min( self::MAX_BATCH, max( 0, (int) $str( 'generate' ) ) );
			if ( ! $qty ) {
				return;
			}
			$problem = self::generation_problem( $d, $qty );
			if ( $problem ) {
				self::error_notice( $problem );
				return;
			}
			$expires = null;
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $str( 'batch_expires' ) ) ) {
				$expires = get_gmt_from_date( $str( 'batch_expires' ) . ' 23:59:59' );
			}
			$uses = '' === $str( 'batch_max_uses' ) ? $d['max_uses'] : max( 0, (int) $str( 'batch_max_uses' ) );
			self::run(
				'INSERT INTO iapd_cc_batches (coupon_id, requested, max_uses, expires_at, distributor, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)',
				array( (int) $coupon_id, $qty, $uses, $expires, substr( $str( 'distributor' ), 0, 190 ), substr( $str( 'notes' ), 0, 250 ), (int) get_current_user_id(), self::now() )
			);
			self::audit( 'batch_requested', $coupon_id, $qty . ' codes' );
		} catch ( Throwable $e ) {
			self::error_notice( $e->getMessage() );
		}
	}

	private static function generation_problem( array $c, $qty ) {
		if ( ! $c['enabled'] ) {
			return 'enable child codes before generating.';
		}
		if ( 'independent' !== $c['format'] ) {
			// Printed codes must survive WooCommerce sanitising and spreadsheet import unchanged.
			if ( ! preg_match( '/^[\p{L}\p{N}_][\p{L}\p{N}\-_.~]*$/u', $c['parent_code'] ) ) {
				return 'the parent code may contain only letters, digits, - _ . ~ (not starting with a symbol). Rename it or use independent codes.';
			}
			if ( strlen( $c['parent_code'] . $c['sep'] ) + $c['code_length'] > 100 ) {
				return 'the full code would exceed 100 characters.';
			}
		}
		// Keep at least 10,000 possible values per issued code so guessing is impractical.
		$issued = (int) self::val( 'SELECT COUNT(*) FROM iapd_cc_codes WHERE coupon_id = ?', array( (int) $c['coupon_id'] ) );
		if ( pow( strlen( $c['charset'] ), $c['code_length'] ) < 10000 * ( $issued + $qty ) ) {
			return 'increase the random length: codes would be too easy to guess for this quantity.';
		}
		return '';
	}

	/* =====================================================================
	 * 5. GENERATION (resumable, never exceeds the requested quantity)
	 * =================================================================== */

	public static function ajax_generate() {
		check_ajax_referer( 'bzj_cc_generate', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::ready() ) {
			wp_send_json_error( 'Not allowed or database unavailable.' );
		}
		try {
			wp_send_json_success( self::generate_chunk( isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0 ) );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			wp_send_json_error( $e->getMessage() );
		}
	}

	public static function generate_chunk( $batch_id ) {
		$coupon_id = (int) self::val( 'SELECT coupon_id FROM iapd_cc_batches WHERE id = ?', array( (int) $batch_id ) );
		if ( ! $coupon_id ) {
			throw new RuntimeException( 'Batch not found.' );
		}
		$coupon = self::parent_coupon( $coupon_id );

		return self::tx( function () use ( $batch_id, $coupon_id, $coupon ) {
			$c    = self::row( 'SELECT * FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( $coupon_id ) );
			$b    = self::row( 'SELECT * FROM iapd_cc_batches WHERE id = ? FOR UPDATE', array( (int) $batch_id ) );
			$want = min( self::CHUNK, (int) $b['requested'] - (int) $b['generated'] );
			$made = 0;

			if ( $want > 0 ) {
				if ( 1 === (int) $c['next_serial'] ) {
					// Uses of the parent before child codes existed still count toward its limit.
					self::run( 'UPDATE iapd_cc_campaigns SET baseline_uses = ? WHERE coupon_id = ?', array( (int) $coupon->get_usage_count( 'edit' ), $coupon_id ) );
				}
				$max  = strlen( $c['charset'] ) - 1;
				$list = array();
				while ( count( $list ) < $want ) {
					$rand = '';
					for ( $i = 0; $i < (int) $c['code_length']; $i++ ) {
						$rand .= $c['charset'][ random_int( 0, $max ) ];
					}
					if ( 'prefix' === $c['format'] ) {
						$code = $rand . $c['sep'] . $c['parent_code'];
					} elseif ( 'suffix' === $c['format'] ) {
						$code = $c['parent_code'] . $c['sep'] . $rand;
					} else {
						$code = $rand;
					}
					$list[ self::key( $code ) ] = $code;
				}

				// Drop codes that already exist as child codes or as real WooCommerce coupons.
				$keys  = array_map( 'strval', array_keys( $list ) );
				$marks = implode( ',', array_fill( 0, count( $keys ), '?' ) );
				foreach ( self::rows( "SELECT code_key FROM iapd_cc_codes WHERE code_key IN ($marks)", $keys ) as $r ) {
					unset( $list[ $r['code_key'] ] );
				}
				global $wpdb;
				$sql = "SELECT post_title FROM {$wpdb->posts} WHERE post_type = 'shop_coupon' AND post_title IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
				foreach ( $wpdb->get_col( $wpdb->prepare( $sql, $keys ) ) as $title ) {
					unset( $list[ self::key( $title ) ] );
				}

				if ( $list ) {
					$serial = (int) $c['next_serial'];
					$values = array();
					$now    = self::now();
					foreach ( $list as $key => $code ) {
						array_push( $values, $coupon_id, (int) $batch_id, $code, (string) $key, $serial++, (int) $b['max_uses'], $b['expires_at'], $now );
					}
					$made = self::run(
						'INSERT IGNORE INTO iapd_cc_codes (coupon_id, batch_id, code, code_key, serial, max_uses, expires_at, created_at) VALUES '
							. implode( ',', array_fill( 0, count( $list ), '(?,?,?,?,?,?,?,?)' ) ),
						$values
					);
					self::run( 'UPDATE iapd_cc_campaigns SET next_serial = ? WHERE coupon_id = ?', array( $serial, $coupon_id ) );
					self::run( 'UPDATE iapd_cc_batches SET generated = generated + ? WHERE id = ?', array( (int) $made, (int) $batch_id ) );
					update_post_meta( $coupon_id, '_bzj_cc_has_codes', 1 );
				}
			}

			$generated = (int) $b['generated'] + $made;
			return array(
				'generated' => $generated,
				'requested' => (int) $b['requested'],
				'done'      => $generated >= (int) $b['requested'],
			);
		} );
	}

	/* =====================================================================
	 * 6. VIRTUAL COUPON AND VALIDATION
	 * =================================================================== */

	public static function virtual_coupon( $data, $code, $object = null ) {
		if ( self::$resolving || false !== $data || ! is_string( $code ) ) {
			return $data;
		}
		$row = self::find( $code );
		if ( ! $row ) {
			return $data;
		}
		$parent = self::parent_coupon( $row['coupon_id'] );
		if ( ! $parent->get_id() || 'publish' !== get_post_status( $parent->get_id() ) ) {
			return $data;
		}
		$props = $parent->get_data();
		unset( $props['id'], $props['code'], $props['date_created'], $props['date_modified'], $props['used_by'], $props['meta_data'] );

		// This plugin enforces the limits; WooCommerce cannot for a coupon with no ID.
		$props['usage_count']          = 0;
		$props['usage_limit']          = 0;
		$props['usage_limit_per_user'] = 0;

		// Carry over custom coupon meta so other coupon extensions see the same rules.
		if ( $object instanceof WC_Coupon ) {
			$meta = array();
			foreach ( $parent->get_meta_data() as $m ) {
				$m = $m->get_data();
				if ( 0 !== strpos( $m['key'], '_bzj_cc' ) && '_used_by' !== $m['key'] ) {
					$meta[] = $m;
				}
			}
			$object->set_meta_data( $meta );
		}
		return $props;
	}

	private static function session_orders() {
		$ids = array();
		if ( function_exists( 'WC' ) && WC() && WC()->session ) {
			foreach ( array( 'order_awaiting_payment', 'store_api_draft_order' ) as $k ) {
				$id    = absint( WC()->session->get( $k ) );
				$order = $id ? wc_get_order( $id ) : null;
				if ( $order && $order->has_status( array( 'pending', 'failed', 'checkout-draft' ) ) ) {
					$ids[] = $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/** Active holds on a code, campaign or customer, ignoring the caller's own orders. */
	private static function holds( $where, array $params, array $own ) {
		$sql = "SELECT COUNT(*) FROM iapd_cc_redemptions WHERE status = 'held' AND expires_at > ? AND $where";
		if ( $own ) {
			$sql .= ' AND (order_id IS NULL OR order_id NOT IN (' . implode( ',', array_map( 'absint', $own ) ) . '))';
		}
		return (int) self::val( $sql, array_merge( array( self::now() ), $params ) );
	}

	/**
	 * The single rule set for validation and claiming. Returns '' when the code may be used.
	 * $ctx: channel (checkout|points|gate), user_id, email, own (order IDs), codes (other coupon codes), consume.
	 */
	private static function blocker( array $row, array $ctx ) {
		$channel = $ctx['channel'];
		if ( ! (int) $row['enabled'] ) {
			return 'This code campaign is not active.';
		}
		if ( 'checkout' === $channel && ! in_array( $row['mode'], array( 'checkout', 'checkout_points' ), true ) ) {
			return 'This code cannot be used at checkout.';
		}
		if ( 'points' === $channel && 'points' !== $row['mode'] ) {
			return 'This code cannot be redeemed for points here.';
		}
		if ( 'active' !== $row['status'] ) {
			return 'This code has been disabled.';
		}
		if ( $row['expires_at'] && $row['expires_at'] < self::now() ) {
			return 'This code has expired.';
		}

		$parent = self::parent_coupon( $row['coupon_id'] );
		if ( ! $parent->get_id() || 'publish' !== get_post_status( $parent->get_id() ) ) {
			return 'This code campaign is not active.';
		}
		if ( $parent->get_date_expires() && $parent->get_date_expires()->getTimestamp() < time() ) {
			return 'This code has expired.';
		}

		$user_id = (int) $ctx['user_id'];
		$email   = self::key( $ctx['email'] );
		$own     = $ctx['own'];

		// WooCommerce checks email restrictions itself at checkout, but not for the other channels.
		$allowed = array_filter( (array) $parent->get_email_restrictions() );
		if ( 'checkout' !== $channel && $allowed ) {
			$match = false;
			foreach ( $allowed as $pattern ) {
				$regex = '/^' . str_replace( '\*', '.*', preg_quote( self::key( $pattern ), '/' ) ) . '$/';
				$match = $match || preg_match( $regex, $email );
			}
			if ( ! $match ) {
				return 'This code is not available for your account.';
			}
		}

		if ( ! (int) $row['stacking'] ) {
			foreach ( $ctx['codes'] as $other ) {
				if ( self::key( $other ) === self::key( $row['code'] ) ) {
					break; // Codes listed before this one were accepted first.
				}
				$o = self::find( $other );
				if ( $o && (int) $o['coupon_id'] === (int) $row['coupon_id'] ) {
					return 'Only one code from this campaign can be used per order.';
				}
			}
		}

		if ( $ctx['consume'] ) {
			$max = (int) $row['max_uses'];
			if ( $max && (int) $row['use_count'] + self::holds( 'code_id = ?', array( (int) $row['id'] ), $own ) >= $max ) {
				return 'This code has already been used, or is reserved by another order.';
			}
			$limit = (int) $parent->get_usage_limit();
			if ( $limit && (int) $row['baseline_uses'] + (int) $row['redeemed_count'] + self::holds( 'coupon_id = ?', array( (int) $row['coupon_id'] ), $own ) >= $limit ) {
				return 'This campaign has reached its usage limit.';
			}
			$per = (int) $parent->get_usage_limit_per_user();
			if ( $per && ( $user_id || $email ) ) {
				$who   = $user_id ? '(user_id = ? OR email = ?)' : 'email = ?';
				$args  = $user_id ? array( (int) $row['coupon_id'], $user_id, $email ) : array( (int) $row['coupon_id'], $email );
				$used  = (int) self::val( "SELECT COUNT(*) FROM iapd_cc_redemptions WHERE status = 'redeemed' AND coupon_id = ? AND $who", $args );
				$store = $parent->get_data_store();
				$used  = max( $used, (int) ( $user_id ? $store->get_usage_by_user_id( $parent, $user_id ) : $store->get_usage_by_email( $parent, $email ) ) );
				if ( $used + self::holds( "coupon_id = ? AND $who", $args, $own ) >= $per ) {
					return 'You have reached the usage limit for this campaign.';
				}
			}
		}

		$points = self::points_for( $row, $channel );
		if ( $points && 'debit' === $points['op'] ) {
			if ( ! $user_id ) {
				return 'Please log in to use this code: it deducts points.';
			}
			if ( ! function_exists( 'mycred' ) || (float) mycred( $points['type'] )->get_users_balance( $user_id, $points['type'] ) < $points['amount'] ) {
				return 'You do not have enough points to use this code.';
			}
		}
		return '';
	}

	private static function points_for( array $row, $channel ) {
		$applies = ( 'checkout' === $channel && 'checkout_points' === $row['mode'] ) || ( 'points' === $channel && 'points' === $row['mode'] );
		if ( ! $applies || ! $row['points_type'] || (float) $row['points_amount'] <= 0 ) {
			return null;
		}
		return array( 'type' => $row['points_type'], 'op' => $row['points_op'], 'amount' => (float) $row['points_amount'] );
	}

	public static function coupon_is_valid( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $coupon instanceof WC_Coupon ) {
			return $valid;
		}
		$code = self::key( $coupon->get_code() );

		if ( ! $coupon->get_virtual() ) {
			if ( $coupon->get_id() && self::has_codes( $coupon->get_id() ) ) {
				self::$reasons[ $code ] = 'Please enter the full code printed on your card.';
				return false;
			}
			return $valid;
		}

		$row = self::find( $code, true );
		if ( ! $row ) {
			return $valid; // Not ours.
		}

		try {
			$object = $discounts instanceof WC_Discounts ? $discounts->get_object() : null;
			$ctx    = array(
				'channel' => 'checkout',
				'consume' => true,
				'own'     => self::session_orders(),
				'user_id' => get_current_user_id(),
				'email'   => is_user_logged_in() ? wp_get_current_user()->user_email : '',
				'codes'   => function_exists( 'WC' ) && WC()->cart ? WC()->cart->get_applied_coupons() : array(),
			);
			if ( $object instanceof WC_Order ) {
				$ctx['own'][]   = $object->get_id();
				$ctx['user_id'] = $object->get_customer_id();
				$ctx['email']   = $object->get_billing_email();
				$ctx['codes']   = $object->get_coupon_codes();
			}
			$reason = self::blocker( $row, $ctx );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			$reason = 'Code verification is temporarily unavailable.';
		}

		if ( $reason ) {
			self::$reasons[ $code ] = $reason;
			return false;
		}
		return true;
	}

	public static function coupon_error( $message, $err_code, $coupon ) {
		if ( $coupon instanceof WC_Coupon ) {
			$code = self::key( $coupon->get_code() );
			if ( isset( self::$reasons[ $code ] ) ) {
				return esc_html( self::$reasons[ $code ] );
			}
		}
		return $message;
	}

	/* =====================================================================
	 * 7. CLAIMING CODES (holds for orders, immediate use for points and gates)
	 * =================================================================== */

	/** Must run inside tx(). Returns the redemption ID, or 0 for a non-consuming check. */
	private static function claim( array $found, array $ctx, $order_id = null ) {
		self::row( 'SELECT coupon_id FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $found['coupon_id'] ) );
		self::row( 'SELECT id FROM iapd_cc_codes WHERE id = ? FOR UPDATE', array( (int) $found['id'] ) );
		$row = self::find( $found['code'], true );
		if ( ! $row ) {
			throw new DomainException( 'Invalid code.' );
		}

		$existing = $order_id
			? self::row( 'SELECT id, status FROM iapd_cc_redemptions WHERE code_id = ? AND order_id = ?', array( (int) $row['id'], (int) $order_id ) )
			: null;
		if ( $existing && 'redeemed' === $existing['status'] ) {
			return (int) $existing['id'];
		}

		$reason = self::blocker( $row, $ctx );
		if ( $reason ) {
			throw new DomainException( $reason );
		}
		if ( ! $ctx['consume'] ) {
			return 0;
		}

		// The same shopper started a new order: move their hold off the abandoned one.
		foreach ( array_diff( $ctx['own'], array( (int) $order_id ) ) as $stale ) {
			self::run(
				"UPDATE iapd_cc_redemptions SET status = 'released', updated_at = ? WHERE code_id = ? AND order_id = ? AND status = 'held'",
				array( self::now(), (int) $row['id'], (int) $stale )
			);
		}

		return self::record( $row, $ctx, $order_id, $existing );
	}

	private static function record( array $row, array $ctx, $order_id, $existing = null ) {
		$expires = self::now( MINUTE_IN_SECONDS * (int) apply_filters( 'bzj_cc_hold_minutes', self::HOLD_MIN ) );
		$points  = self::points_for( $row, $ctx['channel'] );

		if ( $existing ) {
			self::run(
				"UPDATE iapd_cc_redemptions SET status = 'held', expires_at = ?, user_id = ?, email = ?, updated_at = ? WHERE id = ?",
				array( $expires, (int) $ctx['user_id'], self::key( $ctx['email'] ), self::now(), (int) $existing['id'] )
			);
			return (int) $existing['id'];
		}

		self::run(
			'INSERT INTO iapd_cc_redemptions (code_id, coupon_id, channel, order_id, user_id, email, status, expires_at,
			 points_status, points_type, points_op, points_amount, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
			array(
				(int) $row['id'], (int) $row['coupon_id'], $ctx['channel'], $order_id ? (int) $order_id : null,
				(int) $ctx['user_id'], self::key( $ctx['email'] ), 'held', $expires,
				$points ? 'pending' : 'none', $points ? $points['type'] : '', $points ? $points['op'] : '',
				$points ? $points['amount'] : 0.0, self::now(), self::now(),
			)
		);
		return (int) self::db()->insert_id;
	}

	/** Must run inside tx(). Turns a redemption row into a counted use. */
	private static function consume( $rid ) {
		$r = self::row( 'SELECT * FROM iapd_cc_redemptions WHERE id = ? FOR UPDATE', array( (int) $rid ) );
		if ( ! $r || 'redeemed' === $r['status'] ) {
			return null;
		}
		$code = self::row( 'SELECT status, max_uses, use_count FROM iapd_cc_codes WHERE id = ?', array( (int) $r['code_id'] ) );
		$r['conflict'] = 'active' !== $code['status'] || ( (int) $code['max_uses'] && (int) $code['use_count'] >= (int) $code['max_uses'] );

		self::run( "UPDATE iapd_cc_redemptions SET status = 'redeemed', updated_at = ? WHERE id = ?", array( self::now(), (int) $rid ) );
		self::run( 'UPDATE iapd_cc_codes SET use_count = use_count + 1, last_used_at = ? WHERE id = ?', array( self::now(), (int) $r['code_id'] ) );
		self::run( 'UPDATE iapd_cc_campaigns SET redeemed_count = redeemed_count + 1 WHERE coupon_id = ?', array( (int) $r['coupon_id'] ) );
		return $r;
	}

	/** Must run inside tx() with the campaign locked. */
	private static function unconsume( array $r, $status ) {
		$n = self::run( "UPDATE iapd_cc_redemptions SET status = ?, updated_at = ? WHERE id = ? AND status = 'redeemed'", array( $status, self::now(), (int) $r['id'] ) );
		if ( $n ) {
			self::run( 'UPDATE iapd_cc_codes SET use_count = IF(use_count > 0, use_count - 1, 0) WHERE id = ?', array( (int) $r['code_id'] ) );
			self::run( 'UPDATE iapd_cc_campaigns SET redeemed_count = IF(redeemed_count > 0, redeemed_count - 1, 0) WHERE coupon_id = ?', array( (int) $r['coupon_id'] ) );
		}
		return $n;
	}

	/* =====================================================================
	 * 8. CHECKOUT AND ORDER LIFECYCLE
	 * =================================================================== */

	/** Hold every child code on an order. All succeed or none do. */
	private static function hold_order( WC_Order $order ) {
		$codes = $order->get_coupon_codes();
		$found = array();
		foreach ( $codes as $code ) {
			$row = self::find( $code, true );
			if ( $row ) {
				$found[] = $row;
			} elseif ( ! wc_get_coupon_id_by_code( $code ) && ! self::ready() && get_option( self::OPT_SCHEMA ) ) {
				throw new DomainException( 'Code verification is temporarily unavailable. Please try again shortly.' );
			}
		}
		if ( ! $found ) {
			return;
		}
		$ctx = array(
			'channel' => 'checkout',
			'consume' => true,
			'user_id' => $order->get_customer_id(),
			'email'   => $order->get_billing_email(),
			'codes'   => $codes,
			'own'     => array_values( array_unique( array_merge( array( $order->get_id() ), self::session_orders() ) ) ),
		);
		self::tx( function () use ( $found, $ctx, $order ) {
			// Lock campaigns in a fixed order to avoid deadlocks between multi-code carts.
			usort( $found, function ( $a, $b ) {
				return array( (int) $a['coupon_id'], (int) $a['id'] ) <=> array( (int) $b['coupon_id'], (int) $b['id'] );
			} );
			// Take every campaign lock before the first plain read, so later counts are not from a stale snapshot.
			foreach ( $found as $row ) {
				self::row( 'SELECT coupon_id FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
			}
			foreach ( $found as $row ) {
				self::claim( $row, $ctx, $order->get_id() );
			}
		} );
	}

	private static function hold_or_message( WC_Order $order ) {
		try {
			self::hold_order( $order );
			return '';
		} catch ( DomainException $e ) {
			return $e->getMessage();
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return 'Your code could not be reserved. Please try again.';
		}
	}

	public static function classic_checkout( $order_id, $posted = null, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		$msg   = $order ? self::hold_or_message( $order ) : '';
		if ( $msg ) {
			throw new Exception( esc_html( $msg ) ); // WooCommerce shows this and stops before payment.
		}
	}

	public static function blocks_checkout( $order ) {
		$msg = self::hold_or_message( $order );
		if ( $msg ) {
			$class = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
			if ( class_exists( $class ) ) {
				throw new $class( 'bzj_cc_unavailable', esc_html( $msg ), 409 );
			}
			throw new Exception( esc_html( $msg ) );
		}
	}

	public static function pay_page( $order ) {
		$msg = self::hold_or_message( $order );
		if ( $msg ) {
			wc_add_notice( esc_html( $msg ), 'error' );
		}
	}

	public static function commit_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::ready() ) {
			return;
		}
		try {
			foreach ( $order->get_coupon_codes() as $code ) {
				$row = self::find( $code, true );
				if ( ! $row ) {
					continue;
				}
				$done = self::tx( function () use ( $row, $order ) {
					self::row( 'SELECT coupon_id FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
					self::row( 'SELECT id FROM iapd_cc_codes WHERE id = ? FOR UPDATE', array( (int) $row['id'] ) );
					$existing = self::row( 'SELECT id FROM iapd_cc_redemptions WHERE code_id = ? AND order_id = ?', array( (int) $row['id'], $order->get_id() ) );
					$rid      = $existing ? (int) $existing['id'] : self::record(
						$row,
						array( 'channel' => 'checkout', 'user_id' => $order->get_customer_id(), 'email' => $order->get_billing_email() ),
						$order->get_id()
					);
					return self::consume( $rid );
				} );
				if ( ! $done ) {
					continue; // Already counted.
				}

				// Mirror onto the parent coupon so WooCommerce's usage column stays accurate.
				$parent = self::parent_coupon( $row['coupon_id'] );
				if ( $parent->get_id() ) {
					$parent->increase_usage_count( $order->get_customer_id() ? $order->get_customer_id() : $order->get_billing_email() );
				}
				if ( $done['conflict'] ) {
					$order->add_order_note( sprintf( 'Child code %s was paid for after it was disabled or used up. Please review.', $row['code'] ) );
					self::audit( 'late_payment_conflict', $row['coupon_id'], 'Order ' . $order->get_id() . ', code ' . $row['code'] );
				}
				self::run_points( (int) $done['id'] );
			}
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			$order->add_order_note( 'Child code redemption could not be recorded in IAPD. Re-save the order status to retry.' );
		}
	}

	public static function extend_holds( $order_id ) {
		if ( ! self::ready() ) {
			return;
		}
		try {
			self::run(
				"UPDATE iapd_cc_redemptions SET expires_at = ? WHERE order_id = ? AND status = 'held'",
				array( self::now( MINUTE_IN_SECONDS * self::HOLD_ONHOLD ), (int) $order_id )
			);
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
		}
	}

	public static function release_order( $order_id ) {
		if ( ! self::ready() ) {
			return;
		}
		try {
			self::run(
				"UPDATE iapd_cc_redemptions SET status = 'released', updated_at = ? WHERE order_id = ? AND status = 'held'",
				array( self::now(), (int) $order_id )
			);
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
		}
	}

	public static function cancel_order( $order_id ) {
		self::release_order( $order_id );
		self::refund_order( $order_id );
	}

	/** Full refund, or cancellation of an already paid order. */
	public static function refund_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::ready() ) {
			return;
		}
		try {
			$list = self::rows(
				"SELECT r.*, p.refund_policy, p.points_reverse FROM iapd_cc_redemptions r
				 INNER JOIN iapd_cc_campaigns p ON p.coupon_id = r.coupon_id
				 WHERE r.order_id = ? AND r.status = 'redeemed'",
				array( (int) $order_id )
			);
			foreach ( $list as $r ) {
				if ( (int) $r['points_reverse'] ) {
					self::reverse_points( (int) $r['id'] );
				}
				if ( 'restore' !== $r['refund_policy'] ) {
					continue;
				}
				$n = self::tx( function () use ( $r ) {
					self::row( 'SELECT coupon_id FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $r['coupon_id'] ) );
					return self::unconsume( $r, 'reversed' );
				} );
				if ( $n ) {
					$parent = self::parent_coupon( $r['coupon_id'] );
					if ( $parent->get_id() ) {
						$parent->decrease_usage_count( $order->get_customer_id() ? $order->get_customer_id() : $order->get_billing_email() );
					}
					self::audit( 'use_restored', $r['coupon_id'], 'Order ' . $order_id );
				}
			}
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
		}
	}

	/** Scanned or clicked card links: ?bzj_code=XXXX applies the code to the cart. */
	public static function link_apply() {
		if ( empty( $_GET['bzj_code'] ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return;
		}
		$row = self::find( sanitize_text_field( wp_unslash( $_GET['bzj_code'] ) ) );
		if ( ! $row || ! in_array( $row['mode'], array( 'checkout', 'checkout_points' ), true ) ) {
			return;
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		WC()->session->set( 'bzj_cc_pending', $row['code'] );
		self::apply_pending_code();
	}

	public static function apply_pending_code() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session || WC()->cart->is_empty() ) {
			return;
		}
		$code = WC()->session->get( 'bzj_cc_pending' );
		if ( $code ) {
			WC()->session->set( 'bzj_cc_pending', null );
			if ( ! WC()->cart->has_discount( wc_format_coupon_code( $code ) ) ) {
				WC()->cart->apply_coupon( $code );
			}
		}
	}

	/* =====================================================================
	 * 9. MYCRED
	 * =================================================================== */

	private static function points_result( $rid, $status, $error = '' ) {
		self::run(
			'UPDATE iapd_cc_redemptions SET points_status = ?, points_error = ?, points_at = ? WHERE id = ?',
			array( $status, substr( $error, 0, 250 ), self::now(), (int) $rid )
		);
		return 'done' === $status;
	}

	/** Idempotent: an atomic claim on the row plus a myCred log check keyed on the redemption ID. */
	private static function run_points( $rid ) {
		$claimed = self::run(
			"UPDATE iapd_cc_redemptions SET points_status = 'processing', points_at = ?
			 WHERE id = ? AND status = 'redeemed'
			   AND (points_status IN ('pending','failed') OR (points_status = 'processing' AND points_at < ?))",
			array( self::now(), (int) $rid, self::now( -600 ) )
		);
		if ( ! $claimed ) {
			return 'none' === self::val( 'SELECT points_status FROM iapd_cc_redemptions WHERE id = ?', array( (int) $rid ) );
		}
		try {
			$r = self::row(
				'SELECT r.*, c.code, p.points_entry FROM iapd_cc_redemptions r
				 INNER JOIN iapd_cc_codes c ON c.id = r.code_id
				 INNER JOIN iapd_cc_campaigns p ON p.coupon_id = r.coupon_id WHERE r.id = ?',
				array( (int) $rid )
			);
			if ( ! function_exists( 'mycred_add' ) ) {
				return self::points_result( $rid, 'failed', 'myCred is inactive.' );
			}
			$user_id = (int) $r['user_id'];
			if ( ! $user_id && $r['order_id'] && ( $order = wc_get_order( (int) $r['order_id'] ) ) ) {
				$user_id = (int) $order->get_customer_id();
			}
			if ( ! $user_id ) {
				return self::points_result( $rid, 'pending', 'Guest order: assign a customer to the order, then retry.' );
			}
			$type   = $r['points_type'];
			$amount = (float) $r['points_amount'];
			$mycred = mycred( $type );

			if ( $mycred->has_entry( self::REF, (int) $rid, $user_id, null, $type ) ) {
				return self::points_result( $rid, 'done' );
			}
			if ( 'debit' === $r['points_op'] && (float) $mycred->get_users_balance( $user_id, $type ) < $amount ) {
				return self::points_result( $rid, 'failed', 'Insufficient balance.' );
			}
			$entry = $r['points_entry'] ? $r['points_entry'] : 'Code ' . $r['code'];
			$fn    = 'debit' === $r['points_op'] ? 'mycred_subtract' : 'mycred_add';
			$ok    = $fn( self::REF, $user_id, $amount, $entry, (int) $rid, array( 'code' => $r['code'] ), $type );

			return self::points_result( $rid, $ok ? 'done' : 'failed', $ok ? '' : 'myCred refused (excluded user, limit or zero amount).' );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return self::points_result( $rid, 'failed', $e->getMessage() );
		}
	}

	private static function reverse_points( $rid ) {
		// Cancel anything not yet applied so a later retry cannot apply it.
		self::run( "UPDATE iapd_cc_redemptions SET points_status = 'cancelled' WHERE id = ? AND points_status IN ('pending','failed')", array( $rid ) );
		if ( ! function_exists( 'mycred_add' ) || ! self::run( "UPDATE iapd_cc_redemptions SET points_status = 'reversing' WHERE id = ? AND points_status = 'done'", array( $rid ) ) ) {
			return;
		}
		$r  = self::row( 'SELECT * FROM iapd_cc_redemptions WHERE id = ?', array( $rid ) );
		$ok = false;
		$user_id = (int) $r['user_id'];
		if ( ! $user_id && ( $order = wc_get_order( (int) $r['order_id'] ) ) ) {
			$user_id = (int) $order->get_customer_id();
		}
		if ( $user_id ) {
			$fn = 'debit' === $r['points_op'] ? 'mycred_add' : 'mycred_subtract';
			$ok = $fn( self::REF_UNDO, $user_id, (float) $r['points_amount'], 'Code redemption reversed', (int) $rid, '', $r['points_type'] );
		}
		self::points_result( $rid, $ok ? 'reversed' : 'done', $ok ? '' : 'Reversal failed.' );
	}

	/* =====================================================================
	 * 10. POINTS REDEMPTION FORM  [bzj_redeem_code]
	 * =================================================================== */

	private static function rate_ok( $bucket ) {
		$ip   = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key  = 'bzj_cc_rl_' . substr( md5( $bucket . '|' . get_current_user_id() . '|' . $ip ), 0, 20 );
		$hits = (int) get_transient( $key );
		if ( $hits >= 10 ) {
			return false;
		}
		set_transient( $key, $hits + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	private static function flash_redirect( $url, $msg, $ok ) {
		$token = wp_generate_password( 16, false );
		set_transient( 'bzj_cc_f_' . $token, array( $msg, $ok ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( 'bzj_msg', $token, remove_query_arg( array( 'bzj_msg', 'bzj_code' ), $url ) ) );
		exit;
	}

	private static function flash() {
		if ( empty( $_GET['bzj_msg'] ) ) {
			return '';
		}
		$f = get_transient( 'bzj_cc_f_' . sanitize_text_field( wp_unslash( $_GET['bzj_msg'] ) ) );
		return $f ? '<p role="status" class="' . ( $f[1] ? 'woocommerce-message' : 'woocommerce-error' ) . '">' . esc_html( $f[0] ) . '</p>' : '';
	}

	private static function code_form( $action, $button, array $hidden = array() ) {
		$value = isset( $_GET['bzj_code'] ) ? sanitize_text_field( wp_unslash( $_GET['bzj_code'] ) ) : '';
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $hidden as $k => $v ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		$html .= wp_nonce_field( $action, '_bzj_nonce', true, false );
		$html .= '<p><input type="text" name="bzj_code" maxlength="100" required autocomplete="off" aria-label="Code" placeholder="Enter your code" value="' . esc_attr( $value ) . '"> ';
		return $html . '<button type="submit" class="button">' . esc_html( $button ) . '</button></p></form>';
	}

	public static function redeem_shortcode( $atts ) {
		$atts = shortcode_atts( array( 'button' => 'Redeem code' ), $atts );
		if ( ! is_user_logged_in() ) {
			return '<p><a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">Log in</a> to redeem a code.</p>';
		}
		return '<div class="bzj-redeem">' . self::flash() . self::code_form( 'bzj_cc_redeem', $atts['button'] ) . '</div>';
	}

	public static function handle_redeem() {
		check_admin_referer( 'bzj_cc_redeem', '_bzj_nonce' );
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		if ( ! self::rate_ok( 'redeem' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$code   = isset( $_POST['bzj_code'] ) ? sanitize_text_field( wp_unslash( $_POST['bzj_code'] ) ) : '';
		$result = self::redeem_points( $code, get_current_user_id() );
		self::flash_redirect( $back, $result[1], $result[0] );
	}

	/** @return array{0:bool,1:string} */
	public static function redeem_points( $code, $user_id ) {
		$locked = false;
		$lock   = 'bzj_cc_u' . (int) $user_id;
		try {
			if ( ! self::ready() ) {
				return array( false, 'Redemption is temporarily unavailable.' );
			}
			$row = self::find( $code, true );
			if ( ! $row ) {
				return array( false, 'Invalid code.' );
			}
			// One redemption at a time per user, so a balance cannot be spent twice.
			$locked = (bool) self::val( 'SELECT GET_LOCK(?, 5)', array( $lock ) );
			if ( ! $locked ) {
				return array( false, 'Please try again.' );
			}
			if ( ! function_exists( 'mycred_add' ) || ! self::points_for( $row, 'points' ) ) {
				return array( false, 'This code cannot be redeemed for points.' );
			}
			$user = get_userdata( $user_id );
			$ctx  = array( 'channel' => 'points', 'consume' => true, 'user_id' => $user_id, 'email' => $user->user_email, 'own' => array(), 'codes' => array() );
			$rid  = self::tx( function () use ( $row, $ctx ) {
				$rid = self::claim( $row, $ctx );
				self::consume( $rid );
				return $rid;
			} );

			if ( ! self::run_points( $rid ) ) {
				// The points did not move, so give the code back.
				self::tx( function () use ( $rid, $row ) {
					self::row( 'SELECT coupon_id FROM iapd_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
					self::unconsume( array( 'id' => $rid, 'code_id' => $row['id'], 'coupon_id' => $row['coupon_id'] ), 'released' );
					self::run( "UPDATE iapd_cc_redemptions SET points_status = 'cancelled' WHERE id = ?", array( $rid ) );
				} );
				return array( false, 'The points could not be applied. Your code has not been used.' );
			}

			$parent = self::parent_coupon( $row['coupon_id'] );
			if ( $parent->get_id() ) {
				$parent->increase_usage_count( $user_id );
			}
			$p      = self::points_for( $row, 'points' );
			$mycred = mycred( $p['type'] );
			return array( true, sprintf( '%s %s.', $mycred->format_creds( $p['amount'] ), 'debit' === $p['op'] ? 'deducted from your account' : 'added to your account' ) );
		} catch ( DomainException $e ) {
			return array( false, $e->getMessage() );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return array( false, 'Redemption failed. Please try again.' );
		} finally {
			if ( $locked ) {
				self::val( 'SELECT RELEASE_LOCK(?)', array( $lock ) );
			}
		}
	}

	/* =====================================================================
	 * 11. CONTENT GATES
	 * =================================================================== */

	private static function gates( $post_id ) {
		return array_filter( array_map( 'absint', (array) get_post_meta( $post_id, '_bzj_cc_gate', false ) ) );
	}

	private static function sign( $coupon_id, $expires ) {
		return hash_hmac( 'sha256', $coupon_id . '|' . $expires, wp_salt( 'auth' ) );
	}

	private static function granted( $coupon_id ) {
		if ( is_user_logged_in() && (int) get_user_meta( get_current_user_id(), '_bzj_cc_grant_' . $coupon_id, true ) > time() ) {
			return true;
		}
		$name = 'bzj_cc_g' . $coupon_id;
		if ( empty( $_COOKIE[ $name ] ) ) {
			return false;
		}
		$parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
		return 2 === count( $parts ) && (int) $parts[0] > time() && hash_equals( self::sign( $coupon_id, (int) $parts[0] ), $parts[1] );
	}

	private static function locked( $post_id ) {
		$gates = self::gates( $post_id );
		if ( ! $gates || current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		foreach ( $gates as $coupon_id ) {
			if ( self::granted( $coupon_id ) ) {
				return false;
			}
		}
		return true;
	}

	private static function gate_form( $coupon_id, $post_id ) {
		$cfg = self::gate_config( $coupon_id );
		return '<div class="bzj-gate">' . self::flash() . '<p>' . esc_html( $cfg['message'] ) . '</p>'
			. self::code_form( 'bzj_cc_unlock', 'Unlock', array( 'post_id' => (int) $post_id ) ) . '</div>';
	}

	public static function gate_content( $content ) {
		$post_id = get_the_ID();
		if ( ! $post_id || ! self::locked( $post_id ) ) {
			return $content;
		}
		$gates = self::gates( $post_id );
		return self::gate_form( reset( $gates ), $post_id );
	}

	public static function gate_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );
		return $post && self::locked( $post->ID ) ? 'This content needs an access code.' : $excerpt;
	}

	public static function gate_nocache() {
		if ( is_singular() && self::gates( get_queried_object_id() ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}
	}

	/** Inline gate: [bzj_content_gate coupon="123"]secret[/bzj_content_gate] */
	public static function gate_shortcode( $atts, $content = '' ) {
		$coupon_id = isset( $atts['coupon'] ) ? absint( $atts['coupon'] ) : 0;
		$post_id   = (int) get_the_ID();
		if ( $coupon_id && ( self::granted( $coupon_id ) || current_user_can( 'edit_post', $post_id ) ) ) {
			return do_shortcode( $content );
		}
		if ( ! $coupon_id || ! $post_id ) {
			return '';
		}
		return self::gate_form( $coupon_id, $post_id );
	}

	public static function rest_init() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'gate_rest' ), 999, 2 );
		}
		register_rest_route( 'bzj-iapd/v1', '/verify/(?P<code>[A-Za-z0-9\-_.~]{4,100})', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'rest_verify' ),
		) );
	}

	public static function gate_rest( $response, $post ) {
		if ( self::locked( $post->ID ) ) {
			$data = $response->get_data();
			foreach ( array( 'content', 'excerpt' ) as $field ) {
				if ( isset( $data[ $field ] ) ) {
					$data[ $field ] = array( 'rendered' => '', 'protected' => true );
				}
			}
			$response->set_data( $data );
		}
		return $response;
	}

	/** Public card check. Returns a status word only, and is rate limited. */
	public static function rest_verify( $request ) {
		if ( ! self::rate_ok( 'verify' ) ) {
			return new WP_REST_Response( array( 'status' => 'rate_limited' ), 429 );
		}
		$row = self::find( $request['code'], true );
		if ( ! $row ) {
			$status = self::ready() ? 'invalid' : 'unavailable';
		} elseif ( 'active' !== $row['status'] || ! (int) $row['enabled'] ) {
			$status = 'disabled';
		} elseif ( $row['expires_at'] && $row['expires_at'] < self::now() ) {
			$status = 'expired';
		} elseif ( (int) $row['max_uses'] && (int) $row['use_count'] >= (int) $row['max_uses'] ) {
			$status = 'used';
		} else {
			$parent = self::parent_coupon( $row['coupon_id'] );
			$gone   = ! $parent->get_id() || 'publish' !== get_post_status( $parent->get_id() );
			$old    = ! $gone && $parent->get_date_expires() && $parent->get_date_expires()->getTimestamp() < time();
			$status = $gone ? 'disabled' : ( $old ? 'expired' : 'valid' );
		}
		return new WP_REST_Response( array( 'status' => $status ), 200 );
	}

	public static function handle_unlock() {
		check_admin_referer( 'bzj_cc_unlock', '_bzj_nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$back    = get_permalink( $post_id ) ? get_permalink( $post_id ) : home_url( '/' );
		if ( ! self::rate_ok( 'unlock' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$code   = isset( $_POST['bzj_code'] ) ? sanitize_text_field( wp_unslash( $_POST['bzj_code'] ) ) : '';
		$result = self::unlock( $code, $post_id );
		self::flash_redirect( $back, $result[1], $result[0] );
	}

	private static function unlock( $code, $post_id ) {
		try {
			$row = self::ready() ? self::find( $code, true ) : null;
			if ( ! $row ) {
				return array( false, self::ready() ? 'Invalid code.' : 'Access codes are temporarily unavailable.' );
			}
			$coupon_id = (int) $row['coupon_id'];
			$post      = get_post( $post_id );
			$inline    = $post && false !== strpos( $post->post_content, '[bzj_content_gate' )
				&& preg_match( '/\[bzj_content_gate[^\]]*coupon=["\']?' . $coupon_id . '(?!\d)/', $post->post_content );
			if ( ! $inline && ! in_array( $coupon_id, self::gates( $post_id ), true ) ) {
				return array( false, 'This code does not open this content.' );
			}

			$cfg     = self::gate_config( $coupon_id );
			$user_id = get_current_user_id();
			$consume = (bool) $cfg['consume'];
			// A logged-in user re-entering a card they already used here is not charged again.
			if ( $consume && $user_id && self::val(
				"SELECT id FROM iapd_cc_redemptions WHERE code_id = ? AND user_id = ? AND channel = 'gate' AND status = 'redeemed' AND updated_at > ? LIMIT 1",
				array( (int) $row['id'], $user_id, self::now( -DAY_IN_SECONDS * (int) $cfg['days'] ) )
			) ) {
				$consume = false;
				$row['max_uses'] = 0;
			}
			$ctx = array(
				'channel' => 'gate', 'consume' => $consume, 'user_id' => $user_id,
				'email'   => $user_id ? wp_get_current_user()->user_email : '', 'own' => array(), 'codes' => array(),
			);
			$rid = self::tx( function () use ( $row, $ctx ) {
				$rid = self::claim( $row, $ctx );
				if ( $rid ) {
					self::consume( $rid );
				}
				return $rid;
			} );
			if ( $rid ) {
				$parent = self::parent_coupon( $coupon_id );
				if ( $parent->get_id() ) {
					$parent->increase_usage_count( $user_id ? $user_id : '' );
				}
			}

			$expires = time() + DAY_IN_SECONDS * (int) $cfg['days'];
			if ( $user_id ) {
				update_user_meta( $user_id, '_bzj_cc_grant_' . $coupon_id, $expires );
			}
			setcookie( 'bzj_cc_g' . $coupon_id, $expires . '.' . self::sign( $coupon_id, $expires ), array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			) );
			return array( true, 'Access granted.' );
		} catch ( DomainException $e ) {
			return array( false, $e->getMessage() );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return array( false, 'The code could not be checked. Please try again.' );
		}
	}

	public static function on_delete_post( $post_id ) {
		if ( 'shop_coupon' !== get_post_type( $post_id ) ) {
			return;
		}
		// A permanently deleted coupon must not leave content locked forever.
		foreach ( (array) get_post_meta( $post_id, '_bzj_cc_gate_posts', true ) as $pid ) {
			delete_post_meta( absint( $pid ), '_bzj_cc_gate', $post_id );
		}
	}

	/* =====================================================================
	 * 12. CSV EXPORT
	 * =================================================================== */

	private static function export_url( $coupon_id, $batch_id, $scope, $profile = 'print' ) {
		$args = array( 'action' => 'bzj_cc_export', 'coupon_id' => (int) $coupon_id, 'batch_id' => (int) $batch_id, 'scope' => $scope, 'profile' => $profile );
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'bzj_cc_export' );
	}

	private static function csv_safe( $v ) {
		$v = (string) $v;
		return '' !== $v && false !== strpos( "=+-@\t\r", $v[0] ) ? "'" . $v : $v;
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::ready() ) {
			wp_die( 'Export not available.', 403 );
		}
		check_admin_referer( 'bzj_cc_export' );

		$coupon_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
		$batch_id  = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0;
		$scope     = isset( $_GET['scope'] ) ? sanitize_key( $_GET['scope'] ) : 'new';
		$full      = isset( $_GET['profile'] ) && 'full' === $_GET['profile'];

		try {
			$campaign = self::campaign( $coupon_id );
			if ( ! $campaign ) {
				wp_die( 'Campaign not found.' );
			}
			$parent = self::parent_coupon( $coupon_id );
			$expiry = $parent->get_date_expires() ? $parent->get_date_expires()->date( 'Y-m-d' ) : '';

			$where  = 'coupon_id = ?';
			$params = array( $coupon_id );
			if ( $batch_id ) {
				$where   .= ' AND batch_id = ?';
				$params[] = $batch_id;
			}
			if ( 'all' !== $scope ) {
				$where   .= " AND status = 'active' AND (max_uses = 0 OR use_count < max_uses) AND (expires_at IS NULL OR expires_at > ?)";
				$params[] = self::now();
				if ( 'new' === $scope ) {
					$where .= ' AND exported_at IS NULL';
				}
			}

			self::audit( 'export', $coupon_id, "scope=$scope batch=$batch_id" );
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 0 );
			}
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'codes-' . $campaign['parent_code'] . '-' . $scope . '-' . gmdate( 'Ymd-His' ) . '.csv' ) . '"' );

			$out = fopen( 'php://output', 'w' );
			$put = function ( array $fields ) use ( $out ) {
				fputcsv( $out, $fields, ',', '"', '' );
			};
			if ( $full ) {
				fwrite( $out, "\xEF\xBB\xBF" ); // BOM for Excel; omitted from print files for design tools.
				$put( array( 'serial', 'code', 'batch', 'status', 'uses', 'max_uses', 'batch_expiry_utc', 'exported_utc', 'last_used_utc', 'created_utc' ) );
			} else {
				$put( array( 'serial', 'code', 'campaign', 'expiry', 'qr' ) );
			}

			$last = 0;
			do {
				$list = self::rows(
					"SELECT * FROM iapd_cc_codes WHERE $where AND id > ? ORDER BY id LIMIT 2000",
					array_merge( $params, array( $last ) )
				);
				$ids = array();
				foreach ( $list as $c ) {
					$last   = (int) $c['id'];
					$ids[]  = $last;
					$serial = str_pad( $c['serial'], 6, '0', STR_PAD_LEFT );
					if ( $full ) {
						$put( array( $serial, $c['code'], $c['batch_id'], $c['status'], $c['use_count'], $c['max_uses'], $c['expires_at'], $c['exported_at'], $c['last_used_at'], $c['created_at'] ) );
					} else {
						$put( array(
							$serial,
							$c['code'],
							self::csv_safe( $campaign['name'] ? $campaign['name'] : $campaign['parent_code'] ),
							$c['expires_at'] ? get_date_from_gmt( $c['expires_at'], 'Y-m-d' ) : $expiry,
							$campaign['qr_url'] ? add_query_arg( 'bzj_code', rawurlencode( $c['code'] ), $campaign['qr_url'] ) : $c['code'],
						) );
					}
				}
				if ( ! $full && $ids ) {
					self::run(
						'UPDATE iapd_cc_codes SET exported_at = ? WHERE exported_at IS NULL AND id IN (' . implode( ',', $ids ) . ')',
						array( self::now() )
					);
				}
				flush();
			} while ( count( $list ) === 2000 );

			fclose( $out );
			exit;
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			wp_die( 'Export failed. See the PHP error log.' );
		}
	}

	/* =====================================================================
	 * 13. DASHBOARD
	 * =================================================================== */

	public static function admin_menu() {
		global $admin_page_hooks;
		$parent = isset( $admin_page_hooks['buzzjuice'] ) ? 'buzzjuice' : 'woocommerce';
		add_submenu_page( $parent, 'Coupon child codes', 'Child codes', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'dashboard' ) );
	}

	public static function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) || get_option( self::OPT_SCHEMA ) === self::SCHEMA ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>Coupon child codes: database tables are not installed. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Set up</a></p></div>';
	}

	private static function back( $msg, $error = false ) {
		set_transient( 'bzj_cc_admin_' . get_current_user_id(), array( $msg, $error ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::ready() ) {
			wp_die( 'Not allowed or database unavailable.', 403 );
		}
		check_admin_referer( $action );
	}

	private static function stats( $coupon_id = 0 ) {
		$r = self::row(
			"SELECT COUNT(*) AS total,
			        COALESCE(SUM(status = 'disabled'), 0) AS disabled,
			        COALESCE(SUM(status = 'active' AND max_uses > 0 AND use_count >= max_uses), 0) AS used,
			        COALESCE(SUM(status = 'active' AND (max_uses = 0 OR use_count < max_uses) AND (expires_at IS NULL OR expires_at > ?)), 0) AS available
			 FROM iapd_cc_codes WHERE coupon_id = ?",
			array( self::now(), (int) $coupon_id )
		);
		return array_map( 'intval', $r );
	}

	public static function handle_bulk() {
		self::guard( 'bzj_cc_bulk' );
		$status = isset( $_POST['status'] ) && 'active' === $_POST['status'] ? 'active' : 'disabled';
		$text   = isset( $_POST['codes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['codes'] ) ) : '';
		$keys   = array_map( array( __CLASS__, 'key' ), array_values( array_filter( preg_split( '/[\s,;]+/', $text ) ) ) );
		try {
			$n = 0;
			foreach ( array_chunk( $keys, 500 ) as $chunk ) {
				$n += self::run(
					'UPDATE iapd_cc_codes SET status = ? WHERE code_key IN (' . implode( ',', array_fill( 0, count( $chunk ), '?' ) ) . ')',
					array_merge( array( $status ), $chunk )
				);
			}
			self::audit( 'bulk_' . $status, 0, implode( ' ', array_slice( $keys, 0, 1000 ) ) );
			self::back( sprintf( '%d code(s) set to %s.', $n, $status ) );
		} catch ( Throwable $e ) {
			self::back( $e->getMessage(), true );
		}
	}

	public static function handle_batch_disable() {
		self::guard( 'bzj_cc_batch_disable' );
		$batch = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0;
		try {
			$n = self::run( "UPDATE iapd_cc_codes SET status = 'disabled' WHERE batch_id = ? AND (max_uses = 0 OR use_count < max_uses)", array( $batch ) );
			// Stop an unfinished batch from generating more.
			self::run( 'UPDATE iapd_cc_batches SET requested = generated WHERE id = ?', array( $batch ) );
			self::audit( 'batch_disabled', 0, 'Batch ' . $batch );
			self::back( sprintf( '%d unused code(s) disabled in batch %d.', $n, $batch ) );
		} catch ( Throwable $e ) {
			self::back( $e->getMessage(), true );
		}
	}

	public static function handle_retry_points() {
		self::guard( 'bzj_cc_retry_points' );
		try {
			$ok = self::run_points( isset( $_GET['rid'] ) ? absint( $_GET['rid'] ) : 0 );
			self::back( $ok ? 'Points applied.' : 'Points still not applied; see the error column.', ! $ok );
		} catch ( Throwable $e ) {
			self::back( $e->getMessage(), true );
		}
	}

	private static function table( array $head, array $rows ) {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . count( $head ) . '">Nothing to show.</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr><td>' . implode( '</td><td>', $r ) . '</td></tr>'; // Cells are escaped by the caller.
		}
		echo '</tbody></table>';
	}

	private static function link( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	public static function dashboard() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>Coupon child codes</h1>';

		$flash = get_transient( 'bzj_cc_admin_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'bzj_cc_admin_' . get_current_user_id() );
			echo '<div class="notice notice-' . ( $flash[1] ? 'error' : 'success' ) . '"><p>' . esc_html( $flash[0] ) . '</p></div>';
		}

		if ( ! self::db() ) {
			echo '<div class="notice notice-error"><p>' . esc_html( self::$db_error ) . '</p></div></div>';
			return;
		}
		if ( get_option( self::OPT_SCHEMA ) !== self::SCHEMA ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_install' ), 'bzj_cc_install' );
			echo '<p>Create the tables in the IAPD database (existing tables are left untouched).</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Install database tables</a></p></div>';
			return;
		}

		try {
			self::dashboard_body();
		} catch ( Throwable $e ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $e->getMessage() ) . '</p></div>';
		}
		echo '</div>';
	}

	private static function dashboard_body() {
		$coupon_id = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
		$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		echo '<h2>Campaigns</h2>';
		$rows = array();
		foreach ( self::rows( 'SELECT * FROM iapd_cc_campaigns ORDER BY updated_at DESC LIMIT 200' ) as $c ) {
			$id     = (int) $c['coupon_id'];
			$s      = self::stats( $id );
			$rows[] = array(
				self::link( admin_url( 'post.php?action=edit&post=' . $id ), $c['parent_code'] ),
				esc_html( $c['name'] ),
				esc_html( $c['mode'] ) . ( $c['enabled'] ? '' : ' (off)' ),
				$s['total'], $s['available'], (int) $c['redeemed_count'], $s['disabled'],
				self::link( admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . $id ), 'Codes' ) . ' | '
					. self::link( self::export_url( $id, 0, 'new' ), 'Export new' ),
			);
		}
		self::table( array( 'Coupon', 'Campaign', 'Use', 'Codes', 'Available', 'Redemptions', 'Disabled', '' ), $rows );

		if ( $coupon_id ) {
			echo '<h2>Batches</h2>';
			$rows = array();
			foreach ( self::rows( 'SELECT * FROM iapd_cc_batches WHERE coupon_id = ? ORDER BY id DESC LIMIT 100', array( $coupon_id ) ) as $b ) {
				$off    = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_batch_disable&batch_id=' . (int) $b['id'] ), 'bzj_cc_batch_disable' );
				$rows[] = array(
					(int) $b['id'], (int) $b['generated'] . ' / ' . (int) $b['requested'], esc_html( $b['distributor'] ),
					esc_html( $b['notes'] ), esc_html( $b['created_at'] ),
					self::link( self::export_url( $coupon_id, (int) $b['id'], 'available' ), 'Export' ) . ' | ' . self::link( $off, 'Disable unused' ),
				);
			}
			self::table( array( 'Batch', 'Codes', 'Distributor', 'Notes', 'Created (UTC)', '' ), $rows );
		}

		echo '<h2>Codes</h2><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<input type="number" name="coupon_id" placeholder="Coupon ID" value="' . esc_attr( $coupon_id ? $coupon_id : '' ) . '"> ';
		echo '<input type="search" name="s" placeholder="Code starts with" value="' . esc_attr( $search ) . '"> <button class="button">Filter</button></form><br>';

		$where  = array( '1=1' );
		$params = array();
		if ( $coupon_id ) {
			$where[]  = 'coupon_id = ?';
			$params[] = $coupon_id;
		}
		if ( '' !== $search ) {
			$where[]  = 'code_key LIKE ?';
			$params[] = addcslashes( self::key( $search ), '%_\\' ) . '%';
		}
		$params[] = ( $paged - 1 ) * 50;
		$rows     = array();
		$list     = self::rows( 'SELECT * FROM iapd_cc_codes WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT ?, 50', $params );
		foreach ( $list as $c ) {
			$rows[] = array(
				(int) $c['serial'],
				'<code>' . esc_html( $c['code'] ) . '</code>',
				(int) $c['coupon_id'],
				(int) $c['batch_id'],
				esc_html( $c['status'] ),
				(int) $c['use_count'] . ' / ' . ( (int) $c['max_uses'] ? (int) $c['max_uses'] : '&infin;' ),
				esc_html( (string) $c['last_used_at'] ),
			);
		}
		self::table( array( 'Serial', 'Code', 'Coupon ID', 'Batch', 'Status', 'Uses', 'Last used (UTC)' ), $rows );

		$base = admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . $coupon_id . '&s=' . rawurlencode( $search ) );
		echo '<p>';
		if ( $paged > 1 ) {
			echo self::link( $base . '&paged=' . ( $paged - 1 ), '« Newer' ) . ' &nbsp; ';
		}
		if ( 50 === count( $list ) ) {
			echo self::link( $base . '&paged=' . ( $paged + 1 ), 'Older »' );
		}
		echo '</p>';

		echo '<h2>Disable or re-enable codes</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="bzj_cc_bulk">';
		wp_nonce_field( 'bzj_cc_bulk' );
		echo '<textarea name="codes" rows="4" cols="60" required placeholder="One code per line"></textarea><p>';
		echo '<button class="button" name="status" value="disabled">Disable</button> ';
		echo '<button class="button" name="status" value="active">Enable</button></p></form>';

		$rows = array();
		foreach ( self::rows(
			"SELECT r.id, r.order_id, r.user_id, r.points_amount, r.points_type, r.points_status, r.points_error, c.code
			 FROM iapd_cc_redemptions r INNER JOIN iapd_cc_codes c ON c.id = r.code_id
			 WHERE r.status = 'redeemed' AND r.points_status IN ('pending','failed','processing') ORDER BY r.id DESC LIMIT 50"
		) as $p ) {
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_retry_points&rid=' . (int) $p['id'] ), 'bzj_cc_retry_points' );
			$rows[] = array(
				esc_html( $p['code'] ), (int) $p['order_id'], (int) $p['user_id'],
				esc_html( (float) $p['points_amount'] . ' ' . $p['points_type'] ),
				esc_html( $p['points_status'] . ' ' . $p['points_error'] ), self::link( $url, 'Retry' ),
			);
		}
		if ( $rows ) {
			echo '<h2>Points needing attention</h2>';
			self::table( array( 'Code', 'Order', 'User', 'Points', 'Status', '' ), $rows );
		}

		echo '<h2>Recent activity</h2>';
		$rows = array();
		foreach ( self::rows( 'SELECT * FROM iapd_cc_audit ORDER BY id DESC LIMIT 25' ) as $a ) {
			$rows[] = array(
				esc_html( $a['created_at'] ), esc_html( $a['action'] ), (int) $a['coupon_id'], (int) $a['user_id'],
				esc_html( wp_html_excerpt( $a['details'], 120, '…' ) ),
			);
		}
		self::table( array( 'When (UTC)', 'Action', 'Coupon ID', 'User', 'Details' ), $rows );
	}
}

BZJ_Child_Codes::init();