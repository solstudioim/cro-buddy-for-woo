<?php
/**
 * Merchant reports, setup and suite navigation.
 *
 * @package CROBuddy\Insights
 * @since 0.1.0
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered WooCommerce admin workspace.
 *
 * @since 0.1.0
 */
final class Admin {

	/** Register admin hooks. @since 0.1.0 @return void */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_csi_save_settings', array( self::class, 'save_settings' ) );
		add_action( 'admin_post_csi_save_google_client', array( self::class, 'save_google_client' ) );
		add_action( 'admin_post_csi_disconnect_google', array( self::class, 'disconnect_google' ) );
		add_action( 'admin_post_csi_export_csv', array( self::class, 'export_csv' ) );
		add_action( 'wp_ajax_csi_report', array( self::class, 'ajax_report' ) );
		add_action( 'wp_ajax_csi_scope_search', array( self::class, 'search_scope' ) );
	}

	/** Load scoped assets only in this workspace. @since 0.1.0 @param string $hook Current screen. @return void */
	public static function assets( string $hook ): void {
		if ( 'toplevel_page_cro-buddy' !== $hook || ! crobuddy_insights_tab() ) {
			return;
		}
		wp_enqueue_style( 'convertsell-insights-admin', CROBUDDY_INSIGHTS_URL . 'assets/admin.css', array(), CROBUDDY_INSIGHTS_VERSION );
		wp_enqueue_script( 'convertsell-insights-scope-search', CROBUDDY_INSIGHTS_URL . 'assets/scope-search.js', array(), CROBUDDY_INSIGHTS_VERSION, true );
		wp_enqueue_script( 'convertsell-insights-admin', CROBUDDY_INSIGHTS_URL . 'assets/admin.js', array( 'convertsell-insights-scope-search' ), CROBUDDY_INSIGHTS_VERSION, true );
		if ( 'overview' === crobuddy_insights_tab() ) { wp_enqueue_script( 'csi-reports', CROBUDDY_INSIGHTS_URL . 'assets/reports.js', array(), CROBUDDY_INSIGHTS_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) ); }
		wp_localize_script( 'convertsell-insights-admin', 'csiAdminSearch', array( 'minimum' => __( 'Type at least two characters to search page and product titles.', 'cro-buddy' ), 'loading' => __( 'Searching…', 'cro-buddy' ), 'empty' => __( 'No matching pages or products.', 'cro-buddy' ), 'results' => __( 'Showing up to 20 matches. Choose a result, then apply filters.', 'cro-buddy' ), 'error' => __( 'Search unavailable. Your current selection is retained.', 'cro-buddy' ), 'selected' => __( 'Selection updated. Apply filters to load the report.', 'cro-buddy' ) ) );
	}

	/** Get a bounded query value. @since 0.1.0 @param string $key Query key. @param string $default Fallback. @return string */
	private static function query( string $key, string $default = '' ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report controls; writes use admin-post nonces.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
	}

	/** Build a workspace URL. @since 0.1.0 @param array $args Query controls. @return string */
	private static function url( array $args = array() ): string {
		return crobuddy_insights_url( $args );
	}

	/** Normalize report controls. @since 0.1.0 @return array */
	private static function filters(): array {
		$device = self::query( 'device', 'all' );
		return array(
			'focus'  => Scope::parse( array( 'focus' => self::query( 'focus', 'all' ) ) )['focus'],
			'days'   => max( 1, min( 90, absint( self::query( 'days', '30' ) ) ) ),
			'device' => in_array( $device, array( 'all', 'desktop', 'mobile', 'tablet' ), true ) ? $device : 'all',
			'source' => substr( self::query( 'traffic_source', 'all' ), 0, 64 ) ?: 'all',
			'test'   => '1' === self::query( 'test' ),
		);
	}

	/** Require a capability and nonce for a write/export. @since 0.1.0 @param string $cap Required capability. @param string $nonce Nonce action. @return void */
	private static function guard( string $cap, string $nonce, bool $post = false ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'cro-buddy' ), '', array( 'response' => 403 ) );
		}
		if ( $post && 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Use the settings form to make this change.', 'cro-buddy' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( $nonce );
	}

	/** Redirect to setup with a fixed notice code. @since 0.1.0 @param string $notice Notice code. @return void */
	private static function redirect( string $notice ): void {
		wp_safe_redirect( self::url( array( 'tab' => 'settings', 'csi_notice' => $notice ) ) );
		exit;
	}

	/** Save non-secret configuration. @since 0.1.0 @return void */
	public static function save_settings(): void {
		self::guard( 'manage_options', 'csi_save_settings', true );
		$input = isset( $_POST['csi'] ) && is_array( $_POST['csi'] ) ? wp_unslash( $_POST['csi'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Settings performs field-specific validation.
		if ( ! is_array( $input ) ) {
			self::redirect( 'invalid' );
		}
		foreach ( array( 'local_tracking', 'send_ga4', 'exclude_admins' ) as $key ) {
			$input[ $key ] = ! empty( $input[ $key ] );
		}
		Settings::save( $input );
		$errors = get_settings_errors( 'csi_settings' );
		if ( ! empty( $errors ) ) {
			set_transient( 'csi_settings_errors_' . get_current_user_id(), $errors, 60 );
		}
		self::redirect( empty( $errors ) ? 'settings_saved' : 'settings_adjusted' );
	}

	/** Save a Google OAuth client without reflecting secrets. @since 0.1.0 @return void */
	public static function save_google_client(): void {
		self::guard( 'manage_options', 'csi_save_google_client', true );
		$client_id = isset( $_POST['client_id'] ) && is_string( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
		$secret    = isset( $_POST['client_secret'] ) && is_string( $_POST['client_secret'] ) ? wp_unslash( $_POST['client_secret'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth client validates the secret without changing its bytes.
		$result    = Google::save_client( $client_id, $secret );
		self::redirect( is_wp_error( $result ) ? 'google_client_error' : 'google_client_saved' );
	}

	/** Disconnect with explicit owner action. @since 0.1.0 @return void */
	public static function disconnect_google(): void {
		self::guard( 'manage_options', 'csi_disconnect_google', true );
		Google::disconnect();
		self::redirect( 'google_disconnected' );
	}

	/** Keep spreadsheet formulas inert. @since 0.1.0 @param mixed $value Cell. @return string */
	public static function csv_cell( $value ): string {
		if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) { return (string) $value; }
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( preg_match( '/^[\s\x00-\x1f]*[=+\-@]/', $value ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/** Export the selected report with its source and unit. @since 0.1.0 @return void */
	public static function export_csv(): void {
		self::guard( 'manage_woocommerce', 'csi_export_csv' );
		$filters = self::filters();
		$source  = self::query( 'report_source' );
		$source = in_array( $source, array( 'ga4', 'woo' ), true ) ? $source : 'local';
		if ( 'journeys' === self::query( 'export' ) ) {
			$rows   = Reports::export_rows( $filters );
			$source = 'local';
		} else {
			$report = 'woo' === $source ? WooSales::summary( $filters ) : ( 'ga4' === $source ? GoogleReports::summary( $filters ) : Reports::summary( $filters ) );
			if ( is_wp_error( $report ) ) {
				wp_die( esc_html__( 'This report could not be retrieved. Return to Insights and check the connection.', 'cro-buddy' ), '', array( 'response' => 502 ) );
			}
			$rows = self::report_rows( $report );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cro-buddy-insights-' . $source . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$stream = fopen( 'php://output', 'w' );
		if ( false === $stream ) {
			wp_die( esc_html__( 'The export could not be opened.', 'cro-buddy' ) );
		}
		foreach ( $rows as $row ) {
			fputcsv( $stream, array_map( array( self::class, 'csv_cell' ), (array) $row ), ',', '"', '' );
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streams generated CSV to response only.
		exit;
	}

	/** Convert an aggregate report to explicit CSV rows. @since 0.1.0 @param array $report Report. @return array */
	public static function report_rows( array $report ): array {
		if ( 'woo' === ( $report['source'] ?? '' ) ) { return WooSales::export_rows( $report ); }
		$period = $report['period'] ?? array();
		$prefix = array( $report['source'] ?? '', $report['unit'] ?? '', $period['start'] ?? '', $period['end'] ?? '', $report['selection']['label'] ?? $report['scope']['label'] ?? '' );
		$rows   = array( array( 'Report source', 'Funnel unit', 'Start', 'End', 'Selection', 'Record', 'Name', 'Count', 'Views', 'Add to cart', 'Purchases', 'Revenue', 'Currency' ) );
		foreach ( $report['stages'] ?? array() as $stage ) {
			$rows[] = array_merge( $prefix, array( 'funnel', $stage['label'] ?? $stage['key'] ?? '', $stage['count'] ?? 0, '', '', '', '', $report['currency'] ?? '' ) );
		}
		foreach ( $report['products'] ?? array() as $product ) {
			$rows[] = array_merge( $prefix, array( 'product', $product['name'] ?? '', '', $product['views'] ?? 0, $product['carts'] ?? 0, $product['purchases'] ?? 0, $product['revenue'] ?? 0, $report['currency'] ?? '' ) );
		}
		return $rows;
	}

	/** Render the merchant workspace. @since 0.1.0 @return void */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to view Insights.', 'cro-buddy' ) );
		}
		?>
		<div class="csi-workspace">
			<?php self::notices(); ?>
			<?php
			switch ( crobuddy_insights_tab() ) {
				case 'settings':
					self::settings();
					break;
				case 'changes':
					ChangeLogAdmin::render();
					break;
				case 'journeys':
					self::journeys();
					break;
				default:
					self::overview();
			}
			?>
			<footer class="csi-footer"><?php esc_html_e( 'Findings guide investigation. Use store evidence to confirm what caused a drop-off.', 'cro-buddy' ); ?></footer>
		</div>
		<?php
	}

	/** Display fixed action notices. @since 0.1.0 @return void */
	private static function notices(): void {
		$notices = array(
			'settings_saved'     => array( 'success', __( 'Settings saved. Review the active tracking mode below.', 'cro-buddy' ) ),
			'settings_adjusted'  => array( 'warning', __( 'Settings saved with adjustments. Review the validation messages below.', 'cro-buddy' ) ),
			'google_client_saved' => array( 'success', __( 'Google client saved. You can now connect your Google account.', 'cro-buddy' ) ),
			'google_client_error' => array( 'error', __( 'The Google client could not be saved. Check the client ID and secret, then try again.', 'cro-buddy' ) ),
			'google_disconnected' => array( 'success', __( 'Google disconnected. Local tracking settings are unchanged.', 'cro-buddy' ) ),
			'invalid'            => array( 'error', __( 'The settings request was invalid. Please try again.', 'cro-buddy' ) ),
		);
		$key = self::query( 'csi_notice' );
		if ( isset( $notices[ $key ] ) ) {
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $notices[ $key ][0] ), esc_html( $notices[ $key ][1] ) );
		}
		if ( current_user_can( 'manage_options' ) ) {
			$error_key = 'csi_settings_errors_' . get_current_user_id();
			$errors    = get_transient( $error_key );
			if ( is_array( $errors ) ) {
				delete_transient( $error_key );
				foreach ( $errors as $error ) {
					printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $error['message'] ?? '' ) );
				}
			}
		}
		$google_status = self::query( 'csi_google', self::query( 'google_status' ) );
		if ( '' !== $google_status ) {
			$connected = 'connected' === $google_status && ! empty( Google::status()['connected'] );
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $connected ? 'success' : 'warning' ), esc_html( $connected ? __( 'Google connected. Choose the GA4 property you want to report on below.', 'cro-buddy' ) : __( 'Google authorization was not completed. Check your OAuth client, exact redirect URI, test-user access and granted permissions, then try again. Local reports remain available.', 'cro-buddy' ) ) );
		}
	}

	/** Bounded public object lookup. @since 0.2.0 @param string $search Title query. @param string $selected Current key. @return array */
	private static function scope_options( string $search = '', string $selected = 'all', bool $products_only = false ): array {
		$result = array();
		foreach ( ScopeSearch::options( $search, true, $products_only ) as $item ) { $result[ $item['key'] ] = $item; }
		$scope = Scope::parse( array( 'focus' => $selected ) );
		if ( $scope['id'] ) {
			$current = get_post( $scope['id'] );
			if ( $current && 'publish' === $current->post_status && ! $current->post_password && $scope['type'] === $current->post_type ) {
				$result[ $scope['focus'] ] = array( 'key' => $scope['focus'], 'label' => sprintf( '%s: %s (#%d)', 'product' === $scope['type'] ? __( 'Product', 'cro-buddy' ) : __( 'Page', 'cro-buddy' ), wp_strip_all_tags( $current->post_title ), $current->ID ) );
			}
		}
		return array_values( $result );
	}

	/** Authorized search; no public catalog or private-page enumeration. @since 0.2.0 @return void */
	public static function search_scope(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( array( 'message' => __( 'You cannot view these reports.', 'cro-buddy' ) ), 403 ); }
		check_ajax_referer( 'csi_scope_search' );
		wp_send_json_success( ScopeSearch::options( self::query( 'q' ), false, 'product' === self::query( 'kind' ) ) );
	}

	/** Describe collection capability without inferring a shopper's consent. */
	private static function local_tracking_status( array $settings ): string {
		$test = 'test' === $settings['consent_mode'] && Settings::is_test_environment();
		if ( ! $test && ! function_exists( 'wp_has_consent' ) ) {
			$plugin = 'wp-consent-api/wp-consent-api.php';
			$installed = function_exists( 'get_plugins' ) ? get_plugins() : array();
			if ( isset( $installed[ $plugin ] ) ) {
				if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin ) ) {
					return __( 'Live tracking off. WordPress Consent API is active, but the API is unavailable. Check the plugin status and your consent integration.', 'cro-buddy' );
				}
				return __( 'Live tracking off. WordPress Consent API is installed but inactive. Activate it and connect a compatible consent banner or privacy plugin to collect live sessions.', 'cro-buddy' );
			}
			return sprintf(
				/* translators: %s: link to the WordPress Consent API plugin listing. */
				__( 'Live tracking off. %s was not detected. To collect live sessions, connect a consent banner or privacy plugin that shares statistics permissions through the API.', 'cro-buddy' ),
				'<a href="' . esc_url( 'https://wordpress.org/plugins/wp-consent-api/' ) . '">' . esc_html__( 'WordPress Consent API', 'cro-buddy' ) . '</a>'
			);
		}
		if ( empty( $settings['local_tracking'] ) ) {
			return __( 'Local tracking off. Enable local journey collection and save settings to start recording eligible sessions.', 'cro-buddy' );
		}
		return $test
			? __( 'Test collection only. Sessions are labelled as tests.', 'cro-buddy' )
			: __( 'Local collection enabled. The WordPress Consent API is available. Check that your consent banner shares statistics permissions with it before testing live collection.', 'cro-buddy' );
	}

	/** Render filters without mixing GA4 and local units. @since 0.1.0 @param array $filters Filters. @param string $source Report source. @param string $tab Current tab. @return void */
	private static function filter_form( array $filters, string $source, string $tab = 'overview' ): void {
		?>
		<form method="get" class="csi-filters" data-scope-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-scope-nonce="<?php echo esc_attr( wp_create_nonce( 'csi_scope_search' ) ); ?>">
			<input type="hidden" name="page" value="cro-buddy"><input type="hidden" name="section" value="<?php echo esc_attr( 'journeys' === $tab ? 'journeys' : 'reports' ); ?>">
			<?php if ( 'journeys' === $tab ) : ?><input type="hidden" name="report_source" value="<?php echo esc_attr( in_array( self::query( 'report_source' ), array( 'ga4', 'woo' ), true ) ? self::query( 'report_source' ) : 'local' ); ?>"><?php endif; ?>
			<?php if ( 'overview' === $tab ) : ?>
			<label><?php esc_html_e( 'Report source', 'cro-buddy' ); ?><select name="report_source" aria-describedby="csi-report-source-help"><option value="ga4" <?php selected( $source, 'ga4' ); ?>><?php esc_html_e( 'Google Analytics', 'cro-buddy' ); ?></option><option value="woo" <?php selected( $source, 'woo' ); ?>><?php esc_html_e( 'WooCommerce Analytics · Sales', 'cro-buddy' ); ?></option><option value="local" <?php selected( $source, 'local' ); ?>><?php esc_html_e( 'Local sessions', 'cro-buddy' ); ?></option></select></label>
			<?php endif; ?>
			<label><?php esc_html_e( 'Find a page or product', 'cro-buddy' ); ?><input type="search" class="csi-scope-search" name="scope_q" placeholder="<?php esc_attr_e( 'Search titles…', 'cro-buddy' ); ?>" value="<?php echo esc_attr( self::query( 'scope_q' ) ); ?>" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="csi-scope-results" autocomplete="off" maxlength="80"><span class="csi-scope-results" id="csi-scope-results" role="listbox" hidden></span></label>
			<label><?php esc_html_e( 'Funnel for', 'cro-buddy' ); ?><select name="focus" id="csi-focus"><option value="all"><?php esc_html_e( 'All products', 'cro-buddy' ); ?></option><?php foreach ( self::scope_options( self::query( 'scope_q' ), $filters['focus'], 'woo' === $source ) as $option ) : ?><option value="<?php echo esc_attr( $option['key'] ); ?>" <?php selected( $filters['focus'], $option['key'] ); ?> <?php disabled( 'woo' === $source && str_starts_with( $option['key'], 'page:' ) ); ?>><?php echo esc_html( $option['label'] ); ?></option><?php endforeach; ?></select></label><span class="csi-scope-status" role="status" aria-live="polite"></span>
			<label><?php esc_html_e( 'Period', 'cro-buddy' ); ?><select name="days"><?php foreach ( array( 7, 14, 30, 60, 90 ) as $days ) : ?><option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( $filters['days'], $days ); ?>><?php printf(
				/* translators: %d: length of the report period in days. */
				esc_html__( 'Last %d days', 'cro-buddy' ), (int) $days
			); ?></option><?php endforeach; ?></select></label>
			<label><?php esc_html_e( 'Device', 'cro-buddy' ); ?><select name="device" <?php disabled( $source, 'woo' ); ?>><?php foreach ( array( 'all' => __( 'All devices', 'cro-buddy' ), 'desktop' => __( 'Desktop', 'cro-buddy' ), 'mobile' => __( 'Mobile', 'cro-buddy' ), 'tablet' => __( 'Tablet', 'cro-buddy' ) ) as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $filters['device'], $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
			<label><?php esc_html_e( 'Traffic source', 'cro-buddy' ); ?><input name="traffic_source" <?php disabled( $source, 'woo' ); ?> maxlength="64" value="<?php echo esc_attr( $filters['source'] ); ?>" placeholder="<?php esc_attr_e( 'All sources', 'cro-buddy' ); ?>"></label>
			<label class="csi-test-filter"><input type="checkbox" name="test" value="1" <?php checked( $filters['test'] ); ?> <?php disabled( in_array( $source, array( 'ga4', 'woo' ), true ) ); ?>><?php esc_html_e( 'Test traffic only', 'cro-buddy' ); ?></label>
			<button class="button button-primary" type="submit"><?php esc_html_e( 'Apply filters', 'cro-buddy' ); ?></button>
		</form>
		<?php if ( 'overview' === $tab ) : ?>
			<div class="csi-panel" id="csi-report-source-help">
				<h2><?php esc_html_e( 'Choose the data behind your report', 'cro-buddy' ); ?></h2>
				<ul>
					<li><strong><?php esc_html_e( 'WooCommerce Analytics', 'cro-buddy' ); ?></strong> <?php esc_html_e( 'See what sold, how much it earned, and which best sellers may need restocking. Uses existing WooCommerce sales data.', 'cro-buddy' ); ?></li>
					<li><strong><?php esc_html_e( 'Google Analytics', 'cro-buddy' ); ?></strong> <?php esc_html_e( 'See shopping steps and drop-offs from ecommerce events already collected by your connected GA4 property.', 'cro-buddy' ); ?></li>
					<li><strong><?php esc_html_e( 'Local sessions', 'cro-buddy' ); ?></strong> <?php esc_html_e( 'See how eligible shoppers move from product view to purchase. CRO Buddy records new activity on this site after you enable collection and statistics tracking is allowed.', 'cro-buddy' ); ?></li>
				</ul>
				<p><?php echo wp_kses_post( self::local_tracking_status( Settings::get() ) ); ?></p>
				<a href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) . '#csi-local-tracking' ); ?>"><?php esc_html_e( 'Set up local tracking', 'cro-buddy' ); ?></a>
			</div>
		<?php endif; ?>
		<?php
	}

	/** Build a protected export URL retaining report controls. @since 0.1.0 @param array $filters Filters. @param string $source Data source. @param bool $journeys Export local journeys. @return string */
	private static function export_url( array $filters, string $source, bool $journeys = false ): string {
		return wp_nonce_url( add_query_arg( array( 'action' => 'csi_export_csv', 'focus' => $filters['focus'], 'report_source' => $source, 'days' => $filters['days'], 'device' => $filters['device'], 'traffic_source' => $filters['source'], 'test' => $filters['test'] ? '1' : '0', 'export' => $journeys ? 'journeys' : 'summary' ), admin_url( 'admin-post.php' ) ), 'csi_export_csv' );
	}

	/** Render aggregate funnel, products and findings. @since 0.1.0 @return void */
	private static function overview(): void {
		$filters = self::filters(); $source = self::query( 'report_source', 'local' ); $source = in_array( $source, array( 'ga4', 'woo' ), true ) ? $source : 'local';
		self::filter_form( $filters, $source );
		if ( '1' === self::query( 'csi_sync' ) ) { self::report_body(); return; }
		$args = array( 'focus' => $filters['focus'], 'days' => $filters['days'], 'device' => $filters['device'], 'traffic_source' => $filters['source'], 'test' => $filters['test'] ? '1' : '0', 'report_source' => $source );
		$url = add_query_arg( array_merge( $args, array( 'action' => 'csi_report', '_ajax_nonce' => wp_create_nonce( 'csi_report' ) ) ), admin_url( 'admin-ajax.php' ) );
		echo '<div class="csi-async-report" data-url="' . esc_url( $url ) . '" data-error="' . esc_attr__( 'The report could not load. Try again or reload this page.', 'cro-buddy' ) . '" aria-live="polite"><p role="status">' . esc_html__( 'Loading the selected report…', 'cro-buddy' ) . '</p></div>';
		echo '<noscript><p><a class="button" href="' . esc_url( self::url( array_merge( $args, array( 'csi_sync' => '1' ) ) ) ) . '">' . esc_html__( 'Load report without JavaScript', 'cro-buddy' ) . '</a></p></noscript>';
	}

	/** Authorized read-only fragment; reports stay out of the initial page request. */
	public static function ajax_report(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( array( 'message' => __( 'You cannot view reports.', 'cro-buddy' ) ), 403 ); }
		check_ajax_referer( 'csi_report' );
		ob_start(); self::report_body(); $html = ob_get_clean(); wp_send_json_success( array( 'html' => $html ) );
	}

	/** Same renderer serves async requests and progressive-enhancement fallback. */
	public static function report_body(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		$source = self::query( 'report_source', 'local' ); $source = in_array( $source, array( 'ga4', 'woo' ), true ) ? $source : 'local';
		$status = 'ga4' === $source ? Google::status() : array();
		$filters = self::filters();
		if ( 'local' !== $source ) { $filters['test'] = false; }
		if ( 'woo' === $source ) { $filters['device'] = 'all'; $filters['source'] = 'all'; }
		echo '<p><a class="button" href="' . esc_url( add_query_arg( array_merge( crobuddy_insights_report_filters(), array( 'from_report' => '1' ) ), crobuddy_section_url( 'checks' ) ) ) . '">' . esc_html__( 'Review the shared shopping experience', 'cro-buddy' ) . '</a></p>';
		if ( 'ga4' === $source && empty( $status['connected'] ) ) {
			self::callout( __( 'Connect Google to see your GA4 funnel here', 'cro-buddy' ), __( 'See your existing GA4 ecommerce history and funnel drop-offs inside WordPress. Read-only access uses events Google already collected; it cannot recover missing tracking. Local session journeys remain separate.', 'cro-buddy' ), __( 'Set up Google', 'cro-buddy' ), self::url( array( 'tab' => 'settings' ) ) );
			return;
		}
		$report = 'woo' === $source ? WooSales::summary( $filters ) : ( 'ga4' === $source ? GoogleReports::summary( $filters ) : Reports::summary( $filters ) );
		if ( is_wp_error( $report ) ) {
			self::callout( __( 'This report is not available yet', 'cro-buddy' ), $report->get_error_message(), 'woo' === $source ? __( 'Open WooCommerce Analytics', 'cro-buddy' ) : __( 'Review connection', 'cro-buddy' ), 'woo' === $source ? admin_url( 'admin.php?page=wc-admin&path=/analytics/products' ) : self::url( array( 'tab' => 'settings' ) ), 'warning' );
			return;
		}
		if ( 'woo' === $source ) { self::woo_sales( $report, $filters ); return; }
		$period = $report['period'] ?? array();
		?>
		<p class="csi-selection"><strong><?php esc_html_e( 'Funnel for:', 'cro-buddy' ); ?></strong> <?php echo esc_html( $report['selection']['label'] ?? $report['scope']['label'] ?? __( 'All products', 'cro-buddy' ) ); ?></p>
		<div class="csi-report-meta"><p><strong><?php echo esc_html( 'ga4' === $source ? __( 'Google Analytics · Users', 'cro-buddy' ) : __( 'Local analytics · Sessions', 'cro-buddy' ) ); ?></strong> <span><?php echo esc_html( ( $period['start'] ?? '' ) . ' — ' . ( $period['end'] ?? '' ) ); ?></span><?php if ( $filters['test'] ) : ?> <span class="csi-badge"><?php esc_html_e( 'Test traffic', 'cro-buddy' ); ?></span><?php endif; ?></p><a class="button" href="<?php echo esc_url( self::export_url( $filters, $source ) ); ?>"><?php esc_html_e( 'Export CSV', 'cro-buddy' ); ?></a></div>
		<p class="csi-help"><?php echo esc_html( 'ga4' === $source ? __( 'Google reports use GA4 users and may be delayed or limited by Google. Local test traffic is not included.', 'cro-buddy' ) : __( 'The funnel counts ordered journeys within a local session. Local and GA4 totals use different collection and reporting rules.', 'cro-buddy' ) ); ?></p>
		<section class="csi-panel" aria-labelledby="csi-funnel-heading"><div class="csi-panel-heading"><div><h2 id="csi-funnel-heading"><?php esc_html_e( 'Your conversion funnel', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'See progression through the measured buying journey.', 'cro-buddy' ); ?></p></div></div><?php self::funnel( $report ); ?></section>
		<?php
		foreach ( $report['quality']['messages'] ?? $report['quality']['notes'] ?? array() as $message ) {
			self::callout( __( 'Report quality', 'cro-buddy' ), (string) $message, '', '', 'warning' );
		}
		self::findings( $report );
		if ( 'all' === ( $report['selection']['type'] ?? 'all' ) ) { self::products( $report ); }
	}

	/** Render the shared responsive flow. @since 0.2.0 @param array $report Report. @return void */
	private static function funnel( array $report ): void {
		Flow::render( $report );
	}

	/** Render evidence-based findings. @since 0.1.0 @param array $report Report. @return void */
	private static function findings( array $report ): void {
		$cards = Diagnostics::analyze( $report );
		$record_args = array( 'tab' => 'changes', 'focus' => self::filters()['focus'], 'report_source' => self::query( 'report_source', 'local' ), 'test' => self::query( 'test', '0' ) );
		?>
		<section class="csi-findings" aria-labelledby="csi-findings-heading"><h2 id="csi-findings-heading"><?php esc_html_e( 'What to investigate next', 'cro-buddy' ); ?></h2><div class="csi-card-grid">
		<?php foreach ( $cards as $card ) : ?>
			<article class="csi-card"><span class="csi-badge csi-badge-<?php echo esc_attr( sanitize_html_class( (string) ( $card['level'] ?? 'info' ) ) ); ?>"><?php echo esc_html( ucfirst( (string) ( $card['level'] ?? 'info' ) ) ); ?></span><h3><?php echo esc_html( $card['title'] ?? '' ); ?></h3><p><?php echo esc_html( $card['evidence'] ?? '' ); ?></p><?php if ( ! empty( $card['action'] ) ) : ?><p class="csi-next-action"><?php echo esc_html( $card['action'] ); ?></p><?php endif; ?><?php if ( ! empty( $card['url'] ) && ! empty( $card['label'] ) ) : ?><a class="button" href="<?php echo esc_url( $card['url'] ); ?>"><?php echo esc_html( $card['label'] ); ?></a><?php endif; ?><?php if ( ! empty( $card['tool_url'] ) ) : ?><p><a class="button" href="<?php echo esc_url( add_query_arg( array_merge( crobuddy_insights_report_filters(), array( 'from_report' => '1' ) ), $card['tool_url'] ) ); ?>"><?php echo esc_html( $card['tool_label'] ); ?></a></p><?php endif; ?><?php if ( 'opportunity' === ( $card['level'] ?? '' ) ) : ?><p><a href="<?php echo esc_url( self::url( array_merge( $record_args, array( 'focus' => $card['focus'] ?? $record_args['focus'] ) ) ) ); ?>"><?php esc_html_e( 'After making a change, record it', 'cro-buddy' ); ?></a></p><?php endif; ?></article>
		<?php endforeach; ?>
		<?php if ( empty( $cards ) ) : ?><article class="csi-card"><h3><?php esc_html_e( 'Keep collecting comparable data', 'cro-buddy' ); ?></h3><p><?php esc_html_e( 'No supported finding stands out in this selection. This does not prove every buying path is working.', 'cro-buddy' ); ?></p></article><?php endif; ?>
		</div></section>
		<?php
	}

	/** Render bounded product report. @since 0.1.0 @param array $report Report. @return void */
	private static function products( array $report ): void {
		?>
		<section class="csi-panel"><div class="csi-panel-heading"><div><h2><?php esc_html_e( 'Product engagement', 'cro-buddy' ); ?></h2><p><?php echo esc_html( 'items' === ( $report['product_unit'] ?? '' ) ? __( 'GA4 item counts, not unique visitors or ordered funnel sessions. Item quantities can exceed the number of purchases.', 'cro-buddy' ) : __( 'Use these signals to choose a product to review. Product counts are not the ordered store funnel.', 'cro-buddy' ) ); ?></p></div></div><div class="csi-table-scroll"><table class="widefat striped"><thead><tr><th scope="col"><?php esc_html_e( 'Product', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Views', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Cart adds', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Purchases', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Revenue', 'cro-buddy' ); ?></th></tr></thead><tbody>
		<?php foreach ( $report['products'] ?? array() as $product ) : ?><tr><th scope="row"><?php if ( ! empty( $product['edit_url'] ) ) : ?><a href="<?php echo esc_url( $product['edit_url'] ); ?>"><?php echo esc_html( $product['name'] ?? '' ); ?></a><?php else : ?><?php echo esc_html( $product['name'] ?? '' ); ?><?php endif; ?></th><?php foreach ( array( 'views', 'carts', 'purchases' ) as $key ) : ?><td><?php echo esc_html( number_format_i18n( (int) ( $product[ $key ] ?? 0 ) ) ); ?></td><?php endforeach; ?><td><?php echo esc_html( ( $report['currency'] ?? '' ) . ' ' . number_format_i18n( (float) ( $product['revenue'] ?? 0 ), 2 ) ); ?></td></tr><?php endforeach; ?>
		<?php if ( empty( $report['products'] ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No product activity is available for this selection.', 'cro-buddy' ); ?></td></tr><?php endif; ?>
		</tbody></table></div></section>
		<?php
	}


	/** Turn the selected sales window into inventory and merchandising actions. */
	private static function woo_sales_actions( array $report ): void {
		$leader = $report['products'][0] ?? null;
		if ( ! $leader || $leader['items_sold'] <= 0 ) {
			return;
		}
		$risks = WooSales::inventory_risks( $report );
		$product = wc_get_product( $leader['id'] );
		$storewide = 'all' === $report['selection']['type'];
		$share = $report['totals']['items_sold'] > 0 ? ( 100 * $leader['items_sold'] / $report['totals']['items_sold'] ) : 0;
		$previous = null;
		if ( ! $storewide ) {
			$start = new \DateTimeImmutable( $report['period']['start'], wp_timezone() );
			$end = new \DateTimeImmutable( $report['period']['end'], wp_timezone() );
			$days = (int) $start->diff( $end )->days + 1;
			$previous = WooSales::summary( array(
				'focus' => $report['selection']['focus'],
				'_compact' => true,
				'_period' => array(
					'start' => $start->modify( '-' . $days . ' days' )->format( 'Y-m-d' ),
					'end' => $start->modify( '-1 day' )->format( 'Y-m-d' ),
				),
			) );
		}
		?>
		<section class="csi-panel">
			<h2><?php esc_html_e( 'What to act on', 'cro-buddy' ); ?></h2>
			<?php foreach ( $risks as $risk ) : ?>
				<p><strong><?php echo esc_html( $risk['out'] ? __( 'Out of stock', 'cro-buddy' ) : __( 'Low stock', 'cro-buddy' ) ); ?></strong> · <?php echo esc_html( $risk['name'] ); ?>
					· <?php echo esc_html( sprintf( /* translators: %s: units sold. */ __( '%s sold in this period', 'cro-buddy' ), number_format_i18n( $risk['items_sold'] ) ) ); ?>
					<?php if ( null !== $risk['stock'] ) : ?> · <?php echo esc_html( sprintf( /* translators: %s: units in stock. */ __( '%s in stock', 'cro-buddy' ), number_format_i18n( max( 0, $risk['stock'] ) ) ) ); ?><?php endif; ?>
					<?php if ( null !== $risk['cover'] ) : ?> · <?php echo esc_html( sprintf( /* translators: %s: estimated stock coverage in days. */ __( 'About %s days of stock left', 'cro-buddy' ), number_format_i18n( $risk['cover'], 1 ) ) ); ?><?php elseif ( $risk['backorders'] ) : ?> · <?php esc_html_e( 'Backorders allowed', 'cro-buddy' ); ?><?php endif; ?>
					<?php if ( $risk['edit_url'] ) : ?> <a href="<?php echo esc_url( $risk['edit_url'] ); ?>"><?php esc_html_e( 'Review inventory', 'cro-buddy' ); ?></a><?php endif; ?>
				</p>
			<?php endforeach; ?>
			<?php if ( $storewide && $share > 0 && $share <= 100 ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: 1: product name, 2: percent of units sold. */ __( '%1$s led by units sold and accounted for %2$s of units in this period.', 'cro-buddy' ), $leader['name'], number_format_i18n( $share, 1 ) . '%' ) ); ?></p>
			<?php endif; ?>
			<?php if ( is_array( $previous ) && $previous['totals']['items_sold'] >= 10 && abs( $leader['items_sold'] - $previous['totals']['items_sold'] ) >= 0.2 * $previous['totals']['items_sold'] ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: 1: selected period units, 2: prior period units. */ __( '%1$s units sold in the selected period, compared with %2$s in the preceding window of the same length. If the current day is still in progress, its sales total is partial.', 'cro-buddy' ), number_format_i18n( $leader['items_sold'] ), number_format_i18n( $previous['totals']['items_sold'] ) ) ); ?></p>
				<p><?php esc_html_e( 'Check whether stock availability, price or promotions changed between those dates.', 'cro-buddy' ); ?></p>
			<?php endif; ?>
			<?php if ( $storewide && $product && 'publish' === $product->get_status() && $product->is_in_stock() && ! $product->is_on_backorder( 1 ) && ! in_array( $leader['id'], array_column( $risks, 'id' ), true ) ) : ?>
				<p><?php echo esc_html( sprintf( /* translators: %s: product name. */ __( 'Use %s as the shared product in a landing-page test. Keep the product and offers identical and compare paid conversion.', 'cro-buddy' ), $leader['name'] ) ); ?></p>
				<a class="button" href="<?php echo esc_url( crobuddy_section_url( 'experiments' ) ); ?>"><?php esc_html_e( 'Set up a landing-page test', 'cro-buddy' ); ?></a>
			<?php endif; ?>
		</section>
		<?php
	}

	/** Native Woo sales have no visitor denominator; render them without a funnel. @since 0.4.0 @param array $report Report. @param array $filters Selection. @return void */
	private static function woo_sales( array $report, array $filters ): void {
		?>
		<div class="csi-report-meta"><p><strong><?php esc_html_e( 'WooCommerce Analytics · Sales performance', 'cro-buddy' ); ?></strong><br><?php echo esc_html( $report['selection']['label'] . ' · ' . $report['period']['start'] . ' — ' . $report['period']['end'] . ' · ' . $report['period']['timezone'] ); ?></p><a class="button" href="<?php echo esc_url( self::export_url( $filters, 'woo' ) ); ?>"><?php esc_html_e( 'Export sales CSV', 'cro-buddy' ); ?></a></div>
		<?php self::woo_sales_actions( $report ); ?>
		<section class="csi-panel"><h2><?php esc_html_e( 'Historical product sales', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Uses WooCommerce’s existing Analytics reporting tables and native date, order-status and refund rules. No Google connection or prior CRO Buddy tracking is required.', 'cro-buddy' ); ?></p>
		<div class="csi-card-grid"><?php foreach ( array( 'items_sold' => __( 'Items sold', 'cro-buddy' ), 'orders' => __( 'Orders', 'cro-buddy' ), 'net_sales' => __( 'Net sales', 'cro-buddy' ) ) as $key => $label ) : ?><div><strong><?php echo esc_html( $label ); ?></strong><p><?php echo esc_html( 'net_sales' === $key ? $report['currency'] . ' ' . number_format_i18n( $report['totals'][$key], 2 ) : number_format_i18n( $report['totals'][$key] ) ); ?></p></div><?php endforeach; ?></div>
		<p class="csi-help"><?php esc_html_e( 'Product views, cart adds, checkout starts and conversion rate: not measured by native WooCommerce Analytics. Orders are not unique visitors or necessarily paid purchases. Do not divide these orders by a separate Google/local traffic count.', 'cro-buddy' ); ?></p>
		<div class="csi-table-scroll"><table class="widefat"><thead><tr><th><?php esc_html_e( 'Product', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Items sold', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Orders containing product', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Net sales', 'cro-buddy' ); ?></th></tr></thead><tbody>
		<?php foreach ( $report['products'] as $product ) : ?><tr><td><?php echo esc_html( $product['name'] ); ?></td><td><?php echo esc_html( number_format_i18n( $product['items_sold'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $product['orders'] ) ); ?></td><td><?php echo esc_html( $report['currency'] . ' ' . number_format_i18n( $product['net_sales'], 2 ) ); ?></td></tr><?php endforeach; ?>
		<?php if ( ! $report['products'] ) : ?><tr><td colspan="4"><?php esc_html_e( 'No sales rows are available for this selection.', 'cro-buddy' ); ?></td></tr><?php endif; ?>
		</tbody></table></div><p class="csi-help"><?php esc_html_e( 'Shows up to 20 products by items sold; totals cover the full selection. Product order counts overlap and must not be summed. Dates follow store-local order creation; data can lag while WooCommerce processes Analytics updates. Device/source/page-view and CRO Buddy test-session filters are unavailable. Currency follows the store reporting configuration; multi-currency consistency needs separate verification.', 'cro-buddy' ); ?></p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-admin&path=/analytics/products' ) ); ?>"><?php esc_html_e( 'Open the full WooCommerce product report', 'cro-buddy' ); ?></a></section>
		<?php
	}

	/** Render privacy-preserving local timelines. @since 0.1.0 @return void */
	private static function journeys(): void {
		$filters = self::filters();
		$settings = Settings::get();
		$external = in_array( self::query( 'report_source' ), array( 'ga4', 'woo' ), true );
		?>
		<section class="csi-panel" aria-labelledby="csi-journey-source"><h2 id="csi-journey-source"><?php esc_html_e( 'Data source: local tracking only', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Your page or product, date range and filters carry over from Overview. These timelines use only sessions recorded by CRO Buddy on this site. GA4 aggregate reports and WooCommerce sales history do not populate individual journeys here.', 'cro-buddy' ); ?></p>
		<p><?php echo esc_html( sprintf( /* translators: %d: configured local retention days. */ __( 'Local raw-data retention is %d days. A longer date selection cannot recover earlier visits, unconsented activity or deleted sessions. Traffic-source definitions may differ from GA4.', 'cro-buddy' ), (int) $settings['retention_days'] ) ); ?></p>
		<p><?php echo wp_kses_post( self::local_tracking_status( $settings ) ); ?></p>
		<?php if ( $external ) : ?><a class="button" href="<?php echo esc_url( self::url( array( 'tab' => 'overview', 'report_source' => self::query( 'report_source' ), 'focus' => $filters['focus'], 'days' => $filters['days'], 'device' => $filters['device'], 'traffic_source' => $filters['source'], 'test' => $filters['test'] ? '1' : '0' ) ) ); ?>"><?php esc_html_e( 'Return to the selected Overview report', 'cro-buddy' ); ?></a><?php endif; ?></section>
		<?php
		self::filter_form( $filters, 'local', 'journeys' );
		$journeys = Reports::journeys( $filters );
		?>
		<div class="csi-report-meta"><div><h2><?php esc_html_e( 'Local session journeys', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Pseudonymous activity collected by Insights. Up to 50 recent sessions are shown; this is not a customer identity report.', 'cro-buddy' ); ?></p></div><a class="button" href="<?php echo esc_url( self::export_url( $filters, 'local', true ) ); ?>"><?php esc_html_e( 'Export journey events', 'cro-buddy' ); ?></a></div>
		<?php if ( empty( $journeys ) ) : ?><div class="csi-panel csi-empty"><strong><?php esc_html_e( 'No locally recorded journeys match this selection', 'cro-buddy' ); ?></strong><p><?php esc_html_e( 'Enable local tracking, confirm statistics consent, and browse the storefront. Select Test traffic only when using the local test mode.', 'cro-buddy' ); ?></p><a class="button" href="<?php echo esc_url( self::url( array( 'tab' => 'settings' ) ) ); ?>"><?php esc_html_e( 'Review local tracking', 'cro-buddy' ); ?></a></div><?php endif; ?>
		<?php foreach ( $journeys as $journey ) : ?>
		<details class="csi-journey"><summary><span><strong><?php printf(
			/* translators: %s: shortened anonymous session identifier. */
			esc_html__( 'Session %s', 'cro-buddy' ), esc_html( $journey['session_id'] ?? '' )
		); ?></strong><small><?php echo esc_html( ( $journey['started_at'] ?? '' ) . ' UTC · ' . ( $journey['device'] ?? '' ) . ' · ' . ( $journey['source'] ?? '' ) ); ?></small></span><span class="csi-badge"><?php echo esc_html( ! empty( $journey['converted'] ) ? __( 'Purchased', 'cro-buddy' ) : __( 'No purchase recorded', 'cro-buddy' ) ); ?></span><?php if ( ! empty( $journey['is_test'] ) ) : ?><span class="csi-badge"><?php esc_html_e( 'Test', 'cro-buddy' ); ?></span><?php endif; ?></summary><?php if ( ! empty( $journey['truncated'] ) ) : ?><p class="csi-help"><?php esc_html_e( 'This timeline reached the event limit and may be incomplete.', 'cro-buddy' ); ?></p><?php endif; ?><ol class="csi-timeline"><?php foreach ( $journey['events'] ?? array() as $event ) : ?><li><time><?php echo esc_html( $event['at'] ?? '' ); ?></time><strong><?php echo esc_html( $event['label'] ?? $event['event'] ?? '' ); ?></strong><?php if ( ! empty( $event['target']['title'] ) ) : ?><?php if ( ! empty( $event['target']['url'] ) ) : ?><a href="<?php echo esc_url( $event['target']['url'] ); ?>"><?php echo esc_html( $event['target']['title'] ); ?></a><?php else : ?><span><?php echo esc_html( $event['target']['title'] ); ?></span><?php endif; ?><?php endif; ?></li><?php endforeach; ?></ol></details>
		<?php endforeach; ?>
		<?php
	}

	/** Render owner-only connection and privacy controls. @since 0.1.0 @return void */
	private static function settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::callout( __( 'A site administrator manages connections', 'cro-buddy' ), __( 'You can view reports. Ask an administrator to change Google authorization, tracking or privacy settings.', 'cro-buddy' ) );
			return;
		}
		$settings  = Settings::get();
		$status    = Google::status();
		$connected = ! empty( $status['connected'] );
		$manual_connect = Google::connect_url();
		?>
		<div class="csi-settings-grid"><section class="csi-panel"><div class="csi-panel-heading"><div><h2><?php esc_html_e( 'Optional: Google Analytics', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Read your chosen GA4 property inside WordPress.', 'cro-buddy' ); ?></p></div><span class="csi-badge"><?php echo esc_html( $connected ? __( 'Connected', 'cro-buddy' ) : __( 'Not connected', 'cro-buddy' ) ); ?></span></div>
		<details class="csi-advanced"><summary><?php esc_html_e( 'Why connect Google Analytics?', 'cro-buddy' ); ?></summary>
		<p><?php esc_html_e( 'Use the ecommerce history already collected in your GA4 property to see funnel drop-offs, product engagement and available source/device breakdowns inside WordPress. Page and product funnels require matching page URLs and item IDs. Connecting cannot recreate events that were never tracked.', 'cro-buddy' ); ?></p>
		<p><strong><?php esc_html_e( 'How data is loaded', 'cro-buddy' ); ?></strong> <?php esc_html_e( 'Insights reads aggregate reports on demand and caches each filter selection for five minutes. It does not bulk-import raw Google events or individual customer journeys, and it does not continuously sync in the background. Individual journey reports use separately collected local sessions. Google users and local sessions are not added together.', 'cro-buddy' ); ?></p>
		<p><strong><?php esc_html_e( 'Performance and freshness', 'cro-buddy' ); ?></strong> <?php esc_html_e( 'Google reporting requests run when an authorized user opens a GA4 report or export, never during a storefront visit. A cache miss makes one reporting request for a page/product funnel or up to three for the store overview; connection maintenance can add requests. An uncached admin report may wait for Google. Filters create separate cache entries, and Google quotas still apply. Five-minute caching does not make Google data realtime; processing can take 24–48 hours. Performance under concurrent use has not yet been benchmarked.', 'cro-buddy' ); ?></p>
		<p class="csi-help"><?php esc_html_e( 'Reading reports and sending events are separate choices. Connecting Google does not enable event forwarding. Keep an existing ecommerce tracker unless you deliberately choose Insights to replace it, to avoid duplicate events.', 'cro-buddy' ); ?></p>
		</details>
		<?php if ( $connected ) : ?>
		<p><?php esc_html_e( 'Google authorization is saved. Choose your Analytics property below to load its funnel.', 'cro-buddy' ); ?></p><form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="csi_disconnect_google"><?php wp_nonce_field( 'csi_disconnect_google' ); ?><button type="submit" class="button"><?php esc_html_e( 'Disconnect Google', 'cro-buddy' ); ?></button></form>
		<?php else : ?><p><?php esc_html_e( 'Local analytics works without Google. To view existing GA4 reports, save your own Google client ID and secret below, authorize your account, then choose a property. Historical reports remain separate from local sessions.', 'cro-buddy' ); ?></p><?php endif; ?>
		<details class="csi-advanced"><summary><?php esc_html_e( 'Advanced: use your own Google application', 'cro-buddy' ); ?></summary><p><?php esc_html_e( 'Use a Web application client with the Analytics Data API and Analytics Admin API enabled. Register this exact authorized redirect URI:', 'cro-buddy' ); ?></p><code class="csi-copy-value"><?php echo esc_html( Google::redirect_uri() ); ?></code><p class="csi-help"><?php esc_html_e( 'In a Google app in Testing mode, add your Google account as a test user. Google controls consent and authorization.', 'cro-buddy' ); ?></p><form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="csi_save_google_client"><?php wp_nonce_field( 'csi_save_google_client' ); ?><label class="csi-field" for="csi-client-id"><?php esc_html_e( 'Client ID', 'cro-buddy' ); ?><input type="text" id="csi-client-id" name="client_id" autocomplete="off" value="<?php echo esc_attr( $status['client_id'] ?? '' ); ?>" required></label><label class="csi-field" for="csi-client-secret"><?php esc_html_e( 'Client secret', 'cro-buddy' ); ?><input type="password" id="csi-client-secret" name="client_secret" autocomplete="new-password" value="" placeholder="<?php echo esc_attr( ! empty( $status['configured'] ) ? __( 'Saved; leave blank to keep', 'cro-buddy' ) : '' ); ?>"></label><p class="csi-help"><?php esc_html_e( 'The saved secret is never displayed. Tokens and secrets are encrypted using this WordPress installation’s keys.', 'cro-buddy' ); ?></p><button class="button" type="submit"><?php esc_html_e( 'Save Google client', 'cro-buddy' ); ?></button></form><?php if ( ! $connected && ! is_wp_error( $manual_connect ) ) : ?><p><a class="button" href="<?php echo esc_url( $manual_connect ); ?>"><?php esc_html_e( 'Connect using my application', 'cro-buddy' ); ?></a></p><?php endif; ?><p class="csi-help"><?php esc_html_e( 'Manual Google authorization requires a supported callback address. Google does not accept local .test domains, even with HTTPS. Use a supported public HTTPS callback or Google’s localhost exception for testing.', 'cro-buddy' ); ?></p></details>
		</section>
		<section class="csi-panel"><div class="csi-panel-heading"><div><h2><?php esc_html_e( 'Reporting & tracking', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Choose what Insights collects and sends.', 'cro-buddy' ); ?></p></div></div><form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="csi_save_settings"><?php wp_nonce_field( 'csi_save_settings' ); ?>
		<?php
		$properties = $connected ? Google::properties() : array();
		if ( is_wp_error( $properties ) ) {
			echo '<p class="csi-help">' . esc_html__( 'Property list could not be retrieved. You can enter the numeric Property ID manually.', 'cro-buddy' ) . '</p>';
			$properties = array();
		}
		?>
		<?php if ( ! empty( $properties ) ) : ?>
		<label class="csi-field" for="csi-property-id"><?php esc_html_e( 'Google Analytics property', 'cro-buddy' ); ?><select id="csi-property-id" name="csi[property_id]"><option value=""><?php esc_html_e( 'Choose a property', 'cro-buddy' ); ?></option><?php $listed = array_column( $properties, 'id' ); if ( ! empty( $settings['property_id'] ) && ! in_array( (string) $settings['property_id'], array_map( 'strval', $listed ), true ) ) : ?><option value="<?php echo esc_attr( $settings['property_id'] ); ?>" selected><?php echo esc_html( $settings['property_id'] ); ?></option><?php endif; ?><?php foreach ( $properties as $property ) : ?><option value="<?php echo esc_attr( $property['id'] ); ?>" <?php selected( (string) $settings['property_id'], (string) $property['id'] ); ?>><?php echo esc_html( $property['name'] . ' — ' . $property['account'] . ' (' . $property['id'] . ')' ); ?></option><?php endforeach; ?></select></label>
		<?php else : ?>
		<details class="csi-advanced"><summary><?php esc_html_e( 'Advanced: enter a Property ID manually', 'cro-buddy' ); ?></summary><label class="csi-field" for="csi-property-id"><?php esc_html_e( 'GA4 numeric Property ID', 'cro-buddy' ); ?><input id="csi-property-id" name="csi[property_id]" inputmode="numeric" pattern="[0-9]*" value="<?php echo esc_attr( $settings['property_id'] ); ?>"></label></details>
		<?php endif; ?>
		<label class="csi-field" for="csi-ga4-hostname"><?php esc_html_e( 'GA4 website hostname', 'cro-buddy' ); ?><input id="csi-ga4-hostname" name="csi[ga4_hostname]" value="<?php echo esc_attr( $settings['ga4_hostname'] ?? '' ); ?>" placeholder="shop.example.com"></label><p class="csi-help"><?php esc_html_e( 'Choose the website to report on when this property tracks several sites. Leave blank to include every hostname in the property.', 'cro-buddy' ); ?></p>
		<p class="csi-help" id="csi-local-tracking-status"><?php echo wp_kses_post( self::local_tracking_status( $settings ) ); ?></p>
		<label class="csi-checkbox" id="csi-local-tracking"><input type="checkbox" name="csi[local_tracking]" value="1" aria-describedby="csi-local-tracking-status" <?php checked( ! empty( $settings['local_tracking'] ) ); ?>><span><strong><?php esc_html_e( 'Enable local journey collection', 'cro-buddy' ); ?></strong><small><?php esc_html_e( 'Turn this on and click Save settings to collect new eligible journeys on this site. Live collection requires a consent integration that reports statistics permission.', 'cro-buddy' ); ?></small></span></label>
		<label class="csi-field" for="csi-consent-mode"><?php esc_html_e( 'Statistics consent', 'cro-buddy' ); ?><select id="csi-consent-mode" name="csi[consent_mode]"><option value="required" <?php selected( $settings['consent_mode'], 'required' ); ?>><?php esc_html_e( 'Require statistics consent', 'cro-buddy' ); ?></option><?php if ( Settings::is_test_environment() ) : ?><option value="test" <?php selected( $settings['consent_mode'], 'test' ); ?>><?php esc_html_e( 'Local/staging test mode', 'cro-buddy' ); ?></option><?php endif; ?></select></label><p class="csi-help"><?php esc_html_e( 'Test mode labels sessions as tests and does not send them to Google. Use consent-aware mode for real visitor testing.', 'cro-buddy' ); ?></p>
		<label class="csi-checkbox"><input type="checkbox" name="csi[exclude_admins]" value="1" <?php checked( ! empty( $settings['exclude_admins'] ) ); ?>><span><?php esc_html_e( 'Exclude logged-in administrators and shop managers', 'cro-buddy' ); ?></span></label>
		<label class="csi-field" for="csi-retention"><?php esc_html_e( 'Local event retention (days)', 'cro-buddy' ); ?><input type="number" id="csi-retention" name="csi[retention_days]" min="7" max="90" value="<?php echo esc_attr( (string) $settings['retention_days'] ); ?>"></label>
		<hr><label class="csi-checkbox"><input type="checkbox" name="csi[send_ga4]" value="1" <?php checked( ! empty( $settings['send_ga4'] ) ); ?>><span><strong><?php esc_html_e( 'Send supported events to GA4', 'cro-buddy' ); ?></strong><small><?php esc_html_e( 'Enable only if Insights should own this tracking. Existing tracking integrations can create duplicates.', 'cro-buddy' ); ?></small></span></label><label class="csi-field" for="csi-measurement-id"><?php esc_html_e( 'GA4 Measurement ID', 'cro-buddy' ); ?><input type="text" id="csi-measurement-id" name="csi[measurement_id]" value="<?php echo esc_attr( $settings['measurement_id'] ); ?>" placeholder="G-XXXXXXXXXX" pattern="G-[A-Za-z0-9]+"></label><p class="csi-help"><?php esc_html_e( 'A Measurement ID routes events to Google. Google authorization separately permits reading reports.', 'cro-buddy' ); ?></p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save settings', 'cro-buddy' ); ?></button></form></section></div>
		<?php
	}

	/** Render package status without changing Toolkit settings. @since 0.1.0 @return void */
	/** Render a safely escaped, scoped callout. @since 0.1.0 @param string $title Heading. @param string $message Body. @param string $label Optional action. @param string $url Optional URL. @param string $level Visual state. @return void */
	private static function callout( string $title, string $message, string $label = '', string $url = '', string $level = 'info' ): void {
		?><aside class="csi-callout csi-callout-<?php echo esc_attr( sanitize_html_class( $level ) ); ?>"><div><strong><?php echo esc_html( $title ); ?></strong><p><?php echo esc_html( $message ); ?></p></div><?php if ( $label && $url ) : ?><a class="button" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a><?php endif; ?></aside><?php
	}
}
