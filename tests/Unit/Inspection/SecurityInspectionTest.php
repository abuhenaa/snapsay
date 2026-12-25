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

	public function test_media_probe_accepts_fragmented_mp4_audio_and_video_and_blocks_smuggling(): void {
		$core_getid3 = dirname( __DIR__, 6 ) . '/wp-includes/ID3/getid3.php';
		if ( ! class_exists( '\getID3' ) && is_file( $core_getid3 ) ) {
			require_once $core_getid3;
		}
		if ( ! class_exists( '\getID3' ) ) {
			$this->markTestSkipped( 'WordPress Core getID3 is required for MediaProbe integration test.' );
		}

		$probe = new MediaProbe();

		// 1. Fragmented MP4 audio-only (Chrome MediaRecorder audio/mp4;codecs=opus style).
		$audio_path = $this->temp_dir . '/voice.part';
		file_put_contents( $audio_path, $this->build_fmp4_fixture( true, false, 0, 0, 48000, 960, 150 ) );

		$audio_res = $probe->probe( $audio_path, 'audio', 'video/mp4' );
		$this->assertSame( 'audio/mp4', $audio_res['mime'] );
		$this->assertSame( 3000, $audio_res['duration_ms'] );
		$this->assertNull( $audio_res['width'] );

		// 2. Fragmented MP4 video + audio (Chrome MediaRecorder video/mp4 style).
		$video_path = $this->temp_dir . '/clip.part';
		file_put_contents( $video_path, $this->build_fmp4_fixture( true, true, 1280, 720, 30000, 1000, 60 ) );

		$video_res = $probe->probe( $video_path, 'video', 'video/mp4' );
		$this->assertSame( 'video/mp4', $video_res['mime'] );
		$this->assertSame( 1280, $video_res['width'] );
		$this->assertSame( 720, $video_res['height'] );
		$this->assertSame( 2000, $video_res['duration_ms'] );

		// 3. Smuggled video-in-audio must still be rejected.
		try {
			$probe->probe( $video_path, 'audio', 'video/mp4' );
			$this->fail( 'Expected video-in-audio rejection.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_video_in_audio', $e->error_code );
		}

		// 4. Chromium MediaRecorder version-1 (64-bit) mvhd/mdhd/tkhd fragmented MP4 audio
		// (includes Chrome's small non-zero mdhd priming duration of 277 ticks alongside moof fragments).
		$chrome_v1 = $this->temp_dir . '/chrome-v1-voice.part';
		file_put_contents( $chrome_v1, $this->build_fmp4_fixture( true, false, 0, 0, 48000, 1024, 150, 1, 277 ) );

		$v1_res = $probe->probe( $chrome_v1, 'audio', 'video/mp4' );
		$this->assertSame( 'audio/mp4', $v1_res['mime'] );
		$this->assertSame( 3200, $v1_res['duration_ms'] );

		// 5. Genuinely corrupt zero-timescale MP4 must still be rejected.
		$corrupt_path = $this->temp_dir . '/zero-scale.part';
		file_put_contents( $corrupt_path, $this->build_fmp4_fixture( true, false, 0, 0, 0, 960, 10, 0 ) );

		try {
			$probe->probe( $corrupt_path, 'audio', 'video/mp4' );
			$this->fail( 'Expected corrupt zero-timescale MP4 rejection.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_invalid_media', $e->error_code );
		}
	}

	/**
	 * Build a minimal spec-valid ISO BMFF fragmented MP4 binary fixture.
	 *
	 * @param bool $with_audio       Include a soun track (Opus).
	 * @param bool $with_video       Include a vide track (avc1).
	 * @param int  $width            Video width.
	 * @param int  $height           Video height.
	 * @param int  $timescale        Track timescale.
	 * @param int  $sample_duration  Ticks per sample.
	 * @param int  $sample_count     Samples in the fragment trun.
	 * @param int  $box_version      0 (32-bit timestamps) or 1 (64-bit timestamps, Chrome MediaRecorder).
	 * @param int  $mdhd_duration    Initial mdhd duration ticks (Chrome writes a tiny priming value on audio).
	 * @return string
	 */
	private function build_fmp4_fixture(
		bool $with_audio,
		bool $with_video,
		int $width,
		int $height,
		int $timescale,
		int $sample_duration,
		int $sample_count,
		int $box_version = 0,
		int $mdhd_duration = 0
	): string {
		$box = static fn( string $type, string $payload ): string => pack( 'N', strlen( $payload ) + 8 ) . $type . $payload;

		$ftyp = $box( 'ftyp', 'iso5' . pack( 'N', 512 ) . 'iso5iso6mp41' );

		$mvhd_head = 1 === $box_version
			? pack( 'C4NNNNNN', 1, 0, 0, 0, 0, 3800000000, 0, 3800000000, 1000, 0 ) . pack( 'N', 0 )
			: pack( 'C4NNNN', 0, 0, 0, 0, 0, 0, 1000, 0 );

		// mvhd with duration=0 (typical for fragmented MP4).
		$mvhd = $box(
			'mvhd',
			$mvhd_head
			. pack( 'Nn', 0x00010000, 0x0100 )
			. str_repeat( "\x00", 10 )
			. pack( 'N9', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000 )
			. str_repeat( "\x00", 24 )
			. pack( 'N', 3 )
		);

		$traks    = '';
		$track_id = 1;
		$frag_tid = 1;

		if ( $with_video ) {
			$tkhd_head = 1 === $box_version
				? pack( 'C4NNNNNNNN', 1, 0, 0, 3, 0, 3800000000, 0, 3800000000, $track_id, 0, 0, 0 )
				: pack( 'C4NNNNN', 0, 0, 0, 3, 0, 0, $track_id, 0, 0 );
			$tkhd      = $box(
				'tkhd',
				$tkhd_head
				. str_repeat( "\x00", 8 )
				. pack( 'nnnn', 0, 0, 0, 0 )
				. pack( 'N9', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000 )
				. pack( 'NN', $width << 16, $height << 16 )
			);
			$mdhd      = 1 === $box_version
				? $box( 'mdhd', pack( 'C4NNNNNNNnn', 1, 0, 0, 0, 0, 3800000000, 0, 3800000000, $timescale, 0, 0, 0, 0 ) )
				: $box( 'mdhd', pack( 'C4NNNNnn', 0, 0, 0, 0, 0, 0, $timescale, 0, 0, 0 ) );
			$hdlr      = $box( 'hdlr', pack( 'C4N', 0, 0, 0, 0, 0 ) . 'vide' . str_repeat( "\x00", 12 ) . "VideoHandler\x00" );
			$mdia      = $box( 'mdia', $mdhd . $hdlr );
			$traks    .= $box( 'trak', $tkhd . $mdia );
			$frag_tid  = $track_id;
			++$track_id;
		}

		if ( $with_audio ) {
			$tkhd_head = 1 === $box_version
				? pack( 'C4NNNNNNNN', 1, 0, 0, 3, 0, 3800000000, 0, 3800000000, $track_id, 0, 0, 0 )
				: pack( 'C4NNNNN', 0, 0, 0, 3, 0, 0, $track_id, 0, 0 );
			$tkhd      = $box(
				'tkhd',
				$tkhd_head
				. str_repeat( "\x00", 8 )
				. pack( 'nnnn', 0, 0, 0x0100, 0 )
				. pack( 'N9', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000 )
				. pack( 'NN', 0, 0 )
			);
			$mdhd      = 1 === $box_version
				? $box( 'mdhd', pack( 'C4NNNNNNNnn', 1, 0, 0, 0, 0, 3800000000, 0, 3800000000, $timescale, 0, $mdhd_duration, 0, 0 ) )
				: $box( 'mdhd', pack( 'C4NNNNnn', 0, 0, 0, 0, 0, 0, $timescale, $mdhd_duration, 0, 0 ) );
			$hdlr      = $box( 'hdlr', pack( 'C4N', 0, 0, 0, 0, 0 ) . 'soun' . str_repeat( "\x00", 12 ) . "SoundHandler\x00" );
			$opus      = $box( 'Opus', str_repeat( "\x00", 28 ) );
			$stsd      = $box( 'stsd', pack( 'C4N', 0, 0, 0, 0, 1 ) . $opus );
			$stbl      = $box( 'stbl', $stsd );
			$minf      = $box( 'minf', $stbl );
			$mdia      = $box( 'mdia', $mdhd . $hdlr . $minf );
			$traks    .= $box( 'trak', $tkhd . $mdia );
			if ( ! $with_video ) {
				$frag_tid = $track_id;
			}
		}

		$moov = $box( 'moov', $mvhd . $traks );

		// Fragment box (moof) with mfhd + traf(tfhd with default_sample_duration + trun).
		$mfhd = $box( 'mfhd', pack( 'C4N', 0, 0, 0, 0, 1 ) );
		$tfhd = $box( 'tfhd', pack( 'C4NN', 0, 0, 0, 0x08, $frag_tid, $sample_duration ) );
		$trun = $box( 'trun', pack( 'C4N', 0, 0, 0, 0, $sample_count ) );
		$traf = $box( 'traf', $tfhd . $trun );
		$moof = $box( 'moof', $mfhd . $traf );
		$mdat = $box( 'mdat', str_repeat( "\x00", 32 ) );

		return $ftyp . $moov . $moof . $mdat;
	}
}
