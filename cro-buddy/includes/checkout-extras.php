<?php
/**
 * Optional checkout add-ons and merchant-authored order-summary content.
 *
 * @package CROBuddy
 * @since 0.8.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get checkout settings independently of the existing offer sequence.
 *
 * @since 0.8.0
 * @return array Checkout settings.
 */
function crobuddy_checkout_settings(): array {
	return wp_parse_args( get_option( 'crobuddy_checkout_settings', array() ), array(
		'upsells_enabled' => 0,
		'upsells'         => array(),
		'content_enabled' => 0,
	) );
}

/** Normalize an optional percentage without interpreting malformed values as discounts. */
function crobuddy_checkout_discount( $value ): int {
	return is_scalar( $value ) && is_numeric( $value ) ? max( 0, min( 100, (int) $value ) ) : 0;
}

/** Only a complete accepted price snapshot may advertise or apply a discount. */
function crobuddy_checkout_accepted_discount( array $item ): int {
	if ( empty( $item['crobuddy_checkout_upsell'] ) || ! isset( $item['crobuddy_checkout_base_price'] ) || ! is_numeric( $item['crobuddy_checkout_base_price'] ) || (float) $item['crobuddy_checkout_base_price'] < 0 ) {
		return 0;
	}
	return crobuddy_checkout_discount( $item['crobuddy_checkout_discount'] ?? '' );
}

/** Match the native cart's regular/current price comparison and currency rounding. */
function crobuddy_checkout_savings_details( float $regular, float $current ): array {
	$formatter = new \Automattic\WooCommerce\StoreApi\Formatters\MoneyFormatter();
	$args = array( 'decimals' => wc_get_price_decimals() );
	$regular_minor = (int) $formatter->format( $regular, $args );
	$current_minor = (int) $formatter->format( $current, $args );
	$saved_minor = max( 0, $regular_minor - $current_minor );
	$percentage = $regular_minor > 0 ? round( $saved_minor / $regular_minor * 100, 2 ) : 0;
	return array(
		'amount' => $saved_minor / ( 10 ** wc_get_price_decimals() ),
		'percentage' => wc_format_localized_decimal( wc_format_decimal( $percentage, 2, true ) ),
	);
}

/** Return the currency saving for consumers that do not need the percentage. */
function crobuddy_checkout_savings( float $regular, float $current ): float {
	return crobuddy_checkout_savings_details( $regular, $current )['amount'];
}

/**
 * Sanitize bounded add-on configuration and safe, media-capable rich text.
 *
 * @since 0.8.0
 * @param mixed $input Submitted settings.
 * @return array Sanitized settings.
 */
function crobuddy_sanitize_checkout_settings( $input ): array {
	$input  = is_array( $input ) ? $input : array();
	$output = array(
		'upsells_enabled' => empty( $input['upsells_enabled'] ) ? 0 : 1,
		'content_enabled' => empty( $input['content_enabled'] ) ? 0 : 1,
		'upsells'         => array(),
	);
	$seen = array();
	foreach ( array_slice( (array) ( $input['upsells'] ?? array() ), 0, 4 ) as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$id = is_scalar( $row['product_id'] ?? null ) ? absint( $row['product_id'] ) : 0;
		if ( ! $id || isset( $seen[ $id ] ) ) {
			continue;
		}
		$seen[ $id ] = true;
		$output['upsells'][] = array(
			'product_id'  => $id,
			'discount'    => '' === ( $row['discount'] ?? '' ) ? '' : crobuddy_checkout_discount( $row['discount'] ),
			'title'       => sanitize_text_field( is_string( $row['title'] ?? null ) ? $row['title'] : '' ),
			'description' => sanitize_textarea_field( is_string( $row['description'] ?? null ) ? $row['description'] : '' ),
		);
	}
	$scope = $input['_section'] ?? '';
	$current = crobuddy_checkout_settings();
	if ( 'offers' === $scope ) {
		$output['content_enabled'] = $current['content_enabled'];
	} elseif ( 'checkout' === $scope ) {
		$output['upsells_enabled'] = $current['upsells_enabled'];
		$output['upsells'] = $current['upsells'];
	}
	return $output;
}

/**
 * Register the separate settings form and its shop-manager capability.
 *
 * @since 0.8.0
 * @return void
 */
function crobuddy_register_checkout_settings(): void {
	register_setting( 'crobuddy_checkout_settings_group', 'crobuddy_checkout_settings', array(
		'type' => 'array', 'sanitize_callback' => 'crobuddy_sanitize_checkout_settings',
	) );
}
add_action( 'admin_init', 'crobuddy_register_checkout_settings' );
add_filter( 'option_page_capability_crobuddy_checkout_settings_group', function () { return 'manage_woocommerce'; } );

/**
 * Render checkout controls in the existing WooCommerce toolkit screen.
 *
 * @since 0.8.0
 * @return void
 */
function crobuddy_render_checkout_settings( string $section ): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'wc_get_product' ) ) {
		return;
	}
	$settings = crobuddy_checkout_settings();
	$is_offers = 'offers' === $section;
	?>
	<form method="post" action="options.php" id="crobuddy-checkout-settings">
		<?php settings_fields( 'crobuddy_checkout_settings_group' ); ?>
		<input type="hidden" name="crobuddy_checkout_settings[_section]" value="<?php echo esc_attr( $section ); ?>">
		<h3><?php echo esc_html( $is_offers ? __( 'Checkout add-ons', 'cro-buddy' ) : __( 'Add content that helps shoppers check out', 'cro-buddy' ) ); ?></h3>
		<?php if ( $is_offers ) : ?>
			<p><?php esc_html_e( 'Offer optional products above Place order. Shoppers choose what to add.', 'cro-buddy' ); ?></p>
		<?php else : ?>
			<p class="crobuddy-checkout-caption">
				<?php esc_html_e( 'Use the block editor to add custom content below the order summary. Add customer reviews, a trust badge or an accurate secure checkout message. Reassure shoppers about delivery or returns, or share a support phone number or email in case they get stuck.', 'cro-buddy' ); ?>
			</p>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<?php if ( $is_offers ) : ?>
			<tr><th scope="row"><?php esc_html_e( 'Checkout add-ons', 'cro-buddy' ); ?></th><td><label><input type="checkbox" name="crobuddy_checkout_settings[upsells_enabled]" value="1" <?php checked( $settings['upsells_enabled'] ); ?>> <?php esc_html_e( 'Enable optional checkout add-ons', 'cro-buddy' ); ?></label>
			<p class="description"><?php esc_html_e( 'Choose up to four published, visible, in-stock simple products. Images and prices come from the catalog, including real sale prices. Nothing is preselected.', 'cro-buddy' ); ?></p></td></tr>
			<?php for ( $index = 0; $index < 4; ++$index ) :
				$row     = $settings['upsells'][ $index ] ?? array();
				$id      = absint( $row['product_id'] ?? 0 );
				$product = $id ? wc_get_product( $id ) : false;
				$prefix  = 'crobuddy_checkout_settings[upsells][' . $index . ']';
				$issue   = $id ? crobuddy_offer_product_issue( $id ) : '';
				?>
			<tr><th scope="row"><label for="crobuddy-checkout-product-<?php echo esc_attr( (string) $index ); ?>"><?php echo esc_html( sprintf( /* translators: %d: add-on position, starting at one. */ __( 'Add-on %d', 'cro-buddy' ), $index + 1 ) ); ?></label></th><td>
				<select class="wc-product-search" style="width: 100%; max-width: 480px;" id="crobuddy-checkout-product-<?php echo esc_attr( (string) $index ); ?>" name="<?php echo esc_attr( $prefix ); ?>[product_id]" data-action="woocommerce_json_search_products" data-allow_clear="true" data-placeholder="<?php esc_attr_e( 'Search for a simple product…', 'cro-buddy' ); ?>">
					<?php if ( $id ) : ?><option value="<?php echo esc_attr( (string) $id ); ?>" selected><?php echo esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . $id ); ?></option><?php endif; ?>
				</select>
				<?php if ( $issue ) : ?><p class="notice notice-warning inline"><?php echo esc_html( crobuddy_offer_product_issue_message( $issue ) ); ?></p><?php endif; ?>
				<p><label for="crobuddy-checkout-discount-<?php echo esc_attr( (string) $index ); ?>"><?php esc_html_e( 'Optional discount (%)', 'cro-buddy' ); ?></label><br><input type="number" class="small-text" min="0" max="100" step="1" id="crobuddy-checkout-discount-<?php echo esc_attr( (string) $index ); ?>" name="<?php echo esc_attr( $prefix ); ?>[discount]" value="<?php echo esc_attr( (string) ( $row['discount'] ?? '' ) ); ?>" aria-describedby="crobuddy-checkout-discount-help-<?php echo esc_attr( (string) $index ); ?>"></p>
				<p class="description" id="crobuddy-checkout-discount-help-<?php echo esc_attr( (string) $index ); ?>"><?php esc_html_e( 'Leave blank or enter 0 for no extra discount. The percentage comes off the current catalog price, including any sale price, only when added here. Existing accepted add-ons keep their accepted price.', 'cro-buddy' ); ?></p>
				<p><label for="crobuddy-checkout-title-<?php echo esc_attr( (string) $index ); ?>"><?php esc_html_e( 'Optional headline', 'cro-buddy' ); ?></label><br><input class="large-text" id="crobuddy-checkout-title-<?php echo esc_attr( (string) $index ); ?>" name="<?php echo esc_attr( $prefix ); ?>[title]" value="<?php echo esc_attr( $row['title'] ?? '' ); ?>"></p>
				<p><label for="crobuddy-checkout-description-<?php echo esc_attr( (string) $index ); ?>"><?php esc_html_e( 'Optional description', 'cro-buddy' ); ?></label><br><textarea class="large-text" rows="3" id="crobuddy-checkout-description-<?php echo esc_attr( (string) $index ); ?>" name="<?php echo esc_attr( $prefix ); ?>[description]"><?php echo esc_textarea( $row['description'] ?? '' ); ?></textarea></p>
				<p class="description"><?php esc_html_e( 'Leave copy blank to use the product name and short description. Clear the product to remove this add-on.', 'cro-buddy' ); ?></p>
			</td></tr>
			<?php endfor; ?>
			<?php else : ?>
			<tr><th scope="row"><?php esc_html_e( 'Custom checkout content', 'cro-buddy' ); ?></th><td><label><input type="checkbox" name="crobuddy_checkout_settings[content_enabled]" value="1" <?php checked( $settings['content_enabled'] ); ?>> <?php esc_html_e( 'Show published content at checkout', 'cro-buddy' ); ?></label>
			<p class="description"><a href="<?php echo esc_url( crobuddy_section_url( 'privacy' ) . '#crobuddy-reviews-configurator' ); ?>"><?php esc_html_e( 'Generate a review shortcode in Social proof.', 'cro-buddy' ); ?></a> <?php esc_html_e( 'Paste it into a Shortcode block in the editor.', 'cro-buddy' ); ?></p>
			<p class="description"><?php esc_html_e( 'Save settings to enable the section, then publish your edits in the block editor.', 'cro-buddy' ); ?></p>
			<p><a class="button" id="crobuddy-edit-checkout-content" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=crobuddy_edit_checkout_content' ), 'crobuddy_edit_checkout_content' ) ); ?>"><?php esc_html_e( 'Open block editor', 'cro-buddy' ); ?></a></p>
			<?php if ( trim( crobuddy_checkout_content_source() ) && ! has_blocks( crobuddy_checkout_content_source() ) ) : ?>
			<p class="description"><?php esc_html_e( 'Existing rich text is preserved in a Classic block. Select Convert to blocks to make each part editable.', 'cro-buddy' ); ?></p>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Only published content appears at checkout. Use accurate claims; scripts, forms, and embedded checkout blocks are not supported.', 'cro-buddy' ); ?></p>
			</td></tr>
			<?php endif; ?>
		</table>
		<?php submit_button( $is_offers ? __( 'Save checkout add-ons', 'cro-buddy' ) : __( 'Save checkout content', 'cro-buddy' ) ); ?>
	</form>
	<?php
}
// Rendered by the Offers and Cart & checkout workspace sections.

/**
 * Find all cart lines for a product, without touching unrelated cart items.
 *
 * @since 0.8.0
 * @param int $id Product ID.
 * @return array Matching cart lines keyed by cart item key.
 */
function crobuddy_checkout_product_lines( int $id ): array {
	return array_filter( WC()->cart->get_cart(), function ( $item ) use ( $id ) {
		return $id === (int) $item['product_id'];
	} );
}

/**
 * Provide current product prices and selection state in every Store API cart response.
 *
 * @since 0.8.0
 * @return array Public checkout data, with no customer information.
 */
function crobuddy_checkout_cart_data(): array {
	$settings = crobuddy_checkout_settings();
	$result   = array( 'offers' => array(), 'content' => '' );
	if ( ! WC()->cart || WC()->cart->is_empty() ) {
		return $result;
	}
	if ( $settings['content_enabled'] ) {
		$result['content'] = crobuddy_checkout_content_html();
	}
	if ( ! $settings['upsells_enabled'] || \CROBuddy\Funnels::has_funnel_cart() || crobuddy_requested_funnel_run() ) {
		return $result;
	}
	foreach ( $settings['upsells'] as $row ) {
		$product = wc_get_product( $row['product_id'] );
		if ( crobuddy_offer_product_issue_for_product( $product ) ) {
			continue;
		}
		$lines = crobuddy_checkout_product_lines( $product->get_id() );
		$added = false;
		$accepted = null;
		foreach ( $lines as $item ) {
			if ( ! empty( $item['crobuddy_checkout_upsell'] ) ) {
				$added = true;
				$accepted = $item;
				break;
			}
		}
		$discount = crobuddy_checkout_discount( $row['discount'] ?? '' );
		$base_price = (float) $product->get_price();
		if ( $accepted ) {
			$discount = crobuddy_checkout_accepted_discount( $accepted );
			$base_price = (float) ( $discount ? $accepted['crobuddy_checkout_base_price'] : $accepted['data']->get_price() );
		} elseif ( $lines ) {
			// Catalog/funnel additions cannot be converted into discounted add-ons.
			$discount = 0;
			$base_price = (float) reset( $lines )['data']->get_price();
		}
		$raw_price = $base_price * ( 1 - $discount / 100 );
		$current_price = wc_get_price_to_display( $product, array( 'price' => $raw_price, 'display_context' => 'cart' ) );
		$regular_price = wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price(), 'display_context' => 'cart' ) );
		$saving_details = crobuddy_checkout_savings_details( $regular_price, $current_price );
		$savings = $saving_details['amount'];
		$price_html    = wc_price( $current_price );
		if ( $savings > 0 ) {
			$price_html    = wc_format_sale_price( $regular_price, $current_price );
		}
		$result['offers'][] = array(
			'id'          => $product->get_id(),
			'title'       => $row['title'] ?: $product->get_name(),
			'description' => $row['description'] ?: wp_strip_all_tags( $product->get_short_description() ),
			'image'       => wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'loading' => 'lazy', 'alt' => '' ) ) ),
			'price'       => wp_kses_post( $price_html . $product->get_price_suffix( $raw_price ) ),
			'discount'    => $discount,
			'savings'     => $savings > 0 ? wp_kses_post( wc_price( $savings ) ) : '',
			'saving_percentage' => $saving_details['percentage'],
			'added'       => $added,
			'in_cart'     => (bool) $lines,
		);
	}
	return $result;
}

/**
 * Add/remove one configured product through the nonce-protected Store API.
 *
 * Guest access is intentional: Store API authenticates the shopper's cart, not
 * admin capabilities. Prices, quantity, and the product allowlist are server-owned.
 *
 * @since 0.8.0
 * @param mixed $data Extension request data.
 * @return void
 * @throws Exception When the selection is invalid or cannot be added.
 */
function crobuddy_update_checkout_upsell( $data ): void {
	$settings = crobuddy_checkout_settings();
	if ( ! is_array( $data ) || ! isset( $data['id'], $data['selected'] ) || ! is_bool( $data['selected'] ) || ! is_int( $data['id'] ) || $data['id'] < 1 || ! WC()->cart || WC()->cart->is_empty() ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'crobuddy_invalid_addon', esc_html__( 'Please refresh checkout and try again.', 'cro-buddy' ), 400 );
	}
	$id    = absint( $data['id'] );
	$lines = crobuddy_checkout_product_lines( $id );
	if ( ! $data['selected'] ) {
		// Removal remains possible if the merchant disables or changes the offer.
		foreach ( $lines as $key => $item ) {
			if ( ! empty( $item['crobuddy_checkout_upsell'] ) ) {
				WC()->cart->remove_cart_item( $key );
			}
		}
		return;
	}
	if ( ! $settings['upsells_enabled'] || \CROBuddy\Funnels::has_funnel_cart() || ! in_array( $id, array_column( $settings['upsells'], 'product_id' ), true ) ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'crobuddy_unavailable_addon', esc_html__( 'This checkout add-on is no longer available.', 'cro-buddy' ), 400 );
	}
	if ( $lines ) {
		return; // Repeated acceptance never increases quantity or duplicates a line.
	}
	$product = wc_get_product( $id );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Invoke WooCommerce's existing add-to-cart validation hook.
	if ( crobuddy_offer_product_issue_for_product( $product ) || ! apply_filters( 'woocommerce_add_to_cart_validation', true, $id, 1 ) ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'crobuddy_invalid_product', esc_html__( 'This add-on cannot be added. Please choose another item.', 'cro-buddy' ), 400 );
	}
	$cart_data = array( 'crobuddy_checkout_upsell' => true );
	foreach ( $settings['upsells'] as $row ) {
		if ( $id === (int) $row['product_id'] ) {
			$discount = crobuddy_checkout_discount( $row['discount'] ?? '' );
			if ( $discount ) {
				$cart_data['crobuddy_checkout_discount'] = $discount;
				$cart_data['crobuddy_checkout_base_price'] = (float) $product->get_price();
			}
			break;
		}
	}
	if ( ! WC()->cart->add_to_cart( $id, 1, 0, array(), $cart_data ) ) {
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'crobuddy_addon_failed', esc_html__( 'Could not add this item. Please check its availability and try again.', 'cro-buddy' ), 400 );
	}
}

/** Reapply accepted terms idempotently, including after WooCommerce session restoration. */
function crobuddy_apply_checkout_addon_prices( WC_Cart $cart ): void {
	if ( is_admin() && ! wp_doing_ajax() ) { return; }
	foreach ( $cart->get_cart() as $key => $item ) {
		$discount = crobuddy_checkout_accepted_discount( $item );
		if ( ! $discount || ! $item['data'] instanceof WC_Product ) { continue; }
		$price = (float) $item['crobuddy_checkout_base_price'] * ( 1 - $discount / 100 );
		$cart->cart_contents[ $key ]['data'] = clone $item['data'];
		$cart->cart_contents[ $key ]['data']->set_price( $price );
	}
}
add_action( 'woocommerce_before_calculate_totals', 'crobuddy_apply_checkout_addon_prices', 21 );

/** Expose the genuine accepted discount in native cart and checkout details. */
function crobuddy_checkout_addon_item_data( array $data, array $item ): array {
	$discount = crobuddy_checkout_accepted_discount( $item );
	if ( $discount ) {
		$data[] = array( 'key' => __( 'Checkout add-on discount', 'cro-buddy' ), 'value' => sprintf( /* translators: %d: discount percentage. */ __( '%d%% off', 'cro-buddy' ), $discount ) );
	}
	return $data;
}
add_filter( 'woocommerce_get_item_data', 'crobuddy_checkout_addon_item_data', 10, 2 );

/** Preserve the accepted terms on the order line; never alter the product catalog. */
function crobuddy_checkout_addon_order_meta( WC_Order_Item_Product $item, string $key, array $values ): void {
	$discount = crobuddy_checkout_accepted_discount( $values );
	if ( $discount ) {
		$item->add_meta_data( __( 'Checkout add-on discount', 'cro-buddy' ), sprintf( /* translators: %d: discount percentage. */ __( '%d%% off', 'cro-buddy' ), $discount ), true );
		$item->add_meta_data( '_crobuddy_checkout_discount', $discount, true );
		$item->add_meta_data( '_crobuddy_checkout_base_price', $values['crobuddy_checkout_base_price'], true );
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'crobuddy_checkout_addon_order_meta', 10, 3 );

/**
 * Register Store API extension callbacks after WooCommerce Blocks loads.
 *
 * @since 0.8.0
 * @return void
 */
function crobuddy_register_checkout_api(): void {
	woocommerce_store_api_register_update_callback( array(
		'namespace' => 'crobuddy-checkout', 'callback' => 'crobuddy_update_checkout_upsell',
	) );
	woocommerce_store_api_register_endpoint_data( array(
		'endpoint' => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
		'namespace' => 'crobuddy-checkout', 'data_callback' => 'crobuddy_checkout_cart_data',
		'schema_callback' => function () {
			return array(
				'offers'  => array( 'type' => 'array', 'readonly' => true, 'items' => array( 'type' => 'object' ) ),
				'content' => array( 'type' => 'string', 'readonly' => true ),
			);
		},
		'schema_type' => ARRAY_A,
	) );
}
add_action( 'woocommerce_blocks_loaded', 'crobuddy_register_checkout_api' );

/**
 * Register automatically placed native Checkout inner blocks and scoped assets.
 *
 * @since 0.8.0
 * @return void
 */
function crobuddy_register_checkout_assets(): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	wp_register_script( 'crobuddy-checkout-extras', CROBUDDY_URL . 'assets/checkout-extras.js', array( 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-element', 'wp-data', 'wp-i18n' ), (string) filemtime( CROBUDDY_PATH . 'assets/checkout-extras.js' ), true );
	wp_set_script_translations( 'crobuddy-checkout-extras', 'cro-buddy' );
	wp_register_style( 'crobuddy-checkout-extras', CROBUDDY_URL . 'assets/checkout-extras.css', array(), (string) filemtime( CROBUDDY_PATH . 'assets/checkout-extras.css' ) );
	wp_register_style( 'crobuddy-checkout-content', CROBUDDY_URL . 'assets/checkout-content.css', array(), (string) filemtime( CROBUDDY_PATH . 'assets/checkout-content.css' ) );
}

/** Register the automatically placed Checkout inner blocks. */
function crobuddy_register_checkout_blocks(): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	crobuddy_register_checkout_assets();
	foreach ( array( 'checkout-upsells', 'checkout-content' ) as $name ) {
		register_block_type( CROBUDDY_PATH . 'blocks/' . $name );
	}
}
add_action( 'init', 'crobuddy_register_checkout_blocks' );

/**
 * Make extension registration a dependency of checkout hydration.
 *
 * A block viewScript alone is deferred and may execute after checkout captures
 * its available inner blocks, especially with Gutenberg and optimized delivery.
 *
 * @param \Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry $registry Checkout registry.
 */
function crobuddy_register_checkout_integration( $registry ): void {
	require_once CROBUDDY_PATH . 'includes/class-checkout-integration.php';
	$registry->register( new CROBUDDY_Checkout_Integration() );
}
add_action( 'woocommerce_blocks_checkout_block_registration', 'crobuddy_register_checkout_integration' );

/**
 * Insert add-ons before the native checkout action and content after the summary.
 *
 * Server-rendered siblings are hydrated by WooCommerce's inner-block registry;
 * no nested checkout forms, DOM reparenting, or persistent page edits are needed.
 *
 * @since 0.8.0
 * @param string $html Rendered native block.
 * @param array  $block Parsed native block.
 * @return string Checkout markup.
 */
function crobuddy_insert_checkout_extras( string $html, array $block ): string {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
		return $html;
	}
	$settings = crobuddy_checkout_settings();
	if ( 'woocommerce/checkout-actions-block' === $block['blockName'] && $settings['upsells_enabled'] && ! \CROBuddy\Funnels::has_funnel_cart() && ! crobuddy_requested_funnel_run() ) {
		return render_block( array( 'blockName' => 'crobuddy/checkout-upsells', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) . $html;
	}
	if ( 'woocommerce/checkout-order-summary-block' === $block['blockName'] && $settings['content_enabled'] && trim( crobuddy_checkout_content_source() ) ) {
		return $html . render_block( array( 'blockName' => 'crobuddy/checkout-content', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	}
	return $html;
}
add_filter( 'render_block_woocommerce/checkout-actions-block', 'crobuddy_insert_checkout_extras', 10, 2 );
add_filter( 'render_block_woocommerce/checkout-order-summary-block', 'crobuddy_insert_checkout_extras', 10, 2 );
