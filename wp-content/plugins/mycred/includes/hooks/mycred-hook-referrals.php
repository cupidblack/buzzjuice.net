<?php
if ( ! defined( 'myCRED_VERSION' ) ) exit;

/**
 * Hook for affiliations
 * @since 1.4
 * @version 1.3.1
 */
if ( ! class_exists( 'myCRED_Hook_Affiliate' ) ) :
	class myCRED_Hook_Affiliate extends myCRED_Hook {

		public $ref_key  = '';
		public $limit_by = array();

		/**
		 * Construct
		 */
		function __construct( $hook_prefs, $type = MYCRED_DEFAULT_TYPE_KEY ) {

            $hook_defaults = array(
                'id'       => 'affiliate',
                'defaults' => array(
                    'visit'    => array(
                        'creds'    => 1,
                        'log'      => '%plural% for referring a visitor',
                        'limit'    => 1,
                        'limit_by' => 'total'
                    ),
                    'signup'    => array(
                        'creds'     => 10,
                        'log'       => '%plural% for referring a new member',
                        'limit'     => 1,
                        'limit_by'  => 'total',
                        'condition' => 'none'
                    ),
                    'counting' => array(
                        'mode'     => 'signup'
                    ),
                    'setup' => array(
                        'links'    => 'username',
                        'IP'       => 1
                    ),
                    'advanced' => array(
                        'tiered'   => array(
                            'enabled' => 0,
                            'log'     => '%plural% for reaching a referral milestone',
                            'since'   => 0,
                            'signup'  => array()
                        )
                    ),
                    'buddypress' => array(
                        'profile'  => 0,
                        'invite'   => 0,
                        'priority' => 10,
                        'title'    => __( 'Affiliate Program', 'mycred' ),
                        'desc'     => ''
                    )
                )
            );

            $hook_defaults = apply_filters( 'mycred_hook_referrals', $hook_defaults );

            parent::__construct( $hook_defaults , $hook_prefs, $type );

			// Let others play with the limit by
			$this->limit_by = apply_filters( 'mycred_affiliate_limit_by', array(
				'total' => __( 'Total', 'mycred' ),
				'daily' => __( 'Per Day', 'mycred' )
			), $this );

			// Let others play with the ref key
			$this->ref_key = apply_filters( 'mycred_affiliate_key', 'mref', $this );

			add_filter( 'mycred_parse_log_entry_signup_referral', array( $this, 'parse_log_entry' ), 10, 2 );
			add_action( 'wp_footer', 'copy_ref_link' );

			if ( function_exists( 'bp_get_members_invitations_allowed' ) && bp_get_members_invitations_allowed() && $this->prefs['buddypress']['invite'] )
				add_filter( 'bp_email_set_tokens', array( $this, 'set_mycred_referral_code' ), 10, 3 );

		}

		/**
		 * Run
		 * @since 1.4
		 * @version 1.2.1
		 */
		public function run() {

			if ( class_exists('UR_User_Approval') ) {
			  add_action( 'ur_user_status_updated', array( $this, 'grant_referral_points_on_user_approval' ), 10, 3 );
	        }

			// Insert into BuddyPress profile
			if ( function_exists( 'bp_is_active' ) && bp_is_active( 'xprofile' ) && $this->prefs['buddypress']['profile'] )
				add_action( 'bp_after_profile_loop_content', array( $this, 'buddypress_profile' ), $this->prefs['buddypress']['priority'] );

			// Hook into user activation
			if ( class_exists('pw_new_user_approve') )
				add_action( 'new_user_approve_user_approved', array( $this, 'verified_signup' ) );

			// Hook into user activation
			if ( function_exists( 'buddypress' ) )
				add_action( 'mycred_bp_user_activated', array( $this, 'verified_signup' ) );

			// Hook into user activation
			if ( class_exists('ARMember') )
				add_action( 'arm_after_add_new_user', array( $this, 'verified_signup' ), 10, 2 );

			// Register Shortcodes
			add_filter( 'mycred_affiliate_link_' . $this->mycred_type, array( $this, 'shortcode_affiliate_link' ), 10, 2 );
			add_filter( 'mycred_affiliate_id_' . $this->mycred_type,   array( $this, 'shortcode_affiliate_id' ), 10, 2 );

			add_filter( 'mycred_referral_keys', array( $this, 'add_key' ) );
			add_filter( 'mycred_parse_log_entry_referral_milestone', array( $this, 'parse_log_entry' ), 10, 2 );

			add_action( 'mycred_referred_signup', array( $this, 'site_signup' ) );

			if ( $this->is_woocommerce_active() ) {
				add_action( 'woocommerce_order_status_changed', array( $this, 'on_referral_order_status' ), 20, 4 );
			}

			// Logged in users do not get visit points
			if ( is_user_logged_in() && apply_filters( 'mycred_affiliate_allow_members', false ) === false ) {
				return;
			}

			if ( $this->prefs['visit']['creds'] != 0 ) {
				add_action( 'mycred_referred_visit', array( $this, 'site_visits' ) );
			}

		}

		public function grant_referral_points_on_user_approval($status, $user_id, $alert_user) {

			$form_id = ur_get_form_id_by_userid( $user_id );

			$user_manager = new UR_Admin_User_Manager( $user_id );

			$user_status = $user_manager->get_user_status();

		    // Check if there is a referral
			$referred_by    = mycred_get_user_meta( $user_id, 'referred_by_', $this->mycred_type, true );
			$referred_by_IP = mycred_get_user_meta( $user_id, 'referred_by_IP_', $this->mycred_type, true );
			$referred_type  = mycred_get_user_meta( $user_id, 'referred_by_type_', $this->mycred_type, true );

			if ( $referred_by == '' || $referred_by_IP == '' || $this->mycred_type != $referred_type ) return;

			$this->handle_new_referral( $user_id, (int) $referred_by, $referred_by_IP );

			do_action( 'mycred_signup_referral', $referred_by, $referred_by_IP, $user_id, $this );

			mycred_delete_user_meta( $user_id, 'referred_by_', $this->mycred_type );
			mycred_delete_user_meta( $user_id, 'referred_by_IP_', $this->mycred_type );
			mycred_delete_user_meta( $user_id, 'referred_by_type_', $this->mycred_type );

		}

		/**
		 * Parse Log Entry
		 * Add support for user related template tags in signup referrals.
		 * @since 1.4
		 * @version 1.0
		 */
		public function parse_log_entry( $content, $entry ) {

			$user_id = absint( $entry->ref_id );
			return $this->core->template_tags_user( $content, $user_id );

		}

		/**
		 * Add Referral Key
		 * @since 1.5.3
		 * @version 1.0
		 */
		public function add_key( $keys ) {

			if ( ! isset( $_GET[ $this->ref_key ] ) || isset( $_COOKIE[ 'mycred_ref' . $this->mycred_type ] ) ) return $keys;

			if ( ! in_array( $this->ref_key, $keys ) )
				$keys[] = $this->ref_key;

			return $keys;

		}

		/**
		 * Shortcode: Affiliate Link
		 * Appends the current users affiliate link to either a given
		 * URL or if not set, the current URL. If user is not logged in,
		 * the set URL is returned. If this is not set, the shortcode
		 * will return an empty string.
		 * @since 1.4
		 * @version 1.1
		 */
		public function shortcode_affiliate_link( $content, $atts ) {

			extract( shortcode_atts( array(
				'url'     => 0,
				'user_id' => '',
				'post_id' => ''
			), $atts ) );

			if ( ! is_user_logged_in() && $user_id == '' )
				return $url;

			if ( $user_id == '' )
				$user_id = get_current_user_id();

			if ( $post_id != '' )
				$url = mycred_get_permalink( $post_id );

			return $this->get_ref_link( $user_id, $url );

		}

		/**
		 * Shortcode: Affiliate ID
		 * Returns the current users affiliate ID. Returns an empty
		 * string if the user is not logged in.
		 * @since 1.4
		 * @since 2.4.5 added @filter `mycred_affiliate_user_id`
		 * @version 1.1
		 */
		public function shortcode_affiliate_id( $content, $atts ) {

			extract( shortcode_atts( array(
				'user_id' => ''
			), $atts ) );

			if ( ! is_user_logged_in() && $user_id == '' )
				$ref_id = '';

			else {

				if ( $user_id == '' )
					$user_id = get_current_user_id();

				$ref_id = $this->get_ref_id( $user_id );

			}

			$ref_id = apply_filters( 'mycred_affiliate_user_id', $user_id );
			
			return apply_filters( 'mycred_affiliate_id', $ref_id, $atts, $this );

		}

		/**
		 * BuddyPress Profile
		 * @since 1.4
		 * @version 1.1
		 */
		public function buddypress_profile() {

			// Prep
			$output  = '';
			$user_id = bp_displayed_user_id();

			// Check for exclusion
			if ( $this->core->exclude_user( $user_id ) ) return;
			
			$users_ref_link = '';

			// If it is my profile or other members allowed to view eachothers profiles or if we are admins
			if ( bp_is_my_profile() || mycred_is_admin() ) {

				$users_ref_link = $this->get_ref_link( $user_id, home_url( '/' ) );

				$output .= '<div class="bp-widget mycred">';

				// Title if set
				if ( $this->prefs['buddypress']['title'] != '' )
					$output .= '<h4>' . $this->prefs['buddypress']['title'] . '</h4>';

				// Table
				$output .= '<table class="profile-fields">';
				$output .= sprintf( '<tr class="field_1 field_ref_link"><td class="label">%s</td><td><input type="text" value="%s" id="mref-link-buddypress-profile" readonly><button onclick="copy_to_clipBoard(this)">Copy</button></td></tr>', __( 'Link', 'mycred' ), $users_ref_link );

				// Show Visitor referral count
				if ( $this->prefs['visit']['creds'] != 0 )
					$output .= sprintf( '<tr class="field_2 field_ref_count_visit"><td class="label">%s</td><td>%s</td></tr>', __( 'Visitors Referred', 'mycred' ), mycred_count_ref_instances( 'visitor_referral', $user_id, $this->mycred_type ) );

				// Show Signup referral count
				if ( $this->prefs['signup']['creds'] != 0 )
					$output .= sprintf( '<tr class="field_3 field_ref_count_signup"><td class="label">%s</td><td>%s</td></tr>', __( 'Signups Referred', 'mycred' ), mycred_count_ref_instances( 'signup_referral', $user_id, $this->mycred_type ) );

				$output .= '</table>';

				// Description if set
				if ( ! empty( $this->prefs['buddypress']['desc'] ) )
					$output .= wpautop( wptexturize( $this->prefs['buddypress']['desc'] ) );

				$output .= '</div>';
			}

			$output = do_shortcode( $output );

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo apply_filters( 'mycred_affiliate_bp_profile', $output, $user_id, $users_ref_link, $this );

		}

		/**
		 * Visits
		 * @since 1.4
		 * @version 1.3.1
		 */
		public function site_visits() {

			// Required
			if ( ! isset( $_GET[ $this->ref_key ] ) || empty( $_GET[ $this->ref_key ] ) || isset( $_COOKIE[ 'mycred_ref' . $this->mycred_type ] ) ) return;

			// Attempt to get the user id based on the referral id
			$user_id = $this->get_user_id_from_ref_id( sanitize_text_field( wp_unslash( $_GET[ $this->ref_key ] ) ) );
			if ( $user_id !== NULL && ! is_user_logged_in() ) {

				// Attempt to get the users IP
				$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
				$IP = sanitize_key( apply_filters( 'mycred_affiliate_IP', $remote_addr, 'visit', $this ) );
				if ( $IP != '' && $IP != '0.0.0.0' ) {

					// If referral counts
					if ( $this->ref_counts( $user_id, $IP ) ) {

						if ( $this->core->has_entry( 'visitor_referral', time(), $user_id, $IP, $this->mycred_type ) ) return;

						// Award
						$this->core->add_creds(
							'visitor_referral',
							$user_id,
							$this->prefs['visit']['creds'],
							$this->prefs['visit']['log'],
							time(),
							$IP,
							$this->mycred_type
						);

					

						do_action( 'mycred_visitor_referral', $user_id, $IP, $this );

					}

					// Set cookies
					if ( ! headers_sent() ) {

						setcookie( 'mycred_ref' . $this->mycred_type, sanitize_text_field( wp_unslash( $_GET[ $this->ref_key ] ) ), apply_filters( 'mycred_affiliate_cookie', ( time()+3600*24 ), false, $this ), COOKIEPATH, COOKIE_DOMAIN );

						if ( get_option( 'users_can_register' ) && $this->prefs['signup']['creds'] > 0 )
							setcookie( 'signup_ref' . $this->mycred_type, sanitize_text_field( wp_unslash( $_GET[ $this->ref_key ] ) ), apply_filters( 'mycred_affiliate_cookie', ( time()+3600*24 ), true, $this ), COOKIEPATH, COOKIE_DOMAIN );

					}

				}

			}

		}

		/**
		 * Signups
		 * @since 1.4
		 * @version 1.2.1
		 */
		public function site_signup( $new_user_id ) {

			// Requirement
			$ref = false;
			$key = '';
			if ( isset( $_COOKIE[ 'signup_ref' . $this->mycred_type ] ) ) {
				$ref = sanitize_text_field( wp_unslash( $_COOKIE[ 'signup_ref' . $this->mycred_type ] ) );
				$key = 'signup_ref' . $this->mycred_type;
			}
			elseif ( isset( $_COOKIE[ 'mycred_ref' . $this->mycred_type ] ) ) {
				$ref = sanitize_text_field( wp_unslash( $_COOKIE[ 'mycred_ref' . $this->mycred_type ] ) );
				$key = 'mycred_ref' . $this->mycred_type;
			}

			if ( $ref === false ) return;

			// Attempt to get the user id based on the referrer
			$user_id = $this->get_user_id_from_ref_id( $ref );
			if ( $user_id === NULL ) {

				if ( ! headers_sent() )
					setcookie( $key, $ref, time()-3600, COOKIEPATH, COOKIE_DOMAIN );

				return;

			}

			if ( ! headers_sent() )
				setcookie( $key, $ref, time()-3600, COOKIEPATH, COOKIE_DOMAIN );

			$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
			$IP          = sanitize_key( apply_filters( 'mycred_affiliate_IP', $remote_addr, 'signup', $this ) );

			if ( function_exists( 'buddypress' ) || class_exists( 'pw_new_user_approve' ) || class_exists( 'ARMember' ) ) {
				mycred_add_user_meta( $new_user_id, 'referred_by_', $this->mycred_type, $user_id, true );
				mycred_add_user_meta( $new_user_id, 'referred_by_IP_', $this->mycred_type, $IP, true );
				mycred_add_user_meta( $new_user_id, 'referred_by_type_', $this->mycred_type, $this->mycred_type, true );
				return;
			}

			$execute = apply_filters( 'mycred_signup_referral_execute_woo', true, $user_id, $IP, $new_user_id, $this );
			if ( $execute !== true ) {
				return;
			}

			$this->handle_new_referral( $new_user_id, (int) $user_id, $IP );
			do_action( 'mycred_signup_referral', $user_id, $IP, $new_user_id, $this );

		}

		/**
		 * Verified Signup
		 * If signups need to be verified, award points now.
		 * @since 1.5
		 * @version 1.0
		 */
		public function verified_signup( $user_id, $post = array() ) {

			if( ! is_object($user_id) ) {
				$user_id = $user_id;
			}
			else {
				$user_id = $user_id->ID;
			}

			$referred_by    = mycred_get_user_meta( $user_id, 'referred_by_', $this->mycred_type, true );
			$referred_by_IP = mycred_get_user_meta( $user_id, 'referred_by_IP_', $this->mycred_type, true );
			$referred_type  = mycred_get_user_meta( $user_id, 'referred_by_type_', $this->mycred_type, true );

			if ( $referred_by == '' || $referred_by_IP == '' || $this->mycred_type != $referred_type ) return;

			$this->handle_new_referral( $user_id, (int) $referred_by, $referred_by_IP );

			do_action( 'mycred_signup_referral', $referred_by, $referred_by_IP, $user_id, $this );

			mycred_delete_user_meta( $user_id, 'referred_by_', $this->mycred_type );
			mycred_delete_user_meta( $user_id, 'referred_by_IP_', $this->mycred_type );
			mycred_delete_user_meta( $user_id, 'referred_by_type_', $this->mycred_type );

		}

		/**
		 * Get Ref Link
		 * Returns a given users referral id with optional url appended.
		 * @since 1.4
		 * @version 1.0.1
		 */
		public function get_ref_link( $user_id = '', $url = '' ) {

			// User ID is required
			if ( empty( $user_id ) || $user_id === 0 ) return '';

			// Get Ref ID
			$ref_id = $this->get_ref_id( $user_id );
			if ( $ref_id === NULL ) return '';

			// Appent to specific URL
			if ( ! empty( $url ) )
				$link = add_query_arg( array( $this->ref_key => $ref_id ), $url );

			// Append to current URL
			else
				$link = add_query_arg( array( $this->ref_key => $ref_id ) );

			return apply_filters( 'mycred_affiliate_get_ref_link', esc_url( $link ), $user_id, $url, $this );

		}

		/**
		 * Get Ref ID
		 * Returns a given users referral ID.
		 * @since 1.4
		 * @since 2.3 Filter `mycred_affiliate_user_id` added
		 * @version 1.1
		 */
		public function get_ref_id( $user_id ) {

			$ref_id = NULL;

			// Link format
			switch ( $this->prefs['setup']['links'] ) {

				case 'username' :

					$user = get_userdata( $user_id );
					if ( isset( $user->user_login ) ) $ref_id = urlencode( $user->user_login );

				break;

				case 'numeric' :

					$id = mycred_get_user_meta( $user_id, 'mycred_affiliate_link', '', true );
					if ( ! is_numeric( $id ) ) {

						$counter = absint( get_option( 'mycred_affiliate_counter', 0 ) );
						$number  = $counter+1;

						mycred_update_option( 'mycred_affiliate_counter', $number );

						$number = apply_filters( 'mycred_affiliate_user_id', $number );

						mycred_update_user_meta( $user_id, 'mycred_affiliate_link', '', $number );

						$ref_id = $number;

					}
					else {

						$id = apply_filters( 'mycred_affiliate_user_id', $id );

						$ref_id = $id;
						
					}

				break;

			}

			return apply_filters( 'mycred_affiliate_get_ref_id', $ref_id, $user_id, $this );

		}

		/**
		 * Get User ID from Ref ID
		 * @since 1.4
		 * @since 2.3 @filter added `mycred_affiliate_by_user_id`
		 * @version 1.0.1
		 */
		public function get_user_id_from_ref_id( $string = '' ) {

			if( apply_filters( 'mycred_affiliate_by_user_id', false ) )
				return $string;

			global $wpdb;

			$user_id = NULL;

			switch ( $this->prefs['setup']['links'] ) {

				case 'username' :

					$ref_id  = sanitize_text_field( urldecode( $string ) );
					$user    = get_user_by( 'login', $ref_id );
					if ( isset( $user->ID ) )
						$user_id = $user->ID;

				break;

				case 'numeric' :

					$referral_id_key = mycred_get_meta_key( 'mycred_affiliate_link' );
					$ref_id          = absint( $string );
					$user_id         = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %d;", $referral_id_key, $ref_id ) );

				break;

			}

			// Make sure if the referring user is excluded we do not do anything
			if ( $user_id !== NULL && $this->core->exclude_user( $user_id ) )
				$user_id = NULL;

				
			return apply_filters( 'mycred_affiliate_get_user_id', $user_id, $string, $this );

		}

		/**
		 * Ref Counts
		 * Checks to see if this referral counts.
		 * @since 1.4
		 * @version 1.2.1
		 */
		public function ref_counts( $user_id, $IP = '', $instance = 'visit' ) {

			global $wpdb, $mycred_log_table;

			// Prep
			$reply = true;

			if ( $instance == 'signup' )
				$ref = 'signup_referral';
			else
				$ref = 'visitor_referral';

			// We start by enforcing the global IP rule
			if ( $this->prefs['setup']['IP'] > 0 ) {

				// Count the occurence of this IP
				$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$mycred_log_table} WHERE ref = %s AND data = %s AND ctype = %s;", $ref, $IP, $this->mycred_type ) );

				if ( $count !== NULL && $count >= $this->prefs['setup']['IP'] )
					$reply = false;

			}

			// If reply is still true we check limit
			if ( $reply !== false && $this->over_hook_limit( $instance, $ref, $user_id ) )
				$reply = false;

			return apply_filters( 'mycred_affiliate_ref_counts', $reply, $this );

		}

		/**
		 * @since 2.5
		 * @version 1.0
		 */
		public function set_mycred_referral_code( $formatted_tokens, $tokens, $obj ) {

			if (
				$this->prefs['signup']['creds'] != 0 && 
				! empty( $obj->get('type') ) && 
				$obj->get('type') == 'bp-members-invitation' && 
				! empty( $formatted_tokens['inviter.id'] ) &&
				! empty( $formatted_tokens['invite.accept_url'] )
			) {

				$ref_id = $this->get_ref_id( $formatted_tokens['inviter.id'] );

				if ( ! empty( $ref_id ) ) 
					$formatted_tokens['invite.accept_url'] = esc_url( add_query_arg( 'mref', $ref_id, wp_specialchars_decode( $formatted_tokens['invite.accept_url'] ) ) );

			}

			return $formatted_tokens;

		}

		/**
		 * WooCommerce plugin and the myCred WooCommerce add-on are both active.
		 * Order statuses and the Change link come from that add-on's settings.
		 *
		 * @return bool
		 */
		public function is_woocommerce_active() {
			if ( ! class_exists( 'WooCommerce', false ) ) {
				return false;
			}

			if ( function_exists( 'mycred_get_active_addon_slugs' ) ) {
				return in_array( 'woocommerce', mycred_get_active_addon_slugs(), true );
			}

			return defined( 'MYCRED_WOO_VERSION' ) && function_exists( 'mycred_get_woocommerce_settings' );
		}

		/**
		 * Get counted WooCommerce order status labels from myCred WooCommerce settings.
		 *
		 * @return array
		 */
		public function get_counted_order_status_labels() {
			$statuses = array();

			if ( function_exists( 'mycred_get_woocommerce_settings' ) ) {
				$reward_settings = mycred_get_woocommerce_settings( 'reward' );
				if ( is_array( $reward_settings ) && ! empty( $reward_settings['status'] ) && is_array( $reward_settings['status'] ) ) {
					$statuses = $reward_settings['status'];
				}
			} else {
				$pref_woo = mycred_get_option( 'mycred_pref_woo' );
				if ( is_array( $pref_woo ) && ! empty( $pref_woo['reward']['status'] ) && is_array( $pref_woo['reward']['status'] ) ) {
					$statuses = $pref_woo['reward']['status'];
				}
			}

			if ( empty( $statuses ) ) {
				$statuses = array( 'wc-completed' );
			}

			$statuses = apply_filters( 'mycred_referral_order_statuses', $statuses, $this );

			$wc_statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
			$labels      = array();

			foreach ( (array) $statuses as $slug ) {
				$slug = (string) $slug;
				if ( isset( $wc_statuses[ $slug ] ) ) {
					$labels[] = $wc_statuses[ $slug ];
				} elseif ( isset( $wc_statuses[ 'wc-' . ltrim( $slug, 'wc-' ) ] ) ) {
					$labels[] = $wc_statuses[ 'wc-' . ltrim( $slug, 'wc-' ) ];
				} else {
					$clean    = preg_replace( '/^wc-/', '', $slug );
					$labels[] = ucwords( str_replace( array( '-', '_' ), ' ', $clean ) );
				}
			}

			return ! empty( $labels ) ? $labels : array( __( 'Completed', 'mycred' ) );
		}

		/**
		 * Get URL to the myCred WooCommerce settings screen.
		 *
		 * @return string
		 */
		public function get_woocommerce_settings_url() {
			$slug = defined( 'MYCRED_WOO_SLUG' ) ? MYCRED_WOO_SLUG : 'mycred-woocommerce';
			return admin_url( 'admin.php?page=' . $slug );
		}

		/**
		 * Order counting is on only when Woo + the add-on are active and the toggle is saved as order.
		 *
		 * @return bool
		 */
		public function order_mode_on() {
			return $this->is_woocommerce_active()
				&& isset( $this->prefs['counting']['mode'] )
				&& 'order' === $this->prefs['counting']['mode'];
		}

		/**
		 * Counted WooCommerce status slugs (wc-completed, etc).
		 *
		 * @return array
		 */
		public function get_counted_status_slugs() {
			$statuses = array();

			if ( function_exists( 'mycred_get_woocommerce_settings' ) ) {
				$reward_settings = mycred_get_woocommerce_settings( 'reward' );
				if ( is_array( $reward_settings ) && ! empty( $reward_settings['status'] ) && is_array( $reward_settings['status'] ) ) {
					$statuses = $reward_settings['status'];
				}
			}

			if ( empty( $statuses ) ) {
				$statuses = array( 'wc-completed' );
			}

			$normalized = array();
			foreach ( (array) $statuses as $slug ) {
				$slug = (string) $slug;
				if ( 0 !== strpos( $slug, 'wc-' ) ) {
					$slug = 'wc-' . ltrim( $slug, 'wc-' );
				}
				$normalized[] = $slug;
			}

			return array_values( array_unique( apply_filters( 'mycred_referral_order_statuses', $normalized, $this ) ) );
		}

		protected function ref_meta_get( $user_id, $key, $default = '' ) {
			$value = mycred_get_user_meta( $user_id, $key, $this->mycred_type, true );
			if ( $value === '' || $value === false || $value === null ) {
				return $default;
			}
			return $value;
		}

		protected function ref_meta_set( $user_id, $key, $value ) {
			mycred_update_user_meta( $user_id, $key, $this->mycred_type, $value );
		}

		protected function get_qualified_friends( $referrer_id ) {
			$list = $this->ref_meta_get( $referrer_id, 'mycred_ref_qualified', array() );
			return is_array( $list ) ? array_values( array_map( 'intval', $list ) ) : array();
		}

		protected function set_qualified_friends( $referrer_id, $list ) {
			$this->ref_meta_set( $referrer_id, 'mycred_ref_qualified', array_values( array_map( 'intval', $list ) ) );
		}

		protected function get_paid_milestones( $referrer_id ) {
			$map = $this->ref_meta_get( $referrer_id, 'mycred_ref_milestones', array() );
			return is_array( $map ) ? $map : array();
		}

		protected function ip_link_blocked( $ip ) {
			$limit = isset( $this->prefs['setup']['IP'] ) ? absint( $this->prefs['setup']['IP'] ) : 0;
			if ( $limit <= 0 || $ip === '' || $ip === '0.0.0.0' ) {
				return false;
			}

			global $wpdb;
			$meta_key = mycred_get_meta_key( 'mycred_ref_ip', $this->mycred_type );
			$count    = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s",
				$meta_key,
				$ip
			) );

			if ( $count >= $limit ) {
				do_action( 'mycred_referral_blocked_ip', $ip, $this );
				return true;
			}

			return false;
		}

		protected function signup_payout_limit_reached( $referrer_id ) {
			$condition = isset( $this->prefs['signup']['condition'] ) ? $this->prefs['signup']['condition'] : 'none';
			$limit     = isset( $this->prefs['signup']['limit'] ) ? $this->prefs['signup']['limit'] : '0/x';

			if ( 'limit' !== $condition || ! is_string( $limit ) || false === strpos( $limit, '/' ) ) {
				return false;
			}

			list( $amount, $period ) = explode( '/', $limit );
			$amount = (int) $amount;
			if ( $amount < 1 || 'x' === $period ) {
				return false;
			}

			global $wpdb, $mycred_log_table;
			$now       = current_time( 'timestamp' );
			$time_sql  = '';
			$params    = array(
				absint( $referrer_id ),
				'signup_referral',
				$this->mycred_type,
			);

			if ( 't' !== $period ) {
				if ( 'd' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), (int) date( 'j', $now ), (int) date( 'Y', $now ) );
				} elseif ( 'w' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), (int) date( 'j', $now ) - (int) date( 'N', $now ) + 1 );
				} elseif ( 'm' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), 1, (int) date( 'Y', $now ) );
				} else {
					$from = 0;
				}
				if ( $from ) {
					$time_sql = ' AND a.time BETWEEN %d AND %d';
					$params[] = $from;
					$params[] = $now;
				}
			}

			$params[] = 'signup_referral_reversal';

			$sql = "SELECT COUNT(*) FROM {$mycred_log_table} AS a
				WHERE a.user_id = %d AND a.ref = %s AND a.ctype = %s{$time_sql}
				AND NOT EXISTS (
					SELECT 1 FROM {$mycred_log_table} AS b
					WHERE b.ref = %s AND b.user_id = a.user_id AND b.ctype = a.ctype AND b.ref_id = a.ref_id
				)";

			$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );

			return $count >= $amount;
		}

		protected function enabled_milestone_ranges() {
			if ( empty( $this->prefs['advanced']['tiered']['enabled'] ) ) {
				return array();
			}

			$rows   = isset( $this->prefs['advanced']['tiered']['signup'] ) ? $this->prefs['advanced']['tiered']['signup'] : array();
			$valid  = array();
			$accepted = array();

			foreach ( (array) $rows as $row ) {
				if ( empty( $row['enabled'] ) || '' !== $this->tier_row_error( $row ) ) {
					continue;
				}
				$from = (int) $row['from'];
				$to   = (int) $row['to'];
				$overlap = false;
				foreach ( $accepted as $acc ) {
					if ( $from <= $acc['to'] && $acc['from'] <= $to ) {
						$overlap = true;
						break;
					}
				}
				if ( $overlap ) {
					continue;
				}
				$accepted[] = array( 'from' => $from, 'to' => $to );
				$valid[]    = $row;
			}

			return $valid;
		}

		/**
		 * Link a referred friend (first referrer wins). Pay now, wait for an order, or count for milestones.
		 *
		 * @param int    $friend_id
		 * @param int    $referrer_id
		 * @param string $ip
		 */
		public function handle_new_referral( $friend_id, $referrer_id, $ip = '' ) {
			$friend_id   = absint( $friend_id );
			$referrer_id = absint( $referrer_id );

			if ( $friend_id < 1 || $referrer_id < 1 || $friend_id === $referrer_id ) {
				return;
			}

			if ( $this->core->exclude_user( $referrer_id ) ) {
				return;
			}

			$existing = absint( $this->ref_meta_get( $friend_id, 'mycred_ref_referrer', 0 ) );
			if ( $existing && $existing !== $referrer_id ) {
				return;
			}

			$state = (string) $this->ref_meta_get( $friend_id, 'mycred_ref_state', '' );
			if ( in_array( $state, array( 'awarded', 'limited', 'dropped', 'tier', 'awaiting' ), true ) ) {
				return;
			}

			if ( $this->ip_link_blocked( $ip ) ) {
				return;
			}

			$this->ref_meta_set( $friend_id, 'mycred_ref_referrer', $referrer_id );
			$this->ref_meta_set( $friend_id, 'mycred_ref_ip', $ip );

			if ( $this->order_mode_on() ) {
				$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'awaiting' );
				return;
			}

			$this->process_referral_award( $friend_id, $referrer_id, $ip );
		}

		/**
		 * Count the friend and pay basic signup points and/or milestone bonuses.
		 *
		 * @param int    $friend_id
		 * @param int    $referrer_id
		 * @param string $ip
		 */
		public function process_referral_award( $friend_id, $referrer_id, $ip = '' ) {
			$friend_id   = absint( $friend_id );
			$referrer_id = absint( $referrer_id );
			$qualified   = $this->get_qualified_friends( $referrer_id );

			if ( in_array( $friend_id, $qualified, true ) ) {
				return;
			}

			$count_before = count( $qualified );
			$qualified[]  = $friend_id;
			$this->set_qualified_friends( $referrer_id, $qualified );

			$ranges = $this->enabled_milestone_ranges();
			if ( ! empty( $ranges ) ) {
				$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'tier' );
				$this->award_milestones( $referrer_id, $count_before, count( $qualified ) );
				do_action( 'mycred_referral_awarded', $referrer_id, $friend_id, 'tier', $this );
				return;
			}

			$paid_once = (int) $this->ref_meta_get( $friend_id, 'mycred_ref_paid_once', 0 );
			$creds     = isset( $this->prefs['signup']['creds'] ) ? $this->core->number( $this->prefs['signup']['creds'] ) : 0;

			if ( $paid_once || $creds == 0 ) {
				$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'dropped' );
				do_action( 'mycred_referral_pending_dropped', $referrer_id, $friend_id, $this );
				return;
			}

			if ( $this->signup_payout_limit_reached( $referrer_id ) ) {
				$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'limited' );
				do_action( 'mycred_referral_limited', $referrer_id, $friend_id, $this );
				return;
			}

			if ( $this->core->has_entry( 'signup_referral', $friend_id, $referrer_id, $ip, $this->mycred_type ) ) {
				$this->ref_meta_set( $friend_id, 'mycred_ref_paid_once', 1 );
				$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'awarded' );
				return;
			}

			$this->core->add_creds(
				'signup_referral',
				$referrer_id,
				$creds,
				$this->prefs['signup']['log'],
				$friend_id,
				$ip,
				$this->mycred_type
			);

			$this->ref_meta_set( $friend_id, 'mycred_ref_paid', 1 );
			$this->ref_meta_set( $friend_id, 'mycred_ref_paid_once', 1 );
			$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'awarded' );
			do_action( 'mycred_referral_awarded', $referrer_id, $friend_id, 'signup', $this );
		}

		/**
		 * Pay each referral number in enabled ranges once.
		 *
		 * @param int $referrer_id
		 * @param int $count_before Qualified count before this friend.
		 * @param int $count        Qualified count after this friend.
		 */
		public function award_milestones( $referrer_id, $count_before, $count ) {
			$ranges = $this->enabled_milestone_ranges();
			if ( empty( $ranges ) ) {
				return;
			}

			$paid = $this->get_paid_milestones( $referrer_id );
			$base_map = $this->ref_meta_get( $referrer_id, 'mycred_ref_ms_base', array() );
			if ( ! is_array( $base_map ) ) {
				$base_map = array();
			}

			$log = isset( $this->prefs['advanced']['tiered']['log'] ) && $this->prefs['advanced']['tiered']['log'] !== ''
				? $this->prefs['advanced']['tiered']['log']
				: '%plural% for reaching a referral milestone';

			foreach ( $ranges as $row ) {
				$from = (int) $row['from'];
				$to   = (int) $row['to'];
				$key  = 'r:' . $from . '-' . $to;

				if ( ! empty( $row['retro'] ) ) {
					$base = 0;
				} else {
					if ( ! isset( $base_map[ $key ] ) ) {
						$base_map[ $key ] = (int) $count_before;
					}
					$base = (int) $base_map[ $key ];
				}

				$start  = max( $from, $base + 1 );
				$end    = min( $to, (int) $count );
				$reward = $this->core->number( $row['reward'] );

				if ( $reward <= 0 || $start > $end ) {
					continue;
				}

				for ( $n = $start; $n <= $end; $n++ ) {
					$map_key = 'n:' . $n;
					if ( ! empty( $paid[ $map_key ] ) ) {
						continue;
					}
					if ( $this->core->has_entry( 'referral_milestone', $n, $referrer_id, '', $this->mycred_type ) ) {
						$paid[ $map_key ] = 1;
						continue;
					}

					$this->core->add_creds(
						'referral_milestone',
						$referrer_id,
						$reward,
						$log,
						$n,
						array( 'from' => $from, 'to' => $to ),
						$this->mycred_type
					);

					$paid[ $map_key ] = 1;
					do_action( 'mycred_referral_milestone_awarded', $referrer_id, $n, $reward, $this );
				}
			}

			$this->ref_meta_set( $referrer_id, 'mycred_ref_milestones', $paid );
			$this->ref_meta_set( $referrer_id, 'mycred_ref_ms_base', $base_map );
		}

		/**
		 * WooCommerce order status: count a waiting friend, or reverse on refund/cancel/fail/trash.
		 */
		public function on_referral_order_status( $order_id, $old_status, $new_status, $order = null ) {
			if ( ! $this->order_mode_on() ) {
				return;
			}

			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order_id );
			}
			if ( ! $order ) {
				return;
			}

			$friend_id = absint( $order->get_user_id() );
			if ( $friend_id < 1 ) {
				return;
			}

			$referrer_id = absint( $this->ref_meta_get( $friend_id, 'mycred_ref_referrer', 0 ) );
			if ( $referrer_id < 1 ) {
				return;
			}

			$new_slug = ( 0 === strpos( (string) $new_status, 'wc-' ) ) ? $new_status : 'wc-' . $new_status;
			$reverse_slugs = array( 'wc-refunded', 'wc-cancelled', 'wc-canceled', 'wc-failed', 'wc-trash', 'trash' );
			$counted       = $this->get_counted_status_slugs();

			if ( in_array( $new_status, array( 'trash', 'refunded', 'cancelled', 'canceled', 'failed' ), true ) || in_array( $new_slug, $reverse_slugs, true ) ) {
				$this->reverse_referral_for_order( $friend_id, $referrer_id, $order_id );
				return;
			}

			if ( ! in_array( $new_slug, $counted, true ) ) {
				return;
			}

			$state = (string) $this->ref_meta_get( $friend_id, 'mycred_ref_state', '' );
			if ( 'awaiting' !== $state && 'reversed' !== $state ) {
				return;
			}

			$this->ref_meta_set( $friend_id, 'mycred_ref_via', absint( $order_id ) );
			$ip = (string) $this->ref_meta_get( $friend_id, 'mycred_ref_ip', '' );
			$this->process_referral_award( $friend_id, $referrer_id, $ip );
		}

		/**
		 * Un-count a friend after their qualifying order is refunded/cancelled/failed/trashed.
		 */
		public function reverse_referral_for_order( $friend_id, $referrer_id, $order_id ) {
			$via = absint( $this->ref_meta_get( $friend_id, 'mycred_ref_via', 0 ) );
			if ( $via && absint( $order_id ) !== $via ) {
				return;
			}

			$state = (string) $this->ref_meta_get( $friend_id, 'mycred_ref_state', '' );
			if ( ! in_array( $state, array( 'awarded', 'limited', 'dropped', 'tier' ), true ) ) {
				return;
			}

			$qualified = $this->get_qualified_friends( $referrer_id );
			$qualified = array_values( array_diff( $qualified, array( absint( $friend_id ) ) ) );
			$this->set_qualified_friends( $referrer_id, $qualified );
			$new_count = count( $qualified );

			if ( 'awarded' === $state && ! $this->core->has_entry( 'signup_referral_reversal', $friend_id, $referrer_id, '', $this->mycred_type ) ) {
				$this->reverse_log_amount( 'signup_referral', $friend_id, $referrer_id, 'signup_referral_reversal' );
			}

			$this->reverse_milestones_above( $referrer_id, $new_count );

			$this->ref_meta_set( $friend_id, 'mycred_ref_paid', 0 );
			$this->ref_meta_set( $friend_id, 'mycred_ref_state', 'awaiting' );
			do_action( 'mycred_referral_reversed', $referrer_id, $friend_id, $order_id, $this );
		}

		protected function reverse_log_amount( $ref, $ref_id, $user_id, $reversal_ref ) {
			if ( $this->core->has_entry( $reversal_ref, $ref_id, $user_id, '', $this->mycred_type ) ) {
				return;
			}

			global $wpdb, $mycred_log_table;
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT creds, data FROM {$mycred_log_table} WHERE ref = %s AND ref_id = %d AND user_id = %d AND ctype = %s ORDER BY id DESC LIMIT 1",
				$ref,
				$ref_id,
				$user_id,
				$this->mycred_type
			) );

			if ( ! $row || (float) $row->creds == 0 ) {
				return;
			}

			$log = ( 'signup_referral_reversal' === $reversal_ref )
				? $this->prefs['signup']['log']
				: ( isset( $this->prefs['advanced']['tiered']['log'] ) ? $this->prefs['advanced']['tiered']['log'] : '' );

			$log = apply_filters( 'mycred_referral_tier_reversal_log', $log, $reversal_ref, $this );

			$this->core->add_creds(
				$reversal_ref,
				$user_id,
				0 - $this->core->number( $row->creds ),
				$log,
				$ref_id,
				maybe_unserialize( $row->data ),
				$this->mycred_type
			);
		}

		protected function reverse_milestones_above( $referrer_id, $new_count ) {
			$paid = $this->get_paid_milestones( $referrer_id );
			if ( empty( $paid ) ) {
				return;
			}

			$changed = false;
			foreach ( $paid as $map_key => $flag ) {
				if ( empty( $flag ) || 0 !== strpos( (string) $map_key, 'n:' ) ) {
					continue;
				}
				$n = (int) substr( $map_key, 2 );
				if ( $n <= $new_count ) {
					continue;
				}
				if ( $this->core->has_entry( 'referral_milestone_reversal', $n, $referrer_id, '', $this->mycred_type ) ) {
					$paid[ $map_key ] = 0;
					$changed          = true;
					continue;
				}

				$this->reverse_log_amount( 'referral_milestone', $n, $referrer_id, 'referral_milestone_reversal' );
				$paid[ $map_key ] = 0;
				$changed          = true;
				do_action( 'mycred_referral_milestone_reversed', $referrer_id, $n, $this );
			}

			if ( $changed ) {
				$this->ref_meta_set( $referrer_id, 'mycred_ref_milestones', $paid );
			}
		}

		/**
		 * Member Refer-tab status payload.
		 *
		 * @param int $user_id Referrer.
		 * @return array
		 */
		public function get_referral_status( $user_id ) {
			$user_id      = absint( $user_id );
			$order_mode   = $this->order_mode_on();
			$count_mode   = $order_mode ? 'order' : 'signup';
			$qualified    = $user_id ? $this->get_qualified_friends( $user_id ) : array();
			$override     = $this->is_milestone_override_active();
			$ranges       = $this->enabled_milestone_ranges();
			$paid_map     = $user_id ? $this->get_paid_milestones( $user_id ) : array();
			$paid_numbers = array();

			foreach ( $paid_map as $map_key => $flag ) {
				if ( empty( $flag ) || 0 !== strpos( (string) $map_key, 'n:' ) ) {
					continue;
				}
				$paid_numbers[] = (int) substr( $map_key, 2 );
			}
			$paid_numbers = array_values( array_unique( $paid_numbers ) );
			sort( $paid_numbers, SORT_NUMERIC );

			$qualified_count = count( $qualified );
			$tier_rules      = array();
			$next            = null;

			foreach ( $ranges as $row ) {
				$from       = (int) $row['from'];
				$to         = (int) $row['to'];
				$size       = ( $to - $from ) + 1;
				$paid_count = 0;
				for ( $n = $from; $n <= $to; $n++ ) {
					if ( in_array( $n, $paid_numbers, true ) ) {
						$paid_count++;
					}
				}
				$tier_rules[] = array(
					'from'       => $from,
					'to'         => $to,
					'reward'     => $this->core->number( $row['reward'] ),
					'reward_raw' => (float) $row['reward'],
					'size'       => $size,
					'paid_count' => $paid_count,
					'reached'    => $qualified_count >= $from,
				);

				if ( null === $next ) {
					for ( $n = $from; $n <= $to; $n++ ) {
						if ( ! in_array( $n, $paid_numbers, true ) ) {
							$next = array(
								'at'        => $n,
								'remaining' => max( 0, $n - $qualified_count ),
								'reward'    => $this->core->number( $row['reward'] ),
								'from'      => $from,
								'to'        => $to,
							);
							break;
						}
					}
				}
			}

			$limit = $this->get_signup_limit_usage( $user_id );

			return array(
				'count_mode' => $count_mode,
				'rules'      => array(
					'limit'         => $limit,
					'min_purchases' => array(
						'status_label' => $order_mode ? $this->get_counted_status_label() : '',
					),
					'tiers'         => array(
						'enabled' => $override,
						'rules'   => $tier_rules,
					),
				),
				'progress'   => array(
					'qualified'      => $qualified_count,
					'paid_numbers'   => $paid_numbers,
					'next_milestone' => $next,
				),
				'friends'    => $user_id ? $this->get_referral_friends( $user_id ) : array(),
			);
		}

		/**
		 * Guest / public reward rules (no user data).
		 *
		 * @return array
		 */
		public function get_public_rules() {
			$order_mode = $this->order_mode_on();
			$override   = $this->is_milestone_override_active();
			$visit      = isset( $this->prefs['visit']['creds'] ) ? $this->core->number( $this->prefs['visit']['creds'] ) : 0;
			$signup     = isset( $this->prefs['signup']['creds'] ) ? $this->core->number( $this->prefs['signup']['creds'] ) : 0;
			$limit      = $this->get_signup_limit_usage( 0 );
			$tiers      = array();

			foreach ( $this->enabled_milestone_ranges() as $row ) {
				$tiers[] = array(
					'from'       => (int) $row['from'],
					'to'         => (int) $row['to'],
					'reward'     => $this->core->number( $row['reward'] ),
					'reward_raw' => (float) $row['reward'],
				);
			}

			$limit['enabled'] = $limit['enabled'] && ! $override;

			return array(
				'basic_overridden' => $override,
				'count_mode'       => $order_mode ? 'order' : 'signup',
				'status_label'     => $order_mode ? $this->get_counted_status_label() : '',
				'visit'            => array(
					'creds'     => $visit,
					'formatted' => $this->core->format_creds( $visit ),
					'enabled'   => $visit != 0,
				),
				'signup'           => array(
					'creds'     => $signup,
					'formatted' => $this->core->format_creds( $signup ),
					'enabled'   => ( $signup != 0 && ! $override ),
				),
				'limit'            => $limit,
				'tiers'            => $tiers,
			);
		}

		public function get_counted_status_label() {
			$slugs = $this->get_counted_status_slugs();
			$names = array();
			foreach ( $slugs as $slug ) {
				$key = ( 0 === strpos( $slug, 'wc-' ) ) ? substr( $slug, 3 ) : $slug;
				if ( function_exists( 'wc_get_order_status_name' ) ) {
					$names[] = wc_get_order_status_name( $key );
				} else {
					$names[] = ucfirst( str_replace( '-', ' ', $key ) );
				}
			}
			return implode( ', ', array_filter( $names ) );
		}

		public function get_signup_limit_usage( $referrer_id ) {
			$condition = isset( $this->prefs['signup']['condition'] ) ? $this->prefs['signup']['condition'] : 'none';
			$limit     = isset( $this->prefs['signup']['limit'] ) ? $this->prefs['signup']['limit'] : '0/x';
			$empty     = array(
				'enabled' => false,
				'amount'  => 0,
				'period'  => 'x',
				'used'    => 0,
				'left'    => 0,
			);

			if ( 'limit' !== $condition || ! is_string( $limit ) || false === strpos( $limit, '/' ) ) {
				return $empty;
			}

			list( $amount, $period ) = explode( '/', $limit );
			$amount = (int) $amount;
			if ( $amount < 1 || 'x' === $period ) {
				return $empty;
			}

			$used = 0;
			if ( $referrer_id ) {
				$used = $this->count_signup_payouts_in_period( $referrer_id, $period );
			}

			return array(
				'enabled' => true,
				'amount'  => $amount,
				'period'  => $period,
				'used'    => $used,
				'left'    => max( 0, $amount - $used ),
			);
		}

		protected function count_signup_payouts_in_period( $referrer_id, $period ) {
			global $wpdb, $mycred_log_table;
			$now      = current_time( 'timestamp' );
			$time_sql = '';
			$params   = array(
				absint( $referrer_id ),
				'signup_referral',
				$this->mycred_type,
			);

			if ( 't' !== $period ) {
				if ( 'd' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), (int) date( 'j', $now ), (int) date( 'Y', $now ) );
				} elseif ( 'w' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), (int) date( 'j', $now ) - (int) date( 'N', $now ) + 1 );
				} elseif ( 'm' === $period ) {
					$from = mktime( 0, 0, 0, (int) date( 'n', $now ), 1, (int) date( 'Y', $now ) );
				} elseif ( 'y' === $period ) {
					$from = mktime( 0, 0, 0, 1, 1, (int) date( 'Y', $now ) );
				} else {
					$from = 0;
				}
				if ( ! empty( $from ) ) {
					$time_sql = ' AND a.time BETWEEN %d AND %d';
					$params[] = $from;
					$params[] = $now;
				}
			}

			$params[] = 'signup_referral_reversal';
			$sql      = "SELECT COUNT(*) FROM {$mycred_log_table} AS a
				WHERE a.user_id = %d AND a.ref = %s AND a.ctype = %s{$time_sql}
				AND NOT EXISTS (
					SELECT 1 FROM {$mycred_log_table} AS b
					WHERE b.ref = %s AND b.user_id = a.user_id AND b.ctype = a.ctype AND b.ref_id = a.ref_id
				)";

			return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
		}

		public function get_referral_friends( $referrer_id ) {
			$referrer_id = absint( $referrer_id );
			$qualified   = $this->get_qualified_friends( $referrer_id );
			$friends     = array();
			$seen        = array();

			foreach ( $qualified as $friend_id ) {
				$seen[ $friend_id ] = true;
				$friends[]          = $this->format_referral_friend( $friend_id );
			}

			global $wpdb;
			$meta_key = mycred_get_meta_key( 'mycred_ref_referrer', $this->mycred_type );
			$rows     = $wpdb->get_col( $wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s LIMIT 100",
				$meta_key,
				(string) $referrer_id
			) );

			foreach ( (array) $rows as $friend_id ) {
				$friend_id = absint( $friend_id );
				if ( $friend_id < 1 || isset( $seen[ $friend_id ] ) ) {
					continue;
				}
				$seen[ $friend_id ] = true;
				$friends[]          = $this->format_referral_friend( $friend_id );
			}

			return $friends;
		}

		protected function format_referral_friend( $friend_id ) {
			$state   = (string) $this->ref_meta_get( $friend_id, 'mycred_ref_state', '' );
			$user    = get_userdata( $friend_id );
			$login   = $user ? $user->user_login : '';
			$paid    = in_array( $state, array( 'awarded', 'tier' ), true );

			return array(
				'id'       => $friend_id,
				'state'    => $state ? $state : 'awaiting',
				'name'     => $paid ? $login : $this->mask_referral_name( $login ),
				'masked'   => ! $paid,
				'orders'   => ( 'awaiting' === $state ) ? 0 : 1,
			);
		}

		protected function mask_referral_name( $name ) {
			$name = trim( (string) $name );
			if ( $name === '' ) {
				return '***';
			}
			$first = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 1 ) : substr( $name, 0, 1 );
			return $first . '***';
		}

		/**
		 * Validate a single milestone row.
		 *
		 * @param array $row Milestone row array.
		 * @return string Empty string if valid, otherwise error message.
		 */
		public function tier_row_error( $row ) {
			$from   = isset( $row['from'] ) ? (int) $row['from'] : 0;
			$to     = isset( $row['to'] ) ? (int) $row['to'] : 0;
			$reward = isset( $row['reward'] ) ? (float) $row['reward'] : 0;

			if ( $from < 1 ) {
				return __( 'From must be at least 1.', 'mycred' );
			}

			if ( $to < $from ) {
				return __( 'To must be greater than or equal to From.', 'mycred' );
			}

			if ( $reward <= 0 ) {
				return __( 'Bonus must be greater than 0.', 'mycred' );
			}

			return '';
		}

		/**
		 * Check whether milestone bonuses currently override Referring Signups.
		 *
		 * @param array|null $prefs Optional preferences array.
		 * @return bool
		 */
		/**
		 * Stored affiliate prefs from the hooks option, with instance prefs as fallback.
		 * Needed because sanitise_preferences() is called on a freshly constructed hook.
		 *
		 * @return array
		 */
		public function get_stored_affiliate_prefs() {
			$option_id = apply_filters( 'mycred_option_id', 'mycred_pref_hooks' );
			if ( ! $this->is_main_type ) {
				$option_id .= '_' . $this->mycred_type;
			}

			$all = function_exists( 'mycred_get_option' ) ? mycred_get_option( $option_id, array() ) : array();
			if ( is_array( $all ) && isset( $all['hook_prefs'][ $this->id ] ) && is_array( $all['hook_prefs'][ $this->id ] ) ) {
				return $all['hook_prefs'][ $this->id ];
			}

			return is_array( $this->prefs ) ? $this->prefs : array();
		}

		public function is_milestone_override_active( $prefs = null ) {
			if ( null === $prefs ) {
				$prefs = $this->prefs;
			}

			if ( empty( $prefs['advanced']['tiered']['enabled'] ) ) {
				return false;
			}

			$rows = isset( $prefs['advanced']['tiered']['signup'] ) && is_array( $prefs['advanced']['tiered']['signup'] )
				? $prefs['advanced']['tiered']['signup']
				: array();

			foreach ( $rows as $row ) {
				if ( ! empty( $row['enabled'] ) && '' === $this->tier_row_error( $row ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Build a plain-language summary line for a milestone row.
		 *
		 * @param array $row Milestone row.
		 * @return string
		 */
		public function format_tier_summary( $row ) {
			if ( '' !== $this->tier_row_error( $row ) ) {
				return '';
			}

			$from        = (int) $row['from'];
			$to          = (int) $row['to'];
			$reward      = (float) $row['reward'];
			$point_label = $this->core->plural();
			$reward_str  = $this->core->number( $reward );

			if ( $from === $to ) {
				return sprintf(
					/* translators: 1: reward amount, 2: point plural label, 3: referral number */
					__( 'Pays %1$s %2$s on referral #%3$d (1 payout).', 'mycred' ),
					$reward_str,
					$point_label,
					$from
				);
			}

			$payouts = ( $to - $from ) + 1;
			$total   = $this->core->number( $payouts * $reward );

			return sprintf(
				/* translators: 1: reward amount, 2: point plural label, 3: from number, 4: to number, 5: payout count, 6: max total points */
				__( 'Pays %1$s %2$s on each referral #%3$d to #%4$d (%5$d payouts, up to %6$s %2$s).', 'mycred' ),
				$reward_str,
				$point_label,
				$from,
				$to,
				$payouts,
				$total
			);
		}

		/**
		 * Preference for Affiliate Hook
		 * @since 1.4
		 * @version 1.1
		 */
		public function preferences() {

			$prefs            = $this->prefs;
			$woo_active       = $this->is_woocommerce_active();
			$counting_mode    = ( isset( $prefs['counting']['mode'] ) && 'order' === $prefs['counting']['mode'] ) ? 'order' : 'signup';
			$effective_order  = ( $woo_active && 'order' === $counting_mode );
			$override_active  = $this->is_milestone_override_active( $prefs );
			$tiered           = isset( $prefs['advanced']['tiered'] ) && is_array( $prefs['advanced']['tiered'] ) ? $prefs['advanced']['tiered'] : array();
			$tiered_enabled   = ! empty( $tiered['enabled'] ) ? 1 : 0;
			$tiered_log       = isset( $tiered['log'] ) && '' !== $tiered['log'] ? $tiered['log'] : $this->defaults['advanced']['tiered']['log'];
			$tiered_rows      = isset( $tiered['signup'] ) && is_array( $tiered['signup'] ) ? $tiered['signup'] : array();
			$invalid_opt_key  = 'mycred_ref_tier_invalid_' . $this->mycred_type;
			$invalid_messages = get_option( $invalid_opt_key, array() );
			if ( ! empty( $invalid_messages ) ) {
				delete_option( $invalid_opt_key );
			}

?>
<div class="mycred-ref-prefs-root" data-point-label="<?php echo esc_attr( $this->core->plural() ); ?>" data-woo-active="<?php echo $woo_active ? '1' : '0'; ?>">
<div class="hook-instance">
	<h3><?php esc_html_e( 'Referring Visitors', 'mycred' ); ?></h3>
	<div class="row">
		<div class="col-lg-2 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'visit' => 'creds' ) ) ); ?>"><?php echo esc_html( $this->core->plural() ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'visit' => 'creds' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'visit' => 'creds' ) ) ); ?>" value="<?php echo esc_attr( $this->core->number( $prefs['visit']['creds'] ) ); ?>" class="form-control" />
			</div>
		</div>
		<div class="col-lg-4 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'visit', 'limit' ) ) ); ?>"><?php esc_html_e( 'Limit', 'mycred' ); ?></label>
				<?php echo wp_kses(
						$this->hook_limit_setting( $this->field_name( array( 'visit', 'limit' ) ), $this->field_id( array( 'visit', 'limit' ) ), $prefs['visit']['limit'] ),
						array(
							'div' => array(
								'class' => array()
							),
							'input' => array(
								'type' => array(),
								'size' => array(),
								'class' => array(),
								'name' => array(),
								'id' => array(),
								'value' => array()
							),
							'select' => array(
								'name' => array(),
								'id' => array(),
								'class' => array()
							),
							'option' => array(
								'value' => array(),
								'selected' => array()
							)
						) 
					); 
				?>
			</div>
		</div>
		<div class="col-lg-6 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'visit' => 'log' ) ) ); ?>"><?php esc_html_e( 'Log template', 'mycred' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'visit' => 'log' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'visit' => 'log' ) ) ); ?>" value="<?php echo esc_attr( $prefs['visit']['log'] ); ?>" class="form-control" />
				<span class="description"><?php echo wp_kses_post( $this->available_template_tags( array( 'general' ) ) ); ?></span>
			</div>
		</div>
	</div>
</div>
<div class="hook-instance mycred-ref-signups-card<?php echo $override_active ? ' mycred-ref-overridden' : ''; ?>">
	<h3><?php esc_html_e( 'Referring Signups', 'mycred' ); ?></h3>
	<div class="mycred-ref-override-note"<?php echo $override_active ? '' : ' style="display:none;"'; ?>>
		<?php esc_html_e( 'Overridden by Milestone bonuses. Your values below are kept and will apply again when Milestone bonuses are turned off.', 'mycred' ); ?>
	</div>

	<?php if ( get_option( 'users_can_register' ) ) : ?>

	<div class="row mycred-ref-signups-fields">
		<div class="col-lg-2 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'signup' => 'creds' ) ) ); ?>"><?php echo esc_html( $this->core->plural() ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'signup' => 'creds' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'signup' => 'creds' ) ) ); ?>" value="<?php echo esc_attr( $this->core->number( $prefs['signup']['creds'] ) ); ?>" class="form-control" />
			</div>
		</div>
		<div class="col-lg-4 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'signup', 'limit' ) ) ); ?>"><?php esc_html_e( 'Limit', 'mycred' ); ?></label>
				<?php echo wp_kses(
						$this->hook_limit_setting( $this->field_name( array( 'signup', 'limit' ) ), $this->field_id( array( 'signup', 'limit' ) ), $prefs['signup']['limit'] ),
						array(
							'div' => array(
								'class' => array()
							),
							'input' => array(
								'type' => array(),
								'size' => array(),
								'class' => array(),
								'name' => array(),
								'id' => array(),
								'value' => array()
							),
							'select' => array(
								'name' => array(),
								'id' => array(),
								'class' => array()
							),
							'option' => array(
								'value' => array(),
								'selected' => array()
							)
						) 
					); 
				?>
			</div>
		</div>
		<div class="col-lg-6 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'signup' => 'log' ) ) ); ?>"><?php esc_html_e( 'Log template', 'mycred' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'signup' => 'log' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'signup' => 'log' ) ) ); ?>" value="<?php echo esc_attr( $prefs['signup']['log'] ); ?>" class="form-control" />
				<span class="description"><?php echo wp_kses_post( $this->available_template_tags( array( 'general' ), '%user_name%' ) ); ?></span>
			</div>
		</div>
    </div>
	
	<?php do_action( 'mycred_after_referring_signups', $this, $prefs ); ?>

	<?php else : ?>

	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<p>Registrations are disabled.</p>
			<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'signup' => 'creds' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['signup']['creds'] ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'signup' => 'limit' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['signup']['limit'] ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'signup' => 'log' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['signup']['log'] ); ?>" />
		</div>
	</div>

	<?php endif; ?>

</div>
<?php if ( $woo_active ) : ?>
<div class="hook-instance mycred-ref-counting-card">
	<h3><?php esc_html_e( 'Referral Counting', 'mycred' ); ?></h3>
	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'counting', 'shown' ) ) ); ?>" value="1" />
				<div class="mycred-toggle-wrapper">
					<label class="mycred-toggle" for="<?php echo esc_attr( $this->field_id( array( 'counting', 'mode' ) ) ); ?>">
						<input type="checkbox" class="mycred-ref-counting-toggle" name="<?php echo esc_attr( $this->field_name( array( 'counting', 'mode' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'counting', 'mode' ) ) ); ?>" value="order" <?php checked( $counting_mode, 'order' ); ?> />
						<span class="slider round"></span>
					</label>
					<label for="<?php echo esc_attr( $this->field_id( array( 'counting', 'mode' ) ) ); ?>"><?php esc_html_e( 'Referral counts when friend places order', 'mycred' ); ?></label>
				</div>
				<span class="description mycred-ref-counting-desc">
					<?php
					printf(
						/* translators: 1: comma-separated order status labels, 2: Change link */
						wp_kses_post( __( 'Counted order statuses: %1$s. %2$s', 'mycred' ) ),
						'<strong>' . esc_html( implode( ', ', $this->get_counted_order_status_labels() ) ) . '</strong>',
						'<a href="' . esc_url( $this->get_woocommerce_settings_url() ) . '">' . esc_html__( 'Change', 'mycred' ) . '</a>'
					);
					?>
				</span>
			</div>
		</div>
	</div>
</div>
<?php elseif ( 'order' === $counting_mode ) : ?>
<div class="hook-instance mycred-ref-counting-paused">
	<div class="mycred-ref-notice mycred-ref-notice-info">
		<?php esc_html_e( 'Order-based referral counting is paused because WooCommerce or the myCred WooCommerce add-on is inactive. Referrals currently count at signup. Your saved setting is kept and will resume when both are active.', 'mycred' ); ?>
	</div>
</div>
<?php endif; ?>
<div class="hook-instance">
	<h3><?php esc_html_e( 'Referral Links', 'mycred' ); ?></h3>
	<div class="row">
		<div class="col-lg-12 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'setup' => 'links' ) ) ); ?>-numeric"><input type="radio" name="<?php echo esc_attr( $this->field_name( array( 'setup' => 'links' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'setup' => 'links' ) ) ); ?>-numeric" <?php checked( $prefs['setup']['links'], 'numeric' ); ?> value="numeric" /> <?php esc_html_e( 'Assign numeric referral IDs to each user.', 'mycred' ); ?></label>
				<span class="description"><?php printf( '%s: %s', esc_html__( 'Example', 'mycred' ), esc_url( add_query_arg( array( $this->ref_key => 1 ), home_url( '/' ) ) ) ); ?></span>
			</div>
		</div>
		<div class="col-lg-12 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'setup' => 'links' ) ) ); ?>-username"><input type="radio" name="<?php echo esc_attr( $this->field_name( array( 'setup' => 'links' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'setup' => 'links' ) ) ); ?>-username" <?php checked( $prefs['setup']['links'], 'username' ); ?> value="username" /> <?php esc_html_e( 'Assign usernames as IDs for each user.', 'mycred' ); ?></label>
				<span class="description"><?php printf( '%s: %s', esc_html__( 'Example', 'mycred' ), esc_url( add_query_arg( array( $this->ref_key => 'john+doe' ), home_url( '/' ) ) ) ); ?></span>
			</div>
		</div>
	</div>
	<div class="row">
		<div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'setup' => 'IP' ) ) ); ?>"><?php esc_html_e( 'IP Limit', 'mycred' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'setup' => 'IP' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'setup' => 'IP' ) ) ); ?>" value="<?php echo absint( $prefs['setup']['IP'] ); ?>" class="form-control" />
				<span class="description"><?php echo wp_kses_post( $this->core->template_tags_general( __( 'The number of times each IP address grants %_plural%. Use zero for unlimited.', 'mycred' ) ) ); ?></span>
			</div>
		</div>
		<div class="col-lg-6 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label><?php esc_html_e( 'Available Shortcodes', 'mycred' ); ?></label>
				<p class="form-control-static"><a href="http://codex.mycred.me/shortcodes/mycred_affiliate_link/" target="_blank">[mycred_affiliate_link]</a> <a href="http://codex.mycred.me/shortcodes/mycred_affiliate_id/" target="_blank">[mycred_affiliate_id]</a></p>
			</div>
		</div>
	</div>
</div>

<?php
$tier_base_name   = $this->field_name( array( 'advanced', 'tiered', 'signup' ) );
$override_signup  = __( 'While enabled with at least one active range, per-signup points and the Limit are turned off. Visitor points still work.', 'mycred' );
$override_order   = __( 'While enabled with at least one active range, per-first-order points and the Limit are turned off. Visitor points still work.', 'mycred' );
?>
<div class="hook-instance mycred-ref-milestones-card">
	<h3><?php esc_html_e( 'Milestone bonuses', 'mycred' ); ?></h3>
	<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'advanced', 'tiered', 'shown' ) ) ); ?>" value="1" />
	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<div class="mycred-toggle-wrapper">
					<label class="mycred-toggle" for="<?php echo esc_attr( $this->field_id( array( 'advanced', 'tiered', 'enabled' ) ) ); ?>">
						<input type="checkbox" class="mycred-ref-tiered-toggle" name="<?php echo esc_attr( $this->field_name( array( 'advanced', 'tiered', 'enabled' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'advanced', 'tiered', 'enabled' ) ) ); ?>" value="1" <?php checked( $tiered_enabled, 1 ); ?> />
						<span class="slider round"></span>
					</label>
					<label for="<?php echo esc_attr( $this->field_id( array( 'advanced', 'tiered', 'enabled' ) ) ); ?>"><?php esc_html_e( 'Enable milestone bonuses', 'mycred' ); ?></label>
				</div>
				<span class="description mycred-ref-milestones-mode-note" data-text-signup="<?php echo esc_attr( $override_signup ); ?>" data-text-order="<?php echo esc_attr( $override_order ); ?>">
					<?php echo esc_html( $effective_order ? $override_order : $override_signup ); ?>
				</span>
			</div>
		</div>
	</div>

	<?php if ( ! empty( $invalid_messages ) && is_array( $invalid_messages ) ) : ?>
	<div class="mycred-ref-notice mycred-ref-notice-warning">
		<strong><?php esc_html_e( 'Some milestone rows were saved off:', 'mycred' ); ?></strong>
		<ul>
			<?php foreach ( $invalid_messages as $msg ) : ?>
			<li><?php echo esc_html( $msg ); ?></li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php endif; ?>

	<div class="mycred-ref-tier-error-box" style="display:none;" role="alert"></div>

	<div class="mycred-ref-tier-rows" data-base-name="<?php echo esc_attr( $tier_base_name ); ?>" data-next-index="<?php echo esc_attr( count( $tiered_rows ) ); ?>">
		<?php foreach ( $tiered_rows as $idx => $row ) :
			$row_from    = isset( $row['from'] ) ? (int) $row['from'] : '';
			$row_to      = isset( $row['to'] ) ? (int) $row['to'] : '';
			$row_reward  = isset( $row['reward'] ) ? $row['reward'] : '';
			$row_enabled = ! empty( $row['enabled'] ) ? 1 : 0;
			$row_added   = ! empty( $row['added'] ) ? absint( $row['added'] ) : 0;
			$row_summary = $this->format_tier_summary( $row );
		?>
		<div class="mycred-ref-tier-row">
			<div class="mycred-ref-tier-fields">
				<div class="mycred-ref-tier-col">
					<label><?php esc_html_e( 'From', 'mycred' ); ?></label>
					<input type="number" min="1" step="1" class="form-control mycred-ref-tier-from" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][from]' ); ?>" value="<?php echo esc_attr( $row_from ); ?>" />
				</div>
				<div class="mycred-ref-tier-col">
					<label><?php esc_html_e( 'To', 'mycred' ); ?></label>
					<input type="number" min="1" step="1" class="form-control mycred-ref-tier-to" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][to]' ); ?>" value="<?php echo esc_attr( $row_to ); ?>" />
				</div>
				<div class="mycred-ref-tier-col mycred-ref-tier-col-reward">
					<label><?php echo esc_html( sprintf( __( 'Bonus (%s)', 'mycred' ), $this->core->plural() ) ); ?></label>
					<input type="number" min="0" step="any" class="form-control mycred-ref-tier-reward" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][reward]' ); ?>" value="<?php echo esc_attr( $row_reward ); ?>" />
				</div>
				<div class="mycred-ref-tier-col mycred-ref-tier-col-toggle">
					<label><?php esc_html_e( 'Active', 'mycred' ); ?></label>
					<label class="mycred-toggle">
						<input type="checkbox" class="mycred-ref-tier-enabled" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][enabled]' ); ?>" value="1" <?php checked( $row_enabled, 1 ); ?> />
						<span class="slider round"></span>
					</label>
				</div>
				<div class="mycred-ref-tier-col mycred-ref-tier-col-remove">
					<button type="button" class="mycred-remove-specific-hook mycred-ref-remove-tier" title="<?php esc_attr_e( 'Remove milestone', 'mycred' ); ?>">&times;</button>
				</div>
			</div>
			<?php if ( $row_added > 0 ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][added]' ); ?>" value="<?php echo esc_attr( $row_added ); ?>" />
			<?php endif; ?>
			<?php if ( ! empty( $row['retro'] ) ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][retro]' ); ?>" value="1" />
			<?php endif; ?>
			<?php if ( ! empty( $row['eq'] ) ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $tier_base_name . '[' . $idx . '][eq]' ); ?>" value="1" />
			<?php endif; ?>
			<div class="mycred-ref-tier-summary"><?php echo esc_html( $row_summary ); ?></div>
			<div class="mycred-ref-tier-row-error" style="display:none;"></div>
		</div>
		<?php endforeach; ?>
	</div>

	<div class="mycred-ref-tier-actions">
		<button type="button" class="mycred-add-specific-hook mycred-ref-add-tier"><?php esc_html_e( 'Add milestone', 'mycred' ); ?></button>
		<span class="description"><?php esc_html_e( 'Set From and To to the same number to pay once.', 'mycred' ); ?></span>
	</div>

	<div class="row mycred-ref-tier-log-row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'advanced', 'tiered', 'log' ) ) ); ?>"><?php esc_html_e( 'Milestone log template', 'mycred' ); ?></label>
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'advanced', 'tiered', 'log' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'advanced', 'tiered', 'log' ) ) ); ?>" value="<?php echo esc_attr( $tiered_log ); ?>" class="form-control" />
				<span class="description"><?php echo wp_kses_post( $this->available_template_tags( array( 'general' ) ) ); ?></span>
			</div>
		</div>
	</div>
</div>

<?php if ( function_exists( 'bp_is_active' ) && bp_is_active( 'xprofile' ) ) : ?>
<div class="hook-instance">
	<h3><?php esc_html_e( 'BuddyPress Profile', 'mycred' ); ?></h3>
	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<div class="checkbox">
					<label for="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'profile' ) ) ); ?>"><input type="checkbox" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'profile' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'profile' ) ) ); ?>"<?php checked( $prefs['buddypress']['profile'], 1 ); ?> value="1" /> <?php esc_html_e( 'Insert referral link in users profiles', 'mycred' ); ?></label>
				</div>
			</div>
		</div>
	</div>
	<?php if ( function_exists( 'bp_get_members_invitations_allowed' ) && bp_get_members_invitations_allowed() ) : ?>
	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<div class="checkbox">
					<label for="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'invite' ) ) ); ?>"><input type="checkbox" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'invite' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'invite' ) ) ); ?>"<?php checked( $prefs['buddypress']['invite'], 1 ); ?> value="1" /> <?php esc_html_e( 'Insert referral code in invite link', 'mycred' ); ?></label>
				</div>
			</div>
		</div>
	</div>
	<?php endif; ?>
	<div class="row">
		<div class="col-lg-8 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label><?php esc_html_e( 'Title', 'mycred' ); ?></label><br />
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'title' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'title' ) ) ); ?>" value="<?php echo esc_attr( $prefs['buddypress']['title'] ); ?>" class="form-control" />
				<span class="description"><?php esc_html_e( 'Leave empty to hide.', 'mycred' ); ?></span>
			</div>
		</div>
		<div class="col-lg-4 col-md-6 col-sm-12 col-xs-12">
			<div class="form-group">
				<label><?php esc_html_e( 'Profile Positioning', 'mycred' ); ?></label><br />
				<input type="text" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'priority' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'priority' ) ) ); ?>" value="<?php echo absint( $prefs['buddypress']['priority'] ); ?>" class="form-control" />
				<span class="description"><?php esc_html_e( 'You can move around the referral link on your users profile by changing the position. Increase to move up, decrease to move down.', 'mycred' ); ?></span>
			</div>
		</div>
	</div>
	<div class="row">
		<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12">
			<div class="form-group">
				<label for="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'desc' ) ) ); ?>"><?php esc_html_e( 'Description', 'mycred' ); ?></label>
				<span class="description"><?php esc_html_e( 'Optional description to insert under the link.', 'mycred' ); ?></span>
				<textarea name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'desc' ) ) ); ?>" id="<?php echo esc_attr( $this->field_id( array( 'buddypress' => 'desc' ) ) ); ?>" class="form-control" rows="5" cols="30"><?php echo esc_attr( $prefs['buddypress']['desc'] ); ?></textarea>
			</div>
		</div>
	</div>
</div>
<?php else : ?>
<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'profile' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['buddypress']['profile'] ); ?>" />
<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'title' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['buddypress']['title'] ); ?>" />
<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'desc' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['buddypress']['desc'] ); ?>" />
<input type="hidden" name="<?php echo esc_attr( $this->field_name( array( 'buddypress' => 'priority' ) ) ); ?>" value="<?php echo esc_attr( $this->defaults['buddypress']['priority'] ); ?>" />
<?php endif; ?>
<?php

			do_action( 'mycred_affiliate_prefs', $prefs, $this );

			echo '</div>';

		}

		/**
		 * Sanitise Preference
		 * @since 1.4
		 * @version 1.2
		 */
		function sanitise_preferences( $data ) {

			if ( ! is_array( $data ) ) {
				$data = array();
			}

			$stored = $this->get_stored_affiliate_prefs();

			if ( ! isset( $data['buddypress'] ) || ! is_array( $data['buddypress'] ) ) {
				$data['buddypress'] = array();
			}
			$data['buddypress']['profile'] = ( isset( $data['buddypress']['profile'] ) ) ? $data['buddypress']['profile'] : 0;

			if ( isset( $data['visit']['limit'] ) && isset( $data['visit']['limit_by'] ) ) {
				$limit = sanitize_text_field( $data['visit']['limit'] );
				if ( $limit == '' ) $limit = 0;
				$data['visit']['limit'] = $limit . '/' . $data['visit']['limit_by'];
				unset( $data['visit']['limit_by'] );
			}

			// Signup limit and derived signup.condition (none | limit).
			$allowed_periods = array( 'x', 'd', 'w', 'm', 't' );
			if ( isset( $data['signup']['limit'] ) && isset( $data['signup']['limit_by'] ) ) {
				$period = sanitize_key( $data['signup']['limit_by'] );
				if ( ! in_array( $period, $allowed_periods, true ) ) {
					$period = 'x';
				}

				if ( 'x' === $period ) {
					$data['signup']['limit'] = '0/x';
				} else {
					$limit_num = absint( sanitize_text_field( $data['signup']['limit'] ) );
					if ( $limit_num < 1 ) {
						$limit_num = 1;
					}
					$data['signup']['limit'] = $limit_num . '/' . $period;
				}
				unset( $data['signup']['limit_by'] );
			} elseif ( isset( $data['signup']['limit'] ) ) {
				$parts  = explode( '/', (string) $data['signup']['limit'] );
				$period = isset( $parts[1] ) ? sanitize_key( $parts[1] ) : 'x';
				if ( ! in_array( $period, $allowed_periods, true ) ) {
					$period = 'x';
				}

				if ( 'x' === $period ) {
					$data['signup']['limit'] = '0/x';
				} else {
					$limit_num               = max( 1, absint( $parts[0] ) );
					$data['signup']['limit'] = $limit_num . '/' . $period;
				}
			}

			$signup_limit_parts = isset( $data['signup']['limit'] ) ? explode( '/', (string) $data['signup']['limit'] ) : array( '0', 'x' );
			$signup_period      = isset( $signup_limit_parts[1] ) ? $signup_limit_parts[1] : 'x';
			$derived_condition  = ( '' !== $signup_period && 'x' !== $signup_period ) ? 'limit' : 'none';

			if ( isset( $data['signup']['condition'] ) ) {
				$posted_condition = sanitize_key( $data['signup']['condition'] );
				if ( 'limit' === $posted_condition && 'limit' === $derived_condition ) {
					$data['signup']['condition'] = 'limit';
				} elseif ( 'none' === $posted_condition || 'minimum' === $posted_condition ) {
					$data['signup']['condition'] = 'none';
				} else {
					$data['signup']['condition'] = $derived_condition;
				}
			} else {
				$data['signup']['condition'] = $derived_condition;
			}

			// Counting mode (WooCommerce-gated on UI; preserve saved value if form did not render it).
			$saved_mode      = ( isset( $stored['counting']['mode'] ) && 'order' === $stored['counting']['mode'] ) ? 'order' : 'signup';
			$posted_counting = ( isset( $data['counting'] ) && is_array( $data['counting'] ) ) ? $data['counting'] : array();
			$counting_shown  = ! empty( $posted_counting['shown'] );

			if ( array_key_exists( 'mode', $posted_counting ) ) {
				if ( is_array( $posted_counting['mode'] ) ) {
					$mode = in_array( 'order', $posted_counting['mode'], true ) ? 'order' : 'signup';
				} else {
					$mode = ( 'order' === sanitize_key( $posted_counting['mode'] ) ) ? 'order' : 'signup';
				}
			} elseif ( $counting_shown ) {
				$mode = 'signup';
			} else {
				$mode = $saved_mode;
			}
			$data['counting'] = array( 'mode' => $mode );

			// Milestone bonuses (advanced.tiered).
			$posted_tiered = ( isset( $data['advanced']['tiered'] ) && is_array( $data['advanced']['tiered'] ) ) ? $data['advanced']['tiered'] : null;
			$invalid_opt   = 'mycred_ref_tier_invalid_' . $this->mycred_type;

			if ( null === $posted_tiered ) {
				if ( isset( $stored['advanced']['tiered'] ) && is_array( $stored['advanced']['tiered'] ) ) {
					$data['advanced']['tiered'] = $stored['advanced']['tiered'];
				} else {
					$data['advanced']['tiered'] = $this->defaults['advanced']['tiered'];
				}
			} else {
				$tiered_enabled = ! empty( $posted_tiered['enabled'] ) ? 1 : 0;
				$default_log    = $this->defaults['advanced']['tiered']['log'];
				$tiered_log     = isset( $posted_tiered['log'] ) ? sanitize_text_field( wp_unslash( $posted_tiered['log'] ) ) : $default_log;
				if ( '' === trim( $tiered_log ) ) {
					$tiered_log = $default_log;
				}

				$saved_since = isset( $stored['advanced']['tiered']['since'] ) ? absint( $stored['advanced']['tiered']['since'] ) : 0;
				$since       = ( $tiered_enabled && 0 === $saved_since ) ? time() : $saved_since;

				$raw_rows    = ( isset( $posted_tiered['signup'] ) && is_array( $posted_tiered['signup'] ) ) ? $posted_tiered['signup'] : array();
				$parsed_rows = array();
				$orig_idx    = 0;

				foreach ( $raw_rows as $raw ) {
					if ( ! is_array( $raw ) ) {
						continue;
					}

					$from_raw   = isset( $raw['from'] ) ? trim( (string) $raw['from'] ) : '';
					$to_raw     = isset( $raw['to'] ) ? trim( (string) $raw['to'] ) : '';
					$reward_raw = isset( $raw['reward'] ) ? trim( (string) $raw['reward'] ) : '';

					// Skip completely blank rows.
					if ( '' === $from_raw && '' === $to_raw && '' === $reward_raw ) {
						continue;
					}

					$row = array(
						'from'      => (int) $from_raw,
						'to'        => (int) $to_raw,
						'reward'    => (float) $this->core->number( $reward_raw ),
						'enabled'   => ! empty( $raw['enabled'] ) ? 1 : 0,
						'added'     => ! empty( $raw['added'] ) ? absint( $raw['added'] ) : time(),
						'_orig_idx' => $orig_idx++
					);

					if ( ! empty( $raw['retro'] ) ) {
						$row['retro'] = 1;
					}
					if ( ! empty( $raw['eq'] ) ) {
						$row['eq'] = 1;
					}

					$parsed_rows[] = $row;
				}

				usort( $parsed_rows, function( $a, $b ) {
					if ( $a['from'] !== $b['from'] ) {
						return ( $a['from'] < $b['from'] ) ? -1 : 1;
					}
					if ( $a['to'] !== $b['to'] ) {
						return ( $a['to'] < $b['to'] ) ? -1 : 1;
					}
					return ( $a['_orig_idx'] < $b['_orig_idx'] ) ? -1 : 1;
				} );

				$accepted_ranges  = array();
				$invalid_messages = array();
				$clean_rows       = array();

				foreach ( $parsed_rows as $row ) {
					unset( $row['_orig_idx'] );

					if ( ! empty( $row['enabled'] ) ) {
						$err = $this->tier_row_error( $row );
						if ( '' !== $err ) {
							$row['enabled']     = 0;
							$invalid_messages[] = sprintf(
								/* translators: 1: from number, 2: to number, 3: validation error */
								__( 'Milestone row (#%1$d – #%2$d) was saved off: %3$s', 'mycred' ),
								$row['from'],
								$row['to'],
								$err
							);
						} else {
							$overlap = null;
							foreach ( $accepted_ranges as $acc ) {
								if ( $row['from'] <= $acc['to'] && $acc['from'] <= $row['to'] ) {
									$overlap = $acc;
									break;
								}
							}

							if ( null !== $overlap ) {
								$row['enabled']     = 0;
								$invalid_messages[] = sprintf(
									/* translators: 1: from, 2: to, 3: overlapping from, 4: overlapping to */
									__( 'Milestone range #%1$d – #%2$d was saved off because it overlaps with #%3$d – #%4$d.', 'mycred' ),
									$row['from'],
									$row['to'],
									$overlap['from'],
									$overlap['to']
								);
							} else {
								$accepted_ranges[] = array(
									'from' => $row['from'],
									'to'   => $row['to']
								);
							}
						}
					}

					$clean_rows[] = $row;
				}

				if ( ! empty( $invalid_messages ) ) {
					update_option( $invalid_opt, $invalid_messages, false );
				} else {
					delete_option( $invalid_opt );
				}

				$data['advanced']['tiered'] = array(
					'enabled' => $tiered_enabled,
					'log'     => $tiered_log,
					'since'   => $since,
					'signup'  => $clean_rows
				);
			}

			return apply_filters( 'mycred_affiliate_save_pref', $data );

		}

	}
endif;

/**
 * Load Referral Program
 * @since 1.5.3
 * @version 1.0
 */
if ( ! function_exists( 'mycred_load_referral_program' ) ) :
	function mycred_load_referral_program() {

		// BuddyPress: Hook into user activation
		if ( function_exists( 'buddypress' ) )
			add_action( 'bp_core_activated_user', 'mycred_detect_bp_user_activation' );

		// Logged in users do not get points
		if ( is_user_logged_in() && apply_filters( 'mycred_affiliate_allow_members', false ) === false ) return;

		// Points for visits
		add_action( 'template_redirect', 'mycred_detect_referred_visits' );
		add_action( 'login_init',        'mycred_detect_referred_visits' );

		// Points for signups
		add_action( 'user_register', 'mycred_detect_referred_signups' );

	}
endif;
add_action( 'mycred_init', 'mycred_load_referral_program', 90 );

/**
 * Detect Referred Visits
 * @since 1.5.3
 * @version 1.0.1
 */
if ( ! function_exists( 'mycred_detect_referred_visits' ) ) :
	function mycred_detect_referred_visits() {

		do_action( 'mycred_referred_visit' );

		$keys = apply_filters( 'mycred_referral_keys', array() );
		if ( ! empty( $keys ) ) {
			wp_redirect( remove_query_arg( $keys ), 301 );
			exit;
		}

	}
endif;

/**
 * Detect Referred Signups
 * @since 1.5.3
 * @version 1.0
 */
if ( ! function_exists( 'mycred_detect_referred_signups' ) ) :
	function mycred_detect_referred_signups( $new_user_id ) {

		do_action( 'mycred_referred_signup', $new_user_id );

	}
endif;

/**
 * Detect Referred BP User Activation
 * @since 1.5.3
 * @version 1.0
 */
if ( ! function_exists( 'mycred_detect_bp_user_activation' ) ) :
	function mycred_detect_bp_user_activation( $user_id ) {

		do_action( 'mycred_bp_user_activated', $user_id );

	}
endif;

if ( ! function_exists( 'copy_ref_link' ) ) :
	function copy_ref_link() {?>
		<script>
			function copy_to_clipBoard(btn) {
				var copyText = btn.previousSibling;
				copyText.select();
				document.execCommand("copy");
			}
		</script>
		<?php
	}
endif;

/**
 * Admin CSS and JS for Referral Hook settings (counting toggle, signup override, milestone rows).
 */
if ( ! function_exists( 'mycred_referral_hook_admin_assets' ) ) :
	function mycred_referral_hook_admin_assets() {
		static $printed = false;
		if ( $printed ) {
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$hooks_slug    = defined( 'MYCRED_SLUG' ) ? MYCRED_SLUG . '-hooks' : 'mycred-hooks';
		$is_hooks_page = ( function_exists( 'wp_script_is' ) && ( wp_script_is( 'mycred-hooks', 'enqueued' ) || wp_script_is( 'mycred-widgets', 'enqueued' ) ) )
			|| $page === $hooks_slug
			|| ( '' !== $page && false !== strpos( $page, 'hooks' ) );

		if ( ! $is_hooks_page ) {
			return;
		}

		$printed = true;

		$i18n = array(
			'fromLabel'       => __( 'From', 'mycred' ),
			'toLabel'         => __( 'To', 'mycred' ),
			'bonusLabel'      => __( 'Bonus', 'mycred' ),
			'activeLabel'     => __( 'Active', 'mycred' ),
			'onLabel'         => __( 'On', 'mycred' ),
			'removeTitle'     => __( 'Remove milestone', 'mycred' ),
			'errFrom'         => __( 'From must be at least 1.', 'mycred' ),
			'errTo'           => __( 'To must be greater than or equal to From.', 'mycred' ),
			'errBonus'        => __( 'Bonus must be greater than 0.', 'mycred' ),
			'errOverlap'      => __( 'Overlaps with enabled range #{a} – #{b}.', 'mycred' ),
			'errBoxHeading'   => __( 'Fix milestone errors before saving:', 'mycred' ),
			'summarySingle'   => __( 'Pays {reward} {label} on referral #{from} (1 payout).', 'mycred' ),
			'summaryRange'    => __( 'Pays {reward} {label} on each referral #{from} to #{to} ({payouts} payouts, up to {total} {label}).', 'mycred' ),
		);
		?>
		<style>
			.mycred-ref-prefs-root .mycred-toggle-wrapper {
				display: inline-flex !important;
				align-items: center;
				gap: 10px;
				flex-wrap: wrap;
			}
			.mycred-ref-prefs-root .mycred-toggle-wrapper > label:not(.mycred-toggle) {
				display: inline !important;
				margin: 0 !important;
				font-weight: 600;
				cursor: pointer;
			}
			.mycred-ref-prefs-root label.mycred-toggle {
				position: relative !important;
				display: inline-block !important;
				width: 36px !important;
				height: 20px !important;
				min-width: 36px !important;
				margin: 0 !important;
				padding: 0 !important;
				font-size: 0 !important;
				line-height: 0 !important;
				flex-shrink: 0;
				overflow: visible !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle input[type="checkbox"],
			.hook-settings-rendered label.mycred-toggle input[type="checkbox"] {
				position: absolute !important;
				top: 0 !important;
				left: 0 !important;
				width: 36px !important;
				height: 20px !important;
				min-width: 36px !important;
				min-height: 20px !important;
				margin: 0 !important;
				padding: 0 !important;
				opacity: 0 !important;
				z-index: 2 !important;
				cursor: pointer !important;
				border: none !important;
				background: transparent !important;
				box-shadow: none !important;
				appearance: none !important;
				-webkit-appearance: none !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle input[type="checkbox"]::before,
			.mycred-ref-prefs-root label.mycred-toggle input[type="checkbox"]::after,
			.hook-settings-rendered label.mycred-toggle input[type="checkbox"]::before,
			.hook-settings-rendered label.mycred-toggle input[type="checkbox"]::after {
				display: none !important;
				content: none !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle .slider,
			.hook-settings-rendered label.mycred-toggle .slider {
				display: block !important;
				position: absolute !important;
				top: 0 !important;
				left: 0 !important;
				width: 36px !important;
				height: 20px !important;
				background-color: var(--mycred-switch-track-off, #e6e0f5) !important;
				border: none !important;
				border-radius: 10px !important;
				cursor: pointer !important;
				box-sizing: border-box !important;
				transition: background-color 0.2s ease !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle .slider:before,
			.hook-settings-rendered label.mycred-toggle .slider:before {
				content: "" !important;
				display: block !important;
				position: absolute !important;
				height: 14px !important;
				width: 14px !important;
				left: 3px !important;
				top: 3px !important;
				background-color: #fff !important;
				border-radius: 50% !important;
				box-shadow: 0 1px 3px rgba(45, 21, 114, 0.12) !important;
				transform: none !important;
				transition: left 0.2s ease, background-color 0.2s ease !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle input:checked + .slider,
			.hook-settings-rendered label.mycred-toggle input:checked + .slider {
				background-color: var(--mycred-primary-light, #ebe4ff) !important;
				border: none !important;
			}
			.mycred-ref-prefs-root label.mycred-toggle input:checked + .slider:before,
			.hook-settings-rendered label.mycred-toggle input:checked + .slider:before {
				left: 19px !important;
				background-color: var(--mycred-configure, #8559ff) !important;
				transform: none !important;
			}
			.mycred-ref-prefs-root .mycred-ref-counting-desc {
				display: block;
				margin-top: 4px;
			}
			.mycred-ref-prefs-root .mycred-ref-notice {
				padding: 10px 12px;
				border-radius: 6px;
				margin: 10px 0 14px;
				font-size: 13px;
				line-height: 1.5;
			}
			.mycred-ref-prefs-root .mycred-ref-notice-info {
				background: #f0f6fc;
				border: 1px solid #72aee6;
				color: #1d2327;
			}
			.mycred-ref-prefs-root .mycred-ref-notice-warning {
				background: #fcf9e8;
				border: 1px solid #dba617;
				color: #3c3c3c;
			}
			.mycred-ref-prefs-root .mycred-ref-notice-warning ul {
				margin: 6px 0 0 18px;
				list-style: disc;
			}
			.mycred-ref-prefs-root .mycred-ref-override-note {
				background: #f6f7f7;
				border: 1px solid #dcdcde;
				color: #50575e;
				border-radius: 6px;
				padding: 8px 12px;
				margin: 0 0 14px;
				font-size: 13px;
			}
			.mycred-ref-prefs-root .mycred-ref-signups-card.mycred-ref-overridden .mycred-ref-signups-fields {
				opacity: 0.45;
				pointer-events: none;
				user-select: none;
			}
			.mycred-ref-prefs-root .mycred-ref-milestones-mode-note {
				display: block;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-error-box {
				background: #fcf0f1;
				border: 1px solid #d63638;
				color: #8a2424;
				border-radius: 6px;
				padding: 10px 12px;
				margin: 10px 0 14px;
				font-size: 13px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-error-box ul {
				margin: 6px 0 0 18px;
				list-style: disc;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-row {
				border: 1px solid #e2e4e7;
				border-radius: 8px;
				padding: 12px;
				margin-bottom: 10px;
				background: #fafafa;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-row.is-invalid {
				border-color: #d63638;
				background: #fff8f8;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-fields {
				display: flex;
				flex-wrap: wrap;
				align-items: flex-end;
				gap: 10px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-col {
				flex: 1 1 90px;
				min-width: 80px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-col-reward {
				flex: 1.4 1 120px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-col-toggle {
				flex: 0 0 auto;
				min-width: 68px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-col-toggle .mycred-toggle {
				margin-top: 6px !important;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-col-remove {
				flex: 0 0 auto;
				min-width: auto;
			}
			.mycred-ref-prefs-root .mycred-ref-remove-tier {
				min-height: 38px;
				padding: 0 12px;
				line-height: 1;
				font-size: 16px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-summary {
				margin-top: 8px;
				font-size: 12.5px;
				color: #50575e;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-row-error {
				margin-top: 6px;
				font-size: 12.5px;
				font-weight: 600;
				color: #d63638;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-actions {
				display: flex;
				align-items: center;
				flex-wrap: wrap;
				gap: 12px;
				margin: 12px 0 18px;
			}
			.mycred-ref-prefs-root .mycred-ref-tier-log-row {
				margin-top: 4px;
			}
		</style>
		<script>
		(function() {
			var I18N = <?php echo wp_json_encode( $i18n ); ?>;

			function escHtml(str) {
				return String(str)
					.replace(/&/g, '&amp;')
					.replace(/</g, '&lt;')
					.replace(/>/g, '&gt;')
					.replace(/"/g, '&quot;');
			}

			function formatNumber(n) {
				if (!isFinite(n)) return '';
				var rounded = Math.round(n * 10000) / 10000;
				return String(rounded);
			}

			function parseStrictInt(val) {
				var s = String(val == null ? '' : val).trim();
				if (!/^-?\d+$/.test(s)) return NaN;
				return parseInt(s, 10);
			}

			function getCardContainer(root) {
				return root.closest('.MuiPaper-root, .widget-inside, form') || root.parentElement;
			}

			function findSaveButtons(root) {
				var container = getCardContainer(root);
				if (!container) return [];
				var btns = container.querySelectorAll('button, input[type="submit"]');
				var matches = [];
				for (var i = 0; i < btns.length; i++) {
					var b = btns[i];
					if (b.closest('.mycred-ref-prefs-root')) continue;
					var label = (b.textContent || b.value || '').trim();
					if (
						b.classList.contains('widget-control-save') ||
						b.classList.contains('MuiButton-contained') ||
						/update settings|^save$/i.test(label)
					) {
						matches.push(b);
					}
				}
				return matches;
			}

			function syncSaveButtons(root, valid) {
				var btns = findSaveButtons(root);
				for (var i = 0; i < btns.length; i++) {
					var b = btns[i];
					if (b.classList.contains('widget-control-save')) {
						b.disabled = !valid;
					}
					if (!valid) {
						b.setAttribute('aria-disabled', 'true');
						b.setAttribute('data-mycred-ref-blocked', '1');
						b.style.opacity = '0.5';
						b.style.cursor = 'not-allowed';
					} else {
						b.removeAttribute('aria-disabled');
						b.removeAttribute('data-mycred-ref-blocked');
						b.style.opacity = '';
						b.style.cursor = '';
					}
				}
			}

			function refreshRoot(root) {
				if (!root) return true;

				var pointLabel = root.getAttribute('data-point-label') || 'Points';
				var wooActive = root.getAttribute('data-woo-active') === '1';
				var countingToggle = root.querySelector('.mycred-ref-counting-toggle');
				var modeNote = root.querySelector('.mycred-ref-milestones-mode-note');

				if (modeNote) {
					var isOrder = wooActive && countingToggle && countingToggle.checked;
					var modeText = isOrder
						? modeNote.getAttribute('data-text-order')
						: modeNote.getAttribute('data-text-signup');
					if (modeText) {
						modeNote.textContent = modeText;
					}
				}

				var masterToggle = root.querySelector('.mycred-ref-tiered-toggle');
				var rows = root.querySelectorAll('.mycred-ref-tier-row');
				var errorBox = root.querySelector('.mycred-ref-tier-error-box');
				var signupsCard = root.querySelector('.mycred-ref-signups-card');
				var overrideNote = root.querySelector('.mycred-ref-override-note');

				var parsed = [];
				var errors = [];

				for (var i = 0; i < rows.length; i++) {
					var rowEl = rows[i];
					var fromEl = rowEl.querySelector('.mycred-ref-tier-from');
					var toEl = rowEl.querySelector('.mycred-ref-tier-to');
					var rewardEl = rowEl.querySelector('.mycred-ref-tier-reward');
					var enabledEl = rowEl.querySelector('.mycred-ref-tier-enabled');
					var summaryEl = rowEl.querySelector('.mycred-ref-tier-summary');
					var rowErrEl = rowEl.querySelector('.mycred-ref-tier-row-error');

					var fromVal = parseStrictInt(fromEl ? fromEl.value : '');
					var toVal = parseStrictInt(toEl ? toEl.value : '');
					var rewardVal = parseFloat(rewardEl ? rewardEl.value : '');
					var enabled = !!(enabledEl && enabledEl.checked);

					var basicErr = '';
					if (isNaN(fromVal) || fromVal < 1) {
						basicErr = I18N.errFrom;
					} else if (isNaN(toVal) || toVal < fromVal) {
						basicErr = I18N.errTo;
					} else if (isNaN(rewardVal) || rewardVal <= 0) {
						basicErr = I18N.errBonus;
					}

					if (summaryEl) {
						if (!basicErr) {
							if (fromVal === toVal) {
								summaryEl.textContent = I18N.summarySingle
									.replace('{reward}', formatNumber(rewardVal))
									.replace('{label}', pointLabel)
									.replace('{from}', String(fromVal));
							} else {
								var payouts = (toVal - fromVal) + 1;
								var total = payouts * rewardVal;
								summaryEl.textContent = I18N.summaryRange
									.replace(/\{reward\}/g, formatNumber(rewardVal))
									.replace(/\{label\}/g, pointLabel)
									.replace('{from}', String(fromVal))
									.replace('{to}', String(toVal))
									.replace('{payouts}', String(payouts))
									.replace('{total}', formatNumber(total));
							}
						} else {
							summaryEl.textContent = '';
						}
					}

					parsed.push({
						idx: i,
						el: rowEl,
						errEl: rowErrEl,
						from: fromVal,
						to: toVal,
						reward: rewardVal,
						enabled: enabled,
						error: enabled ? basicErr : ''
					});
				}

				// Overlap check across enabled rows that passed basic validation.
				var validEnabledForOverlap = parsed.filter(function(item) {
					return item.enabled && !item.error;
				});
				validEnabledForOverlap.sort(function(a, b) {
					if (a.from !== b.from) return a.from - b.from;
					if (a.to !== b.to) return a.to - b.to;
					return a.idx - b.idx;
				});

				var accepted = [];
				for (var j = 0; j < validEnabledForOverlap.length; j++) {
					var cur = validEnabledForOverlap[j];
					var overlapWith = null;
					for (var k = 0; k < accepted.length; k++) {
						if (cur.from <= accepted[k].to && accepted[k].from <= cur.to) {
							overlapWith = accepted[k];
							break;
						}
					}
					if (overlapWith) {
						cur.error = I18N.errOverlap
							.replace('{a}', String(overlapWith.from))
							.replace('{b}', String(overlapWith.to));
					} else {
						accepted.push(cur);
					}
				}

				var validEnabledCount = 0;
				for (var m = 0; m < parsed.length; m++) {
					var item = parsed[m];
					if (item.error) {
						item.el.classList.add('is-invalid');
						if (item.errEl) {
							item.errEl.textContent = item.error;
							item.errEl.style.display = 'block';
						}
						errors.push('Row ' + (item.idx + 1) + ': ' + item.error);
					} else {
						item.el.classList.remove('is-invalid');
						if (item.errEl) {
							item.errEl.textContent = '';
							item.errEl.style.display = 'none';
						}
						if (item.enabled) {
							validEnabledCount++;
						}
					}
				}

				var isValid = errors.length === 0;

				if (errorBox) {
					if (!isValid) {
						var html = '<strong>' + escHtml(I18N.errBoxHeading) + '</strong><ul>';
						for (var e = 0; e < errors.length; e++) {
							html += '<li>' + escHtml(errors[e]) + '</li>';
						}
						html += '</ul>';
						errorBox.innerHTML = html;
						errorBox.style.display = 'block';
					} else {
						errorBox.innerHTML = '';
						errorBox.style.display = 'none';
					}
				}

				var overrideActive = !!(masterToggle && masterToggle.checked && validEnabledCount > 0);
				if (signupsCard) {
					signupsCard.classList.toggle('mycred-ref-overridden', overrideActive);
				}
				if (overrideNote) {
					overrideNote.style.display = overrideActive ? 'block' : 'none';
				}

				syncSaveButtons(root, isValid);
				return isValid;
			}

			function buildRowHtml(baseName, idx, fromVal, toVal, rewardVal, pointLabel) {
				return '' +
					'<div class="mycred-ref-tier-row">' +
						'<div class="mycred-ref-tier-fields">' +
							'<div class="mycred-ref-tier-col">' +
								'<label>' + escHtml(I18N.fromLabel) + '</label>' +
								'<input type="number" min="1" step="1" class="form-control mycred-ref-tier-from" name="' + escHtml(baseName + '[' + idx + '][from]') + '" value="' + escHtml(fromVal) + '" />' +
							'</div>' +
							'<div class="mycred-ref-tier-col">' +
								'<label>' + escHtml(I18N.toLabel) + '</label>' +
								'<input type="number" min="1" step="1" class="form-control mycred-ref-tier-to" name="' + escHtml(baseName + '[' + idx + '][to]') + '" value="' + escHtml(toVal) + '" />' +
							'</div>' +
							'<div class="mycred-ref-tier-col mycred-ref-tier-col-reward">' +
								'<label>' + escHtml(I18N.bonusLabel + ' (' + pointLabel + ')') + '</label>' +
								'<input type="number" min="0" step="any" class="form-control mycred-ref-tier-reward" name="' + escHtml(baseName + '[' + idx + '][reward]') + '" value="' + escHtml(rewardVal) + '" />' +
							'</div>' +
							'<div class="mycred-ref-tier-col mycred-ref-tier-col-toggle">' +
								'<label>' + escHtml(I18N.activeLabel) + '</label>' +
								'<label class="mycred-toggle">' +
									'<input type="checkbox" class="mycred-ref-tier-enabled" name="' + escHtml(baseName + '[' + idx + '][enabled]') + '" value="1" checked="checked" />' +
									'<span class="slider round"></span>' +
								'</label>' +
							'</div>' +
							'<div class="mycred-ref-tier-col mycred-ref-tier-col-remove">' +
								'<button type="button" class="mycred-remove-specific-hook mycred-ref-remove-tier" title="' + escHtml(I18N.removeTitle) + '">&times;</button>' +
							'</div>' +
						'</div>' +
						'<div class="mycred-ref-tier-summary"></div>' +
						'<div class="mycred-ref-tier-row-error" style="display:none;"></div>' +
					'</div>';
			}

			function scanAllRoots() {
				var roots = document.querySelectorAll('.mycred-ref-prefs-root');
				for (var i = 0; i < roots.length; i++) {
					refreshRoot(roots[i]);
				}
			}

			document.addEventListener('change', function(e) {
				var target = e.target;
				if (!target || !target.closest) return;
				var root = target.closest('.mycred-ref-prefs-root');
				if (!root) return;

				if (
					target.classList.contains('mycred-ref-counting-toggle') ||
					target.classList.contains('mycred-ref-tiered-toggle') ||
					target.classList.contains('mycred-ref-tier-from') ||
					target.classList.contains('mycred-ref-tier-to') ||
					target.classList.contains('mycred-ref-tier-reward') ||
					target.classList.contains('mycred-ref-tier-enabled')
				) {
					refreshRoot(root);
				}
			});

			document.addEventListener('input', function(e) {
				var target = e.target;
				if (!target || !target.closest) return;
				var root = target.closest('.mycred-ref-prefs-root');
				if (!root) return;

				if (
					target.classList.contains('mycred-ref-tier-from') ||
					target.classList.contains('mycred-ref-tier-to') ||
					target.classList.contains('mycred-ref-tier-reward')
				) {
					refreshRoot(root);
				}
			});

			document.addEventListener('click', function(e) {
				var addBtn = e.target && e.target.closest ? e.target.closest('.mycred-ref-add-tier') : null;
				if (addBtn) {
					e.preventDefault();
					var root = addBtn.closest('.mycred-ref-prefs-root');
					if (!root) return;
					var rowsWrap = root.querySelector('.mycred-ref-tier-rows');
					if (!rowsWrap) return;

					var baseName = rowsWrap.getAttribute('data-base-name') || '';
					var nextIdx = parseInt(rowsWrap.getAttribute('data-next-index') || '0', 10);
					if (isNaN(nextIdx)) nextIdx = 0;
					rowsWrap.setAttribute('data-next-index', String(nextIdx + 1));

					var maxTo = 0;
					var toInputs = rowsWrap.querySelectorAll('.mycred-ref-tier-to');
					for (var i = 0; i < toInputs.length; i++) {
						var v = parseStrictInt(toInputs[i].value);
						if (!isNaN(v) && v > maxTo) maxTo = v;
					}
					var nextNum = maxTo > 0 ? maxTo + 1 : 1;
					var pointLabel = root.getAttribute('data-point-label') || 'Points';

					rowsWrap.insertAdjacentHTML('beforeend', buildRowHtml(baseName, nextIdx, nextNum, nextNum, 10, pointLabel));
					refreshRoot(root);
					return;
				}

				var removeBtn = e.target && e.target.closest ? e.target.closest('.mycred-ref-remove-tier') : null;
				if (removeBtn) {
					e.preventDefault();
					var row = removeBtn.closest('.mycred-ref-tier-row');
					var root2 = removeBtn.closest('.mycred-ref-prefs-root');
					if (row && row.parentNode) {
						row.parentNode.removeChild(row);
					}
					if (root2) {
						refreshRoot(root2);
					}
				}
			});

			// Capture-phase save interception for both React Hooks SettingsView and classic Hooks page.
			document.addEventListener('click', function(e) {
				var btn = e.target && e.target.closest ? e.target.closest('button, input[type="submit"]') : null;
				if (!btn || btn.closest('.mycred-ref-prefs-root')) return;

				var container = btn.closest('.MuiPaper-root, .widget-inside, form');
				if (!container) return;

				var root = container.querySelector('.mycred-ref-prefs-root');
				if (!root) return;

				var label = (btn.textContent || btn.value || '').trim();
				var isSave = btn.classList.contains('widget-control-save') ||
					btn.classList.contains('MuiButton-contained') ||
					/update settings|^save$/i.test(label);
				if (!isSave) return;

				if (!refreshRoot(root)) {
					e.preventDefault();
					e.stopPropagation();
					e.stopImmediatePropagation();
					var errBox = root.querySelector('.mycred-ref-tier-error-box');
					if (errBox && errBox.scrollIntoView) {
						errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
					}
				}
			}, true);

			document.addEventListener('submit', function(e) {
				var form = e.target;
				if (!form || !form.querySelector) return;
				var root = form.querySelector('.mycred-ref-prefs-root');
				if (!root) return;
				if (!refreshRoot(root)) {
					e.preventDefault();
					e.stopPropagation();
					e.stopImmediatePropagation();
				}
			}, true);

			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', scanAllRoots);
			} else {
				scanAllRoots();
			}

			if (typeof MutationObserver !== 'undefined' && document.body) {
				var observer = new MutationObserver(function(mutations) {
					for (var i = 0; i < mutations.length; i++) {
						var added = mutations[i].addedNodes;
						for (var j = 0; j < added.length; j++) {
							var node = added[j];
							if (node.nodeType !== 1) continue;
							if (
								(node.classList && node.classList.contains('mycred-ref-prefs-root')) ||
								(node.querySelector && node.querySelector('.mycred-ref-prefs-root'))
							) {
								scanAllRoots();
								return;
							}
						}
					}
				});
				observer.observe(document.body, { childList: true, subtree: true });
			}
		})();
		</script>
		<?php
	}
endif;
add_action( 'admin_footer', 'mycred_referral_hook_admin_assets' );