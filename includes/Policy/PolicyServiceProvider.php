<?php
/**
 * Service provider for the Upload Policy Engine and Free policy providers.
 *
 * @package Snapsay\Policy
 */

declare(strict_types=1);

namespace Snapsay\Policy;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Policy\Providers\CommentsOpenPolicy;
use Snapsay\Policy\Providers\GuestPolicy;
use Snapsay\Policy\Providers\PostTypePolicy;
use Snapsay\Policy\Providers\SettingsPolicy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PolicyServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( UploadPolicyEvaluator::class, static fn(): UploadPolicyEvaluator => new UploadPolicyEvaluator() );

		$container->singleton(
			SettingsPolicy::class,
			static fn( Container $c ): SettingsPolicy => new SettingsPolicy( $c->get( SettingsServiceInterface::class ) )
		);
		$container->singleton(
			PostTypePolicy::class,
			static fn( Container $c ): PostTypePolicy => new PostTypePolicy( $c->get( SettingsServiceInterface::class ) )
		);
		$container->singleton( CommentsOpenPolicy::class, static fn(): CommentsOpenPolicy => new CommentsOpenPolicy() );
		$container->singleton(
			GuestPolicy::class,
			static fn( Container $c ): GuestPolicy => new GuestPolicy( $c->get( SettingsServiceInterface::class ) )
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		/** @var UploadPolicyEvaluator $evaluator */
		$evaluator = $container->get( UploadPolicyEvaluator::class );

		$evaluator->register( $container->get( SettingsPolicy::class ) );
		$evaluator->register( $container->get( PostTypePolicy::class ) );
		$evaluator->register( $container->get( CommentsOpenPolicy::class ) );
		$evaluator->register( $container->get( GuestPolicy::class ) );

		do_action( Hooks::REGISTER_UPLOAD_POLICIES, $evaluator );
	}
}
