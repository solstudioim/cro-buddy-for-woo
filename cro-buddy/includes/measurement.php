<?php
/**
 * Observed WooCommerce results for CRO Buddy offers and funnels.
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

/** Label accepted lines at checkout using stable, private keys. */
function crobuddy_record_measurement_line( WC_Order_Item_Product $item, string $cart_key, array $values ): void {
	if ( is_string( $values['_pot_funnel_run'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $values['_pot_funnel_run'] ) ) {
		$item->update_meta_data( '_crobuddy_legacy_funnel_scoped', 'yes' );
	}
	$placement = $values['crobuddy_offer_context'] ?? '';
	if ( in_array( $placement, array( 'pre_checkout', 'post_purchase', 'checkout_inline', 'cart_inline', 'mini_cart' ), true ) ) {
		$item->update_meta_data( '_crobuddy_offer_placement', $placement );
	}
	if ( isset( $values['_crobuddy_funnel_run'] ) && is_string( $values['_crobuddy_funnel_run'] ) ) {
		$run = \CROBuddy\Funnels::row( $values['_crobuddy_funnel_run'] );
		if ( $run && 2 === (int) $run['add_state'] && (int) $run['product_id'] === (int) ( ( $values['variation_id'] ?? 0 ) ?: $values['product_id'] ) ) {
			$item->update_meta_data( '_crobuddy_funnel_id', $run['funnel_id'] );
			$item->update_meta_data( '_crobuddy_funnel_revision', (int) $run['revision'] );
		}
	}
}
add_action( 'woocommerce_checkout_create_order_line_item', 'crobuddy_record_measurement_line', 20, 3 );

/** Reduce a dated set of payment-confirmed orders without reading buyer details. */
function crobuddy_observed_order_results(): array {
	$orders = wc_get_orders( array(
		'type' => 'shop_order',
		'status' => array( 'wc-processing', 'wc-completed', 'wc-refunded' ),
		'date_paid' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
		'limit' => 101,
		'orderby' => 'date',
		'order' => 'DESC',
	) );
	$rows = array();
	foreach ( array_slice( $orders, 0, 100 ) as $order ) {
		if ( $order->get_meta( \CROBuddy\Experiments::QA_META, true ) || ! $order->get_date_paid() ) {
			continue;
		}
		$currency = $order->get_currency();
		$labels = array();
		foreach ( $order->get_items() as $item ) {
			$placement = $item->get_meta( '_crobuddy_offer_placement', true );
			if ( $placement ) {
				$labels[ 'offer:' . $placement ] = true;
			}
			$funnel = $item->get_meta( '_crobuddy_funnel_id', true );
			if ( $funnel ) {
				$labels[ 'funnel:' . $funnel . ':' . absint( $item->get_meta( '_crobuddy_funnel_revision', true ) ) ] = true;
			}
		}
		if ( ! $labels ) {
			$labels['untagged'] = true;
		}
		foreach ( array_keys( $labels ) as $label ) {
			$row = $rows[ $currency ][ $label ] ?? array( 'count' => 0, 'value' => 0.0, 'orders' => array() );
			++$row['count'];
			$row['value'] += (float) $order->get_total() - (float) $order->get_total_refunded();
			$row['orders'][] = $order;
			$rows[ $currency ][ $label ] = $row;
		}
	}
	return array( 'rows' => $rows, 'sampled' => count( $orders ) > 100 );
}

/** Show the orders contributing to a report row using WooCommerce admin URLs. */
function crobuddy_render_report_order_links( array $orders ): void {
	if ( ! $orders || ! current_user_can( 'edit_shop_orders' ) ) {
		return;
	}
	?>
	<details>
		<summary><?php esc_html_e( 'View order numbers', 'cro-buddy' ); ?></summary>
		<ul>
			<?php foreach ( $orders as $order ) : ?>
				<li>
					<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><?php
						echo esc_html( sprintf( /* translators: %s: WooCommerce order number. */ __( 'Order #%s', 'cro-buddy' ), $order->get_order_number() ) );
					?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	</details>
	<?php
}

/** Explain the unit and distinguish observational results from conversion lift. */
function crobuddy_render_results(): void {
	$test = '1' === ( $_GET['test'] ?? '' );
	$placements = array(
		'pre_checkout' => __( 'Before checkout', 'cro-buddy' ),
		'post_purchase' => __( 'After purchase', 'cro-buddy' ),
		'checkout_inline' => __( 'Checkout page', 'cro-buddy' ),
		'cart_inline' => __( 'Cart page', 'cro-buddy' ),
		'mini_cart' => __( 'Mini-cart', 'cro-buddy' ),
	);
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'What this report measures', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Funnel results tracks custom funnel checkout intents and offer decisions. To see the store-wide product, cart, checkout and purchase flow, open Reports.', 'cro-buddy' ); ?></p>
		<div class="direct-settings">
			<a class="button" <?php if ( ! $test ) : ?>aria-current="page"<?php endif; ?> href="<?php echo esc_url( crobuddy_section_url( 'results' ) ); ?>"><?php esc_html_e( 'Regular traffic', 'cro-buddy' ); ?></a>
			<a class="button" <?php if ( $test ) : ?>aria-current="page"<?php endif; ?> href="<?php echo esc_url( add_query_arg( 'test', '1', crobuddy_section_url( 'results' ) ) ); ?>"><?php esc_html_e( 'Recorded test traffic', 'cro-buddy' ); ?></a>
			<a class="button" href="<?php echo esc_url( crobuddy_section_url( 'reports' ) ); ?>"><?php esc_html_e( 'View store-wide funnel', 'cro-buddy' ); ?></a>
		</div>
	</section>
	<?php
	crobuddy_render_journey_measurement( $placements );
	if ( $test ) {
		crobuddy_render_legacy_funnel_results();
		crobuddy_render_sample_funnel_results();
		return;
	}
	$report = crobuddy_observed_order_results();
	?>
	<section class="crobuddy-settings-card">
	<h3><?php esc_html_e( 'Observed paid orders · Last 30 days', 'cro-buddy' ); ?></h3>
	<p><?php esc_html_e( 'Net order value includes shipping and tax and subtracts recorded refunds. Average order value uses the paid orders in each row. An order can appear in both an offer and a funnel row. Untagged orders include older orders and orders without a recorded CRO Buddy line.', 'cro-buddy' ); ?></p>
	<p><?php esc_html_e( 'These are observational totals. Measuring conversion impact requires eligible shoppers and a comparable baseline.', 'cro-buddy' ); ?></p>
	<?php if ( $report['sampled'] ) : ?><p><?php esc_html_e( 'Showing the latest 100 matching orders.', 'cro-buddy' ); ?></p><?php endif; ?>
	<?php if ( ! $report['rows'] ) : ?><p><?php esc_html_e( 'No payment-confirmed orders in this window.', 'cro-buddy' ); ?></p><?php endif; ?>
	<?php foreach ( $report['rows'] as $currency => $rows ) : ?>
		<h4><?php echo esc_html( $currency ); ?></h4>
		<table class="widefat striped">
		<thead><tr><th scope="col"><?php esc_html_e( 'Group', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Paid orders', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Net order value', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Average order value', 'cro-buddy' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $rows as $id => $row ) :
			$parts = explode( ':', $id );
			$label = __( 'Untagged orders', 'cro-buddy' );
			if ( 'offer' === $parts[0] ) {
				$label = $placements[ $parts[1] ] ?? __( 'Offer', 'cro-buddy' );
			} elseif ( 'funnel' === $parts[0] ) {
				$definition = \CROBuddy\Funnels::definition( $parts[1] );
				$label = sprintf( /* translators: 1: funnel name, 2: revision. */ __( '%1$s · Revision %2$d', 'cro-buddy' ), $definition['name'] ?? __( 'Funnel', 'cro-buddy' ), $parts[2] );
			}
			?>
			<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?><?php crobuddy_render_report_order_links( $row['orders'] ); ?></td><td><?php echo wp_kses_post( wc_price( $row['value'], array( 'currency' => $currency ) ) ); ?></td><td><?php echo wp_kses_post( wc_price( $row['value'] / $row['count'], array( 'currency' => $currency ) ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
	<?php endforeach; ?>
	</section>
	<?php
	crobuddy_render_reviewed_order_outcomes();
	crobuddy_render_legacy_funnel_results();
}

/** Keep the walkthrough examples independent of recorded events and WooCommerce orders. */
function crobuddy_render_sample_funnel_results(): void {
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Simulated example', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Illustrative numbers. Trying this example creates no visits, orders or refunds.', 'cro-buddy' ); ?></p>
		<table class="widefat striped">
			<thead><tr><th scope="col"><?php esc_html_e( 'Example group', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Served or prepared', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Accepted or added', 'cro-buddy' ); ?></th><th scope="col"><?php esc_html_e( 'Rate', 'cro-buddy' ); ?></th></tr></thead>
			<tbody>
			<tr><th scope="row"><?php esc_html_e( 'Landing page funnel', 'cro-buddy' ); ?></th><td><?php echo esc_html( number_format_i18n( 100 ) ); ?></td><td><?php echo esc_html( number_format_i18n( 60 ) ); ?></td><td><?php echo esc_html( number_format_i18n( 60 ) . '%' ); ?></td></tr>
			<tr><th scope="row"><?php esc_html_e( 'Cart page upsell', 'cro-buddy' ); ?></th><td><?php echo esc_html( number_format_i18n( 40 ) ); ?></td><td><?php echo esc_html( number_format_i18n( 10 ) ); ?></td><td><?php echo esc_html( number_format_i18n( 25 ) . '%' ); ?></td></tr>
			</tbody>
		</table>
	</section>
	<?php
}

/** Read later payments for the bounded set explicitly reviewed by the merchant. */
function crobuddy_render_reviewed_order_outcomes(): void {
	$review = (array) get_option( 'crobuddy_unpaid_review', array() );
	$ids = array_slice( array_filter( array_map( 'absint', (array) ( $review['order_ids'] ?? array() ) ) ), 0, 100 );
	if ( ! $ids || empty( $review['reviewed_at'] ) ) {
		return;
	}
	$paid = wc_get_orders( array( 'include' => $ids, 'limit' => count( $ids ), 'type' => 'shop_order' ) );
	$groups = array();
	foreach ( $paid as $order ) {
		$paid_at = $order->get_date_paid();
		if ( $order->get_meta( \CROBuddy\Experiments::QA_META, true ) || ! $paid_at || $paid_at->getTimestamp() <= (int) $review['reviewed_at'] || ! $order->has_status( array( 'processing', 'completed', 'refunded' ) ) ) {
			continue;
		}
		$currency = $order->get_currency();
		$groups[ $currency ] = ( $groups[ $currency ] ?? 0.0 ) + (float) $order->get_total() - (float) $order->get_total_refunded();
	}
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Paid after the last unpaid-order review', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Confirmed later payments on the reviewed orders, less recorded refunds. These results are independent of which follow-up workflow was used.', 'cro-buddy' ); ?></p>
		<?php if ( ! $groups ) : ?><p><?php esc_html_e( 'No later payments found for this review.', 'cro-buddy' ); ?></p><?php endif; ?>
		<ul><?php foreach ( $groups as $currency => $total ) : ?><li><?php echo esc_html( $currency ); ?> · <?php echo wp_kses_post( wc_price( $total, array( 'currency' => $currency ) ) ); ?></li><?php endforeach; ?></ul>
	</section>
	<?php
}

/** Display the bounded history of explicit advisor actions. */
function crobuddy_render_changes(): void {
	$checkout = (array) get_option( 'crobuddy_checkout_review', array() );
	$unpaid = (array) get_option( 'crobuddy_unpaid_review', array() );
	$events = (array) ( $checkout['history'] ?? array() );
	$labels = array(
		'enabled' => __( 'Enabled guest checkout', 'cro-buddy' ),
		'undone' => __( 'Restored the previous guest checkout setting', 'cro-buddy' ),
		'verified' => __( 'Confirmed the shopper checkout walkthrough', 'cro-buddy' ),
		'unpaid' => __( 'Reviewed the latest set of unpaid orders', 'cro-buddy' ),
	);
	if ( ! empty( $unpaid['reviewed_at'] ) ) {
		$events[] = array( 'event' => 'unpaid', 'time' => (int) $unpaid['reviewed_at'] );
	}
	usort( $events, static function ( array $left, array $right ): int {
		return $right['time'] <=> $left['time'];
	} );
	?>
	<section class="crobuddy-settings-card">
		<h3><?php esc_html_e( 'Advisor activity', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Recent checkout actions and the latest unpaid-order review. Results shows observed WooCommerce order outcomes.', 'cro-buddy' ); ?></p>
		<?php if ( ! $events ) : ?>
			<p><?php esc_html_e( 'No advisor activity recorded yet.', 'cro-buddy' ); ?></p>
		<?php else : ?>
			<ol>
			<?php foreach ( $events as $event ) : ?>
				<li><strong><?php echo esc_html( $labels[ $event['event'] ] ?? __( 'Advisor activity', 'cro-buddy' ) ); ?></strong> · <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $event['time'] ) ); ?></li>
			<?php endforeach; ?>
			</ol>
		<?php endif; ?>
		<a href="<?php echo esc_url( crobuddy_section_url( 'results' ) ); ?>"><?php esc_html_e( 'View order results', 'cro-buddy' ); ?></a>
	</section>
	<?php
}
