<?php
/**
 * Copyright (с) Cloud Linux GmbH & Cloud Linux Software, Inc 2010-2025 All Rights Reserved
 *
 * Licensed under CLOUD LINUX LICENSE AGREEMENT
 * https://www.cloudlinux.com/legal/
 */

namespace CloudLinux\Imunify\App\Bot;

/**
 * Decides whether a request started on the same machine as the site, so the
 * automated tools a hosting provider runs there are not rate limited as bots.
 *
 * Two decisions here are not derivable from the code and must not be
 * "simplified" back:
 *
 * The comparison uses the raw REMOTE_ADDR, never {@see RealIpResolver}'s
 * output, because the resolved value can come out of a request header.
 *
 * A forwarding header does not disqualify a request. A proxy tier on the same
 * box — nginx in front of Apache, Varnish in between — sets X-Forwarded-For on
 * every hop, so a hoster's script calling http://127.0.0.1/ arrives carrying
 * one whose entries are all local. Rejecting on presence would exempt nothing
 * at all on the common managed-hosting layout, which is the layout this exists
 * for. So every hop has to be local instead.
 *
 * The user-agent guard stops real visitors being exempted, and it has no
 * exceptions: behind a same-machine proxy every visitor arrives as 127.0.0.1,
 * so without it the exemption would cover the whole site. It is a false-
 * positive guard and nothing more — the user agent is client-controlled, so it
 * stops no attacker who knows the rule.
 *
 * Accepted limitation, decided deliberately rather than overlooked: wherever
 * REMOTE_ADDR is a local address for reasons outside this plugin's control, the
 * user agent is the only remaining gate and anyone can satisfy it. That covers
 * a same-machine proxy setting none of the headers above (plain proxy_pass, or
 * an L4 relay), and shared hosting, where co-tenants share both the machine and
 * SERVER_ADDR. Neither is a misconfiguration, and on the first the caller can
 * be anyone on the Internet rather than someone on the machine. What an exempt
 * request skips is classification, rate limiting, any rate-limit block already
 * held against the address, and the statistics rows; the honeypot is evaluated
 * before the allowlist in {@see Pipeline}, and the WAF and the IP whitelist are
 * separate paths this does not touch.
 *
 * Identifying the caller instead of the address is not possible here, because
 * the traffic this exists for is the hosting provider's own tooling, which is
 * not this WordPress install and so cannot carry a proof this plugin can mint.
 *
 * @since 4.1.1
 */
class SelfOriginDetector {

	/**
	 * Binary form of SERVER_ADDR, or '' when it is absent or malformed.
	 *
	 * @var string
	 */
	private $serverAddr;

	/**
	 * SERVER_ADDR as given, for {@see cameFromOutside()}.
	 *
	 * @var string
	 */
	private $serverAddrText;

	/**
	 * CDN origin detector, or null when CDN ranges are unavailable.
	 *
	 * @var CdnDetector|null
	 */
	private $cdn;

	/**
	 * Build a detector over this request's server address.
	 *
	 * @param string           $server_addr $_SERVER['SERVER_ADDR'].
	 * @param CdnDetector|null $cdn         CDN origin detector.
	 */
	public function __construct( $server_addr, $cdn = null ) {
		$this->serverAddr     = self::toBinary( $server_addr );
		$this->serverAddrText = is_string( $server_addr ) ? $server_addr : '';
		$this->cdn            = $cdn instanceof CdnDetector ? $cdn : null;
	}

	/**
	 * Headers carrying the addresses a request was relayed through. Ones that
	 * only describe the original scheme or host (x-forwarded-proto,
	 * x-forwarded-host) are left out: plenty of same-machine proxies set those
	 * on genuinely local traffic.
	 *
	 * @return array Lower-case header names.
	 */
	public static function proxyChainHeaders() {
		return array(
			'x-forwarded-for',
			'x-real-ip',
		);
	}

	/**
	 * Headers whose mere presence means the request reached us from outside: no
	 * same-machine proxy sets any of them. Kept in step with the CDN headers
	 * {@see RealIpResolver} trusts. `Forwarded` (RFC 7239) is here rather than
	 * chain-walked because no common local proxy emits it, so a stack that does
	 * simply loses the exemption — the safe direction.
	 *
	 * @return array Lower-case header names.
	 */
	public static function externalOriginHeaders() {
		return array(
			'forwarded',
			'cf-connecting-ip',
			'true-client-ip',
			'cloudfront-viewer-address',
			'fastly-client-ip',
			'x-sucuri-clientip',
			'incap-client-ip',
		);
	}

	/**
	 * Whether anything the request carries names an address outside this
	 * machine, or is too malformed to reason about.
	 *
	 * @param array  $headers     Request headers with lower-case names.
	 * @param string $server_addr $_SERVER['SERVER_ADDR'].
	 * @return bool
	 */
	public static function cameFromOutside( $headers, $server_addr ) {
		if ( ! is_array( $headers ) ) {
			return false;
		}
		foreach ( self::externalOriginHeaders() as $header ) {
			if ( array_key_exists( $header, $headers ) ) {
				return true;
			}
		}
		$server = self::toBinary( $server_addr );
		foreach ( self::proxyChainHeaders() as $header ) {
			if ( ! array_key_exists( $header, $headers ) ) {
				continue;
			}
			if ( ! self::everyHopIsLocal( $headers[ $header ], $server ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether this request started on the same machine as the site.
	 *
	 * @param string $remote_addr Raw $_SERVER['REMOTE_ADDR'].
	 * @param array  $headers     Request headers with lower-case names, as
	 *                            {@see Pipeline} builds them.
	 * @param string $ua          Request User-Agent.
	 * @return bool
	 */
	public function isSameServer( $remote_addr, $headers, $ua ) {
		$remote = self::toBinary( $remote_addr );
		if ( '' === $remote ) {
			return false;
		}
		if ( ! self::isLoopback( $remote ) && ( '' === $this->serverAddr || $remote !== $this->serverAddr ) ) {
			return false;
		}
		// User agent first: it rejects real visitor traffic without parsing
		// anything, and on a proxied site every visitor arrives from a local
		// address like this one.
		return self::isInternalUserAgent( $ua )
			&& ! self::cameFromOutside( $headers, $this->serverAddrText )
			&& ! $this->isKnownCdn( $remote );
	}

	/**
	 * Whether the user agent is one an internal caller sends: absent, or
	 * WordPress's own HTTP client.
	 *
	 * Matched case-insensitively — the address guards are what keep an
	 * outsider out, so there is nothing to gain from being strict here and a
	 * host that rewrites the agent's case to lose.
	 *
	 * @param mixed $ua Request User-Agent, typed loosely on purpose.
	 * @return bool
	 */
	private static function isInternalUserAgent( $ua ) {
		if ( ! is_string( $ua ) ) {
			return false;
		}
		$ua = trim( $ua );
		return '' === $ua || 0 === stripos( $ua, 'WordPress/' );
	}

	/**
	 * Whether a proxy-chain header value names local addresses only. A value
	 * that is empty, or that carries an entry which is not an IP address, is
	 * not something we can reason about, so it reads as "not local".
	 *
	 * @param mixed  $value  Raw header value.
	 * @param string $server Binary SERVER_ADDR, or '' when unavailable.
	 * @return bool
	 */
	private static function everyHopIsLocal( $value, $server ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		foreach ( explode( ',', $value ) as $hop ) {
			$bin = self::hopToBinary( $hop );
			if ( '' === $bin ) {
				return false;
			}
			if ( ! self::isLoopback( $bin ) && ( '' === $server || $bin !== $server ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Binary form of one proxy-chain entry, or '' when the entry is not an
	 * address with an optional port. The entry is validated whole before the
	 * port is dropped: cutting at the first colon instead would read
	 * "127.0.0.1:garbage" and "127.0.0.1:" as plain loopback, and
	 * "[::1]garbage" as plain ::1.
	 *
	 * @param string $hop One comma-separated entry of a proxy-chain header.
	 * @return string
	 */
	private static function hopToBinary( $hop ) {
		$hop = trim( $hop );
		if ( '' === $hop ) {
			return '';
		}
		if ( '[' === $hop[0] ) {
			if ( ! preg_match( '/^\[([0-9A-Fa-f:.]+)\](?::[0-9]{1,5})?$/', $hop, $matches ) ) {
				return '';
			}
			return self::toBinary( $matches[1] );
		}
		// One colon is the only thing separating "IPv4:port" from a bare IPv6
		// address, which carries two or more.
		if ( 1 === substr_count( $hop, ':' ) ) {
			if ( ! preg_match( '/^([0-9.]+):[0-9]{1,5}$/', $hop, $matches ) ) {
				return '';
			}
			return self::toBinary( $matches[1] );
		}
		return self::toBinary( $hop );
	}

	/**
	 * Whether an address belongs to a CDN provider we know about.
	 *
	 * @param string $remote Binary REMOTE_ADDR.
	 * @return bool
	 */
	private function isKnownCdn( $remote ) {
		if ( null === $this->cdn ) {
			return false;
		}
		$textual = inet_ntop( $remote );
		return is_string( $textual ) && $this->cdn->isKnownCdn( $textual );
	}

	/**
	 * Tested directly rather than through {@see CidrMatcher}, which would
	 * re-parse both range strings on every request: 127.0.0.0/8 is a single
	 * leading byte and ::1 is one exact value.
	 *
	 * @param string $bin Binary address from {@see toBinary()}.
	 * @return bool
	 */
	private static function isLoopback( $bin ) {
		if ( 4 === strlen( $bin ) ) {
			return "\x7f" === $bin[0];
		}
		return 16 === strlen( $bin ) && str_repeat( "\x00", 15 ) . "\x01" === $bin;
	}

	/**
	 * Binary form of an IP so equality holds across every textual spelling of
	 * the same address, or '' on anything that is not an IP. IPv4-mapped IPv6
	 * is reduced to its IPv4 form.
	 *
	 * @param mixed $ip IP address in textual form.
	 * @return string
	 */
	private static function toBinary( $ip ) {
		if ( ! is_string( $ip ) || '' === $ip ) {
			return '';
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$bin = inet_pton( $ip );
		if ( false === $bin ) {
			return '';
		}
		$mapped_prefix = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";
		if ( 16 === strlen( $bin ) && substr( $bin, 0, 12 ) === $mapped_prefix ) {
			return substr( $bin, 12 );
		}
		return $bin;
	}
}
