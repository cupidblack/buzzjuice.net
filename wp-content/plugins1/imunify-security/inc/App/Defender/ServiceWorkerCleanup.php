<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Defender;

/**
 * Emits the browser-side service worker cleanup script.
 *
 * The logic lives in the plugin and the signatures live in WAF rule payloads,
 * so a campaign's signature can change without a plugin release.
 *
 * @since 4.1.2
 */
class ServiceWorkerCleanup {

	const SCRIPT_FILE = 'assets/js/sw-cleanup.min.js';

	/**
	 * Payloads the site is running.
	 *
	 * @var ServiceWorkerPayloads
	 */
	private $payloads;

	/**
	 * Constructor.
	 *
	 * @param ServiceWorkerPayloads $payloads Payloads the site is running.
	 */
	public function __construct( ServiceWorkerPayloads $payloads ) {
		$this->payloads = $payloads;
	}

	/**
	 * Translated strings a payload may name, keyed the way payloads name them.
	 *
	 * @return array
	 */
	public static function messages() {
		return array(
			'worker_removed_reloading' => __(
				'Imunify Security removed a malicious background worker from your browser. The page will reload once to finish cleaning up.',
				'imunify-security'
			),
			'server_still_infected'    => __(
				'Imunify Security keeps finding a malicious background worker on this site. The server itself still needs to be cleaned.',
				'imunify-security'
			),
		);
	}

	/**
	 * Register the hooks that print the script into the document head.
	 *
	 * @return void
	 */
	public function registerHooks() {
		add_action( 'wp_head', array( $this, 'printFrontendScript' ), 0 );
		add_action( 'login_head', array( $this, 'printLoginScript' ), 0 );
		add_action( 'admin_head', array( $this, 'printAdminScript' ), 0 );
	}

	/**
	 * Front-end head callback.
	 *
	 * @return void
	 */
	public function printFrontendScript() {
		$this->printScript( 'frontend' );
	}

	/**
	 * Login page head callback.
	 *
	 * @return void
	 */
	public function printLoginScript() {
		$this->printScript( 'login' );
	}

	/**
	 * Admin head callback.
	 *
	 * @return void
	 */
	public function printAdminScript() {
		$this->printScript( 'admin' );
	}

	/**
	 * Build the inline script block for a context.
	 *
	 * @param string $context One of admin, login, frontend.
	 *
	 * @return string Empty string when the script has nothing to emit.
	 */
	public function buildScript( $context ) {
		// Service workers exist only in a secure context, so on plain HTTP the
		// script would have nothing to enumerate.
		if ( ! is_ssl() ) {
			return '';
		}

		$running = $this->payloads->forContext( $context );
		if ( empty( $running ) ) {
			return '';
		}

		$body = $this->readScriptBody();
		if ( '' === $body ) {
			return '';
		}

		$config = array(
			'schema_max' => ServiceWorkerPayloads::SCHEMA_MAX,
			'context'    => $context,
			'messages'   => self::messages(),
			'limits'     => $this->payloads->sharedLimits(),
			'payloads'   => $running,
		);

		// The endpoint is only reachable by an administrator, so the nonce is
		// only worth emitting where one is actually looking at the page.
		if ( ServiceWorkerReporter::currentUserMayReport() ) {
			$config['report_endpoint'] = array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => ServiceWorkerReporter::AJAX_ACTION,
				'nonce'  => wp_create_nonce( ServiceWorkerReporter::NONCE_NAME ),
			);
		}

		$json = wp_json_encode( $config );
		if ( false === $json ) {
			return '';
		}

		// A closing tag inside the JSON would end the block early, whatever it is escaping.
		$json = str_replace( '</', '<\/', $json );

		return '<script>window.__imunifySwCleanup=' . $json . ";\n" . $body . "</script>\n";
	}

	/**
	 * Print the inline script block for a context.
	 *
	 * @param string $context One of admin, login, frontend.
	 *
	 * @return void
	 */
	private function printScript( $context ) {
		$script = $this->buildScript( $context );
		if ( '' === $script ) {
			return;
		}

		// @phpcs:ignore WordPress.Security.EscapeOutput -- buildScript() escapes the payload and the body is our own asset.
		echo $script;
	}

	/**
	 * Read the cleanup script from the plugin assets.
	 *
	 * @return string
	 */
	private function readScriptBody() {
		$path = dirname( dirname( dirname( __DIR__ ) ) ) . '/' . self::SCRIPT_FILE;
		if ( ! is_readable( $path ) ) {
			return '';
		}

		$body = file_get_contents( $path ); // @phpcs:ignore WordPress.WP.AlternativeFunctions -- reading a bundled asset, not a remote resource.

		return false === $body ? '' : $body;
	}
}
