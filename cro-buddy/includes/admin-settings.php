<?php
/**
 * WooCommerce workspace settings and guided setup.
 *
 * @package CROBuddy
 * @since 0.10.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/advisor.php';
require_once __DIR__ . '/shopper-preview.php';
require_once __DIR__ . '/improve-dashboard.php';

/** Stable section keys are also the save allowlist. */
function crobuddy_settings_sections(): array {
	return array(
		'improve'    => __( 'Improve', 'cro-buddy' ),
		'preview'    => __( 'Shopper preview', 'cro-buddy' ),
		'results'    => __( 'Funnel results', 'cro-buddy' ),
		'reports'    => __( 'Reports', 'cro-buddy' ),
		'journeys'   => __( 'Local journeys', 'cro-buddy' ),
		'change-log' => __( 'Change log', 'cro-buddy' ),
		'connections' => __( 'Connections & privacy', 'cro-buddy' ),
		'changes'    => __( 'Changes', 'cro-buddy' ),
		'checks'     => __( 'All checks', 'cro-buddy' ),
		'overview'   => __( 'Setup & compatibility', 'cro-buddy' ),
		'storefront' => __( 'Store-wide tools', 'cro-buddy' ),
		'products'   => __( 'Product pages', 'cro-buddy' ),
		'checkout'   => __( 'Cart & checkout', 'cro-buddy' ),
		'offers'     => __( 'Offers', 'cro-buddy' ),
		'funnels'    => __( 'Custom funnels', 'cro-buddy' ),
		'experiments' => __( 'A/B tests', 'cro-buddy' ),
		'privacy'    => __( 'Social proof', 'cro-buddy' ),
	);
}

/** Return settings owned by one section; absent controls in other sections must survive. */
function crobuddy_settings_section_keys( string $section ): array {
	$keys = array(
		'storefront' => array( 'promo_enabled', 'promo_text', 'promo_code', 'promo_background', 'instant_search', 'category_navigation', 'footer_policies', 'wishlist' ),
		'products'   => array( 'product_guidance', 'sticky_cart', 'sale_percentage', 'stock_threshold', 'reassurance_one', 'reassurance_two', 'reassurance_three' ),
		'checkout'   => array( 'checkout_labels', 'checkout_trust', 'post_purchase_account', 'mobile_sticky_checkout', 'free_shipping_threshold' ),
		'offers'     => array( 'offer_funnel', 'offer_placement', 'offer_source', 'offer_fallback', 'upsell_product_id', 'upsell_discount', 'upsell_countdown', 'downsell_product_id', 'downsell_discount', 'downsell_countdown' ),
		'privacy'    => array( 'recent_sales', 'social_proof_show_names', 'social_proof_days' ),
	);
	return $keys[ $section ] ?? array();
}

/** Scope only authenticated Settings API submissions; normal programmatic updates stay unchanged. */
function crobuddy_scope_settings_input( array $input ): array {
	if ( ! isset( $_POST['crobuddy_settings_section'] ) ) {
		return $input;
	}
	$section = is_string( $_POST['crobuddy_settings_section'] ) ? sanitize_key( wp_unslash( $_POST['crobuddy_settings_section'] ) ) : '';
	$nonce   = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
	$keys    = crobuddy_settings_section_keys( $section );
	if ( ! $keys || ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, 'crobuddy_settings_group-options' ) ) {
		add_settings_error( 'crobuddy_settings', 'invalid_section', __( 'Settings were not saved. Reload the section and try again.', 'cro-buddy' ) );
		return crobuddy_settings();
	}
	$current = crobuddy_settings();
	foreach ( $keys as $key ) {
		// Each key is rendered by this section; a missing checkbox means off.
		$current[ $key ] = $input[ $key ] ?? 0;
	}
	return $current;
}

/** Current, local requirements; never present a version check as a full compatibility certification. */
function crobuddy_environment_checks(): array {
	$checks = array(
		'wordpress' => array( 'label' => __( 'WordPress', 'cro-buddy' ), 'version' => get_bloginfo( 'version' ), 'minimum' => '7.1' ),
		'php'       => array( 'label' => __( 'PHP', 'cro-buddy' ), 'version' => PHP_VERSION, 'minimum' => '7.4' ),
		'woo'       => array( 'label' => __( 'WooCommerce', 'cro-buddy' ), 'version' => defined( 'WC_VERSION' ) ? WC_VERSION : '', 'minimum' => '11.1' ),
	);
	foreach ( $checks as &$check ) {
		$check['ok'] = '' !== $check['version'] && version_compare( $check['version'], $check['minimum'], '>=' );
	}
	unset( $check );
	return $checks;
}

/** Build a bookmarkable section link. */
function crobuddy_section_url( string $section ): string {
	return add_query_arg( array( 'page' => 'cro-buddy', 'section' => $section ), admin_url( 'admin.php' ) );
}

/** Render checks and setup actions using observed site state. */
function crobuddy_render_overview(): void {
	$settings = crobuddy_settings();
	?>
	<section class="crobuddy-settings-card"><h2><?php esc_html_e( 'Compatibility checks', 'cro-buddy' ); ?></h2>
	<p><?php esc_html_e( 'Version checks inspect installed requirements locally. Test storefront behavior with your active theme and extensions before deployment.', 'cro-buddy' ); ?></p>
	<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Component', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Installed', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Required / recommended', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Status', 'cro-buddy' ); ?></th></tr></thead><tbody>
	<?php foreach ( crobuddy_environment_checks() as $check ) : ?>
	<tr><th scope="row"><?php echo esc_html( $check['label'] ); ?></th><td><?php echo esc_html( $check['version'] ?: __( 'Not active', 'cro-buddy' ) ); ?></td><td><?php echo esc_html( $check['minimum'] . ( false === ( $check['required'] ?? true ) ? __( ' (recommended)', 'cro-buddy' ) : '' ) ); ?></td><td><?php crobuddy_render_check_status( $check['ok'], $check['ok'] ? __( 'Meets minimum', 'cro-buddy' ) : ( false === ( $check['required'] ?? true ) ? __( 'Older parent — testing allowed', 'cro-buddy' ) : __( 'Needs attention', 'cro-buddy' ) ) ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table><p><a class="button" href="<?php echo esc_url( crobuddy_section_url( 'overview' ) ); ?>"><?php esc_html_e( 'Run checks again', 'cro-buddy' ); ?></a></p>
	</section>
	<section class="crobuddy-settings-card"><h2><?php esc_html_e( 'Your setup', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Review the essentials first. Offers and recent-purchase proof are optional.', 'cro-buddy' ); ?></p>
	<?php foreach ( array( 'storefront' => __( 'Review promotion, search and policy links', 'cro-buddy' ), 'products' => __( 'Review product guidance and purchase controls', 'cro-buddy' ), 'checkout' => __( 'Review cart and checkout features', 'cro-buddy' ), 'offers' => __( 'Configure optional upsell and downsell offers', 'cro-buddy' ), 'privacy' => __( 'Configure recent purchases and review testimonials', 'cro-buddy' ) ) as $key => $label ) : ?>
	<div class="crobuddy-setup-row"><span><?php echo esc_html( $label ); ?></span><a class="button" href="<?php echo esc_url( crobuddy_section_url( $key ) ); ?>"><?php esc_html_e( 'Review settings', 'cro-buddy' ); ?></a></div>
	<?php endforeach; ?>
	<p class="description"><?php echo esc_html( ! empty( $settings['offer_funnel'] ) ? __( 'Offers are enabled. Review product availability before sharing your store.', 'cro-buddy' ) : __( 'Offers are off. Enabling them is a separate choice.', 'cro-buddy' ) ); ?></p></section>
	<?php
}

/** Render a standard labeled text or number field with native browser validation. */
function crobuddy_workspace_field( string $key, string $label, array $settings, string $type = 'text', string $help = '', string $max = '' ): void {
	?>
	<tr><th scope="row"><label for="crobuddy-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td><input class="regular-text" type="<?php echo esc_attr( $type ); ?>" id="crobuddy-<?php echo esc_attr( $key ); ?>" name="crobuddy_settings[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( (string) $settings[ $key ] ); ?>" <?php if ( 'number' === $type ) : ?>min="0" step="<?php echo 'free_shipping_threshold' === $key ? '0.01' : '1'; ?>"<?php endif; ?> <?php if ( '' !== $max ) : ?>max="<?php echo esc_attr( $max ); ?>"<?php endif; ?> aria-describedby="crobuddy-<?php echo esc_attr( $key ); ?>-help"><p class="description" id="crobuddy-<?php echo esc_attr( $key ); ?>-help"><?php echo esc_html( $help ); ?></p></td></tr>
	<?php
}

/** Render the persistent sidebar and only the selected section's settings. */
function crobuddy_render_workspace(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$sections = crobuddy_settings_sections();
	// Read-only, allowlisted navigation; Settings API saves enforce capability and nonce.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$section  = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'improve';
	$section  = isset( $sections[ $section ] ) ? $section : 'improve';
	$settings = crobuddy_settings();
	$contextual_preview = in_array( $section, array( 'storefront', 'products', 'checkout', 'privacy' ), true );
	?>
	<?php
	$navigation = array(
		array( __( 'Start here', 'cro-buddy' ), array( 'improve' => 'improve', 'checks' => 'audit' ) ),
		array( __( 'Insights', 'cro-buddy' ), array( 'reports' => 'audit', 'journeys' => 'eye', 'results' => 'checkout', 'change-log' => 'changes' ) ),
		array( __( 'Toolkit', 'cro-buddy' ), array( 'storefront' => 'toolkit', 'products' => 'product', 'checkout' => 'cart', 'privacy' => 'check', 'preview' => 'eye' ) ),
		array( __( 'Growth', 'cro-buddy' ), array( 'offers' => 'logo', 'funnels' => 'arrow', 'experiments' => 'audit' ) ),
		array( __( 'Manage', 'cro-buddy' ), array( 'connections' => 'settings', 'overview' => 'check' ) ),
	);
	$catalog = get_transient( 'crobuddy_catalog_checks' );
	if ( 'improve' === $section && false === $catalog ) {
		$catalog = crobuddy_refresh_catalog_checks();
	}
	?>
	<div class="crobuddy-admin-workspace crobuddy-mockup">
		<aside class="sidebar" aria-label="<?php esc_attr_e( 'CRO Buddy navigation', 'cro-buddy' ); ?>">
			<a class="brand" href="<?php echo esc_url( crobuddy_section_url( 'improve' ) ); ?>"><span class="brand-mark" aria-hidden="true"><?php crobuddy_dashboard_icon( 'logo' ); ?></span><?php esc_html_e( 'CRO Buddy', 'cro-buddy' ); ?></a>
			<div class="store"><span class="store-avatar"><?php echo esc_html( wp_html_excerpt( get_bloginfo( 'name' ), 1 ) ); ?></span><div><strong><?php echo esc_html( get_bloginfo( 'name' ) ); ?></strong><small><?php esc_html_e( 'WooCommerce', 'cro-buddy' ); ?></small></div></div>
			<label class="screen-reader-text" for="crobuddy-workspace-search"><?php esc_html_e( 'Find a tool or report', 'cro-buddy' ); ?></label>
			<input type="search" id="crobuddy-workspace-search" placeholder="<?php esc_attr_e( 'Find a tool or report…', 'cro-buddy' ); ?>" hidden>
			<nav class="side-nav" aria-label="<?php esc_attr_e( 'CRO Buddy settings', 'cro-buddy' ); ?>">
			<?php foreach ( $navigation as list( $label, $links ) ) : ?>
				<div class="crobuddy-nav-group">
					<h2><?php echo esc_html( $label ); ?></h2>
					<?php foreach ( $links as $id => $icon ) : ?>
							<a class="nav-btn" data-crobuddy-section-link href="<?php echo esc_url( crobuddy_section_url( $id ) ); ?>" <?php if ( $id === $section ) : ?>aria-current="page"<?php endif; ?>><?php crobuddy_dashboard_icon( $icon ); ?><?php echo esc_html( $sections[ $id ] ); ?></a>
					<?php endforeach; ?>
					<?php if ( isset( $links['overview'] ) && current_user_can( 'edit_theme_options' ) ) : ?>
						<a class="nav-btn" href="<?php echo esc_url( admin_url( 'site-editor.php' ) ); ?>"><?php crobuddy_dashboard_icon( 'settings' ); ?><?php esc_html_e( 'Storefront Presentation', 'cro-buddy' ); ?></a>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			</nav>
		</aside>
		<div class="workspace">
			<header class="topbar">
				<p class="screen-reader-text" role="status" data-crobuddy-navigation-status data-label="<?php esc_attr_e( 'Opening section…', 'cro-buddy' ); ?>"></p>
				<div class="crumb"><span>WooCommerce</span><span aria-hidden="true">/</span><strong><?php echo esc_html( $sections[ $section ] ); ?></strong></div>
				<?php if ( ! empty( $catalog['checked_at'] ) ) : ?>
					<span class="freshness"><i class="live-dot"></i><?php echo esc_html( sprintf( /* translators: %s: the date and time of the latest catalog check. */ __( 'Catalog checked %s', 'cro-buddy' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $catalog['checked_at'] ) ) ); ?></span>
				<?php endif; ?>
			</header>
			<div class="layout" id="crobuddy-workspace-main" data-section="<?php echo esc_attr( $section ); ?>">
				<?php settings_errors(); ?>
				<?php if ( '1' === ( $_GET['from_report'] ?? '' ) && in_array( $section, array( 'checks', 'products', 'checkout' ), true ) ) : ?>
					<p><a class="btn secondary small" href="<?php echo esc_url( crobuddy_insights_url( crobuddy_insights_report_filters() ) ); ?>"><?php esc_html_e( 'Back to reports', 'cro-buddy' ); ?></a></p>
				<?php endif; ?>
				<?php if ( 'improve' !== $section ) : ?><h1 class="crobuddy-section-title"><?php echo esc_html( $sections[ $section ] ); ?></h1><?php endif; ?>
	<?php if ( 'improve' === $section ) : crobuddy_render_improve_dashboard( $catalog ); ?>
	<?php elseif ( 'checks' === $section ) : crobuddy_render_improve( true ); ?>
	<?php elseif ( isset( crobuddy_insights_sections()[ $section ] ) ) : ?>
		<?php if ( defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ) : ?>
			<?php \CROBuddy\Insights\Admin::render(); ?>
			<?php if ( 'change-log' === $section ) : crobuddy_render_changes(); endif; ?>
			<?php if ( 'connections' === $section ) : crobuddy_render_digest_setting(); endif; ?>
		<?php else : ?>
			<section class="crobuddy-settings-card"><h2><?php esc_html_e( 'Insights is unavailable here', 'cro-buddy' ); ?></h2>
				<?php if ( PHP_VERSION_ID < 80000 ) : ?>
					<p><?php esc_html_e( 'Insights needs PHP 8.0 or later.', 'cro-buddy' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'An active legacy Insights plugin manages collection and reporting on this site.', 'cro-buddy' ); ?></p>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'convertsell-insights', 'tab' => crobuddy_insights_tab() ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Open legacy Insights', 'cro-buddy' ); ?></a>
				<?php endif; ?>
			</section>
		<?php endif; ?>
	<?php elseif ( 'results' === $section ) : crobuddy_render_results(); ?>
	<?php elseif ( 'changes' === $section ) : crobuddy_render_changes(); ?>
	<?php elseif ( 'preview' === $section ) : crobuddy_render_shopper_preview(); ?>
	<?php elseif ( 'funnels' === $section ) : \CROBuddy\FunnelAdmin::render(); ?>
	<?php elseif ( 'experiments' === $section ) : require CROBUDDY_PATH . 'includes/admin-experiments.php'; ?>
	<?php elseif ( 'overview' === $section ) : crobuddy_render_overview(); ?>
	<?php elseif ( ! function_exists( 'wc_get_product' ) ) : ?><div class="notice notice-warning inline"><p><?php esc_html_e( 'Activate WooCommerce to configure storefront features. Your saved settings have been kept.', 'cro-buddy' ); ?></p></div>
	<?php else : ?>
	<?php
	$settings_headings = array(
		'storefront' => __( 'Storefront settings', 'cro-buddy' ),
		'products' => __( 'Product page settings', 'cro-buddy' ),
		'checkout' => __( 'Cart and checkout settings', 'cro-buddy' ),
		'offers' => __( 'Store-wide offers', 'cro-buddy' ),
		'privacy' => __( 'Recent purchases', 'cro-buddy' ),
	);
	?>
	<div class="crobuddy-editor-layout<?php echo 'offers' === $section || $contextual_preview ? ' crobuddy-has-preview' : ''; ?>"><div>
	<form method="post" action="options.php" id="crobuddy-section-settings" data-crobuddy-dirty-form>
	<?php settings_fields( 'crobuddy_settings_group' ); ?>
	<input type="hidden" name="crobuddy_settings_section" value="<?php echo esc_attr( $section ); ?>">
	<section class="crobuddy-settings-card">
	<h2><?php echo esc_html( $settings_headings[ $section ] ); ?></h2>
	<?php if ( 'storefront' === $section ) : ?>
		<p class="description"><?php esc_html_e( 'Enabling the wishlist creates or reuses a published page. Shoppers’ saved items stay in their browser.', 'cro-buddy' ); ?></p>
	<?php endif; ?>
	<table class="form-table" role="presentation">
	<?php
	switch ( $section ) {
		case 'storefront':
			foreach ( array( 'promo_enabled' => __( 'Promotion strip', 'cro-buddy' ), 'instant_search' => __( 'Instant product search', 'cro-buddy' ), 'category_navigation' => __( 'Shop category navigation', 'cro-buddy' ), 'footer_policies' => __( 'Footer policy links', 'cro-buddy' ), 'wishlist' => __( 'Browser wishlist', 'cro-buddy' ) ) as $key => $label ) { crobuddy_checkbox_row( $key, $label, $settings ); }
			?>
			<tr><th scope="row"><label for="crobuddy-promo-background"><?php esc_html_e( 'Promotion background', 'cro-buddy' ); ?></label></th><td>
			<input type="text" id="crobuddy-promo-background" class="crobuddy-color-picker" name="crobuddy_settings[promo_background]" value="<?php echo esc_attr( $settings['promo_background'] ); ?>">
			<p class="description"><?php esc_html_e( 'Choose a custom background, or clear it to follow the parent theme accent. Text color adjusts automatically for contrast.', 'cro-buddy' ); ?></p>
			</td></tr>
			<?php
			crobuddy_workspace_field( 'promo_text', __( 'Promotion text', 'cro-buddy' ), $settings );
			crobuddy_workspace_field( 'promo_code', __( 'Coupon code', 'cro-buddy' ), $settings, 'text', __( 'Optional. Use a real coupon configured in WooCommerce.', 'cro-buddy' ) );
			break;
		case 'products':
			crobuddy_checkbox_row( 'product_guidance', __( 'Product guidance: stock, countdown, reassurance and reviews', 'cro-buddy' ), $settings );
			crobuddy_checkbox_row( 'sticky_cart', __( 'Sticky add to cart', 'cro-buddy' ), $settings );
			crobuddy_checkbox_row( 'sale_percentage', __( 'Percentage sale badge', 'cro-buddy' ), $settings );
			crobuddy_workspace_field( 'stock_threshold', __( 'Low-stock threshold', 'cro-buddy' ), $settings, 'number', __( 'Uses real managed stock. Set to 0 to hide low-stock guidance.', 'cro-buddy' ), '100' );
			foreach ( array( 'reassurance_one', 'reassurance_two', 'reassurance_three' ) as $index => $key ) { crobuddy_workspace_field( $key, sprintf( /* translators: %d: reassurance point number. */ __( 'Reassurance point %d', 'cro-buddy' ), $index + 1 ), $settings, 'text', __( 'Use accurate delivery, returns or support information.', 'cro-buddy' ) ); }
			break;
		case 'checkout':
			crobuddy_checkbox_row( 'checkout_labels', __( 'Required and optional checkout field labels', 'cro-buddy' ), $settings );
			foreach ( array( 'checkout_trust' => __( 'Cart pre-checkout guidance', 'cro-buddy' ), 'post_purchase_account' => __( 'Post-purchase account invitation', 'cro-buddy' ), 'mobile_sticky_checkout' => __( 'Sticky native checkout actions on mobile', 'cro-buddy' ) ) as $key => $label ) { crobuddy_checkbox_row( $key, $label, $settings ); }
			crobuddy_workspace_field( 'free_shipping_threshold', __( 'Free-shipping threshold', 'cro-buddy' ), $settings, 'number', __( 'Match an actual shipping method. Set to 0 to hide progress; this does not configure shipping rates.', 'cro-buddy' ) );
			break;
		case 'offers':
			require CROBUDDY_PATH . 'includes/admin-offers.php';
			break;
		case 'privacy':
			crobuddy_checkbox_row( 'recent_sales', __( 'Recent-purchase social proof', 'cro-buddy' ), $settings );
			crobuddy_checkbox_row( 'social_proof_show_names', __( 'Show customer first names', 'cro-buddy' ), $settings );
			crobuddy_workspace_field( 'social_proof_days', __( 'Recent-purchase window (days)', 'cro-buddy' ), $settings, 'number', __( 'Uses processing and completed orders only. Keep names off unless your privacy policy and consent basis permit them.', 'cro-buddy' ), '365' );
			break;
	}
	?>
	</table>
	<div class="crobuddy-settings-actions<?php echo 'offers' === $section ? ' crobuddy-offer-actions' : ''; ?>">
		<?php submit_button( __( 'Save changes', 'cro-buddy' ), 'primary', 'submit', false ); ?>
		<?php if ( 'offers' === $section ) : ?>
			<button class="button" type="button" data-offer-discard hidden><?php esc_html_e( 'Discard edits', 'cro-buddy' ); ?></button>
		<?php endif; ?>
		<p class="crobuddy-save-status" role="status" aria-live="polite"></p>
	</div>
	</section>
	</form>
	<?php if ( 'privacy' === $section ) : require CROBUDDY_PATH . 'includes/admin-reviews.php'; endif; ?>
	<?php if ( in_array( $section, array( 'checkout', 'offers' ), true ) ) : ?><section class="crobuddy-settings-card"><?php crobuddy_render_checkout_settings( $section ); ?></section><?php endif; ?>
	</div>
	<?php if ( 'offers' === $section ) : ?>
		<div>
			<?php crobuddy_render_offer_editor_preview( $settings ); ?>
			<?php crobuddy_render_interactive_preview( $settings, crobuddy_checkout_settings(), 'checkout-addons' ); ?>
		</div>
	<?php elseif ( $contextual_preview ) : ?>
		<?php crobuddy_render_interactive_preview( $settings, crobuddy_checkout_settings(), $section ); ?>
	<?php endif; ?>
	</div>
	<?php endif; ?>
	</div></div></div>
	<?php
}

function crobuddy_render_offer_editor_preview( array $settings ): void {
	wp_enqueue_script( 'crobuddy-offer-editor', CROBUDDY_URL . 'assets/offer-editor.js', array( 'jquery', 'wp-i18n', 'crobuddy-admin-settings', 'crobuddy-admin-offer-toggle' ), CROBUDDY_VERSION, true );
	wp_set_script_translations( 'crobuddy-offer-editor', 'cro-buddy' );
	wp_localize_script( 'crobuddy-offer-editor', 'crobuddyOfferEditor', array(
		'url' => admin_url( 'admin-ajax.php' ),
		'nonce' => wp_create_nonce( 'crobuddy_offer_editor' ),
		'store' => get_bloginfo( 'name' ),
		'hostname' => wp_parse_url( home_url(), PHP_URL_HOST ),
	) );
	?>
	<aside class="crobuddy-settings-card crobuddy-offer-studio" data-offer-editor aria-label="<?php esc_attr_e( 'Shopper preview', 'cro-buddy' ); ?>">
		<header class="crobuddy-offer-studio-header">
			<h3><?php esc_html_e( 'Shopper preview', 'cro-buddy' ); ?></h3>
			<div role="group" aria-label="<?php esc_attr_e( 'Offer version', 'cro-buddy' ); ?>">
				<button type="button" class="button" data-offer-version="draft" aria-pressed="true"><?php esc_html_e( 'Draft', 'cro-buddy' ); ?></button>
				<button type="button" class="button" data-offer-version="saved" aria-pressed="false"><?php esc_html_e( 'Saved', 'cro-buddy' ); ?></button>
			</div>
		</header>
		<div class="crobuddy-offer-studio-steps" role="group" aria-label="<?php esc_attr_e( 'Offer step', 'cro-buddy' ); ?>">
			<button type="button" class="button" data-offer-step="upsell" aria-pressed="true"><?php esc_html_e( 'Upsell', 'cro-buddy' ); ?></button>
			<button type="button" class="button" data-offer-step="downsell" aria-pressed="false"><?php esc_html_e( 'Downsell', 'cro-buddy' ); ?></button>
		</div>
		<div class="crobuddy-offer-studio-steps" data-offer-basket-row hidden>
			<label for="crobuddy-preview-basket"><?php esc_html_e( 'Sample basket', 'cro-buddy' ); ?></label>
			<select id="crobuddy-preview-basket">
				<option value=""><?php esc_html_e( 'Choose a sample item', 'cro-buddy' ); ?></option>
				<?php foreach ( crobuddy_preview_products() as $product ) : ?>
					<option value="<?php echo esc_attr( (string) $product['id'] ); ?>"><?php echo esc_html( $product['name'] ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="crobuddy-offer-studio-canvas" data-offer-canvas aria-live="polite">
			<noscript><?php crobuddy_render_offer_preview( $settings ); ?></noscript>
		</div>
		<footer class="crobuddy-offer-studio-footer">
			<p><?php esc_html_e( 'Sample shopper view using your catalog. Try both decisions before saving.', 'cro-buddy' ); ?></p>
			<a href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open live storefront', 'cro-buddy' ); ?></a>
		</footer>
	</aside>
	<?php
}

/** Read the chosen catalog data with the same eligibility and price rules as storefront offers. */
function crobuddy_offer_editor_product(): void {
	check_ajax_referer( 'crobuddy_offer_editor', 'nonce' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( null, 403 );
	}
	$id = isset( $_POST['product'] ) && is_scalar( $_POST['product'] ) ? absint( $_POST['product'] ) : 0;
	$discount = isset( $_POST['discount'] ) && is_scalar( $_POST['discount'] ) ? min( 100, absint( $_POST['discount'] ) ) : 0;
	$placement = isset( $_POST['placement'] ) && is_string( $_POST['placement'] ) ? sanitize_key( wp_unslash( $_POST['placement'] ) ) : '';
	$source = isset( $_POST['source'] ) && is_string( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';
	$basket = isset( $_POST['basket'] ) && is_scalar( $_POST['basket'] ) ? absint( $_POST['basket'] ) : 0;
	$reason = '';
	if ( $basket && 'manual' !== $source && isset( crobuddy_offer_sources()[ $source ] ) ) {
		$match = crobuddy_select_offer( array( $basket ), array(
			'offer_source' => $source,
			'offer_placement' => $placement,
			'offer_fallback' => 'manual' === ( $_POST['fallback'] ?? '' ) ? 'manual' : 'skip',
			'upsell_product_id' => $id,
		) );
		$id = $match['id'];
		if ( ! $id ) {
			wp_send_json_success( array( 'no_match' => true ) );
		}
		$reason = 'fallback' === $match['source'] ? __( 'No eligible match. Showing your selected fallback.', 'cro-buddy' ) :
			sprintf( /* translators: 1: offer source, 2: basket product. */ __( 'Selected by %1$s for %2$s.', 'cro-buddy' ), crobuddy_offer_sources()[ $source ], get_the_title( $match['origin'] ) );
	}
	$product = $id ? wc_get_product( $id ) : false;
	$issue = crobuddy_offer_product_issue_for_product( $product );
	if ( $issue ) {
		wp_send_json_error( array( 'message' => crobuddy_offer_product_issue_message( $issue ) ), 422 );
	}
	$raw_price = (float) $product->get_price();
	$base = wc_get_price_to_display( $product );
	$price = wc_get_price_to_display( $product, array( 'price' => $raw_price * ( 1 - $discount / 100 ) ) );
	$format = static function ( $value ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES, 'UTF-8' );
	};
	wp_send_json_success( array(
		'id' => $product->get_id(),
		'reason' => $reason,
		'name' => $product->get_name(),
		'sku' => $product->get_sku(),
		'image' => wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) ?: wc_placeholder_img_src(),
		'price' => $format( $price ),
		'original' => $price < $base ? $format( $base ) : '',
	) );
}
add_action( 'wp_ajax_crobuddy_offer_editor_product', 'crobuddy_offer_editor_product' );

/** Catalog-backed preview, explicitly based on saved settings. */
function crobuddy_render_offer_preview( array $settings ): void {
	$id      = absint( $settings['upsell_product_id'] );
	$product = $id ? wc_get_product( $id ) : false;
	$issue   = crobuddy_offer_product_issue( $id, true );
	?>
	<aside class="crobuddy-settings-card crobuddy-offer-preview" aria-label="<?php esc_attr_e( 'Saved offer preview', 'cro-buddy' ); ?>"><h3><?php esc_html_e( 'Saved offer preview', 'cro-buddy' ); ?></h3><p class="description"><?php esc_html_e( 'Save changes to refresh this preview. Storefront layout follows your active theme.', 'cro-buddy' ); ?></p>
	<?php if ( $issue ) : ?><p><?php echo esc_html( crobuddy_offer_product_issue_message( $issue ) ); ?></p>
	<?php elseif ( $product ) : ?>
	<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail' ) ); ?><h4><?php echo esc_html( $product->get_name() ); ?></h4>
	<p><?php echo wp_kses_post( wc_price( wc_get_price_to_display( $product, array( 'price' => (float) $product->get_price() * ( 1 - (float) $settings['upsell_discount'] / 100 ) ) ) ) ); ?></p>
	<p><?php echo esc_html( ! empty( $settings['offer_funnel'] ) ? __( 'Offers enabled', 'cro-buddy' ) : __( 'Offers off', 'cro-buddy' ) ); ?></p>
	<?php endif; ?></aside>
	<?php
}
