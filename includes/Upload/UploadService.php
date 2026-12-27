<?php
/**
 * Two-phase resumable upload orchestration service (config, sessions, chunks, CAS complete, staged edits).
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\PresignedUploadStorageInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\InvalidTokenException;
use Snapsay\Core\Exceptions\MediaNotFoundException;
use Snapsay\Core\Exceptions\PolicyDeniedException;
use Snapsay\Core\Exceptions\UnsupportedCapabilityException;
use Snapsay\Core\Hooks;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Inspection\DTO\InspectionResult;
use Snapsay\Inspection\FileInspector;
use Snapsay\Inspection\MimeAllowlist;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Queue\Jobs\GenerateVariantsJob;
use Snapsay\Storage\DTO\MultipartUpload;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UploadService {

	public const SESSION_TTL          = 3600; // 1 hour sliding TTL.
	public const SESSION_HARD_CAP_TTL = 7200; // 2 hours absolute max from creation.
	private const MIN_CHUNK_BYTES     = 262144; // 256 KB floor.
	private const MAX_CHUNK_BYTES     = 1048576; // 1 MB ceiling for local chunked uploads.
	private const MAX_ALT_TEXT_LENGTH = 500;

	/**
	 * Constructor.
	 *
	 * @param UploadSessionRepository     $sessions   Upload session repository.
	 * @param MediaRepository             $media      Media repository.
	 * @param VariantRepository           $variants   Variant repository.
	 * @param TransactionManagerInterface $tx         Transaction manager.
	 * @param EventLoggerInterface        $events     Audit event logger.
	 * @param SettingsServiceInterface    $settings   Settings service.
	 * @param UploadPolicyEvaluator       $policy     Policy evaluator.
	 * @param UploadQuotaChecker          $quotas     Quota enforcer.
	 * @param TokenService                $tokens     HMAC token service.
	 * @param ChunkWriter                 $chunks     Chunk file writer.
	 * @param FileInspector               $inspector  File inspection pipeline.
	 * @param MimeAllowlist               $allowlist  MIME allowlist.
	 * @param StorageRegistry             $storage    Storage driver registry.
	 * @param StorageKeyFactory           $keys       Storage key factory.
	 * @param UrlResolver                 $urls       Delivery URL resolver.
	 * @param ProcessorRegistry           $processors Variant processor registry.
	 * @param JobQueueInterface           $queue      Background job queue.
	 */
	public function __construct(
		private readonly UploadSessionRepository $sessions,
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly TransactionManagerInterface $tx,
		private readonly EventLoggerInterface $events,
		private readonly SettingsServiceInterface $settings,
		private readonly UploadPolicyEvaluator $policy,
		private readonly UploadQuotaChecker $quotas,
		private readonly TokenService $tokens,
		private readonly ChunkWriter $chunks,
		private readonly FileInspector $inspector,
		private readonly MimeAllowlist $allowlist,
		private readonly StorageRegistry $storage,
		private readonly StorageKeyFactory $keys,
		private readonly UrlResolver $urls,
		private readonly ProcessorRegistry $processors,
		private readonly JobQueueInterface $queue
	) {}

	/**
	 * Compute safe chunk size (256 KB .. 1 MB) from server PHP ini upload caps.
	 *
	 * @return int
	 */
	public function compute_safe_chunk_size(): int {
		$upload_max = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post_max   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$caps       = array_filter( array( $upload_max, $post_max ), static fn( int $v ): bool => $v > 0 );
		$php_cap    = array() !== $caps ? min( $caps ) : 8388608;

		return max( self::MIN_CHUNK_BYTES, min( self::MAX_CHUNK_BYTES, (int) floor( $php_cap * 0.75 ) ) );
	}

	/**
	 * Build dynamic composer configuration payload (GET /composer/config).
	 *
	 * Returns enabled=false with a calm denied_reason when policy denies upload.
	 *
	 * @param string        $context_type Context type ('post').
	 * @param int           $context_id   Context ID.
	 * @param OwnerIdentity $owner        Resolved owner identity.
	 * @return array<string, mixed>
	 */
	public function build_composer_config( string $context_type, int $context_id, OwnerIdentity $owner ): array {
		$ctx      = new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, null, null, null, 'config' );
		$decision = $this->policy->evaluate( $ctx );

		if ( $decision->is_denied() ) {
			return array(
				'enabled'             => false,
				'denied_reason'       => array(
					'code'    => $decision->deny_code ?? 'snapsay_policy_denied',
					'message' => $decision->deny_message ?? __( 'Media uploads are not allowed here.', 'snapsay' ),
				),
				'upload_ticket'       => null,
				'allow_media_only'    => false,
				'requires_moderation' => false,
				'consent_text'        => null,
				'strategy'            => 'chunked',
				'chunk_size'          => $this->compute_safe_chunk_size(),
				'limits'              => null,
			);
		}

		$limits           = $decision->limits ?? new MediaLimits();
		$driver           = $this->storage->active();
		$strategy_by_kind = array(
			'image' => $this->uses_presigned_for_kind( $driver, 'image' ) ? 'presigned' : 'chunked',
			'audio' => $this->uses_presigned_for_kind( $driver, 'audio' ) ? 'presigned' : 'chunked',
			'video' => $this->uses_presigned_for_kind( $driver, 'video' ) ? 'presigned' : 'chunked',
		);
		$strategy         = in_array( 'presigned', $strategy_by_kind, true ) ? 'presigned' : 'chunked';

		$consent = trim( (string) $this->settings->get( 'consent_text', '' ) );
		$mimes   = $this->allowlist->all();

		$config = array(
			'enabled'             => true,
			'denied_reason'       => null,
			'upload_ticket'       => $this->tokens->create_upload_ticket( $context_type, $context_id, $owner->binding_key() ),
			'allow_media_only'    => (bool) $this->settings->get( 'allow_media_only_comments', true ),
			'requires_moderation' => $decision->force_moderation,
			'consent_text'        => '' !== $consent ? $consent : null,
			'strategy'            => $strategy,
			'strategy_by_kind'    => $strategy_by_kind,
			'chunk_size'          => 'presigned' === $strategy ? 5242880 : $this->compute_safe_chunk_size(),
			'limits'              => array(
				'max_total_items'            => $limits->max_total_items,
				'max_recordings_per_comment' => $limits->max_recordings_per_comment,
				'image'                      => array(
					'enabled'   => $limits->image_enabled,
					'max_count' => $limits->max_images,
					'max_bytes' => $limits->max_image_bytes,
					'accept'    => $mimes['image'] ?? array(),
				),
				'audio'                      => array(
					'enabled'         => $limits->audio_enabled,
					'allow_upload'    => $limits->allow_audio_upload,
					'allow_record'    => $limits->allow_audio_record,
					'max_count'       => $limits->max_recordings_per_comment,
					'max_bytes'       => $limits->max_audio_bytes,
					'max_duration_ms' => $limits->max_audio_duration_ms,
					'accept'          => $mimes['audio'] ?? array(),
				),
				'video'                      => array(
					'enabled'         => $limits->video_enabled,
					'allow_upload'    => $limits->allow_video_upload,
					'allow_record'    => $limits->allow_video_record,
					'max_count'       => $limits->max_recordings_per_comment,
					'max_bytes'       => $limits->max_video_bytes,
					'max_duration_ms' => $limits->max_video_duration_ms,
					'accept'          => $mimes['video'] ?? array(),
				),
			),
		);

		$filtered = apply_filters( Hooks::COMPOSER_CONFIG, $config, $context_type, $context_id, $owner );

		return is_array( $filtered ) ? $filtered : $config;
	}

	/**
	 * Create a new chunked or presigned upload session (POST /uploads/sessions).
	 *
	 * @param array<string, mixed> $params  Validated request parameters.
	 * @param OwnerIdentity        $owner   Requesting owner identity.
	 * @param string               $ip_hash Salted IP HMAC hash.
	 * @return array<string, mixed>
	 *
	 * @throws InvalidTokenException     On invalid upload_ticket.
	 * @throws DomainValidationException On invalid payload or limit exceeded.
	 * @throws PolicyDeniedException     On policy denial.
	 */
	public function create_session( array $params, OwnerIdentity $owner, string $ip_hash ): array {
		$ticket        = (string) ( $params['upload_ticket'] ?? '' );
		$context_type  = (string) ( $params['context_type'] ?? 'post' );
		$context_id    = (int) ( $params['context_id'] ?? 0 );
		$kind          = (string) ( $params['kind'] ?? '' );
		$source        = (string) ( $params['source'] ?? 'upload' );
		$declared_mime = sanitize_text_field( (string) ( $params['declared_mime'] ?? '' ) );
		$declared_size = (int) ( $params['declared_size'] ?? 0 );
		$duration_ms   = isset( $params['declared_duration_ms'] ) && is_numeric( $params['declared_duration_ms'] )
			? (int) $params['declared_duration_ms']
			: null;

		$this->tokens->verify_upload_ticket( $ticket, $context_type, $context_id, $owner->binding_key() );

		if ( ! in_array( $kind, array( 'image', 'audio', 'video' ), true ) ) {
			throw new DomainValidationException( 'snapsay_invalid_kind', esc_html__( 'Invalid media kind.', 'snapsay' ), 400 );
		}
		if ( ! in_array( $source, array( 'upload', 'recording' ), true ) ) {
			throw new DomainValidationException( 'snapsay_invalid_source', esc_html__( 'Invalid media source.', 'snapsay' ), 400 );
		}
		if ( $declared_size <= 0 ) {
			throw new DomainValidationException( 'snapsay_empty_file', esc_html__( 'File size must be greater than zero.', 'snapsay' ), 422 );
		}
		if ( '' === $declared_mime ) {
			$declared_mime = 'application/octet-stream';
		}

		$ctx      = new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, $kind, $declared_size, $duration_ms, 'session', $source );
		$decision = $this->policy->evaluate( $ctx );
		$this->assert_policy_allows( $decision );

		$this->quotas->assert_within_quotas( $owner, $ip_hash, $declared_size );

		$driver             = $this->storage->active();
		$session_uuid       = wp_generate_uuid4();
		$raw_session_token  = $this->tokens->generate_session_token();
		$token_hash         = $this->tokens->hash_session_token( $raw_session_token );
		$expires_at_utc     = gmdate( 'Y-m-d H:i:s', time() + self::SESSION_TTL );
		$external_upload_id = null;

		if ( $this->uses_presigned_for_kind( $driver, $kind ) && $driver instanceof PresignedUploadStorageInterface ) {
			$strategy           = 'presigned';
			$temp_key           = 'tmp/' . strtolower( $session_uuid ) . '.part';
			$multipart          = $driver->begin_multipart( $temp_key, $declared_mime );
			$chunk_size         = max( self::MIN_CHUNK_BYTES, $multipart->part_size );
			$external_upload_id = $multipart->external_upload_id;
		} else {
			$strategy   = 'chunked';
			$temp_key   = $this->chunks->temp_key_for( $session_uuid );
			$chunk_size = $this->compute_safe_chunk_size();
		}

		$session = $this->sessions->create(
			array(
				'uuid'               => $session_uuid,
				'token_hash'         => $token_hash,
				'strategy'           => $strategy,
				'storage_driver'     => $driver->id(),
				'temp_key'           => $temp_key,
				'external_upload_id' => $external_upload_id,
				'owner_user_id'      => $owner->user_id,
				'owner_guest_hash'   => $owner->guest_hash,
				'ip_hash'            => $ip_hash,
				'context_type'       => $context_type,
				'context_id'         => $context_id,
				'kind'               => $kind,
				'source'             => $source,
				'declared_mime'      => substr( $declared_mime, 0, 100 ),
				'declared_size'      => $declared_size,
				'chunk_size'         => $chunk_size,
				'expires_at'         => $expires_at_utc,
			)
		);

		$this->events->log(
			'upload_session',
			(int) $session['id'],
			'session_created',
			$owner->user_id > 0 ? 'user' : 'guest',
			$owner->user_id,
			array(
				'kind'          => $kind,
				'source'        => $source,
				'declared_size' => $declared_size,
				'strategy'      => $strategy,
			)
		);

		$response = array(
			'session_uuid'   => $session_uuid,
			'session_token'  => $raw_session_token,
			'strategy'       => $strategy,
			'chunk_size'     => $chunk_size,
			'received_bytes' => 0,
			'expires_at'     => $this->format_iso8601( $expires_at_utc ),
		);

		if ( 'presigned' === $strategy ) {
			$response['parts_endpoint'] = rest_url( sprintf( 'snapsay/v1/uploads/sessions/%s/parts', rawurlencode( $session_uuid ) ) );
		}

		return $response;
	}

	/**
	 * Fetch upload session status & resume offset (GET /uploads/sessions/{uuid}).
	 *
	 * @param string        $uuid          Session UUID.
	 * @param string        $session_token Presented X-Snapsay-Session-Token.
	 * @param OwnerIdentity $owner         Requesting owner identity.
	 * @return array<string, mixed>
	 */
	public function get_session_status( string $uuid, string $session_token, OwnerIdentity $owner ): array {
		$session = $this->authenticate_session( $uuid, $session_token, $owner );

		return array(
			'session_uuid'   => (string) $session['uuid'],
			'status'         => (string) $session['status'],
			'strategy'       => (string) $session['strategy'],
			'received_bytes' => (int) $session['received_bytes'],
			'declared_size'  => (int) $session['declared_size'],
			'chunk_size'     => (int) $session['chunk_size'],
			'expires_at'     => $this->format_iso8601( (string) $session['expires_at'] ),
		);
	}

	/**
	 * Sign multipart upload part URLs for presigned cloud sessions (POST /uploads/sessions/{uuid}/parts).
	 *
	 * @param string             $uuid          Session UUID.
	 * @param string             $session_token Presented X-Snapsay-Session-Token.
	 * @param OwnerIdentity      $owner         Requesting owner identity.
	 * @param array<int, int>    $part_numbers  Requested 1-based part numbers.
	 * @return array{parts: array<int, array{part_number: int, url: string}>}
	 *
	 * @throws UnsupportedCapabilityException When driver does not support presigned uploads.
	 * @throws DomainValidationException      When session is not open or part numbers are invalid.
	 */
	public function sign_presigned_parts(
		string $uuid,
		string $session_token,
		OwnerIdentity $owner,
		array $part_numbers
	): array {
		$session = $this->authenticate_session( $uuid, $session_token, $owner );
		$this->assert_session_open( $session );

		if ( 'presigned' !== (string) $session['strategy'] ) {
			throw new UnsupportedCapabilityException( esc_html__( 'This upload session does not use presigned cloud parts.', 'snapsay' ) );
		}

		$driver = $this->storage->get( (string) $session['storage_driver'] );
		if ( ! $driver instanceof PresignedUploadStorageInterface || ! $driver->capabilities()->presigned_uploads ) {
			throw new UnsupportedCapabilityException( esc_html__( 'Active storage driver does not support presigned uploads.', 'snapsay' ) );
		}

		$clean_parts = array_values( array_unique( array_filter( array_map( 'intval', $part_numbers ), static fn( int $n ): bool => $n >= 1 && $n <= 10000 ) ) );
		if ( array() === $clean_parts || count( $clean_parts ) > 50 ) {
			throw new DomainValidationException( 'snapsay_invalid_parts', esc_html__( 'Provide between 1 and 50 valid part numbers.', 'snapsay' ), 400 );
		}

		$upload = new MultipartUpload(
			temp_key: (string) $session['temp_key'],
			external_upload_id: (string) ( $session['external_upload_id'] ?? '' ),
			part_size: (int) $session['chunk_size']
		);

		$signed = array();
		foreach ( $clean_parts as $part_number ) {
			$signed[] = array(
				'part_number' => $part_number,
				'url'         => $driver->sign_part( $upload, $part_number, 900 ),
			);
		}

		return array( 'parts' => $signed );
	}

	/**
	 * Append a binary chunk to an open chunked upload session (PUT or POST /chunks).
	 *
	 * @param string        $uuid            Session UUID.
	 * @param string        $session_token   Presented X-Snapsay-Session-Token.
	 * @param OwnerIdentity $owner           Requesting owner identity.
	 * @param int           $offset          Byte offset from Upload-Offset header or offset field.
	 * @param string        $binary_data     Raw chunk bytes.
	 * @param string|null   $expected_sha256 Optional SHA-256 hex digest of chunk.
	 * @return array<string, mixed>
	 *
	 * @throws DomainValidationException On offset mismatch, oversize chunk, or closed session.
	 */
	public function append_chunk(
		string $uuid,
		string $session_token,
		OwnerIdentity $owner,
		int $offset,
		string $binary_data,
		?string $expected_sha256 = null
	): array {
		$session = $this->authenticate_session( $uuid, $session_token, $owner );
		$this->assert_session_open( $session );

		if ( 'chunked' !== (string) $session['strategy'] ) {
			throw new DomainValidationException( 'snapsay_invalid_strategy', esc_html__( 'Session expects presigned cloud parts.', 'snapsay' ), 400 );
		}

		$len           = strlen( $binary_data );
		$chunk_size    = (int) $session['chunk_size'];
		$declared_size = (int) $session['declared_size'];

		if ( $offset < 0 || $len <= 0 ) {
			throw new DomainValidationException( 'snapsay_invalid_chunk', esc_html__( 'Chunk offset and length must be valid.', 'snapsay' ), 400 );
		}

		if ( $len > $chunk_size ) {
			throw new DomainValidationException(
				'snapsay_chunk_too_large',
				esc_html__( 'Chunk exceeds negotiated chunk size.', 'snapsay' ),
				422,
				array( 'max_chunk_bytes' => absint( $chunk_size ) )
			);
		}

		if ( ( $offset + $len ) > $declared_size ) {
			throw new DomainValidationException(
				'snapsay_chunk_overflow',
				esc_html__( 'Chunk exceeds declared file size.', 'snapsay' ),
				422,
				array( 'declared_size' => absint( $declared_size ) )
			);
		}

		// Anti-slowloris guard: non-final chunks on files > 256 KB must meet the minimum chunk floor.
		$is_final_chunk = ( $offset + $len ) === $declared_size;
		$min_floor      = min( self::MIN_CHUNK_BYTES, $chunk_size );
		if ( ! $is_final_chunk && $declared_size > self::MIN_CHUNK_BYTES && $len < $min_floor ) {
			throw new DomainValidationException(
				'snapsay_chunk_too_small',
				esc_html__( 'Non-final upload chunk is smaller than the minimum chunk size.', 'snapsay' ),
				422,
				array( 'min_chunk_bytes' => absint( $min_floor ) )
			);
		}

		$new_received = $this->chunks->append( (string) $session['temp_key'], $offset, $binary_data, $expected_sha256 );

		$created_ts  = strtotime( (string) $session['created_at'] . ' UTC' );
		$created_ts  = false !== $created_ts ? $created_ts : time();
		$hard_cap    = $created_ts + self::SESSION_HARD_CAP_TTL;
		$new_exp_ts  = min( $hard_cap, time() + self::SESSION_TTL );
		$new_expires = gmdate( 'Y-m-d H:i:s', $new_exp_ts );

		$this->sessions->update_progress( (int) $session['id'], $new_received, $new_expires );

		return array(
			'received_bytes'  => $new_received,
			'declared_size'   => $declared_size,
			'remaining_bytes' => max( 0, $declared_size - $new_received ),
			'expires_at'      => $this->format_iso8601( $new_expires ),
		);
	}

	/**
	 * Finalize an upload session via atomic CAS, full 5-gate inspection, Private Zone write, and staging.
	 *
	 * @param string               $uuid          Session UUID.
	 * @param string               $session_token Presented X-Snapsay-Session-Token.
	 * @param OwnerIdentity        $owner         Requesting owner identity.
	 * @param array<string, mixed> $body          Optional alt_text, waveform_peaks, parts.
	 * @return array<string, mixed>
	 *
	 * @throws DomainValidationException On CAS failure (409), inspection failure (422), or policy denial.
	 */
	public function complete_session(
		string $uuid,
		string $session_token,
		OwnerIdentity $owner,
		array $body = array()
	): array {
		$session    = $this->authenticate_session( $uuid, $session_token, $owner );
		$session_id = (int) $session['id'];
		$strategy   = (string) $session['strategy'];
		$driver     = $this->storage->get( (string) $session['storage_driver'] );

		if ( 'presigned' === $strategy ) {
			$this->assert_session_open( $session );
			// For presigned uploads, client uploaded directly to cloud; mark received_bytes before CAS lock.
			$this->sessions->update_progress( $session_id, (int) $session['declared_size'], (string) $session['expires_at'] );
		}

		// Atomic CAS: open -> completing (prevents double-complete race conditions).
		if ( ! $this->sessions->acquire_completion_lock( $session_id ) ) {
			throw new DomainValidationException(
				'snapsay_session_not_completable',
				esc_html__( 'Upload session is incomplete, expired, or already being finalized.', 'snapsay' ),
				409
			);
		}

		$kind            = (string) $session['kind'];
		$source          = (string) $session['source'];
		$context_type    = (string) $session['context_type'];
		$context_id      = (int) $session['context_id'];
		$temp_key        = (string) $session['temp_key'];
		$local_temp_path = null;
		$sanitized_path  = null;
		$stored_key      = null;

		try {
			// Evaluate policy limits to obtain max_bytes and max_duration_ms ceiling for inspection.
			$pre_ctx      = new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, $kind, (int) $session['declared_size'], null, 'complete', $source );
			$pre_decision = $this->policy->evaluate( $pre_ctx );
			$this->assert_policy_allows( $pre_decision );
			$limits = $pre_decision->limits ?? new MediaLimits();

			$media_uuid     = wp_generate_uuid4();
			$already_stored = false;
			$inspected      = null;

			if ( 'presigned' === $strategy ) {
				if ( ! $driver instanceof PresignedUploadStorageInterface ) {
					throw new UnsupportedCapabilityException( esc_html__( 'Storage driver does not support presigned uploads.', 'snapsay' ) );
				}
				$parts  = isset( $body['parts'] ) && is_array( $body['parts'] ) ? $body['parts'] : array();
				$upload = new MultipartUpload( $temp_key, (string) ( $session['external_upload_id'] ?? '' ), (int) $session['chunk_size'] );
				$driver->complete_multipart( $upload, $parts );

				// Allow Pro cloud drivers to perform Range header probing + server-side CopyObject without full PHP download.
				$remote_result = apply_filters(
					Hooks::PRESIGNED_INSPECT_AND_STORE,
					null,
					$driver,
					$temp_key,
					$media_uuid,
					$kind,
					$limits,
					$session,
					$this->keys
				);

				if ( $remote_result instanceof InspectionResult ) {
					$inspected      = $remote_result;
					$already_stored = '' === $inspected->path;
				} else {
					$local_temp_path = $driver->download_to_temp( $temp_key );
				}
			} else {
				$local_temp_path = $this->chunks->resolve_path( $temp_key );
			}

			if ( ! $inspected instanceof InspectionResult ) {
				// 5-gate inspection pipeline: size, magic bytes + finfo, image re-encode / getID3, SHA-256.
				$inspected      = $this->inspector->inspect(
					(string) $local_temp_path,
					$kind,
					$limits->max_bytes_for( $kind ),
					$limits->max_duration_for( $kind )
				);
				$sanitized_path = $inspected->path;
			}

			// Re-evaluate policy on server-measured size & duration.
			$post_ctx      = new UploadContext( $owner->user_id, $owner->guest_hash, $context_type, $context_id, $kind, $inspected->size_bytes, $inspected->duration_ms, 'complete', $source );
			$post_decision = $this->policy->evaluate( $post_ctx );
			$this->assert_policy_allows( $post_decision );

			$stored_key = $this->keys->make( $media_uuid, 'original', $inspected->file_ext );
			if ( ! $already_stored ) {
				$driver->put_file( $stored_key, Zone::Private, $inspected->path, $inspected->mime_type );
			}

			$alt_text       = $this->sanitize_alt_text( $body['alt_text'] ?? null );
			$waveform_peaks = 'audio' === $kind ? $this->sanitize_waveform_peaks( $body['waveform_peaks'] ?? null ) : null;
			$staged_ttl     = max( 300, (int) apply_filters( Hooks::STAGED_TTL, (int) $this->settings->get( 'staged_ttl_seconds', 7200 ) ) );
			$media_expires  = gmdate( 'Y-m-d H:i:s', time() + $staged_ttl );

			/** @var MediaView $media */
			$media = $this->tx->run(
				function () use (
					$session_id,
					$media_uuid,
					$context_type,
					$context_id,
					$owner,
					$kind,
					$source,
					$inspected,
					$alt_text,
					$driver,
					$stored_key,
					$media_expires,
					$waveform_peaks,
					$temp_key,
					$strategy,
					$local_temp_path,
					$sanitized_path
				): MediaView {
					$preview_media = $this->build_media_view_for_processors(
						$media_uuid,
						$context_type,
						$context_id,
						$owner,
						$kind,
						$source,
						$inspected,
						$driver->id(),
						$stored_key
					);

					$created = $this->media->create(
						array(
							'uuid'              => $media_uuid,
							'upload_session_id' => $session_id,
							'context_type'      => $context_type,
							'context_id'        => $context_id,
							'owner_user_id'     => $owner->user_id,
							'owner_guest_hash'  => $owner->guest_hash,
							'kind'              => $kind,
							'source'            => $source,
							'mime_type'         => $inspected->mime_type,
							'file_ext'          => $inspected->file_ext,
							'size_bytes'        => $inspected->size_bytes,
							'duration_ms'       => $inspected->duration_ms,
							'width'             => $inspected->width,
							'height'            => $inspected->height,
							'alt_text'          => $alt_text,
							'checksum_sha256'   => $inspected->checksum_sha256,
							'storage_driver'    => $driver->id(),
							'storage_zone'      => Zone::Private,
							'storage_key'       => $stored_key,
							'status'            => 'staged',
							'variants_state'    => array() !== $this->processors->processors_for( $preview_media ) ? 'pending' : 'ready',
							'expires_at'        => $media_expires,
						)
					);

					if ( null !== $waveform_peaks ) {
						$this->variants->upsert(
							$created->id,
							'waveform',
							array(
								'processor' => 'client',
								'status'    => 'ready',
								'meta'      => array( 'peaks' => $waveform_peaks ),
							)
						);
					}

					$this->sessions->mark_completed( $session_id, $created->id );

					$this->events->log(
						'media',
						$created->id,
						'staged',
						$owner->user_id > 0 ? 'user' : 'guest',
						$owner->user_id,
						array(
							'kind'       => $created->kind,
							'mime_type'  => $created->mime_type,
							'size_bytes' => $created->size_bytes,
						)
					);

					$this->tx->post_commit()->defer(
						function () use ( $created, $temp_key, $strategy, $local_temp_path, $sanitized_path, $driver ): void {
							$this->cleanup_temp_files( $strategy, $temp_key, $local_temp_path, $sanitized_path, $driver );

							if ( 'pending' === $created->variants_state ) {
								$this->queue->enqueue(
									GenerateVariantsJob::HOOK,
									array( 'media_id' => $created->id )
								);
							}

							do_action( Hooks::MEDIA_STAGED, $created );
						}
					);

					return $created;
				}
			);

			$claim_token = $this->tokens->create_claim_token(
				$media->uuid,
				$media->context_type,
				$media->context_id,
				$owner->binding_key(),
				$staged_ttl
			);

			return array(
				'uuid'           => $media->uuid,
				'kind'           => $media->kind,
				'source'         => $media->source,
				'mime_type'      => $media->mime_type,
				'size_bytes'     => $media->size_bytes,
				'duration_ms'    => $media->duration_ms,
				'width'          => $media->width,
				'height'         => $media->height,
				'alt_text'       => $media->alt_text ?? '',
				'waveform_peaks' => $waveform_peaks,
				'claim_token'    => $claim_token,
				'preview_url'    => $this->urls->resolve( $media, 'original' ),
				'thumb_url'      => null,
				'expires_at'     => $this->format_iso8601( $media->expires_at ?? $media_expires ),
			);
		} catch ( \Throwable $e ) {
			$reject_code = $e instanceof DomainValidationException ? $e->error_code : 'snapsay_complete_failed';
			$this->sessions->mark_terminal( $session_id, 'rejected', $reject_code );

			$this->cleanup_temp_files( $strategy, $temp_key, $local_temp_path, $sanitized_path, $driver );
			if ( null !== $stored_key ) {
				try {
					$driver->delete( $stored_key, Zone::Private );
				} catch ( \Throwable $cleanup_error ) {
					// OrphanSweepJob will reconcile if immediate cleanup fails.
					unset( $cleanup_error );
				}
			}

			$this->events->log(
				'upload_session',
				$session_id,
				'rejected',
				$owner->user_id > 0 ? 'user' : 'guest',
				$owner->user_id,
				array( 'code' => $reject_code )
			);

			do_action( Hooks::MEDIA_REJECTED, $session_id, $reject_code );

			throw $e;
		}
	}

	/**
	 * Abort an open upload session and delete its temp data (DELETE /uploads/sessions/{uuid}).
	 *
	 * @param string        $uuid          Session UUID.
	 * @param string        $session_token Presented X-Snapsay-Session-Token.
	 * @param OwnerIdentity $owner         Requesting owner identity.
	 * @return void
	 */
	public function abort_session( string $uuid, string $session_token, OwnerIdentity $owner ): void {
		$session = $this->authenticate_session( $uuid, $session_token, $owner );

		if ( 'open' !== (string) $session['status'] ) {
			return;
		}

		$session_id = (int) $session['id'];
		$this->sessions->mark_terminal( $session_id, 'aborted', null );

		if ( 'presigned' === (string) $session['strategy'] ) {
			$driver = $this->storage->get( (string) $session['storage_driver'] );
			if ( $driver instanceof PresignedUploadStorageInterface ) {
				$upload = new MultipartUpload(
					(string) $session['temp_key'],
					(string) ( $session['external_upload_id'] ?? '' ),
					(int) $session['chunk_size']
				);
				$driver->abort_multipart( $upload );
			}
		} else {
			$this->chunks->delete( (string) $session['temp_key'] );
		}

		$this->events->log(
			'upload_session',
			$session_id,
			'aborted',
			$owner->user_id > 0 ? 'user' : 'guest',
			$owner->user_id
		);
	}

	/**
	 * Update alt_text on a staged media item prior to comment submission (PATCH /media/staged/{uuid}).
	 *
	 * @param string        $uuid        Media UUID.
	 * @param string        $claim_token Presented X-Snapsay-Claim-Token.
	 * @param OwnerIdentity $owner       Requesting owner identity.
	 * @param string        $alt_text    Raw alt text.
	 * @return MediaView
	 */
	public function update_staged_alt_text(
		string $uuid,
		string $claim_token,
		OwnerIdentity $owner,
		string $alt_text
	): MediaView {
		$media     = $this->authenticate_staged_media( $uuid, $claim_token, $owner );
		$sanitized = $this->sanitize_alt_text( $alt_text ) ?? '';

		$this->media->update_alt_text( $media->id, $sanitized );
		$updated = $this->media->find_by_id( $media->id );

		return $updated ?? $media;
	}

	/**
	 * Discard a staged media item prior to comment submission (DELETE /media/staged/{uuid}).
	 *
	 * @param string        $uuid        Media UUID.
	 * @param string        $claim_token Presented X-Snapsay-Claim-Token.
	 * @param OwnerIdentity $owner       Requesting owner identity.
	 * @return void
	 */
	public function discard_staged_media( string $uuid, string $claim_token, OwnerIdentity $owner ): void {
		$media = $this->authenticate_staged_media( $uuid, $claim_token, $owner );

		$this->tx->run(
			function () use ( $media, $owner ): void {
				$this->media->set_status( $media->id, 'purging' );
				$this->events->log(
					'media',
					$media->id,
					'purged',
					$owner->user_id > 0 ? 'user' : 'guest',
					$owner->user_id,
					array( 'reason' => 'staged_discard' )
				);

				$this->tx->post_commit()->defer(
					function () use ( $media ): void {
						$driver = $this->storage->get( $media->storage_driver );
						$prefix = $this->keys->prefix_from_key( $media->storage_key );
						$driver->delete_prefix( $prefix, Zone::Private );
						$driver->delete_prefix( $prefix, Zone::Public );
						$this->variants->delete_for_media( $media->id );
						$this->media->delete( $media->id );

						do_action( Hooks::MEDIA_PURGED, $media->uuid, $media->attachable_type, $media->attachable_id );
					}
				);
			}
		);
	}

	/**
	 * Authenticate an upload session by UUID, X-Snapsay-Session-Token, and owner identity.
	 *
	 * @param string        $uuid          Session UUID.
	 * @param string        $session_token Raw token from header.
	 * @param OwnerIdentity $owner         Requesting owner identity.
	 * @return array<string, mixed>
	 *
	 * @throws MediaNotFoundException When session does not exist.
	 * @throws InvalidTokenException  When token or owner binding does not match.
	 */
	private function authenticate_session( string $uuid, string $session_token, OwnerIdentity $owner ): array {
		$session = $this->sessions->find_by_uuid( $uuid );
		if ( null === $session ) {
			throw new MediaNotFoundException( esc_html__( 'Upload session not found.', 'snapsay' ) );
		}

		if ( ! $this->tokens->verify_session_token( $session_token, (string) $session['token_hash'] ) ) {
			throw new InvalidTokenException( 'snapsay_invalid_session_token', esc_html__( 'Invalid upload session token.', 'snapsay' ), 403 );
		}

		$session_user_id = (int) ( $session['owner_user_id'] ?? 0 );
		if ( $session_user_id > 0 ) {
			if ( $owner->user_id !== $session_user_id ) {
				throw new InvalidTokenException( 'snapsay_session_owner_mismatch', esc_html__( 'Upload session belongs to another user.', 'snapsay' ), 403 );
			}
		} else {
			$session_guest = (string) ( $session['owner_guest_hash'] ?? '' );
			if ( '' === $session_guest || null === $owner->guest_hash || ! hash_equals( $session_guest, $owner->guest_hash ) ) {
				throw new InvalidTokenException( 'snapsay_session_owner_mismatch', esc_html__( 'Upload session belongs to another guest.', 'snapsay' ), 403 );
			}
		}

		return $session;
	}

	/**
	 * Verify a staged media item by UUID, claim_token, and owner identity.
	 *
	 * @param string        $uuid        Media UUID.
	 * @param string        $claim_token Presented X-Snapsay-Claim-Token.
	 * @param OwnerIdentity $owner       Requesting owner identity.
	 * @return MediaView
	 *
	 * @throws InvalidTokenException     On invalid or mismatched claim token.
	 * @throws MediaNotFoundException    When media row is missing.
	 * @throws DomainValidationException When media is no longer staged.
	 */
	private function authenticate_staged_media( string $uuid, string $claim_token, OwnerIdentity $owner ): MediaView {
		$claims = $this->tokens->verify_claim_token( $claim_token, $owner->binding_key() );
		if ( ! hash_equals( $uuid, $claims['uuid'] ) ) {
			throw new InvalidTokenException( 'snapsay_invalid_claim_token', esc_html__( 'Claim token does not match media item.', 'snapsay' ), 403 );
		}

		$media = $this->media->find_by_uuid( $uuid );
		if ( null === $media ) {
			throw new MediaNotFoundException( esc_html__( 'Staged media item not found.', 'snapsay' ) );
		}

		if ( 'staged' !== $media->status ) {
			throw new DomainValidationException( 'snapsay_media_not_staged', esc_html__( 'Media item can no longer be modified.', 'snapsay' ), 409 );
		}

		return $media;
	}

	/**
	 * Assert that an upload session is open and unexpired.
	 *
	 * @param array<string, mixed> $session Session row.
	 * @return void
	 *
	 * @throws DomainValidationException When closed or expired.
	 */
	private function assert_session_open( array $session ): void {
		if ( 'open' !== (string) $session['status'] ) {
			throw new DomainValidationException( 'snapsay_session_closed', esc_html__( 'Upload session is no longer open.', 'snapsay' ), 409 );
		}

		$expires_ts = strtotime( (string) $session['expires_at'] . ' UTC' );
		if ( false !== $expires_ts && $expires_ts <= time() ) {
			throw new DomainValidationException( 'snapsay_session_expired', esc_html__( 'Upload session has expired.', 'snapsay' ), 410 );
		}
	}

	/**
	 * Throw the appropriate domain or policy exception when a PolicyDecision is denied.
	 *
	 * @param PolicyDecision $decision Evaluated decision.
	 * @return void
	 *
	 * @throws DomainValidationException On size/duration/kind violation (422).
	 * @throws PolicyDeniedException     On permission denial (403).
	 */
	private function assert_policy_allows( PolicyDecision $decision ): void {
		if ( ! $decision->is_denied() ) {
			return;
		}

		$code    = $decision->deny_code ?? 'snapsay_policy_denied';
		$message = $decision->deny_message ?? __( 'Upload is not permitted.', 'snapsay' );

		if ( in_array( $code, array( 'snapsay_file_too_large', 'snapsay_duration_exceeded', 'snapsay_kind_disabled' ), true ) ) {
			throw new DomainValidationException( esc_html( $code ), esc_html( $message ), 422 );
		}

		throw new PolicyDeniedException( esc_html( $code ), esc_html( $message ) );
	}

	/**
	 * Sanitize optional alt_text string (max 500 chars).
	 *
	 * @param mixed $raw Raw alt text input.
	 * @return string|null
	 */
	private function sanitize_alt_text( mixed $raw ): ?string {
		if ( null === $raw || ! is_string( $raw ) ) {
			return null;
		}

		$clean = sanitize_text_field( $raw );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $clean, 0, self::MAX_ALT_TEXT_LENGTH );
		}

		return substr( $clean, 0, self::MAX_ALT_TEXT_LENGTH );
	}

	/**
	 * Validate optional client-extracted audio waveform peaks (16..128 integers clamped 0..100).
	 *
	 * @param mixed $raw Raw peaks payload.
	 * @return array<int, int>|null
	 */
	private function sanitize_waveform_peaks( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$count = count( $raw );
		if ( $count < 16 || $count > 128 ) {
			return null;
		}

		$peaks = array();
		foreach ( $raw as $value ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$peaks[] = max( 0, min( 100, (int) round( (float) $value ) ) );
		}

		return $peaks;
	}

	/**
	 * Determine whether a media kind should use presigned direct-to-cloud uploads on the active driver.
	 *
	 * Defaults to audio & video so images always retain local GD/Imagick re-encoding and EXIF stripping.
	 *
	 * @param StorageDriverInterface $driver Active storage driver.
	 * @param string                 $kind   Media kind ('image' | 'audio' | 'video').
	 * @return bool
	 */
	private function uses_presigned_for_kind( StorageDriverInterface $driver, string $kind ): bool {
		if ( ! $driver instanceof PresignedUploadStorageInterface || ! $driver->capabilities()->presigned_uploads ) {
			return false;
		}

		$allowed_kinds = apply_filters( Hooks::PRESIGNED_UPLOAD_KINDS, array( 'audio', 'video' ), $driver );
		if ( ! is_array( $allowed_kinds ) ) {
			$allowed_kinds = array( 'audio', 'video' );
		}

		return in_array( $kind, $allowed_kinds, true );
	}

	/**
	 * Delete local .part/.clean temporary files and remote presigned temp objects safely.
	 *
	 * @param string                      $strategy        'chunked' | 'presigned'.
	 * @param string                      $temp_key        Relative temp key.
	 * @param string|null                 $local_temp_path Downloaded or resolved local temp path.
	 * @param string|null                 $sanitized_path  Sanitized output path (if different from $local_temp_path).
	 * @param StorageDriverInterface|null $driver          Storage driver for remote temp cleanup.
	 * @return void
	 */
	private function cleanup_temp_files(
		string $strategy,
		string $temp_key,
		?string $local_temp_path,
		?string $sanitized_path,
		?StorageDriverInterface $driver = null
	): void {
		if ( null !== $sanitized_path && '' !== $sanitized_path && $sanitized_path !== $local_temp_path && is_file( $sanitized_path ) ) {
			wp_delete_file( $sanitized_path );
		}

		if ( 'chunked' === $strategy ) {
			$this->chunks->delete( $temp_key );
			return;
		}

		if ( null !== $local_temp_path && '' !== $local_temp_path && is_file( $local_temp_path ) ) {
			wp_delete_file( $local_temp_path );
		}

		if ( null !== $driver && '' !== $temp_key ) {
			try {
				$driver->delete( $temp_key, Zone::Private );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Build a populated MediaView DTO before insert so registered processors see real metadata.
	 *
	 * @param string           $media_uuid   Generated media UUID.
	 * @param string           $context_type Context type.
	 * @param int              $context_id   Context ID.
	 * @param OwnerIdentity    $owner        Owner identity.
	 * @param string           $kind         Media kind.
	 * @param string           $source       Media source.
	 * @param InspectionResult $inspected    Verified inspection result.
	 * @param string           $driver_id    Storage driver ID.
	 * @param string           $stored_key   Stored object key.
	 * @return MediaView
	 */
	private function build_media_view_for_processors(
		string $media_uuid,
		string $context_type,
		int $context_id,
		OwnerIdentity $owner,
		string $kind,
		string $source,
		InspectionResult $inspected,
		string $driver_id,
		string $stored_key
	): MediaView {
		$now = gmdate( 'Y-m-d H:i:s' );
		return new MediaView(
			id: 0,
			uuid: $media_uuid,
			upload_session_id: null,
			attachable_type: '',
			attachable_id: 0,
			context_type: $context_type,
			context_id: $context_id,
			owner_user_id: $owner->user_id,
			owner_guest_hash: $owner->guest_hash,
			kind: $kind,
			source: $source,
			mime_type: $inspected->mime_type,
			file_ext: $inspected->file_ext,
			size_bytes: $inspected->size_bytes,
			duration_ms: $inspected->duration_ms,
			width: $inspected->width,
			height: $inspected->height,
			alt_text: null,
			checksum_sha256: $inspected->checksum_sha256,
			storage_driver: $driver_id,
			storage_zone: Zone::Private,
			storage_key: $stored_key,
			status: 'staged',
			is_hidden: false,
			hidden_reason: null,
			variants_state: 'pending',
			sort_order: 0,
			meta: array(),
			expires_at: null,
			attached_at: null,
			created_at: $now,
			updated_at: $now
		);
	}

	/**
	 * Format a UTC MySQL datetime string as ISO-8601 UTC (e.g., 2026-12-14T14:10:00Z).
	 *
	 * @param string $utc_mysql UTC datetime string.
	 * @return string
	 */
	private function format_iso8601( string $utc_mysql ): string {
		$ts = strtotime( $utc_mysql . ' UTC' );
		return false !== $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : $utc_mysql;
	}
}
