<?php
/**
 * OT_Traffic
 *
 * Classifies a visit as human, datacenter or bot.
 *
 * @package OpenTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OT_Traffic {

	/**
	 * Case-insensitive user-agent substrings of crawlers and automation tools.
	 */
	const BOT_UA_PATTERNS = array(
		'headlesschrome',
		'phantomjs',
		'playwright',
		'puppeteer',
		'selenium',
		'gptbot',
		'chatgpt-user',
		'claudebot',
		'claude-web',
		'anthropic-ai',
		'ccbot',
		'bytespider',
		'perplexitybot',
		'google-extended',
		'facebookexternalhit',
		'python-requests',
		'curl/',
		'wget/',
		'crawl',
		'spider',
	);

	/**
	 * ASNs of large cloud and hosting providers.
	 */
	const HOSTING_ASNS = array(
		'AS16509',  // Amazon.
		'AS14618',  // Amazon.
		'AS15169',  // Google.
		'AS396982', // Google Cloud.
		'AS8075',   // Microsoft.
		'AS14061',  // DigitalOcean.
		'AS24940',  // Hetzner.
		'AS16276',  // OVH.
		'AS63949',  // Linode / Akamai.
		'AS20473',  // Vultr / Choopa.
		'AS51167',  // Contabo.
		'AS31898',  // Oracle.
		'AS45102',  // Alibaba.
		'AS132203', // Tencent.
		'AS12876',  // Scaleway.
		'AS60781',  // Leaseweb.
		'AS16265',  // Leaseweb.
		'AS9009',   // M247.
		'AS13335',  // Cloudflare (also WARP VPN users).
	);

	/**
	 * Lower-case keywords in an AS name that indicate hosting.
	 */
	const HOSTING_KEYWORDS = array( 'hosting', 'datacenter', 'data center', 'cloud', 'server', 'vps' );

	/**
	 * Classify a visit. The first matching rule wins.
	 *
	 * @param string $user_agent Raw user agent.
	 * @param bool   $webdriver  navigator.webdriver as reported by the tracker.
	 * @param string $screen     Screen size such as "1920x1080".
	 * @param string $asn        ASN such as "AS14061", or ''.
	 * @param string $as_name    Network name, or ''.
	 * @return array { class: string, reason: string }
	 */
	public static function classify( $user_agent, $webdriver, $screen, $asn, $as_name ) {
		$ua = strtolower( trim( $user_agent ) );

		if ( '' === $ua ) {
			return self::result( 'bot', 'ua:empty' );
		}
		foreach ( self::BOT_UA_PATTERNS as $pattern ) {
			if ( false !== strpos( $ua, $pattern ) ) {
				return self::result( 'bot', 'ua:' . $pattern );
			}
		}
		// "bot" ending a word (Googlebot/, AhrefsBot/, bingbot) but not the Cubot phone brand.
		if ( preg_match( '/(?<!cu)bot\b/', $ua ) ) {
			return self::result( 'bot', 'ua:bot' );
		}
		if ( $webdriver ) {
			return self::result( 'bot', 'webdriver' );
		}
		if ( '' === $screen || '0x0' === $screen ) {
			return self::result( 'bot', '' === $screen ? 'screen:empty' : 'screen:0x0' );
		}

		$asn = strtoupper( $asn );
		if ( '' !== $asn && in_array( $asn, self::HOSTING_ASNS, true ) ) {
			return self::result( 'datacenter', 'asn:' . $asn );
		}
		$name = strtolower( $as_name );
		foreach ( self::HOSTING_KEYWORDS as $keyword ) {
			if ( '' !== $name && false !== strpos( $name, $keyword ) ) {
				return self::result( 'datacenter', 'keyword:' . $keyword );
			}
		}

		return self::result( 'human', '' );
	}

	/**
	 * Look up country and network of an IP via IPinfo Lite.
	 *
	 * Never throws or blocks for long: without a token, or on any failure, the
	 * ASN stays empty and the country falls back to proxy headers or 'Unknown'.
	 *
	 * @param string $ip Visitor IP.
	 * @return array { country_code: string, asn: string, as_name: string }
	 */
	public static function lookup_network( $ip ) {
		$empty = array(
			'country_code' => 'Unknown',
			'asn'          => '',
			'as_name'      => '',
		);

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			$empty['country_code'] = 'Local';
			return $empty;
		}

		$header_country = '';
		foreach ( array( 'HTTP_CF_IPCOUNTRY', 'HTTP_X_SUCURI_COUNTRY' ) as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) && preg_match( '/^[A-Za-z]{2}$/', (string) $_SERVER[ $header ] ) ) {
				$header_country = strtoupper( $_SERVER[ $header ] );
				break;
			}
		}

		$token = trim( (string) get_option( 'ot_ipinfo_token', '' ) );
		if ( '' === $token ) {
			$net = $empty;
		} else {
			// Only the shortened address leaves the site or ends up in a cache key.
			$ip  = self::shorten_ip( $ip );
			$key = 'ot_net_' . md5( $ip );
			$net = get_transient( $key );
			if ( ! is_array( $net ) ) {
				$net = self::fetch_ipinfo( $ip, $token );
				set_transient( $key, $net ?: $empty, $net ? 30 * DAY_IN_SECONDS : 12 * HOUR_IN_SECONDS );
				$net = $net ?: $empty;
			}
		}

		if ( '' !== $header_country ) {
			$net['country_code'] = $header_country;
		}

		return $net;
	}

	/**
	 * Zero the last octet (IPv4) or the last 80 bits (IPv6) of an address.
	 *
	 * @param string $ip Valid IP address.
	 * @return string Shortened IP address.
	 */
	private static function shorten_ip( $ip ) {
		$bytes = inet_pton( $ip );
		$size  = strlen( $bytes );

		return inet_ntop( str_pad( substr( $bytes, 0, 4 === $size ? 3 : 6 ), $size, "\0" ) );
	}

	/**
	 * Call IPinfo Lite with a 1 s timeout.
	 *
	 * @param string $ip    Shortened public IP.
	 * @param string $token API token.
	 * @return array|null Network data, or null on any failure.
	 */
	private static function fetch_ipinfo( $ip, $token ) {
		$response = wp_remote_get(
			'https://api.ipinfo.io/lite/' . rawurlencode( $ip ) . '?token=' . rawurlencode( $token ),
			array( 'timeout' => 1 )
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$country = isset( $data['country_code'] ) ? strtoupper( (string) $data['country_code'] ) : '';

		return array(
			'country_code' => preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'Unknown',
			'asn'          => isset( $data['asn'] ) ? substr( (string) $data['asn'], 0, 12 ) : '',
			'as_name'      => isset( $data['as_name'] ) ? mb_substr( (string) $data['as_name'], 0, 100 ) : '',
		);
	}

	/**
	 * Cloudflare edge ranges (https://www.cloudflare.com/ips/, fetched 2026-11-30).
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
		'141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
		'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
		'2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * Resolve the visitor IP from a $_SERVER-shaped array.
	 *
	 * Proxy headers are client-controlled, so each is trusted only from a peer
	 * that sets it: CF-Connecting-IP only from a Cloudflare edge; X-Forwarded-For
	 * and X-Real-IP only from a private/loopback proxy. In X-Forwarded-For the
	 * rightmost entry that is not a trusted proxy is the client, because a client
	 * can prepend anything it likes.
	 *
	 * @param array $server Server variables.
	 * @return string IP address or '0.0.0.0'.
	 */
	public static function resolve_client_ip( array $server ) {
		$remote = self::normalize_ip( isset( $server['REMOTE_ADDR'] ) ? $server['REMOTE_ADDR'] : '' );
		if ( '' === $remote ) {
			return '0.0.0.0';
		}

		if ( self::is_cloudflare( $remote ) ) {
			$ip = self::normalize_ip( isset( $server['HTTP_CF_CONNECTING_IP'] ) ? $server['HTTP_CF_CONNECTING_IP'] : '' );
			return '' !== $ip ? $ip : $remote;
		}

		if ( ! self::is_local( $remote ) ) {
			return $remote;
		}

		if ( ! empty( $server['HTTP_X_FORWARDED_FOR'] ) ) {
			foreach ( array_reverse( explode( ',', (string) $server['HTTP_X_FORWARDED_FOR'] ) ) as $entry ) {
				$ip = self::normalize_ip( $entry );
				if ( '' !== $ip && ! self::is_local( $ip ) && ! self::is_cloudflare( $ip ) ) {
					return $ip;
				}
			}
		}

		$ip = self::normalize_ip( isset( $server['HTTP_X_REAL_IP'] ) ? $server['HTTP_X_REAL_IP'] : '' );

		return '' !== $ip ? $ip : $remote;
	}

	/**
	 * Validate an IP and unwrap IPv4-mapped IPv6 (::ffff:a.b.c.d).
	 *
	 * @param mixed $ip Raw value.
	 * @return string Normalised IP or ''.
	 */
	private static function normalize_ip( $ip ) {
		$ip = trim( (string) $ip );
		if ( preg_match( '/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m ) ) {
			$ip = $m[1];
		}

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Private, loopback or reserved address.
	 *
	 * @param string $ip Valid IP.
	 * @return bool
	 */
	private static function is_local( $ip ) {
		return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether a valid IP lies in a Cloudflare edge range.
	 *
	 * @param string $ip Valid IP.
	 * @return bool
	 */
	private static function is_cloudflare( $ip ) {
		$bin = inet_pton( $ip );
		foreach ( self::CLOUDFLARE_RANGES as $cidr ) {
			list( $net, $bits ) = explode( '/', $cidr );
			$net_bin            = inet_pton( $net );
			if ( strlen( $net_bin ) !== strlen( $bin ) ) {
				continue;
			}
			$bytes = intdiv( (int) $bits, 8 );
			$rest  = (int) $bits % 8;
			if ( substr( $bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
				continue;
			}
			if ( 0 === $rest ) {
				return true;
			}
			$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
			if ( ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a classification result.
	 *
	 * @param string $class  Traffic class.
	 * @param string $reason Reason, cut to the column width.
	 * @return array
	 */
	private static function result( $class, $reason ) {
		return array(
			'class'  => $class,
			'reason' => substr( $reason, 0, 50 ),
		);
	}
}
