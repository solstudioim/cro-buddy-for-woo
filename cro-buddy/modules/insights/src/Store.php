<?php
/**
 * Bounded first-party event storage.
 *
 * @package CROBuddy\Insights
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** Stores only an allowlisted event schema; no customer identity or URLs. */
final class Store {

	/** @var string Database schema version. */
	const SCHEMA_VERSION = '4';
	/** @var int Maximum rows read for one report. */
	const REPORT_LIMIT = 20000;

	/**
	 * Return this site's table name.
	 *
	 * @since 0.1.0
	 * @param string $kind Events or sessions.
	 * @return string
	 */
	public static function table( string $kind = 'events' ): string {
		global $wpdb;
		return $wpdb->prefix . ( 'sessions' === $kind ? 'csi_sessions' : 'csi_events' );
	}

	/**
	 * Install indexed tables without touching WooCommerce order tables.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$collation = $wpdb->get_charset_collate();
		$events    = self::table();
		$sessions  = self::table( 'sessions' );
		dbDelta( "CREATE TABLE {$events} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id char(64) NOT NULL,
			session_key char(64) NOT NULL,
			event varchar(24) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			page_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			occurred_ms bigint(20) unsigned NOT NULL DEFAULT 0,
			device varchar(10) NOT NULL DEFAULT 'desktop',
			source varchar(16) NOT NULL DEFAULT 'direct',
			is_test tinyint(1) NOT NULL DEFAULT 0,
			value decimal(20,6) NOT NULL DEFAULT 0,
			currency varchar(6) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY session_order (session_key,occurred_ms,id),
			KEY period_test (is_test,created_at),
			KEY product_period (product_id,created_at),
			KEY page_period (page_id,created_at),
			KEY product_health (is_test,product_id,event,created_at)
		) {$collation};" );
		dbDelta( "CREATE TABLE {$sessions} (
			session_key char(64) NOT NULL,
			started_at datetime NOT NULL,
			last_seen datetime NOT NULL,
			device varchar(10) NOT NULL DEFAULT 'desktop',
			source varchar(16) NOT NULL DEFAULT 'direct',
			is_test tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (session_key),
			KEY last_seen (last_seen),
			KEY test_started (is_test,started_at)
		) {$collation};" );
		update_option( 'csi_schema_version', self::SCHEMA_VERSION, false );
		if ( ! wp_next_scheduled( 'csi_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'csi_cleanup' );
		}
	}

	/**
	 * Validate a trusted event before persistence (also useful for fixture tests).
	 *
	 * @since 0.1.0
	 * @param array $input Allowed event fields only.
	 * @return array|null Normalized event or null on invalid input.
	 */
	public static function normalize_event( array $input ): ?array {
		$event   = isset( $input['event'] ) && is_string( $input['event'] ) ? $input['event'] : '';
		$session = isset( $input['session_key'] ) && is_string( $input['session_key'] ) ? $input['session_key'] : '';
		$id      = isset( $input['event_id'] ) && is_string( $input['event_id'] ) ? $input['event_id'] : '';
		if ( ! in_array( $event, array( 'view_page', 'view_item', 'add_to_cart', 'view_cart', 'begin_checkout', 'purchase' ), true ) || ! preg_match( '/^[a-f0-9]{64}$/D', $session ) || '' === $id || strlen( $id ) > 160 ) {
			return null;
		}
		$date = isset( $input['created_at'] ) && is_string( $input['created_at'] ) ? $input['created_at'] : gmdate( 'Y-m-d H:i:s' );
		$when = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, new \DateTimeZone( 'UTC' ) );
		if ( ! $when || $when->format( 'Y-m-d H:i:s' ) !== $date ) {
			return null;
		}
		$millis = isset( $input['occurred_ms'] ) && is_numeric( $input['occurred_ms'] ) ? (int) $input['occurred_ms'] : $when->getTimestamp() * 1000;
		if ( $millis < 1 || abs( $millis - $when->getTimestamp() * 1000 ) > 999 ) {
			return null;
		}
		$value = $input['value'] ?? 0;
		if ( ! is_numeric( $value ) || ! is_finite( (float) $value ) || (float) $value < 0 || (float) $value > 1000000000 ) {
			return null;
		}
		$currency = isset( $input['currency'] ) && is_string( $input['currency'] ) ? strtoupper( $input['currency'] ) : '';
		if ( '' !== $currency && ! preg_match( '/^[A-Z]{3,6}$/D', $currency ) ) {
			return null;
		}
		return array(
			'event_id'    => preg_match( '/^[a-f0-9]{64}$/D', $id ) ? $id : hash( 'sha256', $id ),
			'session_key' => $session,
			'event'       => $event,
			'product_id'  => max( 0, (int) ( $input['product_id'] ?? 0 ) ),
			'page_id'     => max( 0, (int) ( $input['page_id'] ?? 0 ) ),
			'created_at'  => $date,
			'occurred_ms' => $millis,
			'device'      => self::device( $input['device'] ?? '' ),
			'source'      => self::source( $input['source'] ?? '' ),
			'is_test'     => empty( $input['is_test'] ) ? 0 : 1,
			'value'       => number_format( (float) $value, 6, '.', '' ),
			'currency'    => $currency,
		);
	}

	/**
	 * Normalize a device to a fixed non-identifying category.
	 *
	 * @since 0.1.0
	 * @param mixed $device Device category.
	 * @return string
	 */
	public static function device( $device ): string {
		return in_array( $device, array( 'desktop', 'mobile', 'tablet' ), true ) ? $device : 'desktop';
	}

	/**
	 * Normalize referrers to an allowlisted source without storing URLs.
	 *
	 * @since 0.1.0
	 * @param mixed $source Source category.
	 * @return string
	 */
	public static function source( $source ): string {
		return in_array( $source, array( 'direct', 'google', 'bing', 'facebook', 'instagram', 'tiktok', 'email', 'paid', 'referral', 'other' ), true ) ? $source : 'other';
	}

	/**
	 * Insert exactly once using the unique event id, updating session metadata only.
	 *
	 * @since 0.1.0
	 * @param array $input Trusted, normalized event candidate.
	 * @return bool True for a newly inserted event.
	 */
	public static function insert( array $input ): bool {
		global $wpdb;
		$row = self::normalize_event( $input );
		if ( null === $row ) {
			return false;
		}
		$table = self::table();
		// IGNORE implements event-id idempotency without a read/write race.
		$result = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO %i (event_id,session_key,event,product_id,page_id,created_at,occurred_ms,device,source,is_test,value,currency) VALUES (%s,%s,%s,%d,%d,%s,%d,%s,%s,%d,%s,%s)',
			$table, $row['event_id'], $row['session_key'], $row['event'], $row['product_id'], $row['page_id'], $row['created_at'], $row['occurred_ms'], $row['device'], $row['source'], $row['is_test'], $row['value'], $row['currency']
		) );
		if ( 1 !== $result ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare(
			'INSERT INTO %i (session_key,started_at,last_seen,device,source,is_test) VALUES (%s,%s,%s,%s,%s,%d) ON DUPLICATE KEY UPDATE started_at=LEAST(started_at,VALUES(started_at)),last_seen=GREATEST(last_seen,VALUES(last_seen))',
			self::table( 'sessions' ), $row['session_key'], $row['created_at'], $row['created_at'], $row['device'], $row['source'], $row['is_test']
		) );
		return true;
	}

	/**
	 * Confirm an idempotent event exists after a duplicate/write failure.
	 *
	 * @since 0.1.0
	 * @param string $event_id Event id before or after hashing.
	 * @return bool
	 */
	public static function has_event( string $event_id ): bool {
		global $wpdb;
		$id = preg_match( '/^[a-f0-9]{64}$/D', $event_id ) ? $event_id : hash( 'sha256', $event_id );
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE event_id=%s LIMIT 1', self::table(), $id ) );
	}

	/**
	 * Return validated report filters and UTC boundaries.
	 *
	 * @since 0.1.0
	 * @param array $filters Request filters.
	 * @return array
	 */
	public static function filters( array $filters ): array {
		$days   = max( 1, min( 90, (int) ( $filters['days'] ?? 30 ) ) );
		$device = $filters['device'] ?? 'all';
		$source = $filters['source'] ?? 'all';
		$period = self::period( $filters['_period'] ?? null );
		return array(
			'focus'  => Scope::parse( $filters )['focus'],
			'days'   => $days,
			'device' => in_array( $device, array( 'all', 'desktop', 'mobile', 'tablet' ), true ) ? $device : 'all',
			'source' => 'all' === $source ? 'all' : self::source( $source ),
			'test'   => ! empty( $filters['test'] ),
			'start'  => $period ? $period['start'] . ' 00:00:00' : gmdate( 'Y-m-d 00:00:00', time() - ( $days - 1 ) * DAY_IN_SECONDS ),
			'end'    => $period ? $period['end'] . ' 23:59:59' : gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/** Validate internal calendar-date overrides; public report controls do not expose them. @return array|null */
	public static function period( mixed $period ): ?array {
		if ( ! is_array( $period ) ) { return null; }
		foreach ( array( 'start', 'end' ) as $key ) {
			if ( ! is_string( $period[$key] ?? null ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $period[$key], $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) { return null; }
		}
		$span = strtotime( $period['end'] . ' UTC' ) - strtotime( $period['start'] . ' UTC' );
		return $span >= 0 && $span < 90 * DAY_IN_SECONDS ? array_intersect_key( $period, array_flip( array( 'start', 'end' ) ) ) : null;
	}

	/**
	 * Read bounded events for sessions that STARTED within the selected interval.
	 *
	 * @since 0.1.0
	 * @param array $filters Report filters.
	 * @return array Chronological event rows.
	 */
	public static function events( array $filters ): array {
		global $wpdb;
		$f      = self::filters( $filters );
		$where  = 's.is_test = %d AND s.started_at >= %s AND s.started_at <= %s';
		$args   = array( self::table(), self::table( 'sessions' ), (int) $f['test'], $f['start'], $f['end'] );
		if ( self::period( $filters['_period'] ?? null ) ) { $where .= ' AND e.created_at <= %s'; $args[] = $f['end']; }
		if ( 'all' !== $f['device'] ) {
			$where .= ' AND s.device = %s';
			$args[] = $f['device'];
		}
		if ( 'all' !== $f['source'] ) {
			$where .= ' AND s.source = %s';
			$args[] = $f['source'];
		}
		$scope = Scope::parse( $f );
		if ( 'all' !== $scope['type'] ) {
			list( $event, $column ) = Scope::entry( $scope );
			$where .= ' AND EXISTS (SELECT 1 FROM %i se WHERE se.session_key=s.session_key AND se.event=%s AND se.%i=%d)';
			array_push( $args, self::table(), $event, $column, $scope['id'] );
		}
		$args[] = self::REPORT_LIMIT + 1;
		// The WHERE fragment consists solely of SQL literals. All values and identifiers are prepared.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The literals add placeholders and arguments together.
		return $wpdb->get_results( $wpdb->prepare( "SELECT e.* FROM %i e INNER JOIN %i s ON s.session_key=e.session_key WHERE {$where} ORDER BY e.occurred_ms ASC,e.id ASC LIMIT %d", $args ), ARRAY_A ) ?: array();
	}

	/**
	 * Return session records for the selected period, newest first, at most 50.
	 *
	 * @since 0.1.0
	 * @param array $filters Report filters.
	 * @return array
	 */
	public static function sessions( array $filters ): array {
		global $wpdb;
		$f     = self::filters( $filters );
		$where = 's.is_test=%d AND s.started_at >= %s AND s.started_at <= %s';
		$args  = array( self::table( 'sessions' ), (int) $f['test'], $f['start'], $f['end'] );
		foreach ( array( 'device', 'source' ) as $key ) {
			if ( 'all' !== $f[ $key ] ) {
				$where .= ' AND s.' . $key . '=%s';
				$args[] = $f[ $key ];
			}
		}
		$scope = Scope::parse( $f );
		if ( 'all' !== $scope['type'] ) {
			list( $event, $column ) = Scope::entry( $scope );
			$where .= ' AND EXISTS (SELECT 1 FROM %i se WHERE se.session_key=s.session_key AND se.event=%s AND se.%i=%d)';
			array_push( $args, self::table(), $event, $column, $scope['id'] );
		}
		return $wpdb->get_results( $wpdb->prepare( "SELECT s.* FROM %i s WHERE {$where} ORDER BY s.started_at DESC LIMIT 50", $args ), ARRAY_A ) ?: array();
	}

	/**
	 * Remove raw data older than the configured retention, in bounded batches.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function cleanup(): void {
		global $wpdb;
		$settings  = Settings::get();
		$retention = max( 7, min( 90, (int) ( $settings['retention_days'] ?? 30 ) ) );
		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - $retention * DAY_IN_SECONDS );
		$more      = false;
		foreach ( array( 'events' => 'created_at', 'sessions' => 'last_seen' ) as $table => $column ) {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE %i < %s LIMIT 10000', self::table( $table ), $column, $cutoff ) );
			$more    = $more || $deleted >= 10000;
		}
		if ( function_exists( 'wc_get_orders' ) ) {
			// Apply the same raw-context retention to Woo order metadata, via CRUD.
			$orders = wc_get_orders( array( 'limit' => 100, 'date_created' => '<' . ( time() - $retention * DAY_IN_SECONDS ), 'meta_query' => array( array( 'key' => '_csi_context', 'compare' => 'EXISTS' ) ) ) );
			foreach ( $orders as $order ) {
				$order->delete_meta_data( '_csi_context' );
				$order->save_meta_data();
			}
			$more = $more || count( $orders ) >= 100;
		}
		if ( $more ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'csi_cleanup' );
		}
	}

	/**
	 * Delete explicitly labelled test activity only.
	 *
	 * @since 0.1.0
	 * @return int Deleted event count.
	 */
	public static function clear_test_data(): int {
		global $wpdb;
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE is_test = %d', self::table(), 1 ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE is_test = %d', self::table( 'sessions' ), 1 ) );
		return max( 0, (int) $deleted );
	}
}
