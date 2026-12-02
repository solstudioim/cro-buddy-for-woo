<?php
/** Same-site upgrade from ConvertSell Toolkit. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

/** Seed compatible options when CRO Buddy has no saved value. */
function crobuddy_import_legacy_options(): void {
	$settings = get_option( 'pot_settings' );
	if ( is_array( $settings ) && false === get_option( 'crobuddy_settings' ) ) {
		add_option( 'crobuddy_settings', crobuddy_sanitize_settings( wp_parse_args( $settings, crobuddy_defaults() ) ), '', false );
	}

	$checkout = get_option( 'pot_checkout_settings' );
	if ( is_array( $checkout ) ) {
		add_option( 'crobuddy_checkout_settings', crobuddy_sanitize_checkout_settings( $checkout ), '', false );
	}

	$wishlist = absint( get_option( 'pot_wishlist_page_id', 0 ) );
	if ( $wishlist ) {
		add_option( 'crobuddy_wishlist_page_id', $wishlist, '', false );
	}
}

/** Copy one legacy document and preserve all existing CRO Buddy choices. */
function crobuddy_import_legacy_content(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || function_exists( 'pot_settings' ) ) {
		return;
	}
	crobuddy_import_legacy_options();
	if ( ! get_option( 'crobuddy_checkout_content_id' ) ) {
		$legacy = get_post( absint( get_option( 'pot_checkout_content_id', 0 ) ) );
		if ( $legacy && 'pot_checkout_info' === $legacy->post_type && in_array( $legacy->post_status, array( 'draft', 'publish' ), true ) && ! $legacy->post_password ) {
			$id = wp_insert_post( wp_slash( array(
				'post_type' => 'crobuddy_cart_info',
				'post_status' => $legacy->post_status,
				'post_title' => $legacy->post_title,
				'post_content' => $legacy->post_content,
			) ), true );
			if ( ! is_wp_error( $id ) && $id ) {
				add_option( 'crobuddy_checkout_content_id', $id, '', false );
			}
		}
	}

	crobuddy_import_legacy_funnels();
}

function crobuddy_import_legacy_funnels(): void {
	$legacy = get_option( 'pot_funnels' );
	if ( ! is_array( $legacy ) || ! $legacy ) {
		return;
	}
	$previous = (array) get_option( 'crobuddy_legacy_funnel_import', array() );
	$seen = (array) ( $previous['seen'] ?? array() );
	$stored = get_option( 'crobuddy_funnels', false );
	$definitions = is_array( $stored ) ? $stored : array();
	$merged = $definitions;
	$published_pages = array();
	foreach ( $definitions as $existing ) {
		if ( 'published' === ( $existing['status'] ?? '' ) ) {
			$published_pages[ (int) $existing['landing_id'] ] = true;
		}
	}
	$conflicts = (array) ( $previous['conflicts'] ?? array() );
	foreach ( array_slice( $legacy, 0, 25, true ) as $id => $definition ) {
		if ( ! is_array( $definition ) || ! \CROBuddy\Funnels::valid_id( $id ) || $id !== ( $definition['id'] ?? null ) || isset( $seen[ $id ] ) ) {
			continue;
		}
		if ( isset( $definitions[ $id ] ) ) {
			$seen[ $id ] = true;
			continue;
		}
		if ( count( $merged ) >= 25 ) {
			break;
		}
		$page_id = absint( $definition['landing_id'] ?? 0 );
		$overlap = 'published' === ( $definition['status'] ?? '' ) && isset( $published_pages[ $page_id ] );
		if ( $overlap ) {
			$definition['status'] = 'draft';
		}
		$valid = \CROBuddy\FunnelAdmin::config( $definition );
		if ( is_wp_error( $valid ) ) {
			continue;
		}
		$valid['revision'] = max( 1, (int) ( $definition['revision'] ?? 1 ) );
		$merged[ $id ] = $valid;
		$seen[ $id ] = true;
		if ( $overlap ) {
			$conflicts[ $id ] = $valid['name'];
		} elseif ( 'published' === $valid['status'] ) {
			$published_pages[ $page_id ] = true;
		}
	}
	if ( $merged !== $definitions ) {
		\CROBuddy\Funnels::install();
		if ( false === $stored ) {
			$saved = add_option( 'crobuddy_funnels', $merged, '', false );
		} else {
			global $wpdb;
			$saved = 1 === $wpdb->update(
				$wpdb->options,
				array( 'option_value' => maybe_serialize( $merged ) ),
				array( 'option_name' => 'crobuddy_funnels', 'option_value' => maybe_serialize( $stored ) ),
				array( '%s' ), array( '%s', '%s' )
			);
			wp_cache_delete( 'crobuddy_funnels', 'options' );
		}
		if ( ! $saved ) {
			return;
		}
	}
	$state = array( 'seen' => $seen, 'conflicts' => $conflicts );
	if ( $state !== $previous ) {
		update_option( 'crobuddy_legacy_funnel_import', $state, false );
	}
}

function crobuddy_render_legacy_funnel_conflicts(): void {
	$import = (array) get_option( 'crobuddy_legacy_funnel_import', array() );
	$definitions = \CROBuddy\Funnels::definitions();
	$drafts = array();
	foreach ( (array) ( $import['conflicts'] ?? array() ) as $id => $name ) {
		if ( 'draft' === ( $definitions[ $id ]['status'] ?? '' ) ) {
			$drafts[] = $name;
		}
	}
	if ( $drafts ) {
		?>
		<div class="notice notice-info inline">
			<p><?php esc_html_e( 'These legacy funnels were imported as drafts because their landing pages already had a published funnel. Edit the draft to choose a different landing page, or pause the current funnel before publishing.', 'cro-buddy' ); ?></p>
			<ul><?php foreach ( $drafts as $name ) : ?><li><?php echo esc_html( $name ); ?></li><?php endforeach; ?></ul>
		</div>
		<?php
	}
}

add_action( 'admin_init', 'crobuddy_import_legacy_content' );

/** Keep shortcodes already embedded in published content working after cutover. */
function crobuddy_register_legacy_shortcodes(): void {
	add_shortcode( 'convertsell_funnel', 'crobuddy_render_legacy_funnel_shortcode' );
	if ( function_exists( 'pot_settings' ) ) {
		return;
	}
	foreach ( array( 'convertsell_wishlist', 'purple_optimize_wishlist' ) as $tag ) {
		add_shortcode( $tag, 'crobuddy_wishlist_shortcode' );
	}
	foreach ( array( 'convertsell_reviews', 'purple_optimize_reviews' ) as $tag ) {
		add_shortcode( $tag, 'crobuddy_reviews_shortcode' );
	}
}
add_action( 'init', 'crobuddy_register_legacy_shortcodes', 25 );


/** A matching CRO Buddy funnel owns the legacy tag, including its paused/draft state. */
function crobuddy_render_legacy_funnel_shortcode( $attributes ): string {
	$id = is_array( $attributes ) && is_string( $attributes['id'] ?? null ) ? $attributes['id'] : '';
	if ( \CROBuddy\Funnels::definition( $id ) ) {
		return \CROBuddy\Funnels::shortcode( $attributes );
	}
	if ( is_callable( array( '\ConvertSell\Toolkit\Funnels', 'shortcode' ) ) ) {
		return \ConvertSell\Toolkit\Funnels::shortcode( $attributes );
	}
	return '';
}

/** Disable overlapping ConvertSell recommendations for a CRO Buddy funnel page request. */
function crobuddy_scope_legacy_offer_display(): void {
	if ( ! function_exists( 'pot_settings' ) ) {
		return;
	}
	$scoped = crobuddy_requested_funnel_run() || \CROBuddy\Funnels::cart_run_keys();
	if ( ! $scoped && is_wc_endpoint_url( 'order-received' ) ) {
		$order = crobuddy_post_purchase_source_order();
		$scoped = $order && crobuddy_order_has_custom_funnel( $order );
	}
	if ( ! $scoped ) {
		return;
	}
	add_filter( 'option_pot_settings', static function ( $settings ) {
		if ( is_array( $settings ) ) {
			$settings['offer_funnel'] = 0;
		}
		return $settings;
	} );
	add_filter( 'option_pot_checkout_settings', static function ( $settings ) {
		if ( is_array( $settings ) ) {
			$settings['upsells_enabled'] = 0;
		}
		return $settings;
	} );
}
add_action( 'template_redirect', 'crobuddy_scope_legacy_offer_display', 4 );
