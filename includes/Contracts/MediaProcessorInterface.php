<?php
/**
 * Contract for media variant processors (ImageVariantProcessor in Free; transcode/AI in Pro).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Media\DTO\MediaView;
use Snapsay\Processing\DTO\ProcessingContext;
use Snapsay\Processing\DTO\VariantResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MediaProcessorInterface {

	/**
	 * Unique processor identifier (e.g., 'image').
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Return variant keys this processor should generate for the given media item.
	 *
	 * @param MediaView $media Target media item.
	 * @return array<int, string>
	 */
	public function variants_for( MediaView $media ): array;

	/**
	 * Whether processing should run asynchronously in the background queue.
	 *
	 * @return bool
	 */
	public function is_async(): bool;

	/**
	 * Process a single variant for the given media item.
	 *
	 * @param MediaView         $media   Target media item.
	 * @param string            $variant Variant key (e.g., 'thumb_sm').
	 * @param ProcessingContext $ctx     Processing services context.
	 * @return VariantResult
	 */
	public function process( MediaView $media, string $variant, ProcessingContext $ctx ): VariantResult;
}
