<?php
/**
 * CRO Buddy integration of the ConvertSell 0.20.0 Insights module.
 *
 * Existing csi_* records remain the source of truth on the same site.
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

function crobuddy_insights_sections(): array {
	return array( 'reports' => 'overview', 'journeys' => 'journeys', 'change-log' => 'changes', 'connections' => 'settings' );
}

function crobuddy_insights_tab(): string {
	// Read-only route selection.
	$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
	return crobuddy_insights_sections()[ $section ] ?? '';
}

function crobuddy_insights_url( array $args = array() ): string {
	$section = array_search( $args['tab'] ?? 'overview', crobuddy_insights_sections(), true );
	unset( $args['tab'], $args['page'], $args['section'] );
	return add_query_arg( $args, crobuddy_section_url( $section ?: 'reports' ) );
}

/** Pass only report controls through Toolkit handoffs and legacy redirects. */
function crobuddy_insights_report_filters(): array {
	$args = array();
	foreach ( array( 'focus', 'days', 'device', 'traffic_source', 'report_source', 'test', 'scope_q' ) as $key ) {
		if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
			$args[ $key ] = substr( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ), 0, 100 );
		}
	}
	return $args;
}

/** Start after legacy plugin bootstrap and make ownership exclusive. */
function crobuddy_boot_insights(): void {
	if ( PHP_VERSION_ID < 80000 || ! function_exists( 'crobuddy_settings' ) || defined( 'CONVERTSELL_INSIGHTS_VERSION' ) ) {
		return;
	}

	define( 'CROBUDDY_INSIGHTS_ACTIVE', true );
	define( 'CROBUDDY_INSIGHTS_VERSION', CROBUDDY_VERSION );
	define( 'CROBUDDY_INSIGHTS_URL', CROBUDDY_URL . 'modules/insights/' );

	spl_autoload_register( static function ( string $class ): void {
		$prefix = 'CROBuddy\\Insights\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = substr( $class, strlen( $prefix ) );
		if ( preg_match( '/\A[A-Za-z][A-Za-z0-9_]*\z/D', $name ) && is_file( __DIR__ . '/src/' . $name . '.php' ) ) {
			require_once __DIR__ . '/src/' . $name . '.php';
		}
	} );

	\CROBuddy\Insights\Tracker::register();
	add_action( 'csi_cleanup', array( \CROBuddy\Insights\Store::class, 'cleanup' ) );

	if ( ! is_admin() ) {
		return;
	}
	\CROBuddy\Insights\Admin::register();
	\CROBuddy\Insights\Google::register();
	\CROBuddy\Insights\ChangeLogAdmin::register();
	add_action( 'admin_init', 'crobuddy_install_insights_storage' );
	add_action( 'admin_init', 'crobuddy_redirect_legacy_insights' );
}
add_action( 'plugins_loaded', 'crobuddy_boot_insights', 30 );

function crobuddy_install_insights_storage(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	if ( \CROBuddy\Insights\Store::SCHEMA_VERSION !== get_option( 'csi_schema_version' ) ) {
		\CROBuddy\Insights\Store::install();
	}
	if ( \CROBuddy\Insights\ChangeLog::VERSION !== get_option( 'csi_changes_version' ) ) {
		\CROBuddy\Insights\ChangeLog::install();
	}
	if ( ! wp_next_scheduled( 'csi_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'csi_cleanup' );
	}
}

/** Keep bookmarked legacy Insights pages usable after switching plugins. */
function crobuddy_redirect_legacy_insights(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ||
		! isset( $_GET['page'] ) || 'convertsell-insights' !== $_GET['page'] ) {
		return;
	}
	$args = crobuddy_insights_report_filters();
	if ( isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ) {
		$args['tab'] = sanitize_key( wp_unslash( $_GET['tab'] ) );
	}
	$url = 'funnels' === ( $args['tab'] ?? '' ) ? crobuddy_section_url( 'results' ) : crobuddy_insights_url( $args );
	wp_safe_redirect( $url );
	exit;
}
