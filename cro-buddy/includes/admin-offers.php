<?php
/** Offer controls, rendered inside the workspace Settings API form. @package CROBuddy */
defined( 'ABSPATH' ) || exit;
?>

				<tr>
					<th scope="row"><label for="crobuddy-offer-enabled"><?php esc_html_e( 'Enable upsell / downsell', 'cro-buddy' ); ?></label></th>
					<td>
						<label><input type="checkbox" id="crobuddy-offer-enabled" name="crobuddy_settings[offer_funnel]" value="1" <?php checked( ! empty( $settings['offer_funnel'] ) ); ?> aria-describedby="crobuddy-offer-toggle-help crobuddy-offer-toggle-status"> <?php esc_html_e( 'Show upsell and downsell offers', 'cro-buddy' ); ?></label>
						<p class="description"><?php esc_html_e( 'Accepted or declined offers do not repeat for an unchanged cart and offer configuration. Changed carts or offers are reconsidered for guests and signed-in shoppers. Products already in the cart are not offered again.', 'cro-buddy' ); ?></p>
						<p class="description" id="crobuddy-offer-toggle-help"><?php esc_html_e( 'Saves immediately when switched on or off. Applies to all offer placements; your products, discounts, and checkout add-ons stay unchanged.', 'cro-buddy' ); ?></p>
						<p id="crobuddy-offer-toggle-status" role="status" aria-live="polite"><?php echo esc_html( ! empty( $settings['offer_funnel'] ) ? __( 'Enabled', 'cro-buddy' ) : __( 'Disabled', 'cro-buddy' ) ); ?></p>
						<noscript><p><?php esc_html_e( 'JavaScript is unavailable. Use Save Changes below to save this checkbox.', 'cro-buddy' ); ?></p></noscript>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="crobuddy-offer-placement"><?php esc_html_e( 'Offer placement', 'cro-buddy' ); ?></label></th>
					<td>
						<select id="crobuddy-offer-placement" name="crobuddy_settings[offer_placement]">
							<option value="pre_checkout" <?php selected( 'pre_checkout', $settings['offer_placement'] ); ?>><?php esc_html_e( 'Full page before checkout', 'cro-buddy' ); ?></option>
							<option value="checkout_inline" <?php selected( 'checkout_inline', $settings['offer_placement'] ); ?>><?php esc_html_e( 'Inline before Place Order', 'cro-buddy' ); ?></option>
							<option value="cart_inline" <?php selected( 'cart_inline', $settings['offer_placement'] ); ?>><?php esc_html_e( 'On the cart page', 'cro-buddy' ); ?></option>
							<option value="mini_cart" <?php selected( 'mini_cart', $settings['offer_placement'] ); ?>><?php esc_html_e( 'In the WooCommerce Mini-Cart block', 'cro-buddy' ); ?></option>
							<option value="post_purchase" <?php selected( 'post_purchase', $settings['offer_placement'] ); ?>><?php esc_html_e( 'After purchase follow-up', 'cro-buddy' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'After-purchase acceptance starts a separate checkout and order; it never silently changes or recharges the completed order.', 'cro-buddy' ); ?></p>
					</td>
				</tr>
				<tr><th scope="row"><label for="crobuddy-offer-source"><?php esc_html_e( 'Offer source', 'cro-buddy' ); ?></label></th><td>
					<select id="crobuddy-offer-source" name="crobuddy_settings[offer_source]">
						<?php foreach ( crobuddy_offer_sources() as $source => $label ) : ?>
							<option value="<?php echo esc_attr( $source ); ?>" <?php selected( $source, $settings['offer_source'] ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Automatic matching applies to the cart page and Mini-Cart. The other placements use your selected product.', 'cro-buddy' ); ?></p>
				</td></tr>
				<tr><th scope="row"><label for="crobuddy-offer-fallback"><?php esc_html_e( 'When there’s no match', 'cro-buddy' ); ?></label></th><td>
					<select id="crobuddy-offer-fallback" name="crobuddy_settings[offer_fallback]">
						<option value="skip" <?php selected( 'skip', $settings['offer_fallback'] ); ?>><?php esc_html_e( 'Skip the offer', 'cro-buddy' ); ?></option>
						<option value="manual" <?php selected( 'manual', $settings['offer_fallback'] ); ?>><?php esc_html_e( 'Use the selected upsell product', 'cro-buddy' ); ?></option>
					</select>
				</td></tr>
				</table></section>
				<section class="crobuddy-settings-card crobuddy-offer-products">
				<h3><?php esc_html_e( 'Offer products', 'cro-buddy' ); ?></h3>
				<table class="form-table" role="presentation">
				<?php crobuddy_product_select_row( 'upsell_product_id', __( 'Upsell product', 'cro-buddy' ), $settings, 'manual' === $settings['offer_source'] || 'manual' === $settings['offer_fallback'] || ! in_array( $settings['offer_placement'], array( 'cart_inline', 'mini_cart' ), true ) ); ?>
				<tr><th scope="row"><label for="crobuddy-upsell-discount"><?php esc_html_e( 'Upsell discount', 'cro-buddy' ); ?></label></th><td><input type="number" min="0" max="100" id="crobuddy-upsell-discount" name="crobuddy_settings[upsell_discount]" value="<?php echo esc_attr( (string) $settings['upsell_discount'] ); ?>">%</td></tr>
				<tr><th scope="row"><label for="crobuddy-upsell-countdown"><?php esc_html_e( 'Upsell countdown', 'cro-buddy' ); ?></label></th><td><input type="number" min="0" max="1440" id="crobuddy-upsell-countdown" name="crobuddy_settings[upsell_countdown]" value="<?php echo esc_attr( (string) $settings['upsell_countdown'] ); ?>"> <?php esc_html_e( 'minutes', 'cro-buddy' ); ?><p class="description"><?php esc_html_e( 'Set to 0 to disable. Refreshing does not restart the timer.', 'cro-buddy' ); ?></p></td></tr>
				<?php crobuddy_product_select_row( 'downsell_product_id', __( 'Downsell product', 'cro-buddy' ), $settings ); ?>
				<tr><th scope="row"><label for="crobuddy-downsell-discount"><?php esc_html_e( 'Downsell discount', 'cro-buddy' ); ?></label></th><td><input type="number" min="0" max="100" id="crobuddy-downsell-discount" name="crobuddy_settings[downsell_discount]" value="<?php echo esc_attr( (string) $settings['downsell_discount'] ); ?>">%</td></tr>
				<tr><th scope="row"><label for="crobuddy-downsell-countdown"><?php esc_html_e( 'Downsell countdown', 'cro-buddy' ); ?></label></th><td><input type="number" min="0" max="1440" id="crobuddy-downsell-countdown" name="crobuddy_settings[downsell_countdown]" value="<?php echo esc_attr( (string) $settings['downsell_countdown'] ); ?>"> <?php esc_html_e( 'minutes', 'cro-buddy' ); ?><p class="description"><?php esc_html_e( 'Set to 0 to disable. Use a duration the store will actually honor.', 'cro-buddy' ); ?></p></td></tr>
