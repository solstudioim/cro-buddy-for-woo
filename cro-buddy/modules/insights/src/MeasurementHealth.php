<?php
/** Bounded measurement checks, never a claim of complete analytics coverage. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;
final class MeasurementHealth {
	/** @return array|\WP_Error Safe product health, without network calls. */
	public static function product( int $id, bool $test = false ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return new \WP_Error( 'forbidden', __( 'You cannot view measurement health.', 'cro-buddy' ) ); }
		if ( 'product' !== get_post_type( $id ) || 'publish' !== get_post_status( $id ) || get_post_field( 'post_password', $id ) ) { return new \WP_Error( 'product', __( 'Select a public product.', 'cro-buddy' ) ); }
		global $wpdb;
		$settings = Settings::get(); $events = array();
		foreach ( array( 'view_item', 'add_to_cart', 'begin_checkout', 'purchase' ) as $event ) {
			// Checkout starts are store-level events; product ownership is established by the scoped funnel.
			if ( 'begin_checkout' === $event ) { continue; }
			$events[$event] = $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE is_test=%d AND product_id=%d AND event=%s ORDER BY created_at DESC LIMIT 1', Store::table(), (int) $test, $id, $event ) ) ?: null;
		}
		return array( 'local_collection_enabled' => (bool) $settings['local_tracking'], 'consent_mode' => $settings['consent_mode'], 'exclude_admins' => (bool) $settings['exclude_admins'], 'retention_days' => (int) $settings['retention_days'], 'test' => $test, 'latest_product_events_utc' => $events,
			'checkout_check' => __( 'Use the ordered product funnel to check checkout progression; checkout events alone are store-level.', 'cro-buddy' ),
			'coverage' => __( 'Recent recorded events are evidence of collection, not proof of complete coverage. Missing events may reflect no activity, consent, exclusions or retention.', 'cro-buddy' ) );
	}
	/** @return string User/property/hostname/revision-scoped, short-lived mapping key. */
	private static function mapping_key( int $id, int $days ): string {
		$s = Settings::get();
		return 'csi_mapping_' . md5( wp_json_encode( array( get_current_user_id(), $id, max( 1, min( 90, $days ) ), $s['property_id'], $s['ga4_hostname'], get_option( 'csi_google_revision', '0' ), gmdate( 'Y-m-d' ) ) ) );
	}
	/** @return array|null Read prior explicit mapping check; never initiate another Google call. */
	public static function cached_mapping( int $id, int $days ): ?array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return null; }
		$entry = get_transient( 'csi_mapping_' . get_current_user_id() );
		return is_array( $entry ) && ( $entry['signature'] ?? '' ) === self::mapping_key( $id, $days ) ? $entry['result'] : null;
	}

	/** Exact numeric-ID evidence, not a guess from a product name. One cached, explicit GA query. @return array|\WP_Error */
	public static function google_mapping( int $id, int $days = 30 ): array|\WP_Error {
		$health = self::product( $id ); if ( is_wp_error( $health ) ) { return $health; }
		$settings = Settings::get(); $property = (string) $settings['property_id'];
		if ( ! preg_match( '/^[1-9][0-9]{0,19}$/D', $property ) ) { return new \WP_Error( 'property', __( 'Choose a Google property first.', 'cro-buddy' ) ); }
		$days = max( 1, min( 90, $days ) );
		$key = 'csi_mapping_' . get_current_user_id();
		$cached = self::cached_mapping( $id, $days ); if ( is_array( $cached ) ) { return $cached; }
		$expressions = array( array( 'filter' => array( 'fieldName' => 'itemId', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => (string) $id ) ) ) );
		if ( $settings['ga4_hostname'] ) { $expressions[] = array( 'filter' => array( 'fieldName' => 'hostName', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $settings['ga4_hostname'] ) ) ) ; }
		$body = array( 'dateRanges' => array( array( 'startDate' => ( $days - 1 ) . 'daysAgo', 'endDate' => 'today' ) ), 'dimensions' => array( array( 'name' => 'itemId' ) ), 'metrics' => array( array( 'name' => 'itemsViewed' ), array( 'name' => 'itemsAddedToCart' ), array( 'name' => 'itemsPurchased' ) ), 'dimensionFilter' => array( 'andGroup' => array( 'expressions' => $expressions ) ), 'limit' => '1' );
		$response = Google::request( 'https://analyticsdata.googleapis.com/v1beta/properties/' . $property . ':runReport', array( 'method' => 'POST', 'body' => wp_json_encode( $body ) ) );
		if ( is_wp_error( $response ) ) { return $response; }
		$rows = $response['rows'] ?? array();
		if ( ! is_array( $rows ) || count( $rows ) > 1 ) { return new \WP_Error( 'response', __( 'Google returned an unsupported item mapping response.', 'cro-buddy' ) ); }
		$found = false;
		if ( $rows ) {
			if ( (string) ( $rows[0]['dimensionValues'][0]['value'] ?? '' ) !== (string) $id ) { return new \WP_Error( 'mapping', __( 'Google did not confirm the requested item ID.', 'cro-buddy' ) ); }
			if ( count( $rows[0]['metricValues'] ?? array() ) !== 3 ) { return new \WP_Error( 'mapping', __( 'Google returned incomplete item activity.', 'cro-buddy' ) ); }
			foreach ( $rows[0]['metricValues'] as $metric ) { if ( ! is_numeric( $metric['value'] ?? null ) || ! is_finite( (float) $metric['value'] ) || (float) $metric['value'] < 0 ) { return new \WP_Error( 'mapping', __( 'Google returned invalid item activity.', 'cro-buddy' ) ); } if ( (float) $metric['value'] > 0 ) { $found = true; } }
		}
		$result = array( 'status' => $found ? 'observed_numeric_id' : 'not_confirmed', 'item_id' => (string) $id, 'days' => $days, 'checked_at' => time(), 'note' => $found ? __( 'Google reports activity under this numeric product ID. Confirm your tracker uses it consistently for all funnel steps and variations.', 'cro-buddy' ) : __( 'No activity confirmed under this numeric ID. This does not prove tracking is broken: check traffic, delays, hostname, consent and whether your tracker sends SKU or variation IDs.', 'cro-buddy' ) );
		set_transient( $key, array( 'signature' => self::mapping_key( $id, $days ), 'result' => $result ), 300 ); return $result;
	}
}
