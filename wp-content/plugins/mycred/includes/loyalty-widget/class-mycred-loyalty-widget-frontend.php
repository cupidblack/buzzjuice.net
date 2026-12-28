<?php
if ( ! function_exists( 'mycred_loyalty_widget_hook_display_title' ) ) :
	/**
	 * Widget-only hook label. Does not change admin hook titles.
	 *
	 * @param string $hook_id Hook id.
	 * @param string $title   Registered hook title.
	 * @return string
	 */
	function mycred_loyalty_widget_hook_display_title( $hook_id, $title ) {
		$hook_id = is_string( $hook_id ) ? strtolower( $hook_id ) : '';
		$title   = is_string( $title ) ? $title : '';

		$friendly = array(
			'woocommerce_each_order'        => __( '%plural% for each order', 'mycred' ),
			'woocommerce_first_order'       => __( '%plural% for first order', 'mycred' ),
			'woocommerce_numbers_of_orders' => __( '%plural% for number of orders', 'mycred' ),
			'woocommerce_order_range'       => __( '%plural% for order range', 'mycred' ),
		);

		if ( isset( $friendly[ $hook_id ] ) ) {
			return $friendly[ $hook_id ];
		}

		$title = preg_replace( '/\s*\([^)]*\)\s*$/u', '', $title );

		return trim( (string) $title );
	}
endif;

if ( ! class_exists( 'myCRED_Loyalty_Widget_Frontend' ) ) :

    class myCRED_Loyalty_Widget_Frontend {

        private static $_instance = null;

        public static function instance() {
            if ( is_null( self::$_instance ) ) {
                self::$_instance = new self();
            }
            return self::$_instance;
        }

        public function __construct() {
            add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
            add_action( 'wp_footer', array( $this, 'render_widget_root' ) );
        }

        private function should_display_widget() {
            $settings = get_option( 'mycred_loyalty_widget_settings', array() );
            $general  = isset( $settings['general'] ) ? $settings['general'] : array();

            // 1. Basic Enable Check
            $is_enabled = isset( $general['enableWidget'] ) ? $general['enableWidget'] : false;
            if ( ! $is_enabled ) {
                return false;
            }

            // 2. Visibility Check
            $visibility = isset( $general['visibility'] ) ? $general['visibility'] : 'all';
            
            if ( $visibility === 'logged_in' && ! is_user_logged_in() ) {
                return false;
            }
            if ( $visibility === 'guests' && is_user_logged_in() ) {
                return false;
            }
            if ( $visibility === 'roles' ) {
                if ( ! is_user_logged_in() ) {
                    return false; // Guests don't have roles
                }
                $allowed_roles = isset( $general['visibilityRoles'] ) && is_array( $general['visibilityRoles'] ) ? $general['visibilityRoles'] : array();
                if ( empty( $allowed_roles ) ) {
                    return false; // If roles selected but none checked, show to none
                }
                $user = wp_get_current_user();
                $has_role = false;
                foreach ( $user->roles as $role ) {
                    if ( in_array( $role, $allowed_roles ) ) {
                        $has_role = true;
                        break;
                    }
                }
                if ( ! $has_role ) {
                    return false;
                }
            }

            // 3. Scheduling Check
            if ( ! empty( $general['enableDateRange'] ) ) {
                $now = current_time( 'timestamp' );
                
                // Date Check
                $start_date = ! empty( $general['campaignStart'] ) ? strtotime( $general['campaignStart'] ) : 0;
                $end_date   = ! empty( $general['campaignEnd'] ) ? strtotime( $general['campaignEnd'] . ' 23:59:59' ) : PHP_INT_MAX;

                if ( $now < $start_date || $now > $end_date ) {
                    return false;
                }

                // Time Check (Optional refined check if within dates)
                $start_time = ! empty( $general['startTime'] ) ? $general['startTime'] : '00:00';
                $end_time   = ! empty( $general['endTime'] ) ? $general['endTime'] : '23:59';
                
                $current_time_str = current_time( 'H:i' );
                if ( $current_time_str < $start_time || $current_time_str > $end_time ) {
                    return false;
                }
            }

            return true;
        }

        public function enqueue_scripts() {
            if ( ! $this->should_display_widget() ) {
                return;
            }
            
            $settings = get_option( 'mycred_loyalty_widget_settings', array() );
            $general  = isset( $settings['general'] ) ? $settings['general'] : array();


            // 3. Enqueue Fonts & Frontend Bundle
            wp_enqueue_style( 'mycred-loyalty-widget-fonts', 'https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;600;700&display=swap', array(), '1.0.0' );

            $build_file = plugin_dir_path( __FILE__ ) . 'build/frontend.bundle.js';
            $build_url  = plugin_dir_url( __FILE__ ) . 'build/frontend.bundle.js';

            if ( file_exists( $build_file ) ) {
                $asset_file = include( plugin_dir_path( __FILE__ ) . 'build/frontend.bundle.asset.php' );
                
                wp_enqueue_script(
                    'mycred-loyalty-widget-frontend',
                    $build_url,
                    $asset_file['dependencies'],
                    $asset_file['version'],
                    true
                );

                // 4. Localize Data
                $user_id = get_current_user_id();
                $user_data = array(
                    'is_logged_in' => (bool) $user_id,
                );

                if ( $user_id ) {
                    $mycred      = mycred();
                    $wp_user     = get_userdata( $user_id );

                    $user_data['display_name']      = $wp_user ? $wp_user->display_name : '';
                    $user_data['balance']           = $mycred->get_users_balance( $user_id );
                    $user_data['formatted_balance'] = $mycred->format_creds( $user_data['balance'] );
                    $user_data['avatar']            = get_avatar_url( $user_id );
                    $user_data['point_label']       = $mycred->plural();

                    // All point type balances
                    $all_balances = array();
                    if ( function_exists( 'mycred_get_types' ) ) {
                        foreach ( mycred_get_types() as $type_key => $type_label ) {
                            $mc = mycred( $type_key );
                            
                            // Retrieve point type image URL
                            $attachment_id = '';
                            if ( is_array( $mc->core ) && isset( $mc->core['attachment_id'] ) ) {
                                $attachment_id = $mc->core['attachment_id'];
                            } elseif ( is_object( $mc->core ) && property_exists( $mc->core, 'attachment_id' ) ) {
                                $attachment_id = $mc->core->attachment_id;
                            }

                            if ( empty( $attachment_id ) && function_exists( 'mycred_get_default_point_image_id' ) ) {
                                $attachment_id = mycred_get_default_point_image_id();
                            }

                            $image_url = '';
                            if ( ! empty( $attachment_id ) ) {
                                $image_url = wp_get_attachment_url( $attachment_id );
                            }

                            $all_balances[] = array(
                                'type'      => $type_key,
                                'label'     => $mc->plural(),
                                'balance'   => $mc->get_users_balance( $user_id ),
                                'formatted' => $mc->format_creds( $mc->get_users_balance( $user_id ) ),
                                'image_url' => $image_url,
                            );
                        }
                    }
                    $user_data['all_balances'] = $all_balances;

                    // Get rank if available
                    if ( function_exists( 'mycred_get_users_rank' ) ) {
                        $rank = mycred_get_users_rank( $user_id );
                        if ( is_object( $rank ) && isset( $rank->post_title ) ) {
                            $user_data['rank'] = $rank->post_title;

                            // Rank image/logo
                            $rank_logo_id = get_post_meta( $rank->ID, 'mycred_rank_logo', true );
                            if ( $rank_logo_id ) {
                                $user_data['rank_image'] = wp_get_attachment_url( $rank_logo_id );
                            }

                            // Rank min/max for progress display
                            $rank_min = get_post_meta( $rank->ID, 'mycred_rank_min', true );
                            $rank_max = get_post_meta( $rank->ID, 'mycred_rank_max', true );
                            $user_data['rank_min'] = $rank_min !== '' ? (float) $rank_min : 0;
                            $user_data['rank_max'] = $rank_max !== '' ? (float) $rank_max : 0;
                        }
                    }

                    // Earned badges for this user
                    $user_badges = array();
                    // Check if WooCoupon badge reward is configured (mycred-toolkit-pro)
                    $woo_badge_coupons_enabled = false;
                    $mycred_pref_woo = get_option( 'mycred_pref_woo', array() );
                    if ( ! empty( $mycred_pref_woo['mwp_coupons']['badge'] ) ) {
                        $woo_badge_coupons_enabled = true;
                    }

                    // Get the user's already-generated badge coupons
                    $users_badge_coupons = get_user_meta( $user_id, 'mycred_badges_coupons', true );
                    if ( empty( $users_badge_coupons ) ) {
                        $users_badge_coupons = array();
                    }

                    if ( function_exists( 'mycred_get_badge_ids' ) && function_exists( 'mycred_get_badge' ) ) {
                        $badge_ids = mycred_get_badge_ids();
                        foreach ( $badge_ids as $badge_id ) {
                            $badge = mycred_get_badge( $badge_id );
                            if ( $badge === false ) continue;
                            $level_index = $badge->get_users_current_level( $user_id );
                            if ( $level_index !== false ) {
                                $badge_entry = array(
                                    'id'        => $badge_id,
                                    'title'     => $badge->title,
                                    'image_url' => ! empty( $badge->main_image_url ) ? $badge->main_image_url : '',
                                    'level'     => $level_index + 1,
                                    'coupon'    => null,
                                );

                                // Attach WooCommerce coupon reward if enabled
                                if ( $woo_badge_coupons_enabled ) {
                                    $woo_discount = get_post_meta( $badge_id, 'woo_discount', true );
                                    if ( ! empty( $woo_discount[ $level_index ] ) ) {
                                        $lvl_reward = $woo_discount[ $level_index ];

                                        // Check if a coupon has already been generated for this badge+level
                                        $generated_code = '';
                                        foreach ( $users_badge_coupons as $entry ) {
                                            if (
                                                isset( $entry['badge_id'], $entry['level'], $entry['coupon_id'] ) &&
                                                $entry['badge_id'] == $badge_id &&
                                                $entry['level'] == $level_index
                                            ) {
                                                $generated_code = get_post_field( 'post_title', $entry['coupon_id'] );
                                                break;
                                            }
                                        }

                                        $badge_entry['coupon'] = array(
                                            'discount_type'  => ! empty( $lvl_reward['discount_type'] ) ? $lvl_reward['discount_type'] : 'fixed',
                                            'amount'         => ! empty( $lvl_reward['discount_amount'] ) ? $lvl_reward['discount_amount'] : '0',
                                            'code'           => ! empty( $lvl_reward['mycred_coupon_code_badge'] ) ? $lvl_reward['mycred_coupon_code_badge'] : '',
                                            'generated_code' => $generated_code,
                                        );
                                    }
                                }

                                $user_badges[] = $badge_entry;
                            }
                        }
                    }
                    $user_data['badges'] = $user_badges;
                }

                // Get active myCred hooks
                $active_hooks = array();
                if ( function_exists( 'mycred_get_types' ) ) {
                    $types = mycred_get_types();
                    foreach ( $types as $type => $label ) {
                        $hook_prefs = get_option( 'mycred_pref_hooks' . ( $type !== 'mycred_default' ? '_' . $type : '' ) );
                        if ( ! empty( $hook_prefs['active'] ) ) {
                            $hooks_module = new myCRED_Hooks_Module( $type );
                            $installed = $hooks_module->get();
                            $mycred_obj = mycred( $type );
                            
                            
                            foreach ( $hook_prefs['active'] as $hook_id ) {
                                if ( isset( $installed[ $hook_id ] ) ) {
                                    $raw_title = mycred_loyalty_widget_hook_display_title( $hook_id, $installed[ $hook_id ]['title'] );
                                    
                                    $amount = 0;
                                    $formatted_amount = '';
                                    $amount_parts = array();
                                    if ( isset( $hook_prefs['hook_prefs'][ $hook_id ] ) ) {
                                        $hook_pref = $hook_prefs['hook_prefs'][ $hook_id ];
                                        if ( 'affiliate' === $hook_id ) {
                                            $amount_parts = $this->get_affiliate_amount_parts( $hook_pref, $mycred_obj );
                                            $formatted_amount = ! empty( $amount_parts )
                                                ? implode( ' / ', wp_list_pluck( $amount_parts, 'formatted' ) )
                                                : $mycred_obj->format_creds( 0 );
                                            $amount = ! empty( $amount_parts[0]['amount'] ) ? $amount_parts[0]['amount'] : 0;
                                        } elseif ( 'product_referral' === $hook_id ) {
                                            $amount_parts = $this->get_product_referral_amount_parts( $hook_pref, $mycred_obj );
                                            $formatted_amount = ! empty( $amount_parts )
                                                ? implode( ' / ', wp_list_pluck( $amount_parts, 'formatted' ) )
                                                : $mycred_obj->format_creds( 0 );
                                            $amount = ! empty( $amount_parts[0]['amount'] ) ? $amount_parts[0]['amount'] : 0;
                                        } else {
                                            $amount = $this->get_hook_amount( $hook_pref );
                                            $formatted_amount = $mycred_obj->format_creds( $amount );
                                        }
                                    } else {
                                        $formatted_amount = $mycred_obj->format_creds( 0 );
                                    }

                                    $active_hooks[] = array(
                                        'id'               => $hook_id,
                                        'point_type'       => $type,
                                        'category'         => $this->get_hook_category( $hook_id ),
                                        'title'            => $mycred_obj->template_tags_general( $raw_title ),
                                        'raw_title'        => $raw_title,
                                        'amount'           => $amount,
                                        'formatted_amount' => $formatted_amount,
                                        'amount_parts'     => $amount_parts,
                                        'singular'         => $mycred_obj->singular(),
                                        'plural'           => $mycred_obj->plural(),
                                    );
                                }
                            }
                        }
                    }
                }

                // Get all point types
                $point_types = array();
                if ( function_exists( 'mycred_get_types' ) ) {
                    $all_types = mycred_get_types();

                    // myCred stores custom point types in 'mycred_types' option
                    $db_types = get_option( 'mycred_types', array() );
                    if ( ! empty( $db_types ) && is_array( $db_types ) ) {
                        foreach ( $db_types as $type_key => $type_label ) {
                            if ( ! isset( $all_types[ $type_key ] ) ) {
                                $all_types[ $type_key ] = $type_label;
                            }
                        }
                    }

                    foreach ( $all_types as $type => $label ) {
                        if ( function_exists( 'mycred_get_point_type_name' ) ) {
                            $point_types[ $type ] = mycred_get_point_type_name( $type, false );
                        } else {
                            $mycred_obj = mycred( $type );
                            $point_types[ $type ] = $mycred_obj->plural();
                        }
                    }
                }
                
                // Ensure default is always there
                if ( ! isset( $point_types['mycred_default'] ) ) {
                    $mycred_obj = mycred();
                    $point_types['mycred_default'] = $mycred_obj->plural();
                }

                // WooCommerce Gateway settings
                $woo_gateway = array( 'enabled' => false );
                if ( class_exists( 'WooCommerce' ) ) {
                    $gw_settings   = get_option( 'woocommerce_mycred_settings', array() );
                    $gw_enabled    = isset( $gw_settings['enabled'] ) && $gw_settings['enabled'] === 'yes';
                    if ( $gw_enabled ) {
                        $gw_point_type = isset( $gw_settings['point_type'] ) ? $gw_settings['point_type'] : 'mycred_default';
                        if ( ! mycred_point_type_exists( $gw_point_type ) ) {
                            $gw_point_type = 'mycred_default';
                        }
                        $gw_mycred     = mycred( $gw_point_type );
                        $gw_rate       = isset( $gw_settings['exchange_rate'] ) && is_numeric( $gw_settings['exchange_rate'] ) ? (float) $gw_settings['exchange_rate'] : 1;
                        $gw_balance    = $gw_mycred->get_users_balance( $user_id, $gw_point_type );
                        $currency      = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                        $woo_gateway   = array(
                            'enabled'         => true,
                            'point_type'      => $gw_point_type,
                            'point_label'     => $gw_mycred->plural(),
                            'exchange_rate'   => $gw_rate,
                            'currency_symbol' => $currency,
                            'user_balance'    => $gw_balance,
                            'formatted_balance' => $gw_mycred->format_creds( $gw_balance ),
                        );
                    }
                }

                // Partial Payment settings (myCRED Toolkit Pro)
                $woo_partial = array( 'enabled' => false );
                if ( class_exists( 'WooCommerce' ) ) {
                    $woo_pref   = get_option( 'mycred_pref_woo', array() );
                    $pp_prefs   = isset( $woo_pref['mwp_partial_payments'] ) ? $woo_pref['mwp_partial_payments'] : array();
                    if ( ! empty( $pp_prefs['enable'] ) ) {
                        // Collect per-type exchange rates
                        $pp_types = array();
                        if ( function_exists( 'mycred_get_types' ) ) {
                            foreach ( mycred_get_types() as $pt => $lbl ) {
                                $pt_mycred    = mycred( $pt );
                                $pp_settings  = isset( $pt_mycred->core['partial_payment_settings'] ) ? $pt_mycred->core['partial_payment_settings'] : array();
                                $pp_rate      = isset( $pp_settings['exchange_rate'] ) && is_numeric( $pp_settings['exchange_rate'] ) && (float) $pp_settings['exchange_rate'] > 0
                                    ? (float) $pp_settings['exchange_rate'] : 1;
                                $pp_balance   = $pt_mycred->get_users_balance( $user_id, $pt );
                                $pp_types[]   = array(
                                    'key'               => $pt,
                                    'label'             => $pt_mycred->plural(),
                                    'exchange_rate'     => $pp_rate,
                                    'user_balance'      => $pp_balance,
                                    'formatted_balance' => $pt_mycred->format_creds( $pp_balance ),
                                );
                            }
                        }
                        $currency        = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                        $woo_partial = array(
                            'enabled'         => true,
                            'currency_symbol' => $currency,
                            'max_percent'     => isset( $pp_prefs['max'] ) ? (int) $pp_prefs['max'] : 100,
                            'point_types'     => $pp_types,
                        );
                    }
                }

                $is_toolkit_pro_active = false;
                $active_plugins = (array) get_option( 'active_plugins', array() );
                if ( in_array( 'mycred-toolkit-pro/mycred-toolkit-pro.php', $active_plugins, true ) ) {
                    if( file_exists( WP_PLUGIN_DIR . '/mycred-toolkit-pro/includes/mycred-toolkit-plan-check.php' ) ) {
                        $is_toolkit_pro_active = true;    
                    }
                }

                if ( class_exists( 'myCRED_Loyalty_Widget_API' ) ) {
                    $defaults = myCRED_Loyalty_Widget_API::instance()->get_default_settings();
                    $settings = myCRED_Loyalty_Widget_API::merge_defaults( $settings, $defaults );
                    $settings = myCRED_Loyalty_Widget_API::normalize_join_card_description( $settings );
                    $settings = myCRED_Loyalty_Widget_API::normalize_header_copy( $settings );

                    $active_hooks = myCRED_Loyalty_Widget_API::filter_by_visible_point_types( $active_hooks, $settings, 'point_type' );
                    $point_types  = myCRED_Loyalty_Widget_API::filter_point_types_map( $point_types, $settings );

                    if ( ! empty( $user_data['all_balances'] ) ) {
                        $user_data['all_balances'] = myCRED_Loyalty_Widget_API::filter_by_visible_point_types( $user_data['all_balances'], $settings, 'type' );
                    }

                    if ( ! empty( $woo_gateway['enabled'] ) && ! empty( $woo_gateway['point_type'] ) ) {
                        if ( ! myCRED_Loyalty_Widget_API::is_point_type_visible_in_widget( $woo_gateway['point_type'], $settings ) ) {
                            $woo_gateway['enabled'] = false;
                        }
                    }

                    if ( ! empty( $woo_partial['enabled'] ) && ! empty( $woo_partial['point_types'] ) ) {
                        $woo_partial['point_types'] = myCRED_Loyalty_Widget_API::filter_by_visible_point_types( $woo_partial['point_types'], $settings, 'key' );
                        if ( empty( $woo_partial['point_types'] ) ) {
                            $woo_partial['enabled'] = false;
                        }
                    }

                    if ( $user_id && function_exists( 'mycred_get_users_rank' ) ) {
                        $visible_types = myCRED_Loyalty_Widget_API::get_resolved_visible_point_types( $settings );
                        $rank_type     = ! empty( $visible_types[0] ) ? $visible_types[0] : 'mycred_default';
                        $rank          = mycred_get_users_rank( $user_id, $rank_type );
                        if ( ! is_object( $rank ) || ! isset( $rank->post_title ) ) {
                            unset( $user_data['rank'], $user_data['rank_image'], $user_data['rank_min'], $user_data['rank_max'] );
                        } else {
                            $user_data['rank'] = $rank->post_title;
                            $rank_logo_id = get_post_meta( $rank->ID, 'mycred_rank_logo', true );
                            if ( $rank_logo_id ) {
                                $user_data['rank_image'] = wp_get_attachment_url( $rank_logo_id );
                            } else {
                                unset( $user_data['rank_image'] );
                            }
                            $rank_min = get_post_meta( $rank->ID, 'mycred_rank_min', true );
                            $rank_max = get_post_meta( $rank->ID, 'mycred_rank_max', true );
                            $user_data['rank_min'] = $rank_min !== '' ? (float) $rank_min : 0;
                            $user_data['rank_max'] = $rank_max !== '' ? (float) $rank_max : 0;
                        }
                    }
                }

                wp_localize_script( 'mycred-loyalty-widget-frontend', 'mycredLoyaltyWidget', array(
                    'settings'            => $settings,
                    'user'                => $user_data,
                    'active_hooks'        => $active_hooks,
                    'point_types'         => $point_types,
                    'rest_url'            => esc_url_raw( rest_url( 'mycred-loyalty-widget/v1' ) ),
                    'nonce'               => wp_create_nonce( 'wp_rest' ),
                    'assets_url'          => plugin_dir_url( __FILE__ ) . 'src/assets/widget-icon/',
                    'is_admin'            => current_user_can( 'manage_options' ),
                    'settings_url'        => admin_url( 'admin.php?page=mycred-loyalty-widget' ),
                    'has_woocommerce'     => class_exists( 'WooCommerce' ),
                    'addons'              => array(
                        'ranks_enabled'  => function_exists( 'mycred_get_users_rank' ),
                        'badges_enabled' => function_exists( 'mycred_get_badge_ids' ),
                        'is_toolkit_pro_active' => $is_toolkit_pro_active,
                    ),
                    'woo_gateway'         => $woo_gateway,
                    'woo_partial_payment' => $woo_partial,
                ) );
            }
        }

        private function get_hook_amount( $prefs ) {
            if ( ! is_array( $prefs ) ) {
                return is_numeric( $prefs ) ? $prefs : 0;
            }
            
            if ( isset( $prefs['creds'] ) && ! is_array( $prefs['creds'] ) ) {
                return $prefs['creds'];
            }
            if ( isset( $prefs['amount'] ) && ! is_array( $prefs['amount'] ) ) {
                return $prefs['amount'];
            }
            
            foreach ( $prefs as $key => $value ) {
                if ( is_array( $value ) ) {
                    if ( isset( $value['creds'] ) && ! is_array( $value['creds'] ) ) {
                        return $value['creds'];
                    }
                    if ( isset( $value['amount'] ) && ! is_array( $value['amount'] ) ) {
                        return $value['amount'];
                    }
                }
            }
            
            if ( isset( $prefs['creds'] ) && is_array( $prefs['creds'] ) ) {
                foreach ( $prefs['creds'] as $val ) {
                    if ( is_numeric( $val ) && $val > 0 ) return $val;
                }
            }

            return 0;
        }

        private function get_hook_category( $hook_id ) {
            $hook_id = strtolower( $hook_id );
            if ( strpos( $hook_id, 'woocommerce' ) !== false || 'product_referral' === $hook_id ) return 'woocommerce';
            if ( strpos( $hook_id, 'buddypress' ) !== false || strpos( $hook_id, 'bp_' ) === 0 ) return 'buddypress';
            if ( strpos( $hook_id, 'bbpress' ) !== false || strpos( $hook_id, 'forum' ) !== false ) return 'forum';
            return 'wordpress';
        }

        private function get_affiliate_amount_parts( $prefs, $mycred_obj ) {
            $parts = array();
            if ( ! empty( $prefs['visit']['creds'] ) && $prefs['visit']['creds'] != 0 ) {
                $parts[] = array(
                    'key'       => 'visit',
                    'label'     => __( 'Visit', 'mycred' ),
                    'amount'    => $prefs['visit']['creds'],
                    'formatted' => $mycred_obj->format_creds( $prefs['visit']['creds'] ),
                );
            }
            if ( ! empty( $prefs['signup']['creds'] ) && $prefs['signup']['creds'] != 0 ) {
                $parts[] = array(
                    'key'       => 'signup',
                    'label'     => __( 'Signup', 'mycred' ),
                    'amount'    => $prefs['signup']['creds'],
                    'formatted' => $mycred_obj->format_creds( $prefs['signup']['creds'] ),
                );
            }
            return $parts;
        }

        private function get_product_referral_amount_parts( $prefs, $mycred_obj ) {
            $parts = array();
            if ( ! empty( $prefs['referrer']['creds'] ) && $prefs['referrer']['creds'] != 0 ) {
                $parts[] = array(
                    'key'       => 'referrer',
                    'label'     => __( 'Referrer', 'mycred' ),
                    'amount'    => $prefs['referrer']['creds'],
                    'formatted' => $mycred_obj->format_creds( $prefs['referrer']['creds'] ),
                );
            }
            if ( ! empty( $prefs['referee']['creds'] ) && $prefs['referee']['creds'] != 0 ) {
                $parts[] = array(
                    'key'       => 'referee',
                    'label'     => __( 'Friend', 'mycred' ),
                    'amount'    => $prefs['referee']['creds'],
                    'formatted' => $mycred_obj->format_creds( $prefs['referee']['creds'] ),
                );
            }
            return $parts;
        }

        public function render_widget_root() {
            if ( ! $this->should_display_widget() ) {
                return;
            }
            echo '<div id="mycred-loyalty-widget-root"></div>';
        }

    }

    myCRED_Loyalty_Widget_Frontend::instance();

endif;
