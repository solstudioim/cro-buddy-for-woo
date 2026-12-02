<?php
/** Shared funnel arithmetic, independent of reporting source. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;
final class Funnel {
	/** @since 0.2.0 @param array $stages Ordered closed-funnel counts. @return array Transitions and independent count/rate leaders. */
	public static function losses( array $stages ): array {
		$rows = array(); $max_count = null; $max_rate = null;
		for ( $i = 0; $i < count( $stages ) - 1; ++$i ) {
			$entered = max( 0, (int) $stages[ $i ]['count'] );
			$continued = max( 0, (int) $stages[ $i + 1 ]['count'] );
			$valid = $continued <= $entered;
			$lost = $valid ? $entered - $continued : null;
			$rate = $valid && $entered > 0 ? 100 * $lost / $entered : null;
			$rows[] = array( 'from' => $stages[ $i ]['label'], 'to' => $stages[ $i + 1 ]['label'], 'entered' => $entered, 'continued' => $continued, 'lost' => $lost, 'rate' => $rate );
			if ( null !== $lost && $lost > 0 && ( null === $max_count || $lost > $rows[ $max_count ]['lost'] ) ) { $max_count = $i; }
			if ( null !== $rate && $rate > 0 && ( null === $max_rate || $rate > $rows[ $max_rate ]['rate'] ) ) { $max_rate = $i; }
		}
		return array( 'transitions' => $rows, 'largest_count' => $max_count, 'highest_rate' => $max_rate );
	}
}
