<?php
/**
 * Security unit tests for MimeAllowlist, MagicBytes, ImageSanitizer, and FileInspector.
 *
 * @package Snapsay\Tests\Unit\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Inspection;

use Brain\Monkey\Filters;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Inspection\FileInspector;
use Snapsay\Inspection\ImageSanitizer;
use Snapsay\Inspection\MagicBytes;
use Snapsay\Inspection\MediaProbe;
use Snapsay\Inspection\MimeAllowlist;
use Snapsay\Tests\TestCase;

final class SecurityInspectionTest extends TestCase {

	private string $temp_dir;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_dir = sys_get_temp_dir() . '/snapsay_insp_' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_dir, 0777, true );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->temp_dir . '/*' ) ?: array() as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		if ( is_dir( $this->temp_dir ) ) {
			rmdir( $this->temp_dir );
		}
		parent::tearDown();
	}

	public function test_allowlist_filter_cannot_add_svg_or_php(): void {
		Filters\expectApplied( 'snapsay_allowed_mime_types' )
			->once()
			->andReturn(
				array(
					'image' => array( 'image/jpeg', 'image/svg+xml', 'application/x-php' ),
				)
			);

		$allowlist = new MimeAllowlist();
		$allowed   = $allowlist->for_kind( 'image' );

		$this->assertSame( array( 'image/jpeg' ), $allowed );
		$this->assertNotContains( 'image/svg+xml', $allowed );
		$this->assertNotContains( 'application/x-php', $allowed );
	}

	public function test_magic_bytes_rejects_svg_php_and_html(): void {
		$magic = new MagicBytes();

		$svg = $this->temp_dir . '/evil.svg';
		file_put_contents( $svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
		$this->assertNull( $magic->detect( $svg ) );

		$php = $this->temp_dir . '/fake-php.jpg';
		file_put_contents( $php, '<?php echo "not-an-image"; ?>' );
		$this->assertNull( $magic->detect( $php ) );
	}

	public function test_file_inspector_strips_php_polyglot_from_jpeg(): void {
		if ( ! extension_loaded( 'gd' ) && ! extension_loaded( 'imagick' ) ) {
			$this->markTestSkipped( 'GD or Imagick extension required.' );
		}

		// Generate a real 20x20 JPEG and append a harmless trailing marker payload after EOI.
		$polyglot = $this->temp_dir . '/trailing-payload.jpg';
		$im       = imagecreatetruecolor( 20, 20 );
		$this->assertNotFalse( $im );
		imagejpeg( $im, $polyglot, 90 );
		imagedestroy( $im );
		file_put_contents( $polyglot, "\nSNAPSAY_TRAILING_TEST_MARKER", FILE_APPEND );

		$this->assertStringContainsString( 'SNAPSAY_TRAILING_TEST_MARKER', (string) file_get_contents( $polyglot ) );

		$inspector = new FileInspector(
			new MimeAllowlist(),
			new MagicBytes(),
			new ImageSanitizer(),
			new MediaProbe()
		);

		$result = $inspector->inspect( $polyglot, 'image', 1048576 );

		$this->assertSame( 'image/jpeg', $result->mime_type );
		$this->assertSame( 'jpg', $result->file_ext );
		$this->assertSame( 20, $result->width );
		$this->assertSame( 20, $result->height );
		$this->assertStringNotContainsString( 'SNAPSAY_TRAILING_TEST_MARKER', (string) file_get_contents( $result->path ) );
	}

	public function test_file_inspector_rejects_empty_and_oversized_files(): void {
		$inspector = new FileInspector(
			new MimeAllowlist(),
			new MagicBytes(),
			new ImageSanitizer(),
			new MediaProbe()
		);

		$empty = $this->temp_dir . '/empty.jpg';
		file_put_contents( $empty, '' );

		try {
			$inspector->inspect( $empty, 'image', 1024 );
			$this->fail( 'Expected empty file exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_empty_file', $e->error_code );
		}

		$big = $this->temp_dir . '/big.jpg';
		file_put_contents( $big, str_repeat( 'A', 2048 ) );

		try {
			$inspector->inspect( $big, 'image', 1024 );
			$this->fail( 'Expected file too large exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_file_too_large', $e->error_code );
		}
	}

	public function test_gif_frame_bomb_is_rejected_before_decoding(): void {
		$gif = $this->temp_dir . '/bomb.gif';
		// Minimal valid 1x1 GIF89a header + 155 synthetic Graphic Control Extension markers.
		$header  = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF";
		$frames  = str_repeat( "\x00\x21\xF9\x04\x04\x00\x00\x00", 155 );
		$trailer = "\x3B";
		file_put_contents( $gif, $header . $frames . $trailer );

		$sanitizer = new ImageSanitizer();

		try {
			$sanitizer->sanitize( $gif, 'image/gif' );
			$this->fail( 'Expected GIF frame limit exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_gif_too_many_frames', $e->error_code );
			$this->assertSame( 422, $e->http_status );
		}
	}

	public function test_gd_rotates_jpeg_according_to_exif_orientation(): void {
		if ( ! extension_loaded( 'gd' ) || ! function_exists( 'exif_read_data' ) ) {
			$this->markTestSkipped( 'GD and EXIF extensions required.' );
		}

		// Create a 40x20 landscape JPEG, then inject an APP1 EXIF Orientation = 6 (90° CW).
		$path = $this->temp_dir . '/portrait-exif.jpg';
		$im   = imagecreatetruecolor( 40, 20 );
		$this->assertNotFalse( $im );
		imagejpeg( $im, $path, 90 );
		imagedestroy( $im );

		$raw = (string) file_get_contents( $path );
		// Minimal little-endian TIFF header with 1 IFD0 entry: tag 0x0112 (Orientation), type SHORT (3), count 1, value 6.
		$tiff = 'II'
			. pack( 'v', 42 )
			. pack( 'V', 8 )
			. pack( 'v', 1 )
			. pack( 'vvVV', 0x0112, 3, 1, 6 )
			. pack( 'V', 0 );
		$exif = "Exif\x00\x00" . $tiff;
		$app1 = "\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif;
		file_put_contents( $path, substr( $raw, 0, 2 ) . $app1 . substr( $raw, 2 ) );

		$sanitizer = new ImageSanitizer();
		$result    = $sanitizer->sanitize( $path, 'image/jpeg' );

		$this->assertSame( 20, $result['width'] );
		$this->assertSame( 40, $result['height'] );
	}

	public function test_file_inspector_accepts_real_gd_webp(): void {
		if ( ! extension_loaded( 'gd' ) || ! function_exists( 'imagewebp' ) ) {
			$this->markTestSkipped( 'GD with WebP support required.' );
		}

		$webp = $this->temp_dir . '/sample.webp';
		$im   = imagecreatetruecolor( 24, 16 );
		$this->assertNotFalse( $im );
		imagewebp( $im, $webp, 85 );
		imagedestroy( $im );

		$inspector = new FileInspector(
			new MimeAllowlist(),
			new MagicBytes(),
			new ImageSanitizer(),
			new MediaProbe()
		);

		$result = $inspector->inspect( $webp, 'image', 1048576 );

		$this->assertSame( 'image/webp', $result->mime_type );
		$this->assertSame( 'webp', $result->file_ext );
		$this->assertSame( 24, $result->width );
		$this->assertSame( 16, $result->height );
	}
}
