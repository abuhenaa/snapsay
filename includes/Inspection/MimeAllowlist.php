<?php
/**
 * Hard-coded master MIME allowlist. Filters may only narrow, never expand.
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MimeAllowlist {

	/**
	 * Hard-coded master MIME allowlist grouped by kind.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const MASTER = array(
		'image' => array(
			'image/jpeg',
			'image/png',
			'image/webp',
			'image/gif',
		),
		'audio' => array(
			'audio/webm',
			'audio/ogg',
			'audio/mp4',
			'audio/mpeg',
			'audio/wav',
		),
		'video' => array(
			'video/webm',
			'video/mp4',
			'video/quicktime',
		),
	);

	/**
	 * Canonical extension per allowlisted MIME type.
	 *
	 * @var array<string, string>
	 */
	private const EXTENSIONS = array(
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'image/webp'      => 'webp',
		'image/gif'       => 'gif',
		'audio/webm'      => 'webm',
		'audio/ogg'       => 'ogg',
		'audio/mp4'       => 'm4a',
		'audio/mpeg'      => 'mp3',
		'audio/wav'       => 'wav',
		'video/webm'      => 'webm',
		'video/mp4'       => 'mp4',
		'video/quicktime' => 'mov',
	);

	/**
	 * Return effective allowed MIME types per kind (strictly intersected with master list).
	 *
	 * @return array<string, array<int, string>>
	 */
	public function all(): array {
		$filtered = apply_filters( Hooks::ALLOWED_MIME_TYPES, self::MASTER );
		if ( ! is_array( $filtered ) ) {
			return self::MASTER;
		}

		$result = array();
		foreach ( self::MASTER as $kind => $master_mimes ) {
			$candidate = isset( $filtered[ $kind ] ) && is_array( $filtered[ $kind ] )
				? array_map( 'strval', $filtered[ $kind ] )
				: $master_mimes;

			$result[ $kind ] = array_values( array_intersect( $master_mimes, $candidate ) );
		}

		return $result;
	}

	/**
	 * Return allowed MIME types for a single kind.
	 *
	 * @param string $kind 'image' | 'audio' | 'video'.
	 * @return array<int, string>
	 */
	public function for_kind( string $kind ): array {
		$all = $this->all();
		return $all[ $kind ] ?? array();
	}

	/**
	 * Check whether a MIME type is allowed for the given kind.
	 *
	 * @param string $kind 'image' | 'audio' | 'video'.
	 * @param string $mime Server-detected MIME type.
	 * @return bool
	 */
	public function is_allowed( string $kind, string $mime ): bool {
		return in_array( strtolower( $mime ), $this->for_kind( $kind ), true );
	}

	/**
	 * Return canonical file extension for an allowlisted MIME type.
	 *
	 * @param string $mime Allowlisted MIME type.
	 * @return string|null
	 */
	public function extension_for( string $mime ): ?string {
		return self::EXTENSIONS[ strtolower( $mime ) ] ?? null;
	}
}
