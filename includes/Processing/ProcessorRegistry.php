<?php
/**
 * Registry of media variant processors (ImageVariantProcessor in Free; transcode/AI in Pro).
 *
 * @package Snapsay\Processing
 */

declare(strict_types=1);

namespace Snapsay\Processing;

use Snapsay\Contracts\MediaProcessorInterface;
use Snapsay\Media\DTO\MediaView;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProcessorRegistry {

	/**
	 * Registered processors keyed by ID.
	 *
	 * @var array<string, MediaProcessorInterface>
	 */
	private array $processors = array();

	/**
	 * Register a media processor.
	 *
	 * @param MediaProcessorInterface $processor Processor instance.
	 * @return void
	 */
	public function register( MediaProcessorInterface $processor ): void {
		$this->processors[ $processor->id() ] = $processor;
	}

	/**
	 * Return all registered processors.
	 *
	 * @return array<string, MediaProcessorInterface>
	 */
	public function all(): array {
		return $this->processors;
	}

	/**
	 * Return all processors that have at least one variant to build for the given media item.
	 *
	 * @param MediaView $media Target media item.
	 * @return array<int, MediaProcessorInterface>
	 */
	public function processors_for( MediaView $media ): array {
		$matching = array();
		foreach ( $this->processors as $processor ) {
			if ( array() !== $processor->variants_for( $media ) ) {
				$matching[] = $processor;
			}
		}

		return $matching;
	}
}
