<?php
/** Merchant workspace for A/B tests. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

$campaigns = \CROBuddy\Experiments::campaigns();
$funnels = array_filter( \CROBuddy\Funnels::definitions(), static function ( array $funnel ): bool {
	return 'published' === $funnel['status'];
} );
$action_url = admin_url( 'admin-post.php' );
// This read-only selector opens an existing draft.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$edit_slug = isset( $_GET['edit_campaign'] ) && is_string( $_GET['edit_campaign'] ) ? sanitize_key( wp_unslash( $_GET['edit_campaign'] ) ) : '';
$draft = 'draft' === ( $campaigns[ $edit_slug ]['status'] ?? '' ) ? $campaigns[ $edit_slug ] : array();
// Read-only selection. The list below renders results only for this campaign.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended
$results_slug = isset( $_GET['campaign_results'] ) && is_string( $_GET['campaign_results'] ) ? sanitize_key( wp_unslash( $_GET['campaign_results'] ) ) : '';
$modes = array(
	'landing' => __( 'Landing-page test', 'cro-buddy' ),
	'whole'   => __( 'Whole-funnel test', 'cro-buddy' ),
	'offers'  => __( 'Offers only', 'cro-buddy' ),
);
$guidance = array(
	'landing' => array(
		__( 'Find out which landing page leads to more paid orders. Try a different headline, layout, or sales message.', 'cro-buddy' ),
		__( 'Publish two WordPress pages. Choose one shared checkout funnel, or select a shared product and quantity here for a checkout path without offers.', 'cro-buddy' ),
		__( 'The campaign link sends shoppers to page A or B. From either page, shoppers can buy the same product and quantity and see the same checkout offers.', 'cro-buddy' ),
	),
	'whole' => array(
		__( 'Compare two complete sales journeys using net first-order revenue per visitor. The result reflects all the differences between the journeys.', 'cro-buddy' ),
		__( 'Publish two funnels with different landing pages and the same base product or variation and quantity. Add each funnel’s shortcode to its page. Choose any offers and discounts for each funnel.', 'cro-buddy' ),
		__( 'The campaign link sends shoppers to funnel A or B. Each group sees its own page and offers before ordering the same base product.', 'cro-buddy' ),
	),
	'offers' => array(
		__( 'Find out how adding, removing, or changing an optional offer affects net first-order revenue per visitor.', 'cro-buddy' ),
		__( 'Publish one funnel with a landing page, its shortcode, and a base product. A uses its saved offers. Set B’s offer products and discounts below, or leave the products blank for no offers in B.', 'cro-buddy' ),
		__( 'The campaign link takes both groups to the same page and base purchase. The assigned group determines which optional offers appear.', 'cro-buddy' ),
	),
);
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only setup view.
$requested_mode = isset( $_GET['test_type'] ) && is_string( $_GET['test_type'] ) ? sanitize_key( wp_unslash( $_GET['test_type'] ) ) : 'landing';
$mode = $draft ? ( $draft['mode'] ?? ( $draft['whole'] ? 'whole' : 'landing' ) ) : ( isset( $modes[ $requested_mode ] ) ? $requested_mode : 'landing' );
$crobuddy_switch_in_place = ! $draft && '' === $results_slug;
$crobuddy_needs_landing_pages = $crobuddy_switch_in_place || 'landing' === $mode;
$funnel_pages = $crobuddy_needs_landing_pages ? \CROBuddy\Experiments::landing_pages() : array();
$page_groups = array(
	'funnel' => array( 'label' => __( 'Custom funnel landing pages', 'cro-buddy' ), 'pages' => array() ),
	'other' => array( 'label' => __( 'Other WordPress pages', 'cro-buddy' ), 'pages' => array() ),
);
if ( $crobuddy_needs_landing_pages ) {
	$reserved_pages = array_filter(
		array_map( 'wc_get_page_id', array( 'cart', 'checkout', 'myaccount', 'shop' ) ),
		static function ( $page_id ) { return $page_id > 0; }
	);
	$pages = get_posts( array(
		'post_type' => 'page',
		'post_status' => 'publish',
		'has_password' => false,
		'posts_per_page' => -1,
		'orderby' => array( 'title' => 'ASC', 'ID' => 'ASC' ),
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	) );
	foreach ( $pages as $page ) {
		if ( in_array( $page->ID, $reserved_pages, true ) ) {
			continue;
		}
		$group = isset( $funnel_pages[ $page->ID ] ) ? 'funnel' : 'other';
		$page_groups[ $group ]['pages'][ $page->ID ] = get_the_title( $page );
	}
}
$inline = $draft['inline_funnel'] ?? array();
$inline_product = $inline ? wc_get_product( $inline['product_id'] ) : false;
$crobuddy_nonce = wp_create_nonce( 'crobuddy_campaign_save' );
$crobuddy_panel_modes = $crobuddy_switch_in_place ? array_keys( $modes ) : array( $mode );
?>
<?php if ( ! $draft ) : ?>
	<nav class="direct-settings" aria-label="<?php esc_attr_e( 'Test type', 'cro-buddy' ); ?>" <?php if ( $crobuddy_switch_in_place ) : ?>data-crobuddy-test-types<?php endif; ?>>
		<?php foreach ( $modes as $key => $label ) : ?>
			<a class="button" data-crobuddy-test-type="<?php echo esc_attr( $key ); ?>" <?php if ( $mode === $key ) : ?>aria-current="page"<?php endif; ?> href="<?php echo esc_url( add_query_arg( 'test_type', $key, crobuddy_section_url( 'experiments' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>
<?php endif; ?>
<?php foreach ( $crobuddy_panel_modes as $crobuddy_panel_mode ) :
	$offers_only = 'offers' === $crobuddy_panel_mode;
	$landing_only = 'landing' === $crobuddy_panel_mode;
	$new_shared = $landing_only && ( $inline || ! $funnels );
	$missing_pages = $landing_only && count( $page_groups['funnel']['pages'] ) + count( $page_groups['other']['pages'] ) < 2;
	?>
<div class="crobuddy-editor-layout crobuddy-has-preview" data-crobuddy-test-panel="<?php echo esc_attr( $crobuddy_panel_mode ); ?>" <?php if ( $crobuddy_panel_mode !== $mode ) : ?>hidden<?php endif; ?>>
	<section class="crobuddy-settings-card">
		<h2><?php echo esc_html( $draft ? __( 'Edit campaign draft', 'cro-buddy' ) : $modes[ $crobuddy_panel_mode ] ); ?></h2>
		<dl class="crobuddy-setup-guide">
			<div><dt><?php esc_html_e( 'Objective', 'cro-buddy' ); ?></dt><dd><?php echo esc_html( $guidance[ $crobuddy_panel_mode ][0] ); ?></dd></div>
			<div><dt><?php esc_html_e( 'What to prepare', 'cro-buddy' ); ?></dt><dd><?php echo esc_html( $guidance[ $crobuddy_panel_mode ][1] ); ?></dd></div>
			<div><dt><?php esc_html_e( 'What shoppers see', 'cro-buddy' ); ?></dt><dd><?php echo esc_html( $guidance[ $crobuddy_panel_mode ][2] ); ?></dd></div>
		</dl>
		<?php if ( $missing_pages ) : ?>
			<p class="notice notice-info inline"><?php esc_html_e( 'Publish two public WordPress pages to start. Cart, checkout, account, and shop pages are excluded.', 'cro-buddy' ); ?></p>
		<?php endif; ?>
		<?php if ( $missing_pages || ( ! $landing_only && count( $funnels ) < ( $offers_only ? 1 : 2 ) ) ) : ?>
			<a class="button" href="<?php echo esc_url( crobuddy_section_url( 'funnels' ) ); ?>"><?php esc_html_e( 'Open Funnel builder', 'cro-buddy' ); ?></a>
		<?php endif; ?>
		<?php if ( $landing_only || count( $funnels ) >= ( $offers_only ? 1 : 2 ) ) : ?>
			<form method="post" action="<?php echo esc_url( $action_url ); ?>" class="crobuddy-funnel-fields" <?php if ( $landing_only ) : ?>data-crobuddy-campaign-editor<?php endif; ?>>
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $crobuddy_nonce ); ?>">
				<?php wp_referer_field(); ?>
				<input type="hidden" name="action" value="crobuddy_campaign_save">
				<input type="hidden" name="mode" value="<?php echo esc_attr( $crobuddy_panel_mode ); ?>">
				<input type="hidden" name="campaign_action" value="<?php echo $draft ? 'edit' : 'create'; ?>">
				<label class="crobuddy-funnel-field"><?php esc_html_e( 'Campaign name', 'cro-buddy' ); ?><input name="name" maxlength="120" value="<?php echo esc_attr( $draft['name'] ?? '' ); ?>" required></label>
				<label class="crobuddy-funnel-field"><?php esc_html_e( 'Campaign URL slug (optional)', 'cro-buddy' ); ?><input name="slug" maxlength="64" value="<?php echo esc_attr( $draft ? $edit_slug : '' ); ?>" <?php wp_readonly( (bool) $draft ); ?> placeholder="<?php esc_attr_e( 'Uses the campaign name by default', 'cro-buddy' ); ?>"></label>
				<?php if ( $landing_only ) : ?>
					<?php foreach ( array( 'a' => __( 'Landing page A', 'cro-buddy' ), 'b' => __( 'Landing page B', 'cro-buddy' ) ) as $side => $label ) : ?>
						<label class="crobuddy-funnel-field"><?php echo esc_html( $label ); ?>
							<select name="<?php echo esc_attr( 'page_' . $side ); ?>" required>
								<option value=""><?php esc_html_e( 'Choose a landing page', 'cro-buddy' ); ?></option>
								<?php foreach ( $page_groups as $group ) : ?>
									<?php if ( ! $group['pages'] ) : continue; endif; ?>
									<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
										<?php foreach ( $group['pages'] as $page_id => $title ) : ?>
											<?php $page_funnel = isset( $funnel_pages[ $page_id ] ) ? ( $funnels[ $funnel_pages[ $page_id ] ] ?? array() ) : array(); ?>
										<option value="<?php echo esc_attr( (string) $page_id ); ?>" data-product-id="<?php echo esc_attr( (string) ( $page_funnel['product_id'] ?? '' ) ); ?>" data-product-name="<?php echo esc_attr( $page_funnel ? get_the_title( $page_funnel['product_id'] ) : '' ); ?>" data-quantity="<?php echo esc_attr( (string) ( $page_funnel['quantity'] ?? '' ) ); ?>" <?php selected( $draft[ $side ]['page'] ?? 0, $page_id ); ?>><?php echo esc_html( $title ?: sprintf(
											/* translators: %d: WordPress page ID. */
											__( 'Untitled page #%d', 'cro-buddy' ), $page_id
										) ); ?></option>
										<?php endforeach; ?>
									</optgroup>
								<?php endforeach; ?>
							</select>
						</label>
					<?php endforeach; ?>
					<label class="crobuddy-funnel-field"><?php esc_html_e( 'Shared checkout funnel', 'cro-buddy' ); ?>
						<select name="shared_funnel">
							<option value=""><?php esc_html_e( 'Keep each page’s existing funnel', 'cro-buddy' ); ?></option>
							<option value="new" <?php selected( (bool) $new_shared ); ?>><?php esc_html_e( 'Set up a shared funnel here', 'cro-buddy' ); ?></option>
							<?php foreach ( $funnels as $funnel ) : ?>
								<option value="<?php echo esc_attr( $funnel['id'] ); ?>" data-product-name="<?php echo esc_attr( get_the_title( $funnel['product_id'] ) ); ?>" data-quantity="<?php echo esc_attr( (string) $funnel['quantity'] ); ?>" <?php selected( ! empty( $draft['shared_funnel'] ) ? $draft['a']['id'] : '', $funnel['id'] ); ?>><?php echo esc_html( $funnel['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<div class="crobuddy-funnel-fields" data-crobuddy-inline-funnel <?php if ( ! $new_shared ) : ?>hidden<?php endif; ?>>
						<label class="crobuddy-funnel-field"><?php esc_html_e( 'Shared product', 'cro-buddy' ); ?>
							<select class="wc-product-search" style="width:100%" name="shared_product" data-action="woocommerce_json_search_products_and_variations" data-allow_clear="true" data-placeholder="<?php esc_attr_e( 'Search products…', 'cro-buddy' ); ?>">
								<?php if ( $inline_product ) : ?><option value="<?php echo esc_attr( (string) $inline_product->get_id() ); ?>" selected><?php echo esc_html( $inline_product->get_name() ); ?></option><?php endif; ?>
							</select>
						</label>
						<label class="crobuddy-funnel-field"><?php esc_html_e( 'Quantity per shopper', 'cro-buddy' ); ?><input name="shared_quantity" type="number" min="1" max="10" step="1" value="<?php echo esc_attr( (string) ( $inline['quantity'] ?? 1 ) ); ?>"></label>
						<p class="description"><?php esc_html_e( 'This creates a checkout path for this campaign with no upsell or downsell. To include offers, choose an existing shared funnel.', 'cro-buddy' ); ?></p>
					</div>
					<section class="crobuddy-funnel-cta-sample" aria-label="<?php esc_attr_e( 'Shared product preview', 'cro-buddy' ); ?>">
						<strong><?php esc_html_e( 'Both landing pages will sell', 'cro-buddy' ); ?></strong>
						<p role="status" data-crobuddy-shared-product data-empty="<?php esc_attr_e( 'Choose a product or matching checkout funnels.', 'cro-buddy' ); ?>" data-quantity-label="<?php esc_attr_e( 'Quantity', 'cro-buddy' ); ?>"></p>
					</section>
					<p class="description"><?php esc_html_e( 'Campaign visitors see the shared checkout button below the page content when the button is missing.', 'cro-buddy' ); ?></p>
				<?php else : ?>
					<?php foreach ( $offers_only ? array( 'a' => __( 'Shared funnel', 'cro-buddy' ) ) : array( 'a' => __( 'A · Control funnel', 'cro-buddy' ), 'b' => __( 'B · Comparison funnel', 'cro-buddy' ) ) as $side => $label ) : ?>
						<label class="crobuddy-funnel-field"><?php echo esc_html( $label ); ?>
							<select name="<?php echo esc_attr( $side ); ?>" required>
								<option value=""><?php esc_html_e( 'Choose a funnel', 'cro-buddy' ); ?></option>
								<?php foreach ( $funnels as $funnel ) : ?>
									<option value="<?php echo esc_attr( $funnel['id'] ); ?>" <?php selected( $draft[ $side ]['id'] ?? '', $funnel['id'] ); ?>><?php echo esc_html( $funnel['name'] . ' · ' . get_the_title( $funnel['landing_id'] ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</label>
					<?php endforeach; ?>
				<?php endif; ?>
				<?php if ( $offers_only ) : ?>
					<h3><?php esc_html_e( 'B · Comparison offers', 'cro-buddy' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Choose each product and optional percentage off its current price. Leave a product blank to skip that offer in B.', 'cro-buddy' ); ?></p>
					<?php foreach ( array( 'upsell' => __( 'Upsell', 'cro-buddy' ), 'downsell' => __( 'Downsell', 'cro-buddy' ) ) as $branch => $label ) :
						$field = $branch . '_product_id';
						$product = wc_get_product( absint( $draft['offers_b'][ $field ] ?? 0 ) );
						?>
						<div class="crobuddy-funnel-product-row">
							<label class="crobuddy-funnel-field"><?php echo esc_html( $label ); ?>
								<select class="wc-product-search" style="width:100%" name="<?php echo esc_attr( $field ); ?>" data-action="woocommerce_json_search_products" data-allow_clear="true" data-placeholder="<?php esc_attr_e( 'Search products…', 'cro-buddy' ); ?>">
									<?php if ( $product ) : ?><option value="<?php echo esc_attr( (string) $product->get_id() ); ?>" selected><?php echo esc_html( $product->get_name() ); ?></option><?php endif; ?>
								</select>
							</label>
							<label class="crobuddy-funnel-field"><?php esc_html_e( 'Discount (%)', 'cro-buddy' ); ?><input name="<?php echo esc_attr( $branch . '_discount' ); ?>" type="number" min="0" max="100" value="<?php echo esc_attr( (string) ( $draft['offers_b'][ $branch . '_discount' ] ?? 0 ) ); ?>"></label>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
				<label class="crobuddy-funnel-field"><?php esc_html_e( 'Traffic to A (%)', 'cro-buddy' ); ?><input name="split" type="number" min="1" max="99" value="<?php echo esc_attr( (string) ( $draft['split'] ?? 50 ) ); ?>" required></label>
				<p class="description"><?php esc_html_e( 'The rest goes to B. Each eligible returning visitor stays in their assigned variant during the assignment window.', 'cro-buddy' ); ?></p>
				<div class="crobuddy-panel-actions"><button class="button button-primary" type="submit" <?php disabled( $missing_pages ); ?>><?php esc_html_e( 'Save draft', 'cro-buddy' ); ?></button><?php if ( $draft ) : ?><a href="<?php echo esc_url( crobuddy_section_url( 'experiments' ) ); ?>"><?php esc_html_e( 'Cancel edit', 'cro-buddy' ); ?></a><?php endif; ?></div>
			</form>
		<?php endif; ?>
	</section>
	<aside class="crobuddy-settings-card">
		<h2><?php esc_html_e( 'Before you share the campaign', 'cro-buddy' ); ?></h2>
		<ol>
			<li><?php echo esc_html( $offers_only ? __( 'Preview the shared landing page and check the offers for each variant.', 'cro-buddy' ) : __( 'Preview both landing pages and check the checkout path for each variant.', 'cro-buddy' ) ); ?></li>
			<li><?php esc_html_e( 'Launch the draft and copy its campaign link for both versions of the promotion.', 'cro-buddy' ); ?></li>
			<li><?php esc_html_e( 'Review paid conversion and the visitor counts for both variants.', 'cro-buddy' ); ?></li>
		</ol>
		<p><?php esc_html_e( 'Local tracking and statistics consent are required for enrollment. Other visitors, including store managers, go to the control page without being counted.', 'cro-buddy' ); ?></p>
		<a href="<?php echo esc_url( crobuddy_section_url( 'connections' ) ); ?>"><?php esc_html_e( 'Manage tracking', 'cro-buddy' ); ?></a>
	</aside>
</div>
<?php endforeach; ?>
<?php foreach ( $campaigns as $slug => $campaign ) :
	$states = array( 'draft' => __( 'Draft', 'cro-buddy' ), 'running' => __( 'Running', 'cro-buddy' ), 'paused' => __( 'Paused', 'cro-buddy' ) );
	$running = 'running' === $campaign['status'];
	$results_id = 'crobuddy-results-' . $slug;
	$results_url = add_query_arg(
		array( 'test_type' => $mode, 'campaign_results' => $slug ),
		crobuddy_section_url( 'experiments' )
	) . '#' . $results_id;
	$qa_key = $campaign['qa_key'] ?? '';
	$campaign_mode = $campaign['mode'] ?? ( $campaign['whole'] ? 'whole' : 'landing' );
	?>
	<section class="crobuddy-settings-card" id="<?php echo esc_attr( $results_id ); ?>">
		<div class="crobuddy-panel-header">
			<div>
				<h2><?php echo esc_html( $campaign['name'] ); ?></h2>
				<p><span class="crobuddy-status-pill" data-state="<?php echo esc_attr( $campaign['status'] ); ?>"><?php echo esc_html( $states[ $campaign['status'] ] ); ?></span> <?php echo esc_html( $modes[ $campaign_mode ] ); ?><?php if ( $qa_key ) : ?> · <?php esc_html_e( 'Private QA', 'cro-buddy' ); ?><?php endif; ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<?php wp_nonce_field( 'crobuddy_campaign_save' ); ?>
				<input type="hidden" name="action" value="crobuddy_campaign_save">
				<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
				<?php if ( ! $qa_key || $running ) : ?>
				<button class="button <?php echo $running ? '' : 'button-primary'; ?>" name="campaign_action" value="<?php echo $running ? 'pause' : 'launch'; ?>"><?php echo esc_html( $running ? __( 'Pause', 'cro-buddy' ) : ( 'draft' === $campaign['status'] ? __( 'Launch', 'cro-buddy' ) : __( 'Resume', 'cro-buddy' ) ) ); ?></button>
				<?php endif; ?>
				<?php if ( 'draft' === $campaign['status'] || ( $qa_key && ! $running ) ) : ?>
					<button class="button" name="campaign_action" value="launch-qa"><?php echo esc_html( $qa_key ? __( 'Resume private QA', 'cro-buddy' ) : __( 'Launch private QA', 'cro-buddy' ) ); ?></button>
				<?php endif; ?>
			</form>
		</div>
		<p class="crobuddy-panel-actions">
			<?php if ( 'draft' === $campaign['status'] ) : ?><a href="<?php echo esc_url( add_query_arg( 'edit_campaign', $slug, crobuddy_section_url( 'experiments' ) ) ); ?>"><?php esc_html_e( 'Edit draft', 'cro-buddy' ); ?></a><?php endif; ?>
			<?php foreach ( 'offers' === $campaign_mode ? array( 'a' => __( 'Preview shared landing page', 'cro-buddy' ) ) : array( 'a' => __( 'Preview A', 'cro-buddy' ), 'b' => __( 'Preview B', 'cro-buddy' ) ) as $side => $label ) : ?>
				<a href="<?php echo esc_url( ! empty( $campaign['shared_funnel'] ) && 'draft' !== $campaign['status'] ? add_query_arg( 'crobuddy_landing', $slug, get_permalink( $campaign[ $side ]['page'] ) ) : get_permalink( $campaign[ $side ]['page'] ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ( 'landing' === $campaign_mode ) :
			$funnel = \CROBuddy\Funnels::definition( $campaign['a']['id'] );
			$product = $funnel ? wc_get_product( $funnel['product_id'] ) : false;
			if ( $product ) :
				?>
				<p><?php echo esc_html( sprintf( /* translators: 1: product name, 2: quantity. */ __( 'Both pages sell %1$s · Quantity %2$d', 'cro-buddy' ), $product->get_name(), $funnel['quantity'] ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( 'offers' === $campaign_mode ) : ?>
			<div class="crobuddy-funnel-options">
				<?php foreach ( array( 'a' => $campaign['offers_a'] ?? array(), 'b' => $campaign['offers_b'] ) as $side => $offers ) : ?>
					<div>
						<strong><?php echo esc_html( 'a' === $side ? __( 'A · Saved funnel offers', 'cro-buddy' ) : __( 'B · Comparison offers', 'cro-buddy' ) ); ?></strong>
						<ul>
							<?php foreach ( array( 'upsell' => __( 'Upsell', 'cro-buddy' ), 'downsell' => __( 'Downsell', 'cro-buddy' ) ) as $branch => $label ) :
								$id = absint( $offers[ $branch . '_product_id' ] ?? 0 );
								$discount = (int) ( $offers[ $branch . '_discount' ] ?? 0 );
								?>
								<li><?php echo esc_html( $label ); ?> · <?php echo esc_html( $id ? get_the_title( $id ) : __( 'None', 'cro-buddy' ) ); ?><?php if ( $id && $discount ) : ?> · <?php echo esc_html( number_format_i18n( $discount ) . '%' ); ?><?php endif; ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php if ( 'draft' === $campaign['status'] ) : ?>
			<label class="crobuddy-funnel-field"><?php esc_html_e( 'Campaign link preview', 'cro-buddy' ); ?>
				<input class="regular-text" type="url" readonly value="<?php echo esc_attr( \CROBuddy\Experiments::campaign_url( $slug ) ); ?>">
			</label>
			<p class="description"><?php esc_html_e( 'Launch the campaign before sharing this link.', 'cro-buddy' ); ?></p>
		<?php else : ?>
			<?php if ( ! $qa_key || $running ) : ?>
				<label class="crobuddy-funnel-field"><?php echo esc_html( $qa_key ? __( 'Private QA link', 'cro-buddy' ) : __( 'Campaign link', 'cro-buddy' ) ); ?><input class="regular-text" type="url" readonly value="<?php echo esc_attr( \CROBuddy\Experiments::campaign_url( $slug, $qa_key ) ); ?>"></label>
			<?php endif; ?>
			<?php if ( $qa_key ) : ?>
				<p class="description"><?php esc_html_e( 'Use the private link in a separate browser session with an empty cart and a sandbox payment method. CRO Buddy excludes this session from its live reports and GA4 tracking. Exclude it from any other analytics integration before testing.', 'cro-buddy' ); ?></p>
			<?php endif; ?>
			<?php if ( $results_slug === $slug ) : ?>
				<?php \CROBuddy\Experiments::render_results( $slug, $campaign ); ?>
			<?php else : ?>
				<p><a class="button" data-crobuddy-campaign-results-link href="<?php echo esc_url( $results_url ); ?>"><?php esc_html_e( 'View results', 'cro-buddy' ); ?></a></p>
			<?php endif; ?>
		<?php endif; ?>
	</section>
<?php endforeach; ?>
