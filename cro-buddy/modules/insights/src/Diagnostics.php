<?php
/**
 * Evidence-backed findings. A funnel locates drop-off; it does not establish cause.
 *
 * @package ConvertSellInsights
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** Build a bounded list of next checks from supported measurements. */
final class Diagnostics {
	/**
	 * Generate honest, actionable findings without inventing a recoverable value.
	 *
	 * @since 0.1.0
	 * @param array<string,mixed> $report Normalized local or Google report.
	 * @return array<int,array<string,string>> Findings.
	 */
	public static function analyze( array $report ): array {
		$cards = array();
		$steps = array();
		foreach ( $report['stages'] ?? array() as $stage ) {
			$steps[ $stage['key'] ?? '' ] = max( 0, (int) ( $stage['count'] ?? 0 ) );
		}
		$views = max( 0, (int) ( $report['stages'][0]['count'] ?? 0 ) );
		$settings_url = crobuddy_insights_url( array( 'tab' => 'settings' ) );
		if ( 0 === $views ) {
			$cards[] = self::card( 'info', __( 'Waiting for a measurable journey', 'cro-buddy' ), __( 'No eligible starting-step entries appear in this report.', 'cro-buddy' ), __( 'Check the reporting period, tracking setup and statistics consent. A new setup cannot reconstruct earlier local journeys.', 'cro-buddy' ), __( 'Review setup', 'cro-buddy' ), $settings_url );
			return $cards;
		}
		if ( $views < 100 ) {
			$cards[] = self::card( 'info', __( 'More traffic is needed', 'cro-buddy' ), sprintf( /* translators: %d: eligible starting-step entries. */ __( 'This report contains %d eligible starting-step entries.', 'cro-buddy' ), $views ), __( 'Keep collecting before judging conversion performance. The display threshold is a safeguard, not statistical proof.', 'cro-buddy' ), '', '' );
		}
		$quality = $report['quality'] ?? array();
		foreach ( $quality['warnings'] ?? array() as $warning ) {
			if ( is_string( $warning ) ) {
				$cards[] = self::card( 'warning', __( 'Check measurement coverage', 'cro-buddy' ), $warning, __( 'Resolve the reporting limitation before treating this as a customer-experience problem.', 'cro-buddy' ), __( 'Review setup', 'cro-buddy' ), $settings_url );
			}
		}
		foreach ( array_slice( $report['products'] ?? array(), 0, 20 ) as $product ) {
			$eligible = (int) ( $product['views'] ?? 0 );
			$carts    = (int) ( $product['carts'] ?? 0 );
			if ( $eligible < 100 || $carts > 0 ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $product['name'] ?? __( 'Product', 'cro-buddy' ) ) );
			$cards[] = self::card( 'opportunity', sprintf( /* translators: %s: product name. */ __( 'Review %s', 'cro-buddy' ), $name ), sprintf( /* translators: %d: product views within the selected reporting definition. */ __( '%d product views and no recorded add-to-cart activity in this report.', 'cro-buddy' ), $eligible ), __( 'Verify tracking and product availability, then review the buy button, price clarity, images and product information. These figures do not identify why shoppers left.', 'cro-buddy' ), __( 'Open product', 'cro-buddy' ), (string) ( $product['edit_url'] ?? '' ) );
			$last = array_key_last( $cards );
			$id = (string) ( $product['id'] ?? '' );
			if ( ctype_digit( $id ) && (int) $id > 0 && function_exists( 'get_post_type' ) && 'product' === get_post_type( (int) $id ) ) { $cards[$last]['focus'] = 'product:' . (int) $id; }
			if ( function_exists( 'crobuddy_section_url' ) ) { $cards[$last]['tool_url'] = crobuddy_section_url( 'products' ) . '#crobuddy-setting-product_guidance'; $cards[$last]['tool_label'] = __( 'Review product guidance', 'cro-buddy' ); }
			if ( count( $cards ) >= 4 ) {
				break;
			}
		}
		if ( $views >= 100 && ( $steps['begin_checkout'] ?? 0 ) >= 100 && ( $steps['purchase'] ?? 0 ) < ( $steps['begin_checkout'] / 2 ) ) {
			$cards[] = self::card( 'opportunity', __( 'Review checkout progression', 'cro-buddy' ), sprintf( /* translators: 1: checkout count, 2: purchase count. */ __( '%1$d checkout entries and %2$d purchases in this ordered funnel.', 'cro-buddy' ), $steps['begin_checkout'], $steps['purchase'] ?? 0 ), __( 'Check event coverage, payment errors, delivery costs and checkout usability. Review guidance only if it addresses a verified issue; this pattern does not establish a cause.', 'cro-buddy' ), '', '' );
			$last = array_key_last( $cards );
			if ( function_exists( 'crobuddy_section_url' ) ) { $cards[$last]['tool_url'] = crobuddy_section_url( 'checkout' ); $cards[$last]['tool_label'] = __( 'Review cart & checkout settings', 'cro-buddy' ); }
		}
		$cart_entries = $steps['add_to_cart'] ?? 0;
		$checkout_entries = $steps['begin_checkout'] ?? 0;
		if ( isset( $steps['begin_checkout'] ) && empty( $quality['warnings'] ) && $cart_entries >= 100 && $checkout_entries < $cart_entries / 2 ) {
			$cards[] = self::card(
				'opportunity',
				__( 'Review the path from cart to checkout', 'cro-buddy' ),
				sprintf( /* translators: 1: cart entries, 2: checkout entries. */ __( '%1$d cart entries and %2$d checkout starts in this ordered funnel.', 'cro-buddy' ), $cart_entries, $checkout_entries ),
				__( 'Try a representative cart on mobile. Check that delivery costs are clear and the checkout button is easy to find.', 'cro-buddy' ),
				'',
				''
			);
			$last = array_key_last( $cards );
			if ( function_exists( 'crobuddy_section_url' ) ) {
				$cards[ $last ]['tool_url'] = crobuddy_section_url( 'checkout' );
				$cards[ $last ]['tool_label'] = __( 'Review cart settings', 'cro-buddy' );
			}
		}

		if ( empty( $cards ) ) {
			$cards[] = self::card( 'info', __( 'Choose a focused comparison', 'cro-buddy' ), __( 'There is activity, and no supported issue has been established from these totals alone.', 'cro-buddy' ), __( 'Compare the same dates by device or traffic source and inspect a high-traffic product before deciding what to change.', 'cro-buddy' ), '', '' );
		}
		return array_slice( $cards, 0, 5 );
	}

	/**
	 * Create a consistent finding payload for the admin renderer.
	 *
	 * @since 0.1.0
	 * @param string $level Presentation level.
	 * @param string $title Finding title.
	 * @param string $evidence Observed evidence.
	 * @param string $action Proposed next check.
	 * @param string $label Optional button text.
	 * @param string $url Optional local action URL.
	 * @return array<string,string> Finding.
	 */
	private static function card( string $level, string $title, string $evidence, string $action, string $label, string $url ): array {
		return compact( 'level', 'title', 'evidence', 'action', 'label', 'url' );
	}
}
