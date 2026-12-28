<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

use CloudLinux\Imunify\App\Debug;

/**
 * File path selector that prefers a runtime overlay over the shipped bundle.
 *
 * The plugin ships with a snapshot of bot/CDN/datacenter ranges and UA
 * signatures under inc/App/Bot/data/. SignatureRefresher refreshes the
 * volatile sources on a WP-Cron schedule and writes updated copies to an
 * overlay directory (typically wp-content/imunify-security/bot-data/);
 * this loader prefers an overlay file when present and falls through to
 * the bundled snapshot otherwise.
 *
 * Overlay presence is tested by readability — a missing overlay file
 * transparently falls back to the bundled snapshot. Failed overlay
 * fetches never propagate to the classifier.
 *
 * @since 4.0.0
 */
class BundledData {

	/**
	 * Absolute path to the shipped bundled data directory.
	 *
	 * @var string
	 */
	private $bundled_dir;

	/**
	 * Absolute path to the optional overlay directory, or null.
	 *
	 * @var string|null
	 */
	private $overlay_dir;

	/**
	 * Configure the loader with bundled and (optionally) overlay roots.
	 *
	 * @param string      $bundled_dir Absolute path to inc/App/Bot/data or equivalent.
	 * @param string|null $overlay_dir Optional absolute path to a writable overlay directory.
	 */
	public function __construct( $bundled_dir, $overlay_dir = null ) {
		$this->bundled_dir = self::trimTrailingSlash( (string) $bundled_dir );
		$this->overlay_dir = ( is_string( $overlay_dir ) && '' !== $overlay_dir )
			? self::trimTrailingSlash( $overlay_dir )
			: null;
	}

	/**
	 * Absolute path to the active copy of $relative, or null if neither exists.
	 *
	 * @param string $relative Path under the data root (e.g. "cdn-ip-ranges/cloudflare.php").
	 * @return string|null
	 */
	public function pathFor( $relative ) {
		if ( self::isUnsafePath( $relative ) ) {
			return null;
		}
		$tail = ltrim( $relative, '/' );

		if ( null !== $this->overlay_dir ) {
			$overlay = $this->overlay_dir . '/' . $tail;
			if ( is_file( $overlay ) ) {
				return $overlay;
			}
		}

		$bundled = $this->bundled_dir . '/' . $tail;
		if ( is_file( $bundled ) ) {
			return $bundled;
		}

		return null;
	}

	/**
	 * Enumerate every .php file directly under a sub-directory, merging overlay over bundled.
	 *
	 * Returns a map of file basename (without .php) → absolute path. When the same
	 * provider exists in both locations the overlay wins, matching pathFor() semantics.
	 *
	 * @param string $subdirectory A sub-directory of the data root (e.g. "bot-ip-ranges").
	 * @return array
	 */
	public function providersIn( $subdirectory ) {
		if ( self::isUnsafePath( $subdirectory ) ) {
			return array();
		}
		$subdirectory = trim( $subdirectory, '/' );
		$out          = array();

		foreach ( array( $this->overlay_dir, $this->bundled_dir ) as $base ) {
			if ( null === $base ) {
				continue;
			}
			$dir = $base . '/' . $subdirectory;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$matches = glob( $dir . '/*.php' );
			if ( ! is_array( $matches ) ) {
				continue;
			}
			foreach ( $matches as $file ) {
				$name = basename( $file, '.php' );
				if ( ! isset( $out[ $name ] ) ) {
					$out[ $name ] = $file;
				}
			}
		}

		return $out;
	}

	/**
	 * Strip a trailing slash from a directory path.
	 *
	 * @param string $path Directory path, possibly with a trailing slash.
	 * @return string
	 */
	private static function trimTrailingSlash( $path ) {
		return rtrim( $path, '/' );
	}

	/**
	 * Reject path values that could escape the data root.
	 *
	 * The loader is bounded to two fixed roots (bundled, overlay) and is never
	 * expected to receive attacker-influenced input. Defensive validation keeps
	 * it that way: callers that accidentally wire user data into a relative
	 * path argument cannot reach files above the configured root.
	 *
	 * Shared with SignatureRefresher, which applies the same rules when
	 * validating overlay-write targets.
	 *
	 * Rejects: non-strings, empty strings, paths with null bytes, absolute
	 * paths (leading `/`), and paths containing a `.` or `..` as a complete
	 * path segment. Literal filename containing dots (e.g. `foo..bar`) is
	 * allowed — the dots must be a full segment between slashes or at an
	 * endpoint to be rejected.
	 *
	 * @param mixed $path Relative path to vet.
	 * @return bool True when the path is disallowed.
	 */
	public static function isUnsafePath( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return true;
		}
		if ( false !== strpos( $path, "\0" ) ) {
			return true;
		}
		// Reject absolute paths on Unix (`/...`) and Windows (`\...`).
		if ( 0 === strpos( $path, '/' ) || 0 === strpos( $path, '\\' ) ) {
			return true;
		}
		// Reject `.` or `..` as a complete path segment, treating both `/`
		// (POSIX) and `\` (Windows) as directory separators. Literal
		// filenames containing dots (`foo..bar`) remain allowed.
		return 1 === preg_match( '~(^|[/\\\\])\.\.?([/\\\\]|$)~', $path );
	}

	/**
	 * Load a PHP return-array file and extract a named list of strings.
	 *
	 * Shared backing for IpRangeLookup and UserAgentSignatures: both pass
	 * either an in-memory array of strings or a path to a PHP file whose
	 * return value is a provenance-wrapped payload with a named key
	 * (`ranges` for CIDR lists, `signatures` for UA tokens). Missing
	 * files, parse errors, wrong-shape payloads, and non-string items are
	 * all collapsed to an empty list per the fail-open contract; parse
	 * failures surface via the plugin's existing error hook.
	 *
	 * @param mixed  $source Either a list of strings or a path to a PHP file.
	 * @param string $key    Payload key to extract when $source is a file.
	 * @return array List of string values, empty on any error.
	 */
	public static function loadArrayFile( $source, $key ) {
		if ( is_array( $source ) ) {
			return self::filterNonEmptyStrings( $source );
		}
		if ( ! is_string( $source ) || '' === $source || ! is_readable( $source ) ) {
			return array();
		}
		try {
			$data = include $source;
		} catch ( \Throwable $e ) {
			self::reportFailOpenError( 'data file include failed for ' . $source, $e->getMessage() );
			return array();
		}
		if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
			return array();
		}
		return self::filterNonEmptyStrings( $data[ $key ] );
	}

	/**
	 * Load a provider map file and extract each provider's UA token list.
	 *
	 * Accepts the same `providers` shape the rDNS suffix files use — a map of
	 * provider name => array with a `tokens` list — and returns only the token
	 * lists, keyed by provider. Providers with no usable token list are
	 * dropped. Fail-open like loadArrayFile(): a missing file, a parse error
	 * or a wrong-shape payload yields an empty map.
	 *
	 * @param mixed $source Either a provider map array or a path to a PHP file.
	 * @return array Map of provider name => list of UA tokens.
	 */
	public static function loadProviderTokens( $source ) {
		if ( is_array( $source ) ) {
			return self::filterProviderTokens( $source );
		}
		// Reported rather than silently empty, unlike the sibling loaders: an
		// empty map hands the whole category back to the merged lookup these
		// maps exist to replace, and nothing downstream can tell that
		// verification just got weaker.
		if ( ! is_string( $source ) || '' === $source || ! is_readable( $source ) ) {
			self::reportFailOpenError(
				'provider map unreadable: ' . ( is_string( $source ) ? $source : gettype( $source ) ),
				'category falls back to the merged provider lookup'
			);
			return array();
		}
		try {
			$data = include $source;
		} catch ( \Throwable $e ) {
			self::reportFailOpenError( 'provider map include failed for ' . $source, $e->getMessage() );
			return array();
		}
		if ( ! is_array( $data ) || ! isset( $data['providers'] ) || ! is_array( $data['providers'] ) ) {
			self::reportFailOpenError(
				'provider map has no providers key: ' . $source,
				'category falls back to the merged provider lookup'
			);
			return array();
		}
		return self::filterProviderTokens( $data['providers'] );
	}

	/**
	 * Load a pre-bucketed CIDR data file and return its structure.
	 *
	 * Expects a PHP return-array file with 'ranges_by_octet' and
	 * 'ranges_broad' keys as produced by bin/update-bot-data.php.
	 * Either key alone is enough: grouping is optional for a writer, so a
	 * file that puts every entry in 'ranges_broad' is valid and must not be
	 * discarded for lacking the other key. Files in the legacy flat-ranges
	 * format carry neither key and still return empty — callers must
	 * regenerate data files with the current build tooling.
	 *
	 * @param string $source Path to a PHP data file.
	 * @return array Array with 'by_octet' => array(int => array) and 'broad' => array.
	 */
	public static function loadBucketedFile( $source ) {
		$empty = array(
			'by_octet' => array(),
			'broad'    => array(),
		);

		if ( ! is_string( $source ) || '' === $source || ! is_readable( $source ) ) {
			return $empty;
		}

		try {
			$data = include $source;
		} catch ( \Throwable $e ) {
			self::reportFailOpenError( 'bucketed data file include failed for ' . $source, $e->getMessage() );
			return $empty;
		}

		if ( ! is_array( $data ) ) {
			return $empty;
		}

		$has_by_octet = isset( $data['ranges_by_octet'] ) && is_array( $data['ranges_by_octet'] );
		$has_broad    = isset( $data['ranges_broad'] ) && is_array( $data['ranges_broad'] );
		if ( ! $has_by_octet && ! $has_broad ) {
			return $empty;
		}

		$by_octet = array();
		if ( $has_by_octet ) {
			foreach ( $data['ranges_by_octet'] as $octet => $cidrs ) {
				if ( ! is_array( $cidrs ) || empty( $cidrs ) ) {
					continue;
				}
				$by_octet[ (int) $octet ] = $cidrs;
			}
		}
		$broad = $has_broad ? $data['ranges_broad'] : array();
		return array(
			'by_octet' => $by_octet,
			'broad'    => $broad,
		);
	}


	/**
	 * Surface a fail-open error through the plugin's established error hook.
	 *
	 * Swallows exceptions thrown by registered hook callbacks so fail-open
	 * call sites (classifier data loading, refresh spec iteration) never
	 * propagate a hook's own failure past the boundary they guard.
	 *
	 * Throttled to one report per hour per Sentry fingerprint — or per context
	 * label, for a caller that passes no fingerprint — because most callers sit
	 * on the per-request classification path where an ungated report is one
	 * Sentry event per page view. Callers on a cron schedule that need every
	 * occurrence pass $throttle = false.
	 *
	 * @param string     $context     Short label identifying the call site.
	 * @param string     $message     Detailed message body.
	 * @param array|null $fingerprint Optional Sentry fingerprint for cross-site grouping.
	 * @param array      $details     Optional extra values to attach to the event.
	 * @param bool       $throttle    Whether to gate the report on the hourly throttle. Default true.
	 *
	 * @return void
	 *
	 * @since 4.1.2
	 */
	public static function reportFailOpenError( $context, $message, $fingerprint = null, $details = array(), $throttle = true ) {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}
		$extra = is_array( $details ) ? $details : array();
		if ( is_array( $fingerprint ) ) {
			$extra['fingerprint'] = $fingerprint;
		}
		// Keyed off the fingerprint that actually reaches Sentry, so the
		// throttle buckets cannot diverge from the Sentry groups. Hashed
		// because the key is either that fingerprint or a context label, and a
		// context label carries a file path — too long for a transient key.
		// Null byte rather than a readable separator: no fingerprint component
		// can contain one, so two different fingerprints cannot produce the
		// same key and silence each other's Sentry group for the hour.
		$key = isset( $extra['fingerprint'] ) && is_array( $extra['fingerprint'] )
			? implode( "\0", $extra['fingerprint'] )
			: $context;
		try {
			// Inside the try: every caller is a fail-open path, so a throwing
			// object cache behind the transients must not reach the classifier.
			// nosemgrep: php.lang.security.weak-crypto.weak-crypto -- bounds the transient key length, not cryptography.
			if ( $throttle && ! Debug::throttleGate( 'bot_fail_open_' . md5( $key ) ) ) {
				return;
			}
			do_action(
				'imunify_security_set_error',
				E_NOTICE,
				'Bot ' . $context . ': ' . $message,
				'',
				0,
				$extra
			);
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Intentionally swallowed — a hook-callback throw must never
			// defeat a fail-open catch block. Exception first, because PHP 5.6
			// is a supported target and has no Throwable.
			unset( $e );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			unset( $e );
		}
	}

	/**
	 * Reduce a raw provider map to provider name => non-empty token list.
	 *
	 * @param array $providers Raw provider map.
	 * @return array
	 */
	private static function filterProviderTokens( $providers ) {
		$out = array();
		foreach ( $providers as $name => $info ) {
			if ( ! is_string( $name ) || '' === $name || ! is_array( $info ) ) {
				continue;
			}
			if ( ! isset( $info['tokens'] ) || ! is_array( $info['tokens'] ) ) {
				continue;
			}
			$tokens = self::filterNonEmptyStrings( $info['tokens'] );
			if ( empty( $tokens ) ) {
				continue;
			}
			$out[ $name ] = $tokens;
		}
		return $out;
	}

	/**
	 * Keep only non-empty strings, reindexed sequentially.
	 *
	 * Empty strings are toxic to `UserAgentSignatures::compile()`: an empty
	 * token produces `preg_quote('', ...)` === '' and the resulting
	 * alternation gets an empty branch, which matches every input. For the
	 * malicious category that would 403 every request on the site. Enforcing
	 * non-empty here covers both in-memory and file-backed sources with a
	 * single guard.
	 *
	 * @param array $items Raw list that may contain mixed / empty values.
	 * @return array
	 */
	private static function filterNonEmptyStrings( $items ) {
		$out = array();
		foreach ( $items as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$out[] = $item;
			}
		}
		return $out;
	}
}
