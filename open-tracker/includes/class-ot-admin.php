<?php
/**
 * OT_Admin
 *
 * Admin dashboard page and menu registration.
 *
 * @package OpenTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OT_Admin {

	/**
	 * Initialise hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the admin menu page.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'OpenTracker', 'open-tracker' ),
			__( 'OpenTracker', 'open-tracker' ),
			'manage_options',
			'open-tracker',
			array( $this, 'render_dashboard' ),
			'dashicons-chart-area',
			30
		);
	}

	/**
	 * Enqueue admin CSS and JS on the dashboard page only.
	 *
	 * @param string $hook The current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'toplevel_page_open-tracker' !== $hook ) {
			return;
		}

		// Chart.js from CDN.
		wp_enqueue_script(
			'chartjs',
			'https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js',
			array(),
			'4.4.7',
			true
		);

		// Admin JS.
		wp_enqueue_script(
			'ot-admin-js',
			OT_PLUGIN_URL . 'assets/js/ot-admin.js',
			array( 'chartjs' ),
			OT_VERSION,
			true
		);

		// Admin CSS.
		wp_enqueue_style(
			'ot-admin-css',
			OT_PLUGIN_URL . 'assets/css/ot-admin.css',
			array(),
			OT_VERSION
		);

		// Prepare chart data.
		$stats         = new OT_Stats( self::humans_only(), self::page_filter() );
		$days          = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days          = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;
		$visits_data   = $stats->get_visits_per_day( $days );

		$labels   = array();
		$values   = array();
		$visitors = array();
		$times    = array();
		foreach ( $visits_data as $row ) {
			$labels[]   = $row->visit_date;
			$values[]   = $row->visit_count;
			$visitors[] = $row->visitor_count;
			$times[]    = $row->avg_time;
		}

		wp_localize_script(
			'ot-admin-js',
			'otAdminData',
			array(
				'chartLabels'   => $labels,
				'chartValues'   => $values,
				'chartVisitors' => $visitors,
				'chartTimes'    => $times,
			)
		);
	}

	/**
	 * Render the dashboard page.
	 */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$humans_only = self::humans_only();
		$page_url    = self::page_filter();
		$stats       = new OT_Stats( $humans_only, $page_url );
		$all_stats   = new OT_Stats();
		$days        = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days  = in_array( $days, array( 7, 30, 90 ), true ) ? $days : 30;

		// Gather all data for the template.
		$data = array(
			'days'                 => $days,
			'humans_only'          => $humans_only,
			'page_url'             => $page_url,
			'traffic_classes'      => $all_stats->get_traffic_classes( $days ),
			'bot_networks'         => $all_stats->get_top_bot_networks( $days, 10 ),
			'traffic_reasons'      => $all_stats->get_top_traffic_reasons( $days, 10 ),
			'countries_by_class'   => $all_stats->get_countries_by_class( $days, 10 ),
			'suspicious_sessions'  => $all_stats->get_suspicious_sessions( $days ),
			'ipinfo_token_missing' => '' === trim( (string) get_option( 'ot_ipinfo_token', '' ) ),
			'total_visits'         => $stats->get_total_visits( $days ),
			'unique_visitors'      => $stats->get_unique_visitors( $days ),
			'avg_retention'        => $stats->get_avg_retention( $days ),
			'avg_retention_fmt'    => OT_Stats::format_duration( $stats->get_avg_retention( $days ) ),
			'uptime_pct'           => $stats->get_uptime_percentage( 7 ),
			'top_pages'            => $stats->get_top_pages( $days ),
			'search_landings'      => $stats->get_search_landing_pages( $days, 10 ),
			'top_referrers'        => $stats->get_top_referrers( $days ),
			'top_channels'         => $stats->get_top_channels( $days ),
			'top_countries'        => $stats->get_top_countries( $days, 10 ),
			'top_campaigns'        => $stats->get_top_campaigns( $days, 10 ),
			'bounce_rate'          => $stats->get_global_bounce_rate( $days ),
			'session_stats'        => $stats->get_session_stats( $days ),
			'new_vs_returning'     => $stats->get_new_vs_returning( $days ),
			'top_devices'          => $stats->get_top_devices( $days ),
			'top_resolutions'      => $stats->get_top_screen_resolutions( $days, 10 ),
			'top_pdf_downloads'    => $stats->get_top_pdf_downloads( $days, 10 ),
			'uptime_timeline'      => $stats->get_uptime_timeline(),
			'recent_downtime'      => $stats->get_recent_downtime(),
		);

		include OT_PLUGIN_DIR . 'templates/dashboard.php';
	}

	/**
	 * Whether the dashboard's "only humans" toggle is on.
	 *
	 * @return bool
	 */
	private static function humans_only() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		return isset( $_GET['humans'] ) && '1' === $_GET['humans'];
	}

	/**
	 * Page the dashboard is drilled down to ('' = all pages).
	 *
	 * @return string Raw page_url; OT_Stats escapes it for SQL, the template for HTML.
	 */
	private static function page_filter() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only view filter, compared exactly.
		$page = isset( $_GET['ot_page'] ) && is_string( $_GET['ot_page'] ) ? trim( wp_unslash( (string) $_GET['ot_page'] ) ) : '';
		return substr( $page, 0, 2048 );
	}
}
