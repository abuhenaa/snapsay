<?php
/**
 * Service provider for Audit logging.
 *
 * @package Snapsay\Audit
 */

declare(strict_types=1);

namespace Snapsay\Audit;

use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AuditServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( EventRepository::class, static fn(): EventRepository => new EventRepository() );
		$container->singleton(
			EventLogger::class,
			static fn( Container $c ): EventLogger => new EventLogger( $c->get( EventRepository::class ) )
		);
		$container->bind( EventLoggerInterface::class, EventLogger::class );
	}
}
