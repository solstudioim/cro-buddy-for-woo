<?php
/** CRO Buddy runtime; loaded only after the duplicate-install guard. */
defined( 'ABSPATH' ) || exit;

require_once CROBUDDY_PATH . 'includes/storefront-presentation.php';
require_once CROBUDDY_PATH . 'includes/query-cache.php';
require_once CROBUDDY_PATH . 'includes/checkout-extras.php';
require_once CROBUDDY_PATH . 'includes/checkout-content.php';
require_once CROBUDDY_PATH . 'includes/admin-settings.php';
require_once CROBUDDY_PATH . 'includes/reviews.php';
require_once CROBUDDY_PATH . 'includes/funnels.php';
require_once CROBUDDY_PATH . 'includes/experiments.php';
require_once CROBUDDY_PATH . 'includes/measurement.php';
require_once CROBUDDY_PATH . 'includes/journey-measurement.php';
require_once CROBUDDY_PATH . 'includes/advisor-digest.php';
require_once CROBUDDY_PATH . 'includes/legacy-migration.php';
require_once CROBUDDY_PATH . 'includes/offer-matching.php';

/** Declare compatibility for WooCommerce storage and checkout features used by this plugin. */
function crobuddy_declare_woocommerce_compatibility(): void {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CROBUDDY_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CROBUDDY_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'crobuddy_declare_woocommerce_compatibility' );


/**
 * Default plugin settings.
 *
 * @return array<string, mixed>
 */
function crobuddy_defaults(): array {
	return array(
		'promo_enabled'          => 1,
		'promo_text'             => __( 'Free shipping on qualifying orders', 'cro-buddy' ),
		'promo_code'             => '',
		'promo_background'       => '',
		'instant_search'         => 1,
		'category_navigation'    => 1,
		'checkout_trust'         => 1,
		'footer_policies'        => 1,
		'post_purchase_account'  => 1,
		'wishlist'               => 1,
		'sticky_cart'            => 1,
		'mobile_sticky_checkout'=> 1,
		'sale_percentage'        => 1,
		'recent_sales'           => 0,
		'social_proof_show_names'=> 0,
		'social_proof_days'      => 30,
		'offer_funnel'           => 0,
		'offer_placement'        => 'pre_checkout',
		'offer_source'           => 'manual',
		'offer_fallback'         => 'skip',
		'upsell_product_id'      => 0,
		'upsell_discount'        => 50,
		'upsell_countdown'       => 10,
		'downsell_product_id'    => 0,
		'downsell_discount'      => 70,
		'downsell_countdown'     => 10,
		'product_guidance'      => 1,
		'checkout_labels'       => 1,
		'stock_threshold'        => 5,
		'free_shipping_threshold'=> 75,
		'reassurance_one'        => __( 'Delivery details shown at checkout', 'cro-buddy' ),
		'reassurance_two'        => __( 'Returns policy available before purchase', 'cro-buddy' ),
		'reassurance_three'      => __( 'Support is available when you need it', 'cro-buddy' ),
	);
}

/**
 * Get merged settings.
 *
 * @return array<string, mixed>
 */
function crobuddy_settings(): array {
	return wp_parse_args( get_option( 'crobuddy_settings', array() ), crobuddy_defaults() );
}

/**
 * Seed defaults without overwriting existing choices.
 */
function crobuddy_activate_runtime(): void {
	crobuddy_import_legacy_options();
	add_option( 'crobuddy_settings', crobuddy_defaults() );
	crobuddy_register_offer_route();
	flush_rewrite_rules();
	update_option( 'crobuddy_version', CROBUDDY_VERSION );
}

/**
 * Flush the dedicated offer route when the plugin is deactivated.
 */
function crobuddy_deactivate(): void {
	if ( defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ) {
		wp_clear_scheduled_hook( 'csi_cleanup' );
	}
	wp_clear_scheduled_hook( 'crobuddy_daily_catalog_check' );
	wp_clear_scheduled_hook( 'crobuddy_daily_digest' );
	wp_clear_scheduled_hook( 'crobuddy_funnel_cleanup' );
	flush_rewrite_rules();
}
register_deactivation_hook( CROBUDDY_FILE, 'crobuddy_deactivate' );

/**
 * Flush rewrite rules once when an active install receives a route upgrade.
 */
function crobuddy_maybe_upgrade(): void {
	if ( CROBUDDY_VERSION === get_option( 'crobuddy_version' ) ) {
		return;
	}
	crobuddy_register_offer_route();
	flush_rewrite_rules();
	update_option( 'crobuddy_version', CROBUDDY_VERSION );
}
add_action( 'init', 'crobuddy_maybe_upgrade', 20 );

/**
 * Register the settings array.
 */
function crobuddy_register_settings(): void {
	register_setting(
		'crobuddy_settings_group',
		'crobuddy_settings',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'crobuddy_sanitize_settings',
			'default'           => crobuddy_defaults(),
		)
	);
}
add_action( 'admin_init', 'crobuddy_register_settings' );

/**
 * Match Settings API access to the capability used by this settings screen.
 *
 * @since 0.8.1
 * @return string Required capability.
 */
function crobuddy_settings_capability(): string {
	return 'manage_woocommerce';
}
add_filter( 'option_page_capability_crobuddy_settings_group', 'crobuddy_settings_capability' );

/**
 * Save only the offer-funnel switch, leaving product and placement choices intact.
 *
 * @since 0.8.1
 * @return void
 */
function crobuddy_ajax_set_offer_enabled(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'You cannot change these settings.', 'cro-buddy' ) ), 403 );
	}
	check_ajax_referer( 'crobuddy_set_offer_enabled', 'nonce' );
	$enabled = isset( $_POST['enabled'] ) && is_string( $_POST['enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) : null;
	if ( ! in_array( $enabled, array( '0', '1' ), true ) ) {
		wp_send_json_error( array( 'message' => __( 'Choose enabled or disabled.', 'cro-buddy' ) ), 400 );
	}
	$settings = crobuddy_settings();
	if ( '1' === $enabled ) {
		$automatic = 'manual' !== $settings['offer_source'] && in_array( $settings['offer_placement'], array( 'cart_inline', 'mini_cart' ), true );
		$issue = crobuddy_offer_product_issue( absint( $settings['upsell_product_id'] ?? 0 ), ! $automatic || 'manual' === $settings['offer_fallback'] );
		if ( '' === $issue ) { $issue = crobuddy_offer_product_issue( absint( $settings['downsell_product_id'] ?? 0 ) ); }
		if ( $issue ) { wp_send_json_error( array( 'message' => crobuddy_offer_product_issue_message( $issue ) ), 400 ); }
	}
	$settings['offer_funnel'] = (int) $enabled;
	update_option( 'crobuddy_settings', $settings );
	$saved = ! empty( crobuddy_settings()['offer_funnel'] );
	if ( $saved !== ( '1' === $enabled ) ) {
		wp_send_json_error( array( 'message' => __( 'The setting could not be saved. Please try again.', 'cro-buddy' ) ), 500 );
	}
	wp_send_json_success( array( 'enabled' => $saved ) );
}
add_action( 'wp_ajax_crobuddy_set_offer_enabled', 'crobuddy_ajax_set_offer_enabled' );

/**
 * Sanitize settings submitted through the Settings API.
 *
 * @param mixed $input Raw settings.
 * @return array<string, mixed>
 */
function crobuddy_sanitize_settings( $input ): array {
	$input    = crobuddy_scope_settings_input( is_array( $input ) ? $input : array() );
	$defaults = crobuddy_defaults();
	$output   = array();

	foreach ( array( 'promo_enabled', 'instant_search', 'category_navigation', 'checkout_trust', 'footer_policies', 'post_purchase_account', 'wishlist', 'sticky_cart', 'mobile_sticky_checkout', 'sale_percentage', 'recent_sales', 'social_proof_show_names', 'offer_funnel', 'product_guidance', 'checkout_labels' ) as $key ) {
		$output[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
	}

	$output['promo_text']              = sanitize_text_field( $input['promo_text'] ?? $defaults['promo_text'] );
	$output['promo_code']              = sanitize_text_field( $input['promo_code'] ?? '' );
	$output['promo_background']        = sanitize_hex_color( is_string( $input['promo_background'] ?? null ) ? $input['promo_background'] : '' ) ?: '';
	$output['stock_threshold']         = max( 0, min( 100, absint( $input['stock_threshold'] ?? $defaults['stock_threshold'] ) ) );
	$output['free_shipping_threshold'] = max( 0, (float) ( $input['free_shipping_threshold'] ?? $defaults['free_shipping_threshold'] ) );
	$output['social_proof_days']       = max( 1, min( 365, absint( $input['social_proof_days'] ?? $defaults['social_proof_days'] ) ) );
	$output['upsell_product_id']       = absint( $input['upsell_product_id'] ?? 0 );
	$output['upsell_discount']         = max( 0, min( 100, absint( $input['upsell_discount'] ?? $defaults['upsell_discount'] ) ) );
	$output['upsell_countdown']        = max( 0, min( 1440, absint( $input['upsell_countdown'] ?? $defaults['upsell_countdown'] ) ) );
	$output['downsell_product_id']     = absint( $input['downsell_product_id'] ?? 0 );
	$output['downsell_discount']       = max( 0, min( 100, absint( $input['downsell_discount'] ?? $defaults['downsell_discount'] ) ) );
	$output['downsell_countdown']      = max( 0, min( 1440, absint( $input['downsell_countdown'] ?? $defaults['downsell_countdown'] ) ) );
	$placement                         = sanitize_key( $input['offer_placement'] ?? $defaults['offer_placement'] );
	$output['offer_placement']         = in_array( $placement, array( 'pre_checkout', 'checkout_inline', 'post_purchase', 'cart_inline', 'mini_cart' ), true ) ? $placement : $defaults['offer_placement'];
	$source = is_string( $input['offer_source'] ?? null ) ? $input['offer_source'] : '';
	$output['offer_source'] = isset( crobuddy_offer_sources()[ $source ] ) ? $source : 'manual';
	$output['offer_fallback'] = 'manual' === ( $input['offer_fallback'] ?? '' ) ? 'manual' : 'skip';
	$output['reassurance_one']         = sanitize_text_field( $input['reassurance_one'] ?? $defaults['reassurance_one'] );
	$output['reassurance_two']         = sanitize_text_field( $input['reassurance_two'] ?? $defaults['reassurance_two'] );
	$output['reassurance_three']       = sanitize_text_field( $input['reassurance_three'] ?? $defaults['reassurance_three'] );

	return $output;
}

/** Return the heavier growth-arrow mark. WordPress recolors its fill for the admin theme. */
function crobuddy_admin_menu_icon_svg(): string {
	return '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24">'
		. '<g fill="#000" transform="translate(0 2)">'
		. '<path d="M3.78 17.28 9.28 11.78 7.72 10.22 2.22 15.72Z M7.78 11.83 11.78 15.33 13.22 13.67 9.22 10.17Z M13.32 15.23 21.82 5.73 20.18 4.27 11.68 13.77Z"/>'
		. '<circle cx="3" cy="16.5" r="1.1"/><circle cx="8.5" cy="11" r="1.1"/><circle cx="12.5" cy="14.5" r="1.1"/>'
		. '<path d="M15 3.9h6A1.1 1.1 0 0 1 22.1 5v6a1.1 1.1 0 0 1-2.2 0V6.1H15a1.1 1.1 0 0 1 0-2.2Z"/>'
		. '<rect x="3.1" y="4.1" width="5.8" height="1.8" rx=".9"/><rect x="5.1" y="2.1" width="1.8" height="5.8" rx=".9"/>'
		. '</g>'
		. '</svg>';
}

/** Register the CRO Buddy workspace next to the WooCommerce menus. */
function crobuddy_admin_menu(): void {
	add_menu_page(
		__( 'CRO Buddy', 'cro-buddy' ),
		__( 'CRO Buddy', 'cro-buddy' ),
		'manage_woocommerce',
		'cro-buddy',
		'crobuddy_render_settings_page',
		'data:image/svg+xml;base64,' . base64_encode( crobuddy_admin_menu_icon_svg() ),
		55.7
	);
}
add_action( 'admin_menu', 'crobuddy_admin_menu' );

/**
 * Load WooCommerce's product search control on this plugin's settings screen.
 *
 * @param string $hook_suffix Current admin page hook.
 */
function crobuddy_admin_assets( string $hook_suffix ): void {
	if ( 'toplevel_page_cro-buddy' !== $hook_suffix ) {
		return;
	}
	// Read-only workspace routes determine which controls are needed.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'improve';
	$dependencies = array();
	if ( in_array( $section, array( 'offers', 'privacy', 'experiments' ), true ) ) {
		wp_enqueue_style( 'woocommerce_admin_styles' );
		$dependencies[] = 'wc-enhanced-select';
	}
	if ( 'experiments' === $section ) {
		wp_enqueue_script( 'crobuddy-campaign-editor', CROBUDDY_URL . 'assets/campaign-editor.js', array( 'wc-enhanced-select' ), CROBUDDY_VERSION, true );
	}
	if ( 'storefront' === $section ) {
		wp_enqueue_style( 'wp-color-picker' );
		$dependencies[] = 'wp-color-picker';
	}
	wp_enqueue_style( 'crobuddy-admin-settings', CROBUDDY_URL . 'assets/admin-settings.css', array(), CROBUDDY_VERSION );
	wp_enqueue_style( 'crobuddy-admin-mockup', CROBUDDY_URL . 'assets/admin-mockup.css', array( 'crobuddy-admin-settings' ), CROBUDDY_VERSION );
	wp_enqueue_script( 'crobuddy-admin-settings', CROBUDDY_URL . 'assets/admin-settings.js', $dependencies, CROBUDDY_VERSION, true );
	if ( 'privacy' === $section ) {
		crobuddy_reviews_assets();
		wp_localize_script( 'crobuddy-admin-settings', 'crobuddyReviewBuilder', array(
			'url' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'crobuddy_preview_reviews' ),
			'loading' => __( 'Generating preview…', 'cro-buddy' ),
			'error' => __( 'Could not generate the preview. Check your selection and try again.', 'cro-buddy' ),
			'changed' => __( 'Selection changed. Generate a new shortcode and preview.', 'cro-buddy' ),
			'copied' => __( 'Shortcode copied.', 'cro-buddy' ),
			'copyHelp' => __( 'Select and copy the shortcode below.', 'cro-buddy' ),
		) );
	}
	if ( 'offers' !== $section ) {
		return;
	}
	wp_enqueue_script( 'crobuddy-admin-offer-toggle', CROBUDDY_URL . 'assets/admin-offer-toggle.js', array(), CROBUDDY_VERSION, true );
	wp_localize_script( 'crobuddy-admin-offer-toggle', 'crobuddyOfferToggle', array(
		'url'      => admin_url( 'admin-ajax.php' ),
		'nonce'    => wp_create_nonce( 'crobuddy_set_offer_enabled' ),
		'saving'   => __( 'Saving…', 'cro-buddy' ),
		'enabled'  => __( 'Enabled — saved.', 'cro-buddy' ),
		'disabled' => __( 'Disabled — saved.', 'cro-buddy' ),
		'error'    => __( 'Could not save. Please try again or use Save Changes.', 'cro-buddy' ),
	) );
}
add_action( 'admin_enqueue_scripts', 'crobuddy_admin_assets' );

/**
 * Output one checkbox settings row.
 *
 * @param string $key      Setting key.
 * @param string $label    Label.
 * @param array  $settings Current settings.
 */
function crobuddy_checkbox_row( string $key, string $label, array $settings ): void {
	?>
	<tr>
		<th scope="row"><label for="crobuddy-setting-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
		<td><label><input type="checkbox" id="crobuddy-setting-<?php echo esc_attr( $key ); ?>" name="crobuddy_settings[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $settings[ $key ] ) ); ?>> <?php esc_html_e( 'Enabled', 'cro-buddy' ); ?></label></td>
	</tr>
	<?php
}

/**
 * Return the static eligibility issue for a WooCommerce offer product.
 *
 * @param WC_Product|false $product Selected product, or false when missing.
 * @return string Stable issue code, or an empty string when eligible.
 */
function crobuddy_offer_product_issue_for_product( $product ): string {
	return crobuddy_presentation_offer_product_issue(
		(bool) $product,
		$product ? $product->get_type() : '',
		$product ? $product->get_status() : '',
		$product ? $product->is_visible() : false,
		$product ? $product->is_purchasable() : false,
		$product ? $product->is_in_stock() : false
	);
}

/**
 * Return an actionable admin message for an offer-product issue.
 *
 * @param string $issue Stable issue code.
 * @return string Localized message, or an empty string when eligible.
 */
function crobuddy_offer_product_issue_message( string $issue ): string {
	switch ( $issue ) {
		case 'not_selected':
			return __( 'Select a published, in-stock simple product before enabling offers.', 'cro-buddy' );
		case 'missing':
			return __( 'The selected product no longer exists. Select a different product.', 'cro-buddy' );
		case 'not_simple':
			return __( 'The selected product is not a simple product. Select a different simple product.', 'cro-buddy' );
		case 'not_published':
			return __( 'The selected product is not published. Publish it or select a different product.', 'cro-buddy' );
		case 'not_visible':
			return __( 'The selected product is hidden from the catalog. Make it visible or select a different product.', 'cro-buddy' );
		case 'not_purchasable':
			return __( 'The selected product cannot currently be purchased. Update it or select a different product.', 'cro-buddy' );
		case 'out_of_stock':
			return __( 'The selected product is out of stock. Restock it or select a different product.', 'cro-buddy' );
		default:
			return '';
	}
}

/**
 * Return the issue for one configured product ID.
 *
 * @param int  $product_id Selected product ID.
 * @param bool $required   Whether an empty selection is invalid.
 * @return string Stable issue code, or an empty string when eligible.
 */
function crobuddy_offer_product_issue( int $product_id, bool $required = false ): string {
	if ( 0 === $product_id ) {
		return $required ? 'not_selected' : '';
	}

	return crobuddy_offer_product_issue_for_product( wc_get_product( $product_id ) );
}

/**
 * Output a searchable simple-product setting.
 *
 * @param string $key      Setting key.
 * @param string $label    Field label.
 * @param array  $settings Current settings.
 * @param bool   $required Whether the offer requires a selection.
 */
function crobuddy_product_select_row( string $key, string $label, array $settings, bool $required = false ): void {
	$product_id = absint( $settings[ $key ] ?? 0 );
	$product    = $product_id ? wc_get_product( $product_id ) : false;
	$issue      = crobuddy_offer_product_issue( $product_id, $required );
	$warning_id = 'crobuddy-' . $key . '-warning';
	$help_id    = 'crobuddy-' . $key . '-help';
	?>
	<tr>
		<th scope="row"><label for="crobuddy-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
		<td>
			<select class="wc-product-search" id="crobuddy-<?php echo esc_attr( $key ); ?>" name="crobuddy_settings[<?php echo esc_attr( $key ); ?>]" style="width: 400px;" data-placeholder="<?php esc_attr_e( 'Search for a simple product…', 'cro-buddy' ); ?>" data-action="woocommerce_json_search_products" data-allow_clear="true" aria-describedby="<?php echo esc_attr( $help_id . ( $issue ? ' ' . $warning_id : '' ) ); ?>">
				<?php if ( $product ) : ?>
				<option value="<?php echo esc_attr( (string) $product_id ); ?>" selected><?php echo esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ); ?></option>
				<?php elseif ( $product_id ) : ?>
				<option value="<?php echo esc_attr( (string) $product_id ); ?>" selected><?php echo esc_html( sprintf( /* translators: %d: product ID. */ __( 'Product #%d (missing)', 'cro-buddy' ), $product_id ) ); ?></option>
				<?php endif; ?>
			</select>
			<p class="description" id="<?php echo esc_attr( $help_id ); ?>"><?php esc_html_e( 'Only a published, visible, purchasable, in-stock simple product can be offered.', 'cro-buddy' ); ?></p>
			<?php if ( $issue ) : ?>
				<p class="notice notice-error inline crobuddy-offer-product-warning" id="<?php echo esc_attr( $warning_id ); ?>"><strong><?php esc_html_e( 'Offer unavailable:', 'cro-buddy' ); ?></strong> <?php echo esc_html( crobuddy_offer_product_issue_message( $issue ) ); ?></p>
			<?php endif; ?>
		</td>
	</tr>
	<?php
}

/**
 * Render the Settings API form.
 */
function crobuddy_render_settings_page(): void {
	crobuddy_render_workspace();
}

/**
 * Return the runtime features relevant to the current route.
 *
 * The bundle remains cacheable while inactive features avoid observers, timers,
 * storage access, and DOM work on routes where they cannot render.
 *
 * @param array<string, mixed> $settings Plugin settings.
 * @return array<string, bool>
 */
function crobuddy_frontend_feature_flags(array $settings): array {
	$is_offer   = crobuddy_is_offer_page();
	$is_product = is_product();
	$is_cart    = is_cart();
	$is_checkout = is_checkout();
	$is_account = is_account_page();

	return array(
		'components'      => ( ! crobuddy_is_offer_page() && ! crobuddy_is_active_checkout() && ( ! empty( $settings['category_navigation'] ) || ! empty( $settings['footer_policies'] ) ) ) || ! empty( $settings['sale_percentage'] ) || ( ( $is_cart || crobuddy_is_active_checkout() ) && ! empty( $settings['mobile_sticky_checkout'] ) ),
		'promo'           => ! empty( $settings['promo_enabled'] ) && ! $is_offer && ! crobuddy_is_active_checkout(),
		'search'          => ! empty( $settings['instant_search'] ) && ! $is_offer && ! crobuddy_is_active_checkout(),
		'wishlist'        => ! empty( $settings['wishlist'] ) && ! $is_offer && ! crobuddy_is_active_checkout(),
		'countdowns'      => ( $is_product && ! empty( $settings['product_guidance'] ) ) || $is_offer,
		'product'         => $is_product && ! empty( $settings['sticky_cart'] ),
		'cart'            => ( $is_cart || crobuddy_is_active_checkout() ) && (float) $settings['free_shipping_threshold'] > 0,
		'checkout'        => crobuddy_is_active_checkout() && ! empty( $settings['checkout_labels'] ),
		'commerce'        => ( $is_cart || $is_checkout || $is_account || $is_offer ) && ( (float) $settings['free_shipping_threshold'] > 0 || ! empty( $settings['checkout_trust'] ) || ! empty( $settings['post_purchase_account'] ) || ! empty( $settings['offer_funnel'] ) ),
		'miniOffer'       => ! empty( $settings['offer_funnel'] ) && 'mini_cart' === $settings['offer_placement'] && ! $is_checkout && ! $is_offer,
		'offer'           => $is_offer || ( ! empty( $settings['offer_funnel'] ) && ( $is_cart || $is_checkout ) ),
		'recentPurchases' => ! empty( $settings['recent_sales'] ) && ! $is_offer && ! $is_cart && ! $is_checkout && ! $is_account,
	);
}

/**
 * Enqueue the small front-end bundle.
 */
function crobuddy_enqueue_assets(): void {
	if ( is_admin() || ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	$settings = crobuddy_settings();
	if ( ! in_array( true, crobuddy_frontend_feature_flags( $settings ), true ) ) {
		return;
	}
	$category = is_product_category() ? get_queried_object_id() : 0;
	wp_enqueue_style( 'crobuddy-toolkit', CROBUDDY_URL . 'assets/toolkit.css', array(), CROBUDDY_VERSION );
	wp_enqueue_script(
		'crobuddy-toolkit',
		CROBUDDY_URL . 'assets/toolkit.js',
		! empty( crobuddy_frontend_feature_flags( $settings )['miniOffer'] ) ? array( 'wc-blocks-checkout' ) : array(),
		CROBUDDY_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
	wp_localize_script(
		'crobuddy-toolkit',
		'crobuddyToolkit',
		array(
			'features'          => crobuddy_frontend_feature_flags( $settings ),
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'miniOfferUrl'      => WC_AJAX::get_endpoint( 'crobuddy_mini_offer' ),
			'offerRetry'        => __( 'The offer changed or could not be saved. Try again.', 'cro-buddy' ),
			'nonce'             => wp_create_nonce( 'crobuddy_search_products' ),
			'instantSearch'     => ! empty( $settings['instant_search'] ),
			'wishlist'          => ! empty( $settings['wishlist'] ),
			'freeShipping'      => (float) $settings['free_shipping_threshold'],
			'currencySymbol'    => get_woocommerce_currency_symbol(),
			'noResults'         => __( 'No matching products found.', 'cro-buddy' ),
			'searching'         => __( 'Searching…', 'cro-buddy' ),
			'addWishlist'       => __( 'Save to wishlist', 'cro-buddy' ),
			'removeWishlist'    => __( 'Remove from wishlist', 'cro-buddy' ),
			'copied'            => __( 'Copied', 'cro-buddy' ),
			'chooseOptions'     => __( 'Choose options', 'cro-buddy' ),
			'offerExpired'      => __( 'Offer expired', 'cro-buddy' ),
			'category'          => absint( $category ),
			'requiredLabel'     => __( 'Required', 'cro-buddy' ),
			'optionalLabel'     => __( 'Optional', 'cro-buddy' ),
			'daysLabel'         => __( 'Days', 'cro-buddy' ),
			'hoursLabel'        => __( 'Hours', 'cro-buddy' ),
			'minutesLabel'      => __( 'Minutes', 'cro-buddy' ),
			'secondsLabel'      => __( 'Seconds', 'cro-buddy' ),
			'cartUrl'           => wc_get_cart_url(),
			'addedToCart'       => __( 'Added to cart ✓', 'cro-buddy' ),
			'freeShippingReached' => __( 'You reached the configured free-shipping threshold.', 'cro-buddy' ),
			'freeShippingRemaining' => /* translators: %s: formatted remaining currency amount. */ __( 'Add %s more to reach the configured free-shipping threshold.', 'cro-buddy' ),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'crobuddy_enqueue_assets', 40 );

/**
 * Identify the normal checkout form without receipt, payment, or offer routes.
 *
 * @return bool
 */
function crobuddy_is_active_checkout(): bool {
	return is_checkout()
		&& ! is_wc_endpoint_url( 'order-received' )
		&& ! is_wc_endpoint_url( 'order-pay' )
		&& ! crobuddy_is_offer_page();
}

/**
 * Add the opt-in CSS scope for native mobile cart and checkout actions.
 *
 * @param string[] $classes Body classes.
 * @return string[]
 */
function crobuddy_body_classes( array $classes ): array {
	$settings = crobuddy_settings();
	if ( ! empty( $settings['mobile_sticky_checkout'] ) && ( is_cart() || crobuddy_is_active_checkout() ) ) {
		$classes[] = 'crobuddy-mobile-sticky-checkout-enabled';
	}
	return $classes;
}
add_filter( 'body_class', 'crobuddy_body_classes' );

/**
 * Choose the higher-contrast black/white foreground for a custom background.
 *
 * @param string $background Valid three- or six-digit hex color.
 * @return string Hex foreground color, or empty for an invalid background.
 */
function crobuddy_promo_text_color( string $background ): string {
	$background = sanitize_hex_color( $background );
	if ( ! $background ) {
		return '';
	}
	$hex = substr( $background, 1 );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	$linear = array();
	foreach ( str_split( $hex, 2 ) as $channel ) {
		$value = hexdec( $channel ) / 255;
		$linear[] = $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
	}
	$luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
	return 1.05 / ( $luminance + 0.05 ) >= ( $luminance + 0.05 ) / 0.05 ? '#ffffff' : '#000000';
}

/**
 * Render the configurable promotion strip.
 */
function crobuddy_promotion_strip(): void {
	$settings = crobuddy_settings();
	if ( crobuddy_is_offer_page() || crobuddy_is_active_checkout() ) {
		return;
	}
	$background = sanitize_hex_color( (string) $settings['promo_background'] );
	$custom_style = $background ? '--crobuddy-promo-background:' . $background . ';--crobuddy-promo-text:' . crobuddy_promo_text_color( $background ) . ';' : '';
	$promotion = ! empty( $settings['promo_enabled'] ) && '' !== trim( (string) $settings['promo_text'] );
	if ( ! $promotion ) {
		return;
	}
	?>
	<aside class="crobuddy-promo has-global-padding is-layout-constrained" style="<?php echo esc_attr( $custom_style ); ?>" aria-label="<?php esc_attr_e( 'Store promotion', 'cro-buddy' ); ?>">
		<div class="crobuddy-promo-inner alignwide">
		<span><?php echo esc_html( (string) $settings['promo_text'] ); ?></span>
		<?php if ( '' !== trim( (string) $settings['promo_code'] ) ) : ?>
		<button class="crobuddy-copy-code" type="button" data-code="<?php echo esc_attr( (string) $settings['promo_code'] ); ?>"><?php echo esc_html( (string) $settings['promo_code'] ); ?></button>
		<?php endif; ?>
		</div>
	</aside>
	<?php
}
add_action( 'wp_body_open', 'crobuddy_promotion_strip', 5 );

/**
 * Add wishlist access beside the parent's existing mini-cart control.
 *
 * @param string $html Native mini-cart markup.
 * @return string Native markup with an optional sibling utility link.
 */
function crobuddy_header_wishlist_link( string $html ): string {
	if ( empty( crobuddy_settings()['wishlist'] ) || crobuddy_is_offer_page() || crobuddy_is_active_checkout() ) {
		return $html;
	}
	$url = crobuddy_wishlist_url();
	if ( ! $url ) {
		return $html;
	}
	$link = '<a class="crobuddy-wishlist-link crobuddy-header-wishlist" href="' . esc_url( $url ) . '"><span aria-hidden="true">♡</span><span class="screen-reader-text">' . esc_html__( 'Wishlist', 'cro-buddy' ) . '</span> (<span class="crobuddy-wishlist-count">0</span>)</a>';
	return $link . $html;
}
add_filter( 'render_block_woocommerce/mini-cart', 'crobuddy_header_wishlist_link' );

/**
 * Expose the top-level product taxonomy without requiring menu editing.
 */
function crobuddy_category_navigation(): void {
	$settings = crobuddy_settings();
	if ( crobuddy_is_offer_page() || crobuddy_is_active_checkout() || empty( $settings['category_navigation'] ) ) {
		return;
	}
	$default_category = absint( get_option( 'default_product_cat' ) );
	$categories = get_terms( crobuddy_presentation_category_query_args( $default_category ) );
	if ( is_wp_error( $categories ) || ! $categories ) {
		return;
	}
	$categories = array_slice( array_values( array_filter( $categories, static function ( $category ) use ( $default_category ) { return (int) $category->term_id !== $default_category; } ) ), 0, 8 );
	if ( ! $categories ) { return; }
	?>
	<div class="crobuddy-category-container has-global-padding is-layout-constrained">
	<nav class="crobuddy-category-nav alignwide" aria-label="<?php esc_attr_e( 'Shop categories', 'cro-buddy' ); ?>">
		<strong><?php esc_html_e( 'Shop categories', 'cro-buddy' ); ?></strong>
		<a href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>"><?php esc_html_e( 'All products', 'cro-buddy' ); ?></a>
		<?php foreach ( $categories as $category ) : ?>
		<a href="<?php echo esc_url( get_term_link( $category ) ); ?>" <?php echo is_product_category( $category->slug ) ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $category->name ); ?></a>
		<?php endforeach; ?>
	</nav>
	</div>
	<?php
}

/** Append discovery links below a native header without replacing its blocks. */
function crobuddy_categories_after_header( string $html, array $block ): string {
	$attrs = $block['attrs'] ?? array();
	if ( 'header' !== ( $attrs['slug'] ?? '' ) && 'header' !== ( $attrs['area'] ?? '' ) && 'header' !== ( $attrs['tagName'] ?? '' ) ) {
		return $html;
	}
	ob_start();
	crobuddy_category_navigation();
	return $html . ob_get_clean();
}
add_filter( 'render_block_core/template-part', 'crobuddy_categories_after_header', 10, 2 );

/**
 * Keep one discreet support path in the enclosed checkout header.
 */
function crobuddy_checkout_help_link(): void {
	if ( empty( crobuddy_settings()['checkout_trust'] ) ) { return; }
	$contact = get_page_by_path( 'contact' );
	$url     = $contact instanceof WP_Post ? get_permalink( $contact ) : '';
	$url     = crobuddy_presentation_checkout_help_url(
		crobuddy_is_active_checkout(),
		$contact instanceof WP_Post ? $contact->post_status : '',
		is_string( $url ) ? $url : ''
	);

	if ( '' === $url ) {
		return;
	}

	printf(
		'<a class="crobuddy-checkout-help" href="%1$s">%2$s</a>',
		esc_url( $url ),
		esc_html__( 'Need help?', 'cro-buddy' )
	);
}
add_action( 'wp_body_open', 'crobuddy_checkout_help_link', 7 );

/**
 * Search published WooCommerce products.
 */
function crobuddy_search_products(): void {
	check_ajax_referer( 'crobuddy_search_products', 'nonce' );
	$term        = sanitize_text_field( wp_unslash( $_GET['term'] ?? '' ) );
	$category_id = absint( $_GET['category'] ?? 0 );

	if ( strlen( $term ) < 2 || strlen( $term ) > 128 ) {
		wp_send_json_success( array() );
	}

	$args = array(
			'post_type'              => 'product',
			'post_status'            => 'publish',
			's'                      => $term,
			'posts_per_page'         => 6,
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
	);
	if ( $category_id && term_exists( $category_id, 'product_cat' ) ) {
		// Indexed taxonomy filtering is required; WP_Query caches this bounded, no-count query.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$args['tax_query'] = array( array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $category_id ) );
	}
	$query = new WP_Query( $args );
	$posts = $query->posts;

	// SKU searches are intentionally bounded and merged with normal title/content results.
	$sku_posts = crobuddy_sku_search_posts( $args, $term );
	$posts = array_slice( array_values( array_reduce( array_merge( $posts, $sku_posts ), static function ( array $carry, WP_Post $post ): array { $carry[ $post->ID ] = $post; return $carry; }, array() ) ), 0, 6 );

	// A small typo fallback helps short catalog searches without adding a full search index.
	if ( ! $posts ) {
		$fallback = wc_get_products( array( 'status' => 'publish', 'limit' => 80, 'category' => $category_id ? array( get_term_field( 'slug', $category_id, 'product_cat' ) ) : array(), 'return' => 'objects' ) );
		foreach ( $fallback as $candidate ) {
			$name = strtolower( remove_accents( $candidate->get_name() ) );
			$needle = strtolower( remove_accents( $term ) );
			$words = preg_split( '/\s+/', $name ) ?: array();
			$close = array_filter( $words, static function ( string $word ) use ( $needle ): bool { return levenshtein( $needle, $word ) <= ( strlen( $needle ) > 5 ? 2 : 1 ); } );
			if ( $close || preg_match( '/\b' . preg_quote( $needle, '/' ) . '/i', $name ) ) {
				$posts[] = get_post( $candidate->get_id() );
			}
			if ( count( $posts ) >= 6 ) {
				break;
			}
		}
	}

	$items = array();
	foreach ( $posts as $post ) {
		$product = wc_get_product( $post->ID );
		if ( ! $product || ! $product->is_visible() ) {
			continue;
		}
		$items[] = array(
			'id'    => $product->get_id(),
			'name'  => $product->get_name(),
			'url'   => $product->get_permalink(),
			'image' => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src( 'woocommerce_thumbnail' ),
			'price' => wp_kses_post( $product->get_price_html() ),
			'sku'   => $product->get_sku(),
		);
	}

	wp_send_json_success( $items );
}
add_action( 'wp_ajax_crobuddy_search_products', 'crobuddy_search_products' );
add_action( 'wp_ajax_nopriv_crobuddy_search_products', 'crobuddy_search_products' );

/**
 * Calculate an honest discount percentage.
 *
 * @param WC_Product $product Product object.
 * @return int
 */
function crobuddy_discount_percentage( WC_Product $product ): int {
	$regular = (float) $product->get_regular_price();
	$sale    = (float) $product->get_sale_price();
	return crobuddy_presentation_discount_percentage( $regular, $sale, $product->is_on_sale() );
}

/**
 * Add calculated badges to Woo product sale badge blocks.
 *
 * @param string $content Rendered block.
 * @param array  $block   Parsed block.
 * @return string
 */
function crobuddy_filter_sale_badge_block( string $content, array $block ): string {
	$settings = crobuddy_settings();
	if ( empty( $settings['sale_percentage'] ) || 'woocommerce/product-sale-badge' !== ( $block['blockName'] ?? '' ) ) {
		return $content;
	}
	global $product;
	if ( ! $product instanceof WC_Product ) {
		return $content;
	}
	$percentage = crobuddy_discount_percentage( $product );
	if ( $percentage < 1 ) {
		return $content;
	}
	return crobuddy_presentation_sale_badge_html( $percentage, /* translators: %d: discount percentage. */ __( 'Save %d%%', 'cro-buddy' ) );
}
add_filter( 'render_block', 'crobuddy_filter_sale_badge_block', 10, 2 );

/**
 * Remove only native stock text replaced by the toolkit's factual warning.
 *
 * @param string     $html    Native availability markup.
 * @param WC_Product $product Product object.
 * @return string
 */
function crobuddy_coordinate_product_stock_message( string $html, WC_Product $product ): string {
	if ( ! is_product() || empty( crobuddy_settings()['product_guidance'] ) ) {
		return $html;
	}

	$settings = crobuddy_settings();
	$stock    = $product->managing_stock() ? $product->get_stock_quantity() : null;
	$suppress = crobuddy_presentation_suppresses_native_stock(
		$product->managing_stock(),
		null === $stock ? null : (int) $stock,
		(int) $settings['stock_threshold'],
		$product->is_in_stock(),
		$product->is_on_backorder( 1 )
	);

	return $suppress ? '' : $html;
}
add_filter( 'woocommerce_get_stock_html', 'crobuddy_coordinate_product_stock_message', 10, 2 );

/**
 * Coordinate WooCommerce's block stock indicator with the toolkit warning.
 *
 * @param string               $content Rendered block markup.
 * @param array<string, mixed> $block   Parsed block.
 * @return string
 */
function crobuddy_filter_stock_indicator_block( string $content, array $block ): string {
	if ( empty( crobuddy_settings()['product_guidance'] ) || ! is_product() || 'woocommerce/product-stock-indicator' !== ( $block['blockName'] ?? '' ) ) {
		return $content;
	}

	global $product;
	if ( ! $product instanceof WC_Product ) {
		return $content;
	}

	$settings = crobuddy_settings();
	$stock    = $product->managing_stock() ? $product->get_stock_quantity() : null;
	$suppress = crobuddy_presentation_suppresses_native_stock(
		$product->managing_stock(),
		null === $stock ? null : (int) $stock,
		(int) $settings['stock_threshold'],
		$product->is_in_stock(),
		$product->is_on_backorder( 1 )
	);

	return crobuddy_presentation_filter_stock_block( $content, (string) $block['blockName'], $suppress );
}
add_filter( 'render_block', 'crobuddy_filter_stock_indicator_block', 9, 2 );

/**
 * Build the product conversion panel from real product data.
 *
 * @param WC_Product $product Product object.
 * @return string
 */
function crobuddy_product_panel( WC_Product $product ): string {
	$settings = crobuddy_settings();
	$guidance = ! empty( $settings['product_guidance'] );
	if ( ! $guidance && empty( $settings['wishlist'] ) ) { return ''; }
	$stock    = $guidance && $product->managing_stock() ? $product->get_stock_quantity() : null;
	$sale_end = $guidance ? $product->get_date_on_sale_to() : false;
	$reviews  = $guidance ? (int) $product->get_review_count() : 0;
	// A numeric rating sort is necessary for the featured review; the candidate ID is cached.
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	$featured = $reviews ? crobuddy_review_candidates( array( 'post_id' => $product->get_id(), 'status' => 'approve', 'type' => 'review', 'number' => 1, 'orderby' => 'meta_value_num', 'meta_key' => 'rating', 'order' => 'DESC' ) ) : array();
	$photo_credits = array();
	foreach ( $product->get_gallery_image_ids() as $attachment_id ) {
		$source_url = (string) get_post_meta( $attachment_id, '_crobuddy_media_source_url', true );
		if ( ! $source_url ) {
			continue;
		}
		$photo_credits[] = array(
			'title'       => get_the_title( $attachment_id ),
			'creator'     => (string) get_post_meta( $attachment_id, '_crobuddy_media_creator', true ),
			'license'     => (string) get_post_meta( $attachment_id, '_crobuddy_media_license', true ),
			'license_url' => (string) get_post_meta( $attachment_id, '_crobuddy_media_license_url', true ),
			'source_url'  => $source_url,
		);
	}

	ob_start();
	?>
	<section class="crobuddy-buy-box" data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>">
		<?php if ( $reviews ) : ?>
		<a class="crobuddy-review-summary" href="#reviews" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: average product rating, 2: number of reviews. */ _n( 'Rated %1$s out of 5 from %2$d review', 'Rated %1$s out of 5 from %2$d reviews', $reviews, 'cro-buddy' ), $product->get_average_rating(), $reviews ) ); ?>">
			<span aria-hidden="true">★★★★★</span> <strong><?php echo esc_html( $product->get_average_rating() ); ?>/5</strong> · <?php echo esc_html( sprintf( /* translators: %d: number of product reviews. */ _n( '%d review', '%d reviews', $reviews, 'cro-buddy' ), $reviews ) ); ?>
		</a>
		<?php endif; ?>
		<?php if ( null !== $stock && $stock > 0 && $stock <= (int) $settings['stock_threshold'] ) : ?>
		<p class="crobuddy-stock"><span aria-hidden="true">●</span> <?php echo esc_html( sprintf( /* translators: %d: remaining stock quantity. */ _n( 'Only %d item left in stock', 'Only %d items left in stock', $stock, 'cro-buddy' ), $stock ) ); ?></p>
		<?php endif; ?>
		<?php if ( $sale_end && $sale_end->getTimestamp() > time() ) : ?>
		<p class="crobuddy-countdown" data-end="<?php echo esc_attr( gmdate( 'c', $sale_end->getTimestamp() ) ); ?>"><span><?php esc_html_e( 'Scheduled offer ends in', 'cro-buddy' ); ?></span> <strong data-countdown role="timer"></strong></p>
		<?php endif; ?>
		<?php if ( ! empty( $settings['wishlist'] ) ) : ?>
		<button class="crobuddy-wishlist-button wp-element-button" type="button" data-product="<?php echo esc_attr( (string) $product->get_id() ); ?>" data-title="<?php echo esc_attr( $product->get_name() ); ?>" data-url="<?php echo esc_url( $product->get_permalink() ); ?>" data-image="<?php echo esc_url( wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src( 'woocommerce_thumbnail' ) ); ?>" data-price="<?php echo esc_attr( wp_strip_all_tags( $product->get_price_html() ) ); ?>" aria-pressed="false">♡ <span><?php esc_html_e( 'Save to wishlist', 'cro-buddy' ); ?></span></button>
		<?php endif; ?>
		<?php if ( $guidance ) : ?>
		<ul class="crobuddy-reassurance" aria-label="<?php esc_attr_e( 'Purchase information', 'cro-buddy' ); ?>">
			<li><?php echo esc_html( (string) $settings['reassurance_one'] ); ?></li>
			<li><?php echo esc_html( (string) $settings['reassurance_two'] ); ?></li>
			<li><?php echo esc_html( (string) $settings['reassurance_three'] ); ?></li>
		</ul>
		<?php endif; ?>
		<?php if ( $featured ) : ?>
		<blockquote class="crobuddy-featured-review"><p>“<?php echo esc_html( wp_trim_words( $featured[0]->comment_content, 24 ) ); ?>”</p><cite><?php echo esc_html( $featured[0]->comment_author ); ?> · <?php esc_html_e( 'approved review', 'cro-buddy' ); ?></cite></blockquote>
		<?php endif; ?>
		<?php if ( $photo_credits ) : ?>
		<details class="crobuddy-photo-credits">
			<summary><?php esc_html_e( 'Gallery photo credits', 'cro-buddy' ); ?></summary>
			<ul>
			<?php foreach ( $photo_credits as $credit ) : ?>
				<li><a href="<?php echo esc_url( $credit['source_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $credit['title'] ); ?></a> — <?php echo esc_html( $credit['creator'] ); ?>, <?php if ( $credit['license_url'] ) : ?><a href="<?php echo esc_url( $credit['license_url'] ); ?>" target="_blank" rel="license noopener"><?php echo esc_html( $credit['license'] ); ?></a><?php else : ?><?php echo esc_html( $credit['license'] ); ?><?php endif; ?></li>
			<?php endforeach; ?>
			</ul>
		</details>
		<?php endif; ?>
	</section>
	<?php
	return (string) ob_get_clean();
}

/**
 * Append the panel to the single-product add-to-cart block.
 *
 * @param string $content Rendered block.
 * @param array  $block   Parsed block.
 * @return string
 */
function crobuddy_filter_add_to_cart_block( string $content, array $block ): string {
	if ( 'woocommerce/add-to-cart-with-options' !== ( $block['blockName'] ?? '' ) || ! is_product() ) {
		return $content;
	}
	global $product;
	return $product instanceof WC_Product ? $content . crobuddy_product_panel( $product ) : $content;
}
add_filter( 'render_block', 'crobuddy_filter_add_to_cart_block', 20, 2 );

/**
 * Return recent purchases backed by real WooCommerce orders.
 *
 * Customer first names are omitted unless the merchant explicitly enables them.
 *
 * @param array<string, mixed> $settings Plugin settings.
 * @return array<int, array<string, string>>
 */
function crobuddy_recent_purchase_events( array $settings ): array {
	$days       = max( 1, min( 365, (int) $settings['social_proof_days'] ) );
	$show_names = ! empty( $settings['social_proof_show_names'] );
	$cache_key  = 'crobuddy_recent_purchases_' . $days . '_' . ( $show_names ? 'names' : 'anonymous' );
	$cached     = get_transient( $cache_key );

	if ( is_array( $cached ) ) {
		return $cached;
	}

	$orders = wc_get_orders(
		array(
			'status'       => array( 'wc-processing', 'wc-completed' ),
			'limit'        => 12,
			'orderby'      => 'date',
			'order'        => 'DESC',
			'date_created' => '>' . ( time() - ( $days * DAY_IN_SECONDS ) ),
		)
	);
	$events = array();

	foreach ( $orders as $order ) {
		if ( ! $order instanceof WC_Order || $order->get_meta( \CROBuddy\Experiments::QA_META, true ) ) {
			continue;
		}
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			if ( ! $product || ! $product->is_visible() ) {
				continue;
			}
			$first_name = trim( $order->get_billing_first_name() );
			$events[]   = array(
				'name'  => $show_names && '' !== $first_name ? $first_name : __( 'Someone', 'cro-buddy' ),
				'title' => $product->get_name(),
				'url'   => $product->get_permalink(),
				'image' => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src( 'woocommerce_thumbnail' ),
				'time'  => human_time_diff( $order->get_date_created()->getTimestamp(), time() ) . ' ' . __( 'ago', 'cro-buddy' ),
			);
			break;
		}
		if ( count( $events ) >= 8 ) {
			break;
		}
	}

	set_transient( $cache_key, $events, 15 * MINUTE_IN_SECONDS );
	return $events;
}

/**
 * Register the distraction-free offer page route.
 */
function crobuddy_register_offer_route(): void {
	add_rewrite_rule( '^cro-buddy-offer/?$', 'index.php?crobuddy_offer_page=1', 'top' );
}
add_action( 'init', 'crobuddy_register_offer_route' );

/**
 * Register the offer-page query variable.
 *
 * @param string[] $vars Public query variables.
 * @return string[]
 */
function crobuddy_offer_query_vars( array $vars ): array {
	$vars[] = 'crobuddy_offer_page';
	return $vars;
}
add_filter( 'query_vars', 'crobuddy_offer_query_vars' );

/**
 * Determine whether the current request is the offer page.
 */
function crobuddy_is_offer_page(): bool {
	return '1' === (string) get_query_var( 'crobuddy_offer_page' );
}

/**
 * Use the plugin's standalone offer template.
 *
 * @param string $template Resolved WordPress template.
 * @return string
 */
function crobuddy_offer_template( string $template ): string {
	return crobuddy_is_offer_page() ? CROBUDDY_PATH . 'templates/offer-funnel.php' : $template;
}
add_filter( 'template_include', 'crobuddy_offer_template', 99 );

/**
 * Give the virtual offer route a useful browser title.
 *
 * @param string $title Existing document title.
 * @return string
 */
function crobuddy_offer_document_title( string $title ): string {
	return crobuddy_is_offer_page() ? __( 'Special checkout offer', 'cro-buddy' ) : $title;
}
add_filter( 'pre_get_document_title', 'crobuddy_offer_document_title' );

/**
 * Return the configured product when it is eligible for this cart.
 *
 * @param string               $step     upsell or downsell.
 * @param array<string, mixed> $settings Plugin settings.
 * @return WC_Product|null
 */
function crobuddy_offer_product( string $step, array $settings ): ?WC_Product {
	$product_id = absint( $settings[ $step . '_product_id' ] ?? 0 );
	$product    = $product_id ? wc_get_product( $product_id ) : false;
	if ( crobuddy_offer_product_issue_for_product( $product ) ) {
		return null;
	}
	if ( WC()->cart ) {
		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( (int) $cart_item['product_id'] === $product_id ) {
				return null;
			}
		}
	}
	return $product;
}

/** Keep a campaign request scoped even if its session or cart no longer matches. */
function crobuddy_requested_funnel_run(): string {
	// Read-only routing marker. The cart and WooCommerce session still authorize the run.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$value = isset( $_GET['crobuddy_run'] ) && is_string( $_GET['crobuddy_run'] ) ? wp_unslash( $_GET['crobuddy_run'] ) : '';
	return preg_match( '/^[a-f0-9]{64}$/D', $value ) ? $value : '';
}

function crobuddy_campaign_checkout_url( string $run ): string {
	return $run ? add_query_arg( 'crobuddy_run', $run, wc_get_checkout_url() ) : wc_get_checkout_url();
}

function crobuddy_offer_decision_nonce_action( string $step, WC_Product $product, string $run ): string {
	return 'crobuddy_offer_' . $step . '_' . $product->get_id() . '_' . $run;
}

/**
 * Build the offer page URL for a funnel step.
 *
 * @param string        $step         upsell or downsell.
 * @param string        $context      pre_checkout or post_purchase.
 * @param WC_Order|null $source_order Completed source order for post-purchase offers.
 * @return string
 */
function crobuddy_offer_url( string $step, string $context = 'pre_checkout', ?WC_Order $source_order = null, string $run = '' ): string {
	$args = array( 'step' => $step );
	if ( $run ) {
		$args['crobuddy_run'] = $run;
	}
	if ( 'post_purchase' === $context && $source_order ) {
		$args['context']  = 'post_purchase';
		$args['order_id'] = $source_order->get_id();
		$args['key']      = $source_order->get_order_key();
	}
	return add_query_arg( $args, home_url( '/cro-buddy-offer/' ) );
}

/**
 * Validate a completed order referenced by a post-purchase offer URL.
 *
 * @return WC_Order|null
 */
function crobuddy_post_purchase_source_order(): ?WC_Order {
	// Read-only order-key lookup; mutations separately verify the offer POST nonce.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	$order_id = absint( $_GET['order_id'] ?? get_query_var( 'order-received' ) );
	$key      = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$order    = $order_id ? wc_get_order( $order_id ) : false;
	if ( ! $order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) || ! $order->is_paid() || ! $order->get_date_paid() ) {
		return null;
	}
	return $order;
}

/** Read funnel attribution from the order after WooCommerce clears its cart. */
function crobuddy_order_has_custom_funnel( WC_Order $order ): bool {
	$legacy_run = $order->get_meta( '_pot_funnel_run' );
	if ( is_string( $legacy_run ) && preg_match( '/^[a-f0-9]{64}$/D', $legacy_run ) ) {
		return true;
	}
	foreach ( $order->get_items() as $item ) {
		$id = $item->get_meta( '_crobuddy_funnel_id' );
		if ( \CROBuddy\Funnels::valid_id( $id ) || 'yes' === $item->get_meta( '_crobuddy_legacy_funnel_scoped' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * End the funnel and proceed to checkout.
 *
 * Post-purchase acceptance always creates a separate follow-up order.
 *
 * @param string        $context      pre_checkout or post_purchase.
 * @param WC_Order|null $source_order Completed source order.
 */
function crobuddy_finish_offer_funnel( string $context = 'pre_checkout', ?WC_Order $source_order = null, string $run = '' ): void {
	if ( WC()->session ) {
		WC()->session->__unset( 'crobuddy_offer_expiry_upsell' );
		WC()->session->__unset( 'crobuddy_offer_expiry_downsell' );
		if ( 'post_purchase' === $context && $source_order ) {
			WC()->session->set( 'crobuddy_post_purchase_parent_order', $source_order->get_id() );
		} else {
			WC()->session->set( 'crobuddy_offer_funnel_complete', 1 );
		}
	}
	wp_safe_redirect( crobuddy_campaign_checkout_url( $run ) );
	exit;
}

/**
 * Move to the next step after a rejection or expiry.
 *
 * @param string               $step     Current step.
 * @param array<string, mixed> $settings Plugin settings.
 * @param string               $context  pre_checkout or post_purchase.
 * @param WC_Order|null        $source_order Completed source order.
 */
function crobuddy_reject_offer( string $step, array $settings, string $context = 'pre_checkout', ?WC_Order $source_order = null ): void {
	if ( WC()->session ) {
		WC()->session->__unset( 'crobuddy_offer_expiry_' . $step );
	}
	if ( 'upsell' === $step && crobuddy_offer_product( 'downsell', $settings ) ) {
		wp_safe_redirect( crobuddy_offer_url( 'downsell', $context, $source_order, $settings['funnel_run'] ?? '' ) );
		exit;
	}
	if ( 'post_purchase' === $context && $source_order ) {
		wp_safe_redirect( $source_order->get_checkout_order_received_url() );
		exit;
	}
	crobuddy_finish_offer_funnel( $context, $source_order, $settings['funnel_run'] ?? '' );
}

/**
 * Return a session-persistent countdown expiry for an offer.
 *
 * @param string     $step    Current funnel step.
 * @param WC_Product $product Offered product.
 * @param int        $minutes Configured duration.
 * @return int Unix timestamp, or 0 when countdown is disabled.
 */
function crobuddy_offer_expiry( string $step, WC_Product $product, int $minutes ): int {
	if ( $minutes < 1 || ! WC()->session ) {
		return 0;
	}
	$key    = 'crobuddy_offer_expiry_' . $step;
	$stored = WC()->session->get( $key );
	if ( ! is_array( $stored ) || (int) ( $stored['product_id'] ?? 0 ) !== $product->get_id() ) {
		$stored = array(
			'product_id' => $product->get_id(),
			'expires'    => time() + ( $minutes * MINUTE_IN_SECONDS ),
		);
		WC()->session->set( $key, $stored );
	}
	return (int) $stored['expires'];
}

/**
 * Scope offer decisions to the current cart and configured offer, for all shoppers.
 *
 * Old unscoped completion flags cannot establish that the present offer was seen.
 * Offer/add-on lines are excluded so accepting an extra never restarts the funnel.
 *
 * @param array<string, mixed> $settings Current settings.
 */
function crobuddy_sync_offer_session( array $settings ): void {
	if ( ! WC()->session || ! WC()->cart ) {
		return;
	}
	$cart = array();
	foreach ( WC()->cart->get_cart() as $key => $item ) {
		if ( ! empty( $item['crobuddy_offer_step'] ) || ! empty( $item['crobuddy_checkout_upsell'] ) ) {
			continue;
		}
		$cart[ $key ] = array( (int) $item['product_id'], (int) ( $item['variation_id'] ?? 0 ), (float) $item['quantity'] );
	}
	ksort( $cart );
	$config = array_intersect_key( $settings, array_flip( array( 'funnel_run', 'offer_placement', 'upsell_product_id', 'upsell_discount', 'upsell_countdown', 'downsell_product_id', 'downsell_discount', 'downsell_countdown' ) ) );
	ksort( $config );
	$context = hash( 'sha256', wp_json_encode( array( $cart, $config ) ) );
	if ( WC()->session->get( 'crobuddy_offer_context' ) !== $context ) {
		foreach ( array( 'crobuddy_offer_funnel_complete', 'crobuddy_inline_offer_stage', 'crobuddy_offer_expiry_upsell', 'crobuddy_offer_expiry_downsell' ) as $key ) {
			WC()->session->__unset( $key );
		}
		WC()->session->set( 'crobuddy_offer_context', $context );
	}
}

/** Limit funnel-specific offers to the cart run that selected them. */
function crobuddy_effective_offer_settings(): array {
	$settings = crobuddy_settings();
	$run = \CROBuddy\Funnels::active();
	$requested = crobuddy_requested_funnel_run();
	if ( $requested && ( ! $run || $requested !== $run['run_key'] ) ) {
		$settings['offer_funnel'] = 0;
		return $settings;
	}
	if ( ! $run ) {
		if ( \CROBuddy\Funnels::has_funnel_cart() ) {
			$settings['offer_funnel'] = 0;
			return $settings;
		}
		if ( ! empty( $settings['offer_funnel'] ) && 'manual' !== $settings['offer_source'] &&
			in_array( $settings['offer_placement'], array( 'cart_inline', 'mini_cart' ), true ) && WC()->cart ) {
			$basket = array();
			foreach ( WC()->cart->get_cart() as $item ) {
				if ( empty( $item['crobuddy_offer_step'] ) && empty( $item['crobuddy_checkout_upsell'] ) ) {
					$basket[] = (int) $item['product_id'];
				}
			}
			$offer = crobuddy_select_offer( $basket, $settings );
			$settings['upsell_product_id'] = $offer['id'];
			if ( ! $offer['id'] ) {
				$settings['offer_funnel'] = 0;
			} elseif ( $offer['id'] === (int) $settings['downsell_product_id'] ) {
				$settings['downsell_product_id'] = 0;
			}
		}
		return $settings;
	}
	$definition = \CROBuddy\Funnels::definition( $run['funnel_id'] );
	$valid = $definition && 'published' === $definition['status'] && (int) $definition['revision'] === (int) $run['revision'];
	if ( $valid ) {
		$definition = array_replace( $definition, \CROBuddy\Experiments::offer_variant( $run ) );
	}
	$settings['offer_placement'] = 'pre_checkout';
	$settings['offer_funnel'] = $valid && ! is_wc_endpoint_url( 'order-received' ) && ! empty( $definition['upsell_product_id'] );
	$settings['funnel_run'] = $run['run_key'];
	foreach ( array( 'upsell', 'downsell' ) as $step ) {
		$settings[ $step . '_product_id' ] = $valid ? (int) ( $definition[ $step . '_product_id' ] ?? 0 ) : 0;
		$settings[ $step . '_discount' ] = $valid ? max( 0, min( 100, (int) ( $definition[ $step . '_discount' ] ?? 0 ) ) ) : 0;
		$settings[ $step . '_countdown' ] = 0;
	}
	return $settings;
}

/**
 * Intercept checkout and process offer-page decisions.
 */
function crobuddy_handle_offer_funnel(): void {
	if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! class_exists( 'WooCommerce' ) || ! WC()->cart || ! WC()->session ) {
		return;
	}

	$settings = crobuddy_effective_offer_settings();
	$requested = crobuddy_requested_funnel_run();
	if ( $requested || crobuddy_is_offer_page() ) {
		nocache_headers();
	}
	if ( empty( $settings['offer_funnel'] ) ) {
		if ( $requested && crobuddy_is_offer_page() ) {
			wp_safe_redirect( crobuddy_campaign_checkout_url( $requested ) );
			exit;
		}
		return;
	}
	$run = $settings['funnel_run'] ?? '';

	$placement = (string) $settings['offer_placement'];
	if ( ( 'cart_inline' === $placement && is_cart() ) || ( in_array( $placement, array( 'pre_checkout', 'checkout_inline' ), true ) && ( crobuddy_is_active_checkout() || crobuddy_is_offer_page() ) ) ) {
		crobuddy_sync_offer_session( $settings );
	}
	if ( 'pre_checkout' === $placement && is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && ! is_checkout_pay_page() && ! WC()->cart->is_empty() ) {
		if ( WC()->session->get( 'crobuddy_offer_funnel_complete' ) ) {
			return;
		}
		if ( crobuddy_offer_product( 'upsell', $settings ) ) {
			wp_safe_redirect( crobuddy_offer_url( 'upsell', 'pre_checkout', null, $run ) );
			exit;
		}
		if ( crobuddy_offer_product( 'downsell', $settings ) ) {
			wp_safe_redirect( crobuddy_offer_url( 'downsell', 'pre_checkout', null, $run ) );
			exit;
		}
		WC()->session->set( 'crobuddy_offer_funnel_complete', 1 );
		return;
	}

	if ( 'post_purchase' === $placement && is_wc_endpoint_url( 'order-received' ) ) {
		$order = crobuddy_post_purchase_source_order();
		if ( ! $order || crobuddy_order_has_custom_funnel( $order ) || $order->get_meta( '_crobuddy_post_purchase_parent_order' ) || (int) WC()->session->get( 'crobuddy_post_purchase_offered_order' ) === $order->get_id() ) {
			return;
		}
		WC()->session->set( 'crobuddy_post_purchase_offered_order', $order->get_id() );
		if ( crobuddy_offer_product( 'upsell', $settings ) ) {
			wp_safe_redirect( crobuddy_offer_url( 'upsell', 'post_purchase', $order ) );
			exit;
		}
		if ( crobuddy_offer_product( 'downsell', $settings ) ) {
			wp_safe_redirect( crobuddy_offer_url( 'downsell', 'post_purchase', $order ) );
			exit;
		}
		return;
	}

	if ( ! crobuddy_is_offer_page() ) {
		return;
	}

	$context      = 'post_purchase' === sanitize_key( wp_unslash( $_GET['context'] ?? '' ) ) ? 'post_purchase' : 'pre_checkout';
	$source_order = 'post_purchase' === $context ? crobuddy_post_purchase_source_order() : null;
	if ( 'post_purchase' === $context && ! $source_order ) {
		wp_safe_redirect( wc_get_page_permalink( 'shop' ) );
		exit;
	}
	if ( 'post_purchase' === $context && ( 'post_purchase' !== $placement || crobuddy_order_has_custom_funnel( $source_order ) ) ) {
		wp_safe_redirect( $source_order->get_checkout_order_received_url() );
		exit;
	}
	if ( 'pre_checkout' === $context && 'pre_checkout' !== $placement ) {
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}
	status_header( 200 );
	nocache_headers();
	if ( 'pre_checkout' === $context && WC()->cart->is_empty() ) {
		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	$step = sanitize_key( wp_unslash( $_GET['step'] ?? 'upsell' ) );
	if ( ! in_array( $step, array( 'upsell', 'downsell' ), true ) ) {
		$step = 'upsell';
	}
	$product = crobuddy_offer_product( $step, $settings );
	if ( ! $product ) {
		crobuddy_reject_offer( $step, $settings, $context, $source_order );
	}

	$discount = max( 0, min( 100, absint( $settings[ $step . '_discount' ] ) ) );
	$minutes  = max( 0, min( 1440, absint( $settings[ $step . '_countdown' ] ) ) );
	$expiry   = crobuddy_offer_expiry( $step, $product, $minutes );
	if ( $expiry && time() >= $expiry ) {
		crobuddy_reject_offer( $step, $settings, $context, $source_order );
	}

	if ( 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
		$nonce  = sanitize_text_field( wp_unslash( $_POST['crobuddy_offer_nonce'] ?? '' ) );
		$action = sanitize_key( wp_unslash( $_POST['crobuddy_offer_action'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, crobuddy_offer_decision_nonce_action( $step, $product, $run ) ) ) {
			wp_die(
				esc_html__( 'This offer decision expired. Please return to checkout and try again.', 'cro-buddy' ),
				esc_html__( 'Offer session expired', 'cro-buddy' ),
				array( 'response' => 403 )
			);
		}
		if ( 'accept' === $action && ( ! $expiry || time() < $expiry ) ) {
			if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product->get_id(), 1 ) ) {
				wp_safe_redirect( 'post_purchase' === $context ? $source_order->get_checkout_order_received_url() : crobuddy_campaign_checkout_url( $run ) );
				exit;
			}
			$original_price = (float) $product->get_price();
			$added          = WC()->cart->add_to_cart(
				$product->get_id(),
				1,
				0,
				array(),
				array(
					'crobuddy_offer_step'           => $step,
					'crobuddy_offer_context'        => $context,
					'crobuddy_offer_discount'       => $discount,
					'crobuddy_offer_original_price' => $original_price,
				)
			);
			if ( $added ) {
				crobuddy_measure_offer_step( $context, $step, $product, 'accepted', $source_order ? $source_order->get_id() : 0 );
				WC()->cart->calculate_totals();
				crobuddy_finish_offer_funnel( $context, $source_order, $settings['funnel_run'] ?? '' );
			}
			wc_add_notice( __( 'The offer product could not be added. Please try again or continue without it.', 'cro-buddy' ), 'error' );
		} else {
			crobuddy_reject_offer( $step, $settings, $context, $source_order );
		}
	}

	$GLOBALS['crobuddy_offer_context'] = array(
		'source_order_id' => $source_order ? $source_order->get_id() : 0,
		'run'              => $run,
		'step'             => $step,
		'product'          => $product,
		'discount'         => $discount,
		'original_price'   => (float) $product->get_price(),
		'discounted_price' => (float) $product->get_price() * ( 1 - ( $discount / 100 ) ),
		'expiry'           => $expiry,
		'context'          => $context,
		'source_order'     => $source_order,
	);
}
add_action( 'template_redirect', 'crobuddy_handle_offer_funnel', 5 );

/**
 * Return the active inline checkout offer step.
 *
 * @param array<string, mixed> $settings Plugin settings.
 * @return string Empty when the sequence is resolved.
 */
function crobuddy_inline_offer_step( array $settings ): string {
	if ( ! WC()->session ) {
		return '';
	}
	$stage = sanitize_key( (string) WC()->session->get( 'crobuddy_inline_offer_stage', 'upsell' ) );
	if ( 'resolved' === $stage ) {
		return '';
	}
	if ( 'downsell' === $stage && crobuddy_offer_product( 'downsell', $settings ) ) {
		return 'downsell';
	}
	if ( 'upsell' === $stage && crobuddy_offer_product( 'upsell', $settings ) ) {
		return 'upsell';
	}
	if ( crobuddy_offer_product( 'downsell', $settings ) ) {
		WC()->session->set( 'crobuddy_inline_offer_stage', 'downsell' );
		return 'downsell';
	}
	WC()->session->set( 'crobuddy_inline_offer_stage', 'resolved' );
	return '';
}

/**
 * Render the passive offer card that is moved before Place Order.
 */
function crobuddy_render_inline_offer( bool $mini = false ): void {
	$settings = crobuddy_effective_offer_settings();
	$placement = $settings['offer_placement'];
	$on_surface = $mini ? 'mini_cart' === $placement : ( ( 'cart_inline' === $placement && is_cart() ) || ( 'checkout_inline' === $placement && crobuddy_is_active_checkout() ) );
	if ( empty( $settings['offer_funnel'] ) || ! $on_surface || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
		return;
	}
	crobuddy_sync_offer_session( $settings );
	$step = crobuddy_inline_offer_step( $settings );
	if ( ! $step ) {
		return;
	}
	$product  = crobuddy_offer_product( $step, $settings );
	$discount = max( 0, min( 100, absint( $settings[ $step . '_discount' ] ) ) );
	$expiry   = crobuddy_offer_expiry( $step, $product, absint( $settings[ $step . '_countdown' ] ) );
	if ( $expiry && time() >= $expiry ) {
		WC()->session->set( 'crobuddy_inline_offer_stage', 'upsell' === $step ? 'downsell' : 'resolved' );
		return;
	}
	crobuddy_measure_offer_step( $placement, $step, $product, 'served' );
	?>
	<aside class="<?php echo esc_attr( 'cart_inline' === $placement ? 'crobuddy-inline-offer crobuddy-cart-offer' : 'crobuddy-inline-offer' ); ?>" aria-labelledby="crobuddy-inline-offer-title">
		<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'loading' => 'lazy' ) ) ); ?>
		<div class="crobuddy-inline-offer-copy">
			<span><?php echo esc_html( 'downsell' === $step ? __( 'One last option', 'cro-buddy' ) : __( 'Optional offer', 'cro-buddy' ) ); ?></span>
			<h3 id="crobuddy-inline-offer-title"><?php echo esc_html( $product->get_name() ); ?></h3>
			<p><?php echo wp_kses_post( wc_price( (float) $product->get_price() * ( 1 - ( $discount / 100 ) ) ) ); ?> <?php if ( $discount > 0 ) : ?><del><?php echo wp_kses_post( wc_price( (float) $product->get_price() ) ); ?></del> · <?php echo esc_html( sprintf( /* translators: %d: discount percentage. */ __( '%d%% off', 'cro-buddy' ), $discount ) ); ?><?php endif; ?></p>
			<?php if ( $expiry ) : ?><p class="crobuddy-offer-timer" data-offer-expiry="<?php echo esc_attr( (string) ( $expiry * 1000 ) ); ?>"><span><?php esc_html_e( 'Offer ends in', 'cro-buddy' ); ?></span> <strong data-offer-countdown role="timer"></strong></p><?php endif; ?>
			<form class="crobuddy-offer-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="crobuddy_inline_offer_decision">
				<input type="hidden" name="crobuddy_offer_step" value="<?php echo esc_attr( $step ); ?>">
				<?php wp_nonce_field( crobuddy_inline_offer_nonce_action( $step ), 'crobuddy_offer_nonce' ); ?>
				<button class="crobuddy-offer-accept wp-element-button" type="submit" name="crobuddy_offer_action" value="accept"><?php esc_html_e( 'Add this offer', 'cro-buddy' ); ?></button>
				<button class="crobuddy-offer-reject wp-element-button" type="submit" name="crobuddy_offer_action" value="reject"><?php esc_html_e( 'No thanks', 'cro-buddy' ); ?></button>
			</form>
		</div>
	</aside>
	<?php
}

/** Bind decisions to a WooCommerce session, cart and offer configuration. */
function crobuddy_inline_offer_nonce_action( string $step ): string {
	return 'crobuddy_inline_offer_' . $step . WC()->session->get_customer_id() . WC()->session->get( 'crobuddy_offer_context' );
}

/** Process a decision from a classic form or the block mini-cart Store API. */
function crobuddy_apply_inline_offer( array $settings, string $step, string $action, string $nonce ): bool {
	$placement = $settings['offer_placement'];
	if ( empty( $settings['offer_funnel'] ) || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ||
		! in_array( $action, array( 'accept', 'reject' ), true ) || ! in_array( $step, array( 'upsell', 'downsell' ), true ) ) {
		return false;
	}
	crobuddy_sync_offer_session( $settings );
	if ( ! wp_verify_nonce( $nonce, crobuddy_inline_offer_nonce_action( $step ) ) || $step !== crobuddy_inline_offer_step( $settings ) ) {
		return false;
	}
	$product = crobuddy_offer_product( $step, $settings );
	if ( ! $product ) {
		return false;
	}
	$expiry = crobuddy_offer_expiry( $step, $product, absint( $settings[ $step . '_countdown' ] ) );
	if ( 'accept' === $action ) {
		if ( ( $expiry && time() >= $expiry ) || ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product->get_id(), 1 ) ) {
			return false;
		}
		$discount = max( 0, min( 100, absint( $settings[ $step . '_discount' ] ) ) );
		$added = WC()->cart->add_to_cart( $product->get_id(), 1, 0, array(), array(
			'crobuddy_offer_step' => $step,
			'crobuddy_offer_context' => $placement,
			'crobuddy_offer_discount' => $discount,
			'crobuddy_offer_original_price' => (float) $product->get_price(),
		) );
		if ( ! $added ) {
			return false;
		}
		crobuddy_measure_offer_step( $placement, $step, $product, 'accepted' );
	}
	$next = 'reject' === $action && 'upsell' === $step && crobuddy_offer_product( 'downsell', $settings ) ? 'downsell' : 'resolved';
	WC()->session->set( 'crobuddy_inline_offer_stage', $next );
	WC()->session->__unset( 'crobuddy_offer_expiry_' . $step );
	WC()->cart->calculate_totals();
	return true;
}

/** Handle native cart and checkout form submissions. */
function crobuddy_handle_inline_offer_decision(): void {
	if ( null === WC()->cart ) {
		wc_load_cart();
	}
	$settings = crobuddy_effective_offer_settings();
	$placement = $settings['offer_placement'];
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && in_array( $placement, array( 'checkout_inline', 'cart_inline' ), true ) ) {
		$step = sanitize_key( wp_unslash( $_POST['crobuddy_offer_step'] ?? '' ) );
		$action = sanitize_key( wp_unslash( $_POST['crobuddy_offer_action'] ?? '' ) );
		$nonce = sanitize_text_field( wp_unslash( $_POST['crobuddy_offer_nonce'] ?? '' ) );
		crobuddy_apply_inline_offer( $settings, $step, $action, $nonce );
	}
	wp_safe_redirect( 'cart_inline' === $placement ? wc_get_cart_url() : wc_get_checkout_url() );
	exit;
}
add_action( 'admin_post_crobuddy_inline_offer_decision', 'crobuddy_handle_inline_offer_decision' );
add_action( 'admin_post_nopriv_crobuddy_inline_offer_decision', 'crobuddy_handle_inline_offer_decision' );

/** Load session-specific preview markup outside the cacheable storefront page. */
function crobuddy_mini_offer_preview(): void {
	nocache_headers();
	ob_start();
	crobuddy_render_inline_offer( true );
	wp_send_json_success( array( 'html' => ob_get_clean() ) );
}
add_action( 'wc_ajax_crobuddy_mini_offer', 'crobuddy_mini_offer_preview' );

/** Use WooCommerce's cart response to refresh drawer items and totals. */
function crobuddy_mini_offer_update( $data ): void {
	$settings = crobuddy_effective_offer_settings();
	$read = static function ( string $key ) use ( $data ): string {
		return is_array( $data ) && isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? sanitize_text_field( $data[ $key ] ) : '';
	};
	if ( 'mini_cart' !== $settings['offer_placement'] || ! crobuddy_apply_inline_offer( $settings, $read( 'step' ), $read( 'decision' ), $read( 'nonce' ) ) ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'crobuddy_offer_changed', esc_html__( 'This offer is no longer available. Refresh the mini-cart.', 'cro-buddy' ), 409 );
	}
}

function crobuddy_register_mini_offer(): void {
	woocommerce_store_api_register_update_callback( array( 'namespace' => 'crobuddy-mini-offer', 'callback' => 'crobuddy_mini_offer_update' ) );
}
add_action( 'woocommerce_blocks_loaded', 'crobuddy_register_mini_offer' );

/**
 * Mark a post-purchase offer checkout as a separate follow-up order.
 *
 * @param WC_Order $order New order.
 */
function crobuddy_mark_post_purchase_order( WC_Order $order ): void {
	if ( ! WC()->session || ! WC()->cart ) {
		return;
	}
	$parent = absint( WC()->session->get( 'crobuddy_post_purchase_parent_order' ) );
	foreach ( WC()->cart->get_cart() as $line ) {
		if ( $parent && 'post_purchase' === ( $line['crobuddy_offer_context'] ?? '' ) ) {
			$order->update_meta_data( '_crobuddy_post_purchase_parent_order', $parent );
			return;
		}
	}
	// A Blocks draft can be updated repeatedly before the shopper pays.
	$order->delete_meta_data( '_crobuddy_post_purchase_parent_order' );
}
add_action( 'woocommerce_checkout_create_order', 'crobuddy_mark_post_purchase_order' );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'crobuddy_mark_post_purchase_order' );

/**
 * Apply a configured funnel discount to its session-scoped cart item.
 *
 * @param WC_Cart $cart Cart object.
 */
function crobuddy_apply_offer_prices( WC_Cart $cart ): void {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return;
	}
	foreach ( $cart->get_cart() as $cart_item ) {
		if ( ! isset( $cart_item['crobuddy_offer_original_price'], $cart_item['crobuddy_offer_discount'] ) || ! $cart_item['data'] instanceof WC_Product ) {
			continue;
		}
		$price    = max( 0, (float) $cart_item['crobuddy_offer_original_price'] );
		$discount = max( 0, min( 100, (int) $cart_item['crobuddy_offer_discount'] ) );
		$cart_item['data']->set_price( $price * ( 1 - ( $discount / 100 ) ) );
	}
}
add_action( 'woocommerce_before_calculate_totals', 'crobuddy_apply_offer_prices', 20 );

/**
 * Show the exclusive discount in cart and checkout item details.
 *
 * @param array<int, array<string, string>> $data      Existing item data.
 * @param array<string, mixed>              $cart_item Cart item.
 * @return array<int, array<string, string>>
 */
function crobuddy_offer_item_data( array $data, array $cart_item ): array {
	if ( (int) ( $cart_item['crobuddy_offer_discount'] ?? 0 ) > 0 ) {
		$data[] = array(
			'key'   => __( 'Exclusive offer', 'cro-buddy' ),
			'value' => sprintf( /* translators: %d: discount percentage. */ __( '%d%% off', 'cro-buddy' ), (int) $cart_item['crobuddy_offer_discount'] ),
		);
	}
	return $data;
}
add_filter( 'woocommerce_get_item_data', 'crobuddy_offer_item_data', 10, 2 );

/**
 * Preserve the offer discount as order-line metadata.
 *
 * @param WC_Order_Item_Product $item          Order line item.
 * @param string                $cart_item_key Cart item key.
 * @param array<string, mixed>  $values        Cart item values.
 */
function crobuddy_offer_order_item_meta( WC_Order_Item_Product $item, string $cart_item_key, array $values ): void {
	if ( (int) ( $values['crobuddy_offer_discount'] ?? 0 ) > 0 ) {
		$item->add_meta_data( __( 'Exclusive offer', 'cro-buddy' ), sprintf( /* translators: %d: discount percentage. */ __( '%d%% off', 'cro-buddy' ), (int) $values['crobuddy_offer_discount'] ), true );
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'crobuddy_offer_order_item_meta', 10, 3 );

/**
 * Start a fresh funnel when the first normal product enters a new cart.
 *
 * This covers Store API carts, where removing the final block-cart item does
 * not always fire the classic cart-emptied action in the same request path.
 *
 * @param string $cart_item_key Cart item key.
 * @param int    $product_id   Product ID.
 * @param float  $quantity     Added quantity.
 * @param int    $variation_id Variation ID.
 * @param array  $variation    Variation attributes.
 * @param array  $cart_data    Custom cart item data.
 */
function crobuddy_reset_funnel_for_new_cart( $cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_data ): void {
	if ( ! WC()->session || ! WC()->cart || ! empty( $cart_data['crobuddy_offer_step'] ) || ! empty( $cart_data['crobuddy_checkout_upsell'] ) ) {
		return;
	}
	if ( WC()->cart->get_cart_contents_count() <= (float) $quantity ) {
		crobuddy_reset_funnel_on_empty();
	}
}
add_action( 'woocommerce_add_to_cart', 'crobuddy_reset_funnel_for_new_cart', 10, 6 );

/**
 * Clear funnel state with an emptied cart.
 */
function crobuddy_reset_funnel_on_empty(): void {
	if ( WC()->session ) {
		WC()->session->__unset( 'crobuddy_offer_context' );
		WC()->session->__unset( 'crobuddy_offer_funnel_complete' );
		WC()->session->__unset( 'crobuddy_inline_offer_stage' );
		WC()->session->__unset( 'crobuddy_post_purchase_parent_order' );
		WC()->session->__unset( 'crobuddy_offer_expiry_upsell' );
		WC()->session->__unset( 'crobuddy_offer_expiry_downsell' );
	}
}
add_action( 'woocommerce_cart_emptied', 'crobuddy_reset_funnel_on_empty' );

/**
 * Return published policy links that can be shown without placeholders.
 *
 * @return array<string, string>
 */
function crobuddy_policy_links(): array {
	$links = array();
	$shipping = get_page_by_path( 'shipping-returns' );
	$privacy  = (int) get_option( 'wp_page_for_privacy_policy' );
	$terms    = (int) get_option( 'woocommerce_terms_page_id' );
	if ( $shipping instanceof WP_Post && 'publish' === $shipping->post_status ) {
		$links[ __( 'Shipping & returns', 'cro-buddy' ) ] = get_permalink( $shipping );
	}
	if ( $privacy && 'publish' === get_post_status( $privacy ) ) {
		$links[ __( 'Privacy policy', 'cro-buddy' ) ] = get_permalink( $privacy );
	}
	if ( $terms && 'publish' === get_post_status( $terms ) ) {
		$links[ __( 'Terms & conditions', 'cro-buddy' ) ] = get_permalink( $terms );
	}
	return $links;
}

/**
 * Render pre-checkout guidance on the cart using factual site configuration.
 */
function crobuddy_checkout_trust_panel(): void {
	$settings = crobuddy_settings();
	if ( empty( $settings['checkout_trust'] ) || ! is_cart() ) {
		return;
	}
	$links = crobuddy_policy_links();
	?>
	<aside class="crobuddy-checkout-trust" aria-label="<?php esc_attr_e( 'Before checkout', 'cro-buddy' ); ?>">
		<strong><?php esc_html_e( 'Ready for checkout?', 'cro-buddy' ); ?></strong>
		<span><?php esc_html_e( 'Review delivery and store policies now. Shipping, payment options, and the final total are confirmed at checkout.', 'cro-buddy' ); ?></span>
		<?php foreach ( $links as $label => $url ) : ?><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $label ); ?></a><?php endforeach; ?>
	</aside>
	<?php
}

/**
 * Render real policy destinations near the footer.
 */
function crobuddy_footer_policy_links(): void {
	$settings = crobuddy_settings();
	$links    = crobuddy_policy_links();
	if ( empty( $settings['footer_policies'] ) || crobuddy_is_offer_page() || crobuddy_is_active_checkout() || ! $links ) {
		return;
	}
	?>
	<nav class="crobuddy-footer-policies" aria-label="<?php esc_attr_e( 'Store policies', 'cro-buddy' ); ?>">
		<?php foreach ( $links as $label => $url ) : ?><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a><?php endforeach; ?>
	</nav>
	<?php
}

/**
 * Invite guest purchasers to create an account after the transaction.
 */
function crobuddy_account_invitation(): void {
	$settings = crobuddy_settings();
	if ( empty( $settings['post_purchase_account'] ) || is_user_logged_in() || ! is_wc_endpoint_url( 'order-received' ) ) {
		return;
	}
	?>
	<aside class="crobuddy-account-invitation">
		<div><strong><?php esc_html_e( 'Save time on your next visit', 'cro-buddy' ); ?></strong><span><?php esc_html_e( 'Create an account after checkout to keep addresses and order history together.', 'cro-buddy' ); ?></span></div>
		<a class="wp-element-button" href="<?php echo esc_url( wc_get_page_permalink( 'myaccount' ) ); ?>"><?php esc_html_e( 'Create an account', 'cro-buddy' ); ?></a>
	</aside>
	<?php
}

/**
 * Render movable cart, checkout, and sticky-product helpers.
 */
function crobuddy_footer_helpers(): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	$settings = crobuddy_settings();
	crobuddy_render_inline_offer();
	crobuddy_checkout_trust_panel();
	crobuddy_account_invitation();
	if ( ! empty( $settings['recent_sales'] ) && ! crobuddy_is_offer_page() && ! is_cart() && ! is_checkout() && ! is_account_page() ) {
		$events = crobuddy_recent_purchase_events( $settings );
		if ( $events ) {
			?>
		<aside class="crobuddy-social-proof" data-events="<?php echo esc_attr( wp_json_encode( $events ) ); ?>" aria-live="polite" aria-atomic="true" hidden>
			<img src="" alt="">
			<div><span><?php esc_html_e( 'Recent purchase', 'cro-buddy' ); ?></span><p></p><small></small></div>
			<button type="button" aria-label="<?php esc_attr_e( 'Dismiss recent purchases', 'cro-buddy' ); ?>">&times;</button>
		</aside>
			<?php
		}
	}

	if ( ( is_cart() || ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) ) ) && (float) $settings['free_shipping_threshold'] > 0 && WC()->cart ) {
		$threshold = (float) $settings['free_shipping_threshold'];
		$subtotal  = (float) WC()->cart->get_displayed_subtotal();
		$remaining = max( 0, $threshold - $subtotal );
		$progress  = min( 100, ( $subtotal / $threshold ) * 100 );
		?>
		<section id="crobuddy-shipping-progress" class="crobuddy-shipping-progress" data-target="<?php echo esc_attr( (string) $threshold ); ?>" aria-live="polite" aria-atomic="true">
			<p><?php echo $remaining > 0 ? wp_kses_post( sprintf( /* translators: %s: formatted remaining currency amount. */ __( 'Add %s more to reach the configured free-shipping threshold.', 'cro-buddy' ), wc_price( $remaining ) ) ) : esc_html__( 'You reached the configured free-shipping threshold.', 'cro-buddy' ); ?></p>
			<div role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) round( $progress ) ); ?>"><span style="width:<?php echo esc_attr( (string) $progress ); ?>%"></span></div>
		</section>
		<?php
	}

	if ( is_product() && ! empty( $settings['sticky_cart'] ) ) {
		global $product;
		if ( $product instanceof WC_Product ) {
			?>
		<aside class="crobuddy-sticky-cart" aria-hidden="true" data-product-type="<?php echo esc_attr( $product->get_type() ); ?>">
			<div><?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'loading' => 'lazy' ) ) ); ?><span><strong><?php echo esc_html( $product->get_name() ); ?></strong><span><?php echo wp_kses_post( $product->get_price_html() ); ?></span></span></div>
			<button type="button" class="wp-element-button"><span class="crobuddy-sticky-cart-label"><?php echo esc_html( $product->is_type( 'simple' ) ? $product->single_add_to_cart_text() : __( 'Choose options', 'cro-buddy' ) ); ?></span></button>
			<span class="crobuddy-sticky-cart-status screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></span>
		</aside>
		<?php
		}
	}

}
add_action( 'wp_footer', 'crobuddy_footer_helpers', 20 );
add_action( 'wp_footer', 'crobuddy_footer_policy_links', 30 );

/**
 * Add a product-content readiness checklist to the editor.
 */
function crobuddy_product_readiness_meta_box(): void {
	add_meta_box( 'crobuddy-product-readiness', __( 'Conversion readiness', 'cro-buddy' ), 'crobuddy_render_product_readiness_meta_box', 'product', 'side', 'default' );
}
add_action( 'add_meta_boxes_product', 'crobuddy_product_readiness_meta_box' );

/**
 * Render non-blocking photography and description guidance.
 *
 * @param WP_Post $post Product post.
 */
function crobuddy_render_product_readiness_meta_box( WP_Post $post ): void {
	$product = wc_get_product( $post->ID );
	if ( ! $product ) {
		return;
	}
	$image_count = ( $product->get_image_id() ? 1 : 0 ) + count( $product->get_gallery_image_ids() );
	$checks = array(
		array( $image_count >= 3, sprintf( /* translators: %d: number of product images. */ __( '%d product images (aim for at least 3 useful angles)', 'cro-buddy' ), $image_count ) ),
		array( '' !== trim( $product->get_short_description() ), __( 'Scannable short description', 'cro-buddy' ) ),
		array( '' !== trim( $product->get_description() ), __( 'Detailed description and specifications', 'cro-buddy' ) ),
	);
	echo '<ul class="crobuddy-readiness-checklist">';
	foreach ( $checks as $check ) {
		echo '<li><span aria-hidden="true">' . ( $check[0] ? '✓' : '○' ) . '</span> ' . esc_html( $check[1] ) . '</li>';
	}
	echo '</ul><p class="description">' . esc_html__( 'Use accurate images, scale/context, and product-specific copy. This checklist does not replace content review.', 'cro-buddy' ) . '</p>';
}

/**
 * Find a published native page containing the wishlist shortcode.
 *
 * @return int Page ID, or zero when no published destination exists.
 */
function crobuddy_wishlist_page_id(): int {
	$saved = get_post( (int) get_option( 'crobuddy_wishlist_page_id', 0 ) );
	if ( $saved instanceof WP_Post && 'page' === $saved->post_type && 'publish' === $saved->post_status && ! $saved->post_password && crobuddy_has_wishlist_shortcode( $saved->post_content ) ) {
		return (int) $saved->ID;
	}
	$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 's' => 'crobuddy_wishlist', 'posts_per_page' => -1 ) );
	foreach ( $pages as $page ) {
		if ( ! $page->post_password && crobuddy_has_wishlist_shortcode( $page->post_content ) ) {
			return (int) $page->ID;
		}
	}
	return 0;
}

/** Recognize a page containing the CRO Buddy wishlist. */
function crobuddy_has_wishlist_shortcode( string $content ): bool {
	return has_shortcode( $content, 'crobuddy_wishlist' ) ||
		( ! function_exists( 'pot_settings' ) && ( has_shortcode( $content, 'convertsell_wishlist' ) || has_shortcode( $content, 'purple_optimize_wishlist' ) ) );
}

/** Return the real published wishlist destination without assuming its slug. */
function crobuddy_wishlist_url(): string {
	$id = crobuddy_wishlist_page_id();
	return $id ? (string) get_permalink( $id ) : '';
}

/**
 * Provision the native wishlist page only for an administrator's enabled feature.
 * Reuse existing shortcode pages and never replace merchant-authored content.
 */
function crobuddy_ensure_wishlist_page(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || empty( crobuddy_settings()['wishlist'] ) ) {
		return;
	}
	$id = crobuddy_wishlist_page_id();
	if ( ! $id ) {
		$id = wp_insert_post( array(
			'post_type' => 'page',
			'post_status' => 'publish',
			'post_title' => __( 'Wishlist', 'cro-buddy' ),
			'post_name' => 'wishlist',
			'post_content' => '<!-- wp:shortcode -->[crobuddy_wishlist]<!-- /wp:shortcode -->',
		), true );
	}
	if ( ! is_wp_error( $id ) && $id ) {
		update_option( 'crobuddy_wishlist_page_id', (int) $id );
	}
}
add_action( 'admin_init', 'crobuddy_ensure_wishlist_page' );
add_action( 'update_option_crobuddy_settings', 'crobuddy_ensure_wishlist_page' );

/**
 * Wishlist page shortcode. Client-side rendering avoids storing guest PII.
 *
 * @return string
 */
function crobuddy_wishlist_shortcode(): string {
	return '<div class="crobuddy-wishlist-page" data-empty="' . esc_attr__( 'Your wishlist is empty.', 'cro-buddy' ) . '"><p>' . esc_html__( 'Loading wishlist…', 'cro-buddy' ) . '</p></div>';
}
add_shortcode( 'crobuddy_wishlist', 'crobuddy_wishlist_shortcode' );
