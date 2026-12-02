<?php
/** Native WooCommerce Analytics adapter. Sales are not a visitor funnel. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;

/** Read the same reporting controllers as WooCommerce, without REST credentials or external HTTP. */
final class WooSales {
	/** @since 0.4.0 @param array $filters Common report controls. @return array|\WP_Error Native sales data. */
	public static function summary( array $filters ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return new \WP_Error( 'csi_woo_forbidden', __( 'You cannot view sales reports.', 'cro-buddy' ) ); }
		$scope = Scope::parse( $filters );
		if ( 'page' === $scope['type'] ) { return new \WP_Error( 'csi_woo_page', __( 'WooCommerce Analytics does not measure page visits. Choose All products or a product for sales performance; choose Google Analytics or local sessions for a page funnel.', 'cro-buddy' ) ); }
		if ( 'all' !== ( $filters['device'] ?? 'all' ) || 'all' !== ( $filters['source'] ?? 'all' ) || ! empty( $filters['test'] ) ) { return new \WP_Error( 'csi_woo_filters', __( 'Native WooCommerce product reports do not support these device, traffic-source or CRO Buddy test-session filters.', 'cro-buddy' ) ); }
		$days = max( 1, min( 90, (int) ( $filters['days'] ?? 30 ) ) );
		$now = current_datetime();
		$after = $now->modify( '-' . ( $days - 1 ) . ' days' )->setTime( 0, 0 )->format( 'Y-m-d\TH:i:s' );
		// Stable day boundaries let WooCommerce reuse and invalidate its native report cache.
		$before = $now->setTime( 23, 59, 59 )->format( 'Y-m-d\TH:i:s' );
		$period = Store::period( $filters['_period'] ?? null );
		if ( $period ) { $after = $period['start'] . 'T00:00:00'; $before = $period['end'] . 'T23:59:59'; }
		$params = array( 'after' => $after, 'before' => $before, 'per_page' => 20, 'page' => 1, 'orderby' => 'items_sold', 'order' => 'desc', 'extended_info' => false );
		if ( $scope['id'] ) { $params['products'] = array( $scope['id'] ); }
		$rows = ! empty( $filters['_compact'] ) ? array() : self::report( '/wc-analytics/reports/products', $params );
		if ( is_wp_error( $rows ) ) { return $rows; }
		$stats_params = array( 'after' => $after, 'before' => $before, 'interval' => 'month', 'per_page' => 4, 'page' => 1 );
		if ( $scope['id'] ) { $stats_params['products'] = array( $scope['id'] ); }
		$stats = self::report( '/wc-analytics/reports/products/stats', $stats_params );
		if ( is_wp_error( $stats ) ) { return $stats; }
		if ( ! is_array( $rows ) || ! is_array( $stats['totals'] ?? null ) ) { return new \WP_Error( 'csi_woo_response', __( 'WooCommerce returned an incomplete sales report. Check its Analytics status.', 'cro-buddy' ) ); }
		foreach ( array( 'items_sold', 'orders_count', 'net_revenue' ) as $field ) {
			if ( ! isset( $stats['totals'][$field] ) || ! is_numeric( $stats['totals'][$field] ) || ! is_finite( (float) $stats['totals'][$field] ) ) { return new \WP_Error( 'csi_woo_response', __( 'WooCommerce returned incomplete totals. No sales values have been estimated.', 'cro-buddy' ) ); }
		}
		$ids = array_map( 'intval', array_column( array_slice( $rows, 0, 20 ), 'product_id' ) );
		if ( $ids ) { get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'post__in' => $ids, 'posts_per_page' => 20, 'update_post_meta_cache' => false, 'update_post_term_cache' => false ) ); }
		$products = array();
		foreach ( array_slice( $rows, 0, 20 ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['product_id'] ) ) { continue; }
			$id = (int) $row['product_id'];
			$name = wp_strip_all_tags( get_the_title( $id ) ) ?: sprintf(
				/* translators: %d: WooCommerce product ID. */
				__( 'Product #%d', 'cro-buddy' ), $id
			);
			$products[] = array( 'id' => $id, 'name' => $name, 'items_sold' => (int) ( $row['items_sold'] ?? 0 ), 'orders' => (int) ( $row['orders_count'] ?? 0 ), 'net_sales' => (float) ( $row['net_revenue'] ?? 0 ) );
		}
		return array( 'source' => 'woo', 'unit' => 'sales', 'selection' => Scope::metadata( $scope ), 'products' => $products,
			'totals' => array( 'items_sold' => (int) ( $stats['totals']['items_sold'] ?? 0 ), 'orders' => (int) ( $stats['totals']['orders_count'] ?? 0 ), 'net_sales' => (float) ( $stats['totals']['net_revenue'] ?? 0 ) ),
			'currency' => get_woocommerce_currency(), 'period' => array( 'start' => $after, 'end' => $before, 'timezone' => wp_timezone_string() ) );
	}

	/** Check current inventory against recent sales for the highest-volume products. */
	public static function inventory_risks( array $report ): array {
		$period = Store::period( array(
			'start' => substr( $report['period']['start'], 0, 10 ),
			'end'   => substr( $report['period']['end'], 0, 10 ),
		) );
		if ( ! $period ) {
			return array();
		}
		$start = new \DateTimeImmutable( $period['start'], wp_timezone() );
		$end = new \DateTimeImmutable( $period['end'], wp_timezone() );
		$days = (int) $start->diff( $end )->days + 1;
		$risks = array();
		$sales_rows = array_slice( $report['products'], 0, 5 );
		$variable_ids = array();
		foreach ( $sales_rows as $sales ) {
			$product = wc_get_product( $sales['id'] );
			if ( $product && $product->is_type( 'variable' ) && ! $product->managing_stock() && $product->is_in_stock() ) {
				$variable_ids[] = $product->get_id();
			}
		}
		if ( $variable_ids ) {
			$variations = self::report( '/wc-analytics/reports/variations', array(
				'after' => $report['period']['start'], 'before' => $report['period']['end'],
				'products' => $variable_ids, 'per_page' => 20, 'orderby' => 'items_sold', 'order' => 'desc',
			) );
			if ( is_array( $variations ) ) {
				foreach ( $variations as $row ) {
					$id = (int) ( $row['variation_id'] ?? 0 );
					$parent_id = (int) ( $row['product_id'] ?? 0 );
					$variation = $id ? wc_get_product( $id ) : null;
					if ( ! $variation || ! in_array( $parent_id, $variable_ids, true ) || $parent_id !== $variation->get_parent_id() || $id !== $variation->get_stock_managed_by_id() ) {
						continue;
					}
					$sales_rows[] = array(
						'id' => $id, 'parent_id' => $parent_id, 'name' => wp_strip_all_tags( $variation->get_name() ),
						'items_sold' => (int) ( $row['items_sold'] ?? 0 ), 'net_sales' => (float) ( $row['net_revenue'] ?? 0 ),
					);
				}
			}
		}
		foreach ( $sales_rows as $sales ) {
			$product = wc_get_product( $sales['id'] );
			if ( ! $product || 'publish' !== $product->get_status() || $sales['items_sold'] <= 0 ) {
				continue;
			}
			$stock = $product->managing_stock() ? $product->get_stock_quantity() : null;
			$threshold = wc_get_low_stock_amount( $product );
			if ( $product->is_in_stock() && ( null === $stock || $stock > $threshold ) ) {
				continue;
			}
			$cover = null === $stock || $product->backorders_allowed() ? null : max( 0, (float) $stock ) * $days / $sales['items_sold'];
			$risks[] = $sales + array(
				'stock'      => $stock,
				'cover'      => $cover,
				'out'        => ! $product->is_in_stock(),
				'backorders' => $product->backorders_allowed(),
				'edit_url'   => get_edit_post_link( $sales['parent_id'] ?? $product->get_id(), 'raw' ) ?: '',
			);
		}
		usort( $risks, static function ( array $a, array $b ): int {
			return ( $b['out'] <=> $a['out'] ) ?: ( $b['net_sales'] <=> $a['net_sales'] );
		} );
		return array_slice( $risks, 0, 5 );
	}

	/** @since 0.4.0 @param string $route Fixed same-process REST route. @param array $params Bounded report args. @return mixed Native data or safe error. */
	private static function report( string $route, array $params ): mixed {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		if ( $response->is_error() || $response->get_status() >= 400 ) { return new \WP_Error( 'csi_woo_report', __( 'WooCommerce Analytics could not load this sales report. Check reporting permissions and Analytics data availability.', 'cro-buddy' ) ); }
		return $response->get_data();
	}

	/** @since 0.4.0 @param array $report Sales report. @return array Explicit-unit CSV, with no invented traffic fields. */
	public static function export_rows( array $report ): array {
		$rows = array( array( 'Source', 'Period start', 'Period end', 'Product ID', 'Product', 'Items sold', 'Orders containing product', 'Net sales', 'Store reporting currency' ) );
		foreach ( $report['products'] as $product ) { $rows[] = array( 'WooCommerce Analytics', $report['period']['start'], $report['period']['end'], $product['id'], $product['name'], $product['items_sold'], $product['orders'], $product['net_sales'], $report['currency'] ); }
		return $rows;
	}
}
