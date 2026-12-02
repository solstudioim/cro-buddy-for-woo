<?php
/** Consent-aware journey counts for the dedicated offer and funnel surfaces. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

function crobuddy_journey_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'crobuddy_journey_steps';
}

function crobuddy_install_journey_measurement(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ) {
		return;
	}
	if ( '1' !== get_option( 'crobuddy_journey_schema' ) ) {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = crobuddy_journey_table();
		$collation = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			event_key char(64) NOT NULL,
			cohort varchar(80) NOT NULL,
			step varchar(16) NOT NULL,
			recorded_at datetime NOT NULL,
			is_test tinyint NOT NULL DEFAULT 0,
			PRIMARY KEY  (event_key),
			KEY reporting (recorded_at,is_test,cohort,step)
		) {$collation};" );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
			update_option( 'crobuddy_journey_schema', '1', false );
		}
	}
}
add_action( 'admin_init', 'crobuddy_install_journey_measurement' );

/** Store only a deduplicating HMAC, the public cohort identifier, and observation time. */
function crobuddy_measure_journey_step( string $cohort, string $step, string $identity, string $requires = '' ): void {
	if ( '1' !== get_option( 'crobuddy_journey_schema' ) || ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ||
		! \CROBuddy\Insights\Tracker::consent_allowed() || '' === $identity ) {
		return;
	}
	$settings = \CROBuddy\Insights\Settings::get();
	$is_test = 'test' === $settings['consent_mode'] && \CROBuddy\Insights\Settings::is_test_environment();
	$key = static function ( string $phase ) use ( $identity, $cohort, $is_test ): string {
		return hash_hmac( 'sha256', wp_json_encode( array( $cohort, $identity, $phase, $is_test ) ), wp_salt( 'auth' ) );
	};
	global $wpdb;
	$table = crobuddy_journey_table();
	$now = gmdate( 'Y-m-d H:i:s' );
	if ( $requires ) {
		$now = $wpdb->get_var( $wpdb->prepare(
			'SELECT recorded_at FROM %i WHERE event_key=%s AND recorded_at >= %s',
			$table, $key( $requires ), gmdate( 'Y-m-d H:i:s', time() - (int) $settings['retention_days'] * DAY_IN_SECONDS )
		) );
		if ( ! $now ) {
			return;
		}
	}
	$wpdb->query( $wpdb->prepare(
		'INSERT IGNORE INTO %i (event_key,cohort,step,recorded_at,is_test) VALUES (%s,%s,%s,%s,%d)',
		$table, $key( $step ), $cohort, $step, $now, (int) $is_test
	) );
}

/** Count a server-rendered offer and decisions tied to that same display. */
function crobuddy_measure_offer_step( string $placement, string $branch, WC_Product $product, string $step, int $source_order = 0 ): void {
	if ( ! WC()->session ) {
		return;
	}
	$context = $source_order ?: WC()->session->get( 'crobuddy_offer_context' );
	if ( ! $context ) {
		return;
	}
	$identity = wp_json_encode( array( WC()->session->get_customer_id(), $context, $product->get_id() ) );
	crobuddy_measure_journey_step( 'offer:' . $placement . ':' . $branch, $step, $identity, 'served' === $step ? '' : 'served' );
}

function crobuddy_purge_journey_measurement(): void {
	if ( '1' !== get_option( 'crobuddy_journey_schema' ) || ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ) {
		return;
	}
	$days = (int) \CROBuddy\Insights\Settings::get()['retention_days'];
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE recorded_at < %s LIMIT 5000', crobuddy_journey_table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
}
add_action( 'csi_cleanup', 'crobuddy_purge_journey_measurement' );

function crobuddy_render_journey_measurement( array $placements ): void {
	if ( ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) || '1' !== get_option( 'crobuddy_journey_schema' ) ) {
		return;
	}
	$test = '1' === ( $_GET['test'] ?? '' );
	$days = min( 30, (int) \CROBuddy\Insights\Settings::get()['retention_days'] );
	$settings_url = crobuddy_section_url( 'connections' );
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT cohort,step,COUNT(*) AS total FROM %i WHERE recorded_at >= %s AND is_test=%d GROUP BY cohort,step ORDER BY cohort',
		crobuddy_journey_table(), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), (int) $test
	), ARRAY_A );
	$groups = array();
	foreach ( $rows as $row ) {
		$groups[ $row['cohort'] ][ $row['step'] ] = (int) $row['total'];
	}
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Funnel entries and offer decisions', 'cro-buddy' ); ?></h3>
		<p><?php echo esc_html( sprintf( /* translators: %d: report days. */ __( 'Last %d days of eligible, consented activity. Offer counts record cards served by the store. Funnel entries count prepared checkout intents. Paid orders appear separately below.', 'cro-buddy' ), $days ) ); ?></p>
		<?php if ( $test ) : ?><p><?php esc_html_e( 'This table shows visits and clicks recorded in local/staging test mode. It excludes paid-order totals.', 'cro-buddy' ); ?></p><?php endif; ?>
		<p><a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Manage collection', 'cro-buddy' ); ?></a></p>
		<?php if ( ! $groups ) : ?>
			<p><?php esc_html_e( 'No measured entries or offers in this window.', 'cro-buddy' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead><tr><th scope="col"><?php esc_html_e( 'Group', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Served or prepared', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Accepted or added', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Rate', 'cro-buddy' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $groups as $cohort => $steps ) :
					list( $kind, $id, $detail ) = explode( ':', $cohort, 3 );
					if ( 'offer' === $kind ) {
						$label = ( $placements[ $id ] ?? $id ) . ' · ' . ( 'upsell' === $detail ? __( 'Upsell', 'cro-buddy' ) : __( 'Downsell', 'cro-buddy' ) );
						$start = $steps['served'] ?? 0;
						$complete = $steps['accepted'] ?? 0;
					} else {
						$definition = \CROBuddy\Funnels::definition( $id );
						$label = sprintf( /* translators: 1: funnel name, 2: revision. */ __( '%1$s · Revision %2$d', 'cro-buddy' ), $definition['name'] ?? __( 'Funnel', 'cro-buddy' ), $detail );
						$start = $steps['prepared'] ?? 0;
						$complete = $steps['added'] ?? 0;
					}
					?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( number_format_i18n( $start ) ); ?></td><td><?php echo esc_html( number_format_i18n( $complete ) ); ?></td><td><?php echo esc_html( $start ? number_format_i18n( $complete / $start * 100, 1 ) . '%' : '—' ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</section>
	<?php
}

/** Read historical ConvertSell funnel cohorts without mixing measurement definitions. */
function crobuddy_render_legacy_funnel_results(): void {
	$definitions = get_option( 'pot_funnels', array() );
	if ( '1' !== get_option( 'pot_funnel_schema' ) || ! is_array( $definitions ) || ! $definitions ) {
		return;
	}
	global $wpdb;
	$table = $wpdb->prefix . 'pot_funnel_runs';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
		return;
	}
	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT funnel_id,revision,COUNT(*) AS entries,SUM(added_at IS NOT NULL) AS added,SUM(checkout_at IS NOT NULL) AS checkout,SUM(paid_at IS NOT NULL) AS paid FROM %i WHERE measured=1 AND is_test=%d AND created_at >= %s GROUP BY funnel_id,revision ORDER BY MAX(created_at) DESC LIMIT 50',
		$table, (int) ( '1' === ( $_GET['test'] ?? '' ) ), gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS )
	), ARRAY_A );
	if ( ! $rows ) {
		return;
	}
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Legacy funnel history', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Up to 50 revisions with legacy activity in the last 30 days. The legacy tracker counts measured landing entries and payments within 24 hours. CRO Buddy reports its own measurements separately.', 'cro-buddy' ); ?></p>
		<table class="widefat striped">
			<thead><tr>
				<?php foreach ( array( __( 'Funnel revision', 'cro-buddy' ), __( 'Landing entries', 'cro-buddy' ), __( 'Base added', 'cro-buddy' ), __( 'Checkout reached', 'cro-buddy' ), __( 'Paid orders', 'cro-buddy' ) ) as $heading ) : ?>
					<th scope="col"><?php echo esc_html( $heading ); ?></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( sprintf( /* translators: 1: funnel name, 2: revision. */ __( '%1$s · Revision %2$d', 'cro-buddy' ), $definitions[ $row['funnel_id'] ]['name'] ?? __( 'Funnel', 'cro-buddy' ), $row['revision'] ) ); ?></th>
						<?php foreach ( array( 'entries', 'added', 'checkout', 'paid' ) as $column ) : ?>
							<td><?php echo esc_html( number_format_i18n( (int) $row[ $column ] ) ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</section>
	<?php
}
