<?php
/**
 * Unit tests for RFC 9110 RangeStreamer parsing/headers and SignedUrlService.
 *
 * @package Snapsay\Tests\Unit\Delivery
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Delivery;

use Brain\Monkey\Functions;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Delivery\RangeStreamer;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Storage\Zone;
use Snapsay\Upload\TokenService;
use Snapsay\Tests\TestCase;

final class RangeStreamerTest extends TestCase {

	public function test_parse_range_header_handles_standard_open_and_suffix_ranges(): void {
		$streamer = new RangeStreamer();

		$r1 = $streamer->parse_range_header( 'bytes=0-1023', 5000 );
		$this->assertNotNull( $r1 );
		$this->assertSame( 0, $r1->start );
		$this->assertSame( 1023, $r1->end );
		$this->assertSame( 1024, $r1->length() );

		$headers = $streamer->build_response_headers( 'video/mp4', 'abc.mp4', 5000, $r1 );
		$this->assertSame( 206, $headers['status'] );
		$this->assertSame( 'bytes 0-1023/5000', $headers['headers']['Content-Range'] );
		$this->assertSame( '1024', $headers['headers']['Content-Length'] );
		$this->assertSame( 'bytes', $headers['headers']['Accept-Ranges'] );
		$this->assertSame( 'nosniff', $headers['headers']['X-Content-Type-Options'] );
		$this->assertSame( "default-src 'none'; sandbox", $headers['headers']['Content-Security-Policy'] );
		$this->assertSame( 'private, max-age=300', $headers['headers']['Cache-Control'] );

		// Open-ended range: bytes=4000-
		$r2 = $streamer->parse_range_header( 'bytes=4000-', 5000 );
		$this->assertNotNull( $r2 );
		$this->assertSame( 4000, $r2->start );
		$this->assertSame( 4999, $r2->end );

		// Suffix range: bytes=-500
		$r3 = $streamer->parse_range_header( 'bytes=-500', 5000 );
		$this->assertNotNull( $r3 );
		$this->assertSame( 4500, $r3->start );
		$this->assertSame( 4999, $r3->end );
	}

	public function test_parse_range_header_throws_416_on_unsatisfiable_range(): void {
		$streamer = new RangeStreamer();

		try {
			$streamer->parse_range_header( 'bytes=6000-7000', 5000 );
			$this->fail( 'Expected 416 Range Not Satisfiable exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 416, $e->http_status );
			$this->assertSame( 'snapsay_range_not_satisfiable', $e->error_code );
		}
	}

	public function test_signed_url_service_signs_and_verifies_owner_and_moderator(): void {
		Functions\when( 'wp_salt' )->justReturn( 'test-stream-salt' );
		Functions\when( 'rest_url' )->alias( static fn( string $path ): string => 'https://example.com/wp-json/' . ltrim( $path, '/' ) );
		Functions\when( 'add_query_arg' )->alias(
			static fn( array $args, string $url ): string => $url . '?' . http_build_query( $args )
		);

		$service = new SignedUrlService( new TokenService() );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$media   = new MediaView(
			id: 1,
			uuid: 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab',
			upload_session_id: 1,
			attachable_type: '',
			attachable_id: 0,
			context_type: 'post',
			context_id: 42,
			owner_user_id: 9,
			owner_guest_hash: null,
			kind: 'image',
			source: 'upload',
			mime_type: 'image/jpeg',
			file_ext: 'jpg',
			size_bytes: 1234,
			duration_ms: null,
			width: 100,
			height: 100,
			alt_text: null,
			checksum_sha256: str_repeat( 'a', 64 ),
			storage_driver: 'local',
			storage_zone: Zone::Private,
			storage_key: '2026/12/c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab/original.jpg',
			status: 'staged',
			is_hidden: false,
			hidden_reason: null,
			variants_state: 'pending',
			sort_order: 0,
			meta: array(),
			expires_at: null,
			attached_at: null,
			created_at: $now,
			updated_at: $now
		);

		$url   = $service->sign_stream_url( $media, 'original' );
		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		$exp = (int) ( $query['exp'] ?? 0 );
		$sig = (string) ( $query['sig'] ?? '' );

		$this->assertTrue( $service->verify_stream_request( $media, 'original', $exp, $sig ) );
		$this->assertFalse( $service->verify_stream_request( $media, 'thumb_sm', $exp, $sig ) );
		$this->assertFalse( $service->verify_stream_request( $media, 'original', $exp, 'tampered' ) );
	}
}
