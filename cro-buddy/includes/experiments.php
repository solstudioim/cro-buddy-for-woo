<?php
/** Landing-page campaign assignment and WooCommerce conversion reporting. @package CROBuddy */
namespace CROBuddy;

defined( 'ABSPATH' ) || exit;

final class Experiments {
	const OPTION = 'crobuddy_campaigns';
	const COOKIE = 'crobuddy_campaign_visitor';
	const QA_COOKIE = 'crobuddy_qa_visitor';
	const QA_META = '_crobuddy_private_qa';

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'route' ), 0 );
		add_action( 'template_redirect', array( self::class, 'prepare_landing' ), 1 );
		add_filter( 'the_content', array( self::class, 'append_shared_cta' ), 12 );
		add_action( 'admin_post_crobuddy_campaign_save', array( self::class, 'save' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( self::class, 'order_line' ), 25, 3 );
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'mark_qa_order' ), 15 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'mark_qa_order' ), 15 );
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing', 'woocommerce_order_status_completed' ) as $hook ) {
			add_action( $hook, array( self::class, 'record_payment' ), 30 );
		}
		add_action( 'csi_cleanup', array( self::class, 'cleanup' ) );
	}

	public static function campaigns(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/** Campaign-only funnels are saved atomically with the experiment draft. */
	public static function campaign_funnel( string $id ): ?array {
		if ( ! Funnels::valid_id( $id ) ) {
			return null;
		}
		foreach ( self::campaigns() as $campaign ) {
			$funnel = $campaign['inline_funnel'] ?? null;
			if ( $funnel && $id === $funnel['id'] ) {
				$funnel['status'] = 'draft' === $campaign['status'] ? 'draft' : 'published';
				return $funnel;
			}
		}
		return null;
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'crobuddy_campaign_visitors';
	}

	private static function install(): bool {
		if ( '1' === get_option( 'crobuddy_campaign_schema' ) ) {
			return true;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$collation = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			visitor_key char(64) NOT NULL,
			campaign varchar(64) NOT NULL,
			variant char(1) NOT NULL,
			routed_at datetime NOT NULL,
			paid_order bigint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (visitor_key),
			KEY campaign_results (campaign,routed_at,variant),
			KEY retention (routed_at)
		) {$collation};" );
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}
		update_option( 'crobuddy_campaign_schema', '1', false );
		return true;
	}

	public static function reporting_cutoff(): string {
		$days = defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ? (int) Insights\Settings::get()['retention_days'] : 30;
		return gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
	}

	public static function cleanup(): void {
		if ( '1' === get_option( 'crobuddy_campaign_schema' ) ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE routed_at < %s LIMIT 5000', self::table(), self::reporting_cutoff() ) );
		}
	}

	public static function variant( string $visitor, string $slug, int $split ): string {
		$digest = hash_hmac( 'sha256', $slug . ':' . $visitor, wp_salt( 'auth' ) );
		return hexdec( substr( $digest, 0, 7 ) ) % 100 < $split ? 'a' : 'b';
	}

	private static function can_measure(): bool {
		return defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) && ! current_user_can( 'manage_woocommerce' ) && Insights\Tracker::consent_allowed();
	}

	private static function visitor( bool $create = false, bool $qa = false ): string {
		$name = $qa ? self::QA_COOKIE : self::COOKIE;
		$stored = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : '';
		$parts = explode( '.', $stored );
		if ( 2 === count( $parts ) && preg_match( '/^[0-9a-f]{32}$/D', $parts[0] ) &&
			hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) . ( $qa ? self::QA_COOKIE : '' ) ), $parts[1] ) ) {
			return $parts[0];
		}
		if ( ! $create || headers_sent() ) {
			return '';
		}
		$id = bin2hex( random_bytes( 16 ) );
		$cookie = $id . '.' . hash_hmac( 'sha256', $id, wp_salt( 'auth' ) . ( $qa ? self::QA_COOKIE : '' ) );
		$expires = $qa ? 0 : time() + min( 30, max( 1, (int) Insights\Settings::get()['retention_days'] ) ) * DAY_IN_SECONDS;
		return setcookie( $name, $cookie, array(
			'expires' => $expires, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(),
			'httponly' => true, 'samesite' => 'Lax',
		) ) ? $id : '';
	}

	public static function in_private_qa(): bool {
		return '' !== self::visitor( false, true );
	}

	public static function campaign_url( string $slug, string $qa_key = '' ): string {
		$url = add_query_arg( 'crobuddy_campaign', $slug, home_url( '/' ) );
		return $qa_key ? add_query_arg( 'crobuddy_qa', $qa_key, $url ) : $url;
	}

	private static function landing_url( int $id ): string {
		$page = get_post( $id );
		if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || $page->post_password ) {
			return '';
		}
		foreach ( array( 'cart', 'checkout', 'myaccount', 'shop' ) as $reserved ) {
			if ( $id === (int) wc_get_page_id( $reserved ) ) {
				return '';
			}
		}
		$url = get_permalink( $page );
		return is_string( $url ) && Funnels::origin( $url ) === Funnels::origin( home_url( '/' ) ) ? $url : '';
	}

	private static function current_variant( array $variant, bool $shared = false, ?array $inline = null ): bool {
		$funnel = $inline ?? Funnels::definition( $variant['id'] );
		if ( ! $funnel || 'published' !== $funnel['status'] || (int) $funnel['revision'] !== $variant['revision'] ||
			! self::landing_url( $variant['page'] ) || ( ! $shared && $variant['page'] !== (int) $funnel['landing_id'] ) ) {
			return false;
		}
		if ( $shared ) {
			return self::landing_url( (int) $funnel['landing_id'] ) && ! is_wp_error( Funnels::product( (int) $funnel['product_id'], (int) $funnel['quantity'], true ) );
		}
		return self::contains_shortcode( get_post( $variant['page'] )->post_content, $variant['id'] );
	}

	private static function contains_shortcode( string $content, string $id ): bool {
		return (bool) preg_match(
			'/(?<!\[)\[(?:crobuddy_funnel|convertsell_funnel)\s[^\]]*\bid\s*=\s*["\']' . preg_quote( $id, '/' ) . '["\']/i',
			$content
		);
	}

	/** List landing pages that already render a published funnel. */
	public static function landing_pages(): array {
		$pages = array();
		foreach ( Funnels::definitions() as $funnel ) {
			$page = (int) $funnel['landing_id'];
			$target = array( 'id' => $funnel['id'], 'page' => $page, 'revision' => (int) $funnel['revision'] );
			if ( self::current_variant( $target ) ) {
				$pages[ $page ] = $funnel['id'];
			}
		}
		return $pages;
	}

	private static function ready( array $campaign ): bool {
		$shared = ! empty( $campaign['shared_funnel'] );
		$inline = $campaign['inline_funnel'] ?? null;
		return self::current_variant( $campaign['a'], $shared, $inline ) && self::current_variant( $campaign['b'], $shared, $inline );
	}

	/** Allow public campaign rendering only on the exact pages saved in the experiment. */
	private static function shared_landing( string $slug, int $page ): ?array {
		$campaign = self::campaigns()[ $slug ] ?? null;
		if ( empty( $campaign['shared_funnel'] ) || 'draft' === $campaign['status'] || ! self::ready( $campaign ) ||
			! in_array( $page, array( $campaign['a']['page'], $campaign['b']['page'] ), true ) ) {
			return null;
		}
		if ( ! empty( $campaign['qa_key'] ) && ( 'running' !== $campaign['status'] || ! self::in_private_qa() ||
			! WC()->session || $slug !== WC()->session->get( 'crobuddy_campaign_route' ) ) ) {
			return null;
		}
		return $campaign;
	}

	public static function shared_landing_funnel(): string {
		// Read-only marker. The campaign record and queried page determine the funnel.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug = isset( $_GET['crobuddy_landing'] ) && is_string( $_GET['crobuddy_landing'] ) ? sanitize_key( wp_unslash( $_GET['crobuddy_landing'] ) ) : '';
		$campaign = $slug && is_page() ? self::shared_landing( $slug, get_queried_object_id() ) : null;
		return $campaign['a']['id'] ?? '';
	}

	public static function prepare_landing(): void {
		if ( self::in_private_qa() || self::shared_landing_funnel() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
	}

	public static function append_shared_cta( string $content ): string {
		$id = self::shared_landing_funnel();
		if ( ! $id || get_the_ID() !== get_queried_object_id() || false !== strpos( $content, 'data-funnel="' . $id . '"' ) ) {
			return $content;
		}
		return $content . Funnels::shortcode( array( 'id' => $id ) );
	}

	public static function valid_landing_referrer( string $referrer, string $funnel_id ): bool {
		if ( Funnels::origin( $referrer ) !== Funnels::origin( home_url( '/' ) ) ) {
			return false;
		}
		$query = array();
		parse_str( (string) wp_parse_url( $referrer, PHP_URL_QUERY ), $query );
		$slug = isset( $query['crobuddy_landing'] ) && is_string( $query['crobuddy_landing'] ) ? sanitize_key( $query['crobuddy_landing'] ) : '';
		if ( ! $slug ) {
			return false;
		}
		$page = url_to_postid( remove_query_arg( 'crobuddy_landing', $referrer ) );
		$campaign = $page ? self::shared_landing( $slug, $page ) : null;
		return $campaign && $campaign['a']['id'] === $funnel_id;
	}

	private static function visitor_key( string $slug, string $visitor ): string {
		return hash_hmac( 'sha256', $slug . ':' . $visitor, wp_salt( 'secure_auth' ) );
	}

	public static function route(): void {
		// The URL selects the campaign. The server chooses the variant.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug = isset( $_GET['crobuddy_campaign'] ) && is_string( $_GET['crobuddy_campaign'] ) ? sanitize_key( wp_unslash( $_GET['crobuddy_campaign'] ) ) : '';
		$campaign = $slug ? ( self::campaigns()[ $slug ] ?? null ) : null;
		if ( ! $campaign ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		$qa = ! empty( $campaign['qa_key'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A secret capability link is required for QA enrollment.
		$qa_key = isset( $_GET['crobuddy_qa'] ) && is_string( $_GET['crobuddy_qa'] ) ? wp_unslash( $_GET['crobuddy_qa'] ) : '';
		if ( $qa && ( 'running' !== $campaign['status'] || ! hash_equals( $campaign['qa_key'], $qa_key ) ) ) {
			wp_die( esc_html__( 'This campaign link is unavailable.', 'cro-buddy' ), '', array( 'response' => 404 ) );
		}
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$purpose = $_SERVER['HTTP_SEC_PURPOSE'] ?? $_SERVER['HTTP_PURPOSE'] ?? '';
		$interactive = 'GET' === $method && false === stripos( $purpose, 'prefetch' ) && false === stripos( $purpose, 'prerender' );
		$variant = 'a';
		if ( $interactive && WC()->session ) {
			WC()->session->__unset( 'crobuddy_campaign_route' );
		}
		$measure = $interactive && ( $qa || self::can_measure() );
		if ( $interactive && ! $qa && ! self::in_private_qa() && ! $measure && isset( $_COOKIE[ self::COOKIE ] ) && ! headers_sent() ) {
			setcookie( self::COOKIE, '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => COOKIEPATH ?: '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
		if ( $measure && 'running' === $campaign['status'] && ( $qa || (bool) ( $campaign['test'] ?? false ) === self::test_mode() ) && self::ready( $campaign ) ) {
			$visitor = self::visitor( true, $qa );
			if ( $visitor ) {
				$variant = self::variant( $visitor, $slug, $campaign['split'] );
				global $wpdb;
				$saved = $wpdb->query( $wpdb->prepare(
					'INSERT IGNORE INTO %i (visitor_key,campaign,variant,routed_at) VALUES (%s,%s,%s,%s)',
					self::table(), self::visitor_key( $slug, $visitor ), $slug, $variant, gmdate( 'Y-m-d H:i:s' )
				) );
				if ( false === $saved ) {
					$variant = 'a';
				} else {
					Funnels::cart();
					WC()->session->set( 'crobuddy_campaign_route', $slug );
					WC()->session->set_customer_session_cookie( true );
					WC()->session->save_data();
				}
			}
		}
		$url = self::landing_url( $campaign[ $variant ]['page'] ) ?: home_url( '/' );
		$parameters = ! empty( $campaign['shared_funnel'] ) ? array( 'crobuddy_landing' => $slug ) : array();
		foreach ( $qa ? array() : array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id', 'gclid', 'fbclid', 'msclkid', 'ttclid' ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				$parameters[ $key ] = substr( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ), 0, 250 );
			}
		}
		wp_safe_redirect( add_query_arg( $parameters, $url ), 302 );
		exit;
	}

	/** Attach only an assigned, consented visitor routed to this exact funnel revision. */
	public static function cart_assignment( array $run ): array {
		$slug = WC()->session ? WC()->session->get( 'crobuddy_campaign_route' ) : '';
		$campaign = is_string( $slug ) && '' !== $slug ? ( self::campaigns()[ $slug ] ?? null ) : null;
		$qa = ! empty( $campaign['qa_key'] );
		if ( ! $campaign || ! self::ready( $campaign ) || ( $qa && 'running' !== $campaign['status'] ) ||
			( ! $qa && ( ! self::can_measure() || (bool) ( $campaign['test'] ?? false ) !== self::test_mode() ) ) ||
			! ( $visitor = self::visitor( false, $qa ) ) ) {
			return array();
		}
		$variant = self::variant( $visitor, $slug, $campaign['split'] );
		$target = $campaign[ $variant ];
		if ( $target['id'] !== $run['funnel_id'] || $target['revision'] !== (int) $run['revision'] ) {
			return array();
		}
		global $wpdb;
		$key = self::visitor_key( $slug, $visitor );
		$found = $wpdb->get_var( $wpdb->prepare(
			'SELECT visitor_key FROM %i WHERE visitor_key=%s AND variant=%s AND routed_at >= %s',
			self::table(), $key, $variant, self::reporting_cutoff()
		) );
		if ( $key !== $found ) {
			return array();
		}
		$assignment = array( '_crobuddy_campaign_visitor' => $key );
		if ( $qa ) {
			$assignment[ self::QA_META ] = true;
		}
		if ( 'b' === $variant && 'offers' === ( $campaign['mode'] ?? '' ) ) {
			$assignment['_crobuddy_campaign_offers'] = $campaign['offers_b'];
		}
		return $assignment;
	}

	/** The validated branch snapshot travels with the exact funnel run. */
	public static function offer_variant( array $run ): array {
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( $run['run_key'] === ( $line['_crobuddy_funnel_run'] ?? '' ) ) {
				return (array) ( $line['_crobuddy_campaign_offers'] ?? array() );
			}
		}
		return array();
	}

	public static function order_line( \WC_Order_Item_Product $item, string $cart_key, array $values ): void {
		if ( ! empty( $values['_crobuddy_campaign_visitor'] ) && ( ! empty( $values[ self::QA_META ] ) || self::can_measure() ) ) {
			$item->update_meta_data( '_crobuddy_campaign_visitor', $values['_crobuddy_campaign_visitor'] );
			if ( ! empty( $values[ self::QA_META ] ) ) {
				$item->update_meta_data( self::QA_META, 'yes' );
			}
		}
	}

	public static function mark_qa_order( \WC_Order $order ): void {
		if ( self::in_private_qa() ) {
			$order->update_meta_data( self::QA_META, 'yes' );
		}
		foreach ( $order->get_items() as $item ) {
			if ( $item->get_meta( self::QA_META, true ) ) {
				$order->update_meta_data( self::QA_META, 'yes' );
				break;
			}
		}
	}

	public static function record_payment( int $order_id ): void {
		if ( '1' !== get_option( 'crobuddy_campaign_schema' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_date_paid() ) {
			return;
		}
		$qa = (bool) $order->get_meta( self::QA_META, true );
		foreach ( $order->get_items() as $item ) {
			if ( $qa !== (bool) $item->get_meta( self::QA_META, true ) ) {
				continue;
			}
			$key = $item->get_meta( '_crobuddy_campaign_visitor' );
			if ( is_string( $key ) && preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
				global $wpdb;
				$wpdb->query( $wpdb->prepare(
					'UPDATE %i SET paid_order=%d WHERE visitor_key=%s AND paid_order=0 AND routed_at >= %s',
					self::table(), $order_id, $key, self::reporting_cutoff()
				) );
				return;
			}
		}
	}

	private static function test_mode(): bool {
		return defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) && 'test' === Insights\Settings::get()['consent_mode'] && Insights\Settings::is_test_environment();
	}

	/** Read every attributed order in bounded batches through WooCommerce's active order store. */
	private static function paid_totals( string $slug, string $cutoff ): array {
		global $wpdb;
		$revenue = array( 'a' => array(), 'b' => array() );
		$counts = $links = $revenue;
		$cursor = '';
		$can_edit_orders = current_user_can( 'edit_shop_orders' );

		do {
			$batch = $wpdb->get_results( $wpdb->prepare(
				'SELECT visitor_key, variant, paid_order FROM %i
				WHERE campaign=%s AND routed_at >= %s AND paid_order > 0 AND visitor_key > %s
				ORDER BY visitor_key LIMIT 200',
				self::table(), $slug, $cutoff, $cursor
			), ARRAY_A );
			if ( ! $batch ) {
				break;
			}
			$ids = array_unique( array_map( 'intval', array_column( $batch, 'paid_order' ) ) );
			$orders = array();
			// WooCommerce passes post__in to WP_Query and maps it to order IDs in HPOS.
			foreach ( wc_get_orders( array( 'post__in' => $ids, 'limit' => count( $ids ) ) ) as $order ) {
				$orders[ $order->get_id() ] = $order;
			}
			foreach ( $batch as $row ) {
				$variant = $row['variant'];
				$order = $orders[ $row['paid_order'] ] ?? null;
				if ( ! $order || ! isset( $revenue[ $variant ] ) ) {
					continue;
				}
				$currency = $order->get_currency();
				$amount = (float) $order->get_total() - (float) $order->get_total_refunded();
				$revenue[ $variant ][ $currency ] = ( $revenue[ $variant ][ $currency ] ?? 0 ) + $amount;
				$counts[ $variant ][ $currency ] = ( $counts[ $variant ][ $currency ] ?? 0 ) + 1;
				if ( $can_edit_orders && count( $links[ $variant ] ) < 20 ) {
					$links[ $variant ][ $order->get_id() ] = $order;
				}
			}
			$cursor = end( $batch )['visitor_key'];
		} while ( count( $batch ) === 200 );

		return array( $revenue, $counts, $links );
	}

	public static function render_results( string $slug, array $campaign ): void {
		global $wpdb;
		if ( '1' !== get_option( 'crobuddy_campaign_schema' ) ) {
			return;
		}
		$rows = array(
			'a' => array( 'visitors' => 0, 'paid' => 0 ),
			'b' => array( 'visitors' => 0, 'paid' => 0 ),
		);
		$cutoff = self::reporting_cutoff();
		$counts = $wpdb->get_results( $wpdb->prepare(
			'SELECT variant,COUNT(*) AS visitors,SUM(paid_order > 0) AS paid FROM %i WHERE campaign=%s AND routed_at >= %s GROUP BY variant',
			self::table(), $slug, $cutoff
		), ARRAY_A );
		foreach ( $counts as $row ) {
			$rows[ $row['variant'] ] = array( 'visitors' => (int) $row['visitors'], 'paid' => (int) $row['paid'] );
		}
		list( $revenue, $orders_by_currency, $attributed_orders ) = self::paid_totals( $slug, $cutoff );
		$visitors = array_sum( array_column( $rows, 'visitors' ) );
		$expected_a = $visitors * $campaign['split'] / 100;
		$expected_b = $visitors - $expected_a;
		$mismatch = min( $expected_a, $expected_b ) >= 5 &&
			( ( $rows['a']['visitors'] - $expected_a ) ** 2 / $expected_a + ( $rows['b']['visitors'] - $expected_b ) ** 2 / $expected_b ) > 10.83;
		?>
		<h3><?php echo esc_html( ! empty( $campaign['test'] ) ? __( 'Test traffic results', 'cro-buddy' ) : __( 'Campaign results', 'cro-buddy' ) ); ?></h3>
		<?php if ( ! self::ready( $campaign ) ) : ?><p><?php esc_html_e( 'A funnel or shortcode changed. The campaign now sends visitors to the control page. Create a new test for the new funnel revisions.', 'cro-buddy' ); ?></p><?php endif; ?>
		<p><?php
			echo esc_html( ! empty( $campaign['whole'] ) || 'offers' === ( $campaign['mode'] ?? '' )
				? __( 'Primary metric: net first-order revenue per visitor.', 'cro-buddy' )
				: __( 'Primary metric: paid conversion.', 'cro-buddy' ) );
		?></p>
		<p><?php esc_html_e( 'Routed visitors counts eligible shoppers sent to a variant within your retention window. A redirect does not confirm that the page loaded. Each visitor can contribute one paid order. Use these figures to compare the variants.', 'cro-buddy' ); ?></p>
		<?php if ( $mismatch ) : ?><p class="notice notice-warning inline"><?php esc_html_e( 'The observed traffic split differs from the configured split. Check delivery and measurement before interpreting results.', 'cro-buddy' ); ?></p><?php endif; ?>
		<div class="crobuddy-campaign-results">
			<table class="widefat striped">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'Variant', 'cro-buddy' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Split', 'cro-buddy' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Routed visitors', 'cro-buddy' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Paid visitors', 'cro-buddy' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Paid conversion', 'cro-buddy' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Net first-order revenue per visitor', 'cro-buddy' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Net average first order', 'cro-buddy' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $variant => $counts ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( strtoupper( $variant ) ); ?></th>
						<td><?php echo esc_html( number_format_i18n( 'a' === $variant ? $campaign['split'] : 100 - $campaign['split'] ) . '%' ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $counts['visitors'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $counts['paid'] ) ); ?><?php crobuddy_render_report_order_links( $attributed_orders[ $variant ] ); ?></td>
						<td><?php echo esc_html( $counts['visitors'] ? number_format_i18n( 100 * $counts['paid'] / $counts['visitors'], 1 ) . '%' : '—' ); ?></td>
							<td>
							<?php if ( ! $revenue[ $variant ] ) : ?>—<?php endif; ?>
							<?php foreach ( $revenue[ $variant ] as $currency => $amount ) : ?>
								<div><?php echo esc_html( $currency ); ?> <?php echo wp_kses_post( wc_price( $amount / max( 1, $counts['visitors'] ), array( 'currency' => $currency ) ) ); ?></div>
							<?php endforeach; ?>
						</td><td>
							<?php if ( ! $revenue[ $variant ] ) : ?>—<?php endif; ?>
							<?php foreach ( $revenue[ $variant ] as $currency => $amount ) : ?>
								<div><?php echo esc_html( $currency ); ?> <?php echo wp_kses_post( wc_price( $amount / $orders_by_currency[ $variant ][ $currency ], array( 'currency' => $currency ) ) ); ?></div>
							<?php endforeach; ?>
							</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $attributed_orders['a'] || $attributed_orders['b'] ) : ?>
			<p class="description"><?php esc_html_e( 'Up to 20 order links are shown per variant. Revenue includes all attributed first orders available in WooCommerce, after refunds.', 'cro-buddy' ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function create( array $fields ) {
		$read = static function ( string $key ) use ( $fields ): string {
			return isset( $fields[ $key ] ) && is_string( $fields[ $key ] ) ? sanitize_text_field( $fields[ $key ] ) : '';
		};
		$name = $read( 'name' );
		$slug = sanitize_title( $read( 'slug' ) ?: $name );
		$split = $read( 'split' );
		if ( ! $name || strlen( $name ) > 120 || ! preg_match( '/^[a-z0-9-]{1,64}$/D', $slug ) ||
			! ctype_digit( $split ) || (int) $split < 1 || (int) $split > 99 ) {
			return new \WP_Error( 'fields', __( 'Enter a campaign name, a valid slug, and a traffic split from 1 to 99.', 'cro-buddy' ) );
		}
		$mode = $read( 'mode' ) ?: ( '1' === $read( 'whole' ) ? 'whole' : 'landing' );
		if ( ! in_array( $mode, array( 'landing', 'whole', 'offers' ), true ) ) {
			return new \WP_Error( 'mode', __( 'Choose a test type.', 'cro-buddy' ) );
		}
		$shared_id = 'landing' === $mode ? $read( 'shared_funnel' ) : '';
		if ( 'new' === $shared_id ) {
			$product_id = $read( 'shared_product' );
			$quantity = $read( 'shared_quantity' );
			$page_a = $read( 'page_a' );
			$page_b = $read( 'page_b' );
			if ( ! ctype_digit( $page_a ) || ! ctype_digit( $page_b ) || (int) $page_a === (int) $page_b ||
				! self::landing_url( (int) $page_a ) || ! self::landing_url( (int) $page_b ) ||
				! ctype_digit( $product_id ) || ! (int) $product_id || ! ctype_digit( $quantity ) ||
				(int) $quantity < 1 || (int) $quantity > 10 ) {
				return new \WP_Error( 'shared', __( 'Select two different public pages, a product, and a quantity from 1 to 10.', 'cro-buddy' ) );
			}
			$product = Funnels::product( (int) $product_id, (int) $quantity, true );
			if ( is_wp_error( $product ) ) {
				return $product;
			}
			$old = self::campaigns()[ $slug ]['inline_funnel'] ?? array();
			$id = $old['id'] ?? wp_generate_uuid4();
			$funnel = array(
				'id' => $id, 'revision' => (int) ( $old['revision'] ?? 0 ) + 1, 'status' => 'published',
				'landing_id' => (int) $page_a, 'product_id' => $product->get_id(), 'quantity' => (int) $quantity,
				'campaign_only' => true,
			);
			$target = array( 'id' => $id, 'revision' => $funnel['revision'], 'page' => (int) $page_a );
			return array( $slug, array(
				'a' => $target, 'b' => array_replace( $target, array( 'page' => (int) $page_b ) ),
				'name' => $name, 'split' => (int) $split, 'status' => 'draft', 'mode' => 'landing',
				'shared_funnel' => true, 'whole' => false, 'inline_funnel' => $funnel,
			) );
		}
		$pages = 'landing' === $mode ? self::landing_pages() : array();
		$variants = array();
		foreach ( array( 'a', 'b' ) as $side ) {
			$selection = $read( ( 'landing' === $mode ? 'page_' : '' ) . ( 'offers' === $mode ? 'a' : $side ) );
			$id = $shared_id ?: ( 'landing' === $mode ? ( $pages[ $selection ] ?? '' ) : $selection );
			// Older draft forms submitted funnel IDs directly.
			if ( 'landing' === $mode && ! $shared_id && '' === $selection ) {
				$id = $read( $side );
			}
			$funnel = Funnels::definition( $id );
			if ( ! $funnel && 'landing' === $mode ) {
				return new \WP_Error( 'pages', __( 'Select a shared funnel if either page has no published funnel shortcode.', 'cro-buddy' ) );
			}
			if ( ! $funnel ) {
				return new \WP_Error( 'funnels', __( 'Choose two published funnels.', 'cro-buddy' ) );
			}
			$variants[ $side ] = array( 'id' => $funnel['id'], 'revision' => (int) $funnel['revision'], 'page' => $shared_id ? (int) $selection : (int) $funnel['landing_id'] );
		}
		if ( $shared_id && ( ! ctype_digit( $read( 'page_a' ) ) || ! ctype_digit( $read( 'page_b' ) ) ) ) {
			return new \WP_Error( 'pages', __( 'Select two different published WordPress pages.', 'cro-buddy' ) );
		}
		$a = Funnels::definition( $variants['a']['id'] );
		$b = Funnels::definition( $variants['b']['id'] );
		$campaign = $variants + array( 'name' => $name, 'split' => (int) $split, 'status' => 'draft', 'mode' => $mode, 'shared_funnel' => (bool) $shared_id, 'whole' => 'whole' === $mode );
		if ( ( 'offers' !== $mode && $variants['a']['page'] === $variants['b']['page'] ) || (int) $a['product_id'] !== (int) $b['product_id'] ||
			(int) $a['quantity'] !== (int) $b['quantity'] || ! self::ready( $campaign ) ) {
			return new \WP_Error( 'funnels', __( 'Use two different public pages and a valid published funnel. For existing funnel pairs, the product and quantity must match.', 'cro-buddy' ) );
		}
		foreach ( array( 'upsell_product_id', 'upsell_discount', 'downsell_product_id', 'downsell_discount' ) as $key ) {
			if ( 'landing' === $mode && (int) ( $a[ $key ] ?? 0 ) !== (int) ( $b[ $key ] ?? 0 ) ) {
				return new \WP_Error( 'offer', __( 'Keep offers and discounts the same for a landing-page test, or select Whole funnel test.', 'cro-buddy' ) );
			}
		}
		if ( 'offers' === $mode ) {
			$offers = array();
			foreach ( array( 'upsell', 'downsell' ) as $branch ) {
				$id = $read( $branch . '_product_id' );
				$discount = $read( $branch . '_discount' );
				if ( ( '' !== $id && ! preg_match( '/^\d{1,10}$/D', $id ) ) ||
					( '' !== $discount && ( ! ctype_digit( $discount ) || (int) $discount > 100 ) ) ||
					( (int) $id && ( (int) $id === (int) $a['product_id'] || is_wp_error( Funnels::product( (int) $id, 1 ) ) ) ) ) {
					return new \WP_Error( 'offer', __( 'Choose eligible offer products and percentages between 0 and 100.', 'cro-buddy' ) );
				}
				$offers[ $branch . '_product_id' ] = (int) $id;
				$offers[ $branch . '_discount' ] = (int) $id ? (int) $discount : 0;
			}
			if ( $offers['downsell_product_id'] && ( ! $offers['upsell_product_id'] || $offers['upsell_product_id'] === $offers['downsell_product_id'] ) ) {
				return new \WP_Error( 'offer', __( 'Choose a different upsell product before adding a downsell.', 'cro-buddy' ) );
			}
			if ( ! array_filter( $offers, static function ( int $value, string $key ) use ( $a ): bool { return $value !== (int) ( $a[ $key ] ?? 0 ); }, ARRAY_FILTER_USE_BOTH ) ) {
				return new \WP_Error( 'offer', __( 'Change at least one offer or discount in variant B.', 'cro-buddy' ) );
			}
			$campaign['offers_a'] = array_intersect_key( $a, $offers );
			$campaign['offers_b'] = $offers;
		}
		return array( $slug, $campaign );
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Store management access is required.', 'cro-buddy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'crobuddy_campaign_save' );
		add_option( self::OPTION, array(), '', false );
		$stored = self::campaigns();
		$next = $stored;
		$action = isset( $_POST['campaign_action'] ) && is_string( $_POST['campaign_action'] ) ? sanitize_key( wp_unslash( $_POST['campaign_action'] ) ) : '';
		if ( in_array( $action, array( 'create', 'edit' ), true ) ) {
			$result = self::create( wp_unslash( $_POST ) );
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400, 'back_link' => true ) );
			}
			list( $slug, $campaign ) = $result;
			if ( 'edit' === $action ) {
				if ( 'draft' !== ( $stored[ $slug ]['status'] ?? '' ) ) {
					wp_die( esc_html__( 'Only drafts can be edited. A launched test keeps its configuration.', 'cro-buddy' ), '', array( 'response' => 409, 'back_link' => true ) );
				}
			} elseif ( isset( $stored[ $slug ] ) || count( $stored ) >= 20 ) {
				wp_die( esc_html__( 'Use a unique campaign slug. This build supports up to 20 campaigns.', 'cro-buddy' ), '', array( 'response' => 400, 'back_link' => true ) );
			}
			$next[ $slug ] = $campaign;
		} else {
			$slug = isset( $_POST['slug'] ) && is_string( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
			$campaign = $stored[ $slug ] ?? null;
			if ( ! $campaign || ! in_array( $action, array( 'launch', 'launch-qa', 'pause' ), true ) ) {
				wp_die( esc_html__( 'Choose a valid campaign action.', 'cro-buddy' ), '', array( 'response' => 400, 'back_link' => true ) );
			}
			if ( 'pause' !== $action ) {
				$qa = 'launch-qa' === $action;
				if ( ( 'draft' !== $campaign['status'] && $qa !== ! empty( $campaign['qa_key'] ) ) ||
					'running' === $campaign['status'] || ! self::ready( $campaign ) || ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ||
					( ! $qa && ( empty( Insights\Settings::get()['local_tracking'] ) ||
						( ! self::test_mode() && ! function_exists( 'wp_has_consent' ) ) ||
						( isset( $campaign['test'] ) && $campaign['test'] !== self::test_mode() ) ) ) || ! self::install() ) {
					wp_die( esc_html( $qa ? __( 'Private QA requires valid published funnel revisions and available measurement storage.', 'cro-buddy' ) : __( 'Enable local tracking and statistics consent, then check that both published funnel revisions and shortcodes still match.', 'cro-buddy' ) ), '', array( 'response' => 400, 'back_link' => true ) );
				}
				foreach ( $stored as $other_slug => $other ) {
					$ids = array( $other['a']['id'], $other['b']['id'] );
					if ( $other_slug !== $slug && 'running' === $other['status'] && array_intersect( $ids, array( $campaign['a']['id'], $campaign['b']['id'] ) ) ) {
						wp_die( esc_html__( 'A selected funnel already belongs to a running test.', 'cro-buddy' ), '', array( 'response' => 400, 'back_link' => true ) );
					}
				}
				Funnels::install();
				if ( Funnels::SCHEMA !== get_option( 'crobuddy_funnel_schema' ) ) {
					wp_die( esc_html__( 'Checkout funnel storage is unavailable.', 'cro-buddy' ), '', array( 'response' => 500, 'back_link' => true ) );
				}
				$next[ $slug ]['status'] = 'running';
				$next[ $slug ]['test'] = $qa || self::test_mode();
				if ( $qa ) {
					$next[ $slug ]['qa_key'] = $campaign['qa_key'] ?? bin2hex( random_bytes( 24 ) );
				}
			} elseif ( 'running' === $campaign['status'] ) {
				$next[ $slug ]['status'] = 'paused';
			}
		}
		global $wpdb;
		if ( 1 !== $wpdb->query( $wpdb->prepare(
			'UPDATE %i SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s',
			$wpdb->options, maybe_serialize( $next ), self::OPTION, maybe_serialize( $stored )
		) ) ) {
			wp_die( esc_html__( 'Campaign settings changed. Reload and try again.', 'cro-buddy' ), '', array( 'response' => 409, 'back_link' => true ) );
		}
		wp_cache_delete( self::OPTION, 'options' );
		wp_safe_redirect( crobuddy_section_url( 'experiments' ), 303 );
		exit;
	}
}
Experiments::register();
