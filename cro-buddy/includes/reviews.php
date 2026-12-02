<?php
/** Native WooCommerce review selection and reusable testimonial shortcodes. */
defined( 'ABSPATH' ) || exit;

/** Accept only bounded, explicit positive ID lists. Invalid selections fail closed. */
function crobuddy_reviews_ids( string $value ): array {
	if ( strlen( $value ) > 1024 || ! preg_match( '/^[\d\s,]*$/D', $value ) ) {
		return array();
	}
	return array_slice( array_values( array_filter( wp_parse_id_list( $value ) ) ), 0, 50 );
}

/** Normalize both shortcode attributes and admin preview input. */
function crobuddy_reviews_config( $attributes ): array {
	$attributes = is_array( $attributes ) ? $attributes : array();
	$defaults = array( 'source' => 'all', 'products' => '', 'review_ids' => '', 'limit' => '3', 'min_rating' => '0', 'order' => 'newest', 'layout' => 'list', 'autoplay' => '0', 'author' => 'first_name', 'heading' => '' );
	$config = array();
	foreach ( $defaults as $key => $default ) {
		$config[ $key ] = isset( $attributes[ $key ] ) && is_scalar( $attributes[ $key ] ) ? (string) $attributes[ $key ] : $default;
	}
	foreach ( array( 'source' => array( 'all', 'products', 'reviews' ), 'order' => array( 'newest', 'oldest' ), 'layout' => array( 'list', 'rotator' ), 'author' => array( 'first_name', 'anonymous' ) ) as $key => $values ) {
		$config[ $key ] = in_array( $config[ $key ], $values, true ) ? $config[ $key ] : $defaults[ $key ];
	}
	$config['products'] = implode( ',', crobuddy_reviews_ids( $config['products'] ) );
	$config['review_ids'] = implode( ',', crobuddy_reviews_ids( $config['review_ids'] ) );
	$config['limit'] = max( 1, min( 12, absint( $config['limit'] ) ) );
	$config['min_rating'] = min( 5, absint( $config['min_rating'] ) );
	$config['autoplay'] = absint( $config['autoplay'] ) ? max( 5, min( 30, absint( $config['autoplay'] ) ) ) : 0;
	if ( 'list' === $config['layout'] ) {
		$config['autoplay'] = 0;
	}
	$config['heading'] = sanitize_text_field( $config['heading'] );
	return $config;
}

/** Query approved reviews only; never expose protected/unpublished products. */
function crobuddy_reviews_query( array $config ): array {
	if ( ! function_exists( 'wc_get_product' ) ) {
		return array();
	}
	$args = array( 'status' => 'approve', 'parent' => 0, 'type' => 'review', 'post_type' => 'product', 'post_status' => 'publish', 'number' => 100, 'orderby' => 'comment_date_gmt comment_ID', 'order' => 'oldest' === $config['order'] ? 'ASC' : 'DESC' );
	if ( 'products' === $config['source'] ) {
		$args['post__in'] = crobuddy_reviews_ids( $config['products'] );
		if ( ! $args['post__in'] ) { return array(); }
	} elseif ( 'reviews' === $config['source'] ) {
		$args['comment__in'] = crobuddy_reviews_ids( $config['review_ids'] );
		if ( ! $args['comment__in'] ) { return array(); }
	}
	if ( $config['min_rating'] ) {
		// Filter before LIMIT so older matching reviews are retained; candidate IDs are cached.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'] = array( array( 'key' => 'rating', 'value' => $config['min_rating'], 'compare' => '>=', 'type' => 'NUMERIC' ) );
	}
	$reviews = array();
	foreach ( crobuddy_review_candidates( $args ) as $review ) {
		$post = get_post( $review->comment_post_ID );
		if ( ! $post || 'product' !== $post->post_type || 'publish' !== $post->post_status || $post->post_password || ! is_post_publicly_viewable( $post ) || ! trim( wp_strip_all_tags( $review->comment_content ) ) ) {
			continue;
		}
		$reviews[] = $review;
		if ( count( $reviews ) >= $config['limit'] ) { break; }
	}
	return $reviews;
}

/** Render only stored review text, without running user content as shortcodes. */
function crobuddy_reviews_shortcode( $attributes = array() ): string {
	$config = crobuddy_reviews_config( $attributes );
	$reviews = crobuddy_reviews_query( $config );
	if ( ! $reviews ) { return ''; }
	$rotator = 'rotator' === $config['layout'] && count( $reviews ) > 1;
	ob_start();
	?>
	<section class="crobuddy-testimonials" aria-label="<?php esc_attr_e( 'Customer reviews', 'cro-buddy' ); ?>"<?php if ( $rotator ) : ?> data-crobuddy-review-rotator data-autoplay="<?php echo esc_attr( (string) $config['autoplay'] ); ?>"<?php endif; ?>>
	<?php if ( $config['heading'] ) : ?><h3 class="crobuddy-testimonials-heading"><?php echo esc_html( $config['heading'] ); ?></h3><?php endif; ?>
	<div class="crobuddy-testimonials-stage<?php echo $rotator && $config['autoplay'] ? ' crobuddy-has-review-autoplay' : ''; ?>">
	<div class="crobuddy-testimonials-items">
	<?php foreach ( $reviews as $review ) :
		$rating = min( 5, max( 0, (int) get_comment_meta( $review->comment_ID, 'rating', true ) ) );
		$name = sanitize_text_field( $review->comment_author );
		$name = preg_split( '/\s+/u', trim( $name ) )[0] ?? '';
		if ( 'anonymous' === $config['author'] || ! $name || is_email( $review->comment_author ) ) { $name = __( 'Customer', 'cro-buddy' ); }
		?>
		<figure class="crobuddy-testimonial">
		<?php if ( $rating ) : ?><div class="crobuddy-testimonial-rating" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: product review star rating. */ __( '%d out of 5 stars', 'cro-buddy' ), $rating ) ); ?>"><span aria-hidden="true"><?php echo esc_html( str_repeat( '★', $rating ) . str_repeat( '☆', 5 - $rating ) ); ?></span></div><?php endif; ?>
		<blockquote><?php echo wpautop( esc_html( wp_strip_all_tags( $review->comment_content ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></blockquote>
		<figcaption><span class="crobuddy-testimonial-author"><?php echo esc_html( $name ); ?></span>
		<?php if ( function_exists( 'wc_review_is_from_verified_owner' ) && wc_review_is_from_verified_owner( $review->comment_ID ) ) : ?><span class="crobuddy-testimonial-verified"><?php esc_html_e( 'Verified owner', 'cro-buddy' ); ?></span><?php endif; ?>
		<a href="<?php echo esc_url( get_permalink( $review->comment_post_ID ) . '#reviews' ); ?>"><?php echo esc_html( get_the_title( $review->comment_post_ID ) ); ?></a></figcaption>
		</figure>
	<?php endforeach; ?>
	</div>
	<?php if ( $rotator ) : ?><div class="crobuddy-testimonials-controls" hidden>
	<button type="button" class="crobuddy-review-arrow" data-review-previous aria-label="<?php esc_attr_e( 'Previous review', 'cro-buddy' ); ?>"><span aria-hidden="true">‹</span></button>
	<span class="crobuddy-testimonials-position" role="status" aria-live="polite" data-position-template="<?php /* translators: 1: current review position, 2: total reviews. */ esc_attr_e( '%1$d of %2$d', 'cro-buddy' ); ?>"></span>
	<button type="button" class="crobuddy-review-arrow" data-review-next aria-label="<?php esc_attr_e( 'Next review', 'cro-buddy' ); ?>"><span aria-hidden="true">›</span></button>
	<?php if ( $config['autoplay'] ) : ?><button type="button" class="crobuddy-review-play" data-review-play aria-label="<?php esc_attr_e( 'Pause rotation', 'cro-buddy' ); ?>" aria-pressed="true" data-play-label="<?php esc_attr_e( 'Play rotation', 'cro-buddy' ); ?>" data-pause-label="<?php esc_attr_e( 'Pause rotation', 'cro-buddy' ); ?>"><span aria-hidden="true">Ⅱ</span></button><?php endif; ?>
	</div><?php endif; ?>
	</div>
	</section>
	<?php
	return ob_get_clean();
}
add_shortcode( 'crobuddy_reviews', 'crobuddy_reviews_shortcode' );

/** Canonical shortcode independent of global settings, safe to copy between placements. */
function crobuddy_reviews_build_shortcode( array $config ): string {
	$shortcode = '[crobuddy_reviews';
	foreach ( $config as $key => $value ) {
		if ( ( 'products' === $key && 'products' !== $config['source'] ) || ( 'review_ids' === $key && 'reviews' !== $config['source'] ) || '' === (string) $value ) { continue; }
		// Shortcode attribute syntax cannot quote literal brackets or double quotes.
		$value = str_replace( array( '[', ']', '"' ), '', (string) $value );
		$shortcode .= ' ' . $key . '="' . $value . '"';
	}
	return $shortcode . ']';
}

/** Only our review shortcode may execute inside the restricted checkout document. */
function crobuddy_reviews_checkout_shortcodes( string $content ): string {
	preg_match_all( '/' . get_shortcode_regex( array( 'crobuddy_reviews' ) ) . '/s', $content, $matches, PREG_SET_ORDER );
	$html = '';
	foreach ( $matches as $match ) {
		if ( '[' === $match[1] && ']' === $match[6] ) { continue; }
		$html .= crobuddy_reviews_shortcode( shortcode_parse_atts( $match[3] ) );
	}
	return $html;
}

/** Authenticated preview uses exactly the same normalization/query/render as shoppers. */
function crobuddy_preview_reviews(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_send_json_error( array( 'message' => __( 'You cannot preview reviews.', 'cro-buddy' ) ), 403 ); }
	check_ajax_referer( 'crobuddy_preview_reviews', 'nonce' );
	// crobuddy_reviews_config validates enums, bounds numeric fields, and sanitizes every string.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$config = crobuddy_reviews_config( isset( $_POST['config'] ) && is_array( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : array() );
	if ( ( 'products' === $config['source'] && ! $config['products'] ) || ( 'reviews' === $config['source'] && ! $config['review_ids'] ) ) {
		wp_send_json_error( array( 'message' => __( 'Enter at least one valid ID for the selected review source.', 'cro-buddy' ) ), 400 );
	}
	// Use the canonical attributes for both preview and copied shortcode, including heading syntax.
	$shortcode = crobuddy_reviews_build_shortcode( $config );
	$html = crobuddy_reviews_checkout_shortcodes( $shortcode );
	wp_send_json_success( array( 'shortcode' => $shortcode, 'html' => $html, 'message' => $html ? __( 'Preview uses current approved reviews. Reviews update automatically when placed on your site.', 'cro-buddy' ) : __( 'No approved reviews match. Change the selection or rating filter; nothing will display until a review matches.', 'cro-buddy' ) ) );
}
add_action( 'wp_ajax_crobuddy_preview_reviews', 'crobuddy_preview_reviews' );

/** Load independently of other feature switches, including checkout Store API inserts. */
function crobuddy_reviews_assets(): void {
	if ( ! class_exists( 'WooCommerce' ) ) { return; }
	wp_enqueue_style( 'crobuddy-reviews', CROBUDDY_URL . 'assets/reviews.css', array(), CROBUDDY_VERSION );
	wp_enqueue_script( 'crobuddy-reviews', CROBUDDY_URL . 'assets/reviews.js', array(), CROBUDDY_VERSION, true );
}
add_action( 'wp_enqueue_scripts', 'crobuddy_reviews_assets' );
