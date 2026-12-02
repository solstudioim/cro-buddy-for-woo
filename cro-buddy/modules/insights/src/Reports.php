<?php
/** Local reporting with explicit ordered-session denominators. @package CROBuddy\Insights */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** Builds reports from normalized first-party events. */
final class Reports {

	/**
	 * Return the bounded local report.
	 *
	 * @since 0.1.0
	 * @param array $filters Date, device, source and test filters.
	 * @return array
	 */
	public static function summary( array $filters = array() ): array {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		return self::aggregate( Store::events( $filters ), $filters, $currency );
	}

	/**
	 * Compute an ordered, closed funnel from trusted events.
	 *
	 * A session must perform every stage in sequence. Express/direct checkout is
	 * still represented in total orders but does not fabricate skipped stages.
	 *
	 * @since 0.1.0
	 * @param array  $events Normalized storage events in any order.
	 * @param array  $filters Report filters.
	 * @param string $currency Currency whose revenue may be summed.
	 * @return array
	 */
	public static function aggregate( array $events, array $filters = array(), string $currency = 'USD' ): array {
		$f         = Store::filters( $filters );
		$truncated = count( $events ) > Store::REPORT_LIMIT;
		$events    = array_slice( $events, 0, Store::REPORT_LIMIT );
		usort( $events, static function ( array $a, array $b ): int {
			$date = (int) ( $a['occurred_ms'] ?? strtotime( $a['created_at'] . ' UTC' ) * 1000 ) <=> (int) ( $b['occurred_ms'] ?? strtotime( $b['created_at'] . ' UTC' ) * 1000 );
			return 0 !== $date ? $date : ( (int) ( $a['id'] ?? 0 ) <=> (int) ( $b['id'] ?? 0 ) );
		} );
		$scope      = Scope::parse( $filters );
		$events     = Scope::cohort( $events, $scope );
		$definitions = Scope::stages( $scope );
		$keys       = array_keys( $definitions );
		$labels     = array_values( $definitions );
		$counts     = array_fill( 0, count( $keys ), 0 );
		$purchase_id = 'product' === $scope['type'] ? $scope['id'] : 0;
		$sessions   = array();
		$products   = array();
		$seen_ids   = array();
		$orders     = 0;
		$revenue    = 0.0;
		$currencies = array();
		foreach ( $events as $row ) {
			if ( isset( $seen_ids[ $row['event_id'] ] ) ) {
				continue;
			}
			$seen_ids[ $row['event_id'] ] = true;
			$key                       = $row['session_key'];
			if ( ! isset( $sessions[ $key ] ) ) {
				$sessions[ $key ] = 0;
			}
			$index = $sessions[ $key ];
			if ( $index < count( $keys ) && $row['event'] === $keys[ $index ] && ( 'purchase' !== $row['event'] || $purchase_id === (int) $row['product_id'] ) ) {
				++$counts[ $index ];
				++$sessions[ $key ];
			}
			if ( 'purchase' === $row['event'] && $purchase_id === (int) $row['product_id'] ) {
				++$orders;
				if ( '' !== $row['currency'] ) {
					$currencies[ $row['currency'] ] = true;
				}
				if ( $currency === $row['currency'] ) {
					$revenue += (float) $row['value'];
				}
			}
			$id = (int) $row['product_id'];
			if ( $id < 1 ) {
				continue;
			}
			if ( ! isset( $products[ $id ] ) ) {
				$products[ $id ] = array( 'id' => $id, 'view_sessions' => array(), 'cart_sessions' => array(), 'purchase_sessions' => array(), 'revenue' => 0.0 );
			}
			if ( 'view_item' === $row['event'] ) {
				$products[ $id ]['view_sessions'][ $key ] = true;
			} elseif ( 'add_to_cart' === $row['event'] ) {
				$products[ $id ]['cart_sessions'][ $key ] = true;
			} elseif ( 'purchase' === $row['event'] ) {
				$products[ $id ]['purchase_sessions'][ $key ] = true;
				if ( $currency === $row['currency'] ) {
					$products[ $id ]['revenue'] += (float) $row['value'];
				}
			}
		}
		$stages = array();
		foreach ( $keys as $i => $key ) {
			$stages[] = array( 'key' => $key, 'label' => $labels[ $i ], 'count' => $counts[ $i ] );
		}
		if ( ! empty( $filters['_compact'] ) ) { $products = array(); } // Snapshots do not need product objects or names.
		usort( $products, static fn( $a, $b ) => count( $b['view_sessions'] ) <=> count( $a['view_sessions'] ) );
		$products = array_slice( $products, 0, 100 ); // Bound product hydration before titles/links, preserving the existing100-row contract.
		if ( $products && function_exists( '_prime_post_caches' ) ) { _prime_post_caches( array_column( $products, 'id' ), false, false ); }
		$product_rows = array();
		foreach ( $products as $product ) {
			$id             = $product['id'];
			$product_rows[] = array(
				'id'        => $id,
				'name'      => self::product_name( $id ),
				'views'     => count( $product['view_sessions'] ),
				'carts'     => count( $product['cart_sessions'] ),
				'purchases' => count( $product['purchase_sessions'] ),
				'revenue'   => round( $product['revenue'], 6 ),
				'edit_url'  => function_exists( 'get_edit_post_link' ) ? ( get_edit_post_link( $id, 'raw' ) ?: '' ) : '',
			);
		}
		usort( $product_rows, static function ( array $a, array $b ): int { return $b['views'] <=> $a['views']; } );
		$quality = array(
			'truncated'          => $truncated,
			'event_limit'        => Store::REPORT_LIMIT,
			'event_count'        => count( $seen_ids ),
			'session_count'      => count( $sessions ),
			'insufficient_data'  => $counts[0] < 100,
			'unsequenced_orders' => max( 0, $orders - end( $counts ) ),
			'currencies'         => array_keys( $currencies ),
			'mixed_currency'     => count( $currencies ) > 1 || ( count( $currencies ) > 0 && ! isset( $currencies[ $currency ] ) ),
			'definition'         => __( 'Closed funnel: the same local session must view a product, add to cart, start checkout and complete a paid order in that order. Direct or express paths may skip steps. Revenue includes tracked paid orders in the store currency only.', 'cro-buddy' ),
		);
		$messages = array();
		if ( $truncated ) {
			$messages[] = __( 'This report reached the 20,000-event safety limit and is incomplete. Shorten the reporting period before drawing conclusions.', 'cro-buddy' );
		}
		if ( $quality['unsequenced_orders'] > 0 ) {
			$messages[] = __( 'Some tracked paid orders did not complete every step of this closed funnel. Express paths, missing events or delayed confirmation can explain this; it is not proof of a checkout fault.', 'cro-buddy' );
		}
		if ( $quality['mixed_currency'] ) {
			$messages[] = __( 'Tracked orders include another currency. Revenue shown here includes only the current store currency; amounts have not been converted.', 'cro-buddy' );
		}
		$quality['messages'] = $messages;
		if ( 'all' !== $scope['type'] ) {
			$quality['messages'][] = 'product' === $scope['type'] ? __( 'This funnel follows sessions that viewed and added this product, then checked out and purchased this product. Revenue uses this product’s line total. Other products do not complete its cart/purchase steps.', 'cro-buddy' ) : __( 'This funnel begins at the selected page visit and follows subsequent steps in the same session. Earlier activity is excluded. Ordinary page tracking starts with this release; historical page visits cannot be reconstructed.', 'cro-buddy' );
		}
		$quality['warnings'] = $messages;
		return array(
			'source'   => 'local',
			'unit'     => 'sessions',
			'stages'   => $stages,
			'scope'    => Scope::metadata( $scope ),
			'products' => array_slice( $product_rows, 0, 100 ),
			'totals'   => array( 'sessions' => count( $sessions ), 'orders' => $orders, 'revenue' => round( $revenue, 6 ), 'conversion_rate' => $counts[0] > 0 ? round( 100 * end( $counts ) / $counts[0], 2 ) : 0 ),
			'quality'  => $quality,
			'period'   => array( 'days' => $f['days'], 'start' => $f['start'], 'end' => $f['end'], 'timezone' => 'UTC', 'basis' => 'session_start' ),
			'currency' => $currency,
		);
	}

	/**
	 * Return up to 50 pseudonymous journey timelines.
	 *
	 * @since 0.1.0
	 * @param array $filters Report filters.
	 * @return array
	 */
	public static function journeys( array $filters = array() ): array {
		global $wpdb;
		$result = array();
		$scope = Scope::parse( $filters );
		foreach ( Store::sessions( $filters ) as $session ) {
			if ( 'all' !== $scope['type'] ) {
				list( $entry, $column ) = Scope::entry( $scope );
				$anchor = $wpdb->get_row( $wpdb->prepare( 'SELECT id,occurred_ms FROM %i WHERE session_key=%s AND event=%s AND %i=%d ORDER BY occurred_ms ASC,id ASC LIMIT 1', Store::table(), $session['session_key'], $entry, $column, $scope['id'] ), ARRAY_A );
				if ( ! $anchor ) { continue; }
				$raw = $wpdb->get_results( $wpdb->prepare(
					'SELECT * FROM %i WHERE session_key=%s AND (occurred_ms > %d OR (occurred_ms = %d AND id >= %d)) ORDER BY occurred_ms ASC,id ASC LIMIT 201',
					Store::table(), $session['session_key'], $anchor['occurred_ms'], $anchor['occurred_ms'], $anchor['id']
				), ARRAY_A );
			} else {
				$raw = $wpdb->get_results( $wpdb->prepare(
					'SELECT * FROM %i WHERE session_key=%s ORDER BY occurred_ms ASC,id ASC LIMIT 201',
					Store::table(), $session['session_key']
				), ARRAY_A );
			}
			$raw = $raw ?: array();
			$rows = Scope::cohort( $raw, $scope );
			$item = array(
				'session_id' => substr( $session['session_key'], 0, 12 ),
				'started_at' => $session['started_at'],
				'last_seen'  => $session['last_seen'],
				'device'     => $session['device'],
				'source'     => $session['source'],
				'is_test'    => (bool) $session['is_test'],
				'events'     => array(),
				'converted'  => false,
				'truncated'  => count( $raw ) > 200,
			);
			foreach ( array_slice( $rows, 0, 200 ) as $row ) {
				$product_id = (int) $row['product_id'];
				$page_id = 'view_page' === $row['event'] ? (int) ( $row['page_id'] ?? 0 ) : 0;
				$target = $product_id > 0
					? self::journey_target( $product_id, 'product' )
					: self::journey_target( $page_id, 'page' );
				$item['events'][] = array(
					'event' => $row['event'],
					'label' => self::event_label( $row['event'] ),
					'product_id' => $product_id,
					'product_name' => $product_id > 0 ? $target['title'] : '',
					'target' => $target,
					'at' => $row['created_at'],
					'value' => $row['value'],
					'currency' => $row['currency'],
				);
				$item['converted'] = $item['converted'] || ( 'purchase' === $row['event'] && ( 'product' === Scope::parse( $filters )['type'] ? Scope::parse( $filters )['id'] : 0 ) === (int) $row['product_id'] );
			}
			$item['event_count'] = count( $item['events'] );
			$result[]            = $item;
		}
		return $result;
	}

	/** Resolve public storefront destinations from recorded IDs. Never use a shopper URL. */
	private static function journey_target( int $id, string $type ): array {
		static $cache = array();
		if ( $id < 1 ) {
			return array( 'title' => '', 'url' => '' );
		}
		if ( isset( $cache[ $type ][ $id ] ) ) {
			return $cache[ $type ][ $id ];
		}
		$post = get_post( $id );
		if ( ! $post || $type !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return $cache[ $type ][ $id ] = array( 'title' => '', 'url' => '' );
		}
		$title = 'product' === $type ? self::product_name( $id ) : get_the_title( $post );
		if ( '' === $title ) {
			$title = sprintf( /* translators: %d: WordPress page ID. */ __( 'Page #%d', 'cro-buddy' ), $id );
		}
		return $cache[ $type ][ $id ] = array( 'title' => $title, 'url' => get_permalink( $post ) ?: '' );
	}

	/**
	 * Produce CSV-safe rows, including the header, from the selected local data.
	 *
	 * @since 0.1.0
	 * @param array $filters Report filters.
	 * @return array
	 */
	public static function export_rows( array $filters = array() ): array {
		$rows = array( array( 'Session', 'Time (UTC)', 'Event', 'Product', 'Page ID', 'Device', 'Source', 'Test traffic', 'Value', 'Currency' ) );
		foreach ( Scope::cohort( array_slice( Store::events( $filters ), 0, Store::REPORT_LIMIT ), Scope::parse( $filters ) ) as $event ) {
			$rows[] = array_map( array( self::class, 'csv_cell' ), array( substr( $event['session_key'], 0, 12 ), $event['created_at'], $event['event'], self::product_name( (int) $event['product_id'] ), (int) ( $event['page_id'] ?? 0 ), $event['device'], $event['source'], $event['is_test'] ? 'yes' : 'no', $event['value'], $event['currency'] ) );
		}
		return $rows;
	}

	/**
	 * Prevent formula execution when a CSV is opened in spreadsheet software.
	 *
	 * @since 0.1.0
	 * @param mixed $cell Cell value.
	 * @return string
	 */
	public static function csv_cell( $cell ): string {
		$cell = (string) $cell;
		return preg_match( '/^[\x00-\x20]*[=+@-]/', $cell ) ? "'" . $cell : $cell;
	}

	/**
	 * Resolve current catalog text on the authorized admin side only.
	 *
	 * @since 0.1.0
	 * @param int $id Product id.
	 * @return string
	 */
	public static function product_name( int $id ): string {
		if ( $id < 1 ) {
			return '';
		}
		static $cache = array();
		if ( ! isset( $cache[ $id ] ) ) {
			$name = function_exists( 'get_the_title' ) ? get_the_title( $id ) : '';
			$cache[ $id ] = $name ?: sprintf(
				/* translators: %d: WooCommerce product ID. */
				__( 'Product #%d', 'cro-buddy' ), $id
			);
		}
		return $cache[ $id ];
	}

	/**
	 * Human-readable event label.
	 *
	 * @since 0.1.0
	 * @param string $event Event name.
	 * @return string
	 */
	public static function event_label( string $event ): string {
		$labels = array( 'view_page' => __( 'Page viewed', 'cro-buddy' ), 'view_item' => __( 'Viewed product', 'cro-buddy' ), 'add_to_cart' => __( 'Added to cart', 'cro-buddy' ), 'view_cart' => __( 'Viewed cart', 'cro-buddy' ), 'begin_checkout' => __( 'Started checkout', 'cro-buddy' ), 'purchase' => __( 'Paid order', 'cro-buddy' ) );
		return $labels[ $event ] ?? $event;
	}
}
