<?php
/** Optional daily admin digest. @package CROBuddy */
defined( 'ABSPATH' ) || exit;

function crobuddy_save_digest_setting(): void {
	if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		wp_die( esc_html__( 'Settings access is required.', 'cro-buddy' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'crobuddy_digest' );
	if ( isset( $_POST['crobuddy_digest_enabled'] ) && '1' === $_POST['crobuddy_digest_enabled'] ) {
		update_option( 'crobuddy_digest_enabled', 'yes', false );
		crobuddy_schedule_digest();
	} else {
		delete_option( 'crobuddy_digest_enabled' );
		wp_clear_scheduled_hook( 'crobuddy_daily_digest' );
	}
	wp_safe_redirect( crobuddy_section_url( 'connections' ) . '#crobuddy-digest' );
	exit;
}
add_action( 'admin_post_crobuddy_save_digest', 'crobuddy_save_digest_setting' );

function crobuddy_schedule_digest(): void {
	if ( 'yes' === get_option( 'crobuddy_digest_enabled' ) && ! wp_next_scheduled( 'crobuddy_daily_digest' ) ) {
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'crobuddy_daily_digest' );
	}
}
add_action( 'admin_init', 'crobuddy_schedule_digest' );

function crobuddy_render_digest_setting(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	?>
	<section class="crobuddy-settings-card" id="crobuddy-digest">
		<h3><?php esc_html_e( 'Daily advisor email', 'cro-buddy' ); ?></h3>
		<p><?php esc_html_e( 'Send a short store summary to the WordPress administration email. The digest includes counts and admin links.', 'cro-buddy' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<?php wp_nonce_field( 'crobuddy_digest' ); ?>
			<input type="hidden" name="action" value="crobuddy_save_digest">
			<p><label><input type="checkbox" name="crobuddy_digest_enabled" value="1" <?php checked( 'yes', get_option( 'crobuddy_digest_enabled', 'no' ) ); ?>> <?php esc_html_e( 'Send a daily summary', 'cro-buddy' ); ?></label></p>
			<button type="submit" class="button"><?php esc_html_e( 'Save email preference', 'cro-buddy' ); ?></button>
		</form>
	</section>
	<?php
}

function crobuddy_digest_body(): string {
	$unpaid = crobuddy_unpaid_order_evidence();
	$catalog = get_transient( 'crobuddy_catalog_checks' );
	$lines = array(
		__( 'CRO Buddy store summary', 'cro-buddy' ),
		'',
		$unpaid['sampled'] ? __( 'Unpaid orders were sampled. Open All checks for the records reviewed.', 'cro-buddy' ) :
			sprintf( /* translators: %d: unpaid order records. */ __( 'Unpaid orders to review: %d', 'cro-buddy' ), count( $unpaid['records'] ) ),
	);
	if ( is_array( $catalog ) ) {
		$lines[] = sprintf( /* translators: %d: product count in the latest checked catalog. */ __( 'Simple products without a price in the latest checked catalog: %d', 'cro-buddy' ), count( $catalog['findings']['price'] ?? array() ) );
	}
	$lines[] = '';
	$lines[] = crobuddy_section_url( 'improve' );
	$lines[] = crobuddy_section_url( 'results' );
	return implode( "\n", $lines );
}

function crobuddy_send_digest(): void {
	if ( 'yes' !== get_option( 'crobuddy_digest_enabled' ) ) {
		return;
	}
	$recipient = sanitize_email( get_option( 'admin_email', '' ) );
	if ( $recipient ) {
		wp_mail( $recipient, __( 'Your CRO Buddy store summary', 'cro-buddy' ), crobuddy_digest_body() );
	}
}
add_action( 'crobuddy_daily_digest', 'crobuddy_send_digest' );
