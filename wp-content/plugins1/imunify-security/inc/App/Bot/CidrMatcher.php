<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * CIDR range matching for IPv4 and IPv6.
 *
 * All methods fail open: malformed input returns false rather than throwing,
 * in keeping with the bot-protection subsystem's never-break-the-site principle.
 *
 * @since 4.0.0
 */
class CidrMatcher {

	/**
	 * Check whether an IP address falls within a CIDR block.
	 *
	 * @param string $ip   IP address (IPv4 or IPv6 textual form).
	 * @param string $cidr CIDR block in "network/prefix" form.
	 * @return bool True when $ip is inside $cidr; false on no match or invalid input.
	 */
	public static function matches( $ip, $cidr ) {
		if ( ! is_string( $ip ) || ! is_string( $cidr ) ) {
			return false;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		return self::matchesParsed( inet_pton( $ip ), $cidr );
	}

	/**
	 * Match a pre-parsed IP binary against a CIDR block.
	 *
	 * @param string $ip_bin Binary IP from inet_pton().
	 * @param string $cidr   CIDR block in "network/prefix" form.
	 * @return bool
	 */
	private static function matchesParsed( $ip_bin, $cidr ) {
		if ( ! is_string( $cidr ) ) {
			return false;
		}

		$slash_pos = strpos( $cidr, '/' );
		if ( false === $slash_pos ) {
			return false;
		}

		$network    = substr( $cidr, 0, $slash_pos );
		$prefix_str = substr( $cidr, $slash_pos + 1 );

		if ( '' === $prefix_str || ! ctype_digit( $prefix_str ) ) {
			return false;
		}
		$prefix = (int) $prefix_str;

		if ( false === filter_var( $network, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$net_bin = inet_pton( $network );
		$cmp_bin = $ip_bin;

		if ( 16 === strlen( $cmp_bin ) && 4 === strlen( $net_bin ) ) {
			$mapped_prefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
			if ( substr( $cmp_bin, 0, 12 ) === $mapped_prefix ) {
				$cmp_bin = substr( $cmp_bin, 12 );
			}
		}

		if ( strlen( $cmp_bin ) !== strlen( $net_bin ) ) {
			return false;
		}

		$max_prefix = strlen( $net_bin ) * 8;
		if ( $prefix < 0 || $prefix > $max_prefix ) {
			return false;
		}

		if ( 0 === $prefix ) {
			return true;
		}

		$whole_bytes = (int) ( $prefix / 8 );
		$remainder   = $prefix % 8;

		if ( $whole_bytes > 0 && substr( $cmp_bin, 0, $whole_bytes ) !== substr( $net_bin, 0, $whole_bytes ) ) {
			return false;
		}

		if ( $remainder > 0 ) {
			$mask     = ( 0xff << ( 8 - $remainder ) ) & 0xff;
			$ip_byte  = ord( $cmp_bin[ $whole_bytes ] );
			$net_byte = ord( $net_bin[ $whole_bytes ] );
			if ( ( $ip_byte & $mask ) !== ( $net_byte & $mask ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check whether an IP address falls within any of the given CIDR blocks.
	 *
	 * Short-circuits on the first match. Invalid CIDRs in the list are skipped
	 * silently rather than aborting the search.
	 *
	 * @param string $ip    IP address (IPv4 or IPv6 textual form).
	 * @param array  $cidrs List of CIDR blocks.
	 * @return bool True when $ip is inside at least one CIDR; false otherwise.
	 */
	public static function matchesAny( $ip, $cidrs ) {
		if ( ! is_array( $cidrs ) ) {
			return false;
		}
		foreach ( $cidrs as $cidr ) {
			if ( self::matches( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check whether an IP falls within any CIDR in a first-octet-bucketed structure.
	 *
	 * @param string $ip       IP address (IPv4 or IPv6 textual form).
	 * @param array  $bucketed Array with 'by_octet' => array(int => array of CIDRs)
	 *                         and 'broad' => array of CIDRs.
	 * @return bool
	 */
	public static function matchesAnyBucketed( $ip, $bucketed ) {
		return self::searchBuckets( $ip, $bucketed, null );
	}

	/**
	 * Bucketed match over groups whose CIDRs are array KEYS and whose values
	 * are expiration timestamps — the shape the agent writes into
	 * ip_whitelist.php. An entry counts only while it is still active
	 * (expiration 0 means "never expires"). An expired entry is skipped and
	 * the search continues: entries may overlap, so a permanent entry must
	 * still win after an expired one was examined first.
	 *
	 * @since 4.1.1
	 *
	 * @param string $ip       IP address (IPv4 or IPv6 textual form).
	 * @param array  $bucketed Array with 'by_octet' => array(int => array of CIDR => expiration)
	 *                         and 'broad' => array of CIDR => expiration.
	 * @param int    $now      Unix timestamp to compare expirations against.
	 * @return bool
	 */
	public static function matchesAnyBucketedMap( $ip, $bucketed, $now ) {
		return self::searchBuckets( $ip, $bucketed, (int) $now );
	}

	/**
	 * Try the group matching $ip's first octet, then the ungrouped 'broad' entries.
	 *
	 * @param string   $ip       IP address (IPv4 or IPv6 textual form).
	 * @param array    $bucketed Bucketed structure with 'by_octet' and 'broad' keys.
	 * @param int|null $now      Null for plain CIDR lists; a timestamp for
	 *                           CIDR-keyed maps carrying expirations.
	 * @return bool
	 */
	private static function searchBuckets( $ip, $bucketed, $now ) {
		if ( ! is_string( $ip ) || '' === $ip || ! is_array( $bucketed ) ) {
			return false;
		}
		$by_octet = isset( $bucketed['by_octet'] ) && is_array( $bucketed['by_octet'] )
			? $bucketed['by_octet'] : array();
		$broad    = isset( $bucketed['broad'] ) && is_array( $bucketed['broad'] )
			? $bucketed['broad'] : array();

		if ( empty( $by_octet ) && empty( $broad ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton emits a warning for malformed input; suppression is intentional.
		$ip_bin = @inet_pton( $ip );
		if ( false === $ip_bin ) {
			return false;
		}

		// Demap IPv6-mapped IPv4 for bucket selection.
		$lookup_bin = $ip_bin;
		if ( 16 === strlen( $ip_bin ) ) {
			$mapped_prefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
			if ( substr( $ip_bin, 0, 12 ) === $mapped_prefix ) {
				$lookup_bin = substr( $ip_bin, 12 );
			}
		}

		$octet = ord( $lookup_bin[0] );

		if ( isset( $by_octet[ $octet ] ) && is_array( $by_octet[ $octet ] )
			&& self::searchGroup( $ip_bin, $by_octet[ $octet ], $now ) ) {
			return true;
		}

		return self::searchGroup( $ip_bin, $broad, $now );
	}

	/**
	 * Scan one bucket for a CIDR containing $ip_bin.
	 *
	 * @param string   $ip_bin Binary IP from inet_pton().
	 * @param array    $group  Either a list of CIDRs, or a CIDR => expiration map.
	 * @param int|null $now    Null for a plain list; a timestamp for a map.
	 * @return bool
	 */
	private static function searchGroup( $ip_bin, $group, $now ) {
		foreach ( $group as $key => $value ) {
			if ( null === $now ) {
				$cidr = $value;
			} else {
				$cidr    = $key;
				$expires = (int) $value;
				if ( 0 !== $expires && $expires <= $now ) {
					continue;
				}
			}
			if ( self::matchesParsed( $ip_bin, $cidr ) ) {
				return true;
			}
		}
		return false;
	}
}
