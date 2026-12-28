<?php

define( 'ABSPATH', '/tmp/wordpress/' );

require __DIR__ . '/../open-tracker/includes/class-ot-traffic.php';

function ot_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		fwrite( STDERR, $message . PHP_EOL );
		fwrite( STDERR, 'Expected: ' . var_export( $expected, true ) . PHP_EOL );
		fwrite( STDERR, 'Actual:   ' . var_export( $actual, true ) . PHP_EOL );
		exit( 1 );
	}
}

$chrome = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

// --- classify ---

$r = OT_Traffic::classify( 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 HeadlessChrome/120.0 Safari/537.36', false, '1920x1080', '', '' );
ot_assert_same( 'bot', $r['class'], 'HeadlessChrome UA is a bot.' );
ot_assert_same( 0, strpos( $r['reason'], 'ua:' ), 'UA match reason starts with ua:.' );

$r = OT_Traffic::classify( '', false, '1920x1080', '', '' );
ot_assert_same( array( 'class' => 'bot', 'reason' => 'ua:empty' ), $r, 'Empty UA is a bot.' );

$r = OT_Traffic::classify( $chrome, true, '1920x1080', '', '' );
ot_assert_same( array( 'class' => 'bot', 'reason' => 'webdriver' ), $r, 'navigator.webdriver marks a bot.' );

$r = OT_Traffic::classify( $chrome, false, '0x0', '', '' );
ot_assert_same( array( 'class' => 'bot', 'reason' => 'screen:0x0' ), $r, '0x0 screen marks a bot.' );

$r = OT_Traffic::classify( $chrome, false, '', '', '' );
ot_assert_same( array( 'class' => 'bot', 'reason' => 'screen:empty' ), $r, 'Empty screen marks a bot.' );

$r = OT_Traffic::classify( $chrome, false, '1920x1080', 'AS14061', 'DigitalOcean, LLC' );
ot_assert_same( array( 'class' => 'datacenter', 'reason' => 'asn:AS14061' ), $r, 'Listed hosting ASN is datacenter.' );

$r = OT_Traffic::classify( $chrome, false, '1920x1080', 'AS99999', 'Example Cloud Hosting BV' );
ot_assert_same( array( 'class' => 'datacenter', 'reason' => 'keyword:hosting' ), $r, 'Hosting keyword in AS name is datacenter.' );

$r = OT_Traffic::classify( $chrome, false, '1920x1080', 'AS13335', 'Cloudflare, Inc.' );
ot_assert_same( 'datacenter', $r['class'], 'Cloudflare (WARP/VPN user) is datacenter, not bot.' );

$r = OT_Traffic::classify( 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)', false, '1920x1080', 'AS8075', 'Microsoft Corporation' );
ot_assert_same( 'bot', $r['class'], 'Bot UA wins over datacenter ASN.' );

$r = OT_Traffic::classify( 'Mozilla/5.0 (Linux; Android 11; CUBOT_X50) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36', false, '720x1600', '', '' );
ot_assert_same( 'human', $r['class'], 'Cubot phone is not a bot.' );
$r = OT_Traffic::classify( 'Mozilla/5.0 (Linux; Android 12; CUBOT KINGKONG 7) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36', false, '720x1600', '', '' );
ot_assert_same( 'human', $r['class'], 'Cubot phone with a space is not a bot.' );
foreach ( array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', 'Mozilla/5.0 (compatible; YandexBot/3.0)', 'Mozilla/5.0 (compatible; bingbot/2.0)' ) as $ua ) {
	$r = OT_Traffic::classify( $ua, false, '1920x1080', '', '' );
	ot_assert_same( 'bot', $r['class'], "Crawler UA is a bot: $ua" );
}

$r = OT_Traffic::classify( $chrome, false, '1920x1080', 'AS1136', 'KPN B.V.' );
ot_assert_same( array( 'class' => 'human', 'reason' => '' ), $r, 'Residential ISP is human.' );

$r = OT_Traffic::classify( $chrome, false, '390x844', '', '' );
ot_assert_same( array( 'class' => 'human', 'reason' => '' ), $r, 'No ASN data is human.' );

$r = OT_Traffic::classify( str_repeat( 'x', 200 ) . 'bot', false, '1x1', '', '' );
ot_assert_same( true, strlen( $r['reason'] ) <= 50, 'Reason fits in 50 chars.' );

// --- resolve_client_ip ---

ot_assert_same( '203.0.113.7', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.1' ) ), 'XFF trusted behind loopback proxy.' );
ot_assert_same( '10.0.0.5', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '10.0.0.5', 'HTTP_CF_CONNECTING_IP' => '198.51.100.2' ) ), 'CF header from a non-Cloudflare proxy is ignored.' );
ot_assert_same( '81.204.1.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '173.245.48.5', 'HTTP_CF_CONNECTING_IP' => '81.204.1.1' ) ), 'CF header trusted from a Cloudflare IPv4 edge.' );
ot_assert_same( '2001:db8::7', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '2606:4700::1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::7' ) ), 'CF header trusted from a Cloudflare IPv6 edge.' );
ot_assert_same( '172.64.0.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '172.64.0.1', 'HTTP_X_FORWARDED_FOR' => '81.204.1.1' ) ), 'Cloudflare edge without CF header keeps its own address.' );
ot_assert_same( '127.0.0.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '81.204.1.1' ) ), 'Forged CF header through a local proxy is ignored.' );
ot_assert_same( '203.0.113.9', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '81.204.1.1, 203.0.113.9' ) ), 'Rightmost untrusted XFF entry wins over a client-supplied one.' );
ot_assert_same( '81.204.1.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '81.204.1.1, 162.158.1.1' ) ), 'Cloudflare edge in XFF is skipped (Cloudflare -> local proxy).' );
ot_assert_same( '81.204.1.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '::ffff:81.204.1.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4' ) ), 'IPv4-mapped IPv6 peer is a public IPv4 client.' );
ot_assert_same( '203.0.113.7', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '::ffff:127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '::ffff:203.0.113.7' ) ), 'IPv4-mapped loopback proxy and forwarded value are unwrapped.' );
ot_assert_same( '45.55.1.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '45.55.1.1', 'HTTP_X_FORWARDED_FOR' => '81.204.1.1' ) ), 'Forged XFF from public address is ignored.' );
ot_assert_same( '2001:db8::5', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '::1', 'HTTP_X_REAL_IP' => '2001:db8::5' ) ), 'X-Real-IP trusted behind IPv6 loopback.' );
ot_assert_same( '0.0.0.0', OT_Traffic::resolve_client_ip( array() ), 'No address yields 0.0.0.0.' );
ot_assert_same( '127.0.0.1', OT_Traffic::resolve_client_ip( array( 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'garbage' ) ), 'Invalid forwarded value falls back to REMOTE_ADDR.' );

// --- lookup_network (WordPress functions stubbed) ---

$ot_options    = array();
$ot_transients = array();
$ot_http_calls = 0;
$ot_http_reply = array( 'code' => 200, 'body' => '' );

function get_option( $name, $default = false ) {
	global $ot_options;
	return array_key_exists( $name, $ot_options ) ? $ot_options[ $name ] : $default;
}
function get_transient( $key ) {
	global $ot_transients;
	return array_key_exists( $key, $ot_transients ) ? $ot_transients[ $key ] : false;
}
function set_transient( $key, $value, $ttl ) {
	global $ot_transients;
	$ot_transients[ $key ] = $value;
	return true;
}
function wp_remote_get( $url, $args = array() ) {
	global $ot_http_calls, $ot_http_reply, $ot_http_url;
	$ot_http_calls++;
	$ot_http_url = $url;
	return $ot_http_reply;
}
function is_wp_error( $thing ) {
	return false;
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

function ot_reset_lookup( $token, $code, $body ) {
	global $ot_options, $ot_transients, $ot_http_calls, $ot_http_reply;
	$ot_options    = '' === $token ? array() : array( 'ot_ipinfo_token' => $token );
	$ot_transients = array();
	$ot_http_calls = 0;
	$ot_http_reply = array( 'code' => $code, 'body' => $body );
	$_SERVER       = array();
}

$do_body = '{"ip":"159.203.1.1","asn":"AS14061","as_name":"DigitalOcean, LLC","as_domain":"digitalocean.com","country_code":"US","country":"United States"}';

ot_reset_lookup( 'tok123', 200, $do_body );
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( array( 'country_code' => 'US', 'asn' => 'AS14061', 'as_name' => 'DigitalOcean, LLC' ), $net, 'IPinfo Lite result is mapped.' );
ot_assert_same( 'https://api.ipinfo.io/lite/159.203.1.0?token=tok123', $ot_http_url, 'IPinfo Lite gets the IPv4 address without its last octet.' );
OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( 1, $ot_http_calls, 'Second lookup is served from the transient.' );
OT_Traffic::lookup_network( '159.203.1.200' );
ot_assert_same( 1, $ot_http_calls, 'Address in the same /24 shares the cached lookup.' );
ot_assert_same( array( 'ot_net_' . md5( '159.203.1.0' ) ), array_keys( $ot_transients ), 'Cache key is built from the shortened address.' );

ot_reset_lookup( 'tok123', 200, $do_body );
$net = OT_Traffic::lookup_network( '2604:a880:4:5:6:7:8:9' );
ot_assert_same( 'AS14061', $net['asn'], 'IPv6 lookup works.' );
ot_assert_same( 'https://api.ipinfo.io/lite/2604%3Aa880%3A4%3A%3A?token=tok123', $ot_http_url, 'IPinfo Lite gets the first 48 bits of the IPv6 address, URL-encoded.' );
OT_Traffic::lookup_network( '2604:a880::5' );
ot_assert_same( 'https://api.ipinfo.io/lite/2604%3Aa880%3A%3A?token=tok123', $ot_http_url, 'Compressed IPv6 address is shortened too.' );

ot_reset_lookup( 'tok123', 429, '{"error":"rate limited"}' );
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( array( 'country_code' => 'Unknown', 'asn' => '', 'as_name' => '' ), $net, 'HTTP error yields Unknown.' );
OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( 1, $ot_http_calls, 'Failure is cached.' );

ot_reset_lookup( 'tok123', 200, 'not json' );
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( array( 'country_code' => 'Unknown', 'asn' => '', 'as_name' => '' ), $net, 'Garbage body yields Unknown.' );

ot_reset_lookup( '', 200, $do_body );
$_SERVER['HTTP_CF_IPCOUNTRY'] = 'nl';
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( array( 'country_code' => 'NL', 'asn' => '', 'as_name' => '' ), $net, 'No token: country from header, no ASN.' );
ot_assert_same( 0, $ot_http_calls, 'No token: no HTTP call.' );

ot_reset_lookup( '', 200, $do_body );
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( 'Unknown', $net['country_code'], 'No token, no header: Unknown.' );

ot_reset_lookup( 'tok123', 200, $do_body );
$_SERVER['HTTP_CF_IPCOUNTRY'] = 'NL';
$net = OT_Traffic::lookup_network( '159.203.1.1' );
ot_assert_same( array( 'country_code' => 'NL', 'asn' => 'AS14061', 'as_name' => 'DigitalOcean, LLC' ), $net, 'Header country plus IPinfo ASN.' );

ot_reset_lookup( 'tok123', 200, $do_body );
$net = OT_Traffic::lookup_network( '192.168.1.10' );
ot_assert_same( array( 'country_code' => 'Local', 'asn' => '', 'as_name' => '' ), $net, 'Private IP is Local.' );
ot_assert_same( 0, $ot_http_calls, 'Private IP: no HTTP call.' );

ot_reset_lookup( 'tok123', 200, '{"asn":"AS1","as_name":"' . str_repeat( 'N', 150 ) . '","country_code":"USA"}' );
$net = OT_Traffic::lookup_network( '8.8.8.8' );
ot_assert_same( 100, strlen( $net['as_name'] ), 'AS name is cut to 100 chars.' );
ot_assert_same( 'Unknown', $net['country_code'], 'Non 2-letter country is Unknown.' );

ot_reset_lookup( 'tok123', 200, json_encode( array( 'asn' => 'AS9121', 'as_name' => str_repeat( 'é', 150 ), 'country_code' => 'TR' ) ) );
$net = OT_Traffic::lookup_network( '85.96.1.1' );
ot_assert_same( true, mb_check_encoding( $net['as_name'], 'UTF-8' ) && 100 === mb_strlen( $net['as_name'] ), 'Multibyte AS name is cut on a character boundary.' );

// --- schema fits every value lookup_network can return ---
// wpdb::insert rejects the whole row when a value exceeds the column width.

$schema = file_get_contents( __DIR__ . '/../open-tracker/includes/class-ot-database.php' );
preg_match( '/country_code VARCHAR\((\d+)\)/', $schema, $m );
ot_assert_same( true, (int) $m[1] >= strlen( 'Unknown' ), 'country_code column fits "Unknown" and "Local".' );

echo 'Traffic tests passed.' . PHP_EOL;
