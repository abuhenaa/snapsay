<?php
/**
 * RFC 9110 HTTP Range (206 Partial Content / 416) private binary media streamer.
 *
 * Streams in 64 KB chunks with zero full-file RAM buffering, closes active PHP sessions
 * beforehand, and emits strict nosniff + sandbox CSP security headers.
 *
 * @package Snapsay\Delivery
 */

declare(strict_types=1);

namespace Snapsay\Delivery;

use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Storage\DTO\ByteRange;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RangeStreamer {

	private const CHUNK_BYTES = 65536; // 64 KB streaming chunks.

	/**
	 * Parse a single HTTP Range header into an inclusive ByteRange per RFC 9110 §14.1.2.
	 *
	 * Returns null when no single valid range applies (e.g., empty or multi-range fallback to 200).
	 * Throws DomainValidationException (HTTP 416) when the single range is unsatisfiable.
	 *
	 * @param string $range_header Raw HTTP Range header value.
	 * @param int    $total_bytes  Total resource size in bytes.
	 * @return ByteRange|null
	 *
	 * @throws DomainValidationException With HTTP status 416 when range is not satisfiable.
	 */
	public function parse_range_header( string $range_header, int $total_bytes ): ?ByteRange {
		$header = trim( $range_header );
		if ( '' === $header || ! str_starts_with( strtolower( $header ), 'bytes=' ) ) {
			return null;
		}

		$spec = trim( substr( $header, 6 ) );
		if ( '' === $spec || str_contains( $spec, ',' ) ) {
			// RFC 9110 permits ignoring multi-range requests and returning 200 OK.
			return null;
		}

		if ( $total_bytes <= 0 ) {
			throw new DomainValidationException(
				'snapsay_range_not_satisfiable',
				esc_html__( 'Requested byte range is not satisfiable.', 'snapsay' ),
				416,
				array( 'total_bytes' => 0 )
			);
		}

		if ( 1 !== preg_match( '/^(\d*)-(\d*)$/', $spec, $matches ) ) {
			throw new DomainValidationException(
				'snapsay_range_not_satisfiable',
				esc_html__( 'Malformed byte range header.', 'snapsay' ),
				416,
				array( 'total_bytes' => absint( $total_bytes ) )
			);
		}

		$start_str = $matches[1];
		$end_str   = $matches[2];

		if ( '' === $start_str && '' === $end_str ) {
			throw new DomainValidationException(
				'snapsay_range_not_satisfiable',
				esc_html__( 'Empty byte range.', 'snapsay' ),
				416,
				array( 'total_bytes' => absint( $total_bytes ) )
			);
		}

		if ( '' === $start_str ) {
			// Suffix range: bytes=-N (last N bytes).
			$suffix = (int) $end_str;
			if ( $suffix <= 0 ) {
				throw new DomainValidationException(
					'snapsay_range_not_satisfiable',
					esc_html__( 'Suffix byte range must be positive.', 'snapsay' ),
					416,
					array( 'total_bytes' => absint( $total_bytes ) )
				);
			}
			$start = max( 0, $total_bytes - $suffix );
			$end   = $total_bytes - 1;
			return new ByteRange( $start, $end );
		}

		$start = (int) $start_str;
		$end   = '' === $end_str ? ( $total_bytes - 1 ) : min( (int) $end_str, $total_bytes - 1 );

		if ( $start >= $total_bytes || $start > $end ) {
			throw new DomainValidationException(
				'snapsay_range_not_satisfiable',
				esc_html__( 'Requested byte range is out of bounds.', 'snapsay' ),
				416,
				array( 'total_bytes' => absint( $total_bytes ) )
			);
		}

		return new ByteRange( $start, $end );
	}

	/**
	 * Build standard security + range HTTP response headers for a streamed media response.
	 *
	 * @param string         $mime        Server-verified MIME type.
	 * @param string         $filename    Safe download/inline filename (e.g., "{uuid}.{ext}").
	 * @param int            $total_bytes Full object size in bytes.
	 * @param ByteRange|null $range       Parsed byte range or null for full 200 response.
	 * @return array{status: int, headers: array<string, string>}
	 */
	public function build_response_headers(
		string $mime,
		string $filename,
		int $total_bytes,
		?ByteRange $range = null
	): array {
		$safe_filename = preg_replace( '/[^a-zA-Z0-9._-]/', '', $filename );
		$safe_filename = is_string( $safe_filename ) && '' !== $safe_filename ? $safe_filename : 'media';

		$headers = array(
			'Accept-Ranges'           => 'bytes',
			'Content-Type'            => $mime,
			'Content-Disposition'     => sprintf( 'inline; filename="%s"', $safe_filename ),
			'X-Content-Type-Options'  => 'nosniff',
			'Content-Security-Policy' => "default-src 'none'; sandbox",
			'Cache-Control'           => 'private, max-age=300',
		);

		if ( null !== $range ) {
			$headers['Content-Length'] = (string) $range->length();
			$headers['Content-Range']  = sprintf( 'bytes %d-%d/%d', $range->start, $range->end, $total_bytes );

			return array(
				'status'  => 206,
				'headers' => $headers,
			);
		}

		$headers['Content-Length'] = (string) $total_bytes;

		return array(
			'status'  => 200,
			'headers' => $headers,
		);
	}

	/**
	 * Stream a media object directly to PHP output in 64 KB chunks.
	 *
	 * @param StorageDriverInterface $driver       Storage driver holding the object.
	 * @param string                 $key          Relative storage key.
	 * @param Zone                   $zone         Actual storage zone.
	 * @param string                 $mime         Server-detected MIME type.
	 * @param string                 $filename     Safe inline filename ("{uuid}.{ext}").
	 * @param string|null            $range_header Optional raw HTTP Range header.
	 * @return void
	 */
	public function stream(
		StorageDriverInterface $driver,
		string $key,
		Zone $zone,
		string $mime,
		string $filename,
		?string $range_header = null
	): void {
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		$probe = $driver->read_stream( $key, $zone, null );
		$total = $probe->total_bytes;

		try {
			$range = ( null !== $range_header && '' !== $range_header )
				? $this->parse_range_header( $range_header, $total )
				: null;
		} catch ( DomainValidationException $e ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $probe->resource );
			if ( ! headers_sent() ) {
				status_header( 416 );
				header( sprintf( 'Content-Range: bytes */%d', $total ) );
				header( 'X-Content-Type-Options: nosniff' );
			}
			return;
		}

		if ( null !== $range ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $probe->resource );
			$stream = $driver->read_stream( $key, $zone, $range );
		} else {
			$stream = $probe;
		}

		$meta = $this->build_response_headers( $mime, $filename, $total, $range );

		// Disable compression and flush nested output buffers before binary streaming.
		if ( function_exists( 'ini_set' ) ) {
			// phpcs:ignore WordPress.PHP.IniSet.Risky
			@ini_set( 'zlib.output_compression', 'Off' );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( ! headers_sent() ) {
			status_header( $meta['status'] );
			foreach ( $meta['headers'] as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}

		$remaining = $stream->length;
		try {
			while ( $remaining > 0 && ! feof( $stream->resource ) && 0 === connection_aborted() ) {
				$to_read = min( self::CHUNK_BYTES, $remaining );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$buffer = fread( $stream->resource, $to_read );
				if ( false === $buffer || '' === $buffer ) {
					break;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $buffer;
				flush();
				$remaining -= strlen( $buffer );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream->resource );
		}
	}
}
