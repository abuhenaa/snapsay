<?php
/**
 * Single audio (voice) item with a pre-rendered SVG waveform and zero audio bytes loaded until play.
 * Override in your theme: yourtheme/snapsay/media-item-audio.php.
 *
 * @package Snapsay
 *
 * @var array<string, mixed> $args { item: array }
 */

defined( 'ABSPATH' ) || exit;

$snapsay_item  = isset( $args['item'] ) && is_array( $args['item'] ) ? $args['item'] : array();
$snapsay_state = isset( $snapsay_item['state'] ) ? (string) $snapsay_item['state'] : 'public';
$snapsay_peaks = isset( $snapsay_item['waveform_peaks'] ) && is_array( $snapsay_item['waveform_peaks'] ) ? array_values( $snapsay_item['waveform_peaks'] ) : array();
$snapsay_secs  = isset( $snapsay_item['duration_ms'] ) ? (int) round( absint( $snapsay_item['duration_ms'] ) / 1000 ) : 0;
$snapsay_label = sprintf( '%d:%02d', intdiv( $snapsay_secs, 60 ), $snapsay_secs % 60 );
?>
<div class="snapsay-item snapsay-item--audio" data-snapsay-kind="audio" data-snapsay-state="<?php echo esc_attr( $snapsay_state ); ?>">
	<?php if ( array() !== $snapsay_peaks ) : ?>
		<svg class="snapsay-waveform" viewBox="0 0 <?php echo esc_attr( (string) ( count( $snapsay_peaks ) * 3 ) ); ?> 32" preserveAspectRatio="none" aria-hidden="true" focusable="false">
			<?php foreach ( $snapsay_peaks as $snapsay_i => $snapsay_peak ) : ?>
				<?php $snapsay_bar = max( 2, (int) round( ( min( 100, max( 0, (int) $snapsay_peak ) ) / 100 ) * 32 ) ); ?>
				<rect x="<?php echo esc_attr( (string) ( $snapsay_i * 3 ) ); ?>" y="<?php echo esc_attr( (string) ( ( 32 - $snapsay_bar ) / 2 ) ); ?>" width="2" height="<?php echo esc_attr( (string) $snapsay_bar ); ?>" rx="1" fill="currentColor" />
			<?php endforeach; ?>
		</svg>
	<?php endif; ?>
	<audio controls preload="none" src="<?php echo esc_url( (string) ( $snapsay_item['url'] ?? '' ) ); ?>">
		<a href="<?php echo esc_url( (string) ( $snapsay_item['url'] ?? '' ) ); ?>"><?php esc_html_e( 'Download audio', 'snapsay' ); ?></a>
	</audio>
	<?php if ( $snapsay_secs > 0 ) : ?>
		<span class="snapsay-duration"><?php echo esc_html( $snapsay_label ); ?></span>
	<?php endif; ?>
	<?php if ( 'public' !== $snapsay_state ) : ?>
		<span class="snapsay-badge"><?php echo 'hidden' === $snapsay_state ? esc_html__( 'Hidden', 'snapsay' ) : esc_html__( 'Pending moderation', 'snapsay' ); ?></span>
	<?php endif; ?>
	<?php do_action( \Snapsay\Core\Hooks::AFTER_MEDIA_ITEM, $snapsay_item ); ?>
</div>
