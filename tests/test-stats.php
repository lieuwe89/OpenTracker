<?php

define( 'ABSPATH', '/tmp/wordpress/' );
define( 'DAY_IN_SECONDS', 86400 );

function esc_sql( $s ) {
	return addslashes( $s );
}

require __DIR__ . '/../open-tracker/includes/class-ot-stats.php';

function ot_assert_same( $expected, $actual, $message ) {
	if ( $expected !== $actual ) {
		fwrite( STDERR, $message . PHP_EOL );
		fwrite( STDERR, 'Expected: ' . var_export( $expected, true ) . PHP_EOL );
		fwrite( STDERR, 'Actual:   ' . var_export( $actual, true ) . PHP_EOL );
		exit( 1 );
	}
}

/**
 * Records every query and returns canned results.
 */
class OT_Fake_WPDB {
	public $prefix  = 'wp_';
	public $queries = array();
	public $rows    = array();
	public $var     = 0;

	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( array( '%d', '%s' ), array( '%s', "'%s'" ), $sql ), $args );
	}
	public function get_var( $sql ) {
		$this->queries[] = $sql;
		return $this->var;
	}
	public function get_results( $sql ) {
		$this->queries[] = $sql;
		return $this->rows;
	}
	public function get_row( $sql ) {
		$this->queries[] = $sql;
		return null;
	}
}

$wpdb = new OT_Fake_WPDB();

const OT_HUMANS = "traffic_class IN ('human', '')";

function ot_sql_of( $stats, $method, $args ) {
	global $wpdb;
	$wpdb->queries = array();
	$wpdb->rows    = array();
	call_user_func_array( array( $stats, $method ), $args );
	return implode( "\n", $wpdb->queries );
}

$filtered = array(
	'get_total_visits'           => array( 30 ),
	'get_unique_visitors'        => array( 30 ),
	'get_top_pages'              => array( 30 ),
	'get_top_referrers'          => array( 30 ),
	'get_avg_retention'          => array( 30 ),
	'get_visits_per_day'         => array( 30 ),
	'get_top_channels'           => array( 30 ),
	'get_search_landing_pages'   => array( 30 ),
	'get_top_countries'          => array( 30 ),
	'get_top_campaigns'          => array( 30 ),
	'get_global_bounce_rate'     => array( 30 ),
	'get_session_stats'          => array( 30 ),
	'get_new_vs_returning'       => array( 30 ),
	'get_top_devices'            => array( 30 ),
	'get_top_screen_resolutions' => array( 30 ),
	'get_top_pdf_downloads'      => array( 30 ),
);

$wpdb->var = 5; // Non-zero so get_global_bounce_rate runs its second query.

foreach ( $filtered as $method => $args ) {
	$sql = ot_sql_of( new OT_Stats( true ), $method, $args );
	ot_assert_same( true, false !== strpos( $sql, OT_HUMANS ), "$method filters to humans in humans-only mode." );

	$sql = ot_sql_of( new OT_Stats(), $method, $args );
	ot_assert_same( false, strpos( $sql, 'traffic_class' ), "$method is unfiltered by default." );
	ot_assert_same( false, strpos( $sql, 'page_url =' ), "$method has no page filter by default." );

	$sql = ot_sql_of( new OT_Stats( false, "https://x.nl/it's/" ), $method, $args );
	ot_assert_same( true, false !== strpos( $sql, "page_url = 'https://x.nl/it\\'s/'" ), "$method filters on the escaped page." );
}

// get_visits_per_day fills days without visits with 0.
$wpdb->rows = array( (object) array( 'visit_date' => gmdate( 'Y-m-d' ), 'visit_count' => '4', 'visitor_count' => '3', 'beat_count' => '8' ) );
$per_day    = ( new OT_Stats() )->get_visits_per_day( 7 );
ot_assert_same( 8, count( $per_day ), 'One row per day, today included.' );
ot_assert_same( gmdate( 'Y-m-d', time() - 7 * DAY_IN_SECONDS ), $per_day[0]->visit_date, 'Series starts $days ago.' );
ot_assert_same( 0, $per_day[0]->visit_count, 'Missing day counts as 0.' );
ot_assert_same( null, $per_day[0]->avg_time, 'A day without visits has no average time.' );
ot_assert_same( 4, $per_day[7]->visit_count, 'Existing day keeps its count.' );
ot_assert_same( 3, $per_day[7]->visitor_count, 'Existing day keeps its visitors.' );
ot_assert_same( 30, $per_day[7]->avg_time, '8 heartbeats over 4 visits is 30 seconds.' );
$wpdb->rows = array();

$sql = ot_sql_of( new OT_Stats( true ), 'get_total_visits_range', array( '2026-11-01 00:00:00', '2026-11-30 23:59:59' ) );
ot_assert_same( false, strpos( $sql, 'traffic_class' ), 'Range methods (monthly report) stay unfiltered.' );

foreach ( array( 'get_traffic_classes', 'get_top_bot_networks', 'get_top_traffic_reasons', 'get_suspicious_sessions', 'get_countries_by_class' ) as $method ) {
	$sql = ot_sql_of( new OT_Stats( true ), $method, array( 30 ) );
	ot_assert_same( false, strpos( $sql, OT_HUMANS ), "$method ignores the humans-only toggle." );
}

// get_traffic_classes buckets rows.
$stats      = new OT_Stats();
$wpdb->rows = array(
	(object) array( 'traffic_class' => 'human', 'visit_count' => '5' ),
	(object) array( 'traffic_class' => '', 'visit_count' => '2' ),
	(object) array( 'traffic_class' => 'bot', 'visit_count' => '3' ),
);
ot_assert_same(
	array( 'human' => 5, 'datacenter' => 0, 'bot' => 3, 'unclassified' => 2, 'total' => 10 ),
	$stats->get_traffic_classes( 30 ),
	'Traffic classes are counted per bucket.'
);

$wpdb->rows = array();
ot_assert_same(
	array( 'human' => 0, 'datacenter' => 0, 'bot' => 0, 'unclassified' => 0, 'total' => 0 ),
	$stats->get_traffic_classes( 30 ),
	'No rows yields zeros.'
);

$wpdb->var = '7';
ot_assert_same( 7, $stats->get_suspicious_sessions( 30 ), 'Suspicious sessions returns an int.' );

$sql = ot_sql_of( $stats, 'get_top_bot_networks', array( 30 ) );
ot_assert_same( true, false !== strpos( $sql, "traffic_class IN ('datacenter', 'bot')" ), 'Bot networks only count non-human traffic.' );

// get_countries_by_class ranks humans and machines separately.
$wpdb->rows = array(
	(object) array( 'country_code' => 'US', 'human' => '1', 'machine' => '10' ),
	(object) array( 'country_code' => 'NL', 'human' => '3', 'machine' => '0' ),
);
ot_assert_same(
	array(
		'human'   => array(
			array( 'country_code' => 'NL', 'count' => 3, 'pct' => 75.0 ),
			array( 'country_code' => 'US', 'count' => 1, 'pct' => 25.0 ),
		),
		'machine' => array(
			array( 'country_code' => 'US', 'count' => 10, 'pct' => 100.0 ),
		),
	),
	$stats->get_countries_by_class( 30 ),
	'Countries are ranked per group.'
);
$wpdb->rows = array();

// No checks means unknown, not 100% up.
$wpdb->var = '0';
ot_assert_same( null, $stats->get_uptime_percentage( 7 ), 'Uptime is null without checks.' );
ot_assert_same( null, $stats->get_uptime_percentage_range( '2026-11-01 00:00:00', '2026-11-30 23:59:59' ), 'Uptime range is null without checks.' );

echo 'Stats tests passed.' . PHP_EOL;
