<?php
/** Self-contained review shortcode builder; no changes to saved store settings. */
defined( 'ABSPATH' ) || exit;
?>
<section class="crobuddy-settings-card crobuddy-review-builder">
<h3><?php esc_html_e( 'Reviews & testimonials', 'cro-buddy' ); ?></h3>
<p><?php esc_html_e( 'Reuse approved WooCommerce product reviews on checkout, your homepage, or other pages. Each shortcode keeps its own selection; native product reviews stay unchanged.', 'cro-buddy' ); ?></p>
<form id="crobuddy-reviews-configurator">
<table class="form-table" role="presentation"><tbody>
<tr><th scope="row"><label for="crobuddy-reviews-source"><?php esc_html_e( 'Review source', 'cro-buddy' ); ?></label></th><td>
<select id="crobuddy-reviews-source" name="source"><option value="all"><?php esc_html_e( 'All products', 'cro-buddy' ); ?></option><option value="products"><?php esc_html_e( 'Selected products', 'cro-buddy' ); ?></option><option value="reviews"><?php esc_html_e( 'Specific review IDs', 'cro-buddy' ); ?></option></select>
<p class="description"><?php esc_html_e( 'Only approved reviews on published, unprotected products are eligible. Product attribution is always shown.', 'cro-buddy' ); ?></p></td></tr>
<tr data-review-source="products" hidden><th scope="row"><label for="crobuddy-reviews-products"><?php esc_html_e( 'Product IDs', 'cro-buddy' ); ?></label></th><td>
<input type="text" class="regular-text" id="crobuddy-reviews-products" name="products" placeholder="22, 18" aria-describedby="crobuddy-reviews-products-help">
<p class="description" id="crobuddy-reviews-products-help"><?php esc_html_e( 'Enter one or more product IDs separated by commas, or add products using search below. Reviews from these products are combined.', 'cro-buddy' ); ?></p>
<label for="crobuddy-reviews-product-search"><?php esc_html_e( 'Find products', 'cro-buddy' ); ?></label><br>
<select id="crobuddy-reviews-product-search" class="wc-product-search" style="width:100%;max-width:480px" multiple data-action="woocommerce_json_search_products" data-allow_clear="true" data-placeholder="<?php esc_attr_e( 'Search products to add their IDs…', 'cro-buddy' ); ?>"></select>
</td></tr>
<tr data-review-source="reviews" hidden><th scope="row"><label for="crobuddy-reviews-ids"><?php esc_html_e( 'Review IDs', 'cro-buddy' ); ?></label></th><td><input type="text" class="regular-text" id="crobuddy-reviews-ids" name="review_ids" placeholder="101, 102" aria-describedby="crobuddy-reviews-ids-help"><p class="description" id="crobuddy-reviews-ids-help"><?php esc_html_e( 'Comma-separated review IDs. Find the ID in the review edit link under Products → Reviews. Unapproved or deleted reviews will never appear.', 'cro-buddy' ); ?></p></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-limit"><?php esc_html_e( 'Maximum reviews', 'cro-buddy' ); ?></label></th><td><input id="crobuddy-reviews-limit" name="limit" type="number" min="1" max="12" value="3" class="small-text"></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-rating"><?php esc_html_e( 'Minimum rating', 'cro-buddy' ); ?></label></th><td><select id="crobuddy-reviews-rating" name="min_rating"><option value="0"><?php esc_html_e( 'Any rating', 'cro-buddy' ); ?></option><?php for ( $crobuddy_rating = 1; $crobuddy_rating <= 5; $crobuddy_rating++ ) : ?><option value="<?php echo esc_attr( (string) $crobuddy_rating ); ?>"><?php echo esc_html( sprintf( /* translators: %d: minimum star rating. */ __( '%d stars or higher', 'cro-buddy' ), $crobuddy_rating ) ); ?></option><?php endfor; ?></select></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-order"><?php esc_html_e( 'Order', 'cro-buddy' ); ?></label></th><td><select id="crobuddy-reviews-order" name="order"><option value="newest"><?php esc_html_e( 'Newest first', 'cro-buddy' ); ?></option><option value="oldest"><?php esc_html_e( 'Oldest first', 'cro-buddy' ); ?></option></select></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-layout"><?php esc_html_e( 'Display', 'cro-buddy' ); ?></label></th><td><select id="crobuddy-reviews-layout" name="layout"><option value="list"><?php esc_html_e( 'Static review cards', 'cro-buddy' ); ?></option><option value="rotator"><?php esc_html_e( 'Review rotator', 'cro-buddy' ); ?></option></select><p class="description"><?php esc_html_e( 'Use a maximum of 1 for a single testimonial. Static cards are recommended at checkout.', 'cro-buddy' ); ?></p></td></tr>
<tr data-review-rotation hidden><th scope="row"><label for="crobuddy-reviews-autoplay"><?php esc_html_e( 'Automatic rotation', 'cro-buddy' ); ?></label></th><td><select id="crobuddy-reviews-autoplay" name="autoplay"><option value="0"><?php esc_html_e( 'Off — visitors use Previous and Next', 'cro-buddy' ); ?></option><option value="5"><?php esc_html_e( 'Every 5 seconds', 'cro-buddy' ); ?></option><option value="8"><?php esc_html_e( 'Every 8 seconds', 'cro-buddy' ); ?></option><option value="12"><?php esc_html_e( 'Every 12 seconds', 'cro-buddy' ); ?></option></select><p class="description"><?php esc_html_e( 'Rotation pauses on hover or focus and respects reduced motion. Visitors can pause it.', 'cro-buddy' ); ?></p></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-author"><?php esc_html_e( 'Reviewer name', 'cro-buddy' ); ?></label></th><td><select id="crobuddy-reviews-author" name="author"><option value="first_name"><?php esc_html_e( 'First name only', 'cro-buddy' ); ?></option><option value="anonymous"><?php esc_html_e( 'Anonymous customer', 'cro-buddy' ); ?></option></select><p class="description"><?php esc_html_e( 'Uses the public review author. Email addresses are never displayed. Verified owner appears only when WooCommerce confirms it.', 'cro-buddy' ); ?></p></td></tr>
<tr><th scope="row"><label for="crobuddy-reviews-heading"><?php esc_html_e( 'Optional heading', 'cro-buddy' ); ?></label></th><td><input class="regular-text" id="crobuddy-reviews-heading" name="heading" type="text" maxlength="160"></td></tr>
</tbody></table>
<p><button class="button button-secondary" type="submit" id="crobuddy-generate-reviews"><?php esc_html_e( 'Generate shortcode & preview', 'cro-buddy' ); ?></button></p>
<p id="crobuddy-reviews-status" role="status" aria-live="polite"></p>
<div id="crobuddy-reviews-result" hidden>
<label for="crobuddy-reviews-shortcode"><strong><?php esc_html_e( 'Your shortcode', 'cro-buddy' ); ?></strong></label>
<textarea id="crobuddy-reviews-shortcode" class="large-text code" rows="3" readonly></textarea>
<p><button class="button" type="button" id="crobuddy-copy-reviews"><?php esc_html_e( 'Copy shortcode', 'cro-buddy' ); ?></button></p>
<p><?php esc_html_e( 'Paste into a Shortcode block on a page, a shortcode-compatible widget, or Cart & checkout → Helpful checkout content → Open block editor. Publish that content to display it. This does not insert reviews automatically.', 'cro-buddy' ); ?></p>
<h4><?php esc_html_e( 'Preview', 'cro-buddy' ); ?></h4>
<p class="description"><?php esc_html_e( 'Layout preview only. On the storefront, colors and typography inherit your active theme.', 'cro-buddy' ); ?></p>
<div id="crobuddy-reviews-preview"></div>
</div>
</form>
</section>
