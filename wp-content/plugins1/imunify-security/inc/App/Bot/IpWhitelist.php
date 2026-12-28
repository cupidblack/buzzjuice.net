<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * Membership test against the Imunify360 local IP whitelist.
 *
 * The agent exports the manual WHITE iplist entries to
 * wp-content/imunify-security/ip_whitelist.php as a PHP return-array
 * literal, bucketed by the network address's first byte:
 *
 *     return array(
 *         'ranges_by_octet' => array( 10 => array( '10.0.0.0/8' => 0 ) ),
 *         'ranges_broad'    => array( '0.0.0.0/0' => 0 ),
 *     );
 *
 * The CIDR is the array key and the value is the entry's expiration as a
 * Unix timestamp, where 0 means "never expires". Loading goes through
 * BundledData::loadBucketedFile(), the same guarded plain-include the
 * bundled bot ranges use, so a missing, unreadable, or unparseable file
 * whitelists nothing instead of raising. That is also what makes the
 * plugin work on a server whose agent does not export the file yet.
 *
 * The file is read at most once per request, and only the bucket matching
 * the client IP is scanned, so the match itself stays flat as the whitelist
 * grows. The include does not: PHP materialises the whole array per request,
 * measured at roughly 0.33us per entry. Small whitelists are free; if the
 * export is ever capped in the thousands, split it into one file per octet so
 * a request compiles only its own bucket.
 *
 * @since 4.1.1
 */
class IpWhitelist {

	/**
	 * Directory under wp-content that holds the agent-written data files.
	 */
	const DATA_DIR = 'imunify-security';

	/**
	 * Name of the agent-written export inside {@see DATA_DIR}.
	 */
	const FILE_NAME = 'ip_whitelist.php';

	/**
	 * Absolute path to the export, or '' when no path was supplied.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Bucketed entries as returned by BundledData::loadBucketedFile(), or
	 * null before the first lookup.
	 *
	 * @var array|null
	 */
	private $entries = null;

	/**
	 * Point the lookup at an export path.
	 *
	 * @param string $path Absolute path to ip_whitelist.php.
	 */
	public function __construct( $path ) {
		$this->path = (string) $path;
	}

	/**
	 * Build the lookup for a site's wp-content directory.
	 *
	 * @param string $wp_content_dir Absolute path to wp-content.
	 * @return IpWhitelist
	 */
	public static function forContentDir( $wp_content_dir ) {
		return new self(
			rtrim( (string) $wp_content_dir, '/' ) . '/' . self::DATA_DIR . '/' . self::FILE_NAME
		);
	}

	/**
	 * Whether $ip is covered by an entry that has not expired.
	 *
	 * @param string   $ip  Anti-spoofed client IP, IPv4 or IPv6 textual form.
	 * @param int|null $now Unix timestamp to evaluate expirations against; defaults to time().
	 * @return bool
	 */
	public function isWhitelisted( $ip, $now = null ) {
		if ( ! is_string( $ip ) || '' === $ip ) {
			return false;
		}
		if ( null === $this->entries ) {
			// Targeted, not the bare form: clearing the whole stat and realpath
			// cache would make every later file operation in the request redo
			// work it had already cached. Matches OptOutFlag and
			// MuLoader::loadPluginConfig, which read the same directory.
			clearstatcache( true, $this->path );
			$this->entries = BundledData::loadBucketedFile( $this->path );
		}
		return CidrMatcher::matchesAnyBucketedMap(
			$ip,
			$this->entries,
			null === $now ? time() : (int) $now
		);
	}
}
