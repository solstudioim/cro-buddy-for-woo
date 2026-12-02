<?php
/** Shared basket matching for storefront offers and the editor simulation. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

function crobuddy_offer_sources(): array {
	return array(
		'manual' => __( 'Choose a product', 'cro-buddy' ),
		'cross_sells' => __( 'WooCommerce cross-sells', 'cro-buddy' ),
		'upsells' => __( 'WooCommerce upsells', 'cro-buddy' ),
		'related' => __( 'Match by category or tag', 'cro-buddy' ),
	);
}

/** A predictable, bounded match. Basket order reflects the order items were added. */
function crobuddy_select_offer( array $basket, array $settings ): array {
	$source = $settings['offer_source'] ?? 'manual';
	$id = absint( $settings['upsell_product_id'] ?? 0 );
	$basket = array_values( array_unique( array_map( 'absint', $basket ) ) );
	if ( 'manual' === $source || ! in_array( $settings['offer_placement'], array( 'cart_inline', 'mini_cart' ), true ) ) {
		return array( 'id' => $id, 'source' => 'manual', 'origin' => 0 );
	}
	$eligible = static function ( int $id ) use ( $basket ): bool {
		return $id && ! in_array( $id, $basket, true ) && ! crobuddy_offer_product_issue( $id, true ) &&
			! get_post_field( 'post_password', $id );
	};
	foreach ( array_slice( array_reverse( $basket ), 0, 10 ) as $origin ) {
		$product = wc_get_product( $origin );
		if ( ! $product ) {
			continue;
		}
		switch ( $source ) {
			case 'cross_sells':
				$ids = $product->get_cross_sell_ids();
				break;
			case 'upsells':
				$ids = $product->get_upsell_ids();
				break;
			default:
				$terms = array( 'relation' => 'OR' );
				foreach ( array( 'product_cat' => $product->get_category_ids(), 'product_tag' => $product->get_tag_ids() ) as $taxonomy => $ids ) {
					if ( $ids ) {
						$terms[] = array( 'taxonomy' => $taxonomy, 'field' => 'term_id', 'terms' => $ids );
					}
				}
				$ids = count( $terms ) > 1 ? get_posts( array(
					'post_type' => 'product',
					'post_status' => 'publish',
					'has_password' => false,
					'post__not_in' => $basket,
					'fields' => 'ids',
					'posts_per_page' => 20,
					'orderby' => 'ID',
					'order' => 'ASC',
					'tax_query' => $terms,
				) ) : array();
		}
		foreach ( array_slice( $ids, 0, 20 ) as $candidate ) {
			if ( $eligible( (int) $candidate ) ) {
				return array( 'id' => (int) $candidate, 'source' => $source, 'origin' => $origin );
			}
		}
	}
	if ( 'manual' === ( $settings['offer_fallback'] ?? '' ) && $eligible( $id ) ) {
		return array( 'id' => $id, 'source' => 'fallback', 'origin' => 0 );
	}
	return array( 'id' => 0, 'source' => 'no_match', 'origin' => 0 );
}
