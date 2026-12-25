<?php
/**
 * Single image item. Override in your theme: yourtheme/snapsay/media-item-image.php.
 *
 * @package Snapsay
 *
 * @var array<string, mixed> $args { item: array }
 */

defined( 'ABSPATH' ) || exit;

$snapsay_item  = isset( $args['item'] ) && is_array( $args['item'] ) ? $args['item'] : array();
$snapsay_state = isset( $snapsay_item['state'] ) ? (string) $snapsay_item['state'] : 'public';
$snapsay_w     = isset( $snapsay_item['width'] ) ? absint( $snapsay_item['width'] ) : 0;
$snapsay_h     = isset( $snapsay_item['height'] ) ? absint( $snapsay_item['height'] ) : 0;
?>
<figure class="snapsay-item snapsay-item--image" data-snapsay-kind="image" data-snapsay-state="<?php echo esc_attr( $snapsay_state ); ?>">
	<a class="snapsay-image-link" href="<?php echo esc_url( (string) ( $snapsay_item['url'] ?? '' ) ); ?>" data-snapsay-lightbox>
		<img
			src="<?php echo esc_url( (string) ( $snapsay_item['src'] ?? '' ) ); ?>"
			alt="<?php echo esc_attr( (string) ( $snapsay_item['alt_text'] ?? '' ) ); ?>"
			<?php if ( $snapsay_w > 0 && $snapsay_h > 0 ) : ?>
				width="<?php echo esc_attr( (string) $snapsay_w ); ?>"
				height="<?php echo esc_attr( (string) $snapsay_h ); ?>"
			<?php endif; ?>
			loading="lazy"
			decoding="async"
		/>
	</a>
	<?php if ( 'public' !== $snapsay_state ) : ?>
		<figcaption class="snapsay-badge">
			<?php echo 'hidden' === $snapsay_state ? esc_html__( 'Hidden', 'snapsay' ) : esc_html__( 'Pending moderation', 'snapsay' ); ?>
		</figcaption>
	<?php endif; ?>
</figure>
