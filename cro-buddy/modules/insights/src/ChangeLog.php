<?php
/** Merchant-authored improvements and compact, explicit comparisons. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;

/** No storefront hooks, polling or scheduled reporting. */
final class ChangeLog {
	const VERSION = '1';

	/** @return string Site-scoped indexed table. */
	public static function table(): string { global $wpdb; return $wpdb->prefix . 'csi_changes'; }

	/** Install only on activation or authenticated admin upgrade. @return void */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table(); $collation = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			submission_key char(36) NOT NULL,
			created_at datetime NOT NULL,
			title varchar(160) NOT NULL,
			notes text NOT NULL,
			definition longtext NOT NULL,
			baseline longtext NOT NULL,
			followup longtext NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY submission_key (submission_key)
		) {$collation};" );
		update_option( 'csi_changes_version', self::VERSION, false );
	}

	/** Normalize plain text and bound stored notes. @return string */
	public static function text( mixed $value, int $limit ): string {
		$text = is_string( $value ) ? sanitize_textarea_field( $value ) : '';
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}

	/** Fixed non-overlapping seven-day calendar windows; exclude the change day. @return array */
	public static function windows( string $date, string $timezone ): array {
		$day = new \DateTimeImmutable( $date . ' 00:00:00', new \DateTimeZone( $timezone ) );
		return array( 'before_start' => $day->modify( '-7 days' )->format( 'Y-m-d' ), 'before_end' => $day->modify( '-1 day' )->format( 'Y-m-d' ), 'after_start' => $day->modify( '+1 day' )->format( 'Y-m-d' ), 'after_end' => $day->modify( '+7 days' )->format( 'Y-m-d' ), 'ready_at' => $day->modify( '+8 days' )->getTimestamp() );
	}

	/** Definition changes prevent misleading comparisons. No credentials in stored signature. @return string */
	public static function signature( string $source ): string {
		$settings = Settings::get();
		$values = array( 'source' => $source, 'currency' => get_woocommerce_currency(), 'definition' => 1 );
		if ( 'local' === $source ) {
			$values['tracking'] = array_intersect_key( $settings, array_flip( array( 'local_tracking', 'consent_mode', 'exclude_admins' ) ) );
		} else {
			$values['timezone'] = wp_timezone_string();
			$values['excluded_statuses'] = get_option( 'woocommerce_excluded_report_order_statuses', array( 'pending', 'failed', 'cancelled' ) );
		}
		return hash( 'sha256', wp_json_encode( $values ) );
	}

	/** Only the explicit internal report window is accepted; no public date-query expansion. @return array|\WP_Error */
	private static function snapshot( array $definition, bool $after ): array|\WP_Error {
		$w = $definition['windows'];
		$filters = $definition['filters'];
		$filters['_period'] = array( 'start' => $w[ $after ? 'after_start' : 'before_start' ], 'end' => $w[ $after ? 'after_end' : 'before_end' ] );
		$filters['_compact'] = true;
		$report = 'woo' === $definition['source'] ? WooSales::summary( $filters ) : Reports::summary( $filters );
		if ( is_wp_error( $report ) ) { return $report; }
		if ( ! empty( $report['quality']['truncated'] ) ) { return new \WP_Error( 'csi_change_limit', __( 'This window exceeds the local report safety limit. No comparison was saved.', 'cro-buddy' ) ); }
		$metrics = 'woo' === $definition['source'] ? $report['totals'] : array_column( $report['stages'], 'count', 'key' );
		if ( 'local' === $definition['source'] ) { $entry = (int) reset( $metrics ); $complete = (int) end( $metrics ); $metrics['completion_rate_pct'] = $entry > 0 ? round( $complete / $entry * 100, 2 ) : null; }
		return array( 'metrics' => $metrics, 'unit' => $report['unit'], 'currency' => $report['currency'], 'captured_at' => time(), 'period' => $report['period'], 'low_sample' => 'local' === $definition['source'] && (int) reset( $metrics ) < 100 );
	}

	/** Record after the merchant makes a change. Snapshot is computed once; duplicate submissions reuse it. @return int|\WP_Error */
	public static function create( array $input ): int|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return new \WP_Error( 'forbidden', __( 'You cannot record improvements.', 'cro-buddy' ) ); }
		global $wpdb;
		$key = $input['submission_key'] ?? '';
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9-]{36}$/D', $key ) ) { return new \WP_Error( 'invalid', __( 'Reload the form and try again.', 'cro-buddy' ) ); }
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE submission_key=%s', self::table(), $key ) );
		if ( $existing ) { return (int) $existing; }
		$title = sanitize_text_field( self::text( $input['title'] ?? '', 160 ) );
		if ( '' === trim( $title ) ) { return new \WP_Error( 'invalid', __( 'Describe the improvement you made.', 'cro-buddy' ) ); }
		$source = $input['report_source'] ?? 'local';
		if ( ! in_array( $source, array( 'local', 'woo' ), true ) ) { return new \WP_Error( 'invalid', __( 'Choose local tracking or WooCommerce sales for this comparison.', 'cro-buddy' ) ); }
		$scope = Scope::parse( $input );
		if ( $scope['id'] && ( 'publish' !== get_post_status( $scope['id'] ) || $scope['type'] !== get_post_type( $scope['id'] ) || get_post_field( 'post_password', $scope['id'] ) ) ) { return new \WP_Error( 'invalid', __( 'Choose an available public page or product.', 'cro-buddy' ) ); }
		if ( 'woo' === $source && 'page' === $scope['type'] ) { return new \WP_Error( 'invalid', __( 'WooCommerce measures product sales, not page funnels.', 'cro-buddy' ) ); }
		if ( 'local' === $source && (int) Settings::get()['retention_days'] < 8 ) { return new \WP_Error( 'retention', __( 'A seven-complete-day baseline needs at least eight days of local raw-data retention. Review retention before starting a comparison.', 'cro-buddy' ) ); }
		$filters = Store::filters( $input );
		$filters = array_intersect_key( $filters, array_flip( array( 'focus', 'device', 'source', 'test' ) ) );
		$filters['days'] = 7;
		if ( 'woo' === $source ) { $filters['device'] = 'all'; $filters['source'] = 'all'; $filters['test'] = false; }
		$timezone = 'local' === $source ? 'UTC' : wp_timezone_string();
		$date = ( new \DateTimeImmutable( 'now', new \DateTimeZone( $timezone ) ) )->format( 'Y-m-d' );
		$definition = array( 'source' => $source, 'filters' => $filters, 'selection' => Scope::metadata( $scope ), 'timezone' => $timezone, 'windows' => self::windows( $date, $timezone ), 'signature' => self::signature( $source ), 'retention_at_save' => Settings::get()['retention_days'] );
		$baseline = self::snapshot( $definition, false );
		if ( is_wp_error( $baseline ) ) { return $baseline; }
		$written = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (submission_key,created_at,title,notes,definition,baseline,followup) VALUES (%s,%s,%s,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)', self::table(), $key, gmdate( 'Y-m-d H:i:s' ), $title, self::text( $input['notes'] ?? '', 2000 ), wp_json_encode( $definition ), wp_json_encode( $baseline ), '' ) );
		return false === $written ? new \WP_Error( 'storage', __( 'The improvement could not be saved.', 'cro-buddy' ) ) : (int) $wpdb->insert_id;
	}

	/** Keyset pagination avoids unbounded loads and COUNT/OFFSET scans. @return array */
	public static function entries( int $before = 0 ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return array(); }
		global $wpdb;
		if ( $before > 0 ) {
			return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id < %d ORDER BY id DESC LIMIT 21', self::table(), $before ), ARRAY_A ) ?: array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 21', self::table() ), ARRAY_A ) ?: array();
	}

	/** Capability check precedes even the point lookup. @return array|null */
	public static function get( int $id ): ?array {
		if ( ! current_user_can( 'manage_woocommerce' ) || $id < 1 ) { return null; }
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', self::table(), $id ), ARRAY_A );
	}

	/** Update optional notes or explicitly capture the completed after window. @return bool|\WP_Error */
	public static function update( int $id, array $input, bool $compare ): bool|\WP_Error {
		$row = self::get( $id );
		if ( ! $row ) { return new \WP_Error( 'missing', __( 'Improvement unavailable.', 'cro-buddy' ) ); }
		global $wpdb;
		if ( ! $compare ) { return false !== $wpdb->update( self::table(), array( 'notes' => self::text( $input['notes'] ?? '', 2000 ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); }
		$d = json_decode( $row['definition'], true );
		if ( ! is_array( $d ) || ! hash_equals( $d['signature'], self::signature( $d['source'] ) ) ) { return new \WP_Error( 'definition', __( 'Tracking, currency, timezone or reporting settings changed. Start a new comparison.', 'cro-buddy' ) ); }
		if ( time() < $d['windows']['ready_at'] ) { return new \WP_Error( 'pending', __( 'The seven-day after window is still collecting. Return after the displayed end date.', 'cro-buddy' ) ); }
		// Do not let expired local rows silently become a zero-valued after snapshot.
		if ( 'local' === $d['source'] && $d['windows']['ready_at'] - 7 * DAY_IN_SECONDS < time() - (int) Settings::get()['retention_days'] * DAY_IN_SECONDS ) { return new \WP_Error( 'retention', __( 'The after window is outside local retention. A new comparison is needed.', 'cro-buddy' ) ); }
		$after = self::snapshot( $d, true );
		if ( is_wp_error( $after ) ) { return $after; }
		return false !== $wpdb->update( self::table(), array( 'followup' => wp_json_encode( $after ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
	}
}
