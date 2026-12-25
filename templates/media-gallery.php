<?php
/**
 * Gallery wrapper for attached comment media. Override in your theme: yourtheme/snapsay/media-gallery.php.
 *
 * @package Snapsay
 *
 * @var array<string, mixed> $args { items_html: string[], count: int }
 */

defined( 'ABSPATH' ) || exit;

$snapsay_items_html = isset( $args['items_html'] ) && is_array( $args['items_html'] ) ? $args['items_html'] : array();
if ( array() === $snapsay_items_html ) {
	return;
}
?>
<div class="snapsay-root snapsay-gallery" data-snapsay-gallery>
	<?php foreach ( $snapsay_items_html as $snapsay_item_html ) : ?>
		<?php echo $snapsay_item_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the item templates. ?>
	<?php endforeach; ?>
</div>
