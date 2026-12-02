<?php
/**
 * Read-only checkout setup checks and merchant verification guidance.
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

/** Read a bounded set of native settings. Custom checkout routes need shopper verification. */
function crobuddy_checkout_checks(): array {
	$checks = array();
	foreach ( array( 'cart' => __( 'Cart page', 'cro-buddy' ), 'checkout' => __( 'Checkout page', 'cro-buddy' ) ) as $key => $label ) {
		$id   = wc_get_page_id( $key );
		$page = $id > 0 ? get_post( $id ) : null;
		$checks[] = array(
			'label' => $label,
			'ready' => $page && 'page' === $page->post_type && 'publish' === $page->post_status && '' === $page->post_password,
		);
	}
	return $checks;
}

/** Show the outcome of a configuration check alongside its evidence. */
function crobuddy_render_check_status( bool $passed, string $label ): void {
	?>
	<span class="crobuddy-check-status<?php echo $passed ? ' is-passed' : ' needs-review'; ?>">
		<?php if ( $passed ) : crobuddy_dashboard_icon( 'check' ); endif; ?>
		<?php echo esc_html( $label ); ?>
	</span>
	<?php
}

/** Render the first recommended action and its shopper-side check. */
function crobuddy_render_improve( bool $show_all ): void {
	$checks = crobuddy_checkout_checks();
	$guests = 'yes' === get_option( 'woocommerce_enable_guest_checkout' );
	$pages_need_review = in_array( false, array_column( $checks, 'ready' ), true );
	?>
	<section class="crobuddy-improve-hero">
		<h3><?php echo esc_html( $pages_need_review ? __( 'Review your assigned shopping pages', 'cro-buddy' ) : __( 'Checkout setup', 'cro-buddy' ) ); ?></h3>
		<p><?php echo esc_html( $pages_need_review ? __( 'The standard WooCommerce cart or checkout assignment needs review. If you use a custom route, test that route before changing the assignment.', 'cro-buddy' ) : __( 'Your standard WooCommerce cart and checkout pages are public.', 'cro-buddy' ) ); ?></p>
		<a class="button" href="<?php echo esc_url( admin_url( $pages_need_review ? 'admin.php?page=wc-settings&tab=advanced' : 'admin.php?page=wc-settings&tab=account' ) ); ?>"><?php echo esc_html( $pages_need_review ? __( 'Open page setup', 'cro-buddy' ) : __( 'Open account settings', 'cro-buddy' ) ); ?></a>
	</section>
	<?php if ( $show_all ) : ?>
		<section class="crobuddy-settings-card">
			<h3><?php esc_html_e( 'WooCommerce configuration', 'cro-buddy' ); ?></h3>
			<ul class="crobuddy-check-list">
				<?php foreach ( $checks as $check ) : ?>
					<li><strong><?php echo esc_html( $check['label'] ); ?></strong><?php crobuddy_render_check_status( $check['ready'], $check['ready'] ? __( 'Assigned to a public page', 'cro-buddy' ) : __( 'Assignment needs review', 'cro-buddy' ) ); ?></li>
				<?php endforeach; ?>
				<li><strong><?php esc_html_e( 'Guest checkout', 'cro-buddy' ); ?></strong><span><?php echo esc_html( $guests ? __( 'Enabled in settings', 'cro-buddy' ) : __( 'Disabled in settings', 'cro-buddy' ) ); ?></span></li>
			</ul>
		</section>
	<?php crobuddy_render_checkout_route_evidence(); ?>
	<?php crobuddy_render_shipping_evidence(); ?>
	<?php crobuddy_render_catalog_findings(); ?>
	<?php crobuddy_render_best_seller_checks(); ?>
	<?php crobuddy_render_order_evidence(); ?>
	<?php endif; ?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Verify as a shopper', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'In a private window, add an in-stock item on your phone and reach checkout. Check that account requirements fit that basket. Use a test environment if you need to place an order.', 'cro-buddy' ); ?></p>
		<?php crobuddy_render_checkout_review( ! $pages_need_review ); ?>
		<a href="<?php echo esc_url( crobuddy_section_url( $show_all ? 'improve' : 'checks' ) ); ?>"><?php echo esc_html( $show_all ? __( 'Back to Improve', 'cro-buddy' ) : __( 'View all checks', 'cro-buddy' ) ); ?></a>
	</section>
	<?php
}

/** Report the value of a bounded unpaid-order sample, grouped by currency. */
function crobuddy_unpaid_order_evidence(): array {
	$orders = wc_get_orders(
		array(
			'status'       => array( 'wc-failed', 'wc-pending' ),
			'type'         => 'shop_order',
			'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
			'limit'        => 101,
			'orderby'      => 'date',
			'order'        => 'DESC',
		)
	);
	$groups = array();
	$records = array();
	foreach ( array_slice( $orders, 0, 100 ) as $order ) {
		if ( $order->get_meta( \CROBuddy\Experiments::QA_META, true ) || $order->get_date_paid() || $order->get_total() <= 0 ) {
			continue;
		}
		$currency = $order->get_currency();
		$records[ $order->get_id() ] = array( $order->get_status(), $currency, $order->get_total(), $order->get_order_number(), $order->get_edit_order_url() );
		$groups[ $currency ] = $groups[ $currency ] ?? array( 'count' => 0, 'value' => 0 );
		++$groups[ $currency ]['count'];
		$groups[ $currency ]['value'] += (float) $order->get_total();
	}
	$sampled = count( $orders ) > 100;
	ksort( $records );
	return array( 'groups' => $groups, 'records' => $records, 'sampled' => $sampled, 'fingerprint' => hash( 'sha256', wp_json_encode( array( $records, $sampled ) ) ) );
}

/** Render order evidence on demand without reading buyer identities. */
function crobuddy_render_order_evidence(): void {
	$report = crobuddy_unpaid_order_evidence();
	?>
	<section class="crobuddy-settings-card" id="crobuddy-order-evidence">
		<h3><?php esc_html_e( 'Unpaid order value to review', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Failed and pending orders created in the last 30 days with a positive total and no paid date. Review payment notes, later purchases and test orders before drawing conclusions about recovery.', 'cro-buddy' ); ?></p>
		<?php if ( $report['sampled'] ) : ?>
			<p><?php esc_html_e( 'Showing up to 100 recent orders. This is a sample, so a store-wide projection is unavailable.', 'cro-buddy' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $report['groups'] ) : ?>
			<p><?php esc_html_e( 'No matching unpaid orders in the inspected records.', 'cro-buddy' ); ?></p>
		<?php endif; ?>
		<ul>
			<?php foreach ( $report['groups'] as $currency => $group ) : ?>
				<li>
					<strong><?php echo wp_kses_post( wc_price( $group['value'], array( 'currency' => $currency ) ) ); ?> · <?php echo esc_html( $currency ); ?></strong>
					<?php echo esc_html( sprintf( /* translators: %s: number of unpaid orders. */ _n( 'across %s order', 'across %s orders', $group['count'], 'cro-buddy' ), number_format_i18n( $group['count'] ) ) ); ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( $report['groups'] && ! $report['sampled'] ) : ?>
			<details>
				<summary><?php esc_html_e( 'Illustrative 5%–10% recovery scenario', 'cro-buddy' ); ?></summary>
				<p><?php esc_html_e( 'Example assumptions applied to the full value above, before checking which orders are recoverable.', 'cro-buddy' ); ?></p>
				<ul>
					<?php foreach ( $report['groups'] as $currency => $group ) : ?>
						<li><?php echo esc_html( $currency ); ?> · <?php echo wp_kses_post( wc_price( .05 * $group['value'], array( 'currency' => $currency ) ) ); ?> – <?php echo wp_kses_post( wc_price( .10 * $group['value'], array( 'currency' => $currency ) ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<?php crobuddy_render_unpaid_review( $report ); ?>
	</section>
	<?php
}

/** Save ownership and optionally acknowledge the exact evidence the merchant saw. */
function crobuddy_save_unpaid_review(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You cannot manage this review.', 'cro-buddy' ), '', array( 'response' => 403 ) );
	}
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'Submit the review form to save changes.', 'cro-buddy' ), '', array( 'response' => 405 ) );
	}
	check_admin_referer( 'crobuddy_unpaid_review' );
	$read = static function ( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
	};
	$review = (array) get_option( 'crobuddy_unpaid_review', array() );
	$review['owner'] = 'automatewoo' === $read( 'owner' ) ? 'automatewoo' : 'manual';
	$review['note']  = wp_html_excerpt( $read( 'note' ), 600, '' );
	$result         = 'saved';
	if ( 'yes' === $read( 'confirm_review' ) ) {
		$report = crobuddy_unpaid_order_evidence();
		if ( $report['records'] && hash_equals( $report['fingerprint'], $read( 'fingerprint' ) ) ) {
			$review['fingerprint'] = $report['fingerprint'];
			$review['order_ids']    = array_keys( $report['records'] );
			$review['reviewed_at'] = time();
			$review['reviewed_by'] = get_current_user_id();
		} else {
			$result = 'changed';
		}
	}
	update_option( 'crobuddy_unpaid_review', $review, false );
	wp_safe_redirect( add_query_arg( 'unpaid_review', $result, crobuddy_section_url( 'checks' ) ) . '#crobuddy-unpaid-review' );
	exit;
}
add_action( 'admin_post_crobuddy_unpaid_review', 'crobuddy_save_unpaid_review' );

/** Display private workflow ownership independently of evidence review. */
function crobuddy_render_unpaid_review( array $report ): void {
	$review = (array) get_option( 'crobuddy_unpaid_review', array() );
	$automation = 'automatewoo' === ( $review['owner'] ?? '' );
	$confirmed = ( $review['fingerprint'] ?? '' ) === $report['fingerprint'];
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice.
	$result = isset( $_GET['unpaid_review'] ) && is_string( $_GET['unpaid_review'] ) ? sanitize_key( wp_unslash( $_GET['unpaid_review'] ) ) : '';
	?>
	<div id="crobuddy-unpaid-review">
		<h4><?php esc_html_e( 'Review and follow-up', 'cro-buddy' ); ?></h4>
		<?php if ( 'changed' === $result ) : ?>
			<p role="status"><?php esc_html_e( 'Ownership saved. The order evidence changed, so review the updated list before confirming.', 'cro-buddy' ); ?></p>
		<?php elseif ( 'saved' === $result ) : ?>
			<p role="status"><?php esc_html_e( 'Review settings saved.', 'cro-buddy' ); ?></p>
		<?php endif; ?>
		<?php if ( ! empty( $review['reviewed_at'] ) ) : ?>
			<p><?php echo esc_html( $confirmed ? __( 'Reviewed for the current evidence.', 'cro-buddy' ) : __( 'The order evidence has changed since the last review.', 'cro-buddy' ) ); ?>
				<?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $review['reviewed_at'] ) ); ?></p>
		<?php endif; ?>
		<?php if ( $automation ) : ?><p><?php esc_html_e( 'Automation reported by you. Confirm workflow activity in AutomateWoo logs.', 'cro-buddy' ); ?></p><?php endif; ?>
		<?php if ( $report['records'] ) : ?>
			<details>
				<summary><?php esc_html_e( 'Review affected orders', 'cro-buddy' ); ?></summary>
				<ul>
					<?php foreach ( array_reverse( $report['records'], true ) as $record ) : ?>
						<li><a href="<?php echo esc_url( $record[4] ); ?>">#<?php echo esc_html( $record[3] ); ?></a> · <?php echo esc_html( wc_get_order_status_name( $record[0] ) ); ?> · <?php echo wp_kses_post( wc_price( $record[2], array( 'currency' => $record[1] ) ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'crobuddy_unpaid_review' ); ?>
			<input type="hidden" name="action" value="crobuddy_unpaid_review">
			<input type="hidden" name="fingerprint" value="<?php echo esc_attr( $report['fingerprint'] ); ?>">
			<p><label for="crobuddy-unpaid-owner"><?php esc_html_e( 'Who handles follow-up?', 'cro-buddy' ); ?></label>
				<select name="owner" id="crobuddy-unpaid-owner">
					<option value="manual"><?php esc_html_e( 'My team', 'cro-buddy' ); ?></option>
					<option value="automatewoo" <?php selected( $automation ); ?>><?php esc_html_e( 'AutomateWoo', 'cro-buddy' ); ?></option>
				</select></p>
			<p><label for="crobuddy-unpaid-note"><?php esc_html_e( 'Private note or workflow reference', 'cro-buddy' ); ?></label><br>
				<textarea id="crobuddy-unpaid-note" name="note" rows="2" maxlength="600"><?php echo esc_textarea( $review['note'] ?? '' ); ?></textarea></p>
			<?php if ( $report['records'] && ! $confirmed ) : ?>
				<p><label><input type="checkbox" name="confirm_review" value="yes"> <?php echo esc_html( $report['sampled'] ? __( 'Mark the displayed sample reviewed', 'cro-buddy' ) : __( 'Mark the current orders reviewed', 'cro-buddy' ) ); ?></label></p>
			<?php endif; ?>
			<button class="button" type="submit"><?php esc_html_e( 'Save review', 'cro-buddy' ); ?></button>
		</form>
	</div>
	<?php
}

/** Show configuration evidence for custom routes and overlapping cart offers. */
function crobuddy_render_checkout_route_evidence(): void {
	$page = get_post( wc_get_page_id( 'checkout' ) );
	$standard = $page && ( has_block( 'woocommerce/checkout', $page ) || has_shortcode( $page->post_content, 'woocommerce_checkout' ) );
	$cart = get_post( wc_get_page_id( 'cart' ) );
	$settings = crobuddy_settings();
	$related = $cart && has_block( 'woocommerce/cart-cross-sells-block', $cart );
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Checkout route and offer overlap', 'cro-buddy' ); ?></h3>
		<p><?php echo esc_html( $standard ? __( 'The assigned page contains a standard WooCommerce checkout block or shortcode. A shopper walkthrough can confirm what the active theme and extensions render.', 'cro-buddy' ) : __( 'The assigned page has no standard checkout block or shortcode in its saved content. Your theme or an extension may provide checkout. Verify the actual shopper route.', 'cro-buddy' ) ); ?></p>
		<?php if ( $related && ! empty( $settings['offer_funnel'] ) && 'cart_inline' === $settings['offer_placement'] ) : ?>
			<p><?php esc_html_e( 'The cart contains WooCommerce’s cross-sell block and CRO Buddy cart offers are enabled. Try an eligible basket to check if both promote the same item.', 'cro-buddy' ); ?> <a href="<?php echo esc_url( crobuddy_section_url( 'offers' ) ); ?>"><?php esc_html_e( 'Review offer settings', 'cro-buddy' ); ?></a></p>
		<?php endif; ?>
	</section>
	<?php
}

/** Compare global progress with documented WooCommerce shipping-zone configuration. */
function crobuddy_render_shipping_evidence(): void {
	$threshold = (float) crobuddy_settings()['free_shipping_threshold'];
	if ( $threshold <= 0 ) {
		return;
	}
	$rows = array();
	$zones = array_slice( WC_Shipping_Zones::get_shipping_zones(), 0, 30 );
	$zones[] = WC_Shipping_Zones::get_zone( 0 );
	foreach ( $zones as $zone ) {
		$methods = $zone->get_shipping_methods( true );
		$matches = array();
		foreach ( $methods as $method ) {
			if ( 'free_shipping' !== $method->id ) {
				continue;
			}
			$rule = $method->get_option( 'requires' );
			$minimum = $method->get_option( 'min_amount' );
			$matches[] = 'min_amount' === $rule && is_numeric( $minimum ) &&
				wc_format_decimal( $minimum, wc_get_price_decimals() ) === wc_format_decimal( $threshold, wc_get_price_decimals() );
		}
		$rows[] = array( $zone->get_zone_name(), in_array( true, $matches, true ) );
	}
	?>
	<section class="crobuddy-settings-card" id="crobuddy-shipping-check">
		<h3><?php esc_html_e( 'Free-delivery progress', 'cro-buddy' ); ?></h3>
		<p><?php echo wp_kses_post( sprintf( /* translators: %s: configured threshold. */ __( 'The shopper message uses %s. These checks look for a native minimum-order rule with the same amount. Test representative addresses and coupons to verify what shoppers qualify for.', 'cro-buddy' ), wc_price( $threshold ) ) ); ?></p>
		<details>
			<summary><?php esc_html_e( 'Review shipping zones', 'cro-buddy' ); ?></summary>
			<ul class="crobuddy-check-list">
			<?php foreach ( $rows as $row ) : ?>
				<li><strong><?php echo esc_html( $row[0] ); ?></strong><?php crobuddy_render_check_status( $row[1], $row[1] ? __( 'Matching native minimum found', 'cro-buddy' ) : __( 'Verify this zone in a shopper basket', 'cro-buddy' ) ); ?></li>
			<?php endforeach; ?>
			</ul>
			<p><?php esc_html_e( 'Shows up to 30 configured zones and the fallback zone. Custom methods and additional delivery conditions need a storefront check.', 'cro-buddy' ); ?></p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ); ?>"><?php esc_html_e( 'Open WooCommerce shipping', 'cro-buddy' ); ?></a>
		</details>
	</section>
	<?php
}

/** Report catalog evidence for the latest public product records, including unpriced ones. */
function crobuddy_catalog_findings(): array {
	$products = wc_get_products( array( 'status' => 'publish', 'limit' => 101, 'orderby' => 'ID', 'order' => 'DESC' ) );
	$findings = array( 'price' => array(), 'photos' => array(), 'copy' => array(), 'reviews' => array() );
	foreach ( array_slice( $products, 0, 100 ) as $product ) {
		if ( 'hidden' === $product->get_catalog_visibility() || get_post_field( 'post_password', $product->get_id() ) ) {
			continue;
		}
		$name = $product->get_name();
		$id = $product->get_id();
		if ( $product->is_type( 'simple' ) && '' === $product->get_price() ) {
			$findings['price'][ $id ] = $name;
		}
		if ( ! $product->get_image_id() ) {
			$findings['photos'][ $id ] = $name;
		}
		if ( ! trim( wp_strip_all_tags( $product->get_description() . $product->get_short_description() ) ) ) {
			$findings['copy'][ $id ] = $name;
		}
		if ( $product->get_reviews_allowed() && ! $product->get_review_count() ) {
			$findings['reviews'][ $id ] = $name;
		}
	}
	return array( 'findings' => $findings, 'sampled' => count( $products ) > 100 );
}

function crobuddy_refresh_catalog_checks(): array {
	$report = crobuddy_catalog_findings();
	$report['checked_at'] = time();
	set_transient( 'crobuddy_catalog_checks', $report, 2 * DAY_IN_SECONDS );
	return $report;
}
add_action( 'crobuddy_daily_catalog_check', 'crobuddy_refresh_catalog_checks' );

function crobuddy_schedule_catalog_checks(): void {
	if ( ! wp_next_scheduled( 'crobuddy_daily_catalog_check' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'crobuddy_daily_catalog_check' );
	}
}
add_action( 'admin_init', 'crobuddy_schedule_catalog_checks' );

function crobuddy_refresh_catalog_action(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'Store management access is required.', 'cro-buddy' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'crobuddy_refresh_catalog' );
	crobuddy_refresh_catalog_checks();
	wp_safe_redirect( crobuddy_section_url( 'checks' ) . '#crobuddy-catalog-checks' );
	exit;
}
add_action( 'admin_post_crobuddy_refresh_catalog', 'crobuddy_refresh_catalog_action' );

function crobuddy_render_catalog_findings(): void {
	$report = get_transient( 'crobuddy_catalog_checks' );
	if ( false === $report ) {
		$report = crobuddy_refresh_catalog_checks();
	}
	$labels = array(
		'price' => array( __( 'Simple products without a price', 'cro-buddy' ), __( 'Set a price for products you intend to sell. Review intentionally unpriced items before changing them.', 'cro-buddy' ) ),
		'photos' => array( __( 'Products without a featured image', 'cro-buddy' ), __( 'A clear product photo helps shoppers understand the item.', 'cro-buddy' ) ),
		'copy' => array( __( 'Products without descriptive text', 'cro-buddy' ), __( 'Add the details shoppers need to decide, such as sizing, materials, or what is included.', 'cro-buddy' ) ),
		'reviews' => array( __( 'Products with reviews enabled and no reviews', 'cro-buddy' ), __( 'Invite genuine feedback from buyers after they have received the item.', 'cro-buddy' ) ),
	);
	?>
	<section class="crobuddy-settings-card" id="crobuddy-catalog-checks">
		<h3><?php esc_html_e( 'Catalog checks', 'cro-buddy' ); ?></h3>
		<p><?php echo esc_html( sprintf( /* translators: %s is the last check date and time. */ __( 'Catalog last checked %s. Price checks are listed first because an unpriced simple product may be unavailable to buy.', 'cro-buddy' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $report['checked_at'] ) ) ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'crobuddy_refresh_catalog' ); ?>
			<input type="hidden" name="action" value="crobuddy_refresh_catalog">
			<button class="button"><?php esc_html_e( 'Refresh catalog checks', 'cro-buddy' ); ?></button>
		</form>
		<p><?php echo esc_html( $report['sampled'] ? __( 'Sample of the 100 most recently added published product records. Counts apply to this sample.', 'cro-buddy' ) : __( 'Published catalog data. Check the shopper experience before applying a change.', 'cro-buddy' ) ); ?></p>
		<?php foreach ( $report['findings'] as $key => $items ) : ?>
			<details>
				<summary><?php echo esc_html( $labels[ $key ][0] ); ?> · <?php echo esc_html( number_format_i18n( count( $items ) ) ); ?></summary>
				<p><?php echo esc_html( $labels[ $key ][1] ); ?></p>
				<?php if ( $items ) : ?><ul>
					<?php foreach ( $items as $id => $name ) : ?>
						<li><?php if ( current_user_can( 'edit_post', $id ) ) : ?><a href="<?php echo esc_url( get_edit_post_link( $id ) ); ?>"><?php echo esc_html( $name ); ?></a><?php else : ?><?php echo esc_html( $name ); ?><?php endif; ?></li>
					<?php endforeach; ?>
				</ul><?php endif; ?>
			</details>
		<?php endforeach; ?>
	</section>
	<?php
}

/** Fingerprint the settings relevant to a manually confirmed checkout walkthrough. */
function crobuddy_checkout_review_signature(): string {
	$pages = array();
	foreach ( array( 'cart', 'checkout' ) as $type ) {
		$id = wc_get_page_id( $type );
		$page = $id > 0 ? get_post( $id ) : null;
		$pages[] = $page ? array( $id, $page->post_status, $page->post_modified_gmt, '' === $page->post_password ) : null;
	}
	return hash( 'sha256', wp_json_encode( array( $pages, get_option( 'woocommerce_enable_guest_checkout' ), get_stylesheet() ) ) );
}

/** Save explicit native guest checkout changes, undo, or shopper confirmation. */
function crobuddy_checkout_review_action(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'Store management access is required.', 'cro-buddy' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'crobuddy_checkout_review' );
	$action = isset( $_POST['checkout_change'] ) && is_string( $_POST['checkout_change'] ) ? sanitize_key( wp_unslash( $_POST['checkout_change'] ) ) : '';
	$signature = isset( $_POST['signature'] ) && is_string( $_POST['signature'] ) ? sanitize_text_field( wp_unslash( $_POST['signature'] ) ) : '';
	$review = (array) get_option( 'crobuddy_checkout_review', array() );
	$current = get_option( 'woocommerce_enable_guest_checkout', 'no' );
	$result = 'changed';
	if ( hash_equals( crobuddy_checkout_review_signature(), $signature ) ) {
		switch ( $action ) {
			case 'enable':
				if ( 'no' === $current && ! in_array( false, array_column( crobuddy_checkout_checks(), 'ready' ), true ) &&
					update_option( 'woocommerce_enable_guest_checkout', 'yes' ) &&
					'yes' === get_option( 'woocommerce_enable_guest_checkout' ) ) {
					$review['undo_signature'] = crobuddy_checkout_review_signature();
					$review['change_at'] = time();
					$result = 'enabled';
				}
				break;
			case 'undo':
				if ( 'yes' === $current && ( $review['undo_signature'] ?? '' ) === $signature &&
					update_option( 'woocommerce_enable_guest_checkout', 'no' ) &&
					'no' === get_option( 'woocommerce_enable_guest_checkout' ) ) {
					unset( $review['undo_signature'] );
					$result = 'undone';
				}
				break;
			case 'confirm':
				$review['verified_signature'] = $signature;
				$review['verified_at'] = time();
				$review['verified_by'] = get_current_user_id();
				$result = 'verified';
				break;
		}
	}
	if ( 'changed' !== $result ) {
		$history = (array) ( $review['history'] ?? array() );
		array_unshift( $history, array( 'event' => $result, 'time' => time() ) );
		$review['history'] = array_slice( $history, 0, 30 );
	}
	update_option( 'crobuddy_checkout_review', $review, false );
	wp_safe_redirect( add_query_arg( 'checkout_review', $result, crobuddy_section_url( 'checks' ) ) . '#crobuddy-checkout-review' );
	exit;
}
add_action( 'admin_post_crobuddy_checkout_review', 'crobuddy_checkout_review_action' );

function crobuddy_render_checkout_review( bool $can_enable ): void {
	$review = (array) get_option( 'crobuddy_checkout_review', array() );
	$signature = crobuddy_checkout_review_signature();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice.
	$result = isset( $_GET['checkout_review'] ) && is_string( $_GET['checkout_review'] ) ? sanitize_key( wp_unslash( $_GET['checkout_review'] ) ) : '';
	$messages = array(
		'enabled' => __( 'Guest checkout enabled in WooCommerce. Verify it with an eligible basket.', 'cro-buddy' ),
		'undone' => __( 'Guest checkout restored to its previous setting.', 'cro-buddy' ),
		'verified' => __( 'Shopper verification saved.', 'cro-buddy' ),
		'changed' => __( 'Settings changed or this action is unavailable. Review the evidence before trying again.', 'cro-buddy' ),
	);
	?>
	<div id="crobuddy-checkout-review">
		<?php if ( isset( $messages[ $result ] ) ) : ?><p role="status"><?php echo esc_html( $messages[ $result ] ); ?></p><?php endif; ?>
		<?php if ( ! empty( $review['verified_at'] ) ) : ?>
			<p><?php echo esc_html( ( $review['verified_signature'] ?? '' ) === $signature ? __( 'Shopper check confirmed by your team for this configuration.', 'cro-buddy' ) : __( 'Checkout configuration changed after the previous confirmation.', 'cro-buddy' ) ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'crobuddy_checkout_review' ); ?>
			<input type="hidden" name="action" value="crobuddy_checkout_review">
			<input type="hidden" name="signature" value="<?php echo esc_attr( $signature ); ?>">
			<?php if ( $can_enable && 'no' === get_option( 'woocommerce_enable_guest_checkout', 'no' ) ) : ?>
				<details>
					<summary><?php esc_html_e( 'Preview the guest checkout setting', 'cro-buddy' ); ?></summary>
					<div class="crobuddy-checkout-compare">
					<section>
						<h4><?php esc_html_e( 'Current checkout', 'cro-buddy' ); ?></h4>
						<p><?php esc_html_e( 'Sign in or create an account to continue', 'cro-buddy' ); ?></p>
					</section>
					<section>
						<h4><?php esc_html_e( 'Proposed checkout', 'cro-buddy' ); ?></h4>
						<p><?php esc_html_e( 'Continue as guest', 'cro-buddy' ); ?></p>
						<p><?php esc_html_e( 'Already have an account? Sign in.', 'cro-buddy' ); ?></p>
					</section>
				</div>
				<p><?php esc_html_e( 'Sample view based on the WooCommerce guest checkout setting. Check subscriptions, memberships, and custom checkout requirements before you apply it.', 'cro-buddy' ); ?></p>
					<button class="button" name="checkout_change" value="enable"><?php esc_html_e( 'Enable guest checkout', 'cro-buddy' ); ?></button>
				</details>
			<?php endif; ?>
			<?php if ( ( $review['undo_signature'] ?? '' ) === $signature ) : ?><button class="button" name="checkout_change" value="undo"><?php esc_html_e( 'Undo guest checkout change', 'cro-buddy' ); ?></button><?php endif; ?>
			<button class="button" name="checkout_change" value="confirm"><?php esc_html_e( 'Confirm I checked the shopper flow', 'cro-buddy' ); ?></button>
		</form>
	</div>
	<?php
}
