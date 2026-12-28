<?php
/*
Plugin Name: RafflePress Pro
Plugin URI: https://www.rafflepress.com
Description: RafflePress allows you to easily create giveaways, contests and rewards in WordPress
Version:  1.12.23
Requires at least: 6.3
Author: RafflePress
Author URI: https://www.rafflepress.com
TextDomain: rafflepress-pro
Domain Path: /languages
License: GPLv2 or later
*/

// Prevent direct file access
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Default Constants
 */
 update_option('rafflepress_license_name', 'RafflePress');
update_option('rafflepress_api_token', 'hash');
update_option('rafflepress_api_key', 'valid');
update_option('rafflepress_api_message', 'rafflepress');
update_option('rafflepress_a', true);
update_option('rafflepress_per', 'valid');

define( 'RAFFLEPRESS_PRO_BUILD', 'pro' );
define( 'RAFFLEPRESS_PRO_SLUG', 'rafflepress-pro/rafflepress-pro.php' );
define( 'RAFFLEPRESS_PRO_VERSION', '1.12.23' );
define( 'RAFFLEPRESS_PRO_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
// Example output: /Applications/MAMP/htdocs/wordpress/wp-content/plugins/rafflepress/
define( 'RAFFLEPRESS_PRO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Example output: http://localhost:8888/wordpress/wp-content/plugins/rafflepress/
if ( defined( 'RAFFLEPRESS_LOCAL_JS' ) ) {
	define( 'RAFFLEPRESS_PRO_API_URL', 'https://app.rafflepress.test/v1/' );

	define( 'RAFFLEPRESS_PRO_WEB_API_URL', 'https://app.rafflepress.test/' );

	define( 'RAFFLEPRESS_PRO_CALLBACK_URL', 'https://app.rafflepress.test/' );

} else {
	define( 'RAFFLEPRESS_PRO_API_URL', 'https://api.rafflepress.com/v1/' );
	define( 'RAFFLEPRESS_PRO_WEB_API_URL', 'https://app.rafflepress.com/' );

	define( 'RAFFLEPRESS_PRO_CALLBACK_URL', 'https://apigateway.rafflepress.com/' );

}

/**
 * Load Translation
 */
function rafflepress_pro_load_textdomain() {
	load_plugin_textdomain( 'rafflepress-pro', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Pro is distributed outside WordPress.org; explicit text-domain loading is required for bundled translations.
}
add_action( 'plugins_loaded', 'rafflepress_pro_load_textdomain' );


/**
 * Upon activation of the plugin check php version, load defaults and show welcome screen.
 */

function rafflepress_pro_activation() {
	 add_option( 'rafflepress_initial_version', RAFFLEPRESS_PRO_VERSION, '', false );
	update_option( 'rafflepress_run_activation', true, '', false );

	// Load and Set Default Settings
	require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'resources/giveaway-templates/default-settings.php';
	add_option( 'rafflepress_settings', $rafflepress_default_settings );

	// Set a token
	add_option( 'rafflepress_token', strtolower( wp_generate_password( 32, false, false ) ) );

	// Welcome Page Flag
	set_transient( '_rafflepress_welcome_screen_activation_redirect', true, 30 );

	// Rewrite Rules
	rafflepress_pro_add_rules();
	flush_rewrite_rules();

	// Set inital version
	$data = array(
		'installed_version' => RAFFLEPRESS_PRO_VERSION,
		'installed_date'    => time(),
		'installed_pro'     => RAFFLEPRESS_PRO_BUILD,
	);

	add_option( 'rafflepress_over_time', $data );

	
	if ( ! wp_next_scheduled( 'rafflepress_notifications' ) ) {
		wp_schedule_event( time() + ( 12 * HOUR_IN_SECONDS ), 'daily', 'rafflepress_notifications' );
	}
	
	// set cron to fetch feed
	if ( ! wp_next_scheduled( 'rafflepress_notifications_remote' ) ) {
		wp_schedule_event( time(), 'daily', 'rafflepress_notifications_remote' );
	}

	// Copy help docs on installation.
	$upload_dir = wp_upload_dir();
	$path       = trailingslashit( $upload_dir['basedir'] ) . 'rafflepress-help-docs/'; // target directory.
	$cache_file = wp_normalize_path( trailingslashit( $path ) . 'articles.json' );

	// Copy articles file.
	if ( true === rafflepress_pro_set_up_upload_dir( $path, $cache_file ) ) {
		$initial_location = RAFFLEPRESS_PRO_PLUGIN_PATH . 'resources/data-templates/articles.json';
		copy( $initial_location, $cache_file );
	}

	// Set cron to fetch help docs.
	if ( ! wp_next_scheduled( 'rafflepress_pro_fetch_help_docs' ) ) {
		if ( RAFFLEPRESS_PRO_BUILD === 'pro' ) {
			wp_schedule_event( time() + 7200, 'weekly', 'rafflepress_pro_fetch_help_docs' );
		} else {
			wp_schedule_event( time(), 'weekly', 'rafflepress_pro_fetch_help_docs' );
		}
	}
}

register_activation_hook( __FILE__, 'rafflepress_pro_activation' );


/**
 * Deactivate Flush Rules
 */

function rafflepress_pro_deactivate() {
	 flush_rewrite_rules();

	
	wp_clear_scheduled_hook( 'rafflepress_notifications' );
	

	wp_clear_scheduled_hook( 'rafflepress_notifications_remote' );
	wp_clear_scheduled_hook( 'seedprod_fetch_help_docs' );
}

register_deactivation_hook( __FILE__, 'rafflepress_pro_deactivate' );


/**
 * Load Plugin
 */
require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'app/bootstrap.php';
require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'app/routes.php';
require_once RAFFLEPRESS_PRO_PLUGIN_PATH . 'app/load_controller.php';
