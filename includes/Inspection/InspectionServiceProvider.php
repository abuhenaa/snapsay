<?php
/**
 * Service provider for Inspection security pipeline.
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InspectionServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( MimeAllowlist::class, static fn(): MimeAllowlist => new MimeAllowlist() );
		$container->singleton( MagicBytes::class, static fn(): MagicBytes => new MagicBytes() );
		$container->singleton( ImageSanitizer::class, static fn(): ImageSanitizer => new ImageSanitizer() );
		$container->singleton( MediaProbe::class, static fn(): MediaProbe => new MediaProbe() );
		$container->singleton(
			FileInspector::class,
			static fn( Container $c ): FileInspector => new FileInspector(
				$c->get( MimeAllowlist::class ),
				$c->get( MagicBytes::class ),
				$c->get( ImageSanitizer::class ),
				$c->get( MediaProbe::class )
			)
		);
	}
}
