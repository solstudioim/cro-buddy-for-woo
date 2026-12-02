<?php
/**
 * Admin-only previews of saved Toolkit settings.
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

/** Render representative shopping surfaces without loading a cart or accessing customer data. */
function crobuddy_render_shopper_preview(): void {
	$settings = crobuddy_settings();
	$checkout = crobuddy_checkout_settings();
	crobuddy_render_interactive_preview( $settings, $checkout );
	$groups = array(
		'storefront' => array(
			'title' => __( 'Storefront', 'cro-buddy' ),
			'rows' => array(
				'promo_enabled' => $settings['promo_text'],
				'instant_search' => __( 'Search products…', 'cro-buddy' ),
				'category_navigation' => __( 'Shop categories', 'cro-buddy' ),
				'wishlist' => __( 'Saved items · 0', 'cro-buddy' ),
				'footer_policies' => __( 'Store policies', 'cro-buddy' ),
			),
		),
		'products' => array(
			'title' => __( 'Product page', 'cro-buddy' ),
			'rows' => array(
				'product_guidance' => trim( implode( ' · ', array_filter( array( $settings['reassurance_one'], $settings['reassurance_two'], $settings['reassurance_three'] ) ) ) ),
				'sale_percentage' => __( 'Save 25% · Example eligible sale', 'cro-buddy' ),
				'sticky_cart' => __( 'Add to cart · Mobile buy bar', 'cro-buddy' ),
			),
		),
		'checkout' => array(
			'title' => __( 'Cart and checkout', 'cro-buddy' ),
			'rows' => array(
				'checkout_trust' => __( 'Ready for checkout? Review shipping and store policies.', 'cro-buddy' ),
				'checkout_labels' => __( 'Email address (required)', 'cro-buddy' ),
				'mobile_sticky_checkout' => __( 'Place order · Mobile action', 'cro-buddy' ),
				'post_purchase_account' => __( 'Create an account · After an eligible order', 'cro-buddy' ),
			),
		),
		'privacy' => array(
			'title' => __( 'Social proof', 'cro-buddy' ),
			'rows' => array(
				'recent_sales' => __( 'A shopper recently bought a product · Illustrative notice', 'cro-buddy' ),
			),
		),
	);
	$settings['preview_shipping'] = (float) $settings['free_shipping_threshold'] > 0;
	$settings['preview_addons'] = $checkout['upsells_enabled'];
	$settings['preview_content'] = $checkout['content_enabled'];
	$groups['checkout']['rows']['preview_shipping'] = __( 'Free-delivery progress · Check your shipping rules before showing this to shoppers.', 'cro-buddy' );
	$groups['checkout']['rows']['preview_addons'] = __( 'Optional add-ons · Shoppers choose what to add', 'cro-buddy' );
	$groups['checkout']['rows']['preview_content'] = __( 'Merchant-authored content below the order summary', 'cro-buddy' );
	?>
	<p><?php esc_html_e( 'Illustrative views based on saved settings. Use your storefront to verify placement, product eligibility and checkout behavior.', 'cro-buddy' ); ?></p>
	<div class="crobuddy-preview-grid">
		<?php foreach ( $groups as $section => $group ) : ?>
			<section class="crobuddy-settings-card">
				<h3><?php echo esc_html( $group['title'] ); ?></h3>
				<ul class="crobuddy-preview-items">
					<?php foreach ( $group['rows'] as $key => $label ) : ?>
						<?php if ( ! empty( $settings[ $key ] ) && '' !== $label ) : ?>
							<li><?php echo esc_html( $label ); ?></li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
				<a href="<?php echo esc_url( crobuddy_section_url( $section ) ); ?>"><?php esc_html_e( 'Open settings', 'cro-buddy' ); ?></a>
			</section>
		<?php endforeach; ?>
		<section class="crobuddy-settings-card">
			<h3><?php esc_html_e( 'Offers', 'cro-buddy' ); ?></h3>
			<?php crobuddy_render_offer_preview( $settings ); ?>
			<a href="<?php echo esc_url( crobuddy_section_url( 'offers' ) ); ?>"><?php esc_html_e( 'Open offers', 'cro-buddy' ); ?></a>
		</section>
	</div>
	<?php
}

/** Prepare a bounded, public product sample for the isolated admin shopper preview. */
function crobuddy_preview_products(): array {
	static $sample;
	if ( null !== $sample ) {
		return $sample;
	}
	if ( ! function_exists( 'wc_get_products' ) ) {
		return array();
	}
	$products = wc_get_products( array( 'limit' => 12, 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock' ) );
	update_object_term_cache( array_map( static function ( $product ) { return $product->get_id(); }, $products ), 'product' );
	$result = array();
	foreach ( $products as $product ) {
		if ( ! $product->is_purchasable() || ! $product->is_visible() || post_password_required( $product->get_id() ) ) {
			continue;
		}
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		$price = (float) wc_get_price_to_display( $product );
		$result[] = array(
			'id' => $product->get_id(),
			'name' => $product->get_name(),
			'sku' => $product->get_sku(),
			'price' => $price,
			'priceText' => html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' ),
			'image' => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src(),
			'categories' => is_array( $terms ) ? array_column( $terms, 'name' ) : array(),
			'savings' => crobuddy_discount_percentage( $product ),
			'stock' => $product->managing_stock() ? $product->get_stock_quantity() : null,
			'saleEnd' => $product->is_on_sale() && $product->get_date_on_sale_to() ? $product->get_date_on_sale_to()->date_i18n( get_option( 'date_format' ) ) : '',
			'rating' => $product->get_review_count() ? $product->get_average_rating() : '',
			'reviews' => $product->get_review_count(),
		);
	}
	$sample = $result;
	return $sample;
}

/** Output an interactive, browser-local basket using the store's saved controls. */
function crobuddy_render_interactive_preview( array $settings, array $checkout, string $section = '' ): void {
	$features = array_intersect_key( $settings, array_fill_keys( array(
		'promo_enabled', 'promo_text', 'promo_code', 'promo_background', 'instant_search',
		'category_navigation', 'footer_policies', 'wishlist', 'product_guidance', 'sticky_cart',
		'sale_percentage', 'stock_threshold', 'reassurance_one', 'reassurance_two', 'reassurance_three',
		'free_shipping_threshold', 'checkout_trust', 'checkout_labels', 'mobile_sticky_checkout',
		'post_purchase_account', 'recent_sales', 'social_proof_show_names', 'offer_funnel', 'offer_placement',
	), true ) );
	$addons = array();
	foreach ( $checkout['upsells_enabled'] ? $checkout['upsells'] : array() as $row ) {
		$product = wc_get_product( $row['product_id'] );
		if ( crobuddy_offer_product_issue_for_product( $product ) ) {
			continue;
		}
		$addons[] = array(
			'id' => $product->get_id(),
			'name' => $row['title'] ?: $product->get_name(),
			'description' => $row['description'] ?: wp_strip_all_tags( $product->get_short_description() ),
			'image' => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src(),
			'discount' => (int) $row['discount'],
			'price' => wc_get_price_to_display( $product, array( 'price' => (float) $product->get_price() * ( 1 - (int) $row['discount'] / 100 ) ) ),
		);
	}
	$offers = array();
	foreach ( array( 'upsell', 'downsell' ) as $step ) {
		$product = wc_get_product( $settings[ $step . '_product_id' ] );
		if ( $settings['offer_funnel'] && ! crobuddy_offer_product_issue_for_product( $product ) ) {
			$offers[ $step ] = array(
				'id' => $product->get_id(),
				'name' => $product->get_name(),
				'price' => wc_get_price_to_display( $product, array( 'price' => (float) $product->get_price() * ( 1 - (int) $settings[ $step . '_discount' ] / 100 ) ) ),
			);
		}
	}
	$data = array(
		'features' => $features, 'products' => crobuddy_preview_products(), 'addons' => $addons,
		'offers' => $offers, 'policies' => crobuddy_policy_links(),
		'section' => $section, 'currency' => get_woocommerce_currency(), 'locale' => str_replace( '_', '-', get_user_locale() ),
	);
	$theme_palette = wp_get_global_settings( array( 'color', 'palette', 'theme' ) );
	foreach ( (array) $theme_palette as $color ) {
		if ( in_array( $color['slug'] ?? '', array( 'theme-1', 'theme-2', 'theme-3', 'theme-6' ), true ) ) {
			$data['palette'][ $color['slug'] ] = sanitize_hex_color( $color['color'] ?? '' );
		}
	}
	wp_enqueue_style( 'crobuddy-shopper-preview-components', CROBUDDY_URL . 'assets/toolkit.css', array(), CROBUDDY_VERSION );
	wp_enqueue_script( 'crobuddy-shopper-preview', CROBUDDY_URL . 'assets/shopper-preview.js', array( 'wp-i18n', 'crobuddy-admin-settings' ), CROBUDDY_VERSION, true );
	wp_set_script_translations( 'crobuddy-shopper-preview', 'cro-buddy' );
	?>
	<section class="crobuddy-settings-card crobuddy-preview-lab" data-crobuddy-preview="<?php echo esc_attr( wp_json_encode( $data ) ); ?>">
		<h3><?php echo esc_html( 'checkout-addons' === $section ? __( 'Checkout add-ons preview', 'cro-buddy' ) : ( $section ? __( 'Shopper preview', 'cro-buddy' ) : __( 'Try the shopper journey', 'cro-buddy' ) ) ); ?></h3>
		<p><?php esc_html_e( 'This basket stays in the preview. No order is created. Delivery progress uses your configured threshold; actual eligibility and rates depend on WooCommerce shipping rules.', 'cro-buddy' ); ?></p>
		<?php if ( 'checkout-addons' === $section ) : ?>
			<p class="description"><?php esc_html_e( 'Save checkout add-ons to refresh this example.', 'cro-buddy' ); ?></p>
		<?php elseif ( $section ) : ?>
			<p class="description"><?php esc_html_e( 'Try edits to the settings on this page. Checkout add-ons and published content use their own saved settings.', 'cro-buddy' ); ?></p>
			<a href="<?php echo esc_url( crobuddy_section_url( 'preview' ) ); ?>"><?php esc_html_e( 'Open full shopper journey', 'cro-buddy' ); ?></a>
		<?php endif; ?>
		<div data-preview-navigation></div>
		<div data-preview-surface></div>
		<p role="status" data-preview-status></p>
		<?php if ( 'checkout-addons' !== $section && ! empty( $checkout['content_enabled'] ) ) : ?>
			<details data-preview-checkout-content><summary><?php esc_html_e( 'Published checkout content', 'cro-buddy' ); ?></summary>
				<?php echo wp_kses_post( crobuddy_checkout_content_html() ); ?>
			</details>
		<?php endif; ?>
	</section>
	<?php
}
