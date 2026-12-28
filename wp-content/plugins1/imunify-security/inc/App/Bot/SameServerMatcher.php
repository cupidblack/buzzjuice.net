<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * Allowlist requests the site's own server made to itself.
 *
 * Reads the raw REMOTE_ADDR out of the request context — never the resolved
 * client IP, which a header can influence — and leaves the decision to
 * {@see SelfOriginDetector}.
 *
 * Registered last in the {@see RequestAllowlist} chain: the path- and UA-based
 * matchers are cheaper and cover most internal traffic already.
 *
 * A throw reads as "not same-server", so the request goes on to be classified
 * and rate limited: an allowlist that cannot answer must never widen what gets
 * through.
 *
 * @since 4.1.1
 */
class SameServerMatcher implements AllowlistMatcher {

	/**
	 * Same-server decision.
	 *
	 * @var SelfOriginDetector
	 */
	private $detector;

	/**
	 * Wire the matcher over its detector.
	 *
	 * @param SelfOriginDetector $detector Same-server decision.
	 */
	public function __construct( $detector ) {
		$this->detector = $detector;
	}

	/**
	 * {@inheritdoc}
	 */
	public function matches( $context ) {
		if ( interface_exists( 'Throwable' ) ) {
			try {
				return $this->decide( $context );
			} catch ( \Throwable $t ) {
				unset( $t );
				return false;
			}
		}
		try {
			return $this->decide( $context );
		} catch ( \Exception $e ) {
			unset( $e );
			return false;
		}
	}

	/**
	 * Unguarded decision body.
	 *
	 * @param array $context Request context (see RequestAllowlist).
	 * @return bool
	 */
	private function decide( $context ) {
		if ( ! is_array( $context ) ) {
			return false;
		}
		$remote_addr = isset( $context['remote_addr'] ) && is_string( $context['remote_addr'] )
			? $context['remote_addr']
			: '';
		if ( '' === $remote_addr ) {
			return false;
		}
		$headers = isset( $context['headers'] ) ? $context['headers'] : array();
		$ua      = isset( $context['ua'] ) ? $context['ua'] : '';

		return $this->detector->isSameServer( $remote_addr, $headers, $ua );
	}
}
