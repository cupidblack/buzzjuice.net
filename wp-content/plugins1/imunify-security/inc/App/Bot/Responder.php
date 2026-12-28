<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * Emits the HTTP response that corresponds to a RateLimitDecision.
 *
 * Centralising exit() in a single class keeps the Pipeline pure: it
 * returns a decision and Responder either terminates or returns to the
 * caller. forTests() swaps PHP's side-effecting header() / exit for
 * in-memory capture so unit tests assert on the captured state
 * without crashing the test runner.
 *
 * Response bodies are intentionally plain text: a rate-limited bot
 * does not render HTML, and a short body keeps the hot path cheap.
 *
 * A refusal is emitted only when this class still owns the response.
 * Once another mu-plugin, a page-cache drop-in or a stray warning has
 * flushed output, neither the status nor the cache headers can be set,
 * and appending the block body to an already-committed 200 text/html
 * page is worse than passing the request through: a CDN stores that
 * page under the requested URL, so a .js or .css URL starts serving
 * HTML to every visitor. The 403 and the 429 path therefore both give
 * up on the response instead. claimResponse() settles that in advance,
 * so the Pipeline records the outcome that actually happens rather than
 * the refusal it intended.
 *
 * @since 4.0.0
 */
class Responder {

	/**
	 * Whether respond() should capture output instead of emitting and exiting.
	 *
	 * @var bool
	 */
	private $testMode;

	/**
	 * Test-mode stand-in for headers_sent().
	 *
	 * The real headers_sent() is unusable under PHPUnit — the runner's own
	 * progress output has already been flushed — so the double carries the
	 * value the production path would read instead of reading it.
	 *
	 * @since 4.2.0
	 *
	 * @var bool
	 */
	private $simulatedHeadersSent = false;

	/**
	 * Outcome of the claim, or null before one has been attempted.
	 *
	 * @since 4.2.0
	 *
	 * @var bool|null
	 */
	private $claimed = null;

	/**
	 * In-memory capture of the last emitted response when test mode is on.
	 *
	 * 'suppressed' is the exception: it records that a refusal was given up
	 * on, and is set in both modes.
	 *
	 * @var array
	 */
	private $captured = array(
		'status'     => null,
		'headers'    => array(),
		'body'       => '',
		'exited'     => false,
		'suppressed' => false,
		'constants'  => array(),
	);

	/**
	 * Construct a production or test-mode responder.
	 *
	 * @param bool $test_mode Pass true to capture output instead of emitting it.
	 */
	public function __construct( $test_mode = false ) {
		$this->testMode = (bool) $test_mode;
	}

	/**
	 * Named constructor used by unit tests.
	 *
	 * @param bool $headers_already_sent Simulate output having been flushed
	 *                                   before the refusal is emitted.
	 * @return self
	 */
	public static function forTests( $headers_already_sent = false ) {
		$responder                       = new self( true );
		$responder->simulatedHeadersSent = (bool) $headers_already_sent;
		return $responder;
	}

	/**
	 * Cache directives sent with every refusal.
	 *
	 * Matches what WebShield sends on its splash page, so a refusal is never
	 * stored by a shared cache — an edge that caches a 403 under a .js URL
	 * takes the site's JavaScript down for every visitor, and origin never
	 * sees the repeat requests. Returned from a static method rather than an
	 * array-valued class constant because the latter is PHP 7.0+ syntax and
	 * this file must parse on PHP 5.6.
	 *
	 * @since 4.2.0
	 *
	 * @return array
	 */
	private static function noCacheHeaders() {
		return array(
			'Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0',
			'Pragma: no-cache',
			'cf-edge-cache: no-cache',
			// The date WordPress core itself uses in wp_get_nocache_headers().
			'Expires: Wed, 11 Jan 1984 05:00:00 GMT',
		);
	}

	/**
	 * Constants the page-cache and CDN plugins read to skip storing a response.
	 *
	 * The headers alone do not reach them: PHP runs output-buffer callbacks
	 * during shutdown, so a cache plugin whose ob_start() is already open sees
	 * the refusal body even though we exit before WordPress renders anything.
	 * That is the case for WP Rocket, W3 Total Cache and WP Super Cache, which
	 * open their buffer from an advanced-cache.php drop-in — before mu-plugins
	 * — and all three skip a response once DONOTCACHEPAGE is defined. WP
	 * Fastest Cache opens its buffer at regular-plugin load, after this class
	 * has already exited, so it never sees the refusal either way. Returned
	 * from a static method for the PHP 5.6 reason given on noCacheHeaders().
	 *
	 * @since 4.2.0
	 *
	 * @return array
	 */
	private static function noCacheConstants() {
		return array( 'DONOTCACHEPAGE', 'DONOTCACHEOBJECT', 'DONOTCACHEDB', 'DONOTCDN' );
	}

	/**
	 * Emit (or capture) the response matching $decision.
	 *
	 * @param RateLimitDecision $decision Decision from RateLimiter::check().
	 * @return void
	 */
	public function respond( $decision ) {
		if ( $decision->isAllowed() ) {
			return;
		}
		if ( ! $this->claimResponse( $decision ) ) {
			$this->captured['suppressed'] = true;
			return;
		}

		$headers = self::noCacheHeaders();
		if ( RateLimitDecision::ACTION_RATE_LIMIT === $decision->getAction() ) {
			$headers[] = 'Retry-After: ' . $decision->getRetryAfter();
			$body      = "Rate limit exceeded. Please retry later.\n";
		} else {
			$body = "Forbidden.\n";
		}
		$headers[] = 'Content-Type: text/plain; charset=UTF-8';

		$this->preventPluginCaching();
		foreach ( $headers as $line ) {
			$this->header( $line );
		}
		$this->write( $body );
		$this->terminate();
	}

	/**
	 * Take ownership of the response for $decision, and report whether we got it.
	 *
	 * Both ways a refusal can be dropped are settled here: output already
	 * committed, and a status that cannot be set. The second is only knowable
	 * by attempting it, which is why this claims rather than predicts — and why
	 * it is safe to do so. A status that sets successfully is the one the
	 * refusal wanted; a status that fails to set leaves nothing behind.
	 *
	 * respond() calls this itself, so callers that do not need the outcome in
	 * advance can ignore it. The Pipeline needs it, because it records what
	 * happened to the request and the enforced path never returns.
	 *
	 * Only call this for a refusal, and always follow it with respond() —
	 * a claim that nothing acts on leaves a status set on a response no one
	 * finishes. Repeat calls return the first outcome.
	 *
	 * @since 4.2.0
	 *
	 * @param RateLimitDecision $decision Decision from RateLimiter::check().
	 * @return bool True iff the refusal can still be emitted.
	 */
	public function claimResponse( $decision ) {
		if ( null !== $this->claimed ) {
			return $this->claimed;
		}
		if ( $this->headersAlreadySent() ) {
			$this->claimed = false;
			return false;
		}
		$this->claimed = $this->setStatus( $decision->getHttpStatus() );
		return $this->claimed;
	}

	/**
	 * Test-mode introspection.
	 *
	 * @return array
	 */
	public function captured() {
		return $this->captured;
	}

	/**
	 * Whether output has already been flushed, so no status or header can
	 * still be set.
	 *
	 * @since 4.2.0
	 *
	 * @return bool
	 */
	private function headersAlreadySent() {
		if ( $this->testMode ) {
			return $this->simulatedHeadersSent;
		}
		return headers_sent();
	}

	/**
	 * Emit or capture an HTTP status code.
	 *
	 * @param int $status HTTP status code.
	 * @return bool False when the status could not be set, so the caller must
	 *              not write a body it cannot attach a status to.
	 */
	private function setStatus( $status ) {
		if ( $this->testMode ) {
			$this->captured['status'] = $status;
			return true;
		}
		// @phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- required to set HTTP response code before WP loads.
		return false !== http_response_code( $status );
	}

	/**
	 * Emit or capture a single HTTP header line.
	 *
	 * PHP's header() reports nothing back, so its only failure mode —
	 * output already flushed — is caught by the headersAlreadySent() guard
	 * respond() applies before reaching here.
	 *
	 * @param string $line Full header line including name: value.
	 * @return void
	 */
	private function header( $line ) {
		if ( $this->testMode ) {
			$this->captured['headers'][] = $line;
			return;
		}
		// @phpcs:ignore WordPress.Security.EscapeOutput -- literal / integer header values only.
		header( $line );
	}

	/**
	 * Define (or capture) the cache opt-out constants.
	 *
	 * Only ever called once the refusal is going out. A request we gave up on
	 * is passed through to WordPress unchanged, and that page is still a
	 * normal cacheable page.
	 *
	 * @since 4.2.0
	 *
	 * @return void
	 */
	private function preventPluginCaching() {
		if ( $this->testMode ) {
			$this->captured['constants'] = self::noCacheConstants();
			return;
		}
		foreach ( self::noCacheConstants() as $name ) {
			if ( ! defined( $name ) ) {
				define( $name, true );
			}
		}
	}

	/**
	 * Emit or capture the response body.
	 *
	 * @param string $body Response body.
	 * @return void
	 */
	private function write( $body ) {
		if ( $this->testMode ) {
			$this->captured['body'] = $body;
			return;
		}
		// @phpcs:ignore WordPress.Security.EscapeOutput -- plain-text literal response body.
		echo $body;
	}

	/**
	 * Terminate the request (exit) or mark capture in test mode.
	 *
	 * @return void
	 */
	private function terminate() {
		if ( $this->testMode ) {
			$this->captured['exited'] = true;
			return;
		}
		exit;
	}
}
