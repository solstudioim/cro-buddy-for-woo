<?php
/** Authenticated improvement journal UI and async mutations. @package ConvertSellInsights */
namespace CROBuddy\Insights;
defined( 'ABSPATH' ) || exit;

final class ChangeLogAdmin {
	/** Register admin-only work. @return void */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'upgrade' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_csi_change', array( self::class, 'ajax' ) );
		add_action( 'admin_post_csi_change', array( self::class, 'post' ) );
	}
	/** No table checks or schema operations on storefront requests. @return void */
	public static function upgrade(): void {
		if ( current_user_can( 'manage_woocommerce' ) && ChangeLog::VERSION !== get_option( 'csi_changes_version' ) ) { ChangeLog::install(); }
	}
	/** @param string $hook Admin screen. @return void */
	public static function assets( string $hook ): void {
		if ( 'toplevel_page_cro-buddy' === $hook && 'changes' === crobuddy_insights_tab() ) {
			wp_enqueue_script( 'csi-changes', CROBUDDY_INSIGHTS_URL . 'assets/changes.js', array(), CROBUDDY_INSIGHTS_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
			wp_localize_script( 'csi-changes', 'csiChanges', array( 'url' => admin_url( 'admin-ajax.php' ), 'saving' => __( 'Saving…', 'cro-buddy' ), 'error' => __( 'Could not save. Check your connection and try again.', 'cro-buddy' ) ) );
		}
	}
	/** Bounded read-only controls. @return string */
	private static function query( string $key, string $default = '' ): string {
		return isset( $_GET[$key] ) && is_string( $_GET[$key] ) ? substr( sanitize_text_field( wp_unslash( $_GET[$key] ) ), 0, 200 ) : $default;
	}
	/** Preserve focused report controls on navigation. @return string */
	public static function url( array $args = array() ): string {
		return crobuddy_insights_url( array_merge( array( 'tab' => 'changes' ), $args ) );
	}
	/** Mutations always require the same capability, POST and CSRF protection. @return array|\WP_Error */
	public static function mutate( array $input ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! wp_verify_nonce( is_string( $input['_wpnonce'] ?? null ) ? $input['_wpnonce'] : '', 'csi_change' ) ) { return new \WP_Error( 'forbidden', __( 'Permission or form verification failed. Reload and try again.', 'cro-buddy' ) ); }
		$operation = $input['operation'] ?? '';
		if ( 'create' === $operation ) {
			if ( '1' === ( $input['is_ai_draft'] ?? '' ) && '1' !== ( $input['change_confirmed'] ?? '' ) ) { return new \WP_Error( 'confirmation', __( 'Confirm that you made this change before saving its baseline.', 'cro-buddy' ) ); }
			$result = ChangeLog::create( $input );
		} elseif ( in_array( $operation, array( 'notes', 'compare' ), true ) ) {
			$result = ChangeLog::update( absint( $input['id'] ?? 0 ), $input, 'compare' === $operation );
		} else { return new \WP_Error( 'invalid', __( 'Unknown change-log action.', 'cro-buddy' ) ); }
		if ( is_wp_error( $result ) ) { return $result; }
		if ( false === $result ) { return new \WP_Error( 'storage', __( 'Could not save the improvement. Try again.', 'cro-buddy' ) ); }
		$id = 'create' === $operation ? (int) $result : absint( $input['id'] ?? 0 );
		return array( 'id' => $id, 'url' => self::url() . '#csi-change-' . $id, 'message' => __( 'Improvement saved.', 'cro-buddy' ), 'html' => 'create' === $operation ? '' : self::entry_html( ChangeLog::get( $id ) ) );
	}
	/** @return void */
	public static function ajax(): void {
		$result = self::mutate( wp_unslash( $_POST ) );
		if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ), 'forbidden' === $result->get_error_code() ? 403 : 400 ); }
		wp_send_json_success( $result );
	}
	/** Progressive enhancement for browsers without JS. @return void */
	public static function post(): void {
		$result = self::mutate( wp_unslash( $_POST ) );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400, 'back_link' => true ) ); }
		wp_safe_redirect( $result['url'] ); exit;
	}
	/** @return void */
	private static function fields( string $operation, int $id = 0 ): void {
		wp_nonce_field( 'csi_change' );
		echo '<input type="hidden" name="action" value="csi_change"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
	}
	/** Render at most20 compact snapshots; no report calls while listing. @return void */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { return; }
		$scope = Scope::parse( array( 'focus' => self::query( 'focus', 'all' ) ) );
		$source = self::query( 'report_source', 'local' );
		$draft = get_transient( 'csi_ai_draft_' . get_current_user_id() );
		$draft_key = self::query( 'draft_key' );
		$draft = is_array( $draft ) && $draft_key && hash_equals( $draft['key'], $draft_key ) ? $draft : null;
		if ( $draft ) { $scope = Scope::parse( array( 'focus' => $draft['focus'] ) ); $source = $draft['source']; }
		$options = array( 'all' => __( 'All products', 'cro-buddy' ) );
		foreach ( ScopeSearch::options( '', true, 'woo' === $source ) as $option ) { $options[$option['key']] = $option['label']; }
		if ( $scope['id'] ) { $options[$scope['focus']] = Scope::metadata( $scope )['label']; }
		?>
		<section class="csi-panel"><h2><?php esc_html_e( 'Record an improvement', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'After making a change, record what changed and why. We save the previous seven complete days now; the after window covers the next seven complete days. The change day is excluded.', 'cro-buddy' ); ?></p><p class="csi-help"><?php esc_html_e( 'Local comparisons use UTC calendar days; WooCommerce uses the store timezone. GA4 comparisons are not available here yet. Notes stay in this site database; do not enter customer details or secrets.', 'cro-buddy' ); ?></p>
		<?php if ( $draft ) : ?><p class="notice notice-info inline"><?php esc_html_e( 'This AI suggestion is a draft, not a completed change. Review it, make the change, then record it to save a baseline. Nothing has been applied automatically.', 'cro-buddy' ); ?></p><?php endif; ?>
		<form class="csi-change-form" data-scope-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-scope-nonce="<?php echo esc_attr( wp_create_nonce( 'csi_scope_search' ) ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::fields( 'create' ); ?>
		<input type="hidden" name="submission_key" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
		<p class="csi-change-field"><label for="csi-change-title"><strong><?php esc_html_e( 'Title (required)', 'cro-buddy' ); ?></strong></label><input id="csi-change-title" class="widefat" name="title" required maxlength="160" value="<?php echo esc_attr( $draft['title'] ?? self::query( 'improvement' ) ); ?>" placeholder="<?php esc_attr_e( 'For example: clarified delivery information', 'cro-buddy' ); ?>"></p>
		<p class="csi-change-field"><label for="csi-change-description"><strong><?php esc_html_e( 'Description of changes (optional)', 'cro-buddy' ); ?></strong></label><textarea id="csi-change-description" class="widefat" name="notes" rows="3" maxlength="2000" placeholder="<?php esc_attr_e( 'Describe the changes you made, why you made them, and anything else that may affect the result.', 'cro-buddy' ); ?>"><?php echo esc_textarea( $draft['notes'] ?? '' ); ?></textarea></p>
		<div class="csi-filters"><label><?php esc_html_e( 'Comparison source', 'cro-buddy' ); ?><select name="report_source" required><?php if ( 'ga4' === $source ) : ?><option value="" selected disabled><?php esc_html_e( 'Choose a supported comparison source', 'cro-buddy' ); ?></option><?php endif; ?><option value="local" <?php selected( $source, 'local' ); ?>><?php esc_html_e( 'Local ordered sessions', 'cro-buddy' ); ?></option><option value="woo" <?php selected( $source, 'woo' ); ?>><?php esc_html_e( 'WooCommerce sales', 'cro-buddy' ); ?></option></select></label>
		<label><?php esc_html_e( 'Find a page or product', 'cro-buddy' ); ?><input type="search" class="csi-scope-search" maxlength="80" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="csi-scope-results" autocomplete="off"><span class="csi-scope-results" id="csi-scope-results" role="listbox" hidden></span></label><span class="csi-scope-status" role="status" aria-live="polite"></span>
		<label><?php esc_html_e( 'Page or product', 'cro-buddy' ); ?><select name="focus"><?php foreach ( $options as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $scope['focus'], $key ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		</div><p class="csi-help"><?php esc_html_e( 'The comparison uses all devices and traffic sources. Local test traffic is included only when Test traffic is checked. WooCommerce has no CRO Buddy test-session filter.', 'cro-buddy' ); ?></p>
		<p><label><input type="checkbox" name="test" value="1" <?php checked( 'woo' !== $source && '1' === self::query( 'test' ) ); ?> <?php disabled( $source, 'woo' ); ?>><?php esc_html_e( 'Test traffic (local only)', 'cro-buddy' ); ?></label></p>
		<?php if ( $draft ) : ?><input type="hidden" name="is_ai_draft" value="1"><p><label><input type="checkbox" name="change_confirmed" value="1" required><?php esc_html_e( 'I have made this change and want to record it with a baseline.', 'cro-buddy' ); ?></label></p><?php endif; ?>
		<button class="button button-primary" type="submit"><?php esc_html_e( 'Record change and save baseline', 'cro-buddy' ); ?></button><p class="csi-change-feedback" role="status" aria-live="polite"></p></form></section>
		<section aria-labelledby="csi-history"><h2 id="csi-history"><?php esc_html_e( 'Improvement history', 'cro-buddy' ); ?></h2><p><?php esc_html_e( 'Comparisons are descriptive. Campaigns, seasonality, traffic mix, consent and other changes can affect results. No winner or causal uplift is calculated.', 'cro-buddy' ); ?></p>
		<?php
		$rows = ChangeLog::entries( absint( self::query( 'before' ) ) );
		foreach ( array_slice( $rows, 0, 20 ) as $row ) { echo self::entry_html( $row ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped template below.
		if ( ! $rows ) { echo '<p>' . esc_html__( 'No improvements recorded yet.', 'cro-buddy' ) . '</p>'; }
		if ( count( $rows ) > 20 ) { echo '<a class="button" href="' . esc_url( self::url( array( 'before' => $rows[19]['id'] ) ) ) . '">' . esc_html__( 'Older improvements', 'cro-buddy' ) . '</a>'; }
		?></section><?php
	}
	/** Escaped template returned after async updates. @return string */
	public static function entry_html( ?array $row ): string {
		if ( ! $row ) { return ''; }
		$d = json_decode( $row['definition'], true ); $base = json_decode( $row['baseline'], true ); $after = json_decode( $row['followup'], true );
		if ( ! is_array( $d ) || ! is_array( $base ) ) { return ''; }
		$labels = array( 'completion_rate_pct' => __( 'Funnel completion (%, difference in percentage points)', 'cro-buddy' ), 'view_item' => __( 'Product-view sessions', 'cro-buddy' ), 'view_page' => __( 'Page-entry sessions', 'cro-buddy' ), 'add_to_cart' => __( 'Cart sessions', 'cro-buddy' ), 'begin_checkout' => __( 'Checkout sessions', 'cro-buddy' ), 'purchase' => __( 'Purchased sessions', 'cro-buddy' ), 'items_sold' => __( 'Items sold', 'cro-buddy' ), 'orders' => __( 'Qualifying orders', 'cro-buddy' ), 'net_sales' => __( 'Net sales', 'cro-buddy' ) );
		ob_start(); ?>
		<article class="csi-panel csi-change-entry" id="csi-change-<?php echo esc_attr( $row['id'] ); ?>"><h3><?php echo esc_html( $row['title'] ); ?></h3><p><?php echo esc_html( $d['selection']['label'] . ' · ' . ( 'woo' === $d['source'] ? __( 'WooCommerce sales', 'cro-buddy' ) : __( 'Local ordered sessions', 'cro-buddy' ) ) . ' · ' . $d['timezone'] ); ?><?php if ( ! empty( $d['filters']['test'] ) ) { echo ' · ' . esc_html__( 'Test traffic', 'cro-buddy' ); } ?></p>
		<p><?php echo esc_html( sprintf( /* translators: 1: UTC creation timestamp. */ __( 'Recorded %s UTC', 'cro-buddy' ), $row['created_at'] ) ); ?></p>
		<p><?php echo esc_html( __( 'Before: ', 'cro-buddy' ) . $d['windows']['before_start'] . ' → ' . $d['windows']['before_end'] . ' · ' . __( 'After: ', 'cro-buddy' ) . $d['windows']['after_start'] . ' → ' . $d['windows']['after_end'] ); ?></p>
		<?php if ( ! empty( $base['low_sample'] ) || ! empty( $after['low_sample'] ) ) : ?><p class="csi-help"><?php esc_html_e( 'Low sample: fewer than 100 starting sessions. This is not enough to judge an improvement; the display threshold is not a significance test. Verify tracking coverage; missing events cannot be reconstructed.', 'cro-buddy' ); ?></p><?php endif; ?>
		<div class="csi-table-scroll"><table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Metric', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Before', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'After', 'cro-buddy' ); ?></th><th><?php esc_html_e( 'Difference', 'cro-buddy' ); ?></th></tr></thead><tbody>
		<?php foreach ( $base['metrics'] as $key => $value ) : $next = $after['metrics'][$key] ?? null; ?><tr><th scope="row"><?php echo esc_html( ( $labels[$key] ?? $key ) . ( 'net_sales' === $key ? ' (' . $base['currency'] . ')' : '' ) ); ?></th><td><?php echo null === $value ? '—' : esc_html( number_format_i18n( $value, in_array( $key, array( 'net_sales', 'completion_rate_pct' ), true ) ? 2 : 0 ) ); ?></td><td><?php echo null === $next ? '—' : esc_html( number_format_i18n( $next, in_array( $key, array( 'net_sales', 'completion_rate_pct' ), true ) ? 2 : 0 ) ); ?></td><td><?php echo null === $next || null === $value ? '—' : esc_html( number_format_i18n( $next - $value, in_array( $key, array( 'net_sales', 'completion_rate_pct' ), true ) ? 2 : 0 ) ); ?></td></tr><?php endforeach; ?>
		</tbody></table></div>
		<p class="csi-help"><?php esc_html_e( 'Saved snapshots remain fixed until you explicitly refresh. Local raw-data retention and WooCommerce reporting delays can limit completeness. Other plugins or tracking changes may affect comparability.', 'cro-buddy' ); ?></p>
		<?php if ( time() >= $d['windows']['ready_at'] ) : ?><form class="csi-change-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::fields( 'compare', (int) $row['id'] ); ?><button class="button" type="submit"><?php esc_html_e( 'Capture / refresh after results', 'cro-buddy' ); ?></button><p class="csi-change-feedback" role="status" aria-live="polite"></p></form><?php else : ?><p><?php esc_html_e( 'Collecting the after window. Return after its end date to capture results.', 'cro-buddy' ); ?></p><?php endif; ?>
		<details><summary><?php esc_html_e( 'Description and notes', 'cro-buddy' ); ?></summary><form class="csi-change-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php self::fields( 'notes', (int) $row['id'] ); ?><p><label><?php esc_html_e( 'Description of changes and notes', 'cro-buddy' ); ?><textarea class="widefat" name="notes" maxlength="2000" rows="3"><?php echo esc_textarea( $row['notes'] ); ?></textarea></label></p><button class="button" type="submit"><?php esc_html_e( 'Save notes', 'cro-buddy' ); ?></button><p class="csi-change-feedback" role="status" aria-live="polite"></p></form></details></article>
		<?php return (string) ob_get_clean();
	}
}
