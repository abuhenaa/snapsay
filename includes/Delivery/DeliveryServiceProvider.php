<?php
/**
 * Service provider for media URL resolution, signed stream URLs, and Range streaming.
 *
 * @package Snapsay\Delivery
 */

declare(strict_types=1);

namespace Snapsay\Delivery;

use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Upload\TokenService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DeliveryServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			SignedUrlService::class,
			static fn( Container $c ): SignedUrlService => new SignedUrlService( $c->get( TokenService::class ) )
		);

		$container->singleton(
			UrlResolver::class,
			static fn( Container $c ): UrlResolver => new UrlResolver(
				$c->get( StorageRegistry::class ),
				$c->get( SignedUrlService::class )
			)
		);

		$container->singleton( RangeStreamer::class, static fn(): RangeStreamer => new RangeStreamer() );
	}
}
