<?php
/**
 * Immutable context passed to UploadPolicyProviderInterface::evaluate().
 *
 * @package Snapsay\Policy\DTO
 */

declare(strict_types=1);

namespace Snapsay\Policy\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UploadContext {

	/**
	 * Constructor.
	 *
	 * @param int         $user_id       WordPress user ID (0 if guest).
	 * @param string|null $guest_hash    Hashed guest identifier (null if logged in).
	 * @param string      $context_type  Parent context type (e.g., 'post').
	 * @param int         $context_id    Parent context ID (e.g., post/product ID).
	 * @param string|null $kind          'image' | 'audio' | 'video' | null ('config' phase).
	 * @param int|null    $declared_size Declared or measured byte size.
	 * @param int|null    $duration_ms   Declared or measured duration in ms.
	 * @param string      $phase         'config' | 'session' | 'complete' | 'claim'.
	 * @param string|null $source        Optional 'upload' | 'recording'.
	 */
	public function __construct(
		public readonly int $user_id,
		public readonly ?string $guest_hash,
		public readonly string $context_type,
		public readonly int $context_id,
		public readonly ?string $kind = null,
		public readonly ?int $declared_size = null,
		public readonly ?int $duration_ms = null,
		public readonly string $phase = 'config',
		public readonly ?string $source = null
	) {}
}
