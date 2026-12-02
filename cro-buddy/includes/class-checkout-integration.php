<?php
/**
 * Load checkout extension components before WooCommerce hydrates its inner blocks.
 *
 * @package CROBuddy
 */

defined( 'ABSPATH' ) || exit;

/** Checkout integrations are dependencies of WooCommerce's frontend entrypoint. */
class CROBUDDY_Checkout_Integration implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {
	/** Return the unique integration identifier. */
	public function get_name() {
		return 'crobuddy-checkout';
	}

	/** Register assets before WooCommerce builds the checkout dependency graph. */
	public function initialize() {
		crobuddy_register_checkout_assets();
	}

	/** Return components only when an optional checkout feature is enabled. */
	public function get_script_handles() {
		$settings = crobuddy_checkout_settings();
		return $settings['upsells_enabled'] || $settings['content_enabled'] ? array( 'crobuddy-checkout-extras' ) : array();
	}

	/** These automatically placed blocks have no editor component. */
	public function get_editor_script_handles() {
		return array();
	}

	/** Shopper data comes from the authenticated Store API cart extension. */
	public function get_script_data() {
		return array();
	}
}
