<?php
/**
 * Service provider for two-phase upload services (TokenService, GuestIdentity, Quotas, ChunkWriter, UploadService).
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Inspection\FileInspector;
use Snapsay\Inspection\MimeAllowlist;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UploadServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( TokenService::class, static fn(): TokenService => new TokenService() );
		$container->singleton( GuestIdentity::class, static fn(): GuestIdentity => new GuestIdentity() );

		$container->singleton(
			UploadQuotaChecker::class,
			static fn( Container $c ): UploadQuotaChecker => new UploadQuotaChecker(
				$c->get( UploadSessionRepository::class ),
				$c->get( MediaRepository::class ),
				$c->get( SettingsServiceInterface::class )
			)
		);

		$container->singleton(
			ChunkWriter::class,
			static fn( Container $c ): ChunkWriter => new ChunkWriter( $c->get( PrivateZoneGuard::class ) )
		);

		$container->singleton(
			UploadService::class,
			static fn( Container $c ): UploadService => new UploadService(
				$c->get( UploadSessionRepository::class ),
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( TransactionManagerInterface::class ),
				$c->get( EventLoggerInterface::class ),
				$c->get( SettingsServiceInterface::class ),
				$c->get( UploadPolicyEvaluator::class ),
				$c->get( UploadQuotaChecker::class ),
				$c->get( TokenService::class ),
				$c->get( ChunkWriter::class ),
				$c->get( FileInspector::class ),
				$c->get( MimeAllowlist::class ),
				$c->get( StorageRegistry::class ),
				$c->get( StorageKeyFactory::class ),
				$c->get( UrlResolver::class ),
				$c->get( ProcessorRegistry::class ),
				$c->get( JobQueueInterface::class )
			)
		);
	}
}
