<?php
/** Consent-gated WooCommerce measurement. @package CROBuddy\Insights */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** Collects bounded anonymous events and server-confirmed order outcomes. */
final class Tracker {

	/** @var string Signed, HttpOnly session cookie name. */
	const COOKIE = 'csi_session';

	/**
	 * Register storefront, REST and WooCommerce hooks.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 30 );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'added_to_cart' ), 20, 6 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'capture_order_context' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'capture_order_context' ), 20, 2 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'payment_complete' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'paid_status' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'paid_status' ), 20 );
	}

	/**
	 * Whether this request has a valid statistics-consent basis.
	 *
	 * @since 0.1.0
	 * @return bool
	 */
	public static function consent_allowed(): bool {
		if ( \CROBuddy\Experiments::in_private_qa() ) {
			return false;
		}
		$settings = Settings::get();
		if ( empty( $settings['local_tracking'] ) ) {
			return false;
		}
		if ( ! empty( $settings['exclude_admins'] ) && current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		if ( 'test' === ( $settings['consent_mode'] ?? '' ) && Settings::is_test_environment() ) {
			return true;
		}
		return function_exists( 'wp_has_consent' ) && true === wp_has_consent( 'statistics' );
	}

	/**
	 * Register narrowly scoped public ingestion endpoints.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function routes(): void {
		foreach ( array( '/session' => 'start_session', '/collect' => 'collect', '/forget' => 'forget', '/pending' => 'pending' ) as $route => $method ) {
			register_rest_route( 'convertsell-insights/v1', $route, array(
				'methods'             => 'POST',
				'callback'            => array( self::class, $method ),
				'permission_callback' => array( self::class, 'public_permission' ),
			) );
		}
	}

	/**
	 * Require same origin, JSON, bounded payload and ephemeral abuse limits.
	 *
	 * Public metrics remain untrusted browser observations, never order truth.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function public_permission( $request ) {
		$origin = $request->get_header( 'origin' );
		if ( ! is_string( $origin ) || '' === $origin || self::origin( $origin ) !== self::origin( home_url( '/' ) ) ) {
			return new \WP_Error( 'csi_origin', __( 'This request must come from this store.', 'cro-buddy' ), array( 'status' => 403 ) );
		}
		if ( strlen( $request->get_body() ) > 8192 || false === stripos( $request->get_header( 'content-type' ), 'application/json' ) ) {
			return new \WP_Error( 'csi_payload', __( 'The measurement request is not valid.', 'cro-buddy' ), array( 'status' => 400 ) );
		}
		// Only a salted, minute-scoped hash is kept for one minute; never the IP.
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
		$key    = 'csi_rate_' . substr( hash_hmac( 'sha256', $remote . '|' . gmdate( 'YmdHi' ), wp_salt( 'nonce' ) ), 0, 32 );
		$count  = (int) get_transient( $key );
		if ( $count >= 180 ) {
			return new \WP_Error( 'csi_rate_limit', __( 'Please retry measurement shortly.', 'cro-buddy' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Canonical scheme/host/port origin (no path or query).
	 *
	 * @since 0.1.0
	 * @param string $url URL.
	 * @return string
	 */
	public static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Create or renew an anonymous cookie after consent was observed.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function start_session( $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || true !== ( $body['consent'] ?? false ) || ! self::consent_allowed() ) {
			return new \WP_Error( 'csi_consent', __( 'Statistics consent is required before tracking.', 'cro-buddy' ), array( 'status' => 403 ) );
		}
		$settings = Settings::get();
		$is_test  = 'test' === ( $settings['consent_mode'] ?? '' ) && Settings::is_test_environment();
		$context  = self::context();
		$is_new   = ! $context || (bool) $context['test'] !== $is_test;
		if ( $is_new ) {
			$context = array( 'id' => bin2hex( random_bytes( 16 ) ), 'started' => time(), 'device' => Store::device( $body['device'] ?? '' ), 'source' => Store::source( $body['source'] ?? '' ), 'test' => $is_test );
		}
		$context['expires'] = time() + 30 * MINUTE_IN_SECONDS;
		$token              = self::sign_context( $context );
		self::set_cookie( $token, $context['expires'] );
		$response = new \WP_REST_Response( array( 'ready' => true, 'test' => $is_test, 'newSession' => $is_new, 'expires' => $context['expires'], 'serverTimeMs' => (int) floor( microtime( true ) * 1000 ) ), 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Accept only browser-observable page stages; purchases/cart adds are server events.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function collect( $request ) {
		$context = self::context();
		$body    = $request->get_json_params();
		if ( ! self::consent_allowed() || ! $context || ! is_array( $body ) || true !== ( $body['consent'] ?? false ) ) {
			return new \WP_Error( 'csi_consent', __( 'Statistics consent and a current session are required.', 'cro-buddy' ), array( 'status' => 403 ) );
		}
		$events = $body['events'] ?? null;
		if ( ! is_array( $events ) || count( $events ) < 1 || count( $events ) > 20 ) {
			return new \WP_Error( 'csi_events', __( 'The event batch is not valid.', 'cro-buddy' ), array( 'status' => 400 ) );
		}
		$normalized = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! in_array( $event['event'] ?? '', array( 'view_page', 'view_item', 'view_cart', 'begin_checkout' ), true ) || ! is_string( $event['event_id'] ?? null ) || ! preg_match( '/^[a-f0-9-]{16,64}$/D', $event['event_id'] ) ) {
				return new \WP_Error( 'csi_event', __( 'This event cannot be recorded from the browser.', 'cro-buddy' ), array( 'status' => 400 ) );
			}
			$product_id = max( 0, (int) ( $event['product_id'] ?? 0 ) );
			if ( 'view_item' === $event['event'] ) {
				$product = wc_get_product( $product_id );
				if ( ! $product || 'publish' !== $product->get_status() ) {
					return new \WP_Error( 'csi_product', __( 'This product cannot be measured.', 'cro-buddy' ), array( 'status' => 400 ) );
				}
				$product_id = $product->get_parent_id() ?: $product->get_id();
			} else {
				$product_id = 0;
			}
			$row               = self::event_context( $context );
			$row['event_id']    = $context['id'] . ':' . $event['event_id'];
			$row['event']       = $event['event'];
			$row['product_id']  = $product_id;
			if ( 'view_page' === $event['event'] ) {
				$page_id = max( 0, (int) ( $event['page_id'] ?? 0 ) );
				if ( 'page' !== get_post_type( $page_id ) || 'publish' !== get_post_status( $page_id ) || '' !== (string) get_post_field( 'post_password', $page_id ) ) {
					return new \WP_Error( 'csi_page', __( 'This page cannot be measured.', 'cro-buddy' ), array( 'status' => 400 ) );
				}
				$row['page_id'] = $page_id;
			}
			// Browser time is corrected to the session handshake's server clock.
			// Bound it tightly; no client can backfill historic or future traffic.
			$at = isset( $event['at'] ) && is_numeric( $event['at'] ) ? (int) $event['at'] : 0;
			if ( $at >= $context['started'] * 1000 && $at <= (int) floor( microtime( true ) * 1000 ) + 1000 ) {
				$row['occurred_ms'] = $at;
				$row['created_at']  = gmdate( 'Y-m-d H:i:s', (int) floor( $at / 1000 ) );
			}
			$normalized[]      = $row;
		}
		$accepted = 0;
		foreach ( $normalized as $row ) {
			$accepted += Store::insert( $row ) ? 1 : 0;
		}
		$response = new \WP_REST_Response( array( 'accepted' => $accepted ), 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Expire the session cookie when statistics consent is withdrawn.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request (unused).
	 * @return \WP_REST_Response
	 */
	public static function forget( $request ) {
		$context = self::context();
		if ( $context ) {
			delete_transient( 'csi_pending_' . substr( hash_hmac( 'sha256', $context['id'], wp_salt( 'auth' ) ), 0, 32 ) );
		}
		self::set_cookie( '', time() - HOUR_IN_SECONDS );
		return new \WP_REST_Response( array( 'forgotten' => true ), 200 );
	}

	/**
	 * Read bounded server-confirmed cart events for optional Google forwarding.
	 *
	 * @since 0.1.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function pending( $request ) {
		$context = self::context();
		$body    = $request->get_json_params();
		if ( ! $context || ! self::consent_allowed() || ! is_array( $body ) || true !== ( $body['consent'] ?? false ) ) {
			return new \WP_Error( 'csi_consent', __( 'Statistics consent is required.', 'cro-buddy' ), array( 'status' => 403 ) );
		}
		$key    = 'csi_pending_' . substr( hash_hmac( 'sha256', $context['id'], wp_salt( 'auth' ) ), 0, 32 );
		$events = get_transient( $key );
		delete_transient( $key );
		$response = new \WP_REST_Response( array( 'events' => is_array( $events ) ? array_slice( $events, -10 ) : array() ), 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Sign the minimal anonymous context.
	 *
	 * @since 0.1.0
	 * @param array $context Anonymous session fields.
	 * @return string
	 */
	public static function sign_context( array $context ): string {
		$body = rtrim( strtr( base64_encode( wp_json_encode( $context ) ), '+/', '-_' ), '=' );
		return $body . '.' . hash_hmac( 'sha256', $body, wp_salt( 'auth' ) );
	}

	/**
	 * Verify cookie signature, schema, expiry and test-environment binding.
	 *
	 * @since 0.1.0
	 * @param string|null $token Optional explicit token for tests.
	 * @return array|null
	 */
	public static function context( ?string $token = null ): ?array {
		if ( null === $token ) {
			$token = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : '';
		}
		if ( strlen( $token ) > 1024 || 1 !== substr_count( $token, '.' ) ) {
			return null;
		}
		list( $body, $signature ) = explode( '.', $token, 2 );
		if ( ! hash_equals( hash_hmac( 'sha256', $body, wp_salt( 'auth' ) ), $signature ) ) {
			return null;
		}
		$decoded = base64_decode( strtr( $body, '-_', '+/' ), true );
		$context = false !== $decoded ? json_decode( $decoded, true ) : null;
		if ( ! is_array( $context ) || ! is_string( $context['id'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $context['id'] ) || ! is_int( $context['started'] ?? null ) || ! is_int( $context['expires'] ?? null ) || $context['expires'] < time() || $context['started'] > time() + 60 || $context['started'] < time() - DAY_IN_SECONDS || ! is_bool( $context['test'] ?? null ) ) {
			return null;
		}
		if ( $context['test'] && ! Settings::is_test_environment() ) {
			return null;
		}
		$context['device'] = Store::device( $context['device'] ?? '' );
		$context['source'] = Store::source( $context['source'] ?? '' );
		return $context;
	}

	/**
	 * Set or expire a same-site HttpOnly cookie, never before consent.
	 *
	 * @since 0.1.0
	 * @param string $token Signed context.
	 * @param int    $expires Expiry timestamp.
	 * @return void
	 */
	private static function set_cookie( string $token, int $expires ): void {
		if ( ! headers_sent() ) {
			$path = wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/';
			setcookie( self::COOKIE, $token, array( 'expires' => $expires, 'path' => $path, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
		$_COOKIE[ self::COOKIE ] = $token;
	}

	/**
	 * Turn signed context into a storage event base.
	 *
	 * @since 0.1.0
	 * @param array $context Valid signed/previously captured context.
	 * @return array
	 */
	public static function event_context( array $context ): array {
		$millis = (int) floor( microtime( true ) * 1000 );
		return array( 'session_key' => hash_hmac( 'sha256', $context['id'], wp_salt( 'auth' ) ), 'created_at' => gmdate( 'Y-m-d H:i:s', (int) floor( $millis / 1000 ) ), 'occurred_ms' => $millis, 'device' => $context['device'], 'source' => $context['source'], 'is_test' => $context['test'], 'value' => 0, 'currency' => '' );
	}

	/**
	 * Record successful Classic or Store API cart mutation from WooCommerce.
	 *
	 * @since 0.1.0
	 * @param string $cart_item_key Cart key.
	 * @param int    $product_id Parent product id.
	 * @param int    $quantity Quantity added.
	 * @param int    $variation_id Variation id.
	 * @param array  $variation Variation attributes (never persisted).
	 * @param array  $cart_item_data Cart item data (never persisted).
	 * @return void
	 */
	public static function added_to_cart( $cart_item_key, $product_id, $quantity = 1, $variation_id = 0, $variation = array(), $cart_item_data = array() ): void {
		$context = self::context();
		if ( ! $context || ! self::consent_allowed() ) {
			return;
		}
		$row               = self::event_context( $context );
		$row['event_id']    = 'cart:' . wp_generate_uuid4();
		$row['event']       = 'add_to_cart';
		$row['product_id']  = (int) $product_id;
		Store::insert( $row );
		$settings = Settings::get();
		if ( ! $context['test'] && ! empty( $settings['send_ga4'] ) && empty( self::tracking_conflicts() ) ) {
			$product = wc_get_product( $variation_id ?: $product_id );
			if ( $product ) {
				$key      = 'csi_pending_' . substr( hash_hmac( 'sha256', $context['id'], wp_salt( 'auth' ) ), 0, 32 );
				$pending  = get_transient( $key );
				$pending  = is_array( $pending ) ? $pending : array();
				$price    = (float) $product->get_price();
				$pending[] = array( 'event_id' => $row['event_id'], 'currency' => get_woocommerce_currency(), 'value' => $price * (float) $quantity, 'items' => array( array( 'item_id' => (string) $product_id, 'item_name' => $product->get_name(), 'price' => $price, 'quantity' => (float) $quantity ) ) );
				set_transient( $key, array_slice( $pending, -10 ), 10 * MINUTE_IN_SECONDS );
			}
		}
	}

	/**
	 * Attach consented context using Woo CRUD before Classic/Blocks order persistence.
	 *
	 * @since 0.1.0
	 * @param \WC_Order $order WooCommerce order.
	 * @param mixed     $request Checkout data or Store API request (not persisted).
	 * @return void
	 */
	public static function capture_order_context( $order, $request = null ): void {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$context = self::context();
		if ( ! $context || $order->get_meta( \CROBuddy\Experiments::QA_META, true ) || ! self::consent_allowed() ) {
			$order->delete_meta_data( '_csi_context' );
			return;
		}
		// Only minimal pseudonymous fields, no address, form values or account id.
		$order->update_meta_data( '_csi_context', $context );
	}

	/**
	 * Record a confirmed payment completion.
	 *
	 * @since 0.1.0
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function payment_complete( $order_id ): void {
		self::record_purchase( (int) $order_id, true );
	}

	/**
	 * Record paid-state transitions while excluding unconfirmed offline payments.
	 *
	 * @since 0.1.0
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function paid_status( $order_id ): void {
		self::record_purchase( (int) $order_id, false );
	}

	/**
	 * Persist server truth once per order and product, including delayed payments.
	 *
	 * @since 0.1.0
	 * @param int  $order_id Woo order id.
	 * @param bool $payment_confirmed Payment-complete hook was observed.
	 * @return void
	 */
	public static function record_purchase( int $order_id, bool $payment_confirmed = false ): void {
		if ( empty( Settings::get()['local_tracking'] ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_meta( \CROBuddy\Experiments::QA_META, true ) || ! $order->is_paid() || $order->get_meta( '_csi_purchase_recorded', true ) ) {
			return;
		}
		if ( ! $payment_confirmed && in_array( $order->get_payment_method(), array( 'cod', 'bacs', 'cheque' ), true ) && ! $order->has_status( 'completed' ) ) {
			return;
		}
		$context = $order->get_meta( '_csi_context', true );
		if ( ! is_array( $context ) || ! is_string( $context['id'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $context['id'] ) || ! isset( $context['started'] ) || (int) $context['started'] < time() - max( 7, (int) ( Settings::get()['retention_days'] ?? 30 ) ) * DAY_IN_SECONDS || ( ! empty( $context['test'] ) && ! Settings::is_test_environment() ) ) {
			return;
		}
		$row               = self::event_context( $context );
		$row['event_id']    = 'purchase:' . $order_id;
		$row['event']       = 'purchase';
		$row['product_id']  = 0;
		$row['value']       = $order->get_total();
		$row['currency']    = $order->get_currency();
		if ( ! Store::insert( $row ) && ! Store::has_event( $row['event_id'] ) ) {
			return;
		}
		$products = array();
		foreach ( $order->get_items() as $item ) {
			$id               = $item->get_product_id();
			$products[ $id ]  = ( $products[ $id ] ?? 0.0 ) + (float) $item->get_total();
		}
		foreach ( $products as $id => $total ) {
			$row['event_id']   = 'purchase:' . $order_id . ':product:' . $id;
			$row['product_id'] = $id;
			$row['value']      = $total;
			if ( ! Store::insert( $row ) && ! Store::has_event( $row['event_id'] ) ) {
				return;
			}
		}
		$order->update_meta_data( '_csi_purchase_recorded', gmdate( 'c' ) );
		$order->save_meta_data();
	}

	/**
	 * Detect integrations likely to own Google ecommerce events already.
	 *
	 * @since 0.1.0
	 * @return array Plugin labels.
	 */
	public static function tracking_conflicts(): array {
		$plugins = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		$known   = array( 'google-site-kit/' => 'Site Kit', 'woocommerce-google-analytics-integration/' => 'Google Analytics for WooCommerce', 'woocommerce-google-analytics-pro/' => 'Google Analytics Pro', 'google-analytics-for-wordpress/' => 'MonsterInsights', 'gtm4wp/' => 'GTM4WP', 'duracelltomi-google-tag-manager/' => 'GTM4WP', 'enhanced-e-commerce-for-woocommerce-store/' => 'Conversios', 'pixelyoursite/' => 'PixelYourSite', 'tracksure/' => 'TrackSure', 'woocommerce-google-adwords-conversion-tracking-tag/' => 'Pixel Manager' );
		$found   = array();
		foreach ( $plugins as $plugin ) {
			foreach ( $known as $prefix => $label ) {
				if ( 0 === strpos( $plugin, $prefix ) ) {
					$found[ $label ] = $label;
				}
			}
		}
		return array_values( $found );
	}

	/**
	 * Enqueue only on storefront routes when explicitly enabled.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function enqueue(): void {
		if ( \CROBuddy\Experiments::in_private_qa() ) {
			return;
		}
		$settings = Settings::get();
		if ( empty( $settings['local_tracking'] ) || is_admin() || is_feed() || ( ! empty( $settings['exclude_admins'] ) && current_user_can( 'manage_woocommerce' ) ) ) {
			return;
		}
		$test    = 'test' === ( $settings['consent_mode'] ?? '' ) && Settings::is_test_environment();
		$product = function_exists( 'is_product' ) && is_product() ? wc_get_product( get_queried_object_id() ) : null;
		$page    = $product ? 'product' : ( is_cart() ? 'cart' : ( is_checkout() && ! is_order_received_page() ? 'checkout' : 'other' ) );
		$google  = ! $test && ! empty( $settings['send_ga4'] ) && preg_match( '/^G-[A-Z0-9]{4,20}$/D', $settings['measurement_id'] ?? '' ) && empty( self::tracking_conflicts() );
		$config  = array(
			'root'          => esc_url_raw( rest_url( 'convertsell-insights/v1/' ) ),
			'test'          => $test,
			'page'          => $page,
			'pageId'        => ( is_page() || is_shop() ) && 'publish' === get_post_status( get_queried_object_id() ) && '' === (string) get_post_field( 'post_password', get_queried_object_id() ) ? get_queried_object_id() : 0,
			'product'       => $product ? array( 'item_id' => (string) $product->get_id(), 'item_name' => $product->get_name(), 'price' => (float) $product->get_price() ) : null,
			'cartCount'     => WC()->cart ? WC()->cart->get_cart_contents_count() : 0,
			'cartItems'     => array(),
			'cartValue'     => WC()->cart ? (float) WC()->cart->get_cart_contents_total() : 0,
			'currency'      => get_woocommerce_currency(),
			'google'        => (bool) $google,
			'measurementId' => $google ? $settings['measurement_id'] : '',
			'purchase'      => null,
		);
		if ( WC()->cart ) {
			foreach ( array_slice( WC()->cart->get_cart(), 0, 20 ) as $item ) {
				if ( isset( $item['data'] ) && $item['data'] instanceof \WC_Product ) {
					$config['cartItems'][] = array( 'item_id' => (string) $item['product_id'], 'item_name' => $item['data']->get_name(), 'price' => (float) $item['data']->get_price(), 'quantity' => (float) $item['quantity'] );
				}
			}
		}
		if ( $google && is_order_received_page() ) {
			$key   = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce public order-received bearer key.
			$order = '' !== $key ? wc_get_order( wc_get_order_id_by_order_key( $key ) ) : null;
			$order_context = $order ? $order->get_meta( '_csi_context', true ) : null;
			if ( $order && $order->is_paid() && is_array( $order_context ) && empty( $order_context['test'] ) && ! in_array( $order->get_payment_method(), array( 'cod', 'bacs', 'cheque' ), true ) ) {
				$config['purchase'] = array( 'transaction_id' => (string) $order->get_id(), 'value' => (float) $order->get_total(), 'currency' => $order->get_currency(), 'items' => array() );
				foreach ( $order->get_items() as $item ) {
					$config['purchase']['items'][] = array( 'item_id' => (string) $item->get_product_id(), 'item_name' => $item->get_name(), 'quantity' => $item->get_quantity(), 'price' => (float) $item->get_total() / max( 1, $item->get_quantity() ) );
				}
			}
		}
		wp_enqueue_script( 'convertsell-insights-tracker', CROBUDDY_INSIGHTS_URL . 'assets/tracker.js', array(), CROBUDDY_INSIGHTS_VERSION, true );
		wp_add_inline_script( 'convertsell-insights-tracker', 'window.ConvertSellInsightsTracker = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
	}
}
