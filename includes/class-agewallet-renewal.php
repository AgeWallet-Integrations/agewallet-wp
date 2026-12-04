<?php
// Prevent direct script access.
defined( 'ABSPATH' ) || exit;

/**
 * Background renewal of a visitor's age verification with AgeWallet's refresh token.
 *
 * - Storage: refresh tokens live in the table {prefix}agewallet_renewals, one row per handle
 *   (handle_hash = sha256 of the handle, refresh_token, metadata, created_at, expires_at in UTC).
 *   The browser holds only the handle, in the HttpOnly session cookie agewallet_renewal, beside a
 *   readable session cookie agewallet_renewable = 1 that tells the gate script a renewal can be
 *   tried. A daily WP-Cron event (agewallet_renewal_cleanup) deletes rows past their 30 days.
 * - Renewal: POST TOKEN_ENDPOINT with grant_type=refresh_token, refresh_token, visitor_ip,
 *   client_id and client_secret. A renewed answer carries an id_token whose claims age_verified
 *   and expires_at become the new verification cookie; the rotated refresh_token replaces the row
 *   under a new handle. A refused answer drops the row and both cookies.
 * - Callers: AgeWallet_Helpers::visitor_is_verified() (inline, on requests that can still send
 *   headers), the REST route POST agewallet/v1/renew (gate.js and the listing reveal script on
 *   cached pages), AgeWallet_OIDC_Handler (stores the token after a verification) and
 *   agewallet_renew() (a site's own code).
 *
 * @package AgeWalletOIDCClient
 * @since   1.7.0
 */
class AgeWallet_Renewal {

	/** Table name without the site prefix. */
	const TABLE = 'agewallet_renewals';

	/** Schema version stored in OPT_DB_VERSION; a different stored value recreates the table with dbDelta(). */
	const DB_VERSION = '1';

	/** Option: the installed schema version. */
	const OPT_DB_VERSION = 'agewallet_renewal_db_version';

	/** HttpOnly session cookie holding the visitor's renewal handle. */
	const COOKIE = 'agewallet_renewal';

	/** Readable session cookie ('1') telling the browser scripts that a renewal can be tried. */
	const MARKER_COOKIE = 'agewallet_renewable';

	/** WP-Cron hook of the daily clean-up. */
	const CLEANUP_HOOK = 'agewallet_renewal_cleanup';

	/** REST namespace and route of the browser renewal call. */
	const REST_NAMESPACE = 'agewallet/v1';
	const REST_ROUTE     = '/renew';

	/** Lifetime of a refresh token on AgeWallet's side, in seconds. */
	const TOKEN_LIFETIME = 2592000;

	/**
	 * The single instance of the class.
	 *
	 * @var AgeWallet_Renewal|null
	 */
	private static $instance = null;

	/**
	 * Result of renew_for_visitor() for this request, or null before the first try.
	 *
	 * @var bool|null
	 */
	private $visitor_result = null;

	/**
	 * @return AgeWallet_Renewal
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Installs the table when its schema version changed, and registers the REST route and the
	 * daily clean-up.
	 */
	private function __construct() {
		$this->maybe_install();
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'init', array( $this, 'schedule_cleanup' ) );
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup' ) );
	}

	// --- Settings ---

	/**
	 * True when renewal runs: the Background renewal setting (on by default), passed through the
	 * agewallet_renewal_enabled filter.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$enabled = (bool) get_option( AgeWalletOIDCClientPro::OPT_RENEWAL_ENABLED, 1 );
		return (bool) apply_filters( 'agewallet_renewal_enabled', $enabled );
	}

	/**
	 * The REST address the browser scripts POST to.
	 *
	 * @return string
	 */
	public static function rest_url() {
		return rest_url( self::REST_NAMESPACE . self::REST_ROUTE );
	}

	// --- Storage ---

	/**
	 * The table's full name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or updates the table when OPT_DB_VERSION differs from DB_VERSION.
	 *
	 * @return void
	 */
	public function maybe_install() {
		if ( self::DB_VERSION === get_option( self::OPT_DB_VERSION ) ) {
			return;
		}
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			handle_hash char(64) NOT NULL,
			refresh_token text NOT NULL,
			metadata text NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (handle_hash),
			KEY expires_at (expires_at)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::OPT_DB_VERSION, self::DB_VERSION );
	}

	/**
	 * Stores a refresh token under a new random handle.
	 *
	 * @param string      $refresh_token The refresh token.
	 * @param string|null $metadata      The verification's metadata, written into renewed cookies.
	 * @return string|null The handle, or null when the row could not be written.
	 */
	public function store( $refresh_token, $metadata = null ) {
		global $wpdb;
		$handle = AgeWallet_Helpers::instance()->generate_random_hex( 32 );
		$now    = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table; nothing to cache.
		$written = $wpdb->insert(
			self::table_name(),
			array(
				'handle_hash'   => hash( 'sha256', $handle ),
				'refresh_token' => (string) $refresh_token,
				'metadata'      => ( is_string( $metadata ) && '' !== $metadata ) ? $metadata : null,
				'created_at'    => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'    => gmdate( 'Y-m-d H:i:s', $now + self::TOKEN_LIFETIME ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);
		return $written ? $handle : null;
	}

	/**
	 * The stored row for a handle, or null when there is none or it has expired.
	 *
	 * @param string $handle The handle from the renewal cookie.
	 * @return array{refresh_token: string, metadata: string|null}|null
	 */
	public function find( $handle ) {
		if ( ! is_string( $handle ) || ! preg_match( '/^[a-f0-9]{64}$/', $handle ) ) {
			return null;
		}
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table name; values are prepared.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT refresh_token, metadata, expires_at FROM {$table} WHERE handle_hash = %s", hash( 'sha256', $handle ) ), ARRAY_A );
		if ( ! is_array( $row ) || strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			return null;
		}
		return array(
			'refresh_token' => (string) $row['refresh_token'],
			'metadata'      => ( isset( $row['metadata'] ) && '' !== $row['metadata'] ) ? (string) $row['metadata'] : null,
		);
	}

	/**
	 * Deletes the row for a handle.
	 *
	 * @param string $handle The handle.
	 * @return bool True when this call deleted a row (false when another request already had).
	 */
	public function delete( $handle ) {
		if ( ! is_string( $handle ) || '' === $handle ) {
			return false;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		return (bool) $wpdb->delete( self::table_name(), array( 'handle_hash' => hash( 'sha256', $handle ) ), array( '%s' ) );
	}

	/**
	 * Schedules the daily clean-up when it isn't scheduled. Hooked to init.
	 *
	 * @return void
	 */
	public function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Deletes rows past their expiry. Runs daily on CLEANUP_HOOK.
	 *
	 * @return void
	 */
	public function cleanup() {
		global $wpdb;
		$table = self::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table name; the value is prepared.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %s", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	// --- The renewal call ---

	/**
	 * The visitor's IP address: the connection's address (REMOTE_ADDR), passed through the
	 * agewallet_visitor_ip filter.
	 *
	 * @return string The address, or '' when there is none.
	 */
	public static function visitor_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'agewallet_visitor_ip', $ip );
	}

	/**
	 * True for an address a visitor can have on the internet (not private, loopback or reserved).
	 *
	 * @param string $ip The address.
	 * @return bool
	 */
	public static function is_public_ip( $ip ) {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Renews with a refresh token. A private or reserved address is not sent (AgeWallet refuses
	 * it). Fires agewallet_renewal_success or agewallet_renewal_failed, and on success
	 * agewallet_refresh_token_issued with the rotated token; logs a failure.
	 *
	 * @param string $refresh_token The refresh token.
	 * @return array{age_verified: bool, expires_at: int, refresh_token: string}|WP_Error
	 */
	public function renew_with_token( $refresh_token ) {
		$client_id     = (string) get_option( AgeWalletOIDCClientPro::OPT_CLIENT_ID, '' );
		$client_secret = (string) get_option( AgeWalletOIDCClientPro::OPT_CLIENT_SECRET, '' );
		if ( '' === $client_id || '' === $client_secret || '' === (string) $refresh_token ) {
			return $this->fail( 'not_configured', __( 'Renewal skipped: the client ID or secret is not set.', 'agewallet-oidc-client' ) );
		}

		$ip = self::visitor_ip();
		if ( ! self::is_public_ip( $ip ) ) {
			return $this->fail( 'invalid_ip', __( 'Renewal skipped: invalid IP', 'agewallet-oidc-client' ) );
		}

		$args = array(
			'method'      => 'POST',
			'timeout'     => 10,
			'redirection' => 0,
			'httpversion' => '1.1',
			'headers'     => array(
				'Content-Type'  => 'application/x-www-form-urlencoded;charset=UTF-8',
				'Accept'        => 'application/json',
				'Cache-Control' => 'no-cache',
			),
			'body'        => http_build_query(
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => (string) $refresh_token,
					'visitor_ip'    => $ip,
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
				),
				'',
				'&'
			),
			'cookies'     => array(),
			'sslverify'   => true,
		);
		$args = apply_filters( 'agewallet_renewal_request_args', $args );

		$response = wp_remote_post( AgeWalletOIDCClientPro::TOKEN_ENDPOINT, $args );
		if ( is_wp_error( $response ) ) {
			return $this->fail( 'http_error', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $body ) || isset( $body['error'] ) ) {
			$error       = ( is_array( $body ) && isset( $body['error'] ) ) ? (string) $body['error'] : 'http_' . $code;
			$description = ( is_array( $body ) && isset( $body['error_description'] ) ) ? (string) $body['error_description'] : $error;
			return $this->fail( $error, $description );
		}

		if ( empty( $body['id_token'] ) || empty( $body['refresh_token'] ) ) {
			return $this->fail( 'invalid_response', __( 'Renewal failed: incomplete answer from AgeWallet.', 'agewallet-oidc-client' ) );
		}

		$claims = self::read_id_token( (string) $body['id_token'], self::issuer(), $client_id, time() );
		if ( is_wp_error( $claims ) ) {
			return $this->fail( $claims->get_error_code(), $claims->get_error_message() );
		}

		$result = array(
			'age_verified' => true,
			'expires_at'   => (int) $claims['expires_at'],
		);
		do_action( 'agewallet_renewal_success', $result );
		do_action( 'agewallet_refresh_token_issued', (string) $body['refresh_token'], $result, 'renewal' );

		$result['refresh_token'] = (string) $body['refresh_token'];
		return $result;
	}

	/**
	 * AgeWallet's issuer: the scheme and host of TOKEN_ENDPOINT (https://app.agewallet.io).
	 *
	 * @return string
	 */
	public static function issuer() {
		$parts = wp_parse_url( AgeWalletOIDCClientPro::TOKEN_ENDPOINT );
		return ( isset( $parts['scheme'], $parts['host'] ) ) ? $parts['scheme'] . '://' . $parts['host'] : '';
	}

	/**
	 * The claims of an id_token received straight from the token endpoint over HTTPS. The signature
	 * is not checked; iss, aud, exp, age_verified === true and a future expires_at are.
	 *
	 * read_id_token( $jwt, 'https://app.agewallet.io', 'client-id', time() ) →
	 *   array( 'iss' => …, 'aud' => …, 'exp' => …, 'age_verified' => true, 'expires_at' => 1765035995, … )
	 *
	 * @param string $jwt       The id_token.
	 * @param string $issuer    The expected iss.
	 * @param string $client_id The expected aud (a string or one entry of an array).
	 * @param int    $now       The current Unix time.
	 * @return array|WP_Error
	 */
	public static function read_id_token( $jwt, $issuer, $client_id, $now ) {
		$parts = explode( '.', (string) $jwt );
		if ( 3 !== count( $parts ) ) {
			return new WP_Error( 'invalid_id_token', __( 'Renewal failed: unreadable id_token.', 'agewallet-oidc-client' ) );
		}
		$json   = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
		$claims = ( false === $json ) ? null : json_decode( $json, true );
		if ( ! is_array( $claims ) ) {
			return new WP_Error( 'invalid_id_token', __( 'Renewal failed: unreadable id_token.', 'agewallet-oidc-client' ) );
		}

		$aud = isset( $claims['aud'] ) ? (array) $claims['aud'] : array();
		if ( ! isset( $claims['iss'] ) || rtrim( (string) $claims['iss'], '/' ) !== rtrim( (string) $issuer, '/' )
			|| ! in_array( (string) $client_id, array_map( 'strval', $aud ), true )
			|| ! isset( $claims['exp'] ) || (int) $claims['exp'] <= (int) $now ) {
			return new WP_Error( 'invalid_id_token', __( 'Renewal failed: id_token not valid for this site.', 'agewallet-oidc-client' ) );
		}

		if ( ! isset( $claims['age_verified'] ) || true !== $claims['age_verified']
			|| ! isset( $claims['expires_at'] ) || (int) $claims['expires_at'] <= (int) $now ) {
			return new WP_Error( 'not_verified', __( 'Renewal refused: not verified', 'agewallet-oidc-client' ) );
		}

		return $claims;
	}

	/**
	 * Logs a failure (debug log), fires agewallet_renewal_failed and returns it.
	 *
	 * @param string $code        Error code (AgeWallet's `error`, or the plugin's own).
	 * @param string $description Error description.
	 * @return WP_Error
	 */
	private function fail( $code, $description ) {
		AgeWallet_Helpers::instance()->log( '[Renewal] Renewal failed.', array( 'error' => $code, 'description' => $description ) );
		do_action( 'agewallet_renewal_failed', (string) $code, (string) $description );
		return new WP_Error( (string) $code, (string) $description );
	}

	// --- The visitor's renewal ---

	/**
	 * Renews the current visitor from their renewal cookie, once per request. Renewed: a new
	 * verification cookie (exp = the new expires_at, the stored metadata), the rotated token stored
	 * under a new handle, new renewal cookies; the request's own $_COOKIE carries the new values.
	 * Refused or failed: the row and both renewal cookies are dropped. Needs headers not yet sent.
	 * The row is deleted before AgeWallet is called, so of two requests carrying the same handle
	 * only the one that deleted it renews; the other changes nothing.
	 *
	 * @return bool True when the visitor is now verified.
	 */
	public function renew_for_visitor() {
		if ( null !== $this->visitor_result ) {
			return $this->visitor_result;
		}
		$this->visitor_result = false;

		$handle = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		if ( '' === $handle || headers_sent() || ! self::is_enabled() ) {
			return false;
		}

		$row = $this->find( $handle );
		if ( null === $row ) {
			$this->delete( $handle );
			$this->clear_cookies();
			return false;
		}

		if ( ! $this->delete( $handle ) ) {
			return false;
		}

		$result = $this->renew_with_token( $row['refresh_token'] );
		if ( is_wp_error( $result ) ) {
			$this->clear_cookies();
			return false;
		}

		$new_handle = $this->store( $result['refresh_token'], $row['metadata'] );
		if ( null !== $new_handle ) {
			$this->set_cookies( $new_handle );
		} else {
			$this->clear_cookies();
		}

		$helpers = AgeWallet_Helpers::instance();
		$helpers->set_verified_cookie( $helpers->generate_signed_cookie( '', $row['metadata'], $result['expires_at'] ) );

		$this->visitor_result = true;
		return true;
	}

	/**
	 * Sets the renewal cookies (session cookies, site path, SameSite=Lax, Secure on HTTPS).
	 *
	 * @param string $handle The handle.
	 * @return void
	 */
	public function set_cookies( $handle ) {
		if ( headers_sent() ) {
			return;
		}
		$path   = AgeWallet_Helpers::instance()->get_site_path();
		$secure = is_ssl();
		setcookie(
			self::COOKIE,
			$handle,
			array(
				'expires'  => 0,
				'path'     => $path,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		setcookie(
			self::MARKER_COOKIE,
			'1',
			array(
				'expires'  => 0,
				'path'     => $path,
				'secure'   => $secure,
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ]        = $handle;
		$_COOKIE[ self::MARKER_COOKIE ] = '1';
	}

	/**
	 * Expires both renewal cookies.
	 *
	 * @return void
	 */
	public function clear_cookies() {
		unset( $_COOKIE[ self::COOKIE ], $_COOKIE[ self::MARKER_COOKIE ] );
		if ( headers_sent() ) {
			return;
		}
		$path   = AgeWallet_Helpers::instance()->get_site_path();
		$secure = is_ssl();
		foreach ( array( self::COOKIE => true, self::MARKER_COOKIE => false ) as $name => $httponly ) {
			setcookie(
				$name,
				'',
				array(
					'expires'  => 1,
					'path'     => $path,
					'secure'   => $secure,
					'httponly' => $httponly,
					'samesite' => 'Lax',
				)
			);
		}
	}

	// --- REST route ---

	/**
	 * Registers POST agewallet/v1/renew.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_renew' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * POST agewallet/v1/renew: renews the visitor from their renewal cookie.
	 * Answers { "verified": true } (cookies set on this response) or { "verified": false }.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_renew() {
		$verified = AgeWallet_Helpers::instance()->has_valid_verified_cookie() || $this->renew_for_visitor();
		$response = new WP_REST_Response( array( 'verified' => (bool) $verified ), 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	// --- Singleton Pattern Boilerplate ---
	/** Cloning forbidden. */
	public function __clone() { _doing_it_wrong( __FUNCTION__, esc_html__( 'Cloning forbidden.', 'agewallet-oidc-client' ), '1.7.0' ); }
	/** Unserializing forbidden. */
	public function __wakeup() { _doing_it_wrong( __FUNCTION__, esc_html__( 'Unserializing forbidden.', 'agewallet-oidc-client' ), '1.7.0' ); }
}

if ( ! function_exists( 'agewallet_renew' ) ) {
	/**
	 * Renews from a refresh token a site's own code has kept (for example on a user account):
	 * the plugin's client ID and secret, the visitor's address (agewallet_visitor_ip), and on
	 * success a verification cookie for this visitor (when headers are not yet sent) and
	 * agewallet_refresh_token_issued with the rotated token. The plugin keeps no copy of it.
	 *
	 * agewallet_renew( $saved ) →
	 *   array( 'age_verified' => true, 'expires_at' => 1765035995, 'refresh_token' => 'Yw3m…' )
	 *   or WP_Error (code: AgeWallet's error, for example invalid_grant)
	 *
	 * @param string $refresh_token A saved refresh token.
	 * @return array{age_verified: bool, expires_at: int, refresh_token: string}|WP_Error
	 */
	function agewallet_renew( $refresh_token ) {
		$result = AgeWallet_Renewal::instance()->renew_with_token( $refresh_token );
		if ( ! is_wp_error( $result ) ) {
			$helpers = AgeWallet_Helpers::instance();
			$helpers->set_verified_cookie( $helpers->generate_signed_cookie( '', null, $result['expires_at'] ) );
		}
		return $result;
	}
}
