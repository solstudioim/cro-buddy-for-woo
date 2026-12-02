<?php
/** Lightweight title lookup, independent of analytics/report generation. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;

/** Bounded catalog lookup with no order queries or post-content hydration. */
final class ScopeSearch {
	const LIMIT = 20;

	/** @since 0.4.0 @param string $term Search text. @param bool $initial Allow an initial bounded list. @param bool $products_only Native sales supports products only. @return array Public page/product labels. */
	public static function options( string $term, bool $initial = false, bool $products_only = false ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return array(); }
		$term = trim( sanitize_text_field( $term ) );
		$term = function_exists( 'mb_substr' ) ? mb_substr( $term, 0, 80 ) : substr( $term, 0, 80 );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $term ) : strlen( $term );
		if ( $length < 2 && ! ( $initial && '' === $term ) ) { return array(); }
		$key = 'scope:' . md5( ( $products_only ? 'product' : 'all' ) . '|' . determine_locale() . '|' . $term . '|' . wp_cache_get_last_changed( 'posts' ) );
		$cached = wp_cache_get( $key, 'convertsell_insights' );
		if ( is_array( $cached ) ) { return $cached; }
		global $wpdb;
		// WP_Query cannot project just these three fields. Keep content/meta/taxonomy out of this lookup.
		$posts = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_title, post_type FROM %i
			WHERE post_type IN ('product', %s) AND post_status='publish' AND post_password=''
			AND post_title LIKE %s ORDER BY post_title ASC, ID ASC LIMIT %d",
			$wpdb->posts, $products_only ? 'product' : 'page', '%' . $wpdb->esc_like( $term ) . '%', self::LIMIT
		) );
		$result = array();
		foreach ( $posts as $post ) {
			$result[] = array( 'key' => $post->post_type . ':' . $post->ID, 'label' => sprintf( '%s: %s (#%d)', 'product' === $post->post_type ? __( 'Product', 'cro-buddy' ) : __( 'Page', 'cro-buddy' ), wp_strip_all_tags( $post->post_title ), $post->ID ) );
		}
		// Cross-request reuse only when the site's object cache supports it; never add per-term options.
		wp_cache_set( $key, $result, 'convertsell_insights', 60 );
		return $result;
	}
}
