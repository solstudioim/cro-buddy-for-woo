<?php
/**
 * Site-owned Google OAuth connection.
 *
 * @package CROBuddy\Insights
 */

namespace CROBuddy\Insights;

defined( 'ABSPATH' ) || exit;

/**
 * Stores credentials locally and requests read-only Google Analytics access.
 *
 * @since 0.1.0
 */
final class Google {

	private const CLIENT_OPTION = 'csi_google_client';
	private const TOKEN_OPTION = 'csi_google_tokens';
	private const REVISION_OPTION = 'csi_google_revision';
	private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';
	private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

	/** Register authenticated admin actions. @since 0.1.0 @return void */
	public static function register(): void {
		add_action( 'admin_post_csi_google_connect', array( self::class, 'handle_connect' ) );
		add_action( 'admin_post_csi_google_callback', array( self::class, 'handle_callback' ) );
	}

	/**
	 * Return connection metadata without tokens or client secrets.
	 *
	 * @since 0.1.0
	 * @return array Safe connection state.
	 */
	public static function status(): array {
		$client = self::read_secret( self::CLIENT_OPTION );
		$tokens = self::read_secret( self::TOKEN_OPTION );
		return array(
			'configured'   => ! is_wp_error( $client ) && ! empty( $client['client_id'] ) && ! empty( $client['client_secret'] ),
			'connected'    => ! is_wp_error( $tokens ) && ( ! empty( $tokens['refresh_token'] ) || ( ! empty( $tokens['access_token'] ) && (int) ( $tokens['expires_at'] ?? 0 ) > time() ) ),
			'client_id'    => is_wp_error( $client ) ? '' : (string) ( $client['client_id'] ?? '' ),
			'expires_at'   => is_wp_error( $tokens ) ? 0 : (int) ( $tokens['expires_at'] ?? 0 ),
			'redirect_uri' => self::redirect_uri(),
			'scope'        => self::SCOPE,
			'revision'     => (string) get_option( self::REVISION_OPTION, '0' ),
			'storage_error'=> is_wp_error( $client ) || is_wp_error( $tokens ),
		);
	}

	/**
	 * Save a site owner's OAuth client; an empty secret preserves an unchanged client.
	 *
	 * @since 0.1.0
	 * @param string $client_id Google web OAuth client ID.
	 * @param string $client_secret Secret, supplied only through the authenticated form.
	 * @return bool|\WP_Error Save result.
	 */
	public static function save_client( string $client_id, string $client_secret ): bool|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( 'forbidden', __( 'You cannot manage the Google connection.', 'cro-buddy' ) );
		}
		$client_id = trim( $client_id );
		if ( ! preg_match( '/^[A-Za-z0-9._-]{10,250}\.apps\.googleusercontent\.com$/D', $client_id ) ) {
			return self::error( 'client_id', __( 'Enter a Google web application OAuth client ID.', 'cro-buddy' ) );
		}
		$previous = self::read_secret( self::CLIENT_OPTION );
		$same = ! is_wp_error( $previous ) && hash_equals( (string) ( $previous['client_id'] ?? '' ), $client_id );
		if ( '' === $client_secret && $same ) {
			$client_secret = (string) ( $previous['client_secret'] ?? '' );
		}
		if ( ! preg_match( '/^[\x21-\x7E]{8,512}$/D', $client_secret ) ) {
			return self::error( 'client_secret', __( 'Enter the client secret from the same Google OAuth application.', 'cro-buddy' ) );
		}
		$saved = self::write_secret( self::CLIENT_OPTION, array( 'client_id' => $client_id, 'client_secret' => $client_secret ) );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( ! $same || ( ! is_wp_error( $previous ) && ! hash_equals( (string) ( $previous['client_secret'] ?? '' ), $client_secret ) ) ) {
			delete_option( self::TOKEN_OPTION );
			self::bump_revision();
		}
		return true;
	}

	/**
	 * Get an authenticated initiation URL, without minting OAuth state on page views.
	 *
	 * @since 0.1.0
	 * @return string|\WP_Error Admin action URL or a setup error.
	 */
	public static function connect_url(): string|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( 'forbidden', __( 'You cannot manage the Google connection.', 'cro-buddy' ) );
		}
		if ( empty( self::status()['client_id'] ) ) {
			return self::error( 'not_configured', __( 'Save your Google OAuth client before connecting.', 'cro-buddy' ) );
		}
		return wp_nonce_url( admin_url( 'admin-post.php?action=csi_google_connect' ), 'csi_google_connect' );
	}

	/** Return the exact URI to register in Google Cloud. @since 0.1.0 @return string Callback URI. */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=csi_google_callback' );
	}

	/**
	 * Initiate OAuth only after capability and CSRF validation.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function handle_connect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot manage the Google connection.', 'cro-buddy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'csi_google_connect' );
		$url = self::authorization_url();
		if ( is_wp_error( $url ) ) {
			self::finish( $url->get_error_code() );
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		// The URL is constructed from a fixed Google authorization endpoint.
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Build Google's URL and save a one-use, user-bound, ten-minute PKCE verifier.
	 *
	 * @since 0.1.0
	 * @return string|\WP_Error Authorization URL.
	 */
	public static function authorization_url(): string|\WP_Error {
		$callback = wp_parse_url( self::redirect_uri() );
		if ( 'https' !== ( $callback['scheme'] ?? '' ) && ! in_array( $callback['host'] ?? '', array( 'localhost', '127.0.0.1', '[::1]' ), true ) ) {
			return self::error( 'redirect_scheme', __( 'Google Web OAuth requires an HTTPS callback or a localhost exception. Configure a supported callback before authorization.', 'cro-buddy' ) );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || get_current_user_id() < 1 ) {
			return self::error( 'forbidden', __( 'You cannot manage the Google connection.', 'cro-buddy' ) );
		}
		$client = self::read_secret( self::CLIENT_OPTION );
		if ( is_wp_error( $client ) || empty( $client['client_id'] ) || empty( $client['client_secret'] ) ) {
			return self::error( 'not_configured', __( 'Save your Google OAuth client before connecting.', 'cro-buddy' ) );
		}
		try {
			$state = self::base64url( random_bytes( 32 ) );
			$verifier = self::base64url( random_bytes( 48 ) );
		} catch ( \Throwable $exception ) {
			return self::error( 'random', __( 'Secure connection initialization failed. Try again.', 'cro-buddy' ) );
		}
		$key = self::state_key( $state );
		$old = (string) get_user_meta( get_current_user_id(), '_csi_google_state_key', true );
		if ( str_starts_with( $old, 'csi_google_state_' ) ) {
			delete_option( $old );
		}
		$record = array( 'user_id' => get_current_user_id(), 'expires_at' => time() + 600, 'verifier' => $verifier, 'client_hash' => hash( 'sha256', $client['client_id'] ) );
		if ( ! add_option( $key, $record, '', false ) ) {
			return self::error( 'state_storage', __( 'Could not save secure connection state. Try again.', 'cro-buddy' ) );
		}
		update_user_meta( get_current_user_id(), '_csi_google_state_key', $key );
		return add_query_arg(
			array(
				'client_id' => $client['client_id'], 'redirect_uri' => self::redirect_uri(),
				'response_type' => 'code', 'scope' => self::SCOPE, 'state' => $state,
				'access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true',
				'code_challenge' => self::base64url( hash( 'sha256', $verifier, true ) ), 'code_challenge_method' => 'S256',
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
	}

	/**
	 * Consume state atomically before exchanging a code, preventing replays.
	 *
	 * @since 0.1.0
	 * @param string $state OAuth state from Google.
	 * @return array|\WP_Error Consumed state.
	 */
	public static function consume_state( string $state ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $state ) ) {
			return self::error( 'oauth_state', __( 'The connection request is invalid or expired. Connect again.', 'cro-buddy' ) );
		}
		$key = self::state_key( $state );
		$record = get_option( $key, array() );
		$client = self::read_secret( self::CLIENT_OPTION );
		if ( ! is_array( $record ) || (int) ( $record['user_id'] ?? 0 ) !== get_current_user_id() || is_wp_error( $client ) || ! hash_equals( (string) ( $record['client_hash'] ?? '' ), hash( 'sha256', (string) ( $client['client_id'] ?? '' ) ) ) ) {
			return self::error( 'oauth_state', __( 'The connection request is invalid or expired. Connect again.', 'cro-buddy' ) );
		}
		if ( ! delete_option( $key ) || (int) ( $record['expires_at'] ?? 0 ) < time() ) {
			return self::error( 'oauth_state', __( 'The connection request is invalid or expired. Connect again.', 'cro-buddy' ) );
		}
		delete_user_meta( get_current_user_id(), '_csi_google_state_key' );
		return $record;
	}

	/** Handle Google's callback without displaying the code or token. @since 0.1.0 @return void */
	public static function handle_callback(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? wp_unslash( $_GET['state'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth uses one-use state.
		$record = self::consume_state( $state );
		if ( is_wp_error( $record ) ) {
			self::finish( $record->get_error_code() );
			return;
		}
		if ( isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::finish( 'csi_google_denied' );
			return;
		}
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wp_unslash( $_GET['code'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = self::exchange_code( $code, $record );
		self::finish( is_wp_error( $result ) ? $result->get_error_code() : 'connected' );
	}

	/**
	 * Exchange a code against the client used for the consumed state.
	 *
	 * @since 0.1.0
	 * @param string $code Google authorization code.
	 * @param array $record Previously consumed state.
	 * @return bool|\WP_Error Token save result.
	 */
	private static function exchange_code( string $code, array $record ): bool|\WP_Error {
		if ( strlen( $code ) > 4096 || ! preg_match( '/^[\x21-\x7E]+$/D', $code ) ) {
			return self::error( 'oauth_code', __( 'Google did not return a valid authorization code. Connect again.', 'cro-buddy' ) );
		}
		$client = self::read_secret( self::CLIENT_OPTION );
		if ( is_wp_error( $client ) || empty( $client['client_secret'] ) ) {
			return self::error( 'not_configured', __( 'Save your Google OAuth client before connecting.', 'cro-buddy' ) );
		}
		$response = self::token_request( array( 'code' => $code, 'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'], 'redirect_uri' => self::redirect_uri(), 'grant_type' => 'authorization_code', 'code_verifier' => $record['verifier'] ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( empty( $response['refresh_token'] ) ) {
			return self::error( 'offline_access', __( 'Google did not grant offline access. Reconnect and approve access for this application.', 'cro-buddy' ) );
		}
		$saved = self::store_tokens( $response );
		if ( ! is_wp_error( $saved ) ) {
			self::bump_revision();
		}
		return $saved;
	}

	/**
	 * Retrieve or refresh an access token; never return it to the browser.
	 *
	 * @since 0.1.0
	 * @return string|\WP_Error Access token for server-side requests.
	 */
	public static function access_token(): string|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return self::error( 'forbidden', __( 'You cannot read Google Analytics reports.', 'cro-buddy' ) );
		}
		$tokens = self::read_secret( self::TOKEN_OPTION );
		if ( is_wp_error( $tokens ) ) {
			return $tokens;
		}
		if ( ! empty( $tokens['access_token'] ) && (int) ( $tokens['expires_at'] ?? 0 ) > time() + 60 ) {
			return $tokens['access_token'];
		}
		$client = self::read_secret( self::CLIENT_OPTION );
		if ( empty( $tokens['refresh_token'] ) || is_wp_error( $client ) || empty( $client['client_secret'] ) ) {
			return self::error( 'not_connected', __( 'Connect Google to load your Analytics reports.', 'cro-buddy' ) );
		}
		$response = self::token_request( array( 'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'], 'refresh_token' => $tokens['refresh_token'], 'grant_type' => 'refresh_token' ) );
		if ( is_wp_error( $response ) ) {
			if ( 'csi_google_reconnect' === $response->get_error_code() ) {
				delete_option( self::TOKEN_OPTION );
				self::bump_revision();
			}
			return $response;
		}
		// Refresh responses commonly omit refresh_token; retain the existing grant.
		$response['refresh_token'] = ! empty( $response['refresh_token'] ) ? $response['refresh_token'] : $tokens['refresh_token'];
		$saved = self::store_tokens( $response );
		return is_wp_error( $saved ) ? $saved : $response['access_token'];
	}

	/**
	 * Disconnect locally, then best-effort revoke the grant with Google.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public static function disconnect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tokens = self::read_secret( self::TOKEN_OPTION );
		delete_option( self::TOKEN_OPTION );
		self::bump_revision();
		$key = (string) get_user_meta( get_current_user_id(), '_csi_google_state_key', true );
		if ( str_starts_with( $key, 'csi_google_state_' ) ) {
			delete_option( $key );
		}
		delete_user_meta( get_current_user_id(), '_csi_google_state_key' );
		if ( ! is_wp_error( $tokens ) ) {
			$token = $tokens['refresh_token'] ?? $tokens['access_token'] ?? '';
			if ( '' !== $token ) {
				wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'body' => array( 'token' => $token ), 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 8192, 'sslverify' => true ) );
			}
		}
	}

	/**
	 * List accessible GA4 properties with bounded pagination.
	 *
	 * @since 0.1.0
	 * @return array|\WP_Error Property IDs, names and account labels.
	 */
	public static function properties(): array|\WP_Error {
		$properties = array();
		$page_token = '';
		for ( $page = 0; $page < 10; $page++ ) {
			$url = add_query_arg( array_filter( array( 'pageSize' => 200, 'pageToken' => $page_token ) ), 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries' );
			$data = self::request( $url );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( $data['accountSummaries'] ?? array() as $account ) {
				foreach ( $account['propertySummaries'] ?? array() as $property ) {
					if ( preg_match( '~^properties/([1-9][0-9]{0,19})$~D', (string) ( $property['property'] ?? '' ), $match ) ) {
						$properties[ $match[1] ] = array( 'id' => $match[1], 'name' => sanitize_text_field( $property['displayName'] ?? $match[1] ), 'account' => sanitize_text_field( $account['displayName'] ?? '' ) );
					}
				}
			}
			$page_token = isset( $data['nextPageToken'] ) ? (string) $data['nextPageToken'] : '';
			if ( '' === $page_token ) {
				return array_values( $properties );
			}
		}
		return self::error( 'properties_limit', __( 'This account has too many properties to list at once. Enter the numeric Property ID directly.', 'cro-buddy' ) );
	}

	/**
	 * Make a fixed-host authenticated Analytics request without following redirects.
	 *
	 * @since 0.1.0
	 * @param string $url Official Analytics API URL.
	 * @param array $args HTTP request arguments.
	 * @return array|\WP_Error Parsed JSON or a credential-free error.
	 */
	public static function request( string $url, array $args = array() ): array|\WP_Error {
		if ( ! preg_match( '~^https://(?:analyticsdata|analyticsadmin)\.googleapis\.com/(?:v1alpha|v1beta)/[A-Za-z0-9/:?&=._%+-]+$~D', $url ) ) {
			return self::error( 'endpoint', __( 'The Google reporting endpoint is invalid.', 'cro-buddy' ) );
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$headers = array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' );
		if ( isset( $args['body'] ) ) {
			$headers['Content-Type'] = 'application/json';
		}
		$response = wp_remote_request( $url, array_merge( $args, array( 'headers' => $headers, 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 2097152, 'sslverify' => true ) ) );
		return self::decode_response( $response );
	}

	/**
	 * Encrypt JSON secrets using authenticated encryption and site-bound salt material.
	 *
	 * @since 0.1.0
	 * @param array $value Secret values.
	 * @return string|\WP_Error Encrypted envelope.
	 */
	public static function encrypt( array $value ): string|\WP_Error {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return self::error( 'encryption', __( 'Enable PHP OpenSSL before saving a Google connection.', 'cro-buddy' ) );
		}
		try {
			$nonce = random_bytes( 12 );
			$tag = '';
			$cipher = openssl_encrypt( wp_json_encode( $value ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $nonce, $tag, 'convertsell-insights-google-v1' );
			if ( false === $cipher ) {
				return self::error( 'encryption', __( 'The Google connection could not be stored securely.', 'cro-buddy' ) );
			}
			return 'v1.' . base64_encode( $nonce . $tag . $cipher );
		} catch ( \Throwable $exception ) {
			return self::error( 'encryption', __( 'The Google connection could not be stored securely.', 'cro-buddy' ) );
		}
	}

	/**
	 * Authenticate and decrypt a stored envelope.
	 *
	 * @since 0.1.0
	 * @param string $value Encrypted envelope.
	 * @return array|\WP_Error Decrypted values.
	 */
	public static function decrypt( string $value ): array|\WP_Error {
		$error = self::error( 'encryption', __( 'The saved Google connection cannot be decrypted. Save the client again and reconnect.', 'cro-buddy' ) );
		if ( ! str_starts_with( $value, 'v1.' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return $error;
		}
		$raw = base64_decode( substr( $value, 3 ), true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return $error;
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ), 'convertsell-insights-google-v1' );
		if ( false === $plain ) {
			return $error;
		}
		$data = json_decode( $plain, true );
		return is_array( $data ) ? $data : $error;
	}

	/** @since 0.1.0 @param array $body Token form body. @return array|\WP_Error Token response. */
	private static function token_request( array $body ): array|\WP_Error {
		return self::decode_response( wp_remote_post( self::TOKEN_URL, array( 'body' => $body, 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 65536, 'sslverify' => true ) ), true );
	}

	/** @since 0.1.0 @param array|\WP_Error $response HTTP response. @param bool $token Is token response. @return array|\WP_Error Parsed response. */
	private static function decode_response( array|\WP_Error $response, bool $token = false ): array|\WP_Error {
		if ( is_wp_error( $response ) ) {
			return self::error( 'network', __( 'Google could not be reached. Try again shortly.', 'cro-buddy' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status > 299 ) {
			if ( $token && is_array( $data ) && 'invalid_grant' === ( $data['error'] ?? '' ) ) {
				return self::error( 'reconnect', __( 'Google access has expired or was revoked. Connect Google again.', 'cro-buddy' ) );
			}
			$messages = array(
				400 => __( 'Google could not run this report. Check the selected property and report settings.', 'cro-buddy' ),
				401 => __( 'Google authorization was rejected. Connect Google again.', 'cro-buddy' ),
				403 => __( 'Google denied access. Check property permissions and enable the Analytics Data and Admin APIs in the OAuth project.', 'cro-buddy' ),
				404 => __( 'The selected Google property or reporting method is unavailable.', 'cro-buddy' ),
				429 => __( 'Google reporting quota has been reached. Wait before refreshing.', 'cro-buddy' ),
			);
			return self::error( 'http_' . $status, $messages[ $status ] ?? __( 'Google reporting is temporarily unavailable. Try again later.', 'cro-buddy' ) );
		}
		if ( ! is_array( $data ) ) {
			return self::error( 'response', __( 'Google returned an unreadable report. Try again.', 'cro-buddy' ) );
		}
		return $data;
	}

	/** @since 0.1.0 @param array $data Token response. @return bool|\WP_Error Save result. */
	private static function store_tokens( array $data ): bool|\WP_Error {
		$token = $data['access_token'] ?? '';
		$refresh = $data['refresh_token'] ?? '';
		if ( ! is_string( $token ) || ! preg_match( '/^[\x21-\x7E]{8,8192}$/D', $token ) || ! is_string( $refresh ) || strlen( $refresh ) > 8192 || ( isset( $data['token_type'] ) && 0 !== strcasecmp( (string) $data['token_type'], 'Bearer' ) ) || ! isset( $data['expires_in'] ) || ! is_numeric( $data['expires_in'] ) ) {
			return self::error( 'token', __( 'Google returned an invalid connection response. Reconnect Google.', 'cro-buddy' ) );
		}
		if ( isset( $data['scope'] ) && ! in_array( self::SCOPE, explode( ' ', (string) $data['scope'] ), true ) ) {
			return self::error( 'scope', __( 'Read access to Google Analytics was not granted. Connect again and approve Analytics access.', 'cro-buddy' ) );
		}
		$seconds = (int) $data['expires_in'];
		if ( $seconds < 60 || $seconds > 86400 ) {
			return self::error( 'token', __( 'Google returned an invalid connection lifetime. Reconnect Google.', 'cro-buddy' ) );
		}
		return self::write_secret( self::TOKEN_OPTION, array( 'access_token' => $token, 'refresh_token' => $refresh, 'expires_at' => time() + $seconds ) );
	}

	/** @since 0.1.0 @param string $option Option name. @return array|\WP_Error Secret record. */
	private static function read_secret( string $option ): array|\WP_Error {
		$value = get_option( $option, '' );
		return '' === $value ? array() : ( is_string( $value ) ? self::decrypt( $value ) : self::error( 'encryption', __( 'The saved Google connection is invalid. Reconnect Google.', 'cro-buddy' ) ) );
	}

	/** @since 0.1.0 @param string $option Option name. @param array $data Secret record. @return bool|\WP_Error Save result. */
	private static function write_secret( string $option, array $data ): bool|\WP_Error {
		$encrypted = self::encrypt( $data );
		if ( is_wp_error( $encrypted ) ) {
			return $encrypted;
		}
		update_option( $option, $encrypted, false );
		return hash_equals( $encrypted, (string) get_option( $option, '' ) ) ? true : self::error( 'storage', __( 'The Google connection could not be saved. Try again.', 'cro-buddy' ) );
	}

	/** @since 0.1.0 @return string Site-bound binary encryption key. */
	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . '|' . home_url( '/' ) . '|convertsell-insights-google-v1', true );
	}

	/** @since 0.1.0 @return void Invalidate cached reports across reconnects. */
	private static function bump_revision(): void {
		update_option( self::REVISION_OPTION, bin2hex( random_bytes( 12 ) ), false );
	}

	/** @since 0.1.0 @param string $value Binary bytes. @return string Base64url. */
	private static function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/** @since 0.1.0 @param string $state OAuth state. @return string State option key. */
	private static function state_key( string $state ): string {
		return 'csi_google_state_' . hash( 'sha256', $state );
	}

	/** @since 0.1.0 @param string $code Safe result key. @return void */
	private static function finish( string $code ): void {
		wp_safe_redirect( crobuddy_insights_url( array( 'tab' => 'settings', 'csi_google' => sanitize_key( $code ) ) ) );
		exit;
	}

	/** @since 0.1.0 @param string $code Error key. @param string $message Safe message. @return \WP_Error Error. */
	private static function error( string $code, string $message ): \WP_Error {
		return new \WP_Error( 'csi_google_' . $code, $message );
	}
}
