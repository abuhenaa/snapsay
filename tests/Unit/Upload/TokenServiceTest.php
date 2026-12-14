<?php
/**
 * Unit tests for domain-separated HMAC TokenService.
 *
 * @package Snapsay\Tests\Unit\Upload
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Upload;

use Brain\Monkey\Functions;
use Snapsay\Core\Exceptions\InvalidTokenException;
use Snapsay\Upload\TokenService;
use Snapsay\Tests\TestCase;

final class TokenServiceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'test-auth-salt-for-snapsay-unit-tests' );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $data ): string|false => json_encode( $data ) );
	}

	public function test_upload_ticket_round_trip_and_tamper_rejection(): void {
		$tokens = new TokenService();
		$ticket = $tokens->create_upload_ticket( 'post', 42, 'u:7', 3600 );

		// Valid verification succeeds.
		$tokens->verify_upload_ticket( $ticket, 'post', 42, 'u:7' );

		// Wrong context ID fails.
		try {
			$tokens->verify_upload_ticket( $ticket, 'post', 99, 'u:7' );
			$this->fail( 'Expected context mismatch to fail.' );
		} catch ( InvalidTokenException $e ) {
			$this->assertSame( 403, $e->http_status );
		}

		// Tampered signature fails.
		try {
			$tokens->verify_upload_ticket( $ticket . 'deadbeef', 'post', 42, 'u:7' );
			$this->fail( 'Expected tampered ticket to fail.' );
		} catch ( InvalidTokenException $e ) {
			$this->assertSame( 403, $e->http_status );
		}

		// Domain separation: upload_ticket cannot be replayed as claim_token.
		try {
			$tokens->verify_claim_token( $ticket, 'u:7' );
			$this->fail( 'Expected cross-purpose replay to fail.' );
		} catch ( InvalidTokenException $e ) {
			$this->assertSame( 403, $e->http_status );
		}
	}

	public function test_claim_token_and_session_token_verification(): void {
		$tokens = new TokenService();
		$raw    = $tokens->generate_session_token();
		$hash   = $tokens->hash_session_token( $raw );

		$this->assertSame( 64, strlen( $raw ) );
		$this->assertTrue( $tokens->verify_session_token( $raw, $hash ) );
		$this->assertFalse( $tokens->verify_session_token( 'wrong', $hash ) );

		$uuid  = 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab';
		$claim = $tokens->create_claim_token( $uuid, 'post', 55, 'g:abc123', 3600 );
		$data  = $tokens->verify_claim_token( $claim, 'g:abc123' );

		$this->assertSame( $uuid, $data['uuid'] );
		$this->assertSame( 55, $data['context_id'] );

		try {
			$tokens->verify_claim_token( $claim, 'g:other' );
			$this->fail( 'Expected owner mismatch to fail.' );
		} catch ( InvalidTokenException $e ) {
			$this->assertSame( 403, $e->http_status );
		}
	}

	public function test_stream_signature_checks_expiry_and_tampering(): void {
		$tokens = new TokenService();
		$uuid   = 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab';
		$exp    = time() + 900;
		$sig    = $tokens->create_stream_signature( $uuid, 'original', 'u:12', $exp );

		$this->assertTrue( $tokens->verify_stream_signature( $uuid, 'original', $exp, $sig, array( 'mod', 'u:12' ) ) );
		$this->assertFalse( $tokens->verify_stream_signature( $uuid, 'thumb_sm', $exp, $sig, array( 'mod', 'u:12' ) ) );
		$this->assertFalse( $tokens->verify_stream_signature( $uuid, 'original', $exp, 'tampered', array( 'mod', 'u:12' ) ) );
		$this->assertFalse( $tokens->verify_stream_signature( $uuid, 'original', time() - 10, $sig, array( 'mod', 'u:12' ) ) );
	}
}
