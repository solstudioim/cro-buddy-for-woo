<?php
/** Report cohorts selected by public WordPress object IDs. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;

final class Scope {
	/** @since 0.2.0 @param array $scope Selector. @return array Stage definitions for the actual starting page. */
	public static function stages( array $scope ): array {
		$steps = array( 'view_item' => __( 'Product views', 'cro-buddy' ), 'add_to_cart' => __( 'Added to cart', 'cro-buddy' ), 'begin_checkout' => __( 'Checkout started', 'cro-buddy' ), 'purchase' => __( 'Purchased', 'cro-buddy' ) );
		if ( 'page' === $scope['type'] ) {
			if ( function_exists( 'get_option' ) && $scope['id'] === (int) get_option( 'woocommerce_cart_page_id' ) ) { $steps = array_slice( $steps, 2, null, true ); }
			if ( function_exists( 'get_option' ) && $scope['id'] === (int) get_option( 'woocommerce_checkout_page_id' ) ) { $steps = array_slice( $steps, -1, null, true ); }
			$steps = array( 'view_page' => __( 'Selected page viewed', 'cro-buddy' ) ) + $steps;
		}
		return $steps;
	}
	/** @since 0.2.0 @param array $filters Input. @return array Validated selector. */
	public static function parse( array $filters ): array {
		$focus = $filters['focus'] ?? 'all';
		if ( is_string( $focus ) && preg_match( '/^(product|page):([1-9][0-9]{0,9})$/D', $focus, $m ) ) {
			return array( 'focus' => $focus, 'type' => $m[1], 'id' => (int) $m[2] );
		}
		return array( 'focus' => 'all', 'type' => 'all', 'id' => 0 );
	}

	/** @since 0.2.0 @param array $scope Selector. @return array Entry event and ID field. */
	public static function entry( array $scope ): array {
		return 'product' === $scope['type'] ? array( 'view_item', 'product_id' ) : array( 'view_page', 'page_id' );
	}

	/** Keep complete downstream journeys after the selected entry, not just matching event rows.
	 * @since 0.2.0 @param array $rows Chronological events. @param array $scope Selector. @return array
	 */
	public static function cohort( array $rows, array $scope ): array {
		if ( 'all' === $scope['type'] ) { return $rows; }
		list( $event, $field ) = self::entry( $scope );
		$started = array(); $result = array();
		foreach ( $rows as $row ) {
			$key = $row['session_key'];
			if ( $event === $row['event'] && $scope['id'] === (int) ( $row[ $field ] ?? 0 ) ) { $started[ $key ] = true; }
			if ( empty( $started[ $key ] ) ) { continue; }
			if ( 'product' === $scope['type'] && in_array( $row['event'], array( 'view_item', 'add_to_cart', 'purchase' ), true ) && $scope['id'] !== (int) $row['product_id'] ) { continue; }
			$result[] = $row;
		}
		return $result;
	}

	/** @since 0.2.0 @param array $scope Selector. @return array Safe report metadata. */
	public static function metadata( array $scope ): array {
		$scope['label'] = 'all' === $scope['type'] ? __( 'All products', 'cro-buddy' ) : ( function_exists( 'get_the_title' ) ? ( get_the_title( $scope['id'] ) ?: ucfirst( $scope['type'] ) . ' #' . $scope['id'] ) : ucfirst( $scope['type'] ) . ' #' . $scope['id'] );
		if ( $scope['id'] && function_exists( 'get_post_status' ) && ( 'publish' !== get_post_status( $scope['id'] ) || $scope['type'] !== get_post_type( $scope['id'] ) || '' !== (string) get_post_field( 'post_password', $scope['id'] ) ) ) {
			$scope['label'] = __( 'Unavailable selection', 'cro-buddy' ) . ' #' . $scope['id'];
		}
		return $scope;
	}
}
