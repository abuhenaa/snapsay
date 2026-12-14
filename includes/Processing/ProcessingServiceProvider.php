<?php
/**
 * Service provider for media variant processing registry and Free ImageVariantProcessor.
 *
 * @package Snapsay\Processing
 */

declare(strict_types=1);

namespace Snapsay\Processing;

use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProcessingServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( ProcessorRegistry::class, static fn(): ProcessorRegistry => new ProcessorRegistry() );
		$container->singleton( ImageVariantProcessor::class, static fn(): ImageVariantProcessor => new ImageVariantProcessor() );
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		/** @var ProcessorRegistry $registry */
		$registry = $container->get( ProcessorRegistry::class );
		$registry->register( $container->get( ImageVariantProcessor::class ) );

		do_action( Hooks::REGISTER_MEDIA_PROCESSORS, $registry );
	}
}
