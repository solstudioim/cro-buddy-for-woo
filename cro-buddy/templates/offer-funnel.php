<?php
/**
 * Standalone pre-checkout offer template.
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

$crobuddy_context = $GLOBALS['crobuddy_offer_context'] ?? array();
$crobuddy_product = $crobuddy_context['product'] ?? false;
if ( ! $crobuddy_product instanceof WC_Product ) {
	wp_safe_redirect( wc_get_checkout_url() );
	exit;
}

$crobuddy_step       = (string) $crobuddy_context['step'];
$crobuddy_discount   = (int) $crobuddy_context['discount'];
$crobuddy_is_downsell = 'downsell' === $crobuddy_step;
$crobuddy_is_post_purchase = 'post_purchase' === ( $crobuddy_context['context'] ?? '' );
crobuddy_measure_offer_step(
	$crobuddy_is_post_purchase ? 'post_purchase' : 'pre_checkout',
	$crobuddy_step,
	$crobuddy_product,
	'served',
	$crobuddy_is_post_purchase ? absint( $crobuddy_context['source_order_id'] ?? 0 ) : 0
);
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'crobuddy-offer-funnel-page' ); ?>>
	<?php wp_body_open(); ?>
	<header class="crobuddy-offer-header">
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php bloginfo( 'name' ); ?></a>
		<span><?php echo $crobuddy_is_post_purchase ? esc_html__( 'Order complete', 'cro-buddy' ) : esc_html( sprintf( /* translators: %d: cart item count. */ _n( '%d item in your cart', '%d items in your cart', WC()->cart->get_cart_contents_count(), 'cro-buddy' ), WC()->cart->get_cart_contents_count() ) ); ?></span>
	</header>
	<main class="crobuddy-offer-shell">
		<section class="crobuddy-offer-card" aria-labelledby="crobuddy-offer-title">
			<div class="crobuddy-offer-media"><?php echo wp_kses_post( $crobuddy_product->get_image( 'woocommerce_single', array( 'loading' => 'eager' ) ) ); ?></div>
			<div class="crobuddy-offer-copy">
				<span class="crobuddy-offer-eyebrow"><?php echo esc_html( $crobuddy_is_downsell ? __( 'One last option', 'cro-buddy' ) : ( $crobuddy_is_post_purchase ? __( 'Post-purchase offer', 'cro-buddy' ) : __( 'Checkout-only offer', 'cro-buddy' ) ) ); ?></span>
				<h1 id="crobuddy-offer-title"><?php echo esc_html( $crobuddy_is_downsell ? __( 'Would you prefer this offer?', 'cro-buddy' ) : __( 'Would you like to add this?', 'cro-buddy' ) ); ?></h1>
				<h2><?php echo esc_html( $crobuddy_product->get_name() ); ?></h2>
				<div class="crobuddy-offer-description"><?php echo wp_kses_post( wpautop( $crobuddy_product->get_short_description() ) ); ?></div>
				<p class="crobuddy-offer-price">
					<?php if ( $crobuddy_discount > 0 ) : ?>
						<del><?php echo wp_kses_post( wc_price( (float) $crobuddy_context['original_price'] ) ); ?></del>
						<ins><?php echo wp_kses_post( wc_price( (float) $crobuddy_context['discounted_price'] ) ); ?></ins>
						<strong><?php echo esc_html( sprintf( /* translators: %d: offer discount percentage. */ __( '%d%% off on this page', 'cro-buddy' ), $crobuddy_discount ) ); ?></strong>
					<?php else : ?>
						<?php echo wp_kses_post( wc_price( (float) $crobuddy_context['original_price'] ) ); ?>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $crobuddy_context['expiry'] ) ) : ?>
				<p class="crobuddy-offer-timer" data-offer-expiry="<?php echo esc_attr( (string) ( (int) $crobuddy_context['expiry'] * 1000 ) ); ?>">
					<span><?php esc_html_e( 'This offer ends in', 'cro-buddy' ); ?></span>
					<strong data-offer-countdown role="timer"></strong>
				</p>
				<?php endif; ?>
				<?php wc_print_notices(); ?>
				<form class="crobuddy-offer-actions" method="post">
					<?php wp_nonce_field( crobuddy_offer_decision_nonce_action( $crobuddy_step, $crobuddy_product, $crobuddy_context['run'] ?? '' ), 'crobuddy_offer_nonce' ); ?>
					<button class="crobuddy-offer-accept wp-element-button" type="submit" name="crobuddy_offer_action" value="accept"><?php echo esc_html( $crobuddy_is_post_purchase ? __( 'Yes, add this in a new order', 'cro-buddy' ) : ( $crobuddy_is_downsell ? __( 'Yes, add this and continue', 'cro-buddy' ) : __( 'Yes, add this to my order', 'cro-buddy' ) ) ); ?></button>
					<button class="crobuddy-offer-reject wp-element-button" type="submit" name="crobuddy_offer_action" value="reject"><?php echo esc_html( $crobuddy_is_post_purchase ? __( 'No thanks, view my receipt', 'cro-buddy' ) : ( $crobuddy_is_downsell ? __( 'No thanks, continue to checkout', 'cro-buddy' ) : __( 'No thanks', 'cro-buddy' ) ) ); ?></button>
				</form>
				<p class="crobuddy-offer-fine-print"><?php echo esc_html( $crobuddy_is_post_purchase ? __( 'Your completed order is unchanged. Accepting starts a separate checkout and creates a separate order.', 'cro-buddy' ) : __( 'Your existing cart is unchanged unless you accept. Payment is completed securely on the next checkout page.', 'cro-buddy' ) ); ?></p>
			</div>
		</section>
	</main>
	<?php wp_footer(); ?>
</body>
</html>
