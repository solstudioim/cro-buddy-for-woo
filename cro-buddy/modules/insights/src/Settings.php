<?php
/**
 * Validated, non-secret plugin configuration.
 *
 * @package ConvertSellInsights
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/** Configuration and environment constraints. */
final class Settings {
	/**
	 * Return complete settings, including safe defaults for missing options.
	 *
	 * @since 0.1.0
	 * @return array<string,mixed> Settings.
	 */
	public static function get(): array {
		$value = get_option( 'csi_settings', array() );
		return array_merge( self::defaults(), is_array( $value ) ? array_intersect_key( $value, self::defaults() ) : array() );
	}

	/**
	 * Default collection is disabled until the owner opts in.
	 *
	 * @since 0.1.0
	 * @return array<string,mixed> Defaults.
	 */
	public static function defaults(): array {
		return array(
			'local_tracking' => false,
			'consent_mode'   => 'required',
			'measurement_id' => '',
			'send_ga4'       => false,
			'retention_days' => 30,
			'exclude_admins' => true,
			'property_id'    => '',
			'ga4_hostname'   => '',
		);
	}

	/**
	 * Determine whether explicit test-only collection may be selected.
	 *
	 * @since 0.1.0
	 * @return bool Whether this is a non-production environment.
	 */
	public static function is_test_environment(): bool {
		return function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true );
	}

	/**
	 * Validate settings and preserve valid previous IDs when invalid input arrives.
	 *
	 * @since 0.1.0
	 * @param array<string,mixed>|mixed $input Submitted values.
	 * @return array<string,mixed> Safe settings.
	 */
	public static function sanitize( $input ): array {
		$previous = self::get();
		$input    = is_array( $input ) ? $input : array();
		$result   = array_merge( $previous, array_intersect_key( $input, self::defaults() ) );
		foreach ( array( 'local_tracking', 'send_ga4', 'exclude_admins' ) as $key ) {
			$result[ $key ] = in_array( $input[ $key ] ?? false, array( true, 1, '1', 'yes', 'on' ), true );
		}
		$mode = is_scalar( $input['consent_mode'] ?? null ) ? (string) $input['consent_mode'] : 'required';
		$result['consent_mode'] = 'test' === $mode && self::is_test_environment() ? 'test' : 'required';
		if ( 'test' === $mode && ! self::is_test_environment() ) {
			self::error( 'production_test_mode', __( 'Test mode is available only on a local, development, or staging site. Statistics consent remains required here.', 'cro-buddy' ) );
		}
		$measurement = is_scalar( $input['measurement_id'] ?? null ) ? strtoupper( trim( (string) $input['measurement_id'] ) ) : '';
		if ( '' === $measurement || preg_match( '/\AG-[A-Z0-9]{4,20}\z/D', $measurement ) ) {
			$result['measurement_id'] = $measurement;
		} else {
			$result['measurement_id'] = $previous['measurement_id'];
			self::error( 'invalid_measurement_id', __( 'Enter a GA4 Measurement ID beginning with G-. The previous ID was retained.', 'cro-buddy' ) );
		}
		$property = is_scalar( $input['property_id'] ?? null ) ? trim( (string) $input['property_id'] ) : '';
		if ( '' === $property || preg_match( '/\A[1-9][0-9]{0,19}\z/D', $property ) ) {
			$result['property_id'] = $property;
		} else {
			$result['property_id'] = $previous['property_id'];
			self::error( 'invalid_property_id', __( 'Enter the numeric GA4 Property ID. The previous property was retained.', 'cro-buddy' ) );
		}
		$hostname = is_scalar( $input['ga4_hostname'] ?? null ) ? strtolower( trim( (string) $input['ga4_hostname'] ) ) : '';
		if ( '' === $hostname || ( strlen( $hostname ) <= 253 && false !== filter_var( $hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) ) {
			$result['ga4_hostname'] = $hostname;
		} else {
			$result['ga4_hostname'] = $previous['ga4_hostname'];
			self::error( 'invalid_hostname', __( 'Enter a hostname such as shop.example.com, without https://, a port or a path. The previous filter was retained.', 'cro-buddy' ) );
		}
		$days = filter_var( $input['retention_days'] ?? 30, FILTER_VALIDATE_INT );
		$result['retention_days'] = false === $days ? 30 : max( 7, min( 90, $days ) );
		if ( '' === $result['measurement_id'] ) {
			$result['send_ga4'] = false;
		}
		// Test events stay local. They must never contaminate the owner's GA4 reports.
		if ( 'test' === $result['consent_mode'] ) {
			$result['send_ga4'] = false;
		}
		return $result;
	}

	/**
	 * Persist validated non-secret settings without autoloading them.
	 *
	 * @since 0.1.0
	 * @param array<string,mixed> $input Submitted values.
	 * @return array<string,mixed> Saved settings.
	 */
	public static function save( array $input ): array {
		$result = self::sanitize( $input );
		update_option( 'csi_settings', $result, false );
		return $result;
	}

	/**
	 * Add an owner-readable validation error without exposing submitted values.
	 *
	 * @since 0.1.0
	 * @param string $code Error identifier.
	 * @param string $message Error explanation.
	 * @return void
	 */
	private static function error( string $code, string $message ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'csi_settings', $code, $message );
		}
	}
}
