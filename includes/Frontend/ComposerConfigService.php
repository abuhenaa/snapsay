<?php
/**
 * Determines composer eligibility for a post and supplies cache-safe shell attributes & i18n strings.
 *
 * Logged-out HTML never receives a nonce, guest cookie, or user-specific data (100% page-cache safe).
 *
 * @package Snapsay\Frontend
 */

declare(strict_types=1);

namespace Snapsay\Frontend;

use Snapsay\Contracts\SettingsServiceInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComposerConfigService {

	/**
	 * Constructor.
	 *
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * Whether the static composer shell should render on the given post/product.
	 *
	 * @param int $post_id Target post ID.
	 * @return bool
	 */
	public function is_enabled_for_post( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return false;
		}

		$enabled_types = $this->settings->get( 'enabled_post_types', array( 'post', 'page', 'product' ) );
		if ( ! is_array( $enabled_types ) || ! in_array( $post->post_type, $enabled_types, true ) ) {
			return false;
		}

		if ( ! comments_open( $post_id ) ) {
			return false;
		}

		$kinds = $this->enabled_kinds();

		return $kinds['image'] || $kinds['audio'] || $kinds['video'];
	}

	/**
	 * Return which top-level capture kinds are enabled in plugin settings.
	 *
	 * @return array{image: bool, audio: bool, video: bool}
	 */
	public function enabled_kinds(): array {
		$all = $this->settings->all();

		return array(
			'image' => (bool) ( $all['enable_images'] ?? true ),
			'audio' => (bool) ( $all['enable_audio_upload'] ?? true ) || (bool) ( $all['enable_audio_record'] ?? true ),
			'video' => (bool) ( $all['enable_video_upload'] ?? true ) || (bool) ( $all['enable_video_record'] ?? true ),
		);
	}

	/**
	 * Build cache-safe HTML data attributes for the static composer shell.
	 *
	 * @param string $context_type Context type ('post').
	 * @param int    $context_id   Context ID.
	 * @return array<string, string>
	 */
	public function shell_attributes( string $context_type, int $context_id ): array {
		$attrs = array(
			'data-snapsay-context-type' => $context_type,
			'data-snapsay-context-id'   => (string) $context_id,
			'data-snapsay-rest-url'     => untrailingslashit( rest_url( 'snapsay/v1' ) ),
			'data-snapsay-ajax-url'     => admin_url( 'admin-ajax.php' ),
		);

		// Emit wp_rest nonce ONLY for authenticated users (logged-out HTML stays 100% cacheable).
		if ( is_user_logged_in() ) {
			$attrs['data-snapsay-rest-nonce'] = wp_create_nonce( 'wp_rest' );
		}

		return $attrs;
	}

	/**
	 * Return localized UI strings for the Preact composer and public player.
	 *
	 * @return array<string, string>
	 */
	public function localized_strings(): array {
		return array(
			'photo'                  => __( 'Photo', 'snapsay' ),
			'voice'                  => __( 'Voice', 'snapsay' ),
			'video'                  => __( 'Video', 'snapsay' ),
			'uploadAudio'            => __( 'or upload audio', 'snapsay' ),
			'uploadVideo'            => __( 'or upload video', 'snapsay' ),
			'record'                 => __( 'Record', 'snapsay' ),
			'stop'                   => __( 'Stop', 'snapsay' ),
			'pause'                  => __( 'Pause', 'snapsay' ),
			'resume'                 => __( 'Resume', 'snapsay' ),
			'cancel'                 => __( 'Cancel', 'snapsay' ),
			'useRecording'           => __( 'Attach recording', 'snapsay' ),
			'reRecord'               => __( 'Re-record', 'snapsay' ),
			'discard'                => __( 'Discard', 'snapsay' ),
			'flipCamera'             => __( 'Flip camera', 'snapsay' ),
			'addAltText'             => __( 'Add alt text', 'snapsay' ),
			'saveAltText'            => __( 'Save', 'snapsay' ),
			'altPlaceholder'         => __( 'Describe this photo…', 'snapsay' ),
			'remove'                 => __( 'Remove attachment', 'snapsay' ),
			'moveLeft'               => __( 'Move earlier', 'snapsay' ),
			'moveRight'              => __( 'Move later', 'snapsay' ),
			'retry'                  => __( 'Retry upload', 'snapsay' ),
			'uploadFromDevice'       => __( 'Upload from device', 'snapsay' ),
			'permissionBlocked'      => __( 'Microphone or camera access was blocked. Allow permission in your browser address bar, or upload a file from your device instead.', 'snapsay' ),
			'deviceNotFound'         => __( 'No microphone or camera was found. You can upload a file from your device instead.', 'snapsay' ),
			'recordingLimitReached'  => __( '1 voice or video clip per comment — remove the current clip to replace it.', 'snapsay' ),
			'photoLimitReached'      => __( 'Maximum number of photos attached.', 'snapsay' ),
			'finishingUpload'        => __( 'Finishing upload…', 'snapsay' ),
			'finishRecordingFirst'   => __( 'Please finish or cancel your recording before submitting.', 'snapsay' ),
			'consentRequired'        => __( 'Please accept the attachment consent checkbox before submitting.', 'snapsay' ),
			'connectionLost'         => __( 'Connection lost — retry upload.', 'snapsay' ),
			'recordingStarted'       => __( 'Recording started.', 'snapsay' ),
			'recordingStopped'       => __( 'Recording stopped.', 'snapsay' ),
			'tenSecondsRemaining'    => __( '10 seconds remaining.', 'snapsay' ),
			'uploadComplete'         => __( 'Upload complete.', 'snapsay' ),
			'closeLightbox'          => __( 'Close image preview', 'snapsay' ),
			'previousImage'          => __( 'Previous image', 'snapsay' ),
			'nextImage'              => __( 'Next image', 'snapsay' ),
			'play'                   => __( 'Play', 'snapsay' ),
			'pauseAudio'             => __( 'Pause', 'snapsay' ),
			'playbackSpeed'          => __( 'Playback speed', 'snapsay' ),
			'audioProgress'          => __( 'Audio playback position', 'snapsay' ),
			'unsupportedVideoFormat' => __( 'This video format is not supported by your browser.', 'snapsay' ),
			'downloadVideo'          => __( 'Download video', 'snapsay' ),
		);
	}
}
