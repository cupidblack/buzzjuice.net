<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * Compiled-regex matcher over categorised User-Agent signature lists.
 *
 * Accepts a map of category_name => (list of literal UA tokens | path to a
 * bundled PHP signature file). Each category's tokens are preg_quote'd and
 * joined into a single alternation, giving O(1) lookup per request. A UA
 * that contains any token under a category is classified as that category;
 * ties are resolved in registration order.
 *
 * Fail-open: malformed files yield empty categories; a regex that fails to
 * compile leaves the category non-matching rather than throwing.
 *
 * @since 4.0.0
 */
class UserAgentSignatures {

	/**
	 * Canonical category names. Passed to both the constructor (keys of the
	 * $categories map) and matchesCategory() — using the constants on both
	 * sides guarantees the wiring stays consistent.
	 */
	const CATEGORY_MALICIOUS     = 'malicious';
	const CATEGORY_SEARCH_ENGINE = 'search-engine';
	const CATEGORY_AI_CRAWLER    = 'ai-crawler';
	const CATEGORY_SEO_CRAWLER   = 'seo-crawler';

	/**
	 * Category name => compiled regex (or null if the category is empty).
	 *
	 * @var array
	 */
	private $patterns = array();

	/**
	 * Category name => list of non-empty literal tokens, in registration
	 * order. Retained alongside the compiled pattern so {@see matchedToken()}
	 * can report which signature produced a match.
	 *
	 * @var array
	 */
	private $tokens = array();

	/**
	 * Category name => raw provider-map source, removed once resolved.
	 *
	 * @var array
	 */
	private $provider_sources = array();

	/**
	 * Category name => map of lower-cased token => owning provider name.
	 *
	 * Only populated for categories a provider map was registered for, and
	 * only once that category's first lookup runs; a token absent from the
	 * map has no known owner.
	 *
	 * @var array
	 */
	private $providers = array();

	/**
	 * Register categories, their signature lists and their provider maps.
	 *
	 * Provider maps are stored as-is; like IpRangeLookup, the file I/O waits
	 * for the first lookup, so a request that never matches a bot signature
	 * — the overwhelming majority — never pays for the include.
	 *
	 * @param array $categories    Map of category_name => (array of literal tokens | path to PHP file).
	 * @param array $provider_maps Map of category_name => (provider map array | path to PHP file),
	 *                             each in the `provider => array('tokens' => list)` shape.
	 */
	public function __construct( $categories = array(), $provider_maps = array() ) {
		if ( is_array( $provider_maps ) ) {
			foreach ( $provider_maps as $name => $source ) {
				$this->provider_sources[ (string) $name ] = $source;
			}
		}
		if ( ! is_array( $categories ) ) {
			return;
		}
		foreach ( $categories as $name => $source ) {
			$name                    = (string) $name;
			$raw                     = BundledData::loadArrayFile( $source, 'signatures' );
			$filtered                = self::filterTokens( $raw );
			$this->tokens[ $name ]   = $filtered;
			$this->patterns[ $name ] = self::compile( $filtered );
		}
	}

	/**
	 * Return the first matching category for $ua, or null.
	 *
	 * @param string $ua User-Agent string.
	 * @return string|null
	 */
	public function classify( $ua ) {
		if ( ! is_string( $ua ) || '' === $ua ) {
			return null;
		}
		foreach ( $this->patterns as $name => $pattern ) {
			if ( null !== $pattern && 1 === preg_match( $pattern, $ua ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Whether $ua matches any token in $category.
	 *
	 * @param string $ua       User-Agent string.
	 * @param string $category Registered category name.
	 * @return bool
	 */
	public function matchesCategory( $ua, $category ) {
		if ( ! is_string( $ua ) || '' === $ua || ! isset( $this->patterns[ $category ] ) ) {
			return false;
		}
		// isset() above already excludes an unset key and a null (empty-category)
		// pattern, so $pattern is a compiled regex string here.
		$pattern = $this->patterns[ $category ];
		return 1 === preg_match( $pattern, $ua );
	}

	/**
	 * Return the signature token that matches $ua under $category, or ''.
	 *
	 * When several tokens of the category appear in the UA, the one occurring
	 * earliest in the string wins (ties resolve to registration order). The
	 * canonical token from the registered list is returned — not the substring
	 * as it appeared in the UA — so a spoofed lower-cased "gptbot" still yields
	 * the stored slug "GPTBot".
	 *
	 * @param string $ua       User-Agent string.
	 * @param string $category Registered category name.
	 * @return string Matched token, or '' when nothing matches.
	 */
	public function matchedToken( $ua, $category ) {
		if ( ! is_string( $ua ) || '' === $ua || ! isset( $this->tokens[ $category ] ) ) {
			return '';
		}
		$best_pos = null;
		$best_tok = '';
		foreach ( $this->tokens[ $category ] as $token ) {
			$pos = stripos( $ua, $token );
			if ( false === $pos ) {
				continue;
			}
			if ( null === $best_pos || $pos < $best_pos ) {
				$best_pos = $pos;
				$best_tok = $token;
			}
		}
		return $best_tok;
	}

	/**
	 * Return the provider that owns the signature token matching $ua under
	 * $category, or null when the token has no registered owner.
	 *
	 * The earliest *attributed* token wins, which is deliberately not the same
	 * rule as {@see matchedToken()}. That one reports the earliest token of any
	 * kind, and the UA is written by the client: a generic unmapped token in
	 * front of a real bot name ("Code GPTBot") would otherwise report no owner
	 * and drop the request back to the merged category lookup — the hole the
	 * maps exist to close. The reported bot slug and the provider can therefore
	 * name different tokens; the slug is for reporting, the provider decides
	 * which ranges are trusted, and only the second may be steered by the UA.
	 *
	 * A null result means "owner unknown", not "no bot matched": categories
	 * with no provider map, and UAs whose tokens are all missing from one, both
	 * land here so callers can keep their pre-map behaviour for them.
	 *
	 * @param string $ua       User-Agent string.
	 * @param string $category Registered category name.
	 * @return string|null Provider name, or null when unmapped.
	 */
	public function matchedProvider( $ua, $category ) {
		// array_key_exists, not isset: pathFor() yields null for a data file that
		// is present in neither the overlay nor the bundle, and isset() reads a
		// null value as absent — so the category would fall back to the merged
		// lookup without ever reaching the loader that reports it.
		if ( ! isset( $this->providers[ $category ] )
			&& ! array_key_exists( $category, $this->provider_sources ) ) {
			return null;
		}
		if ( ! is_string( $ua ) || '' === $ua || ! isset( $this->tokens[ $category ] ) ) {
			return null;
		}
		if ( array_key_exists( $category, $this->provider_sources ) ) {
			$this->providers[ $category ] = self::indexProviderTokens(
				BundledData::loadProviderTokens( $this->provider_sources[ $category ] )
			);
			unset( $this->provider_sources[ $category ] );
		}
		$best_pos      = null;
		$best_provider = null;
		foreach ( $this->tokens[ $category ] as $token ) {
			$key = strtolower( $token );
			if ( ! isset( $this->providers[ $category ][ $key ] ) ) {
				continue;
			}
			$pos = stripos( $ua, $token );
			if ( false === $pos ) {
				continue;
			}
			if ( null === $best_pos || $pos < $best_pos ) {
				$best_pos      = $pos;
				$best_provider = $this->providers[ $category ][ $key ];
			}
		}
		return $best_provider;
	}

	/**
	 * Enumerate registered category names.
	 *
	 * @return array Category names in registration order.
	 */
	public function categories() {
		return array_keys( $this->patterns );
	}

	/**
	 * Invert a provider => tokens map into lower-cased token => provider.
	 *
	 * The first provider claiming a token wins; the bundled maps are checked
	 * for duplicates by BundledSignaturesIntegrityTest.
	 *
	 * @param array $providers Map of provider name => list of tokens.
	 * @return array
	 */
	private static function indexProviderTokens( $providers ) {
		$out = array();
		foreach ( $providers as $provider => $tokens ) {
			foreach ( $tokens as $token ) {
				$key = strtolower( $token );
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = $provider;
				}
			}
		}
		return $out;
	}

	/**
	 * Reduce a raw token list to non-empty string tokens, preserving order.
	 *
	 * Empty strings are dropped defensively: an empty branch in the compiled
	 * alternation would match every input (a site-wide outage if it landed in
	 * the malicious category), and an empty token would confuse matchedToken().
	 *
	 * @param array $tokens Raw token list.
	 * @return array Filtered token list.
	 */
	private static function filterTokens( $tokens ) {
		$out = array();
		foreach ( $tokens as $token ) {
			if ( is_string( $token ) && '' !== $token ) {
				$out[] = $token;
			}
		}
		return $out;
	}

	/**
	 * Compile a list of filtered literal tokens into a single alternation regex.
	 *
	 * Every token is preg_quote'd before joining, so the resulting pattern is
	 * guaranteed valid for any string input — no runtime probe needed.
	 *
	 * @param array $tokens Filtered literal UA substrings to match.
	 * @return string|null Compiled pattern, or null when the list is empty.
	 */
	private static function compile( $tokens ) {
		$escaped = array();
		foreach ( $tokens as $token ) {
			$escaped[] = preg_quote( $token, '~' );
		}
		if ( empty( $escaped ) ) {
			return null;
		}
		return '~(?:' . implode( '|', $escaped ) . ')~i';
	}
}
