<?php
if ( ! class_exists( 'myCRED_Loyalty_Widget_Page' ) ) :
    class myCRED_Loyalty_Widget_Page {
        
        private static $_instance = null;
        
        public static function instance() {
            if ( is_null( self::$_instance ) ) {
                self::$_instance = new self();
            }
            return self::$_instance;
        }
        
        public function __construct() {
            add_action( 'admin_init', array( $this, 'upload_default_media' ) );
            add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
            add_action( 'admin_head', array( $this, 'loyalty_widget_header' ) );
            add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
            
            // Include API class
            require_once plugin_dir_path( __FILE__ ) . 'api/class-mycred-loyalty-widget-api.php';
            require_once plugin_dir_path( __FILE__ ) . 'class-mycred-loyalty-widget-frontend.php';
        }

        private function is_loyalty_widget_screen( $screen = null ) {
            if ( ! $screen && function_exists( 'get_current_screen' ) ) {
                $screen = get_current_screen();
            }

            $current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

            if ( $current_page === 'mycred-loyalty-widget' ) {
                return true;
            }

            if ( $screen && $screen->id === 'mycred_page_mycred-loyalty-widget' ) {
                return true;
            }

            return false;
        }

        public function admin_body_class( $classes ) {
            if ( $this->is_loyalty_widget_screen() ) {
                $classes .= ' mycred-loyalty-widget-page';
            }
            return $classes;
        }

        public function loyalty_widget_header() {
            if ( ! $this->is_loyalty_widget_screen() ) {
                return;
            }

            echo '<style>
                #screen-meta-links,
                .wrap h1,
                .wp-heading-inline,
                .mycred-ui-info-btn,
                .notice-info,
                .update-nag,
                #wpfooter,
                .page-title-action { display: none !important; }
                body.mycred-loyalty-widget-page,
                body.mycred-loyalty-widget-page #wpcontent,
                body.mycred-loyalty-widget-page #wpbody,
                body.mycred-loyalty-widget-page #wpbody-content,
                body.mycred-loyalty-widget-page #wpfooter {
                    background: #F8F6FF !important;
                }
                body.mycred-loyalty-widget-page #wpbody-content { padding-bottom: 0; }
                body.mycred-loyalty-widget-page #myCRED-wrap,
                body.mycred-loyalty-widget-page.mycred-admin-page #myCRED-wrap,
                body.mycred-loyalty-widget-page .wrap {
                    background: transparent !important;
                    padding: 0 !important;
                    margin: 0 !important;
                    box-shadow: none !important;
                    border-radius: 0 !important;
                    width: 100% !important;
                    max-width: none !important;
                    border: none !important;
                }
                body.mycred-loyalty-widget-page .mycred-page-header {
                    background: #ffffff !important;
                    position: relative;
                    z-index: 10;
                }
                body.mycred-loyalty-widget-page #mycred-loyalty-widget {
                    width: 100%;
                    max-width: 100%;
                    box-sizing: border-box;
                    margin-left: -20px;
                    margin-right: 20px;
                    background: #F8F6FF;
                    font-family: "Figtree", "Inter", sans-serif !important;
                }
            </style>';
        }

        public function upload_default_media() {
            if ( get_option( 'mycred_loyalty_widget_defaults_uploaded_v2' ) ) {
                return;
            }
            
            update_option( 'mycred_loyalty_widget_defaults_uploaded_v2', time() );
            
            if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
                require_once( ABSPATH . 'wp-admin/includes/image.php' );
                require_once( ABSPATH . 'wp-admin/includes/file.php' );
                require_once( ABSPATH . 'wp-admin/includes/media.php' );
            }

            $images_to_upload = array(
                'logoUrl' => array(
                    'file'  => plugin_dir_path( __FILE__ ) . 'src/assets/widget-icon/widget-logo.png',
                    'title' => 'myCred Loyalty Widget Logo',
                ),
            );

            $settings = get_option( 'mycred_loyalty_widget_settings', array() );
            $updated = false;

            foreach ( $images_to_upload as $key => $data ) {
                if ( ! file_exists( $data['file'] ) ) continue;

                $query = new WP_Query( array(
                    'post_type'      => 'attachment',
                    'post_status'    => 'inherit',
                    'title'          => $data['title'],
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                ) );

                $attachment_url = '';
                if ( $query->have_posts() ) {
                    $attachment_url = wp_get_attachment_url( $query->posts[0] );
                } else {
                    $upload_dir = wp_upload_dir();
                    $filename = basename( $data['file'] );
                    $upload_file = wp_unique_filename( $upload_dir['path'], $filename );
                    $new_file = $upload_dir['path'] . '/' . $upload_file;

                    if ( copy( $data['file'], $new_file ) ) {
                        $mime_type = wp_check_filetype( $new_file, null );
                        $type = ! empty( $mime_type['type'] ) ? $mime_type['type'] : 'image/svg+xml';
                        $attachment = array(
                            'post_mime_type' => $type,
                            'post_title'     => $data['title'],
                            'post_content'   => '',
                            'post_status'    => 'inherit'
                        );

                        $attach_id = wp_insert_attachment( $attachment, $new_file );
                        if ( ! is_wp_error( $attach_id ) ) {
                            $attach_data = wp_generate_attachment_metadata( $attach_id, $new_file );
                            wp_update_attachment_metadata( $attach_id, $attach_data );
                            $attachment_url = wp_get_attachment_url( $attach_id );
                        }
                    }
                }

                if ( ! empty( $attachment_url ) ) {
                    if ( ! isset( $settings['design'] ) ) {
                        $settings['design'] = array();
                    }
                    if ( empty( $settings['design'][ $key ] ) ) {
                        $settings['design'][ $key ] = $attachment_url;
                        $updated = true;
                    }
                }
            }

            if ( $updated ) {
                update_option( 'mycred_loyalty_widget_settings', $settings );
            }
        }

        public function add_menu_page() {
            mycred_add_main_submenu( 
                __( 'Loyalty Widget', 'mycred' ),
                __( 'Loyalty Widget', 'mycred' ),
                'manage_options', 
                'mycred-loyalty-widget',
                array( $this, 'render_page' )
            );
        }

        public function enqueue_scripts( $hook ) {
            if ( 'mycred_page_mycred-loyalty-widget' !== $hook ) {
                return;
            }

            $build_file = plugin_dir_path( __FILE__ ) . 'build/index.bundle.js';
            $build_url  = plugin_dir_url( __FILE__ ) . 'build/index.bundle.js';
            
            $is_toolkit_pro_active = false;
            $active_plugins = (array) get_option( 'active_plugins', array() );
            if ( in_array( 'mycred-toolkit-pro/mycred-toolkit-pro.php', $active_plugins, true ) || class_exists( 'MyCRED_Toolkit_Core_Pro' ) ) {
                if( file_exists( WP_PLUGIN_DIR . '/mycred-toolkit-pro/includes/mycred-toolkit-plan-check.php' ) || class_exists( 'MyCRED_Toolkit_Core_Pro' ) ) {
                    $is_toolkit_pro_active = true;    
                }
            }

            if ( file_exists( $build_file ) ) {
                $asset_file = include( plugin_dir_path( __FILE__ ) . 'build/index.bundle.asset.php' );
                
                wp_enqueue_script(
                    'mycred-loyalty-widget-script',
                    $build_url,
                    $asset_file['dependencies'],
                    $asset_file['version'],
                    true
                );

                $settings = get_option( 'mycred_loyalty_widget_settings', array() );

                // Get active myCred hooks
                $active_hooks = array();
                if ( function_exists( 'mycred_get_types' ) ) {
                    $types = mycred_get_types();
                    foreach ( $types as $type => $label ) {
                        $hook_prefs = get_option( 'mycred_pref_hooks' . ( $type !== 'mycred_default' ? '_' . $type : '' ) );
                        if ( ! empty( $hook_prefs['active'] ) ) {
                            // Instantiate hooks module to get details
                            $hooks_module = new myCRED_Hooks_Module( $type );
                            $installed = $hooks_module->get();
                            $mycred = mycred( $type );
                            
                            foreach ( $hook_prefs['active'] as $hook_id ) {
                                if ( isset( $installed[ $hook_id ] ) ) {
                                    $raw_title = function_exists( 'mycred_loyalty_widget_hook_display_title' )
                                        ? mycred_loyalty_widget_hook_display_title( $hook_id, $installed[ $hook_id ]['title'] )
                                        : $installed[ $hook_id ]['title'];
                                    $raw_desc  = $installed[ $hook_id ]['description'];

                                    $amount = isset( $hook_prefs['hook_prefs'][ $hook_id ] ) ? $this->get_hook_amount( $hook_prefs['hook_prefs'][ $hook_id ] ) : 0;

                                    $active_hooks[] = array(
                                        'id'               => $hook_id,
                                        'point_type'       => $type,
                                        'type_label'       => $label,
                                        'category'         => $this->get_hook_category( $hook_id ),
                                        'title'            => $mycred->template_tags_general( $raw_title ),
                                        'description'      => wp_kses(
                                            $mycred->template_tags_general( $raw_desc ),
                                            array(
                                                'a' => array(
                                                    'href'   => true,
                                                    'target' => true,
                                                    'rel'    => true,
                                                ),
                                            )
                                        ),
                                        'raw_title'        => $raw_title,
                                        'amount'           => $amount,
                                        'formatted_amount' => $mycred->format_creds( $amount ),
                                    );
                                }
                            }
                        }
                    }
                }

                // Get available pages for redirects
                $pages = get_pages( array(
                    'post_status' => 'publish',
                    'sort_column' => 'post_title',
                    'hierarchical' => 0
                ) );

                $available_pages = array();
                if ( ! empty( $pages ) ) {
                    foreach ( $pages as $page ) {
                        $available_pages[] = array(
                            'id'    => $page->ID,
                            'title' => $page->post_title,
                            'url'   => get_permalink( $page->ID )
                        );
                    }
                }


                if ( class_exists( 'myCRED_Loyalty_Widget_API' ) ) {
                    $defaults = myCRED_Loyalty_Widget_API::instance()->get_default_settings();
                    $settings = myCRED_Loyalty_Widget_API::merge_defaults( $settings, $defaults );
                    $settings = myCRED_Loyalty_Widget_API::normalize_join_card_description( $settings );
                    $settings = myCRED_Loyalty_Widget_API::normalize_header_copy( $settings );
                }

                global $wp_roles;
                if ( ! isset( $wp_roles ) ) {
                    $wp_roles = new WP_Roles();
                }
                $available_roles = array();
                foreach ( $wp_roles->get_names() as $role_key => $role_name ) {
                    $available_roles[] = array(
                        'key'  => $role_key,
                        'name' => $role_name
                    );
                }

                $point_types = class_exists( 'myCRED_Loyalty_Widget_API' )
                    ? myCRED_Loyalty_Widget_API::get_site_point_types_map()
                    : array( 'mycred_default' => __( 'Points', 'mycred' ) );

                wp_localize_script( 'mycred-loyalty-widget-script', 'mycredLoyaltyWidgetData', array(
                    'rest_url' => esc_url_raw( rest_url() ),
                    'nonce'    => wp_create_nonce( 'wp_rest' ),
                    'is_toolkit_pro_active' => $is_toolkit_pro_active,
                    'isProActive'           => $is_toolkit_pro_active,
                    'has_woocommerce'       => class_exists( 'WooCommerce' ),
                    'proDemoUrl'            => 'https://mycred.me/pricing/?utm_source=plugin&utm_medium=loyalty_widget_sidebar',
                    'proPromoImageUrl'      => plugins_url( 'assets/images/test.png', myCRED_THIS ),
                    'settings' => $settings,
                    'available_pages' => $available_pages,
                    'active_hooks' => $active_hooks,
                    'available_roles' => $available_roles,
                    'point_types' => $point_types,
                    'assets_url' => plugin_dir_url( __FILE__ ) . 'src/assets/widget-icon/'
                ) );
                
                wp_enqueue_style( 'wp-components' );
                wp_enqueue_media();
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
            if ( strpos( $hook_id, 'woocommerce' ) !== false ) return 'woocommerce';
            if ( strpos( $hook_id, 'buddypress' ) !== false || strpos( $hook_id, 'bp_' ) === 0 ) return 'buddypress';
            if ( strpos( $hook_id, 'bbpress' ) !== false || strpos( $hook_id, 'forum' ) !== false ) return 'forum';
            return 'wordpress';
        }

        public function render_page() {
            if ( function_exists( 'mycred_render_admin_header' ) ) {
                mycred_render_admin_header();
            }
            echo '<div class="wrap" id="myCRED-wrap" style="width: 100% !important; max-width: none !important; margin: 0 !important; padding: 0 !important; border-radius: 0 !important; background: transparent !important; box-shadow: none !important; border: none !important;">';
            echo '<div id="mycred-loyalty-widget"></div>';
            echo '</div>';
        }
        
    }
    
    myCRED_Loyalty_Widget_Page::instance();
    
endif;
