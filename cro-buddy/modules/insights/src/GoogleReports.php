<?php
/**
 * Authorized, aggregate GA4 reporting. Individual journeys are local-only.
 *
 * @package ConvertSellInsights
 * @since 0.1.0
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** GA4 request construction and defensive response parsing. */
final class GoogleReports {

	/**
	 * Return a closed GA4 user funnel and separately labelled aggregate reports.
	 *
	 * @since 0.1.0
	 * @param array $filters Days, device, source and local test flag.
	 * @return array|\WP_Error Reporting data or a credential-free API error.
	 */
	public static function summary( array $filters ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( 'forbidden', __( 'You cannot view Google Analytics reports.', 'cro-buddy' ) );
		}
		$settings = Settings::get();
		$filters['hostname'] = $settings['ga4_hostname'] ?? '';
		$filters = self::filters( $filters );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}
		$property = (string) ( $settings['property_id'] ?? '' );
		if ( ! preg_match( '/^[1-9][0-9]{0,19}$/D', $property ) ) {
			return self::error( 'property', __( 'Select a Google Analytics property or enter its numeric Property ID.', 'cro-buddy' ) );
		}
		$status = Google::status();
		if ( empty( $status['connected'] ) ) {
			return self::error( 'connection', __( 'Connect Google before loading GA4 reports.', 'cro-buddy' ) );
		}
		$cache_key = 'csi_ga4_' . md5( wp_json_encode( array( $property, $filters, $status['revision'], home_url( '/' ) ) ) );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$cached['cached'] = true;
			return $cached;
		}
		$request = self::funnel_request( $filters );
		$result = Google::request( 'https://analyticsdata.googleapis.com/v1alpha/properties/' . $property . ':runFunnelReport', array( 'method' => 'POST', 'body' => wp_json_encode( $request ) ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$parsed = self::parse_funnel( $result, $filters );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$notes = array(
			__( 'Google Analytics funnel reporting is an alpha API and may change.', 'cro-buddy' ),
			__( 'This closed funnel counts users who complete the steps in order over the selected reporting window. It is not a same-session funnel or an order total.', 'cro-buddy' ),
			__( 'Express checkout and other paths that skip a step are outside this funnel. Drop-off alone does not identify its cause.', 'cro-buddy' ),
			__( 'GA4 data can be delayed or affected by consent, filtering and reporting thresholds.', 'cro-buddy' ),
		);
		if ( '' === $filters['hostname'] ) {
			array_unshift( $notes, __( 'Property-wide report: traffic from every hostname in this GA4 property is included. Set a report hostname to isolate one test site.', 'cro-buddy' ) );
		}
		if ( $parsed['sampled'] ) {
			$notes[] = __( 'Google sampled this report. Counts are estimates.', 'cro-buddy' );
		}
		if ( $parsed['thresholded'] ) {
			$notes[] = __( 'Google applied reporting thresholds; some data may be withheld.', 'cro-buddy' );
		}
		$counts = array_column( $parsed['stages'], 'count' );
		$totals = array( 'views' => $counts[0], 'purchases' => end( $counts ), 'conversion_rate' => $counts[0] > 0 ? round( end( $counts ) / $counts[0] * 100, 2 ) : 0 );
		$selected_scope = Scope::parse( $filters );
		if ( 'page' === $selected_scope['type'] ) { $notes[] = __( 'Page selection uses the current WordPress permalink. URL changes may split historical Google data.', 'cro-buddy' ); }
		if ( 'product' === $selected_scope['type'] ) { $notes[] = __( 'Product filtering assumes that GA4 item_id matches this WooCommerce product’s numeric ID. Verify your tracking integration’s item mapping.', 'cro-buddy' ); }
		if ( 'all' !== $selected_scope['type'] ) { $notes[] = __( 'This selection scopes the funnel steps. The property-wide product and order reports are hidden to avoid mixing them with this cohort.', 'cro-buddy' ); }
		$currency = '';
		$aggregate = 'all' === $selected_scope['type'] ? Google::request( 'https://analyticsdata.googleapis.com/v1beta/properties/' . $property . ':runReport', array( 'method' => 'POST', 'body' => wp_json_encode( self::aggregate_request( $filters ) ) ) ) : self::error( 'scoped_totals', '' );
		if ( 'all' === $selected_scope['type'] && ! is_wp_error( $aggregate ) ) {
			$aggregate_values = self::parse_aggregate( $aggregate );
			if ( ! is_wp_error( $aggregate_values ) ) {
				$totals['orders'] = $aggregate_values['orders'];
				$totals['revenue'] = $aggregate_values['revenue'];
				$currency = $aggregate_values['currency'];
			} else {
				$notes[] = __( 'GA4 order and revenue totals could not be read. The user funnel remains available.', 'cro-buddy' );
			}
		} elseif ( 'all' === $selected_scope['type'] ) {
			$notes[] = __( 'GA4 order and revenue totals are unavailable for this request. The user funnel remains available.', 'cro-buddy' );
		}
		$products = array();
		$product_report = 'all' === $selected_scope['type'] ? Google::request( 'https://analyticsdata.googleapis.com/v1beta/properties/' . $property . ':runReport', array( 'method' => 'POST', 'body' => wp_json_encode( self::product_request( $filters ) ) ) ) : self::error( 'scoped_products', '' );
		$product_error = '';
		if ( ! is_wp_error( $product_report ) ) {
			$products = self::parse_products( $product_report );
			if ( is_wp_error( $products ) ) {
				$product_error = $products->get_error_message();
				$products = array();
			}
		} else {
			$product_error = $product_report->get_error_message();
		}
		if ( 'all' !== $selected_scope['type'] ) { $products = array(); $product_error = ''; }
		if ( '' !== $product_error ) {
			$notes[] = __( 'GA4 product reporting is unavailable for these filters. No product values have been estimated.', 'cro-buddy' );
		} else {
			$notes[] = __( 'Product rows show GA4 item quantities, not unique visitors or ordered funnel steps. Their totals need not match the user funnel.', 'cro-buddy' );
		}
		$data = array(
			'source' => 'ga4', 'unit' => 'users', 'product_unit' => 'items', 'property_id' => $property,
			'stages' => $parsed['stages'], 'products' => $products, 'totals' => $totals,
			'selection' => Scope::metadata( $selected_scope ),
			'quality' => array( 'sampled' => $parsed['sampled'], 'thresholded' => $parsed['thresholded'], 'insufficient_data' => $counts[0] < 100, 'property_wide' => '' === $filters['hostname'], 'notes' => $notes, 'product_error' => $product_error ),
			'scope' => array( 'type' => '' === $filters['hostname'] ? 'property' : 'hostname', 'hostname' => $filters['hostname'] ),
			'period' => array( 'days' => $filters['days'], 'start' => self::date_ranges( $filters['days'] )[0]['startDate'], 'end' => 'today', 'timezone' => 'GA4 property timezone' ),
			'currency' => $currency, 'generated_at' => time(), 'cached' => false,
		);
		set_transient( $cache_key, $data, 300 );
		return $data;
	}

	/**
	 * Construct the same predefined funnel for every property.
	 *
	 * @since 0.1.0
	 * @param array $filters Input filters.
	 * @return array Request body. Call filters() first for arbitrary input.
	 */
	public static function funnel_request( array $filters ): array {
		$steps = array();
		$scope = Scope::parse( $filters );
		foreach ( self::definitions( $filters ) as $step ) {
			$event_filter = array( 'eventName' => $step['key'] );
			if ( 'product' === $scope['type'] && in_array( $step['key'], array( 'view_item', 'add_to_cart', 'purchase' ), true ) ) {
				$event_filter['funnelParameterFilterExpression'] = array( 'funnelParameterFilter' => array( 'itemParameterName' => 'item_id', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => (string) $scope['id'] ) ) );
			}
			if ( 'product' === $scope['type'] && in_array( $step['key'], array( 'view_item', 'add_to_cart', 'purchase' ), true ) ) {
				$event_filter['funnelParameterFilterExpression'] = array( 'funnelParameterFilter' => array( 'itemParameterName' => 'item_id', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => (string) $scope['id'] ) ) );
			}
			$expression = array( 'funnelEventFilter' => $event_filter );
			if ( 'page' === $scope['type'] && 'page_view' === $step['key'] ) {
				$path = wp_parse_url( get_permalink( $scope['id'] ), PHP_URL_PATH ) ?: '/';
				$expression = array( 'andGroup' => array( 'expressions' => array( $expression, array( 'funnelFieldFilter' => array( 'fieldName' => 'pagePath', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $path ) ) ) ) ) );
			}
			$steps[] = array( 'name' => $step['api_name'], 'isDirectlyFollowedBy' => false, 'filterExpression' => $expression );
		}
		$body = array( 'dateRanges' => self::date_ranges( (int) $filters['days'] ), 'funnel' => array( 'isOpenFunnel' => false, 'steps' => $steps ), 'funnelVisualizationType' => 'STANDARD_FUNNEL', 'limit' => '100', 'returnPropertyQuota' => true );
		return self::with_filters( $body, $filters );
	}

	/**
	 * Parse a no-breakdown visualization without summing user counts across segments.
	 *
	 * @since 0.1.0
	 * @param array $response Google funnel response.
	 * @return array|\WP_Error Validated stages and quality flags.
	 */
	public static function parse_funnel( array $response, array $filters = array() ): array|\WP_Error {
		$report = $response['funnelVisualization'] ?? null;
		if ( ! is_array( $report ) ) {
			return self::error( 'schema', __( 'Google did not return the expected funnel report. No counts have been inferred.', 'cro-buddy' ) );
		}
		$dimensions = self::headers( $report['dimensionHeaders'] ?? array() );
		$metrics = self::headers( $report['metricHeaders'] ?? array() );
		$step_index = array_search( 'funnelStepName', $dimensions, true );
		$user_index = array_search( 'activeUsers', $metrics, true );
		if ( false === $step_index || false === $user_index || 1 !== count( $dimensions ) || ! is_array( $report['rows'] ?? array() ) ) {
			return self::error( 'schema', __( 'Google returned an unsupported funnel format. No counts have been inferred.', 'cro-buddy' ) );
		}
		$definitions = self::definitions( $filters );
		$stages = array_map( static fn( $step ) => array( 'key' => $step['key'], 'label' => $step['label'], 'count' => 0 ), $definitions );
		$seen = array();
		foreach ( $report['rows'] ?? array() as $row ) {
			$label = $row['dimensionValues'][ $step_index ]['value'] ?? '';
			$value = $row['metricValues'][ $user_index ]['value'] ?? null;
			if ( ! is_string( $label ) || ! preg_match( '/^([1-5])\. (.+)$/D', $label, $match ) || (int) $match[1] > count( $definitions ) || ! is_string( $value ) || ! ctype_digit( $value ) || strlen( $value ) > 15 ) {
				return self::error( 'schema', __( 'Google returned an invalid funnel row. No counts have been inferred.', 'cro-buddy' ) );
			}
			$index = (int) $match[1] - 1;
			if ( $match[2] !== $definitions[ $index ]['api_name'] || isset( $seen[ $index ] ) ) {
				return self::error( 'schema', __( 'Google returned ambiguous funnel steps. No counts have been inferred.', 'cro-buddy' ) );
			}
			$seen[ $index ] = true;
			$stages[ $index ]['count'] = (int) $value;
		}
		for ( $index = 1; $index < count( $definitions ); $index++ ) {
			if ( $stages[ $index ]['count'] > $stages[ $index - 1 ]['count'] ) {
				return self::error( 'schema', __( 'Google returned counts inconsistent with a closed funnel. No counts have been inferred.', 'cro-buddy' ) );
			}
		}
		$metadata = $report['metadata'] ?? array();
		$sampled = false;
		foreach ( $metadata['samplingMetadatas'] ?? array() as $sampling ) {
			if ( (float) ( $sampling['samplesReadCount'] ?? 0 ) < (float) ( $sampling['samplingSpaceSize'] ?? 0 ) ) {
				$sampled = true;
			}
		}
		return array( 'stages' => $stages, 'sampled' => $sampled, 'thresholded' => ! empty( $metadata['subjectToThresholding'] ) );
	}

	/** @since 0.1.0 @param array $filters Report filters. @return array Totals request. */
	public static function aggregate_request( array $filters ): array {
		return self::with_filters( array( 'dateRanges' => self::date_ranges( (int) $filters['days'] ), 'metrics' => array( array( 'name' => 'ecommercePurchases' ), array( 'name' => 'totalRevenue' ) ), 'limit' => '1', 'keepEmptyRows' => true ), $filters );
	}

	/** @since 0.1.0 @param array $filters Report filters. @return array Item report request. */
	public static function product_request( array $filters ): array {
		return self::with_filters( array( 'dateRanges' => self::date_ranges( (int) $filters['days'] ), 'dimensions' => array( array( 'name' => 'itemId' ), array( 'name' => 'itemName' ) ), 'metrics' => array( array( 'name' => 'itemsViewed' ), array( 'name' => 'itemsAddedToCart' ), array( 'name' => 'itemsPurchased' ), array( 'name' => 'itemRevenue' ) ), 'orderBys' => array( array( 'metric' => array( 'metricName' => 'itemsViewed' ), 'desc' => true ) ), 'limit' => '50' ), $filters );
	}

	/** @since 0.1.0 @param array $report GA4 aggregate response. @return array|\WP_Error Totals. */
	public static function parse_aggregate( array $report ): array|\WP_Error {
		$headers = self::headers( $report['metricHeaders'] ?? array() );
		$order_index = array_search( 'ecommercePurchases', $headers, true );
		$revenue_index = array_search( 'totalRevenue', $headers, true );
		if ( false === $order_index || false === $revenue_index || ! is_array( $report['rows'] ?? array() ) || count( $report['rows'] ?? array() ) > 1 ) {
			return self::error( 'aggregate_schema', __( 'Google returned unsupported order totals.', 'cro-buddy' ) );
		}
		$empty = empty( $report['rows'] );
		$values = $report['rows'][0]['metricValues'] ?? array();
		$orders = $empty ? '0' : ( $values[ $order_index ]['value'] ?? null );
		$revenue = $empty ? '0' : ( $values[ $revenue_index ]['value'] ?? null );
		if ( ! self::number( $orders ) || ! self::number( $revenue, true ) ) {
			return self::error( 'aggregate_schema', __( 'Google returned invalid order totals.', 'cro-buddy' ) );
		}
		$currency = $report['metadata']['currencyCode'] ?? '';
		return array( 'orders' => (int) $orders, 'revenue' => (float) $revenue, 'currency' => is_string( $currency ) && preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : '' );
	}

	/** @since 0.1.0 @param array $report GA4 item response. @return array|\WP_Error Item counts. */
	public static function parse_products( array $report ): array|\WP_Error {
		$dimensions = self::headers( $report['dimensionHeaders'] ?? array() );
		$metrics = self::headers( $report['metricHeaders'] ?? array() );
		$required_dimensions = array( 'itemId', 'itemName' );
		$required_metrics = array( 'itemsViewed', 'itemsAddedToCart', 'itemsPurchased', 'itemRevenue' );
		if ( array_diff( $required_dimensions, $dimensions ) || array_diff( $required_metrics, $metrics ) || ! is_array( $report['rows'] ?? array() ) ) {
			return self::error( 'product_schema', __( 'Google returned an unsupported product report.', 'cro-buddy' ) );
		}
		$products = array();
		foreach ( array_slice( $report['rows'] ?? array(), 0, 50 ) as $row ) {
			$values = array();
			foreach ( $required_metrics as $metric ) {
				$value = $row['metricValues'][ array_search( $metric, $metrics, true ) ]['value'] ?? null;
				if ( ! self::number( $value, 'itemRevenue' === $metric ) ) {
					return self::error( 'product_schema', __( 'Google returned invalid product values.', 'cro-buddy' ) );
				}
				$values[ $metric ] = (float) $value;
			}
			$id = $row['dimensionValues'][ array_search( 'itemId', $dimensions, true ) ]['value'] ?? null;
			$name = $row['dimensionValues'][ array_search( 'itemName', $dimensions, true ) ]['value'] ?? null;
			if ( ! is_string( $id ) || ! is_string( $name ) ) {
				return self::error( 'product_schema', __( 'Google returned invalid product identifiers.', 'cro-buddy' ) );
			}
			$name = sanitize_text_field( $name );
			// Existing integrations may use numeric SKUs. A matching WP ID is not a proven mapping.
			$products[] = array( 'id' => substr( $id, 0, 200 ), 'name' => substr( $name, 0, 300 ), 'views' => (int) $values['itemsViewed'], 'carts' => (int) $values['itemsAddedToCart'], 'purchases' => (int) $values['itemsPurchased'], 'revenue' => $values['itemRevenue'], 'edit_url' => '', 'unit' => 'items' );
		}
		return $products;
	}

	/**
	 * Validate input; local test segmentation cannot be assumed for a GA4 property.
	 *
	 * @since 0.1.0
	 * @param array $filters Input filters.
	 * @return array|\WP_Error Normalized filters.
	 */
	public static function filters( array $filters ): array|\WP_Error {
		if ( ! empty( $filters['test'] ) ) {
			return self::error( 'test_filter', __( 'Test activity filtering is available for local reports. GA4 uses the filters configured in your Google property.', 'cro-buddy' ) );
		}
		$days = $filters['days'] ?? 30;
		$device = $filters['device'] ?? 'all';
		$source = $filters['source'] ?? 'all';
		$hostname = $filters['hostname'] ?? '';
		if ( ! is_scalar( $days ) || ! ctype_digit( (string) $days ) || (int) $days < 1 || (int) $days > 90 || ! is_string( $device ) || ! in_array( $device, array( 'all', 'desktop', 'mobile', 'tablet' ), true ) || ! is_string( $source ) || strlen( $source ) > 100 || preg_match( '/[\x00-\x1F\x7F]/', $source ) || ! is_string( $hostname ) || ( '' !== $hostname && ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/Di', $hostname ) ) ) {
			return self::error( 'filters', __( 'Choose a valid report period, device and traffic source.', 'cro-buddy' ) );
		}
		$scope = Scope::parse( $filters );
		if ( 'page' === $scope['type'] && wp_parse_url( get_permalink( $scope['id'] ), PHP_URL_QUERY ) ) { return self::error( 'page_permalink', __( 'GA4 page selection requires a pretty permalink without query parameters.', 'cro-buddy' ) ); }
		return array( 'focus' => $scope['focus'], 'days' => (int) $days, 'device' => $device, 'source' => trim( $source ), 'hostname' => strtolower( $hostname ), 'test' => false );
	}

	/** @since 0.1.0 @return array Funnel definitions, with stable API names. */
	private static function definitions( array $filters = array() ): array {
		$names = array( 'view_page' => 'Selected page viewed', 'view_item' => 'Product views', 'add_to_cart' => 'Add to cart', 'begin_checkout' => 'Checkout', 'purchase' => 'Purchase' );
		$result = array();
		foreach ( Scope::stages( Scope::parse( $filters ) ) as $key => $label ) { $result[] = array( 'key' => 'view_page' === $key ? 'page_view' : $key, 'api_name' => $names[ $key ], 'label' => $label ); }
		return $result;
	}

	/** @since 0.1.0 @param int $days Inclusive days. @return array Date ranges. */
	private static function date_ranges( int $days ): array {
		return array( array( 'startDate' => ( max( 1, min( 90, $days ) ) - 1 ) . 'daysAgo', 'endDate' => 'today' ) );
	}

	/** @since 0.1.0 @param array $body Request body. @param array $filters Normalized filters. @return array Filtered request. */
	private static function with_filters( array $body, array $filters ): array {
		$expressions = array();
		if ( ! empty( $filters['hostname'] ) ) {
			$expressions[] = array( 'filter' => array( 'fieldName' => 'hostName', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $filters['hostname'], 'caseSensitive' => false ) ) );
		}
		if ( 'all' !== $filters['device'] ) {
			$expressions[] = array( 'filter' => array( 'fieldName' => 'deviceCategory', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $filters['device'] ) ) );
		}
		if ( '' !== $filters['source'] && 'all' !== $filters['source'] ) {
			$expressions[] = array( 'filter' => array( 'fieldName' => 'sessionSource', 'stringFilter' => array( 'matchType' => 'EXACT', 'value' => $filters['source'] ) ) );
		}
		if ( $expressions ) {
			$body['dimensionFilter'] = array( 'andGroup' => array( 'expressions' => $expressions ) );
		}
		return $body;
	}

	/** @since 0.1.0 @param mixed $headers Response column descriptors. @return array Column names. */
	private static function headers( mixed $headers ): array {
		if ( ! is_array( $headers ) ) {
			return array();
		}
		return array_map( static fn( $header ) => is_array( $header ) && is_string( $header['name'] ?? null ) ? $header['name'] : '', $headers );
	}

	/** @since 0.1.0 @param mixed $value Numeric response string. @param bool $signed Allow negative revenue. @return bool Valid finite number. */
	private static function number( mixed $value, bool $signed = false ): bool {
		return is_string( $value ) && strlen( $value ) <= 30 && preg_match( $signed ? '/^-?[0-9]+(?:\.[0-9]+)?$/D' : '/^[0-9]+$/D', $value ) && is_finite( (float) $value );
	}

	/** @since 0.1.0 @param string $code Error code. @param string $message Safe message. @return \WP_Error Error. */
	private static function error( string $code, string $message ): \WP_Error {
		return new \WP_Error( 'csi_ga4_' . $code, $message );
	}
}
