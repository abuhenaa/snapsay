<?php
/**
 * Service provider for attachables, claiming, media lifecycle, comment integration, and rendering.
 *
 * @package Snapsay\Attachable
 */

declare(strict_types=1);

namespace Snapsay\Attachable;

use Snapsay\Attachable\Comment\CommentAttachable;
use Snapsay\Attachable\Comment\CommentClaimHandler;
use Snapsay\Attachable\Comment\CommentMediaDisplay;
use Snapsay\Attachable\Comment\CommentRestField;
use Snapsay\Attachable\Comment\CommentStatusListener;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\MediaLifecycleServiceInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Rendering\CommentMediaPrimer;
use Snapsay\Rendering\MediaRenderer;
use Snapsay\Rendering\TemplateLoader;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Upload\GuestIdentity;
use Snapsay\Upload\TokenService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AttachableServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( AttachableRegistry::class, static fn(): AttachableRegistry => new AttachableRegistry() );

		$container->singleton(
			MediaLifecycleService::class,
			static fn( Container $c ): MediaLifecycleService => new MediaLifecycleService(
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( StorageRegistry::class ),
				$c->get( StorageKeyFactory::class ),
				$c->get( AttachableRegistry::class ),
				$c->get( JobQueueInterface::class ),
				$c->get( EventLoggerInterface::class )
			)
		);
		$container->bind( MediaLifecycleServiceInterface::class, MediaLifecycleService::class );

		$container->singleton(
			ClaimService::class,
			static fn( Container $c ): ClaimService => new ClaimService(
				$c->get( MediaRepository::class ),
				$c->get( TokenService::class ),
				$c->get( UploadPolicyEvaluator::class ),
				$c->get( TransactionManagerInterface::class ),
				$c->get( EventLoggerInterface::class ),
				$c->get( MediaLifecycleServiceInterface::class )
			)
		);

		$container->singleton(
			CommentAttachable::class,
			static fn( Container $c ): CommentAttachable => new CommentAttachable(
				$c->get( CapabilityManager::class ),
				$c->get( GuestIdentity::class ),
				$c->get( MediaRepository::class )
			)
		);

		$container->singleton(
			CommentMediaPrimer::class,
			static fn( Container $c ): CommentMediaPrimer => new CommentMediaPrimer(
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class )
			)
		);

		$container->singleton( TemplateLoader::class, static fn(): TemplateLoader => new TemplateLoader( dirname( __DIR__, 2 ) . '/templates' ) );

		$container->singleton(
			MediaRenderer::class,
			static fn( Container $c ): MediaRenderer => new MediaRenderer(
				$c->get( AttachableRegistry::class ),
				$c->get( UrlResolver::class ),
				$c->get( TemplateLoader::class )
			)
		);

		$container->singleton(
			CommentClaimHandler::class,
			static fn( Container $c ): CommentClaimHandler => new CommentClaimHandler(
				$c->get( ClaimService::class ),
				$c->get( CommentAttachable::class ),
				$c->get( GuestIdentity::class ),
				$c->get( SettingsServiceInterface::class ),
				$c->get( CapabilityManager::class )
			)
		);

		$container->singleton(
			CommentStatusListener::class,
			static fn( Container $c ): CommentStatusListener => new CommentStatusListener(
				$c->get( MediaLifecycleServiceInterface::class ),
				$c->get( CommentMediaPrimer::class ),
				$c->get( MediaRepository::class )
			)
		);

		$container->singleton(
			CommentMediaDisplay::class,
			static fn( Container $c ): CommentMediaDisplay => new CommentMediaDisplay(
				$c->get( CommentMediaPrimer::class ),
				$c->get( MediaRenderer::class )
			)
		);

		$container->singleton(
			CommentRestField::class,
			static fn( Container $c ): CommentRestField => new CommentRestField(
				$c->get( CommentMediaPrimer::class ),
				$c->get( MediaRenderer::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		/** @var AttachableRegistry $registry */
		$registry = $container->get( AttachableRegistry::class );
		$registry->register( $container->get( CommentAttachable::class ) );
		do_action( Hooks::REGISTER_ATTACHABLES, $registry );

		$container->get( CommentMediaPrimer::class )->register();
		$container->get( CommentClaimHandler::class )->register();
		$container->get( CommentStatusListener::class )->register();
		$container->get( CommentMediaDisplay::class )->register();
		$container->get( CommentRestField::class )->register();
	}
}
