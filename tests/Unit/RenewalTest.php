<?php
/**
 * Background renewal (AgeWallet_Renewal) and the cookie lifetime it relies on: reading the renewed
 * id_token, the visitor's address, AgeWallet's issuer, and the verification cookie's exp following
 * the expires_at AgeWallet gives.
 */

namespace AgeWallet\Tests\Unit;

use AgeWallet\Tests\TestCase;
use Brain\Monkey\Filters;

class RenewalTest extends TestCase {

	const ISSUER = 'https://app.agewallet.io';
	const CLIENT = 'client-abc';

	/**
	 * An unsigned JWT with the given claims (the plugin does not check the signature).
	 *
	 * @param array $claims
	 * @return string
	 */
	private function jwt( array $claims ) {
		$encode = static function ( $value ) {
			return rtrim( strtr( base64_encode( json_encode( $value ) ), '+/', '-_' ), '=' );
		};
		return $encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) . '.' . $encode( $claims ) . '.signature';
	}

	/**
	 * Claims of a renewed id_token, valid at $now, with $changes applied.
	 *
	 * @param int   $now
	 * @param array $changes
	 * @return array
	 */
	private function claims( $now, array $changes = array() ) {
		return array_merge(
			array(
				'iss'          => self::ISSUER,
				'aud'          => self::CLIENT,
				'exp'          => $now + 3600,
				'sub'          => '80',
				'age_verified' => true,
				'expires_at'   => $now + 86400,
			),
			$changes
		);
	}

	/**
	 * @param string $cookie
	 * @return array
	 */
	private function payloadOf( $cookie ) {
		return json_decode( base64_decode( explode( '.', $cookie, 2 )[0], true ), true );
	}

	// --- The id_token ---

	public function test_a_renewed_id_token_gives_its_claims() {
		$now    = 1765000000;
		$claims = \AgeWallet_Renewal::read_id_token( $this->jwt( $this->claims( $now ) ), self::ISSUER, self::CLIENT, $now );

		$this->assertIsArray( $claims );
		$this->assertTrue( $claims['age_verified'] );
		$this->assertSame( $now + 86400, $claims['expires_at'] );
	}

	public function test_an_audience_list_holding_the_client_is_accepted() {
		$now    = 1765000000;
		$claims = \AgeWallet_Renewal::read_id_token( $this->jwt( $this->claims( $now, array( 'aud' => array( 'other', self::CLIENT ) ) ) ), self::ISSUER, self::CLIENT, $now );

		$this->assertIsArray( $claims );
	}

	public function test_an_issuer_with_a_trailing_slash_is_the_same_issuer() {
		$now    = 1765000000;
		$claims = \AgeWallet_Renewal::read_id_token( $this->jwt( $this->claims( $now, array( 'iss' => self::ISSUER . '/' ) ) ), self::ISSUER, self::CLIENT, $now );

		$this->assertIsArray( $claims );
	}

	/**
	 * @dataProvider refused_claims
	 * @param array  $changes
	 * @param string $code
	 */
	public function test_an_id_token_that_does_not_hold_is_refused( array $changes, $code ) {
		$now    = 1765000000;
		$result = \AgeWallet_Renewal::read_id_token( $this->jwt( $this->claims( $now, $changes ) ), self::ISSUER, self::CLIENT, $now );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function refused_claims() {
		$now = 1765000000;
		return array(
			'another issuer'             => array( array( 'iss' => 'https://evil.example' ), 'invalid_id_token' ),
			'another client'             => array( array( 'aud' => 'someone-else' ), 'invalid_id_token' ),
			'expired token'              => array( array( 'exp' => $now ), 'invalid_id_token' ),
			'no expiry'                  => array( array( 'exp' => null ), 'invalid_id_token' ),
			'not verified'               => array( array( 'age_verified' => false ), 'not_verified' ),
			'verified as a string'       => array( array( 'age_verified' => 'true' ), 'not_verified' ),
			'result already ran out'     => array( array( 'expires_at' => $now ), 'not_verified' ),
			'no result time'             => array( array( 'expires_at' => null ), 'not_verified' ),
		);
	}

	public function test_an_unreadable_id_token_is_refused() {
		foreach ( array( '', 'abc', 'a.b', 'a.!!!.c', 'a.' . base64_encode( 'not json' ) . '.c' ) as $jwt ) {
			$result = \AgeWallet_Renewal::read_id_token( $jwt, self::ISSUER, self::CLIENT, 1765000000 );
			$this->assertInstanceOf( \WP_Error::class, $result, $jwt );
			$this->assertSame( 'invalid_id_token', $result->get_error_code(), $jwt );
		}
	}

	public function test_the_issuer_is_the_token_endpoint_origin() {
		$this->assertSame( self::ISSUER, \AgeWallet_Renewal::issuer() );
	}

	// --- The listing cards' reveal script ---

	public function test_the_card_reveal_script_has_no_ampersands_wordpress_would_encode() {
		$script = self::callPrivate( 'AgeWallet_WooCommerce', 'reveal_script' );

		$this->assertStringNotContainsString( '&', $script );
		$this->assertStringContainsString( 'agewallet_renewable', $script );
	}

	// --- The visitor's address ---

	public function test_the_visitor_address_is_the_connection_address() {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

		$this->assertSame( '203.0.113.7', \AgeWallet_Renewal::visitor_ip() );
	}

	public function test_the_visitor_address_filter_can_replace_it() {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
		Filters\expectApplied( 'agewallet_visitor_ip' )->once()->with( '10.0.0.5' )->andReturn( '8.8.8.8' );

		$this->assertSame( '8.8.8.8', \AgeWallet_Renewal::visitor_ip() );
	}

	public function test_only_internet_addresses_are_sent() {
		foreach ( array( '8.8.8.8', '2001:4860:4860::8888' ) as $ip ) {
			$this->assertTrue( \AgeWallet_Renewal::is_public_ip( $ip ), $ip );
		}
		foreach ( array( '', 'nope', '10.0.0.5', '172.18.0.3', '192.168.1.2', '127.0.0.1', '0.0.0.0', '::1', 'fd00::1' ) as $ip ) {
			$this->assertFalse( \AgeWallet_Renewal::is_public_ip( $ip ), $ip );
		}
	}

	// --- The verification cookie's lifetime ---

	public function test_the_cookie_expires_when_agewallet_says() {
		$expires_at = time() + 600;
		$payload    = $this->payloadOf( $this->helpers()->generate_signed_cookie( 'n', null, $expires_at ) );

		$this->assertSame( $expires_at, $payload['exp'] );
	}

	public function test_without_a_time_from_agewallet_the_cookie_lasts_24_hours() {
		$before  = time();
		$payload = $this->payloadOf( $this->helpers()->generate_signed_cookie( 'n', null, null ) );

		$this->assertGreaterThanOrEqual( $before + DAY_IN_SECONDS, $payload['exp'] );
	}

	public function test_a_time_already_past_falls_back_to_24_hours() {
		$before  = time();
		$payload = $this->payloadOf( $this->helpers()->generate_signed_cookie( 'n', null, $before - 5 ) );

		$this->assertGreaterThanOrEqual( $before + DAY_IN_SECONDS, $payload['exp'] );
	}

	public function test_the_payload_filter_cannot_move_exp_past_agewallets_time() {
		$expires_at = time() + 600;
		Filters\expectApplied( 'agewallet_cookie_payload' )->once()->andReturnUsing(
			static function ( $payload ) {
				$payload['exp'] = time() + 99999;
				return $payload;
			}
		);

		$cookie = $this->helpers()->generate_signed_cookie( 'n', null, $expires_at );

		$this->assertSame( $expires_at, $this->payloadOf( $cookie )['exp'] );
		$this->assertTrue( $this->helpers()->verify_signed_cookie( $cookie ) );
	}

	public function test_the_payload_filter_can_shorten_exp() {
		$expires_at = time() + 600;
		$shorter    = time() + 60;
		Filters\expectApplied( 'agewallet_cookie_payload' )->once()->andReturnUsing(
			static function ( $payload ) use ( $shorter ) {
				$payload['exp'] = $shorter;
				return $payload;
			}
		);

		$this->assertSame( $shorter, $this->payloadOf( $this->helpers()->generate_signed_cookie( 'n', null, $expires_at ) )['exp'] );
	}
}
