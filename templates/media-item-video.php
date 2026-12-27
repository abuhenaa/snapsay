<?php
/**
 * Single video item; preload="none" so no video bytes load before the visitor presses play.
 * Override in your theme: yourtheme/snapsay/media-item-video.php.
 *
 * @package Snapsay
 *
 * @var array<string, mixed> $args { item: array }
 */

defined( 'ABSPATH' ) || exit;

$snapsay_item          = isset( $args['item'] ) && is_array( $args['item'] ) ? $args['item'] : array();
$snapsay_state         = isset( $snapsay_item['state'] ) ? (string) $snapsay_item['state'] : 'public';
$snapsay_w             = isset( $snapsay_item['width'] ) ? absint( $snapsay_item['width'] ) : 0;
$snapsay_h             = isset( $snapsay_item['height'] ) ? absint( $snapsay_item['height'] ) : 0;
$snapsay_thumb         = isset( $snapsay_item['thumb_url'] ) && is_string( $snapsay_item['thumb_url'] ) ? $snapsay_item['thumb_url'] : '';
$snapsay_captions_url  = isset( $snapsay_item['captions_url'] ) && is_string( $snapsay_item['captions_url'] ) ? $snapsay_item['captions_url'] : '';
$snapsay_captions_lang = isset( $snapsay_item['captions_lang'] ) && is_string( $snapsay_item['captions_lang'] ) ? $snapsay_item['captions_lang'] : 'en';
?>
<div class="snapsay-item snapsay-item--video" data-snapsay-kind="video" data-snapsay-state="<?php echo esc_attr( $snapsay_state ); ?>">
	<video
		controls
		playsinline
		preload="none"
		<?php if ( '' !== $snapsay_thumb ) : ?>
			poster="<?php echo esc_url( $snapsay_thumb ); ?>"
		<?php endif; ?>
		<?php if ( $snapsay_w > 0 && $snapsay_h > 0 ) : ?>
			width="<?php echo esc_attr( (string) $snapsay_w ); ?>"
			height="<?php echo esc_attr( (string) $snapsay_h ); ?>"
		<?php endif; ?>
	>
		<source src="<?php echo esc_url( (string) ( $snapsay_item['url'] ?? '' ) ); ?>" type="<?php echo esc_attr( (string) ( $snapsay_item['mime_type'] ?? '' ) ); ?>" />
		<?php if ( '' !== $snapsay_captions_url ) : ?>
			<track kind="captions" src="<?php echo esc_url( $snapsay_captions_url ); ?>" srclang="<?php echo esc_attr( $snapsay_captions_lang ); ?>" label="<?php echo esc_attr( strtoupper( $snapsay_captions_lang ) ); ?>" />
		<?php endif; ?>
		<a href="<?php echo esc_url( (string) ( $snapsay_item['url'] ?? '' ) ); ?>"><?php esc_html_e( 'Download video', 'snapsay' ); ?></a>
	</video>
	<?php if ( 'public' !== $snapsay_state ) : ?>
		<span class="snapsay-badge"><?php echo 'hidden' === $snapsay_state ? esc_html__( 'Hidden', 'snapsay' ) : esc_html__( 'Pending moderation', 'snapsay' ); ?></span>
	<?php endif; ?>
	<?php do_action( \Snapsay\Core\Hooks::AFTER_MEDIA_ITEM, $snapsay_item ); ?>
</div>
