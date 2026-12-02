<?php
/** Improve dashboard from the approved CRO Buddy design. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

function crobuddy_dashboard_icon( string $name ): void {
	$paths = array(
		'logo' => '<path d="M3 16.5 8.5 11l4 3.5L21 5m-6 0h6v6"/><path d="M4 5h4M6 3v4"/>',
		'improve' => '<path d="M12 2l1.9 6.1L20 10l-6.1 1.9L12 18l-1.9-6.1L4 10l6.1-1.9L12 2Zm6 12.5V21m-3.3-3.3h6.6"/>',
		'audit' => '<rect x="5" y="4" width="14" height="16" rx="2"/><path d="M9 8h6m-6 4h6m-6 4h4"/>',
		'changes' => '<path d="M3 12a9 9 0 1 1 2 5.7M3 6v6h6m3-5v5l3 2"/>',
		'toolkit' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5h8v2M3 12h18m-11 0v3h4v-3"/>',
		'settings' => '<circle cx="12" cy="12" r="3"/><path d="m10 3-.6 2.6-2 .9-2.2-1.4L3 7.3l1.4 2.2-.9 2-2.5.6v3l2.6.6.8 1.9L3 20l2.2 2.1 2.4-1.4 1.8.8.6 2.5h3l.6-2.6 2-.8 2.2 1.4 2.2-2.2-1.4-2.3.9-1.8 2.5-.6v-3l-2.6-.6-.8-2 1.4-2.2-2.2-2.2-2.3 1.5-1.9-.9L13 3z" transform="translate(1 0) scale(.91)"/>',
		'product' => '<path d="m3 7 9-4 9 4v10l-9 4-9-4V7zm0 0 9 4 9-4m-9 4v10m-5-12 9-4"/>',
		'cart' => '<path d="M3 4h3l2 10h10l2-7H7"/><circle cx="9" cy="18" r="1"/><circle cx="17" cy="18" r="1"/>',
		'checkout' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18m-14 4h4"/>',
		'arrow' => '<path d="M4 12h15m-6-6 6 6-6 6"/>',
		'right' => '<path d="m9 6 6 6-6 6"/>',
		'check' => '<path d="m5 12 4 4L19 6"/>',
		'eye' => '<path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/>',
		'truck' => '<path d="M2 6h12v11H2zm12 5h4l4 4v2h-8"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
	);
	// All icon markup comes from the fixed design assets above.
	echo '<span class="icon" aria-hidden="true"><svg viewBox="0 0 24 24">' . ( $paths[ $name ] ?? $paths['logo'] ) . '</svg></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/** Resolve recent WooCommerce sales and live stock once per advisor request. */
function crobuddy_best_seller_tasks(): array {
	static $tasks = null;
	if ( null !== $tasks ) {
		return $tasks;
	}
	$tasks = array();
	if ( ! defined( 'CROBUDDY_INSIGHTS_ACTIVE' ) ) {
		return $tasks;
	}
	$report = \CROBuddy\Insights\WooSales::summary( array( 'days' => 30 ) );
	if ( is_wp_error( $report ) ) {
		return $tasks;
	}
	foreach ( \CROBuddy\Insights\WooSales::inventory_risks( $report ) as $risk ) {
		$evidence = add_query_arg( array( 'report_source' => 'woo', 'focus' => 'product:' . ( $risk['parent_id'] ?? $risk['id'] ), 'days' => 30 ), crobuddy_section_url( 'reports' ) );
		$sales = html_entity_decode( wp_strip_all_tags( wc_price( $risk['net_sales'], array( 'currency' => $report['currency'] ) ) ), ENT_QUOTES, 'UTF-8' );
		$detail = sprintf( /* translators: 1: units sold, 2: net sales. */ __( '%1$s sold in the last 30 days · %2$s net sales.', 'cro-buddy' ), number_format_i18n( $risk['items_sold'] ), $sales );
		if ( null !== $risk['stock'] ) {
			$detail .= ' ' . sprintf( /* translators: %s: units available. */ __( '%s in stock.', 'cro-buddy' ), number_format_i18n( max( 0, $risk['stock'] ) ) );
		}
		if ( null !== $risk['cover'] ) {
			$detail .= ' ' . sprintf( /* translators: %s: estimated days of stock left. */ __( 'About %s days of stock left at the recent sales pace.', 'cro-buddy' ), number_format_i18n( $risk['cover'], 1 ) );
		} elseif ( $risk['backorders'] ) {
			$detail .= ' ' . __( 'Backorders are allowed.', 'cro-buddy' );
		}
		$title = $risk['out']
			/* translators: %s: product name. */
			? __( 'Out of stock: %s', 'cro-buddy' )
			/* translators: %s: product name. */
			: __( 'Low stock: %s', 'cro-buddy' );
		$tasks[ 'stock-' . $risk['id'] ] = array( 'product', sprintf( $title, $risk['name'] ), $detail, $risk['edit_url'] ?: $evidence, $evidence );
	}
	return $tasks;
}

function crobuddy_dashboard_tasks( array $catalog, array $unpaid ): array {
	$tasks = array();
	$checks = crobuddy_section_url( 'checks' );
	if ( in_array( false, array_column( crobuddy_checkout_checks(), 'ready' ), true ) ) {
		$tasks['checkout'] = array( 'checkout', __( 'Review your cart and checkout pages', 'cro-buddy' ), __( 'A standard WooCommerce page assignment needs review. If you use a custom checkout, verify its shopper path.', 'cro-buddy' ), $checks );
	}
	$review = (array) get_option( 'crobuddy_unpaid_review', array() );
	if ( $unpaid['records'] && ( $review['fingerprint'] ?? '' ) !== $unpaid['fingerprint'] ) {
		$summary = sprintf(
			/* translators: %d: number of unpaid orders. */
			_n( '%d unpaid order to review.', '%d unpaid orders to review.', count( $unpaid['records'] ), 'cro-buddy' ),
			count( $unpaid['records'] )
		);
		if ( ! $unpaid['sampled'] && 1 === count( $unpaid['groups'] ) ) {
			$currency = array_key_first( $unpaid['groups'] );
			$summary .= ' ' . sprintf( /* translators: %s: total value of unpaid orders. */ __( 'Order value to review: %s.', 'cro-buddy' ), html_entity_decode( wp_strip_all_tags( wc_price( $unpaid['groups'][ $currency ]['value'], array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		$tasks['unpaid'] = array( 'checkout', __( 'Review unpaid orders', 'cro-buddy' ), $summary, $checks . '#crobuddy-unpaid-review' );
	}
	$tasks += crobuddy_best_seller_tasks();
	$labels = array(
		'price' => __( 'Review products without a price', 'cro-buddy' ),
		'photos' => __( 'Add useful product photos', 'cro-buddy' ),
		'copy' => __( 'Fill in missing product details', 'cro-buddy' ),
		'reviews' => __( 'Review products without reviews', 'cro-buddy' ),
	);
	foreach ( $labels as $key => $label ) {
		$items = $catalog['findings'][ $key ] ?? array();
		if ( $items ) {
			$tasks[ $key ] = array( 'product', $label, sprintf(
				/* translators: %d: number of products. */
				_n( '%d product in the checked catalog.', '%d products in the checked catalog.', count( $items ), 'cro-buddy' ),
				count( $items )
			), $checks . '#crobuddy-catalog-checks' );
		}
	}
	if ( (float) crobuddy_settings()['free_shipping_threshold'] > 0 ) {
		$tasks['shipping'] = array( 'cart', __( 'Check free-delivery progress', 'cro-buddy' ), __( 'Compare the displayed threshold with the shipping rules for your shoppers.', 'cro-buddy' ), $checks . '#crobuddy-shipping-check' );
	}
	return $tasks;
}

function crobuddy_render_improve_dashboard( array $catalog ): void {
	$unpaid = crobuddy_unpaid_order_evidence();
	$tasks = crobuddy_dashboard_tasks( $catalog, $unpaid );
	$key = array_key_first( $tasks );
	$hero = $tasks[ $key ] ?? null;
	$checks = crobuddy_section_url( 'checks' );
	$by_status = array();
	foreach ( $unpaid['records'] as $record ) {
		list( $status, $currency, $total ) = $record;
		$by_status[ $currency ][ $status ] = ( $by_status[ $currency ][ $status ] ?? 0.0 ) + (float) $total;
	}
	$groups = array( 'product' => __( 'Product', 'cro-buddy' ), 'cart' => __( 'Cart', 'cro-buddy' ), 'checkout' => __( 'Checkout', 'cro-buddy' ) );
	$requested = isset( $_GET['stage'] ) && is_string( $_GET['stage'] ) ? sanitize_key( wp_unslash( $_GET['stage'] ) ) : '';
	$stage = isset( $groups[ $requested ] ) ? $requested : '';
	$rows = array_filter( array_slice( $tasks, 1, null, true ), static function ( array $task ) use ( $stage ): bool {
		return '' === $stage || $stage === $task[0];
	} );
	$verified = (array) get_option( 'crobuddy_checkout_review', array() );
	?>
	<div class="title-row">
		<div><h1><?php esc_html_e( 'Improve your store', 'cro-buddy' ); ?></h1><p><?php esc_html_e( 'Review one part of the shopping journey at a time.', 'cro-buddy' ); ?></p></div>
		<a class="btn secondary" href="<?php echo esc_url( $checks ); ?>"><?php esc_html_e( 'View all checks', 'cro-buddy' ); ?><?php crobuddy_dashboard_icon( 'right' ); ?></a>
	</div>
	<nav class="journey" aria-label="<?php esc_attr_e( 'Filter suggested tasks by shopping stage', 'cro-buddy' ); ?>">
		<?php foreach ( $groups as $id => $label ) :
			$count = count( array_keys( array_column( $tasks, 0 ), $id, true ) );
			$url = $stage === $id ? crobuddy_section_url( 'improve' ) : add_query_arg( 'stage', $id, crobuddy_section_url( 'improve' ) );
			?>
			<a href="<?php echo esc_url( $url ); ?>" <?php if ( $stage === $id ) : ?>aria-current="true"<?php endif; ?>>
				<span class="stage-mark <?php echo esc_attr( $id ); ?>"><?php crobuddy_dashboard_icon( $id ); ?></span>
				<span><strong><?php echo esc_html( $label ); ?></strong><small><?php echo esc_html( $count ? sprintf( /* translators: %d: task count. */ __( '%d to review', 'cro-buddy' ), $count ) : __( 'No flagged tasks', 'cro-buddy' ) ); ?></small></span>
				<span class="tail"><?php crobuddy_dashboard_icon( 'right' ); ?></span>
			</a>
		<?php endforeach; ?>
	</nav>
	<?php if ( $hero ) : ?>
		<section class="hero">
			<div class="hero-copy">
				<span class="chip dark"><?php esc_html_e( 'Recommended next', 'cro-buddy' ); ?></span>
				<h2><?php echo esc_html( $hero[1] ); ?></h2>
				<p><?php echo esc_html( $hero[2] ); ?></p>
				<div class="hero-foot">
					<a class="btn light" href="<?php echo esc_url( $hero[3] ); ?>"><?php esc_html_e( 'Open task', 'cro-buddy' ); ?><?php crobuddy_dashboard_icon( 'arrow' ); ?></a>
					<a class="btn ghost" href="<?php echo esc_url( 'unpaid' === $key ? $checks . '#crobuddy-order-evidence' : ( $hero[4] ?? $hero[3] ) ); ?>"><?php esc_html_e( 'View evidence', 'cro-buddy' ); ?></a>
				</div>
				<span class="hero-proof"><?php crobuddy_dashboard_icon( $hero[0] ); ?><?php esc_html_e( 'WooCommerce store evidence', 'cro-buddy' ); ?></span>
			</div>
			<div class="hero-art">
				<div class="shop-mini">
					<div class="browser-strip"><i></i><i></i><i></i><span><?php echo esc_html( 'unpaid' === $key ? __( 'WooCommerce · Order review', 'cro-buddy' ) : __( 'WooCommerce · Store check', 'cro-buddy' ) ); ?></span></div>
					<div class="shop-brand"><b><?php echo esc_html( get_bloginfo( 'name' ) ); ?></b><?php crobuddy_dashboard_icon( 'cart' ); ?></div>
					<div class="dashboard-shop-body">
						<?php if ( 'unpaid' === $key ) : ?>
							<h3><?php
							if ( 1 === count( $unpaid['groups'] ) ) {
								$currency = array_key_first( $unpaid['groups'] );
								echo wp_kses_post( sprintf( /* translators: %s: total value of unpaid orders. */ __( '%s to review', 'cro-buddy' ), wc_price( $unpaid['groups'][ $currency ]['value'], array( 'currency' => $currency ) ) ) );
							} else {
								esc_html_e( 'Unpaid order value by currency', 'cro-buddy' );
							}
							?></h3>
							<?php foreach ( $by_status as $currency => $values ) : ?>
								<?php foreach ( array( 'failed' => __( 'Failed at payment', 'cro-buddy' ), 'pending' => __( 'Pending payment', 'cro-buddy' ) ) as $status => $label ) : ?>
									<?php if ( isset( $values[ $status ] ) ) : ?>
										<div class="dashboard-mini-row"><span><?php echo esc_html( $label . ( count( $by_status ) > 1 ? ' · ' . $currency : '' ) ); ?></span><strong><?php echo wp_kses_post( wc_price( $values[ $status ], array( 'currency' => $currency ) ) ); ?></strong></div>
									<?php endif; ?>
								<?php endforeach; ?>
							<?php endforeach; ?>
							<div class="shop-callout"><?php crobuddy_dashboard_icon( 'audit' ); ?><span><strong><?php echo esc_html( $hero[2] ); ?></strong><?php esc_html_e( 'Review order status and payment notes in WooCommerce.', 'cro-buddy' ); ?></span></div>
						<?php else : ?>
							<h3><?php echo esc_html( $hero[1] ); ?></h3><p><?php echo esc_html( $hero[2] ); ?></p>
							<div class="shop-callout"><?php crobuddy_dashboard_icon( $hero[0] ); ?><span><?php esc_html_e( 'Open the task to see the records behind this check.', 'cro-buddy' ); ?></span></div>
						<?php endif; ?>
					</div>
				</div>
				<span class="art-label"><?php esc_html_e( 'Store evidence', 'cro-buddy' ); ?></span>
			</div>
		</section>
	<?php endif; ?>
	<?php crobuddy_render_best_seller_checks(); ?>
	<div class="dashboard-grid">
		<section>
			<div class="section-head"><h3><?php echo esc_html( $stage ? $groups[ $stage ] : __( 'Also worth checking', 'cro-buddy' ) ); ?></h3></div>
			<div class="card list-card">
				<?php foreach ( array_slice( $rows, 0, 2 ) as $row ) : ?>
					<a class="task-row" href="<?php echo esc_url( $row[3] ); ?>"><span class="stage-mark <?php echo esc_attr( $row[0] ); ?>"><?php crobuddy_dashboard_icon( $row[0] ); ?></span><span class="rowcopy"><strong><?php echo esc_html( $row[1] ); ?></strong><small><?php echo esc_html( $row[2] ); ?></small></span><span class="chip amber"><?php esc_html_e( 'To review', 'cro-buddy' ); ?></span><?php crobuddy_dashboard_icon( 'right' ); ?></a>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><p class="dashboard-empty"><?php esc_html_e( 'No other tasks in this view.', 'cro-buddy' ); ?></p><?php endif; ?>
			</div>
		</section>
		<section>
			<div class="section-head"><h3><?php esc_html_e( 'Latest result', 'cro-buddy' ); ?></h3><a class="btn ghost small" href="<?php echo esc_url( crobuddy_section_url( 'change-log' ) ); ?>"><?php esc_html_e( 'All changes', 'cro-buddy' ); ?><?php crobuddy_dashboard_icon( 'right' ); ?></a></div>
			<div class="card side-evidence">
				<span class="eyebrow"><?php esc_html_e( 'Shopper verification', 'cro-buddy' ); ?></span>
				<div class="amount"><?php echo esc_html( ! empty( $verified['verified_at'] ) && ( $verified['verified_signature'] ?? '' ) === crobuddy_checkout_review_signature() ? __( 'Confirmed', 'cro-buddy' ) : __( 'No result yet', 'cro-buddy' ) ); ?></div>
				<p><?php esc_html_e( 'See observed order value and average order value after shoppers use an offer or funnel.', 'cro-buddy' ); ?></p>
				<a class="btn ghost small" href="<?php echo esc_url( crobuddy_section_url( 'results' ) ); ?>"><?php esc_html_e( 'See results', 'cro-buddy' ); ?><?php crobuddy_dashboard_icon( 'right' ); ?></a>
			</div>
		</section>
	</div>
	<?php
}

/** Keep all stock risks accessible even when higher priority tasks occupy the hero. */
function crobuddy_render_best_seller_checks(): void {
	$tasks = crobuddy_best_seller_tasks();
	if ( ! $tasks ) {
		return;
	}
	?>
	<section class="crobuddy-settings-card" id="crobuddy-best-seller-stock">
		<h3><?php esc_html_e( 'Protect your best sellers', 'cro-buddy' ); ?></h3>
		<?php foreach ( $tasks as $task ) : ?>
			<article>
				<h4><?php echo esc_html( $task[1] ); ?></h4>
				<p><?php echo esc_html( $task[2] ); ?></p>
				<p><a class="button" href="<?php echo esc_url( $task[3] ); ?>"><?php esc_html_e( 'Review inventory', 'cro-buddy' ); ?></a> <a class="button" href="<?php echo esc_url( $task[4] ); ?>"><?php esc_html_e( 'See sales evidence', 'cro-buddy' ); ?></a></p>
			</article>
		<?php endforeach; ?>
	</section>
	<?php
}
