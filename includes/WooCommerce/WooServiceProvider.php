<?php
/**
 * Isolated WooCommerce service provider (boots only when WooCommerce is active).
 *
 * @package Snapsay\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\WooCommerce;

use Snapsay\Attachable\Comment\CommentMediaDisplay;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Policy\UploadPolicyEvaluator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WooServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			VerifiedOwnerPolicy::class,
			static fn( Container $c ): VerifiedOwnerPolicy => new VerifiedOwnerPolicy( $c->get( SettingsServiceInterface::class ) )
		);

		$container->singleton( ReviewMediaFilter::class, static fn(): ReviewMediaFilter => new ReviewMediaFilter() );

		$container->singleton(
			ReviewIntegration::class,
			static fn( Container $c ): ReviewIntegration => new ReviewIntegration(
				$c->get( CommentMediaDisplay::class ),
				$c->get( ReviewMediaFilter::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		/** @var UploadPolicyEvaluator $evaluator */
		$evaluator = $container->get( UploadPolicyEvaluator::class );
		$evaluator->register( $container->get( VerifiedOwnerPolicy::class ) );

		/** @var ReviewIntegration $reviews */
		$reviews = $container->get( ReviewIntegration::class );
		$reviews->register();
	}
}
