<?php
/** Accessible, server-rendered flow and drop-off figures. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;
final class Flow {
	/** @since 0.2.0 @param int $count Count. @param string $unit User or session unit. @return string Localized figure. */
	private static function figure( int $count, string $unit ): string {
		$format = 'users' === $unit
			/* translators: %s: number of users. */
			? _n( '%s user', '%s users', $count, 'cro-buddy' )
			/* translators: %s: number of sessions. */
			: _n( '%s session', '%s sessions', $count, 'cro-buddy' );
		return sprintf( $format, number_format_i18n( $count ) );
	}
	/** @since 0.2.0 @param array $report A closed funnel. @return void */
	public static function render( array $report ): void {
		$stages = $report['stages'] ?? array();
		$losses = Funnel::losses( $stages );
		$unit = 'users' === ( $report['unit'] ?? '' ) ? 'users' : 'sessions';
		$start = max( 1, (int) ( $stages[0]['count'] ?? 0 ) );
		if ( empty( $stages ) || 0 === array_sum( array_column( $stages, 'count' ) ) ) {
			echo '<div class="csi-empty"><strong>' . esc_html__( 'Waiting for measured activity', 'cro-buddy' ) . '</strong><p>' . esc_html__( 'Check the selection, reporting period and tracking setup. New page tracking cannot reconstruct historical visits.', 'cro-buddy' ) . '</p></div>';
			return;
		}
		?>
		<div class="csi-flow-summary">
		<?php foreach ( array( 'largest_count' => __( 'Largest drop by count', 'cro-buddy' ), 'highest_rate' => __( 'Highest drop-off rate', 'cro-buddy' ) ) as $key => $label ) : $index = $losses[ $key ]; ?>
		<div><small><?php echo esc_html( $label ); ?></small><?php if ( null !== $index ) : $row = $losses['transitions'][ $index ]; $ties = count( array_filter( $losses['transitions'], static fn( $r ) => 'largest_count' === $key ? $r['lost'] === $row['lost'] : $r['rate'] === $row['rate'] ) ) > 1; ?><strong><?php echo esc_html( $row['from'] . ' → ' . $row['to'] ); ?></strong><span><?php echo esc_html( self::figure( $row['lost'], $unit ) . ' · ' . number_format_i18n( $row['rate'], 1 ) . '%' . ( $ties ? ' (' . __( 'tied', 'cro-buddy' ) . ')' : '' ) ); ?></span><?php else : ?><strong><?php esc_html_e( 'No recorded drop-off', 'cro-buddy' ); ?></strong><?php endif; ?></div>
		<?php endforeach; ?>
		</div>
		<svg class="csi-flow" viewBox="0 0 1000 360" role="img" aria-label="<?php echo esc_attr__( 'Conversion flow with counts and previous-step drop-off percentages', 'cro-buddy' ); ?>">
		<?php $gap = 860 / max( 1, count( $stages ) - 1 ); foreach ( $stages as $i => $stage ) :
			$x = 60 + $i * $gap; $h = 140 * (int) $stage['count'] / $start;
			if ( isset( $stages[ $i + 1 ] ) ) :
				$next_h = 140 * (int) $stages[ $i + 1 ]['count'] / $start; $nx = $x + $gap; $mid = $x + $gap / 2;
			?>
			<path d="<?php echo esc_attr( "M" . ($x+20) . " 75 C{$mid} 75 {$mid} 75 {$nx} 75 L{$nx} " . (75+$next_h) . " C{$mid} " . (75+$next_h) . " {$mid} " . (75+$next_h) . ' ' . ($x+20) . ' ' . (75+$next_h) . ' Z' ); ?>" fill="#6652c8" opacity=".22" />
			<?php $row = $losses['transitions'][ $i ]; if ( $row['lost'] > 0 ) : $lost_h = $h - $next_h; $end = $x + $gap * .62; $exit_top = 250 - $lost_h / 2; $exit_bottom = 250 + $lost_h / 2; ?>
			<path d="<?php echo esc_attr( 'M' . ($x+20) . ' ' . (75+$next_h) . " C{$mid} " . (75+$next_h) . " {$mid} {$exit_top} {$end} {$exit_top} L{$end} {$exit_bottom} C{$mid} {$exit_bottom}" . " {$mid} " . (75+$h) . ' ' . ($x+20) . ' ' . (75+$h) . ' Z' ); ?>" fill="#d28048" opacity=".55" />
			<?php endif; ?><text x="<?php echo esc_attr( (string) ( $x + $gap * .5 ) ); ?>" y="332" text-anchor="middle" class="csi-flow-loss"><?php echo esc_html( self::figure( $row['lost'] ?? 0, $unit ) ); ?></text><text x="<?php echo esc_attr( (string) ( $x + $gap * .5 ) ); ?>" y="352" text-anchor="middle" class="csi-flow-note"><?php echo esc_html( null === $row['rate'] ? '—' : number_format_i18n( $row['rate'], 1 ) . '% ' . __( 'drop-off', 'cro-buddy' ) ); ?></text>
			<?php endif; ?>
			<g tabindex="0"><title><?php echo esc_html( $stage['label'] . ': ' . self::figure( $stage['count'], $unit ) ); ?></title><rect x="<?php echo esc_attr( (string) $x ); ?>" y="75" width="20" height="<?php echo esc_attr( (string) $h ); ?>" rx="3" fill="#6652c8"/><text x="<?php echo esc_attr( (string) ( $x + 10 ) ); ?>" y="23" text-anchor="middle" class="csi-flow-stage"><?php echo esc_html( $stage['label'] ); ?></text><text x="<?php echo esc_attr( (string) ( $x + 10 ) ); ?>" y="53" text-anchor="middle" class="csi-flow-value"><?php echo esc_html( number_format_i18n( $stage['count'] ) ); ?></text></g>
		<?php endforeach; ?>
		</svg>
		<ol class="csi-flow-mobile">
		<?php foreach ( $stages as $i => $stage ) : ?><li><strong><?php echo esc_html( $stage['label'] ); ?> <span><?php echo esc_html( number_format_i18n( $stage['count'] ) ); ?></span></strong><?php if ( isset( $losses['transitions'][ $i ] ) ) : $r = $losses['transitions'][ $i ]; ?><p><?php echo esc_html( self::figure( $r['lost'] ?? 0, $unit ) . ' · ' . ( null === $r['rate'] ? '—' : number_format_i18n( $r['rate'], 1 ) . '%' ) . ' ' . __( 'drop-off before the next step', 'cro-buddy' ) ); ?></p><?php endif; ?></li><?php endforeach; ?>
		</ol>
		<p class="csi-help"><?php esc_html_e( 'Drop-off = (previous step − next step) ÷ previous step. Branches show no matching next step in this closed funnel; they do not prove the visitor left the site. Recent sessions may still be in progress. Rankings use the first tied step. Small samples require caution.', 'cro-buddy' ); ?></p>
		<details class="csi-flow-metrics"><summary><?php esc_html_e( 'Step-by-step figures', 'cro-buddy' ); ?></summary><div class="csi-table-scroll"><table class="widefat"><thead><tr><th><?php esc_html_e( 'Transition', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Continued', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Drop-off', 'cro-buddy' ); ?></th><th>%</th></tr></thead><tbody><?php foreach ( $losses['transitions'] as $r ) : ?><tr><th scope="row"><?php echo esc_html( $r['from'] . ' → ' . $r['to'] ); ?></th><td><?php echo esc_html( $r['continued'] . ' / ' . $r['entered'] ); ?></td><td><?php echo esc_html( null === $r['lost'] ? '—' : $r['lost'] ); ?></td><td><?php echo esc_html( null === $r['rate'] ? '—' : number_format_i18n( $r['rate'], 1 ) . '%' ); ?></td></tr><?php endforeach; ?></tbody></table></div></details>
		<?php
	}
}
