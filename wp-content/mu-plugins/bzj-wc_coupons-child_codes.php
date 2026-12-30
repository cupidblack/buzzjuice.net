<?php
/**
 * Plugin Name: BZJ WooCommerce Coupon Child Codes
 * Description: Unique child codes for WooCommerce coupons: generation, checkout redemption, service-card export, redemption hub and content gating, with an add-on API. Data lives in koware_iapd.
 * Version:     6.3.0
 * Requires PHP: 7.4
 * Author:      Buzzjuice / Koware
 *
 * Install as: wp-content/mu-plugins/bzj-wc_coupons-child_codes.php (overwrites version 1.0.0).
 * Tables:     wc_cc_campaigns, wc_cc_batches, wc_cc_codes, wc_cc_redemptions, wc_cc_audit.
 * After upload: Buzzjuice > Child codes > Install / upgrade database tables.
 *             If version 1.0.0 data exists (iapd_wc_cc_*), then click Import. Old tables are not changed.
 *
 * Optional wp-config.php constants:
 *   BZJ_CC_DB_HELPER  Absolute path to db_helpers.php (default: ABSPATH . 'shared/db_helpers.php').
 *   BZJ_CC_DB_NAME    Required IAPD database name (default: koware_iapd).
 *   BZJ_CC_IP_HEADER  Only behind a proxy/CDN: the $_SERVER key that carries the visitor's IP,
 *                     e.g. 'HTTP_CF_CONNECTING_IP'. Set it ONLY if your proxy overwrites that header.
 *
 * Content gates lock everyone, administrators included (editors can still edit and preview drafts).
 * A logged-in unlock is bound to that account. A logged-out unlock is bound to the visitor's IP
 * AND the browser that entered the code; the same IP may re-enter the code without spending a use.
 *
 * Shortcodes:
 *   [bzj_cc_redeem results_url="/my-rewards/" button="Check code"]
 *   [bzj_content_gate coupon="123"]hidden content[/bzj_content_gate]
 *   [bzj_child_code_gate coupon_id="123"] still works for 1.0.0 pages.
 *
 * Model: one campaign row per parent coupon, one indexed row per child code, and one
 * redemption row per use. A code can carry several capabilities (discount, content access,
 * and any an add-on registers). Uses are counted per code AND per capability, so using one
 * leaves the others available. "Uses per code" is the allowance for each capability.
 * The coupon's own usage limits apply to the discount only; its expiry and email
 * restrictions apply to everything. Lock order is always campaign -> code -> redemption.
 *
 * ADD-ONS
 * File name: wp-content/mu-plugins/bzj-wc_coupons-child_codes-addon_{name}.php
 * WordPress loads it BEFORE this file (alphabetical order), so at file level an add-on only
 * registers hooks. Call BZJ_WC_CC methods inside callbacks, never at file level.
 *
 *   add_filter( 'bzj_cc_addons', function ( $addons ) {
 *       $addons['name'] = array(                 // Same {name} as in the file name.
 *           'label'     => 'Tab label',
 *           'available' => function () { return true; },   // true, or a string saying what is missing.
 *           'tab'       => function ( $coupon_id, $coupon, $campaign ) {},  // Print form fields.
 *           'save'      => function ( $coupon_id, $coupon, $campaign ) {},  // Nonce and capability already checked.
 *       );
 *       return $addons;
 *   } );
 *
 * Filters:
 *   bzj_cc_blocker ( $reason, $row, $ctx )  Return a message to refuse a code. $ctx['channel'] is the capability key.
 *   bzj_cc_capabilities ( $caps, $row, $user_id )  Add what this code can do. Return nothing for codes it does not apply to.
 *        $caps['mycred'] = array(                // Key: up to 32 characters; 'discount' and 'gate' are taken.
 *            'label'       => '50 points',
 *            'description' => 'Added to your points balance.',
 *            'login'       => true,              // Default true.
 *            'max_uses'    => 1,                 // Optional; default is the code's allowance. 0 = unlimited.
 *            'apply'       => fn( $redemption_id, $row, $user_id ) => true|WP_Error,
 *            // or 'url'   => 'https://...',     // A link only; record the use later with use_capability().
 *        );
 *        WP_Error means nothing was delivered and the use is returned. An exception means the outcome
 *        is unknown: the use stays counted and can be retried, so 'apply' MUST be idempotent per redemption ID.
 * Actions:
 *   bzj_cc_redeemed ( $redemption, $row )     After a use is counted (checkout, redeem or gate).
 *   bzj_cc_reversed ( $redemption, $order )   After a paid order is refunded or cancelled.
 * API: BZJ_WC_CC::use_capability( $code, $key, $user_id ), times_used( $code, $key ), find_code(), get_campaign(), get_code_attributes(), set_code_attributes(), database().
 */

defined( 'ABSPATH' ) || exit;

// Guard with a constant: PHP declares the class at compile time, so class_exists() would always be true here.
if ( defined( 'BZJ_WC_CC_VERSION' ) ) {
	return;
}
define( 'BZJ_WC_CC_VERSION', '6.3.0' );

/**
 * Access rules: expiry, periodic reset, CSS gates, unlock scope, role bypass, blur and tiers.
 * Settings live in coupon post meta, so locks stay in place when the IAPD database is down.
 */
trait BZJ_CC_Access_Rules {

	private static $rules_cache = array();

	public static function rules( $coupon_id ) {
		$coupon_id = (int) $coupon_id;
		if ( ! isset( self::$rules_cache[ $coupon_id ] ) ) {
			$r = get_post_meta( $coupon_id, '_bzj_cc_rules', true );
			self::$rules_cache[ $coupon_id ] = array_merge(
				array(
					'expiry' => '', 'reset_days' => 0, 'reset_discount' => 1, 'reset_tier' => 0,
					'content_all' => 0, 'css_all' => 0, 'everything' => 0, 'bypass_content' => array(), 'bypass_css' => array(),
					'blur' => 0, 'blur_height' => 320, 'below' => '', 'below_url' => '', 'below_text' => '', 'below_gate' => 1, 'below_hub' => 1,
					'tiers' => array(), 'count_any' => 0, 'css' => array(), 'tier_content' => array(),
				),
				is_array( $r ) ? $r : array()
			);
		}
		return self::$rules_cache[ $coupon_id ];
	}

	/** Reads the posted settings. Returns the posts that need a tier or role to view. */
	private static function save_rules( $coupon_id, array $in ) {
		$text  = function ( $a, $k ) {
			return isset( $a[ $k ] ) && is_scalar( $a[ $k ] ) ? sanitize_text_field( (string) $a[ $k ] ) : '';
		};
		$roles = function ( $v ) {
			return array_values( array_intersect( array_map( 'sanitize_key', (array) $v ), array_keys( wp_roles()->get_names() ) ) );
		};
		$rows  = function ( $k ) use ( $in ) {
			return isset( $in[ $k ] ) && is_array( $in[ $k ] ) ? array_filter( $in[ $k ], 'is_array' ) : array();
		};

		$tiers = array();
		foreach ( $rows( 'tiers' ) as $t ) {
			$codes = (int) $text( $t, 'codes' );
			if ( $codes > 0 ) {
				$tiers[] = array(
					'codes'       => $codes,
					'title'       => $text( $t, 'title' ),
					'description' => isset( $t['description'] ) ? wp_kses_post( (string) $t['description'] ) : '',
				);
			}
		}
		usort( $tiers, function ( $a, $b ) {
			return $a['codes'] - $b['codes'];
		} );

		$css = array();
		$bad = array();
		foreach ( $rows( 'css' ) as $c ) {
			$selector = trim( $text( $c, 'selector' ) );
			if ( '' === $selector ) {
				continue;
			}
			if ( ! self::parse_selector( $selector ) ) {
				$bad[] = $selector;
				continue;
			}
			$id    = preg_match( '/^[a-z0-9]{8}$/', $text( $c, 'id' ) ) ? $text( $c, 'id' ) : strtolower( wp_generate_password( 8, false ) );
			$css[] = array(
				'id'      => $id,
				'selector' => $selector,
				'message' => $text( $c, 'message' ),
				'tier'    => absint( $text( $c, 'tier' ) ),
				'roles'   => $roles( isset( $c['roles'] ) ? $c['roles'] : array() ),
			);
		}
		if ( $bad ) {
			self::error_notice( 'these CSS identifiers were not saved (use .class, #id, tag.class or [attribute="value"]): ' . implode( ', ', $bad ) );
		}

		$tier_content = array();
		foreach ( $rows( 'tier_content' ) as $row ) {
			$tier = absint( $text( $row, 'tier' ) );
			$who  = $roles( isset( $row['roles'] ) ? $row['roles'] : array() );
			foreach ( array_filter( array_map( 'absint', isset( $row['posts'] ) ? (array) $row['posts'] : array() ) ) as $pid ) {
				if ( $tier || $who ) {
					$tier_content[ $pid ] = array( 'tier' => $tier, 'roles' => $who );
				}
			}
		}

		$expiry = $text( $in, 'code_expiry' );
		update_post_meta( $coupon_id, '_bzj_cc_rules', wp_slash( array(
			'expiry'         => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expiry ) ? $expiry : '',
			'reset_days'     => min( 3650, absint( $text( $in, 'reset_days' ) ) ),
			'reset_discount' => isset( $in['reset_discount'] ) ? 1 : 0,
			'reset_tier'     => isset( $in['reset_tier'] ) ? 1 : 0,
			'content_all'    => isset( $in['content_all'] ) ? 1 : 0,
			'css_all'        => isset( $in['css_all'] ) ? 1 : 0,
			'everything'     => isset( $in['everything'] ) ? 1 : 0,
			'bypass_content' => $roles( isset( $in['bypass_content'] ) ? $in['bypass_content'] : array() ),
			'bypass_css'     => $roles( isset( $in['bypass_css'] ) ? $in['bypass_css'] : array() ),
			'blur'           => isset( $in['blur'] ) ? 1 : 0,
			'blur_height'    => max( 120, min( 2000, (int) $text( $in, 'blur_height' ) ) ),
			'below'          => isset( $in['below'] ) ? wp_kses_post( (string) $in['below'] ) : '',
			'below_url'      => esc_url_raw( $text( $in, 'below_url' ) ),
			'below_text'     => $text( $in, 'below_text' ),
			'below_gate'     => isset( $in['below_gate'] ) ? 1 : 0,
			'below_hub'      => isset( $in['below_hub'] ) ? 1 : 0,
			'tiers'          => $tiers,
			'count_any'      => isset( $in['count_any'] ) ? 1 : 0,
			'css'            => $css,
			'tier_content'   => $tier_content,
		) ) );
		unset( self::$rules_cache[ (int) $coupon_id ] );

		$index = array_diff( array_map( 'intval', (array) get_option( 'bzj_cc_css_coupons', array() ) ), array( (int) $coupon_id ) );
		if ( $css ) {
			$index[] = (int) $coupon_id;
		}
		update_option( 'bzj_cc_css_coupons', array_values( $index ), true );

		return array_keys( $tier_content );
	}

	/* ---- Expiry and reset ---- */

	/** Earliest of the batch, campaign and coupon expiry as a timestamp; 0 = never. */
	private static function expiry_ts( $coupon_id, $code_expires_at = null ) {
		$all = array();
		if ( $code_expires_at ) {
			$all[] = strtotime( $code_expires_at . ' UTC' );
		}
		$rules = self::rules( $coupon_id );
		if ( $rules['expiry'] ) {
			$all[] = strtotime( get_gmt_from_date( $rules['expiry'] . ' 23:59:59' ) . ' UTC' );
		}
		$parent = self::parent_coupon( $coupon_id );
		if ( $parent->get_date_expires() ) {
			$all[] = $parent->get_date_expires()->getTimestamp();
		}
		return $all ? (int) min( $all ) : 0;
	}

	private static function is_expired( $coupon_id, $code_expires_at = null ) {
		$ts = self::expiry_ts( $coupon_id, $code_expires_at );
		return $ts && $ts < time();
	}

	/** Uses older than this no longer count. Resets stop at the expiry date. */
	private static function reset_cutoff( $coupon_id, $channel, $code_expires_at = null ) {
		$rules = self::rules( $coupon_id );
		if ( ! $rules['reset_days'] || ( 'discount' === $channel && ! $rules['reset_discount'] ) ) {
			return '1970-01-01 00:00:00';
		}
		$expiry = self::expiry_ts( $coupon_id, $code_expires_at );
		$now    = $expiry ? min( time(), $expiry ) : time();
		return gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS * (int) $rules['reset_days'] );
	}

	private static function access_days( $coupon_id ) {
		$rules = self::rules( $coupon_id );
		return $rules['reset_days'] ? (int) $rules['reset_days'] : (int) self::gate_config( $coupon_id )['days'];
	}

	/* ---- Who may view what ---- */

	private static function has_role( array $roles ) {
		return $roles && is_user_logged_in() && array_intersect( $roles, (array) wp_get_current_user()->roles );
	}

	/** The post that carries the gate: a LearnDash lesson without its own gate belongs to its course. */
	private static function target_post( $post_id ) {
		if ( function_exists( 'learndash_get_course_id' ) && ! get_post_meta( $post_id, '_bzj_cc_gate', true )
			&& in_array( get_post_type( $post_id ), array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ), true ) ) {
			$course = (int) learndash_get_course_id( $post_id );
			return $course ? $course : (int) $post_id;
		}
		return (int) $post_id;
	}

	private static function post_rule( $coupon_id, $post_id ) {
		$all = self::rules( $coupon_id )['tier_content'];
		$id  = self::target_post( $post_id );
		return isset( $all[ $id ] ) ? $all[ $id ] : array( 'tier' => 0, 'roles' => array() );
	}

	/**
	 * $target is 'p:<post id>' or 'c:<css gate id>'; $rule is that item's tier and roles.
	 * A tier rule cannot be met by entering a single code.
	 */
	private static function can_view( $coupon_id, $target, array $rule ) {
		$rules = self::rules( $coupon_id );
		if ( self::has_role( $rules[ 'c:' === substr( $target, 0, 2 ) ? 'bypass_css' : 'bypass_content' ] ) || self::has_role( $rule['roles'] ) ) {
			return true;
		}
		if ( $rule['tier'] ) {
			return self::tier_level( $coupon_id, true ) >= $rule['tier'];
		}
		return self::has_access( $coupon_id, $target );
	}

	/** Decided from the stored use every time. Anything uncertain means no access. */
	private static function has_access( $coupon_id, $target ) {
		try {
			$who = self::ready() ? self::identity() : null;
			if ( ! $who ) {
				return false;
			}
			$rules  = self::rules( $coupon_id );
			$kind   = substr( $target, 0, 2 );
			$covers = 'u.target = ?';
			$params = array( $target );
			if ( $rules['everything'] ) {
				$covers = '1=1';
				$params = array();
			} elseif ( ( 'p:' === $kind && $rules['content_all'] ) || ( 'c:' === $kind && $rules['css_all'] ) ) {
				$covers = 'u.target LIKE ?';
				$params = array( $kind . '%' );
			}
			$sql = "SELECT c.expires_at FROM wc_cc_redemptions r
				INNER JOIN wc_cc_unlocks u ON u.redemption_id = r.id AND $covers
				INNER JOIN wc_cc_codes c ON c.id = r.code_id
				INNER JOIN wc_cc_campaigns a ON a.coupon_id = r.coupon_id
				WHERE r.coupon_id = ? AND r.channel = 'gate' AND r.status = 'redeemed' AND c.status = 'active' AND a.enabled = 1
				AND r.updated_at > ? AND " . ( get_current_user_id() ? 'r.user_id = ?' : 'r.user_id = 0 AND r.ip = ?' );
			array_push( $params, (int) $coupon_id, self::now( -DAY_IN_SECONDS * self::access_days( $coupon_id ) ), $who[1] );
			if ( ! get_current_user_id() ) { // A shared IP is not enough: this browser must have entered the card.
				$sql     .= ' AND r.code_id = ?';
				$params[] = self::cookie_code( $coupon_id );
			}
			foreach ( self::rows( $sql . ' LIMIT 20', $params ) as $row ) {
				if ( ! self::is_expired( $coupon_id, $row['expires_at'] ) ) {
					return true;
				}
			}
			return false;
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return false;
		}
	}

	/* ---- Locked box ---- */

	/** Blurred stand-in with the shape of the text but none of its letters. */
	private static function decoy( $html ) {
		$text = preg_replace( '~<(script|style|template)\b.*?</\1\s*>~is', ' ', (string) $html );
		$text = trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( strip_shortcodes( (string) $text ) ), ENT_QUOTES, 'UTF-8' ) ) );
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 1800 ) : substr( $text, 0, 1800 );
		if ( strlen( $text ) < 200 ) {
			$text .= str_repeat( ' xxxxxx xxxx xxxxxxxx xx xxxxx', 12 );
		}
		$text = (string) preg_replace_callback( '/[\p{L}\p{N}]/u', function () {
			return chr( wp_rand( 97, 122 ) );
		}, $text );
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', str_split( $text, 260 ) ) ) . '</p>';
	}

	private static function below_html( $coupon_id, $where ) {
		$r = self::rules( $coupon_id );
		if ( ! $r[ 'below_' . $where ] || ( '' === $r['below'] && '' === $r['below_url'] ) ) {
			return '';
		}
		$link = $r['below_url'] ? '<a href="' . esc_url( $r['below_url'] ) . '">' . esc_html( $r['below_text'] ? $r['below_text'] : 'Find out more' ) . '</a>' : '';
		return '<div class="bzj-below">' . wp_kses_post( wpautop( $r['below'] ) ) . ( $link ? '<p>' . $link . '</p>' : '' ) . '</div>';
	}

	/** $decoy is safe placeholder markup, or '' for no blur. */
	private static function lock_box( $coupon_id, $inner, $decoy ) {
		$form = '<div class="bzj-gate">' . $inner . self::below_html( $coupon_id, 'gate' ) . '</div>';
		if ( '' === $decoy ) {
			return $form;
		}
		$h = (int) self::rules( $coupon_id )['blur_height'];
		return '<style>.bzj-lock{display:grid}.bzj-lock>*{grid-area:1/1;min-width:0}.bzj-decoy{max-height:' . $h . 'px;overflow:hidden;filter:blur(6px);user-select:none;pointer-events:none;opacity:.55}'
			. '.bzj-lock>.bzj-gate{align-self:center;justify-self:center;max-width:26rem;padding:1rem;text-align:center;position:relative;z-index:1}</style>'
			. '<div class="bzj-lock"><div class="bzj-decoy" aria-hidden="true">' . $decoy . '</div>' . $form . '</div>';
	}

	private static function login_hint( $return_url ) {
		if ( is_user_logged_in() ) {
			return '<p><small>Signed in as ' . esc_html( wp_get_current_user()->user_login ) . '. The code will be linked to this account.</small></p>';
		}
		return '<p><small>The code will be linked to this device and network. <a href="' . esc_url( wp_login_url( $return_url ) ) . '">Log in first</a> to use it on any device.</small></p>';
	}

	/** Form shown for one locked item. $hidden identifies the item. */
	private static function unlock_prompt( $coupon_id, array $rule, $message, array $hidden ) {
		$back = self::current_url();
		$html = self::flash() . '<p>' . esc_html( $message ) . '</p>';
		if ( $rule['tier'] ) {
			$tiers = self::rules( $coupon_id )['tiers'];
			$name  = isset( $tiers[ $rule['tier'] - 1 ] ) ? self::tier_name( $tiers, $rule['tier'] ) : 'a higher tier';
			$need  = isset( $tiers[ $rule['tier'] - 1 ] ) ? max( 0, $tiers[ $rule['tier'] - 1 ]['codes'] - self::tier_count( $coupon_id, true ) ) : 0;
			$html .= '<p><strong>Requires ' . esc_html( $name ) . '.</strong>' . ( $need ? ' ' . (int) $need . ' more code(s) needed.' : '' ) . '</p>'
				. self::code_form( 'bzj_cc_tier', 'Redeem for tier', array( 'coupon_id' => (int) $coupon_id, 'back' => $back ) );
		} else {
			$html .= self::code_form( 'bzj_cc_unlock', 'Unlock', $hidden );
		}
		return $html . self::login_hint( $back );
	}

	private static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		$url  = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $uri;
		return remove_query_arg( array( 'bzj_msg', 'bzj_code' ), $url );
	}

	/* ---- CSS gates ---- */

	/** Supports one compound selector: tag, .class, #id, [attr] and [attr="value"]. */
	private static function parse_selector( $selector ) {
		if ( ! preg_match( '/^([a-z][a-z0-9-]*)?((?:[.#][A-Za-z0-9_-]+|\[[a-zA-Z_:][\w:.-]*(?:=["\']?[^"\'\]]*["\']?)?\])+)$/i', $selector, $m ) ) {
			return null;
		}
		$out = array( 'tag' => strtolower( $m[1] ), 'classes' => array(), 'attrs' => array() );
		preg_match_all( '/\.([A-Za-z0-9_-]+)|#([A-Za-z0-9_-]+)|\[([\w:.-]+)(?:=["\']?([^"\'\]]*)["\']?)?\]/', $m[2], $parts, PREG_SET_ORDER );
		foreach ( $parts as $p ) {
			if ( '' !== $p[1] ) {
				$out['classes'][] = $p[1];
			} elseif ( isset( $p[2] ) && '' !== $p[2] ) {
				$out['attrs']['id'] = $p[2];
			} else {
				$out['attrs'][ strtolower( $p[3] ) ] = isset( $p[4] ) ? $p[4] : null;
			}
		}
		return $out;
	}

	private static function tag_matches( array $sel, $tag, $attr_string ) {
		if ( $sel['tag'] && $sel['tag'] !== $tag ) {
			return false;
		}
		preg_match_all( '/([^\s=\/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/', $attr_string, $m, PREG_SET_ORDER );
		$attrs = array();
		foreach ( $m as $a ) {
			$attrs[ strtolower( $a[1] ) ] = html_entity_decode( implode( '', array_slice( $a, 2 ) ), ENT_QUOTES, 'UTF-8' );
		}
		if ( $sel['classes'] && array_diff( $sel['classes'], preg_split( '/\s+/', isset( $attrs['class'] ) ? $attrs['class'] : '', -1, PREG_SPLIT_NO_EMPTY ) ) ) {
			return false;
		}
		foreach ( $sel['attrs'] as $name => $value ) {
			if ( ! isset( $attrs[ $name ] ) || ( null !== $value && $attrs[ $name ] !== $value ) ) {
				return false;
			}
		}
		return true;
	}

	/** Tags of an HTML string as [start, end, closing, name, attributes]; comments and script text are skipped. */
	private static function tags( $html ) {
		$out = array();
		$pos = 0;
		while ( false !== ( $i = strpos( $html, '<', $pos ) ) ) {
			$pos = $i + 1;
			if ( 0 === substr_compare( $html, '<!--', $i, 4 ) ) {
				$end = strpos( $html, '-->', $i + 4 );
				$pos = false === $end ? strlen( $html ) : $end + 3;
				continue;
			}
			if ( ! preg_match( '~\G<(/?)([a-zA-Z][^\s/>]*+)((?:[^\'">]++|"[^"]*+"|\'[^\']*+\')*+)>~', $html, $m, 0, $i ) ) {
				continue;
			}
			$name  = strtolower( $m[2] );
			$pos   = $i + strlen( $m[0] );
			$out[] = array( $i, $pos, '/' === $m[1], $name, $m[3] );
			if ( '/' !== $m[1] && in_array( $name, array( 'script', 'style', 'textarea', 'title' ), true ) ) {
				$end = stripos( $html, '</' . $name, $pos );
				$pos = false === $end ? strlen( $html ) : $end;
			}
		}
		return $out;
	}

	/** Replaces every element matched by a lock with its code box. Nothing inside is sent. */
	private static function css_replace( $html, array $locks ) {
		$tags = self::tags( $html );
		$void = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );
		$out  = '';
		$done = 0;
		$n    = count( $tags );
		for ( $i = 0; $i < $n; $i++ ) {
			list( $start, $end, $closing, $name, $attrs ) = $tags[ $i ];
			if ( $closing || $start < $done || in_array( $name, array( 'html', 'head' ), true ) ) {
				continue;
			}
			foreach ( $locks as $lock ) {
				if ( ! self::tag_matches( $lock['sel'], $name, $attrs ) ) {
					continue;
				}
				$stop = $end;
				$to   = $end;
				if ( ! in_array( $name, $void, true ) ) {
					$depth = 1;
					$stop  = null;
					for ( $j = $i + 1; $j < $n; $j++ ) {
						if ( $tags[ $j ][3] !== $name ) {
							continue;
						}
						$depth += $tags[ $j ][2] ? -1 : 1;
						if ( 0 === $depth ) {
							$stop = $tags[ $j ][0];
							$to   = $tags[ $j ][1];
							break;
						}
					}
					if ( null === $stop ) { // Never closed: lock everything that follows.
						$body = stripos( $html, '</body', $end );
						$stop = false === $body ? strlen( $html ) : $body;
						$to   = $stop;
					}
				}
				$box = str_replace( '{DECOY}', $lock['blur'] ? self::decoy( substr( $html, $end, $stop - $end ) ) : '', $lock['box'] );
				if ( 'body' === $name ) {
					$new = substr( $html, $start, $end - $start ) . $box . '</body>';
				} elseif ( 'tr' === $name ) {
					$new = '<tr><td colspan="99">' . $box . '</td></tr>';
				} elseif ( in_array( $name, array( 'li', 'td', 'th' ), true ) ) {
					$new = "<$name>$box</$name>";
				} else {
					$new = '<div class="bzj-css-locked">' . $box . '</div>';
				}
				$out .= substr( $html, $done, $start - $done ) . $new;
				$done = $to;
				break;
			}
		}
		return $out . substr( $html, $done );
	}

	/** The CSS gates the current visitor may not pass, with their boxes built in advance. */
	private static function css_locks() {
		$locks = array();
		foreach ( (array) get_option( 'bzj_cc_css_coupons', array() ) as $coupon_id ) {
			if ( in_array( get_post_status( $coupon_id ), array( false, 'trash' ), true ) ) {
				continue;
			}
			$rules = self::rules( $coupon_id );
			foreach ( $rules['css'] as $c ) {
				$sel = self::parse_selector( $c['selector'] );
				if ( ! $sel || self::can_view( (int) $coupon_id, 'c:' . $c['id'], $c ) ) {
					continue;
				}
				$inner = self::unlock_prompt(
					$coupon_id, $c,
					$c['message'] ? $c['message'] : 'This section needs an access code.',
					array( 'coupon_id' => (int) $coupon_id, 'css' => $c['id'], 'back' => self::current_url() )
				);
				// The box is built now because an output handler must not call code that buffers output.
				$locks[] = array( 'sel' => $sel, 'blur' => (bool) $rules['blur'], 'box' => self::lock_box( $coupon_id, $inner, $rules['blur'] ? '{DECOY}' : '' ) );
			}
		}
		return $locks;
	}

	public static function css_buffer() {
		if ( ! get_option( 'bzj_cc_css_coupons' ) || is_feed() || is_robots() || isset( $_GET['elementor-preview'] ) && current_user_can( 'edit_posts' ) ) {
			return;
		}
		// Set before deciding: an unlocked visitor must not leave a readable copy in a shared cache.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		$locks = self::css_locks();
		if ( ! $locks ) {
			return;
		}
		$buffer = '';
		ob_start( function ( $chunk, $phase ) use ( &$buffer, $locks ) {
			if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
				$buffer = '';
			}
			$buffer .= $chunk;
			return ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ? self::css_replace( $buffer, $locks ) : '';
		} );
	}

	/** For content that leaves WordPress without passing the page buffer (REST, feeds, excerpts). */
	private static function css_strip( $html ) {
		if ( ! get_option( 'bzj_cc_css_coupons' ) ) {
			return $html;
		}
		$locks = self::css_locks();
		return $locks ? self::css_replace( (string) $html, $locks ) : $html;
	}

	/* ---- Tiers ---- */

	private static function tier_name( array $tiers, $n ) {
		return 'Tier ' . (int) $n . ( '' !== $tiers[ $n - 1 ]['title'] ? ' (' . $tiers[ $n - 1 ]['title'] . ')' : '' );
	}

	/** Codes this account, or this IP when logged out, has put towards a coupon's tiers. */
	private static function tier_count( $coupon_id, $for_access = false ) {
		try {
			$who = self::ready() ? self::identity() : null;
			// Viewing by tier while logged out also needs the cookie set when this browser redeemed.
			if ( ! $who || ( $for_access && ! get_current_user_id() && ! self::tier_cookie_ok( $coupon_id ) ) ) {
				return 0;
			}
			return (int) self::val( "SELECT COUNT(*) FROM wc_cc_tier_credits WHERE coupon_id = ? AND {$who[0]}", array( (int) $coupon_id, $who[1] ) );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return 0;
		}
	}

	/** 0 = no tier; 1 = first tier, and so on. */
	private static function tier_level( $coupon_id, $for_access = false ) {
		$count = self::tier_count( $coupon_id, $for_access );
		$level = 0;
		foreach ( self::rules( $coupon_id )['tiers'] as $t ) {
			$level += $count >= $t['codes'] ? 1 : 0;
		}
		return $level;
	}

	private static function tier_sign( $coupon_id ) {
		return hash_hmac( 'sha256', 'tier|' . (int) $coupon_id . '|' . self::client_ip(), wp_salt( 'auth' ) );
	}

	private static function tier_cookie_ok( $coupon_id ) {
		$name = 'bzj_cc_t' . (int) $coupon_id;
		return ! empty( $_COOKIE[ $name ] ) && hash_equals( self::tier_sign( $coupon_id ), sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
	}

	/** Adds one credit if this code still has one to give this person. Call inside a transaction. */
	private static function tier_credit( $coupon_id, $code_id, $max, $user_id, $ip, $via ) {
		if ( ! $user_id && '' === (string) $ip ) {
			return 'no-identity';
		}
		$rules = self::rules( $coupon_id );
		$since = '1970-01-01 00:00:00'; // By default a reset code cannot earn tier credit twice.
		if ( $rules['reset_tier'] && $rules['reset_days'] ) {
			$since = self::reset_cutoff( $coupon_id, 'tier' );
		}
		$mine = $user_id ? array( 'user_id = ?', (int) $user_id ) : array( 'user_id = 0 AND ip = ?', (string) $ip );
		if ( self::val( "SELECT id FROM wc_cc_tier_credits WHERE code_id = ? AND created_at > ? AND {$mine[0]} LIMIT 1", array( (int) $code_id, $since, $mine[1] ) ) ) {
			return 'counted';
		}
		if ( $max && (int) self::val( 'SELECT COUNT(*) FROM wc_cc_tier_credits WHERE code_id = ? AND created_at > ?', array( (int) $code_id, $since ) ) >= $max ) {
			return 'used';
		}
		$user = $user_id ? get_userdata( $user_id ) : false;
		self::run(
			'INSERT INTO wc_cc_tier_credits (coupon_id, code_id, user_id, user_login, ip, via, created_at) VALUES (?,?,?,?,?,?,?)',
			array( (int) $coupon_id, (int) $code_id, (int) $user_id, $user ? substr( $user->user_login, 0, 60 ) : '', substr( (string) $ip, 0, 45 ), substr( $via, 0, 32 ), self::now() )
		);
		return 'added';
	}

	/** @return array{0:bool,1:string,2:int} */
	private static function redeem_tier( $code ) {
		try {
			$row = self::ready() ? self::find( $code, true ) : null;
			if ( ! $row ) {
				return array( false, self::ready() ? 'Invalid code.' : 'Redemption is temporarily unavailable.', 0 );
			}
			$coupon_id = (int) $row['coupon_id'];
			if ( ! self::rules( $coupon_id )['tiers'] ) {
				return array( false, 'This code does not count towards a tier.', $coupon_id );
			}
			$result = self::tx( function () use ( $row, $coupon_id ) {
				self::row( 'SELECT id FROM wc_cc_codes WHERE id = ? FOR UPDATE', array( (int) $row['id'] ) );
				$reason = self::blocker( $row, array_merge( self::context( 'tier', get_current_user_id() ), array( 'consume' => false ) ) );
				if ( $reason ) {
					throw new DomainException( $reason );
				}
				return self::tier_credit( $coupon_id, $row['id'], (int) $row['max_uses'], get_current_user_id(), self::client_ip(), 'tier' );
			} );
			if ( 'used' === $result ) {
				return array( false, 'This code has already been redeemed for a tier.', $coupon_id );
			}
			if ( 'no-identity' === $result ) {
				return array( false, 'Your network address could not be read. Please log in and try again.', $coupon_id );
			}
			if ( ! get_current_user_id() ) {
				setcookie( 'bzj_cc_t' . $coupon_id, self::tier_sign( $coupon_id ), array(
					'expires' => time() + YEAR_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN,
					'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
				) );
			}
			return array( true, 'counted' === $result ? 'This code is already counted in your tier.' : 'Code added to your tier.', $coupon_id );
		} catch ( DomainException $e ) {
			return array( false, $e->getMessage(), 0 );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return array( false, 'The code could not be checked. Please try again.', 0 );
		}
	}

	public static function handle_tier() {
		check_admin_referer( 'bzj_cc_tier', '_bzj_nonce' );
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		if ( ! empty( $_POST['back'] ) ) {
			$back = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['back'] ) ), $back );
		}
		if ( ! self::rate_ok( 'tier' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$result = self::redeem_tier( self::posted_code() );
		self::flash_redirect( $back, $result[1], $result[0] );
	}

	/** Codes used, current tier, its description and what the next one takes. */
	private static function tier_summary( $coupon_id ) {
		$tiers = self::rules( $coupon_id )['tiers'];
		if ( ! $tiers ) {
			return '';
		}
		$count = self::tier_count( $coupon_id );
		$level = self::tier_level( $coupon_id );
		$html  = '<p>Codes redeemed towards tiers: <strong>' . (int) $count . '</strong><br>Your tier: <strong>'
			. esc_html( $level ? self::tier_name( $tiers, $level ) : 'none yet' ) . '</strong></p>';
		if ( $level && '' !== $tiers[ $level - 1 ]['description'] ) {
			$html .= '<div class="bzj-tier-description">' . wp_kses_post( wpautop( $tiers[ $level - 1 ]['description'] ) ) . '</div>';
		}
		if ( isset( $tiers[ $level ] ) ) {
			$html .= '<p>' . (int) ( $tiers[ $level ]['codes'] - $count ) . ' more code(s) to reach ' . esc_html( self::tier_name( $tiers, $level + 1 ) ) . '.</p>';
		}
		return $html;
	}

	/** [bzj_cc_tiers] lists the visitor's standing in every campaign that has tiers. */
	public static function tiers_shortcode() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$html = '';
		foreach ( get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'meta_key' => '_bzj_cc_rules', 'numberposts' => 100 ) ) as $coupon ) {
			$summary = self::tier_summary( $coupon->ID );
			if ( $summary ) {
				$html .= '<h3>' . esc_html( $coupon->post_title ) . '</h3>' . $summary;
			}
		}
		return '<div class="bzj-tiers">' . self::flash() . ( $html ? $html : '<p>There are no tiers yet.</p>' ) . '</div>';
	}

	/** Who has used how many codes, by account or by IP. */
	private static function contributors( $coupon_id, $paged, $per = 50 ) {
		$where  = $coupon_id ? 'coupon_id = ' . (int) $coupon_id : '1=1';
		$union  = "SELECT coupon_id, code_id, user_id, IF(user_id = 0, ip, '') AS ip, 0 AS credit FROM wc_cc_redemptions WHERE status = 'redeemed' AND $where
			UNION ALL SELECT coupon_id, code_id, user_id, IF(user_id = 0, ip, '') AS ip, 1 AS credit FROM wc_cc_tier_credits WHERE $where";
		$total  = (int) self::val( "SELECT COUNT(*) FROM (SELECT 1 FROM ($union) x GROUP BY coupon_id, user_id, ip) y" );
		$offset = ( max( 1, (int) $paged ) - 1 ) * (int) $per;
		$list   = self::rows( "SELECT coupon_id, user_id, ip, COUNT(DISTINCT code_id) AS codes, SUM(credit) AS credits FROM ($union) x
			GROUP BY coupon_id, user_id, ip ORDER BY codes DESC, coupon_id, user_id, ip LIMIT $offset, " . (int) $per );
		$rows = array();
		foreach ( $list as $r ) {
			$tiers = self::rules( $r['coupon_id'] )['tiers'];
			$level = 0;
			foreach ( $tiers as $t ) {
				$level += (int) $r['credits'] >= $t['codes'] ? 1 : 0;
			}
			$user   = $r['user_id'] ? get_userdata( (int) $r['user_id'] ) : null;
			$rows[] = array(
				esc_html( $r['user_id'] ? ( $user ? $user->user_login : 'Deleted user' ) . ' #' . (int) $r['user_id'] : 'Guest ' . $r['ip'] ),
				(int) $r['coupon_id'], (int) $r['codes'], (int) $r['credits'],
				esc_html( $level ? self::tier_name( $tiers, $level ) : '-' ),
			);
		}
		return array( $rows, $total );
	}

	private static function contributor_table( $coupon_id, $paged, $per ) {
		list( $rows, $total ) = self::contributors( $coupon_id, $paged, $per );
		self::table( array( 'User or IP', 'Coupon', 'Codes used', 'Tier credits', 'Tier' ), $rows );
		return (int) ceil( $total / $per );
	}

	/* ---- Coupon editor ---- */

	private static function roles_select( $name, array $selected, $placeholder ) {
		$html = '<select class="wc-enhanced-select" multiple style="width:100%;max-width:420px" name="' . esc_attr( $name ) . '[]" data-placeholder="' . esc_attr( $placeholder ) . '">';
		foreach ( wp_roles()->get_names() as $role => $label ) {
			$html .= '<option value="' . esc_attr( $role ) . '"' . ( in_array( $role, $selected, true ) ? ' selected' : '' ) . '>' . esc_html( translate_user_role( $label ) ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function tier_select( $name, $selected, $count, $none ) {
		$html = '<select class="bzj-tier-pick" name="' . esc_attr( $name ) . '" style="width:220px;float:none"><option value="0">' . esc_html( $none ) . '</option>';
		for ( $i = 1; $i <= max( $count, (int) $selected ); $i++ ) {
			$html .= '<option value="' . $i . '"' . selected( (int) $selected, $i, false ) . '>Tier ' . $i . '</option>';
		}
		return $html . '</select>';
	}

	/** One repeatable row. $i may be the placeholder __i__ used by the Add button. */
	private static function rule_row( $type, $i, array $v, $count ) {
		$n    = 'bzj_cc[' . $type . '][' . $i . ']';
		$html = '<div class="bzj-row" style="border:1px solid #dcdcde;margin:8px 12px;padding:8px 10px">';
		if ( 'css' === $type ) {
			$html .= '<input type="hidden" name="' . $n . '[id]" value="' . esc_attr( isset( $v['id'] ) ? $v['id'] : '' ) . '">'
				. '<input type="text" name="' . $n . '[selector]" value="' . esc_attr( isset( $v['selector'] ) ? $v['selector'] : '' ) . '" placeholder=".class or #id" style="width:220px;float:none"> '
				. '<input type="text" name="' . $n . '[message]" value="' . esc_attr( isset( $v['message'] ) ? $v['message'] : '' ) . '" placeholder="Message shown while locked" style="width:50%;float:none"><br>'
				. self::tier_select( $n . '[tier]', isset( $v['tier'] ) ? $v['tier'] : 0, $count, 'Opens with a code' ) . ' '
				. self::roles_select( $n . '[roles]', isset( $v['roles'] ) ? $v['roles'] : array(), 'Roles that may also view' );
		} elseif ( 'tiers' === $type ) {
			$html .= '<input type="text" name="' . $n . '[title]" value="' . esc_attr( isset( $v['title'] ) ? $v['title'] : '' ) . '" placeholder="Tier title" style="width:220px;float:none"> '
				. '<input type="number" min="1" name="' . $n . '[codes]" value="' . esc_attr( isset( $v['codes'] ) ? $v['codes'] : '' ) . '" placeholder="Codes required" style="width:140px;float:none"><br>'
				. '<textarea name="' . $n . '[description]" rows="3" style="width:90%;float:none" placeholder="Description: what this tier can access (links allowed)">' . esc_textarea( isset( $v['description'] ) ? $v['description'] : '' ) . '</textarea>';
		} else {
			$html .= '<select class="wc-product-search" multiple style="width:90%" name="' . $n . '[posts][]" data-action="bzj_cc_search_content" data-placeholder="Search content&hellip;" data-minimum_input_length="2">';
			foreach ( isset( $v['posts'] ) ? $v['posts'] : array() as $pid ) {
				if ( get_post( $pid ) ) {
					$html .= '<option value="' . (int) $pid . '" selected>' . esc_html( self::post_label( $pid ) ) . '</option>';
				}
			}
			$html .= '</select><br>' . self::tier_select( $n . '[tier]', isset( $v['tier'] ) ? $v['tier'] : 0, $count, 'No tier (roles only)' ) . ' '
				. self::roles_select( $n . '[roles]', isset( $v['roles'] ) ? $v['roles'] : array(), 'Roles that may also view' );
		}
		return $html . ' <button type="button" class="button-link bzj-remove" style="color:#b32d2e">Remove</button></div>';
	}

	private static function repeater( $type, array $rows, $add_label, $count ) {
		echo '<div class="bzj-repeat" data-next="' . count( $rows ) . '">';
		foreach ( array_values( $rows ) as $i => $v ) {
			echo self::rule_row( $type, $i, $v, $count ); // Escaped inside.
		}
		echo '<template>' . self::rule_row( $type, '__i__', array(), $count ) . '</template>';
		echo '<p style="padding:0 12px"><button type="button" class="button bzj-add">+ ' . esc_html( $add_label ) . '</button></p></div>';
	}

	/** Fields added to the Content access tab. */
	private static function access_fields( $coupon_id ) {
		$r = self::rules( $coupon_id );
		echo '<p class="form-field"><label>Roles that skip content gates</label>' . self::roles_select( 'bzj_cc[bypass_content]', $r['bypass_content'], 'No roles' ) . '</p>';
		self::check_field( 'content_all', 'One unlock opens all content', $r['content_all'], 'Unlocking one gated page or post opens all of this coupon&rsquo;s gated content.' );
		self::check_field( 'everything', 'One unlock opens everything', $r['everything'], 'Unlocking any page or CSS section opens all content and all CSS sections. With none of these boxes ticked, each item needs the code entered.' );
		echo '<h4 style="padding:0 12px">CSS gates</h4><p style="padding:0 12px">Any element matching an identifier is locked, on every page.</p>';
		self::repeater( 'css', $r['css'], 'Add CSS identifier', count( $r['tiers'] ) );
		self::check_field( 'css_all', 'One unlock opens all CSS', $r['css_all'], 'Unlocking one CSS section opens every CSS section of this coupon.' );
		echo '<p class="form-field"><label>Roles that skip CSS gates</label>' . self::roles_select( 'bzj_cc[bypass_css]', $r['bypass_css'], 'No roles' ) . '</p>';
		self::check_field( 'blur', 'Blurred background', $r['blur'], 'Shows blurred placeholder text behind the code field. The real content is never sent.' );
		self::text_field( 'blur_height', 'Blur height (px)', $r['blur_height'], '', 'number', array( 'min' => 120, 'max' => 2000 ) );
		echo '<p class="form-field"><label for="bzj_cc_below">Message below the field</label><textarea id="bzj_cc_below" name="bzj_cc[below]" rows="3" style="width:50%">' . esc_textarea( $r['below'] ) . '</textarea></p>';
		self::text_field( 'below_url', 'Link address', $r['below_url'], '', 'url' );
		self::text_field( 'below_text', 'Link text', $r['below_text'] );
		self::check_field( 'below_gate', 'Show on locked content', $r['below_gate'], '' );
		self::check_field( 'below_hub', 'Show on redemption page', $r['below_hub'], '' );
	}

	private static function tiers_tab( $coupon_id ) {
		$r = self::rules( $coupon_id );
		echo '<h4 style="padding:0 12px">Tiers</h4><p style="padding:0 12px">Tiers are numbered by codes required: the smallest number is Tier 1.</p>';
		self::repeater( 'tiers', $r['tiers'], 'Add tier', count( $r['tiers'] ) );
		self::check_field( 'count_any', 'Count every use', $r['count_any'], 'Using any benefit of a code also counts it. Otherwise only the "Redeem for tier" button does.' );
		self::check_field( 'reset_tier', 'Let tier credit reset', $r['reset_tier'], 'After a code resets it can be redeemed for tier credit again. Off by default.' );
		echo '<h4 style="padding:0 12px">Tier and role restricted content</h4><p style="padding:0 12px">These items do not open with a single code: they need the tier or one of the roles.</p>';
		$groups = array();
		foreach ( $r['tier_content'] as $pid => $rule ) {
			$key = $rule['tier'] . '|' . implode( ',', $rule['roles'] );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array_merge( $rule, array( 'posts' => array() ) );
			}
			$groups[ $key ]['posts'][] = $pid;
		}
		self::repeater( 'tier_content', array_values( $groups ), 'Add restricted content', count( $r['tiers'] ) );
		if ( $coupon_id && self::ready() ) {
			echo '<div style="padding:0 12px 12px"><h4>Contributors (top 20)</h4>';
			self::contributor_table( $coupon_id, 1, 20 );
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . (int) $coupon_id . '#contributors' ) ) . '">View all</a></p></div>';
		}
	}
}

final class BZJ_WC_CC {

	use BZJ_CC_Access_Rules;

	const SCHEMA      = '6.3.0';
	const OPT_SCHEMA  = 'bzj_cc_schema';
	const SLUG        = 'bzj-child-codes';
	const CHARSET     = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const CHUNK       = 1000;
	const MAX_BATCH   = 100000;
	const HOLD_MIN    = 60;          // Minutes a pending order holds a code.
	const HOLD_ONHOLD = 43200;       // Minutes an on-hold (e.g. bank transfer) order holds it.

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

		add_action( 'admin_menu', array( $c, 'admin_menu' ), PHP_INT_MAX ); // Last, so the Buzzjuice menu already exists.
		add_action( 'admin_notices', array( $c, 'admin_notices' ) );

		foreach ( array( 'install', 'import', 'export', 'bulk', 'batch_disable', 'retry_reward' ) as $a ) {
			add_action( 'admin_post_bzj_cc_' . $a, array( $c, 'handle_' . $a ) );
		}

		// Coupon editor.
		add_filter( 'woocommerce_coupon_data_tabs', array( $c, 'coupon_tab' ) );
		add_action( 'woocommerce_coupon_data_panels', array( $c, 'coupon_panel' ), 10, 2 );
		add_action( 'woocommerce_coupon_options_save', array( $c, 'save_coupon' ), 20, 2 );
		add_action( 'wp_ajax_bzj_cc_generate', array( $c, 'ajax_generate' ) );
		add_action( 'wp_ajax_bzj_cc_codes', array( $c, 'ajax_codes' ) );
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

		// Redemption hub and content gates (hooked even if IAPD is down: gates stay locked).
		add_action( 'bzj_cc_cron_generate', array( $c, 'cron_generate' ) );

		add_shortcode( 'bzj_cc_redeem', array( $c, 'redeem_shortcode' ) );
		add_shortcode( 'bzj_redeem_code', array( $c, 'redeem_shortcode' ) );
		add_shortcode( 'bzj_iapd_redeem_code', array( $c, 'redeem_shortcode' ) );
		add_shortcode( 'bzj_content_gate', array( $c, 'gate_shortcode' ) );
		add_shortcode( 'bzj_child_code_gate', array( $c, 'gate_shortcode' ) );
		foreach ( array( 'lookup', 'claim', 'unlock' ) as $a ) {
			add_action( 'admin_post_bzj_cc_' . $a, array( $c, 'handle_' . $a ) );
			add_action( 'admin_post_nopriv_bzj_cc_' . $a, array( $c, 'handle_' . $a ) );
		}
		add_filter( 'the_content', array( $c, 'gate_content' ), 999 );
		add_filter( 'get_the_excerpt', array( $c, 'gate_excerpt' ), 999, 2 );
		add_action( 'template_redirect', array( $c, 'gate_request' ), 1 ); // Before any theme or builder output.
		add_action( 'admin_post_bzj_cc_test_gate', array( $c, 'handle_test_gate' ) );
		add_action( 'template_redirect', array( $c, 'css_buffer' ), 2 );
		add_action( 'admin_post_bzj_cc_tier', array( $c, 'handle_tier' ) );
		add_action( 'admin_post_nopriv_bzj_cc_tier', array( $c, 'handle_tier' ) );
		add_shortcode( 'bzj_cc_tiers', array( $c, 'tiers_shortcode' ) );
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
		return self::installed();
	}

	/** True only when the recorded schema is current AND every table is really there. */
	private static function installed() {
		static $found = null;
		if ( get_option( self::OPT_SCHEMA ) !== self::SCHEMA || null === self::db() ) {
			return false;
		}
		if ( $found ) {
			return true; // Only success is remembered, so a fresh install is seen at once.
		}
		preg_match_all( '/CREATE TABLE IF NOT EXISTS (wc_cc_\w+)/', implode( ' ', self::schema() ), $m );
		try {
			$in    = implode( ',', array_fill( 0, count( $m[1] ), '?' ) );
			$found = count( $m[1] ) === (int) self::val( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)", $m[1] );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			$found = false;
		}
		if ( ! $found ) {
			self::$db_error = 'database tables are missing. Install them under Buzzjuice > Child codes.';
		}
		return $found;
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
				'INSERT INTO wc_cc_audit (action, coupon_id, user_id, details, created_at) VALUES (?,?,?,?,?)',
				array( $action, (int) $coupon_id, (int) get_current_user_id(), (string) $details, self::now() )
			);
		} catch ( Throwable $e ) {
			self::log( 'Audit failed: ' . $e->getMessage() );
		}
	}

	private static function schema() {
		$end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
		return array(
			"CREATE TABLE IF NOT EXISTS wc_cc_campaigns (
				coupon_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
				parent_code VARCHAR(100) NOT NULL,
				name VARCHAR(191) NOT NULL DEFAULT '',
				enabled TINYINT NOT NULL DEFAULT 0,
				discount TINYINT NOT NULL DEFAULT 1,
				format VARCHAR(12) NOT NULL DEFAULT 'suffix',
				code_length SMALLINT UNSIGNED NOT NULL DEFAULT 7,
				sep VARCHAR(5) NOT NULL DEFAULT '-',
				charset VARCHAR(64) NOT NULL,
				max_uses INT UNSIGNED NOT NULL DEFAULT 1,
				stacking TINYINT NOT NULL DEFAULT 0,
				refund_policy VARCHAR(10) NOT NULL DEFAULT 'keep',
				qr_url VARCHAR(255) NOT NULL DEFAULT '',
				baseline_uses INT UNSIGNED NOT NULL DEFAULT 0,
				redeemed_count INT UNSIGNED NOT NULL DEFAULT 0,
				next_serial BIGINT UNSIGNED NOT NULL DEFAULT 1,
				updated_at DATETIME NOT NULL
			)" . $end,
			"CREATE TABLE IF NOT EXISTS wc_cc_batches (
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
			"CREATE TABLE IF NOT EXISTS wc_cc_codes (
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
				attributes TEXT NULL,
				UNIQUE KEY uniq_code (code_key),
				UNIQUE KEY uniq_serial (coupon_id, serial),
				KEY idx_coupon_id (coupon_id, id),
				KEY idx_batch (batch_id)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS wc_cc_redemptions (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				code_id BIGINT UNSIGNED NOT NULL,
				coupon_id BIGINT UNSIGNED NOT NULL,
				channel VARCHAR(32) NOT NULL,
				order_id BIGINT UNSIGNED NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				email VARCHAR(191) NOT NULL DEFAULT '',
				ip VARCHAR(45) NOT NULL DEFAULT '',
				user_login VARCHAR(60) NOT NULL DEFAULT '',
				status VARCHAR(10) NOT NULL,
				expires_at DATETIME NULL,
				rewards TEXT NULL,
				reward_status VARCHAR(8) NOT NULL DEFAULT 'none',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				UNIQUE KEY uniq_code_order (code_id, order_id),
				KEY idx_code_status (code_id, status),
				KEY idx_coupon_status (coupon_id, status, expires_at),
				KEY idx_order (order_id),
				KEY idx_user (user_id),
				KEY idx_reward (reward_status)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS wc_cc_unlocks (
				redemption_id BIGINT UNSIGNED NOT NULL,
				target VARCHAR(40) NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (redemption_id, target)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS wc_cc_tier_credits (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				coupon_id BIGINT UNSIGNED NOT NULL,
				code_id BIGINT UNSIGNED NOT NULL,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_login VARCHAR(60) NOT NULL DEFAULT '',
				ip VARCHAR(45) NOT NULL DEFAULT '',
				via VARCHAR(32) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				KEY idx_person (coupon_id, user_id, ip),
				KEY idx_code (code_id)
			)" . $end,
			"CREATE TABLE IF NOT EXISTS wc_cc_audit (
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
			self::upgrade_from_4();
			self::upgrade_from_5();
			self::upgrade_from_6();
			wp_clear_scheduled_hook( 'bzj_wc_cc_cleanup_holds' ); // 1.0.0 cron, no longer used.
			update_option( self::OPT_SCHEMA, self::SCHEMA );
			self::audit( 'schema_installed', 0, self::SCHEMA );
			self::back( 'Database tables installed.' );
		} catch ( Throwable $e ) {
			self::back( 'Installation failed: ' . $e->getMessage(), true );
		}
	}

	/** Moves 4.0.0 tables (one purpose per campaign) to per-capability uses. Safe to run again. */
	private static function upgrade_from_4() {
		$has = function ( $column ) {
			return (int) self::val( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wc_cc_campaigns' AND COLUMN_NAME = ?", array( $column ) );
		};
		if ( ! $has( 'discount' ) ) {
			self::run( 'ALTER TABLE wc_cc_campaigns ADD COLUMN discount TINYINT NOT NULL DEFAULT 1' );
			if ( $has( 'mode' ) ) {
				self::run( "UPDATE wc_cc_campaigns SET discount = 0 WHERE mode IN ('redeem', 'access')" );
			}
		}
		self::run( 'ALTER TABLE wc_cc_redemptions MODIFY channel VARCHAR(32) NOT NULL' );
		self::run( "UPDATE wc_cc_redemptions SET channel = 'discount' WHERE channel = 'checkout'" );
		self::run( "UPDATE wc_cc_campaigns c SET redeemed_count = (SELECT COUNT(*) FROM wc_cc_redemptions r WHERE r.coupon_id = c.coupon_id AND r.channel = 'discount' AND r.status = 'redeemed')" );
	}

	/** 5.0.0 tables had no visitor IP on a use. Safe to run again. */
	private static function upgrade_from_5() {
		if ( ! (int) self::val( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wc_cc_redemptions' AND COLUMN_NAME = 'ip'" ) ) {
			self::run( "ALTER TABLE wc_cc_redemptions ADD COLUMN ip VARCHAR(45) NOT NULL DEFAULT '' AFTER email" );
		}
	}

	/** Records the username beside the user ID. Safe to run again. */
	private static function upgrade_from_6() {
		if ( ! (int) self::val( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wc_cc_redemptions' AND COLUMN_NAME = 'user_login'" ) ) {
			self::run( "ALTER TABLE wc_cc_redemptions ADD COLUMN user_login VARCHAR(60) NOT NULL DEFAULT '' AFTER ip" );
		}
	}

	/* ---- Import from version 1.0.0 (iapd_wc_cc_* tables). Read only on the old tables. ---- */

	private static function legacy_pending() {
		try {
			return (bool) self::val( "SHOW TABLES LIKE 'iapd\\_wc\\_cc\\_parents'" )
				&& (int) self::val( 'SELECT COUNT(*) FROM iapd_wc_cc_parents' ) > 0
				&& ! get_option( 'bzj_cc_imported' );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return false;
		}
	}

	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) || ! self::ready() ) {
			wp_die( 'Permission denied or database unavailable.', 403 );
		}
		check_admin_referer( 'bzj_cc_import' );
		if ( ! self::legacy_pending() ) {
			self::back( 'There is nothing to import.', true );
		}
		try {
			if ( (int) self::val( 'SELECT COUNT(*) FROM wc_cc_codes' ) ) {
				self::back( 'Import needs an empty wc_cc_codes table, and codes already exist there.', true );
			}
			$parents = self::rows( 'SELECT * FROM iapd_wc_cc_parents' );
			self::tx( function () use ( $parents ) {
				$join = 'FROM iapd_wc_cc_codes c INNER JOIN iapd_wc_cc_parents p ON p.id = c.parent_id';
				self::run(
					"INSERT INTO wc_cc_codes (id, coupon_id, batch_id, code, code_key, serial, status, max_uses, use_count, created_at, last_used_at)
					 SELECT c.id, p.wc_coupon_id, c.batch_id, c.child_code, LOWER(c.child_code), c.serial_number,
					        IF(c.status = 'disabled', 'disabled', 'active'), c.max_uses, c.usage_count, c.created_at, c.last_used_at $join"
				);
				self::run(
					'INSERT INTO wc_cc_batches (id, coupon_id, requested, generated, max_uses, distributor, notes, created_by, created_at)
					 SELECT b.id, p.wc_coupon_id, b.generated_count, b.generated_count, p.max_child_uses, b.distributor,
					        LEFT(COALESCE(b.notes, \'\'), 250), b.created_by, b.created_at
					 FROM iapd_wc_cc_batches b INNER JOIN iapd_wc_cc_parents p ON p.id = b.parent_id'
				);
				self::run(
					"INSERT INTO wc_cc_redemptions (code_id, coupon_id, channel, order_id, user_id, email, status, expires_at, created_at, updated_at)
					 SELECT r.code_id, p.wc_coupon_id, 'discount', NULLIF(r.order_id, 0), r.user_id, LOWER(r.customer_email),
					        CASE r.status WHEN 'completed' THEN 'redeemed' WHEN 'reserved' THEN 'held' ELSE 'released' END,
					        r.reservation_expires_at, r.reserved_at, COALESCE(r.completed_at, r.released_at, r.reserved_at)
					 FROM iapd_wc_cc_redemptions r INNER JOIN iapd_wc_cc_parents p ON p.id = r.parent_id
					 ORDER BY r.id DESC
					 ON DUPLICATE KEY UPDATE wc_cc_redemptions.id = wc_cc_redemptions.id"
				);
				foreach ( $parents as $p ) {
					$id     = (int) $p['wc_coupon_id'];
					$used   = (int) self::val( 'SELECT COALESCE(SUM(use_count), 0) FROM wc_cc_codes WHERE coupon_id = ?', array( $id ) );
					$serial = 1 + (int) self::val( 'SELECT COALESCE(MAX(serial), 0) FROM wc_cc_codes WHERE coupon_id = ?', array( $id ) );
					$total  = (int) get_post_meta( $id, 'usage_count', true );
					self::run(
						'REPLACE INTO wc_cc_campaigns (coupon_id, parent_code, name, enabled, discount, format, code_length, sep, charset, max_uses,
						 refund_policy, baseline_uses, redeemed_count, next_serial, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
						array(
							$id, $p['parent_code'], $p['campaign_name'], (int) $p['enabled'], 1, $p['code_format'],
							(int) $p['code_length'], substr( $p['code_separator'], 0, 5 ), substr( $p['code_alphabet'], 0, 64 ),
							(int) $p['max_child_uses'], 'restore_use' === $p['refund_policy'] ? 'restore' : 'keep',
							max( 0, $total - $used ), $used, $serial, self::now(),
						)
					);
				}
			} );

			// WordPress side: has-codes flags and content gates.
			foreach ( $parents as $p ) {
				$id = (int) $p['wc_coupon_id'];
				if ( (int) self::val( 'SELECT next_serial FROM wc_cc_campaigns WHERE coupon_id = ?', array( $id ) ) > 1 ) {
					update_post_meta( $id, '_bzj_cc_has_codes', 1 );
				}
				$pages = array_values( array_filter( array_map( 'absint', explode( ',', (string) $p['gated_post_ids'] ) ) ) );
				if ( $pages && (int) $p['enabled'] ) {
					update_post_meta( $id, '_bzj_cc_gate_posts', $pages );
					update_post_meta( $id, '_bzj_cc_gate_cfg', array(
						'message' => wp_strip_all_tags( (string) $p['gate_message'] ) ? wp_strip_all_tags( (string) $p['gate_message'] ) : 'This content needs an access code.',
						'days'    => (int) $p['gate_unlock_days'],
						'consume' => (int) $p['gate_consume_use'],
						'scope'   => 'page',
					) );
					foreach ( $pages as $pid ) {
						delete_post_meta( $pid, '_bzj_cc_gate', $id );
						add_post_meta( $pid, '_bzj_cc_gate', $id );
						delete_post_meta( $pid, '_bzj_wc_cc_gate_parent' );
					}
				}
			}
			update_option( 'bzj_cc_imported', self::now() );
			self::audit( 'imported_1_0_0', 0, count( $parents ) . ' campaign(s)' );
			self::back( sprintf( '%d campaign(s) imported. The old iapd_wc_cc_* tables were not changed.', count( $parents ) ) );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			self::back( 'Import failed: ' . $e->getMessage(), true );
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
		return self::row( 'SELECT * FROM wc_cc_campaigns WHERE coupon_id = ?', array( (int) $coupon_id ) );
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
					        c.batch_id, p.enabled, p.discount, p.stacking, p.baseline_uses, p.redeemed_count, p.refund_policy, p.parent_code
					 FROM wc_cc_codes c
					 INNER JOIN wc_cc_campaigns p ON p.coupon_id = c.coupon_id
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

	/* Public API for add-ons. */

	public static function find_code( $code ) {
		return self::find( $code, true );
	}

	public static function get_campaign( $coupon_id ) {
		return self::ready() ? self::campaign( $coupon_id ) : null;
	}

	/** The verified koware_iapd mysqli connection, or null. Add-ons create their own tables on it. */
	public static function database() {
		return self::db();
	}

	public static function get_code_attributes( $code ) {
		$row = self::ready() ? self::row( 'SELECT attributes FROM wc_cc_codes WHERE code_key = ?', array( self::key( $code ) ) ) : null;
		$out = $row ? json_decode( (string) $row['attributes'], true ) : null;
		return is_array( $out ) ? $out : array();
	}

	/** Merges attributes into one code (for example a winning-card flag). A null value removes a key. */
	public static function set_code_attributes( $code, array $attributes ) {
		if ( ! self::ready() ) {
			return false;
		}
		$merged = array_filter(
			array_merge( self::get_code_attributes( $code ), $attributes ),
			function ( $v ) {
				return null !== $v;
			}
		);
		return (bool) self::run(
			'UPDATE wc_cc_codes SET attributes = ? WHERE code_key = ?',
			array( wp_json_encode( $merged ), self::key( $code ) )
		);
	}

	public static function addons() {
		$out = array();
		foreach ( (array) apply_filters( 'bzj_cc_addons', array() ) as $slug => $addon ) {
			if ( is_array( $addon ) && ! empty( $addon['label'] ) ) {
				$out[ sanitize_key( $slug ) ] = $addon;
			}
		}
		return $out;
	}

	/** true, or the add-on's own explanation of what it is missing. */
	private static function addon_state( array $addon ) {
		if ( ! isset( $addon['available'] ) || ! is_callable( $addon['available'] ) ) {
			return true;
		}
		$state = call_user_func( $addon['available'] );
		return true === $state ? true : ( is_string( $state ) && $state ? $state : 'A requirement of this add-on is missing.' );
	}

	/** Add-on files present on disk, whether or not they registered. */
	private static function addon_files() {
		$names = array();
		$files = defined( 'WPMU_PLUGIN_DIR' ) ? glob( WPMU_PLUGIN_DIR . '/bzj-wc_coupons-child_codes-addon_*.php' ) : array();
		foreach ( (array) $files as $file ) {
			$names[] = sanitize_key( substr( basename( $file, '.php' ), strlen( 'bzj-wc_coupons-child_codes-addon_' ) ) );
		}
		return $names;
	}

	private static function has_codes( $coupon_id ) {
		if ( self::ready() ) {
			try {
				if ( (int) self::val( 'SELECT next_serial FROM wc_cc_campaigns WHERE coupon_id = ?', array( (int) $coupon_id ) ) > 1 ) {
					return true;
				}
			} catch ( Throwable $e ) {
				self::log( $e->getMessage() );
			}
		}
		return (bool) get_post_meta( $coupon_id, '_bzj_cc_has_codes', true ) || (bool) get_post_meta( $coupon_id, '_bzj_wc_cc_has_codes', true );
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
			'enabled' => 0, 'name' => '', 'discount' => 1, 'format' => 'suffix', 'code_length' => 7,
			'sep' => '-', 'charset' => self::CHARSET, 'max_uses' => 1, 'stacking' => 0, 'refund_policy' => 'keep',
			'qr_url' => '',
		);
	}

	private static function gate_config( $coupon_id ) {
		$cfg = get_post_meta( $coupon_id, '_bzj_cc_gate_cfg', true );
		$cfg = array_merge(
			array( 'message' => 'This content needs an access code.', 'days' => 30, 'consume' => 1, 'scope' => 'page' ),
			is_array( $cfg ) ? $cfg : array()
		);
		// The old 'content' setting leaked through themes and builders, so it now locks the whole page.
		$cfg['scope'] = 'inline' === $cfg['scope'] ? 'inline' : 'page';
		if ( '' === trim( (string) $cfg['message'] ) ) {
			$cfg['message'] = 'This content needs an access code.';
		}
		return $cfg;
	}

	public static function coupon_panel( $coupon_id, $coupon ) {
		echo '<div id="bzj_cc_panel" class="panel woocommerce_options_panel">';

		if ( ! self::ready() ) {
			printf(
				'<p>Child codes are unavailable: %s</p></div>',
				self::$db_error
					? esc_html( self::$db_error )
					: 'the database tables are not installed or need upgrading. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Open setup</a>.'
			);
			return;
		}

		try {
			$row     = self::campaign( $coupon_id );
			$v       = array_merge( self::defaults(), $row ? $row : array() );
			$stats   = self::stats( $coupon_id );
			$batches = self::rows( 'SELECT * FROM wc_cc_batches WHERE coupon_id = ? ORDER BY id DESC LIMIT 20', array( (int) $coupon_id ) );
		} catch ( Throwable $e ) {
			echo '<p>' . esc_html( $e->getMessage() ) . '</p></div>';
			return;
		}

		$addons = self::addons();
		foreach ( self::addon_files() as $slug ) {
			if ( ! isset( $addons[ $slug ] ) ) {
				$addons[ $slug ] = array(
					'label'     => ucwords( str_replace( array( '-', '_' ), ' ', $slug ) ),
					'available' => function () {
						return 'The add-on file was found, but it did not register. Check the PHP error log.';
					},
				);
			}
		}
		$tabs   = array( 'setup' => 'Setup', 'generate' => 'Generate', 'export' => 'Codes &amp; export', 'access' => 'Content access', 'tiers' => 'Tiers' );
		foreach ( $addons as $slug => $addon ) {
			$tabs[ 'addon_' . $slug ] = esc_html( $addon['label'] );
		}

		wp_nonce_field( 'bzj_cc_save', 'bzj_cc_nonce' );
		echo '<h2 class="nav-tab-wrapper bzj-cc-tabs" style="padding:8px 12px 0">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="#" class="nav-tab%s" data-tab="%s">%s</a>', 'setup' === $slug ? ' nav-tab-active' : '', esc_attr( $slug ), $label ); // Labels escaped above.
		}
		echo '</h2>';

		/* Setup */
		echo '<div class="bzj-cc-tab options_group" data-tab="setup">';
		self::check_field( 'enabled', 'Enable child codes', $v['enabled'], 'Once codes exist the parent code alone is permanently refused.' );
		self::text_field( 'name', 'Campaign name', $v['name'] );
		self::check_field( 'discount', 'Gives the coupon discount', $v['discount'], 'Each code can also unlock content (Content access tab) and do whatever the add-on tabs set up. All of these are used independently.' );
		self::select_field( 'format', 'Arrangement', $v['format'], array(
			'suffix'      => 'Suffix: PARENT-XXXXXXX',
			'prefix'      => 'Prefix: XXXXXXX-PARENT',
			'independent' => 'Independent: XXXXXXX',
		) );
		self::text_field( 'sep', 'Separator', $v['sep'], 'Up to 5 of - _ . ~ (leave empty for gapless).', 'text', array( 'maxlength' => 5 ) );
		self::text_field( 'code_length', 'Random length', $v['code_length'], '', 'number', array( 'min' => 4, 'max' => 32 ) );
		self::text_field( 'charset', 'Characters', $v['charset'], 'Letters and digits. Codes are not case sensitive.' );
		echo '<p class="form-field"><label>Example</label><code id="bzj_cc_preview" data-parent="' . esc_attr( strtoupper( $coupon->get_code() ) ) . '"></code></p>';
		self::text_field( 'max_uses', 'Uses per code', $v['max_uses'], 'How many times each code can use each of its benefits. 0 = unlimited.', 'number', array( 'min' => 0 ) );
		$r = self::rules( $coupon_id );
		self::text_field( 'code_expiry', 'Code expiry date', $r['expiry'], 'Optional. All codes of this coupon stop working at the end of this day.', 'date' );
		self::text_field( 'reset_days', 'Reset after (days)', $r['reset_days'] ? $r['reset_days'] : '', 'A used code becomes usable again this many days after each use, until it expires.', 'number', array( 'min' => 0, 'max' => 3650 ) );
		self::check_field( 'reset_discount', 'Reset the discount too', $r['reset_discount'], 'Untick to keep a used checkout discount used.' );
		self::check_field( 'stacking', 'Allow stacking', $v['stacking'], 'Allow several codes of this coupon in one order.' );
		self::select_field( 'refund_policy', 'Refund or cancel after payment', $v['refund_policy'], array(
			'keep'    => 'Code stays used (recommended for printed cards)',
			'restore' => 'Give the use back',
		) );
		self::text_field( 'qr_url', 'QR link page', $v['qr_url'], 'Optional page URL. The export adds ?bzj_code=CODE for QR printing.', 'url' );
		echo '</div>';

		/* Generate */
		$pending = array();
		foreach ( $batches as $b ) {
			if ( (int) $b['generated'] < (int) $b['requested'] ) {
				$pending[] = array(
					'id'        => (int) $b['id'],
					'requested' => (int) $b['requested'],
					'export'    => html_entity_decode( self::export_url( $coupon_id, (int) $b['id'], 'available' ) ),
				);
			}
		}
		echo '<div class="bzj-cc-tab options_group" data-tab="generate" hidden>';
		self::text_field( 'generate', 'Generate new codes', '', 'Enter a quantity, then Publish/Update the coupon.', 'number', array( 'min' => 0, 'max' => self::MAX_BATCH ) );
		self::text_field( 'batch_max_uses', 'Uses for this batch', '', 'Empty = the Setup value.', 'number', array( 'min' => 0 ) );
		self::text_field( 'batch_expires', 'Batch expiry', '', 'Optional. The coupon expiry still applies.', 'date' );
		self::text_field( 'distributor', 'Distributor / outlet', '' );
		self::text_field( 'notes', 'Batch notes', '' );
		if ( $pending ) {
			echo '<div style="padding:0 12px 12px"><p><progress id="bzj_cc_bar" max="100" value="0" style="width:300px"></progress> <span id="bzj_cc_msg">Generating&hellip;</span></p><p id="bzj_cc_done"></p></div>';
		}
		echo '</div>';

		/* Codes and export */
		echo '<div class="bzj-cc-tab options_group" data-tab="export" hidden style="padding:0 12px 12px">';
		printf(
			'<p>Generated: <b>%d</b> &nbsp; Unused: <b>%d</b> &nbsp; Used: <b>%d</b> &nbsp; Disabled: <b>%d</b></p>',
			$stats['total'], $stats['available'], $stats['used'], $stats['disabled']
		);
		if ( $stats['total'] ) {
			echo '<p><a class="button button-primary" href="' . esc_url( self::export_url( $coupon_id, 0, 'new' ) ) . '">Export new codes for printing (CSV)</a> ';
			echo '<a class="button" href="' . esc_url( self::export_url( $coupon_id, 0, 'new', 'print', 'txt' ) ) . '">Export new (tab-delimited)</a></p>';
			echo '<p><a class="button" href="' . esc_url( self::export_url( $coupon_id, 0, 'available' ) ) . '">Reprint all unused</a> ';
			echo '<a class="button" href="' . esc_url( self::export_url( $coupon_id, 0, 'all', 'full' ) ) . '">Full inventory</a> ';
			echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . (int) $coupon_id ) ) . '">Manage codes</a></p>';
		} else {
			echo '<p>No codes yet.</p>';
		}
		if ( $batches ) {
			echo '<table class="widefat striped"><thead><tr><th>Batch</th><th>Codes</th><th>Distributor</th><th>Expires (UTC)</th><th></th></tr></thead><tbody>';
			foreach ( $batches as $b ) {
				printf(
					'<tr><td>%d</td><td>%d / %d</td><td>%s</td><td>%s</td><td><a href="%s">CSV</a></td></tr>',
					(int) $b['id'], (int) $b['generated'], (int) $b['requested'], esc_html( $b['distributor'] ),
					esc_html( (string) $b['expires_at'] ), esc_url( self::export_url( $coupon_id, (int) $b['id'], 'available' ) )
				);
			}
			echo '</tbody></table>';
		}
		if ( $stats['total'] ) {
			echo '<div id="bzj_cc_list" data-coupon="' . (int) $coupon_id . '" data-nonce="' . esc_attr( wp_create_nonce( 'bzj_cc_codes' ) ) . '">';
			echo '<h4>Generated codes</h4><p><input type="search" class="bzj-search" placeholder="Code starts with"> ';
			echo '<select class="bzj-per"><option value="25">25 per page</option><option value="50">50 per page</option><option value="100">100 per page</option><option value="250">250 per page</option></select></p>';
			echo '<table class="widefat striped"><thead><tr><th>Serial</th><th>Code</th><th>Status</th><th>Used</th><th>Allowance</th><th>Batch</th></tr></thead><tbody></tbody></table>';
			echo '<p><button type="button" class="button bzj-first">« First</button> <button type="button" class="button bzj-prev">‹ Previous</button> ';
			echo 'Page <select class="bzj-page" style="float:none;width:auto"></select> of <span class="bzj-pages">1</span> ';
			echo '<button type="button" class="button bzj-next">Next ›</button> <button type="button" class="button bzj-last">Last »</button> <span class="bzj-total"></span></p></div>';
		}
		echo '</div>';

		/* Content access */
		$cfg   = self::gate_config( $coupon_id );
		$gated = array_map( 'absint', (array) get_post_meta( $coupon_id, '_bzj_cc_gate_posts', true ) );
		echo '<div class="bzj-cc-tab options_group" data-tab="access" hidden>';
		echo '<p class="form-field"><label>Gated content</label><select class="wc-product-search" multiple style="width:50%" name="bzj_cc[gate_posts][]" data-action="bzj_cc_search_content" data-placeholder="Search pages, posts, courses&hellip;" data-minimum_input_length="2">';
		foreach ( array_filter( $gated ) as $pid ) {
			if ( get_post( $pid ) ) {
				printf( '<option value="%d" selected>%s</option>', $pid, esc_html( self::post_label( $pid ) ) );
			}
		}
		echo '</select></p>';
		self::select_field( 'gate_scope', 'Lock', $cfg['scope'], array(
			'page'   => 'Whole page (recommended)',
			'inline' => 'Main text area only (the rest of the page stays visible)',
		) );
		self::text_field( 'gate_message', 'Gate message', $cfg['message'] );
		self::text_field( 'gate_days', 'Access lasts (days)', $cfg['days'], '', 'number', array( 'min' => 1, 'max' => 3650 ) );
		self::select_field( 'gate_consume', 'Unlock limit', '0' === (string) $cfg['consume'] ? '0' : '1', array(
			'1' => 'Uses per code (does not affect other benefits)',
			'0' => 'No limit while the code is valid',
		) );
		self::access_fields( $coupon_id );
		echo '</div>';

		echo '<div class="bzj-cc-tab options_group" data-tab="tiers" hidden>';
		self::tiers_tab( $coupon_id );
		echo '</div>';

		/* Add-on tabs */
		foreach ( $addons as $slug => $addon ) {
			echo '<div class="bzj-cc-tab options_group" data-tab="addon_' . esc_attr( $slug ) . '" hidden>';
			try {
				$state = self::addon_state( $addon );
				if ( true !== $state ) {
					echo '<p style="padding:0 12px">' . esc_html( $state ) . '</p>';
				} elseif ( isset( $addon['tab'] ) && is_callable( $addon['tab'] ) ) {
					call_user_func( $addon['tab'], (int) $coupon_id, $coupon, $row );
				}
			} catch ( Throwable $e ) {
				self::log( 'Add-on ' . $slug . ': ' . $e->getMessage() );
				echo '<p style="padding:0 12px">This add-on failed to load. See the PHP error log.</p>';
			}
			echo '</div>';
		}
		echo '</div>';
		?>
		<script>
		jQuery(function ($) {
			var panel = $('#bzj_cc_panel');
			function show(tab) {
				panel.find('.bzj-cc-tabs a').removeClass('nav-tab-active').filter('[data-tab="' + tab + '"]').addClass('nav-tab-active');
				panel.find('.bzj-cc-tab').each(function () { this.hidden = $(this).data('tab') !== tab; });
			}
			panel.on('click', '.bzj-cc-tabs a', function (e) { e.preventDefault(); show($(this).data('tab')); });

			panel.on('click', '.bzj-add', function () {
				var box = $(this).closest('.bzj-repeat'), i = parseInt(box.attr('data-next'), 10);
				box.attr('data-next', i + 1);
				$(box.find('template').html().replace(/__i__/g, i)).insertBefore(box.find('template'));
				tierOptions();
				$(document.body).trigger('wc-enhanced-select-init');
			});
			panel.on('click', '.bzj-remove', function () { $(this).closest('.bzj-row').remove(); tierOptions(); });
			// Keeps every tier drop-down in step with the tier rows.
			function tierOptions() {
				var n = panel.find('input[name^="bzj_cc[tiers]"][name$="[codes]"]').length;
				panel.find('.bzj-row .bzj-tier-pick').each(function () {
					var sel = $(this), v = parseInt(sel.val(), 10) || 0;
					sel.find('option:gt(0)').remove();
					for (var t = 1; t <= Math.max(n, v); t++) { sel.append($('<option>').val(t).text('Tier ' + t)); }
					sel.val(v);
				});
			}

			var page = 1, pages = 1;
			function load(n) {
				var box = $('#bzj_cc_list');
				if (!box.length) { return; }
				$.post(ajaxurl, {action: 'bzj_cc_codes', nonce: box.data('nonce'), coupon_id: box.data('coupon'), paged: n, per: box.find('.bzj-per').val(), search: box.find('.bzj-search').val()}).done(function (r) {
					var body = box.find('tbody').empty();
					if (!r.success) { body.append($('<tr>').append($('<td colspan="6">').text(r.data))); return; }
					page = r.data.paged; pages = r.data.pages;
					$.each(r.data.rows, function (i, row) {
						var tr = $('<tr>');
						$.each(row, function (j, v) { tr.append($('<td>').text(v)); });
						body.append(tr);
					});
					var select = box.find('.bzj-page').empty(), from = Math.max(1, page - 100), to = Math.min(pages, page + 100);
					if (from > 1) { select.append($('<option>').val(1).text(1)); }
					for (var i = from; i <= to; i++) { select.append($('<option>').val(i).text(i)); }
					if (to < pages) { select.append($('<option>').val(pages).text(pages)); }
					select.val(page);
					box.find('.bzj-pages').text(pages);
					box.find('.bzj-total').text('(' + r.data.total + ' codes)');
					box.find('.bzj-first, .bzj-prev').prop('disabled', page <= 1);
					box.find('.bzj-next, .bzj-last').prop('disabled', page >= pages);
				});
			}
			// Delegated: the export tab is re-rendered after a batch is generated.
			panel.on('click', '.bzj-first', function () { load(1); });
			panel.on('click', '.bzj-prev', function () { load(page - 1); });
			panel.on('click', '.bzj-next', function () { load(page + 1); });
			panel.on('click', '.bzj-last', function () { load(pages); });
			panel.on('change', '#bzj_cc_list .bzj-page', function () { load($(this).val()); });
			panel.on('change', '#bzj_cc_list .bzj-per, #bzj_cc_list .bzj-search', function () { load(1); });
			panel.on('keydown', '#bzj_cc_list .bzj-search', function (e) { if (e.which === 13) { e.preventDefault(); load(1); } });
			panel.on('click', '.bzj-cc-tabs a[data-tab="export"]', function () { load(page); });

			function preview() {
				var el = $('#bzj_cc_preview'), chars = ($('#bzj_cc_charset').val() || '').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'X';
				var n = Math.max(4, Math.min(32, parseInt($('#bzj_cc_code_length').val(), 10) || 7)), r = '';
				for (var i = 0; i < n; i++) { r += chars.charAt((i * 7 + 3) % chars.length); }
				var parent = ($('#title').val() || el.data('parent') || 'PARENT').toString().toUpperCase();
				var sep = ($('#bzj_cc_sep').val() || '').replace(/[^\-_.~]/g, ''), f = $('#bzj_cc_format').val();
				el.text(f === 'prefix' ? r + sep + parent : (f === 'independent' ? r : parent + sep + r));
			}
			panel.on('input change', 'input, select', preview);
			$('#title').on('input', preview);
			preview();

			var queue = <?php echo wp_json_encode( $pending ); ?>, links = [];
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'bzj_cc_generate' ) ); ?>;
			function next() {
				if (!queue.length) {
					$('#bzj_cc_msg').text('Done.');
					$('#bzj_cc_bar').val(100);
					// Refresh the counts and export buttons without discarding unsaved coupon fields.
					if (links.length) {
						$.get(window.location.href, function (html) {
							var doc = new DOMParser().parseFromString(html, 'text/html');
							var fresh = doc.querySelector('#bzj_cc_panel .bzj-cc-tab[data-tab="export"]');
							if (fresh) { panel.find('.bzj-cc-tab[data-tab="export"]').html(fresh.innerHTML); load(1); }
						});
					}
					$.each(links, function (i, l) {
						$('#bzj_cc_done').append($('<a class="button button-primary">').attr('href', l.url).text('Download cards CSV (batch ' + l.id + ')'), ' ');
					});
					return;
				}
				$.post(ajaxurl, {action: 'bzj_cc_generate', nonce: nonce, batch_id: queue[0].id})
					.done(function (r) {
						if (!r.success) { $('#bzj_cc_msg').text(r.data); return; }
						$('#bzj_cc_bar').val(100 * r.data.generated / r.data.requested);
						$('#bzj_cc_msg').text(r.data.generated + ' of ' + r.data.requested);
						if (r.data.done) { links.push({id: queue[0].id, url: queue[0].export}); queue.shift(); }
						next();
					})
					.fail(function () { $('#bzj_cc_msg').text('Interrupted. Generation continues in the background; reload to check.'); });
			}
			if (queue.length) {
				$('a[href="#bzj_cc_panel"]').trigger('click');
				show('generate');
				next();
			}
		});
		</script>
		<?php
	}

	private static function check_field( $key, $label, $value, $desc ) {
		woocommerce_wp_checkbox( array(
			'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label,
			'value' => $value ? 'yes' : 'no', 'description' => $desc,
		) );
	}

	private static function text_field( $key, $label, $value, $desc = '', $type = 'text', $attrs = array() ) {
		woocommerce_wp_text_input( array(
			'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label, 'value' => (string) $value,
			'description' => $desc, 'desc_tip' => false, 'type' => $type, 'custom_attributes' => $attrs,
		) );
	}

	private static function select_field( $key, $label, $value, $options ) {
		woocommerce_wp_select( array(
			'id' => 'bzj_cc_' . $key, 'name' => 'bzj_cc[' . $key . ']', 'label' => $label,
			'value' => $value, 'options' => $options,
		) );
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
			|| ! current_user_can( 'manage_woocommerce' ) ) {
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
		$restricted = self::save_rules( $coupon_id, $in );
		$picked     = $new;
		$new        = array_values( array_unique( array_merge( $new, $restricted ) ) );
		$old        = array_values( array_unique( array_merge( $old, array_map( 'absint', (array) get_post_meta( $coupon_id, '_bzj_cc_gate_all', true ) ) ) ) );
		$old        = array_filter( $old );
		update_post_meta( $coupon_id, '_bzj_cc_gate_all', $new );
		foreach ( array_diff( $old, $new ) as $pid ) {
			delete_post_meta( $pid, '_bzj_cc_gate', $coupon_id );
			delete_post_meta( $pid, '_bzj_wc_cc_gate_parent', $coupon_id );
		}
		foreach ( array_diff( $new, $old ) as $pid ) {
			add_post_meta( $pid, '_bzj_cc_gate', (int) $coupon_id );
		}
		update_post_meta( $coupon_id, '_bzj_cc_gate_posts', $picked );
		update_post_meta( $coupon_id, '_bzj_cc_gate_cfg', array(
			'message' => $str( 'gate_message' ),
			'days'    => max( 1, min( 3650, (int) $str( 'gate_days', '30' ) ) ),
			'consume' => '0' === $str( 'gate_consume' ) ? 0 : 1,
			'scope'   => 'inline' === $str( 'gate_scope' ) ? 'inline' : 'page',
		) );

		if ( ! self::ready() ) {
			self::error_notice( 'the gated content was saved, but the campaign was not: ' . self::$db_error );
			return;
		}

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
				'discount'       => isset( $in['discount'] ) ? 1 : 0,
				'format'         => $one( 'format', array( 'suffix', 'prefix', 'independent' ) ),
				'code_length'    => max( 4, min( 32, (int) $str( 'code_length', '7' ) ) ),
				'sep'            => substr( preg_replace( '/[^\-_.~]/', '', $str( 'sep' ) ), 0, 5 ),
				'charset'        => $charset,
				'max_uses'       => max( 0, (int) $str( 'max_uses', '1' ) ),
				'stacking'       => isset( $in['stacking'] ) ? 1 : 0,
				'refund_policy'  => $one( 'refund_policy', array( 'keep', 'restore' ) ),
				'qr_url'         => substr( esc_url_raw( $str( 'qr_url' ) ), 0, 255 ),
				'updated_at'     => self::now(),
			);

			$cols    = array_keys( $d );
			$updates = array();
			foreach ( array_slice( $cols, 1 ) as $col ) {
				$updates[] = "$col = VALUES($col)";
			}
			self::run(
				'INSERT INTO wc_cc_campaigns (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', array_fill( 0, count( $cols ), '?' ) ) . ')
				 ON DUPLICATE KEY UPDATE ' . implode( ',', $updates ),
				array_values( $d )
			);
			self::audit( 'campaign_saved', $coupon_id );

			foreach ( self::addons() as $slug => $addon ) {
				if ( isset( $addon['save'] ) && is_callable( $addon['save'] ) && true === self::addon_state( $addon ) ) {
					try {
						call_user_func( $addon['save'], (int) $coupon_id, $coupon, self::get_campaign( $coupon_id ) );
					} catch ( Throwable $e ) {
						self::log( 'Add-on ' . $slug . ': ' . $e->getMessage() );
						self::error_notice( 'the ' . $slug . ' add-on could not save its settings.' );
					}
				}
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
				'INSERT INTO wc_cc_batches (coupon_id, requested, max_uses, expires_at, distributor, notes, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)',
				array( (int) $coupon_id, $qty, $uses, $expires, substr( $str( 'distributor' ), 0, 190 ), substr( $str( 'notes' ), 0, 250 ), (int) get_current_user_id(), self::now() )
			);
			$batch_id = (int) self::db()->insert_id;
			// Finishes the batch even if the browser is closed.
			wp_schedule_single_event( time() + 120, 'bzj_cc_cron_generate', array( $batch_id ) );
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
		$issued = (int) self::val( 'SELECT COUNT(*) FROM wc_cc_codes WHERE coupon_id = ?', array( (int) $c['coupon_id'] ) );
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

	public static function cron_generate( $batch_id ) {
		if ( ! self::ready() ) {
			wp_schedule_single_event( time() + 600, 'bzj_cc_cron_generate', array( (int) $batch_id ) );
			return;
		}
		try {
			$start = time();
			do {
				$r = self::generate_chunk( (int) $batch_id );
			} while ( ! $r['done'] && time() - $start < 20 );
			if ( ! $r['done'] ) {
				wp_schedule_single_event( time() + 60, 'bzj_cc_cron_generate', array( (int) $batch_id ) );
			}
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
		}
	}

	public static function generate_chunk( $batch_id ) {
		$coupon_id = (int) self::val( 'SELECT coupon_id FROM wc_cc_batches WHERE id = ?', array( (int) $batch_id ) );
		if ( ! $coupon_id ) {
			throw new RuntimeException( 'Batch not found.' );
		}
		$coupon = self::parent_coupon( $coupon_id );

		return self::tx( function () use ( $batch_id, $coupon_id, $coupon ) {
			$c    = self::row( 'SELECT * FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( $coupon_id ) );
			$b    = self::row( 'SELECT * FROM wc_cc_batches WHERE id = ? FOR UPDATE', array( (int) $batch_id ) );
			$want = min( self::CHUNK, (int) $b['requested'] - (int) $b['generated'] );
			$made = 0;

			if ( $want > 0 ) {
				if ( 1 === (int) $c['next_serial'] ) {
					// Uses of the parent before child codes existed still count toward its limit.
					self::run( 'UPDATE wc_cc_campaigns SET baseline_uses = ? WHERE coupon_id = ?', array( (int) $coupon->get_usage_count( 'edit' ), $coupon_id ) );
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
				foreach ( self::rows( "SELECT code_key FROM wc_cc_codes WHERE code_key IN ($marks)", $keys ) as $r ) {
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
						'INSERT IGNORE INTO wc_cc_codes (coupon_id, batch_id, code, code_key, serial, max_uses, expires_at, created_at) VALUES '
							. implode( ',', array_fill( 0, count( $list ), '(?,?,?,?,?,?,?,?)' ) ),
						$values
					);
					self::run( 'UPDATE wc_cc_campaigns SET next_serial = ? WHERE coupon_id = ?', array( $serial, $coupon_id ) );
					self::run( 'UPDATE wc_cc_batches SET generated = generated + ? WHERE id = ?', array( (int) $made, (int) $batch_id ) );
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
		$sql = "SELECT COUNT(*) FROM wc_cc_redemptions WHERE status = 'held' AND expires_at > ? AND $where";
		if ( $own ) {
			$sql .= ' AND (order_id IS NULL OR order_id NOT IN (' . implode( ',', array_map( 'absint', $own ) ) . '))';
		}
		return (int) self::val( $sql, array_merge( array( self::now() ), $params ) );
	}

	private static function count_uses( array $row, $channel ) {
		$since = self::reset_cutoff( $row['coupon_id'], $channel, isset( $row['expires_at'] ) ? $row['expires_at'] : null );
		return (int) self::val( "SELECT COUNT(*) FROM wc_cc_redemptions WHERE code_id = ? AND channel = ? AND status = 'redeemed' AND updated_at > ?", array( (int) $row['id'], $channel, $since ) );
	}

	/**
	 * The single rule set for validation and claiming. Returns '' when the code may be used.
	 * $ctx: channel (capability key), max (optional allowance), user_id, email, own (order IDs), codes (other coupon codes), consume.
	 */
	private static function blocker( array $row, array $ctx ) {
		$channel = $ctx['channel'];
		if ( ! (int) $row['enabled'] ) {
			return 'This code campaign is not active.';
		}
		if ( 'discount' === $channel && ! (int) $row['discount'] ) {
			return 'This code does not give a checkout discount.';
		}
		if ( 'active' !== $row['status'] ) {
			return 'This code has been disabled.';
		}
		$parent = self::parent_coupon( $row['coupon_id'] );
		if ( ! $parent->get_id() || 'publish' !== get_post_status( $parent->get_id() ) ) {
			return 'This code campaign is not active.';
		}
		if ( self::is_expired( $row['coupon_id'], $row['expires_at'] ) ) {
			return 'This code has expired.';
		}

		$user_id = (int) $ctx['user_id'];
		$email   = self::key( $ctx['email'] );
		$own     = $ctx['own'];

		// WooCommerce checks email restrictions itself at checkout, but not for the other channels.
		$allowed = array_filter( (array) $parent->get_email_restrictions() );
		if ( 'discount' !== $channel && $allowed ) {
			$match = false;
			foreach ( $allowed as $pattern ) {
				$regex = '/^' . str_replace( '\*', '.*', preg_quote( self::key( $pattern ), '/' ) ) . '$/';
				$match = $match || preg_match( $regex, $email );
			}
			if ( ! $match ) {
				return 'This code is not available for your account.';
			}
		}

		if ( 'discount' === $channel && ! (int) $row['stacking'] ) {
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
			$max = (int) ( isset( $ctx['max'] ) ? $ctx['max'] : $row['max_uses'] );
			if ( $max && self::count_uses( $row, $channel ) + self::holds( 'code_id = ? AND channel = ?', array( (int) $row['id'], $channel ), $own ) >= $max ) {
				if ( 'gate' === $channel ) {
					return 'This code has already been used to unlock content.';
				}
				return 'discount' === $channel ? 'This discount has already been used, or is reserved by another order.' : 'You have already used this benefit of the code.';
			}
		}

		// The coupon's own usage limits belong to its discount.
		if ( $ctx['consume'] && 'discount' === $channel ) {
			$limit = (int) $parent->get_usage_limit();
			if ( $limit && (int) $row['baseline_uses'] + (int) $row['redeemed_count'] + self::holds( "coupon_id = ? AND channel = 'discount'", array( (int) $row['coupon_id'] ), $own ) >= $limit ) {
				return 'This campaign has reached its usage limit.';
			}
			$per = (int) $parent->get_usage_limit_per_user();
			if ( $per && ( $user_id || $email ) ) {
				$who   = "channel = 'discount' AND " . ( $user_id ? '(user_id = ? OR email = ?)' : 'email = ?' );
				$args  = $user_id ? array( (int) $row['coupon_id'], $user_id, $email ) : array( (int) $row['coupon_id'], $email );
				$used  = (int) self::val( "SELECT COUNT(*) FROM wc_cc_redemptions WHERE status = 'redeemed' AND coupon_id = ? AND $who", $args );
				$store = $parent->get_data_store();
				$used  = max( $used, (int) ( $user_id ? $store->get_usage_by_user_id( $parent, $user_id ) : $store->get_usage_by_email( $parent, $email ) ) );
				if ( $used + self::holds( "coupon_id = ? AND $who", $args, $own ) >= $per ) {
					return 'You have reached the usage limit for this campaign.';
				}
			}
		}

		return (string) apply_filters( 'bzj_cc_blocker', '', $row, $ctx );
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
				'channel' => 'discount',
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
				if ( self::val( "SELECT id FROM wc_cc_redemptions WHERE code_id = ? AND order_id = ? AND status = 'redeemed'", array( (int) $row['id'], $object->get_id() ) ) ) {
					return true;
				}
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
	 * 7. CLAIMING CODES (holds for orders, immediate use for rewards and gates)
	 * =================================================================== */

	/** Must run inside tx(). Returns the redemption ID, or 0 for a non-consuming check. */
	private static function claim( array $found, array $ctx, $order_id = null ) {
		self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $found['coupon_id'] ) );
		self::row( 'SELECT id FROM wc_cc_codes WHERE id = ? FOR UPDATE', array( (int) $found['id'] ) );
		$row = self::find( $found['code'], true );
		if ( ! $row ) {
			throw new DomainException( 'Invalid code.' );
		}

		$existing = $order_id
			? self::row( 'SELECT id, status FROM wc_cc_redemptions WHERE code_id = ? AND order_id = ?', array( (int) $row['id'], (int) $order_id ) )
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
				"UPDATE wc_cc_redemptions SET status = 'released', updated_at = ? WHERE code_id = ? AND order_id = ? AND status = 'held'",
				array( self::now(), (int) $row['id'], (int) $stale )
			);
		}

		return self::record( $row, $ctx, $order_id, $existing );
	}

	private static function record( array $row, array $ctx, $order_id, $existing = null ) {
		$expires = self::now( MINUTE_IN_SECONDS * (int) apply_filters( 'bzj_cc_hold_minutes', self::HOLD_MIN ) );
		// Order flows pass the order's IP: a payment webhook must not record the gateway's address.
		$ip = substr( (string) ( array_key_exists( 'ip', $ctx ) ? $ctx['ip'] : self::client_ip() ), 0, 45 );

		$user  = $ctx['user_id'] ? get_userdata( (int) $ctx['user_id'] ) : false;
		$login = $user ? substr( $user->user_login, 0, 60 ) : '';

		if ( $existing ) {
			self::run(
				"UPDATE wc_cc_redemptions SET status = 'held', expires_at = ?, user_id = ?, email = ?, ip = ?, user_login = ?, updated_at = ? WHERE id = ?",
				array( $expires, (int) $ctx['user_id'], self::key( $ctx['email'] ), $ip, $login, self::now(), (int) $existing['id'] )
			);
			return (int) $existing['id'];
		}

		self::run(
			'INSERT INTO wc_cc_redemptions (code_id, coupon_id, channel, order_id, user_id, email, ip, user_login, status, expires_at, created_at, updated_at)
			 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
			array(
				(int) $row['id'], (int) $row['coupon_id'], $ctx['channel'], $order_id ? (int) $order_id : null,
				(int) $ctx['user_id'], self::key( $ctx['email'] ), $ip, $login, 'held', $expires, self::now(), self::now(),
			)
		);
		return (int) self::db()->insert_id;
	}

	/** Must run inside tx(). Turns a redemption row into a counted use. */
	private static function consume( $rid ) {
		$r = self::row( 'SELECT * FROM wc_cc_redemptions WHERE id = ? FOR UPDATE', array( (int) $rid ) );
		if ( ! $r || 'redeemed' === $r['status'] ) {
			return null;
		}
		$code = self::row( 'SELECT status, max_uses FROM wc_cc_codes WHERE id = ?', array( (int) $r['code_id'] ) );
		// Only a late-paid order can be over its allowance here; claims were already checked.
		$r['conflict'] = 'active' !== $code['status'] || ( 'discount' === $r['channel'] && (int) $code['max_uses'] && self::count_uses( array( 'id' => $r['code_id'], 'coupon_id' => $r['coupon_id'] ), 'discount' ) >= (int) $code['max_uses'] );

		self::run( "UPDATE wc_cc_redemptions SET status = 'redeemed', updated_at = ? WHERE id = ?", array( self::now(), (int) $rid ) );
		if ( self::rules( $r['coupon_id'] )['count_any'] && self::rules( $r['coupon_id'] )['tiers'] ) {
			$max = (int) self::val( 'SELECT max_uses FROM wc_cc_codes WHERE id = ?', array( (int) $r['code_id'] ) );
			self::tier_credit( $r['coupon_id'], $r['code_id'], $max, (int) $r['user_id'], (string) $r['ip'], $r['channel'] );
		}
		self::run( 'UPDATE wc_cc_codes SET use_count = use_count + 1, last_used_at = ? WHERE id = ?', array( self::now(), (int) $r['code_id'] ) );
		if ( 'discount' === $r['channel'] ) {
			self::run( 'UPDATE wc_cc_campaigns SET redeemed_count = redeemed_count + 1 WHERE coupon_id = ?', array( (int) $r['coupon_id'] ) );
		}
		return $r;
	}

	/** Must run inside tx() with the campaign locked. */
	private static function unconsume( array $r, $status ) {
		$n = self::run( "UPDATE wc_cc_redemptions SET status = ?, updated_at = ? WHERE id = ? AND status = 'redeemed'", array( $status, self::now(), (int) $r['id'] ) );
		if ( $n ) {
			self::run( 'UPDATE wc_cc_codes SET use_count = IF(use_count > 0, use_count - 1, 0) WHERE id = ?', array( (int) $r['code_id'] ) );
			if ( 'discount' === $r['channel'] ) {
				self::run( 'UPDATE wc_cc_campaigns SET redeemed_count = IF(redeemed_count > 0, redeemed_count - 1, 0) WHERE coupon_id = ?', array( (int) $r['coupon_id'] ) );
			}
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
			'channel' => 'discount',
			'consume' => true,
			'user_id' => $order->get_customer_id(),
			'email'   => $order->get_billing_email(),
			'ip'      => $order->get_customer_ip_address(),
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
				self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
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
					self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
					self::row( 'SELECT id FROM wc_cc_codes WHERE id = ? FOR UPDATE', array( (int) $row['id'] ) );
					$existing = self::row( 'SELECT id FROM wc_cc_redemptions WHERE code_id = ? AND order_id = ?', array( (int) $row['id'], $order->get_id() ) );
					$rid      = $existing ? (int) $existing['id'] : self::record(
						$row,
						array( 'channel' => 'discount', 'user_id' => $order->get_customer_id(), 'email' => $order->get_billing_email(), 'ip' => $order->get_customer_ip_address() ),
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
				self::notify( 'bzj_cc_redeemed', $done, $row );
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
				"UPDATE wc_cc_redemptions SET expires_at = ? WHERE order_id = ? AND status = 'held'",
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
				"UPDATE wc_cc_redemptions SET status = 'released', updated_at = ? WHERE order_id = ? AND status = 'held'",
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
				"SELECT r.*, p.refund_policy FROM wc_cc_redemptions r
				 INNER JOIN wc_cc_campaigns p ON p.coupon_id = r.coupon_id
				 WHERE r.order_id = ? AND r.status = 'redeemed'",
				array( (int) $order_id )
			);
			foreach ( $list as $r ) {
				self::notify( 'bzj_cc_reversed', $r, $order );
				if ( 'discount' !== $r['channel'] || 'restore' !== $r['refund_policy'] ) {
					continue;
				}
				$n = self::tx( function () use ( $r ) {
					self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $r['coupon_id'] ) );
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
		if ( ! $row || ! (int) $row['discount'] ) {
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
	 * 9. REDEMPTION HUB AND REWARDS  [bzj_cc_redeem]
	 * =================================================================== */

	/** An add-on failure must never undo or block a counted redemption. */
	private static function notify( $hook, ...$args ) {
		try {
			do_action( $hook, ...$args );
		} catch ( Throwable $e ) {
			self::log( $hook . ': ' . $e->getMessage() );
		}
	}

	/** The visitor's IP address, or '' when it cannot be determined. */
	private static function client_ip() {
		$key = defined( 'BZJ_CC_IP_HEADER' ) && ! empty( $_SERVER[ BZJ_CC_IP_HEADER ] ) ? BZJ_CC_IP_HEADER : 'REMOTE_ADDR';
		$raw = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
		$all = explode( ',', $raw ); // In a forwarded list, the last entry is the one your own proxy added.
		$ip  = (string) apply_filters( 'bzj_cc_client_ip', trim( end( $all ) ) );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** SQL matching the current visitor's own uses: the account when logged in, otherwise the IP. */
	private static function identity() {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			return array( 'user_id = ?', (int) $user_id );
		}
		$ip = self::client_ip();
		return '' === $ip ? null : array( 'user_id = 0 AND ip = ?', $ip );
	}

	/** The id of this visitor's live use of the card for content, or 0. */
	private static function prior_unlock( $code_id, $days ) {
		$who = self::identity();
		return $who ? (int) self::val(
			"SELECT id FROM wc_cc_redemptions WHERE code_id = ? AND channel = 'gate' AND status = 'redeemed' AND updated_at > ? AND {$who[0]} ORDER BY id DESC LIMIT 1",
			array( (int) $code_id, self::now( -DAY_IN_SECONDS * (int) $days ), $who[1] )
		) : 0;
	}

	private static function rate_ok( $bucket ) {
		$ip   = self::client_ip();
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

	private static function form_open( $action, array $hidden = array() ) {
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $hidden as $k => $v ) {
			$html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $html . wp_nonce_field( $action, '_bzj_nonce', true, false );
	}

	private static function code_form( $action, $button, array $hidden = array() ) {
		$value = isset( $_GET['bzj_code'] ) ? sanitize_text_field( wp_unslash( $_GET['bzj_code'] ) ) : '';
		$html  = self::form_open( $action, $hidden );
		$html .= '<p><input type="text" name="bzj_code" maxlength="100" required autocomplete="off" aria-label="Code" placeholder="Enter your code" value="' . esc_attr( $value ) . '"> ';
		return $html . '<button type="submit" class="button">' . esc_html( $button ) . '</button></p></form>';
	}

	private static function posted_code() {
		return isset( $_POST['bzj_code'] ) ? sanitize_text_field( wp_unslash( $_POST['bzj_code'] ) ) : '';
	}

	private static function token_code( $token ) {
		return $token ? (string) get_transient( 'bzj_cc_o_' . sanitize_key( $token ) ) : '';
	}

	public static function redeem_shortcode( $atts ) {
		$atts  = shortcode_atts( array( 'button' => 'Check code', 'results_url' => '' ), $atts );
		$token = isset( $_GET['bzj_offer'] ) ? sanitize_key( $_GET['bzj_offer'] ) : '';
		$code  = self::token_code( $token );
		if ( '' !== $code || $token ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
		}
		$hidden = $atts['results_url'] ? array( 'results_url' => esc_url_raw( $atts['results_url'] ) ) : array();
		$html   = '<div class="bzj-redeem">' . self::flash() . self::code_form( 'bzj_cc_lookup', $atts['button'], $hidden );
		if ( '' !== $code ) {
			$html .= self::offers_html( $code, $token );
		}
		return $html . '</div>';
	}

	/** Looking a code up never uses it. */
	public static function handle_lookup() {
		check_admin_referer( 'bzj_cc_lookup', '_bzj_nonce' );
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		$back = remove_query_arg( 'bzj_offer', $back );
		if ( ! self::rate_ok( 'lookup' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$row = self::ready() ? self::find( self::posted_code(), true ) : null;
		if ( ! $row ) {
			self::flash_redirect( $back, self::ready() ? 'Invalid code.' : 'Redemption is temporarily unavailable.', false );
		}
		$token = strtolower( wp_generate_password( 24, false ) );
		set_transient( 'bzj_cc_o_' . $token, $row['code'], 30 * MINUTE_IN_SECONDS );
		if ( ! empty( $_POST['results_url'] ) ) {
			$back = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['results_url'] ) ), $back );
		}
		wp_safe_redirect( add_query_arg( 'bzj_offer', $token, remove_query_arg( 'bzj_msg', $back ) ) );
		exit;
	}

	/** Capabilities registered by add-ons for this code. */
	private static function addon_capabilities( array $row, $user_id ) {
		$out = array();
		try {
			$list = (array) apply_filters( 'bzj_cc_capabilities', array(), $row, (int) $user_id );
		} catch ( Throwable $e ) {
			self::log( 'bzj_cc_capabilities: ' . $e->getMessage() );
			return $out;
		}
		foreach ( $list as $key => $cap ) {
			$key = substr( sanitize_key( $key ), 0, 32 );
			if ( '' === $key || 'discount' === $key || 'gate' === $key || empty( $cap['label'] ) ) {
				continue;
			}
			$out[ $key ] = array_merge( array( 'description' => '', 'login' => true, 'max_uses' => (int) $row['max_uses'], 'apply' => null, 'url' => '' ), $cap );
		}
		return $out;
	}

	private static function context( $channel, $user_id ) {
		$user = $user_id ? get_userdata( $user_id ) : null;
		return array(
			'channel' => $channel, 'consume' => true, 'user_id' => (int) $user_id,
			'email'   => $user ? $user->user_email : '', 'own' => array(), 'codes' => array(),
		);
	}

	private static function gated_pages( $coupon_id ) {
		return array_values( array_filter(
			array_map( 'absint', (array) get_post_meta( $coupon_id, '_bzj_cc_gate_posts', true ) ),
			function ( $pid ) {
				return $pid && 'publish' === get_post_status( $pid );
			}
		) );
	}

	/** "Used 1 of 1" for one capability. */
	private static function usage_line( array $row, $channel, $max ) {
		$used = self::count_uses( $row, $channel );
		return $max ? sprintf( 'Used %d of %d', min( $used, $max ), $max ) : sprintf( 'Used %d (no limit)', $used );
	}

	private static function card_html( $title, $description, $status, $action ) {
		return '<li class="bzj-capability"><strong>' . esc_html( $title ) . '</strong>'
			. ( $description ? '<br>' . esc_html( $description ) : '' )
			. ( $status ? '<br><small>' . esc_html( $status ) . '</small>' : '' )
			. ( $action ? '<div>' . $action . '</div>' : '' ) . '</li>';
	}

	/** Every capability of the code, used or not. */
	private static function offers_html( $code, $token ) {
		try {
			$row = self::ready() ? self::find( $code, true ) : null;
			if ( ! $row ) {
				return '<p>This code is no longer available.</p>';
			}
			$user_id = get_current_user_id();
			$max     = (int) $row['max_uses'];
			$login   = '<a class="button" href="' . esc_url( wp_login_url( add_query_arg( 'bzj_offer', $token, get_permalink() ) ) ) . '">Log in to redeem</a>';
			$items   = array();

			if ( (int) $row['discount'] ) {
				$reason = self::blocker( $row, self::context( 'discount', $user_id ) );
				$action = '';
				if ( ! $reason && function_exists( 'wc_get_page_permalink' ) ) {
					$action = '<a class="button" href="' . esc_url( add_query_arg( 'bzj_code', rawurlencode( $row['code'] ), wc_get_page_permalink( 'shop' ) ) ) . '">Use at checkout</a>';
				}
				$items[] = self::card_html( 'Shop discount', $reason, self::usage_line( $row, 'discount', $max ), $action );
			}

			$pages = self::gated_pages( $row['coupon_id'] );
			if ( $pages ) {
				$limited = self::gate_consumes( $row );
				$ctx     = array_merge( self::context( 'gate', $user_id ), array( 'consume' => $limited ) );
				$mine    = $limited && self::prior_unlock( $row['id'], self::access_days( $row['coupon_id'] ) );
				if ( $mine ) {
					$ctx['consume'] = false;
				}
				$reason  = self::blocker( $row, $ctx );
				$action  = '';
				foreach ( $pages as $pid ) {
					$title = get_the_title( $pid );
					$rule  = self::post_rule( $row['coupon_id'], $pid );
					if ( self::can_view( (int) $row['coupon_id'], 'p:' . self::target_post( $pid ), $rule ) ) {
						$action .= '<p><a class="button" href="' . esc_url( get_permalink( $pid ) ) . '">View ' . esc_html( $title ) . '</a></p>';
					} elseif ( $rule['tier'] ) {
						$action .= '<p>' . esc_html( $title . ': needs Tier ' . $rule['tier'] ) . '</p>';
					} elseif ( $rule['roles'] && ! $reason ) {
						$action .= '<p>' . esc_html( $title . ': for selected members, or with a code on the page itself' ) . '</p>';
					} elseif ( ! $reason ) {
						$action .= self::form_open( 'bzj_cc_unlock', array( 'post_id' => $pid, 'bzj_code' => $row['code'], 'go' => 1 ) )
							. '<button type="submit" class="button">Unlock ' . esc_html( $title ) . '</button></form>';
					}
				}
				$status  = $mine ? 'Already used by you: opening more content costs nothing' : ( $limited ? self::usage_line( $row, 'gate', $max ) : 'No unlock limit' );
				$items[] = self::card_html( 'Exclusive content', $reason ? $reason : implode( ', ', array_map( 'get_the_title', $pages ) ), $status, $action );
			}

			$rules = self::rules( $row['coupon_id'] );
			if ( $rules['css'] ) {
				$items[] = self::card_html( 'Locked sections', 'Enter this code on a locked section of the site to open it.', '', '' );
			}
			if ( $rules['tiers'] ) {
				$reason  = self::blocker( $row, array_merge( self::context( 'tier', $user_id ), array( 'consume' => false ) ) );
				$items[] = '<li class="bzj-capability"><strong>Tier progress</strong>' . self::tier_summary( $row['coupon_id'] )
					. ( $reason ? '<p>' . esc_html( $reason ) . '</p>'
						: self::form_open( 'bzj_cc_tier', array( 'bzj_code' => $row['code'] ) ) . '<button type="submit" class="button">Redeem for tier</button></form>' )
					. '</li>';
			}

			foreach ( self::addon_capabilities( $row, $user_id ) as $key => $cap ) {
				$limit  = (int) $cap['max_uses'];
				$reason = self::blocker( $row, array_merge( self::context( $key, $user_id ), array( 'max' => $limit ) ) );
				$action = '';
				if ( ! $reason && $cap['url'] ) {
					$action = '<a class="button" href="' . esc_url( $cap['url'] ) . '">Continue</a>';
				} elseif ( ! $reason && is_callable( $cap['apply'] ) ) {
					$action = $cap['login'] && ! $user_id
						? $login
						: self::form_open( 'bzj_cc_claim', array( 'token' => $token, 'capability' => $key ) ) . '<button type="submit" class="button">Redeem</button></form>';
				}
				$items[] = self::card_html( $cap['label'], $reason ? $reason : $cap['description'], self::usage_line( $row, $key, $limit ), $action );
			}

			$body = $items ? '<h3>What this code gives you</h3><ul>' . implode( '', $items ) . '</ul>' : '<p>This code has no benefits set up yet.</p>';
			return self::details_html( $row ) . $body . self::below_html( $row['coupon_id'], 'hub' );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return '<p>The code could not be checked. Please try again.</p>';
		}
	}

	/** What the coupon offers and its conditions, as label => safe HTML. */
	private static function offer_facts( WC_Coupon $c ) {
		$type   = $c->get_discount_type();
		$types  = wc_get_coupon_types(); // Includes types added by other plugins, such as sign-up fee discounts.
		$amount = (float) $c->get_amount();
		$facts  = array( 'Discount type' => esc_html( isset( $types[ $type ] ) ? $types[ $type ] : $type ) );
		if ( $amount > 0 ) {
			$facts['Value'] = false !== strpos( $type, 'percent' )
				? esc_html( wc_format_decimal( $amount, false, true ) . '% off' )
				: wp_kses_post( wc_price( $amount ) ) . ' off';
		}
		$facts['Free shipping'] = $c->get_free_shipping() ? 'Yes' : 'No';

		$money = array( 'Minimum spend' => $c->get_minimum_amount(), 'Maximum spend' => $c->get_maximum_amount() );
		foreach ( $money as $label => $value ) {
			if ( (float) $value > 0 ) {
				$facts[ $label ] = wp_kses_post( wc_price( $value ) );
			}
		}
		if ( $c->get_individual_use() ) {
			$facts['Combining'] = 'Cannot be used with other coupons';
		}
		if ( $c->get_exclude_sale_items() ) {
			$facts['Sale items'] = 'Excluded';
		}

		$products = function ( array $ids ) {
			$names = array();
			foreach ( array_slice( $ids, 0, 10 ) as $id ) {
				$p = wc_get_product( $id );
				if ( $p && ( 'publish' === get_post_status( $p->get_parent_id() ? $p->get_parent_id() : $id ) ) ) {
					$names[] = $p->get_name();
				}
			}
			$more = count( $ids ) - 10;
			return $names ? esc_html( implode( ', ', $names ) . ( $more > 0 ? " and $more more" : '' ) ) : 'Selected products';
		};
		$terms = function ( array $ids, $taxonomy ) {
			$names = array();
			foreach ( $ids as $id ) {
				$t = get_term( (int) $id, $taxonomy );
				if ( $t && ! is_wp_error( $t ) ) {
					$names[] = $t->name;
				}
			}
			return $names ? esc_html( html_entity_decode( implode( ', ', $names ) ) ) : 'Selected items';
		};
		$lists = array(
			'Valid on products'   => array( $c->get_product_ids(), '' ),
			'Not valid on'        => array( $c->get_excluded_product_ids(), '' ),
			'Valid in categories' => array( $c->get_product_categories(), 'product_cat' ),
			'Excluded categories' => array( $c->get_excluded_product_categories(), 'product_cat' ),
			'Valid for brands'    => array( (array) get_post_meta( $c->get_id(), 'product_brands', true ), 'product_brand' ),
			'Excluded brands'     => array( (array) get_post_meta( $c->get_id(), 'exclude_product_brands', true ), 'product_brand' ),
		);
		foreach ( $lists as $label => $list ) {
			$ids = array_values( array_filter( array_map( 'absint', (array) $list[0] ) ) );
			if ( $ids ) {
				$facts[ $label ] = '' === $list[1] ? $products( $ids ) : $terms( $ids, $list[1] );
			}
		}

		if ( $c->get_email_restrictions() ) {
			$facts['Who can use it'] = 'Only specific email addresses'; // Never publish the addresses.
		}
		if ( $c->get_limit_usage_to_x_items() ) {
			$facts['Item limit'] = sprintf( 'Applies to at most %d item(s)', (int) $c->get_limit_usage_to_x_items() );
		}
		if ( $c->get_usage_limit() ) {
			$facts['Campaign limit'] = sprintf( 'First %d discount uses across all cards', (int) $c->get_usage_limit() );
		}
		if ( $c->get_usage_limit_per_user() ) {
			$facts['Limit per customer'] = sprintf( '%d', (int) $c->get_usage_limit_per_user() );
		}
		$renewals = (int) $c->get_meta( '_wcs_number_payments' );
		if ( $renewals ) {
			$facts['Subscription payments discounted'] = sprintf( '%d', $renewals );
		}
		return $facts;
	}

	/** Card details shown to someone who has entered the code. */
	private static function details_html( array $row ) {
		$parent = self::parent_coupon( $row['coupon_id'] );
		$code   = self::row( 'SELECT created_at, expires_at, status FROM wc_cc_codes WHERE id = ?', array( (int) $row['id'] ) );
		$expiry = array();
		if ( $code['expires_at'] ) {
			$expiry[] = strtotime( $code['expires_at'] . ' UTC' );
		}
		if ( self::rules( $row['coupon_id'] )['reset_days'] ) {
			$facts['Resets'] = esc_html( sprintf( 'Usable again %d day(s) after each use', self::rules( $row['coupon_id'] )['reset_days'] ) );
		}
		if ( self::expiry_ts( $row['coupon_id'], $code['expires_at'] ) ) {
			$expiry[] = self::expiry_ts( $row['coupon_id'], $code['expires_at'] );
		}
		if ( $parent->get_date_expires() ) {
			$expiry[] = $parent->get_date_expires()->getTimestamp();
		}
		$format = get_option( 'date_format' );
		$facts  = array( 'Code' => esc_html( $row['code'] ) );
		if ( (int) $row['discount'] ) {
			$facts = array_merge( $facts, self::offer_facts( $parent ) );
		}
		if ( $parent->get_description() ) {
			$facts['About'] = esc_html( $parent->get_description() );
		}
		$facts['Issued']  = esc_html( get_date_from_gmt( $code['created_at'], $format ) );
		$facts['Expires'] = $expiry ? esc_html( wp_date( $format, min( $expiry ) ) ) : 'No expiry';
		if ( 'active' !== $code['status'] ) {
			$facts['Status'] = 'Disabled';
		}
		$facts = (array) apply_filters( 'bzj_cc_offer_facts', $facts, $row, $parent );
		$html = '<dl class="bzj-redeem-details">';
		foreach ( $facts as $label => $value ) {
			$html .= '<dt><strong>' . esc_html( $label ) . '</strong></dt><dd>' . $value . '</dd>';
		}
		return $html . '</dl>';
	}

	public static function handle_claim() {
		check_admin_referer( 'bzj_cc_claim', '_bzj_nonce' );
		$back  = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		$token = isset( $_POST['token'] ) ? sanitize_key( $_POST['token'] ) : '';
		$key   = isset( $_POST['capability'] ) ? sanitize_key( $_POST['capability'] ) : '';
		if ( ! self::rate_ok( 'claim' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$result = self::use_capability( self::token_code( $token ), $key, get_current_user_id() );
		self::flash_redirect( $back, $result[1], $result[0] ); // Back to the code page, so the other benefits stay in view.
	}

	/** Returns 'done', 'failed' (unknown outcome, retryable) or an error message meaning nothing was delivered. */
	private static function run_capability( array $cap, $rid, array $row, $user_id ) {
		try {
			$result = call_user_func( $cap['apply'], (int) $rid, $row, (int) $user_id );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			return 'failed';
		}
		if ( true === $result ) {
			return 'done';
		}
		return is_wp_error( $result ) ? $result->get_error_message() : 'failed';
	}

	/** Uses one add-on capability of a code. @return array{0:bool,1:string} */
	public static function use_capability( $code, $key, $user_id ) {
		$lock   = 'bzj_cc_u' . (int) $user_id . '_' . substr( md5( (string) $code ), 0, 12 );
		$locked = false;
		try {
			if ( ! self::ready() ) {
				return array( false, 'Redemption is temporarily unavailable.' );
			}
			$row  = self::find( $code, true );
			$caps = $row ? self::addon_capabilities( $row, $user_id ) : array();
			if ( ! isset( $caps[ $key ] ) ) {
				return array( false, 'That benefit is not available. Enter the code again.' );
			}
			$cap = $caps[ $key ];
			if ( $cap['login'] && ! $user_id ) {
				return array( false, 'Please log in to redeem this.' );
			}
			// One at a time per user, so an add-on cannot spend the same balance twice.
			$lock   = $user_id ? 'bzj_cc_u' . (int) $user_id : $lock;
			$locked = (bool) self::val( 'SELECT GET_LOCK(?, 5)', array( $lock ) );
			if ( ! $locked ) {
				return array( false, 'Please try again.' );
			}
			$ctx = array_merge( self::context( $key, $user_id ), array( 'max' => (int) $cap['max_uses'] ) );
			$rid = self::tx( function () use ( $row, $ctx ) {
				$rid = self::claim( $row, $ctx );
				self::consume( $rid );
				return $rid;
			} );

			$state = is_callable( $cap['apply'] ) ? self::run_capability( $cap, $rid, $row, $user_id ) : 'done';
			if ( 'done' !== $state && 'failed' !== $state ) {
				self::tx( function () use ( $rid, $row, $key ) {
					self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
					self::unconsume( array( 'id' => $rid, 'code_id' => $row['id'], 'coupon_id' => $row['coupon_id'], 'channel' => $key ), 'released' );
				} );
				return array( false, $state . ' This benefit has not been used.' );
			}
			self::run( 'UPDATE wc_cc_redemptions SET reward_status = ? WHERE id = ?', array( $state, (int) $rid ) );
			self::notify( 'bzj_cc_redeemed', array( 'id' => $rid, 'channel' => $key, 'user_id' => (int) $user_id ), $row );
			return array( true, 'done' === $state ? $cap['label'] . ': redeemed.' : $cap['label'] . ': recorded, but delivery is delayed and will be reviewed.' );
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

	/** How many times a code has used one capability. */
	public static function times_used( $code, $key ) {
		$row = self::ready() ? self::find( $code, true ) : null;
		return $row ? self::count_uses( $row, sanitize_key( $key ) ) : 0;
	}

	/* =====================================================================
	 * 11. CONTENT GATES
	 * =================================================================== */

	private static function gates( $post_id ) {
		$ids = array_merge(
			(array) get_post_meta( $post_id, '_bzj_cc_gate', false ),
			(array) get_post_meta( $post_id, '_bzj_wc_cc_gate_parent', false ) // 1.0.0 gates stay locked until imported.
		);
		// Gating a LearnDash course also gates its lessons, topics and quizzes.
		if ( function_exists( 'learndash_get_course_id' ) && in_array( get_post_type( $post_id ), array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ), true ) ) {
			$course = (int) learndash_get_course_id( $post_id );
			if ( $course && $course !== (int) $post_id ) {
				$ids = array_merge( $ids, self::gates( $course ) );
			}
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	private static function gate_consumes( array $row ) {
		return '0' !== (string) self::gate_config( $row['coupon_id'] )['consume'];
	}

	private static function sign( $coupon_id, $expires, $code_id ) {
		return hash_hmac( 'sha256', $coupon_id . '|' . $expires . '|' . $code_id, wp_salt( 'auth' ) );
	}

	/** The card this logged-out browser unlocked with, or 0. */
	private static function cookie_code( $coupon_id ) {
		$name = 'bzj_cc_g' . (int) $coupon_id;
		if ( empty( $_COOKIE[ $name ] ) ) {
			return 0;
		}
		$p = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
		return 3 === count( $p ) && (int) $p[0] > time() && hash_equals( self::sign( (int) $coupon_id, (int) $p[0], (int) $p[1] ), $p[2] ) ? (int) $p[1] : 0;
	}

	/** Editing or previewing, as opposed to viewing the live page. */
	private static function editing( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		return ( is_admin() && ! wp_doing_ajax() ) || ( wp_doing_ajax() && false !== strpos( (string) wp_get_referer(), '/wp-admin/' ) )
			|| is_preview() || isset( $_GET['elementor-preview'] );
	}

	private static function locked( $post_id ) {
		$gates = self::gates( $post_id );
		if ( ! $gates || self::editing( $post_id ) ) {
			return false;
		}
		foreach ( $gates as $coupon_id ) {
			if ( self::can_view( $coupon_id, 'p:' . self::target_post( $post_id ), self::post_rule( $coupon_id, $post_id ) ) ) {
				return false;
			}
		}
		return true;
	}

	private static function gate_form( $coupon_id, $post_id ) {
		$inner = self::unlock_prompt( $coupon_id, self::post_rule( $coupon_id, $post_id ), self::gate_config( $coupon_id )['message'], array( 'post_id' => (int) $post_id ) );
		$post  = get_post( $post_id );
		return self::lock_box( $coupon_id, $inner, self::rules( $coupon_id )['blur'] && $post ? self::decoy( $post->post_content ) : '' );
	}

	public static function gate_content( $content ) {
		$post_id = get_the_ID();
		if ( $post_id && self::locked( $post_id ) ) {
			$gates = self::gates( $post_id );
			return self::gate_form( reset( $gates ), $post_id );
		}
		return is_feed() || doing_filter( 'get_the_excerpt' ) ? self::css_strip( $content ) : $content;
	}

	public static function gate_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );
		return $post && self::locked( $post->ID ) ? 'This content needs an access code.' : $excerpt;
	}

	/** The page behind this request, including directory pages that are not "singular". */
	private static function request_post_id() {
		if ( function_exists( 'bp_current_component' ) && bp_current_component() && function_exists( 'bp_core_get_directory_page_ids' ) ) {
			$pages     = (array) bp_core_get_directory_page_ids();
			$component = bp_is_user() ? 'members' : bp_current_component(); // Profiles belong to the members page.
			if ( ! empty( $pages[ $component ] ) ) {
				return (int) $pages[ $component ];
			}
		}
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return (int) wc_get_page_id( 'shop' );
		}
		if ( is_home() && ! is_front_page() ) {
			return (int) get_option( 'page_for_posts' );
		}
		return is_singular() ? (int) get_queried_object_id() : 0;
	}

	private static function full_page_gate( array $gates ) {
		foreach ( $gates as $coupon_id ) {
			if ( 'page' === self::gate_config( $coupon_id )['scope'] ) {
				return (int) $coupon_id;
			}
		}
		return 0;
	}

	/** Keeps gated pages out of caches and, for whole-page gates, answers before the theme loads. */
	public static function gate_request() {
		$post_id = self::request_post_id();
		$gates   = $post_id > 0 ? self::gates( $post_id ) : array();
		$post   = $post_id > 0 ? get_post( $post_id ) : null;
		$inline = $post && preg_match( '/\[bzj_(?:content|child_code)_gate/', $post->post_content );
		if ( ! $gates && ! $inline ) {
			return;
		}
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTCACHEDB' ) as $flag ) {
			if ( ! defined( $flag ) ) {
				define( $flag, true );
			}
		}
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		$coupon_id = self::full_page_gate( $gates );
		if ( ! $coupon_id || ! self::locked( $post_id ) ) {
			return;
		}
		self::gate_screen( $coupon_id, $post_id );
		exit;
	}

	/** A standalone screen: no theme, builder, widgets or meta tags that could repeat the content. */
	private static function gate_screen( $coupon_id, $post_id ) {
		status_header( 200 ); // Some servers replace 403 responses with their own error page.
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-BZJ-Gate: locked' );
		$title = get_the_title( $post_id );
		echo '<!doctype html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
			. '<title>' . esc_html( wp_strip_all_tags( $title ) . ' - ' . get_bloginfo( 'name' ) ) . '</title>'
			. '<style>:root{color-scheme:light dark}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font:16px/1.5 system-ui,sans-serif;background:Canvas;color:CanvasText}'
			. 'main{box-sizing:border-box;width:100%;max-width:40rem;padding:2rem 1.25rem;text-align:center}h1{font-size:1.3rem}input[type=text],button{box-sizing:border-box;width:100%;padding:.75rem;font:inherit;margin:.25rem 0;border:1px solid GrayText;border-radius:6px}'
			. 'button{cursor:pointer;background:#1d4ed8;color:#fff;border:0}.woocommerce-error{color:#dc2626}.woocommerce-message{color:#15803d}</style></head>'
			. '<body><main data-bzj-gate="' . (int) $post_id . '"><h1>' . esc_html( wp_strip_all_tags( $title ) ) . '</h1>'
			. self::gate_form( $coupon_id, $post_id )
			. ( current_user_can( 'edit_post', $post_id ) ? '<p><a href="' . esc_url( get_edit_post_link( $post_id, 'raw' ) ) . '">Edit this page</a> (viewing it needs access, as for everyone).</p>' : '' )
			. '<p><a href="' . esc_url( home_url( '/' ) ) . '">Back to ' . esc_html( get_bloginfo( 'name' ) ) . '</a></p></main></body></html>';
	}

	/** Requests a gated page with no cookies, as a logged-out visitor would, and reports the result. */
	private static function test_gate( $post_id ) {
		$gates = self::gates( $post_id );
		if ( ! $gates || 'publish' !== get_post_status( $post_id ) ) {
			return array( false, 'This item is not a published, gated page.' );
		}
		$res = wp_remote_get( get_permalink( $post_id ), array( 'timeout' => 20, 'redirection' => 3, 'cookies' => array() ) );
		if ( is_wp_error( $res ) ) {
			return array( false, 'Could not test: the server cannot request its own pages (' . $res->get_error_message() . '). Test in a private browser window.' );
		}
		$body = wp_remote_retrieve_body( $res );
		$full = (bool) self::full_page_gate( $gates );
		if ( $full ? false !== strpos( $body, 'data-bzj-gate="' . (int) $post_id . '"' ) : false !== strpos( $body, 'class="bzj-gate"' ) ) {
			return array( true, 'Locked: a logged-out visitor gets the code form.' );
		}
		return array( false, sprintf(
			'NOT LOCKED (HTTP %d): the logged-out request did not get the code form. Clear any page cache, CDN cache and PWA cache, then test again.',
			(int) wp_remote_retrieve_response_code( $res )
		) );
	}

	public static function handle_test_gate() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		check_admin_referer( 'bzj_cc_test_gate_' . $post_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		$result = self::test_gate( $post_id );
		set_transient( 'bzj_cc_admin_' . get_current_user_id(), array( get_the_title( $post_id ) . ': ' . $result[1], ! $result[0] ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	private static function gate_list() {
		// Queried directly: other plugins hide some pages (such as directory pages) from post queries.
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key IN ('_bzj_cc_gate','_bzj_wc_cc_gate_parent') AND p.post_status IN ('publish','private') ORDER BY p.post_title LIMIT 500" );
		echo '<h2 id="gates">Gated content</h2>';
		if ( ! defined( 'BZJ_CC_IP_HEADER' ) && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) && self::client_ip() !== $_SERVER['HTTP_CF_CONNECTING_IP'] ) {
			echo '<div class="notice notice-error inline"><p>Visitors arrive through Cloudflare, so guest IP binding is not working. Add <code>define( \'BZJ_CC_IP_HEADER\', \'HTTP_CF_CONNECTING_IP\' );</code> to wp-config.php.</p></div>';
		}
		if ( ! $ids ) {
			echo '<p>No content is gated yet. Choose pages on a coupon\'s "Content access" tab and save the coupon.</p>';
			return;
		}
		$rows = array();
		foreach ( $ids as $id ) {
			$gates  = self::gates( $id );
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_test_gate&post_id=' . (int) $id ), 'bzj_cc_test_gate_' . (int) $id );
			$rows[] = array(
				self::link( get_permalink( $id ), get_the_title( $id ) ),
				implode( ', ', array_map( function ( $c ) {
					return self::link( admin_url( 'post.php?action=edit&post=' . (int) $c ), '#' . (int) $c );
				}, $gates ) ),
				self::full_page_gate( $gates ) ? 'Whole page' : 'Main text area',
				self::link( $url, 'Test as logged-out visitor' ),
			);
		}
		self::table( array( 'Content', 'Coupon', 'Lock', 'Check' ), $rows );
	}

	/** Inline gate: [bzj_content_gate coupon="123"]secret[/bzj_content_gate] */
	public static function gate_shortcode( $atts, $content = '' ) {
		$coupon_id = isset( $atts['coupon'] ) ? absint( $atts['coupon'] ) : ( isset( $atts['coupon_id'] ) ? absint( $atts['coupon_id'] ) : 0 );
		$post_id   = (int) get_the_ID();
		if ( $coupon_id && ( self::editing( $post_id ) || self::can_view( $coupon_id, 'p:' . self::target_post( $post_id ), self::post_rule( $coupon_id, $post_id ) ) ) ) {
			return do_shortcode( $content );
		}
		if ( ! $coupon_id || ! $post_id ) {
			return '';
		}
		return self::gate_form( $coupon_id, $post_id );
	}

	public static function rest_init() {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( 'rest_prepare_' . $type, array( __CLASS__, 'gate_rest' ), 999, 3 );
		}
		register_rest_route( 'bzj-iapd/v1', '/verify/(?P<code>[A-Za-z0-9\-_.~]{4,100})', array(
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'rest_verify' ),
		) );
	}

	public static function gate_rest( $response, $post, $request = null ) {
		$edit = $request && 'edit' === $request['context'] && current_user_can( 'edit_post', $post->ID );
		if ( ! $edit && self::locked( $post->ID ) ) {
			$data = $response->get_data();
			foreach ( array( 'content', 'excerpt' ) as $field ) {
				if ( isset( $data[ $field ] ) ) {
					$data[ $field ] = array( 'rendered' => '', 'protected' => true );
				}
			}
			$response->set_data( $data );
		} elseif ( ! $edit && isset( $response->get_data()['content']['rendered'] ) ) {
			$data = $response->get_data();
			$data['content']['rendered'] = self::css_strip( $data['content']['rendered'] );
			if ( isset( $data['excerpt']['rendered'] ) ) {
				$data['excerpt']['rendered'] = self::css_strip( $data['excerpt']['rendered'] );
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
		} elseif ( self::is_expired( $row['coupon_id'], $row['expires_at'] ) ) {
			$status = 'expired';
		} elseif ( self::exhausted( $row ) ) {
			$status = 'used';
		} else {
			$parent = self::parent_coupon( $row['coupon_id'] );
			$gone   = ! $parent->get_id() || 'publish' !== get_post_status( $parent->get_id() );
			$old    = ! $gone && $parent->get_date_expires() && $parent->get_date_expires()->getTimestamp() < time();
			$status = $gone ? 'disabled' : ( $old ? 'expired' : 'valid' );
		}
		return new WP_REST_Response( array( 'status' => $status ), 200 );
	}

	/** True when no capability of the code has a use left. */
	private static function exhausted( array $row ) {
		$limits = array();
		if ( (int) $row['discount'] ) {
			$limits['discount'] = (int) $row['max_uses'];
		}
		if ( self::gated_pages( $row['coupon_id'] ) ) {
			$limits['gate'] = self::gate_consumes( $row ) ? (int) $row['max_uses'] : 0;
		}
		foreach ( self::addon_capabilities( $row, 0 ) as $key => $cap ) {
			$limits[ $key ] = (int) $cap['max_uses'];
		}
		foreach ( $limits as $key => $max ) {
			if ( ! $max || self::count_uses( $row, $key ) < $max ) {
				return false;
			}
		}
		return (bool) $limits;
	}

	public static function handle_unlock() {
		check_admin_referer( 'bzj_cc_unlock', '_bzj_nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$css     = isset( $_POST['css'] ) ? sanitize_key( $_POST['css'] ) : '';
		$back    = $post_id && get_permalink( $post_id ) ? get_permalink( $post_id ) : home_url( '/' );
		if ( $css && ! empty( $_POST['back'] ) ) {
			$back = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['back'] ) ), $back );
		}
		if ( ! self::rate_ok( 'unlock' ) ) {
			self::flash_redirect( $back, 'Too many attempts. Please wait ten minutes.', false );
		}
		$result = self::unlock( self::posted_code(), $post_id, $css, isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0 );
		if ( ! $result[0] && ! empty( $_POST['go'] ) && wp_get_referer() ) {
			$back = wp_get_referer(); // Failed from the hub: stay there.
		}
		self::flash_redirect( $back, $result[1], $result[0] );
	}

	/** Opens one post ($post_id) or one CSS section ($css of coupon $css_coupon). */
	private static function unlock( $code, $post_id, $css = '', $css_coupon = 0 ) {
		try {
			$row = self::ready() ? self::find( $code, true ) : null;
			if ( ! $row ) {
				return array( false, self::ready() ? 'Invalid code.' : 'Access codes are temporarily unavailable.' );
			}
			$coupon_id = (int) $row['coupon_id'];
			$wrong     = array( false, 'This code does not open this content.' );
			if ( $css ) {
				$found = array_filter( self::rules( $coupon_id )['css'], function ( $c ) use ( $css ) {
					return $c['id'] === $css;
				} );
				if ( $coupon_id !== (int) $css_coupon || ! $found ) {
					return $wrong;
				}
				$rule   = reset( $found );
				$target = 'c:' . $css;
			} else {
				$post   = get_post( $post_id );
				$inline = $post
					&& preg_match( '/\[bzj_(?:content|child_code)_gate[^\]]*coupon(?:_id)?=["\']?' . $coupon_id . '(?!\d)/', $post->post_content );
				if ( ! $inline && ! in_array( $coupon_id, self::gates( $post_id ), true ) ) {
					return $wrong;
				}
				$rule   = self::post_rule( $coupon_id, $post_id );
				$target = 'p:' . self::target_post( $post_id );
			}
			if ( $rule['tier'] ) {
				return array( false, 'This content needs a tier. Use "Redeem for tier".' );
			}

			$user_id = get_current_user_id();
			$ctx     = array(
				'channel' => 'gate', 'consume' => self::gate_consumes( $row ), 'user_id' => $user_id,
				'email'   => $user_id ? wp_get_current_user()->user_email : '', 'own' => array(), 'codes' => array(),
			);
			if ( ! $user_id && '' === self::client_ip() ) {
				return array( false, 'Your network address could not be read. Please log in and try again.' );
			}
			$days = self::access_days( $coupon_id );
			$rid  = self::tx( function () use ( $row, $ctx, $days, $target ) {
				// Same lock order as claim(), so a double submit cannot spend two uses.
				self::row( 'SELECT coupon_id FROM wc_cc_campaigns WHERE coupon_id = ? FOR UPDATE', array( (int) $row['coupon_id'] ) );
				self::row( 'SELECT id FROM wc_cc_codes WHERE id = ? FOR UPDATE', array( (int) $row['id'] ) );
				// The same account, or the same IP when logged out, is not charged again.
				$again = self::prior_unlock( $row['id'], $days );
				if ( $again ) {
					$ctx['consume'] = false;
				}
				$rid = self::claim( $row, $ctx );
				if ( ! $rid && ! $again ) {
					$rid = self::record( $row, $ctx, null ); // "No limit" gates still bind each visitor.
				}
				if ( $rid ) {
					self::consume( $rid );
				}
				self::run( 'INSERT IGNORE INTO wc_cc_unlocks (redemption_id, target, created_at) VALUES (?,?,?)', array( $rid ? $rid : $again, $target, self::now() ) );
				return $rid;
			} );
			if ( $rid ) {
				self::notify( 'bzj_cc_redeemed', array( 'id' => $rid, 'channel' => 'gate', 'user_id' => $user_id ), $row );
			}

			// Logged-in access follows the account, so no cookie: it must not survive logout or pass to another user.
			$expires = time() + DAY_IN_SECONDS * $days;
			setcookie( 'bzj_cc_g' . $coupon_id, $user_id ? '' : $expires . '.' . (int) $row['id'] . '.' . self::sign( $coupon_id, $expires, (int) $row['id'] ), array(
				'expires'  => $user_id ? time() - DAY_IN_SECONDS : $expires,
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

	private static function export_url( $coupon_id, $batch_id, $scope, $profile = 'print', $format = 'csv' ) {
		$args = array( 'action' => 'bzj_cc_export', 'coupon_id' => (int) $coupon_id, 'batch_id' => (int) $batch_id, 'scope' => $scope, 'profile' => $profile, 'format' => $format );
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
		$txt       = isset( $_GET['format'] ) && 'txt' === $_GET['format'];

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
				$where   .= " AND status = 'active' AND use_count = 0 AND (expires_at IS NULL OR expires_at > ?)";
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
			header( 'Content-Type: ' . ( $txt ? 'text/plain' : 'text/csv' ) . '; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'codes-' . $campaign['parent_code'] . '-' . $scope . '-' . gmdate( 'Ymd-His' ) . ( $txt ? '.txt' : '.csv' ) ) . '"' );

			$out = fopen( 'php://output', 'w' );
			$put = function ( array $fields ) use ( $out, $txt ) {
				if ( $txt ) {
					$fields = str_replace( array( "\t", "\r", "\n" ), ' ', array_map( 'strval', $fields ) );
					fwrite( $out, implode( "\t", $fields ) . "\r\n" );
					return;
				}
				fputcsv( $out, $fields, ',', '"', '' );
			};
			if ( $full ) {
				fwrite( $out, "\xEF\xBB\xBF" ); // BOM for Excel; omitted from print files for design tools.
				$put( array( 'serial', 'code', 'batch', 'status', 'uses', 'max_uses', 'batch_expiry_utc', 'exported_utc', 'last_used_utc', 'created_utc', 'attributes' ) );
			} else {
				$put( array( 'serial', 'code', 'campaign', 'expiry', 'qr' ) );
			}

			$last = 0;
			do {
				$list = self::rows(
					"SELECT * FROM wc_cc_codes WHERE $where AND id > ? ORDER BY id LIMIT 2000",
					array_merge( $params, array( $last ) )
				);
				$ids = array();
				foreach ( $list as $c ) {
					$last   = (int) $c['id'];
					$ids[]  = $last;
					$serial = str_pad( $c['serial'], 6, '0', STR_PAD_LEFT );
					if ( $full ) {
						$put( array( $serial, $c['code'], $c['batch_id'], $c['status'], $c['use_count'], $c['max_uses'], $c['expires_at'], $c['exported_at'], $c['last_used_at'], $c['created_at'], self::csv_safe( $c['attributes'] ) ) );
					} else {
						$put( array(
							$serial,
							$c['code'],
							self::csv_safe( $campaign['name'] ? $campaign['name'] : $campaign['parent_code'] ),
							self::expiry_ts( $coupon_id ? $coupon_id : $c['coupon_id'], $c['expires_at'] ) ? wp_date( 'Y-m-d', self::expiry_ts( $coupon_id ? $coupon_id : $c['coupon_id'], $c['expires_at'] ) ) : $expiry,
							$campaign['qr_url'] ? add_query_arg( 'bzj_code', rawurlencode( $c['code'] ), $campaign['qr_url'] ) : $c['code'],
						) );
					}
				}
				if ( ! $full && $ids ) {
					self::run(
						'UPDATE wc_cc_codes SET exported_at = ? WHERE exported_at IS NULL AND id IN (' . implode( ',', $ids ) . ')',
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

	/** Lists the page under the Buzzjuice menu, creating that menu only if nothing else has. */
	public static function admin_menu() {
		global $menu, $admin_page_hooks;
		$parent = isset( $admin_page_hooks['buzzjuice'] ) ? 'buzzjuice' : '';
		foreach ( $parent ? array() : (array) $menu as $item ) {
			// A Buzzjuice menu registered under a different slug.
			if ( isset( $item[0], $item[2] ) && 0 === stripos( str_replace( ' ', '', wp_strip_all_tags( $item[0] ) ), 'buzzjuice' ) ) {
				$parent = $item[2];
				break;
			}
		}
		$parent = (string) apply_filters( 'bzj_cc_menu_parent', $parent );
		if ( '' === $parent ) {
			$parent = 'buzzjuice';
			add_menu_page( 'Buzzjuice', 'Buzzjuice', 'manage_woocommerce', $parent, array( __CLASS__, 'dashboard' ), 'dashicons-tickets-alt', 58 );
		}
		add_submenu_page( $parent, 'Coupon child codes', 'Child codes', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'dashboard' ) );
	}

	public static function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) || self::installed() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>Coupon child codes: database tables are not installed or need upgrading. <a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">Set up</a></p></div>';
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
			        COALESCE(SUM(status = 'active' AND use_count > 0), 0) AS used,
			        COALESCE(SUM(status = 'active' AND use_count = 0 AND (expires_at IS NULL OR expires_at > ?)), 0) AS available
			 FROM wc_cc_codes WHERE coupon_id = ?",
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
					'UPDATE wc_cc_codes SET status = ? WHERE code_key IN (' . implode( ',', array_fill( 0, count( $chunk ), '?' ) ) . ')',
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
			$n = self::run( "UPDATE wc_cc_codes SET status = 'disabled' WHERE batch_id = ? AND use_count = 0", array( $batch ) );
			// Stop an unfinished batch from generating more.
			self::run( 'UPDATE wc_cc_batches SET requested = generated WHERE id = ?', array( $batch ) );
			self::audit( 'batch_disabled', 0, 'Batch ' . $batch );
			self::back( sprintf( '%d unused code(s) disabled in batch %d.', $n, $batch ) );
		} catch ( Throwable $e ) {
			self::back( $e->getMessage(), true );
		}
	}

	public static function handle_retry_reward() {
		self::guard( 'bzj_cc_retry_reward' );
		try {
			$r = self::row(
				"SELECT r.id, r.user_id, r.channel, c.code FROM wc_cc_redemptions r
				 INNER JOIN wc_cc_codes c ON c.id = r.code_id WHERE r.id = ? AND r.status = 'redeemed' AND r.reward_status = 'failed'",
				array( isset( $_GET['rid'] ) ? absint( $_GET['rid'] ) : 0 )
			);
			$row  = $r ? self::find( $r['code'], true ) : null;
			$caps = $row ? self::addon_capabilities( $row, (int) $r['user_id'] ) : array();
			if ( ! $r || empty( $caps[ $r['channel'] ]['apply'] ) ) {
				self::back( 'Nothing to retry. Is the add-on active?', true );
			}
			$ok = 'done' === self::run_capability( $caps[ $r['channel'] ], (int) $r['id'], $row, (int) $r['user_id'] );
			if ( $ok ) {
				self::run( "UPDATE wc_cc_redemptions SET reward_status = 'done' WHERE id = ?", array( (int) $r['id'] ) );
			}
			self::back( $ok ? 'Benefit delivered.' : 'Delivery is still failing; see the PHP error log.', ! $ok );
		} catch ( Throwable $e ) {
			self::back( $e->getMessage(), true );
		}
	}

	/** One page of codes, filtered by coupon and by the start of the code. */
	private static function code_page( $coupon_id, $search, $paged, $per ) {
		$per    = in_array( (int) $per, array( 25, 50, 100, 250 ), true ) ? (int) $per : 50;
		$where  = array( '1=1' );
		$params = array();
		if ( $coupon_id ) {
			$where[]  = 'coupon_id = ?';
			$params[] = (int) $coupon_id;
		}
		if ( '' !== $search ) {
			$where[]  = 'code_key LIKE ?';
			$params[] = addcslashes( self::key( $search ), '%_\\' ) . '%';
		}
		$where  = implode( ' AND ', $where );
		$total  = (int) self::val( "SELECT COUNT(*) FROM wc_cc_codes WHERE $where", $params );
		$pages  = max( 1, (int) ceil( $total / $per ) );
		$paged  = min( max( 1, (int) $paged ), $pages );
		$params[] = ( $paged - 1 ) * $per;
		$params[] = $per;
		$list   = self::rows( "SELECT * FROM wc_cc_codes WHERE $where ORDER BY id DESC LIMIT ?, ?", $params );
		$used   = array();
		if ( $list ) {
			$ids = implode( ',', array_map( 'intval', array_column( $list, 'id' ) ) );
			foreach ( self::rows( "SELECT code_id, channel, COUNT(*) AS n FROM wc_cc_redemptions WHERE status = 'redeemed' AND code_id IN ($ids) GROUP BY code_id, channel" ) as $u ) {
				$used[ (int) $u['code_id'] ][] = $u['channel'] . ' × ' . (int) $u['n'];
			}
		}
		foreach ( $list as &$c ) {
			$c['used'] = isset( $used[ (int) $c['id'] ] ) ? implode( ', ', $used[ (int) $c['id'] ] ) : 'None';
		}
		unset( $c );
		return compact( 'list', 'total', 'pages', 'paged', 'per' );
	}

	/** The code list inside the coupon editor. */
	public static function ajax_codes() {
		check_ajax_referer( 'bzj_cc_codes', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::ready() ) {
			wp_send_json_error( 'Not available.' );
		}
		try {
			$coupon_id = isset( $_POST['coupon_id'] ) ? absint( $_POST['coupon_id'] ) : 0;
			if ( ! $coupon_id ) {
				wp_send_json_error( 'Save the coupon first.' );
			}
			$page = self::code_page(
				$coupon_id,
				isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
				isset( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 1,
				isset( $_POST['per'] ) ? absint( $_POST['per'] ) : 25
			);
			$rows = array();
			foreach ( $page['list'] as $c ) {
				$rows[] = array( (int) $c['serial'], $c['code'], $c['status'], $c['used'], (int) $c['max_uses'] ? (int) $c['max_uses'] : '∞', (int) $c['batch_id'] );
			}
			wp_send_json_success( array( 'rows' => $rows, 'total' => $page['total'], 'pages' => $page['pages'], 'paged' => $page['paged'] ) );
		} catch ( Throwable $e ) {
			self::log( $e->getMessage() );
			wp_send_json_error( 'The codes could not be loaded.' );
		}
	}

	/** First, previous, nearby page numbers, next, last, plus "go to page". */
	private static function pager( $base, $paged, $pages, $total, $per, $coupon_id, $search ) {
		$html = '<p class="bzj-cc-pager">' . sprintf( '%s code(s). Page %d of %d. ', esc_html( number_format_i18n( $total ) ), $paged, $pages );
		$show = array_unique( array_merge( array( 1, $pages ), range( max( 1, $paged - 2 ), min( $pages, $paged + 2 ) ) ) );
		sort( $show );
		if ( $paged > 1 ) {
			$html .= self::link( $base . '&paged=' . ( $paged - 1 ), '‹ Previous' ) . ' ';
		}
		$last = 0;
		foreach ( $show as $n ) {
			$html .= ( $n > $last + 1 ? '… ' : '' )
				. ( $n === $paged ? '<strong>' . $n . '</strong>' : self::link( $base . '&paged=' . $n, (string) $n ) ) . ' ';
			$last = $n;
		}
		if ( $paged < $pages ) {
			$html .= self::link( $base . '&paged=' . ( $paged + 1 ), 'Next ›' );
		}
		$html .= '</p><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">'
			. '<input type="hidden" name="coupon_id" value="' . esc_attr( $coupon_id ? $coupon_id : '' ) . '">'
			. '<input type="hidden" name="s" value="' . esc_attr( $search ) . '">'
			. '<input type="hidden" name="per" value="' . (int) $per . '">'
			. '<label>Go to page <input type="number" name="paged" min="1" max="' . (int) $pages . '" value="' . (int) $paged . '" style="width:90px"></label> '
			. '<button class="button">Go</button></form>';
		return $html;
	}

	/** Every use of one code: what, who, from which IP and when. */
	private static function history( $code_id ) {
		$code = self::row( 'SELECT code FROM wc_cc_codes WHERE id = ?', array( (int) $code_id ) );
		if ( ! $code ) {
			return;
		}
		echo '<h2>History of <code>' . esc_html( $code['code'] ) . '</code></h2>';
		$rows = array();
		foreach ( self::rows( 'SELECT * FROM wc_cc_redemptions WHERE code_id = ? ORDER BY id DESC LIMIT 200', array( (int) $code_id ) ) as $r ) {
			$rows[] = array(
				esc_html( $r['updated_at'] ), esc_html( $r['channel'] ), esc_html( $r['status'] ),
				$r['user_id'] ? self::link( admin_url( 'user-edit.php?user_id=' . (int) $r['user_id'] ), ( $r['user_login'] ? $r['user_login'] : 'User' ) . ' #' . (int) $r['user_id'] ) : 'Guest',
				esc_html( $r['ip'] ), $r['order_id'] ? (int) $r['order_id'] : '',
			);
		}
		self::table( array( 'When (UTC)', 'Benefit', 'Status', 'User', 'IP address', 'Order' ), $rows );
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
		if ( ! self::installed() ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_install' ), 'bzj_cc_install' );
			echo '<p>Create the tables in the IAPD database (existing tables are left untouched).</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Install / upgrade database tables</a></p></div>';
			return;
		}

		if ( self::legacy_pending() ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_import' ), 'bzj_cc_import' );
			echo '<div class="notice notice-warning inline"><p>Data from version 1.0.0 was found. Its codes are refused until you import it. Back up koware_iapd first.</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">Import 1.0.0 data</a></p></div>';
		}

		try {
			self::gate_list();
			self::dashboard_body();
			$cid   = isset( $_GET['coupon_id'] ) ? absint( $_GET['coupon_id'] ) : 0;
			$cpage = isset( $_GET['cpage'] ) ? max( 1, absint( $_GET['cpage'] ) ) : 1;
			echo '<h2 id="contributors">Contributors and tiers</h2>';
			$cpages = self::contributor_table( $cid, $cpage, 50 );
			if ( $cpages > 1 ) {
				echo '<p>' . paginate_links( array( 'base' => admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . $cid . '&cpage=%#%#contributors' ), 'format' => '', 'current' => $cpage, 'total' => $cpages ) ) . '</p>';
			}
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
		foreach ( self::rows( 'SELECT * FROM wc_cc_campaigns ORDER BY updated_at DESC LIMIT 200' ) as $c ) {
			$id     = (int) $c['coupon_id'];
			$s      = self::stats( $id );
			$rows[] = array(
				self::link( admin_url( 'post.php?action=edit&post=' . $id ), $c['parent_code'] ),
				esc_html( $c['name'] ),
				( $c['discount'] ? 'Yes' : 'No' ) . ( $c['enabled'] ? '' : ' (campaign off)' ),
				$s['total'], $s['available'], (int) $c['redeemed_count'], $s['disabled'],
				self::link( admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . $id ), 'Codes' ) . ' | '
					. self::link( self::export_url( $id, 0, 'new' ), 'Export new' ),
			);
		}
		self::table( array( 'Coupon', 'Campaign', 'Discount', 'Codes', 'Unused', 'Discount uses', 'Disabled', '' ), $rows );

		if ( $coupon_id ) {
			echo '<h2>Batches</h2>';
			$rows = array();
			foreach ( self::rows( 'SELECT * FROM wc_cc_batches WHERE coupon_id = ? ORDER BY id DESC LIMIT 100', array( $coupon_id ) ) as $b ) {
				$off    = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_batch_disable&batch_id=' . (int) $b['id'] ), 'bzj_cc_batch_disable' );
				$rows[] = array(
					(int) $b['id'], (int) $b['generated'] . ' / ' . (int) $b['requested'], esc_html( $b['distributor'] ),
					esc_html( $b['notes'] ), esc_html( $b['created_at'] ),
					self::link( self::export_url( $coupon_id, (int) $b['id'], 'available' ), 'Export' ) . ' | ' . self::link( $off, 'Disable unused' ),
				);
			}
			self::table( array( 'Batch', 'Codes', 'Distributor', 'Notes', 'Created (UTC)', '' ), $rows );
		}

		if ( ! empty( $_GET['history'] ) ) {
			self::history( absint( $_GET['history'] ) );
		}

		$page = self::code_page( $coupon_id, $search, $paged, isset( $_GET['per'] ) ? absint( $_GET['per'] ) : 50 );
		echo '<h2>Codes</h2><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<input type="number" name="coupon_id" placeholder="Coupon ID" value="' . esc_attr( $coupon_id ? $coupon_id : '' ) . '"> ';
		echo '<input type="search" name="s" placeholder="Code starts with" value="' . esc_attr( $search ) . '"> <select name="per">';
		foreach ( array( 25, 50, 100, 250 ) as $n ) {
			echo '<option value="' . $n . '"' . selected( $page['per'], $n, false ) . '>' . $n . ' per page</option>';
		}
		echo '</select> <button class="button">Filter</button></form><br>';

		$base = admin_url( 'admin.php?page=' . self::SLUG . '&coupon_id=' . $coupon_id . '&s=' . rawurlencode( $search ) . '&per=' . $page['per'] );
		$rows = array();
		foreach ( $page['list'] as $c ) {
			$rows[] = array(
				(int) $c['serial'],
				'<code>' . esc_html( $c['code'] ) . '</code>',
				(int) $c['coupon_id'],
				(int) $c['batch_id'],
				esc_html( $c['status'] ),
				esc_html( $c['used'] ),
				(int) $c['max_uses'] ? (int) $c['max_uses'] : '&infin;',
				esc_html( (string) $c['last_used_at'] ),
				self::link( $base . '&paged=' . $page['paged'] . '&history=' . (int) $c['id'], 'History' ),
			);
		}
		self::table( array( 'Serial', 'Code', 'Coupon ID', 'Batch', 'Status', 'Used', 'Allowance each', 'Last used (UTC)', '' ), $rows );
		echo self::pager( $base, $page['paged'], $page['pages'], $page['total'], $page['per'], $coupon_id, $search ); // Escaped inside.

		echo '<h2>Disable or re-enable codes</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="bzj_cc_bulk">';
		wp_nonce_field( 'bzj_cc_bulk' );
		echo '<textarea name="codes" rows="4" cols="60" required placeholder="One code per line"></textarea><p>';
		echo '<button class="button" name="status" value="disabled">Disable</button> ';
		echo '<button class="button" name="status" value="active">Enable</button></p></form>';

		$rows = array();
		foreach ( self::rows(
			"SELECT r.id, r.user_id, r.channel, c.code FROM wc_cc_redemptions r INNER JOIN wc_cc_codes c ON c.id = r.code_id
			 WHERE r.status = 'redeemed' AND r.reward_status = 'failed' ORDER BY r.id DESC LIMIT 50"
		) as $p ) {
			$url    = wp_nonce_url( admin_url( 'admin-post.php?action=bzj_cc_retry_reward&rid=' . (int) $p['id'] ), 'bzj_cc_retry_reward' );
			$rows[] = array( esc_html( $p['code'] ), (int) $p['user_id'], esc_html( $p['channel'] ), self::link( $url, 'Retry' ) );
		}
		if ( $rows ) {
			echo '<h2>Benefits needing attention</h2>';
			self::table( array( 'Code', 'User', 'Benefit', '' ), $rows );
		}

		echo '<h2>Add-ons</h2>';
		$rows   = array();
		$addons = self::addons();
		foreach ( array_unique( array_merge( self::addon_files(), array_keys( $addons ) ) ) as $slug ) {
			$state  = isset( $addons[ $slug ] ) ? self::addon_state( $addons[ $slug ] ) : 'File found, but it did not register.';
			$rows[] = array( esc_html( $slug ), true === $state ? 'Active' : esc_html( $state ) );
		}
		self::table( array( 'Add-on', 'Status' ), $rows );

		echo '<h2>Recent activity</h2>';
		$rows = array();
		foreach ( self::rows( 'SELECT * FROM wc_cc_audit ORDER BY id DESC LIMIT 25' ) as $a ) {
			$rows[] = array(
				esc_html( $a['created_at'] ), esc_html( $a['action'] ), (int) $a['coupon_id'], (int) $a['user_id'],
				esc_html( wp_html_excerpt( $a['details'], 120, '…' ) ),
			);
		}
		self::table( array( 'When (UTC)', 'Action', 'Coupon ID', 'User', 'Details' ), $rows );
	}
}

BZJ_WC_CC::init();