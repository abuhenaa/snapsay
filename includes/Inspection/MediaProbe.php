<?php
/**
 * Audio/video stream probe powered by WordPress Core's bundled getID3 (Guideline 13).
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Exceptions\DomainValidationException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaProbe {

	private const MAX_TOP_LEVEL_BOXES        = 4096;
	private const MAX_METADATA_BYTES         = 2097152; // 2 MB cap per metadata box (moov/moof).
	private const ISOBMFF_MIMES              = array( 'audio/mp4', 'video/mp4', 'video/quicktime' );
	private const RECOVERABLE_ISOBMFF_ERRORS = array(
		'fragmented mp4 files not currently supported',
		'corrupt quicktime file: mvhd.time_scale == zero',
		'corrupt quicktime file: mdhd.time_scale == zero',
	);

	/**
	 * Probe an audio or video file for real streams, canonical MIME, duration, and dimensions.
	 *
	 * @param string $file_path     Absolute local file path.
	 * @param string $expected_kind 'audio' | 'video'.
	 * @param string $magic_mime    MIME hint from MagicBytes.
	 * @return array{mime: string, duration_ms: int|null, width: int|null, height: int|null}
	 *
	 * @throws DomainValidationException When streams are missing, corrupt, or smuggled.
	 */
	public function probe( string $file_path, string $expected_kind, string $magic_mime ): array {
		if ( ! class_exists( '\getID3' ) ) {
			$core_getid3 = ABSPATH . WPINC . '/ID3/getid3.php';
			if ( file_exists( $core_getid3 ) ) {
				require_once $core_getid3;
			}
		}

		if ( ! class_exists( '\getID3' ) ) {
			throw new DomainValidationException( 'snapsay_media_probe_unavailable', 'WordPress media inspector (getID3) is unavailable.', 503 );
		}

		$getid3   = new \getID3();
		$analysis = $getid3->analyze( $file_path );

		$is_isobmff           = in_array( $magic_mime, self::ISOBMFF_MIMES, true );
		$raw_errors           = isset( $analysis['error'] ) && is_array( $analysis['error'] ) ? $analysis['error'] : array();
		$saw_recoverable_bmff = false;
		$blocking_errors      = array();

		foreach ( $raw_errors as $err ) {
			$msg = is_string( $err ) ? trim( $err ) : '';
			if ( $is_isobmff && in_array( strtolower( $msg ), self::RECOVERABLE_ISOBMFF_ERRORS, true ) ) {
				$saw_recoverable_bmff = true;
				continue;
			}
			if ( '' !== $msg ) {
				$blocking_errors[] = $msg;
			}
		}

		if ( array() !== $blocking_errors ) {
			throw new DomainValidationException( 'snapsay_invalid_media', 'Uploaded media file is corrupt or unreadable.', 422 );
		}

		$has_audio   = ! empty( $analysis['audio'] ) && is_array( $analysis['audio'] );
		$has_video   = ! empty( $analysis['video'] ) && is_array( $analysis['video'] ) && ! empty( $analysis['video']['resolution_x'] );
		$duration_ms = isset( $analysis['playtime_seconds'] ) && is_numeric( $analysis['playtime_seconds'] ) && (float) $analysis['playtime_seconds'] > 0.0
			? (int) round( (float) $analysis['playtime_seconds'] * 1000 )
			: null;
		$width       = $has_video && isset( $analysis['video']['resolution_x'] ) ? (int) $analysis['video']['resolution_x'] : null;
		$height      = $has_video && isset( $analysis['video']['resolution_y'] ) ? (int) $analysis['video']['resolution_y'] : null;

		// WP Core getID3 does not support ISO BMFF v1 (64-bit) mvhd/mdhd, fragmented MP4, or Opus-in-MP4.
		$needs_isobmff_probe = $is_isobmff && (
			$saw_recoverable_bmff
			|| ( 'audio' === $expected_kind && ! $has_audio )
			|| ( 'video' === $expected_kind && ! $has_video )
			|| null === $duration_ms
		);

		if ( $needs_isobmff_probe ) {
			$bmff = $this->inspect_isobmff( $file_path );
			if ( null === $bmff ) {
				throw new DomainValidationException( 'snapsay_invalid_media', 'Uploaded media file is corrupt or unreadable.', 422 );
			}

			$has_audio = $has_audio || $bmff['has_audio'];
			$has_video = $has_video || $bmff['has_video'];

			if ( null === $width && null !== $bmff['width'] ) {
				$width = $bmff['width'];
			}
			if ( null === $height && null !== $bmff['height'] ) {
				$height = $bmff['height'];
			}
			if ( null === $duration_ms && null !== $bmff['duration_ms'] ) {
				$duration_ms = $bmff['duration_ms'];
			}
		}

		if ( 'audio' === $expected_kind ) {
			if ( $has_video ) {
				throw new DomainValidationException( 'snapsay_video_in_audio', 'Video files cannot be uploaded as audio.', 422 );
			}
			if ( ! $has_audio ) {
				throw new DomainValidationException( 'snapsay_invalid_media', 'Audio file does not contain a valid audio stream.', 422 );
			}
		}

		if ( 'video' === $expected_kind && ! $has_video ) {
			throw new DomainValidationException( 'snapsay_invalid_media', 'Video file does not contain a valid video stream.', 422 );
		}

		// Disambiguate container MIME (e.g., WebM/MP4 audio-only vs video).
		$canonical_mime = $this->canonicalize_mime( $expected_kind, $magic_mime );

		return array(
			'mime'        => $canonical_mime,
			'duration_ms' => $duration_ms,
			'width'       => $width,
			'height'      => $height,
		);
	}

	/**
	 * Lightweight ISO BMFF (MP4 / fMP4 / QuickTime) box inspector for tracks, dimensions, and fragment duration.
	 *
	 * Validates top-level box framing so truncated/corrupt files are still rejected.
	 *
	 * @param string $file_path Absolute local path.
	 * @return array{has_audio: bool, has_video: bool, width: int|null, height: int|null, duration_ms: int|null}|null
	 */
	private function inspect_isobmff( string $file_path ): ?array {
		$file_size = filesize( $file_path );
		if ( false === $file_size || $file_size < 16 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $file_path, 'rb' );
		if ( false === $fp ) {
			return null;
		}

		$has_moov          = false;
		$has_audio         = false;
		$has_video         = false;
		$width             = null;
		$height            = null;
		$movie_duration_ms = null;
		$track_timescales  = array();
		$track_default_dur = array();
		$track_frag_ticks  = array();

		$offset = 0;
		$boxes  = 0;

		try {
			while ( $offset < $file_size && $boxes < self::MAX_TOP_LEVEL_BOXES ) {
				++$boxes;
				if ( 0 !== fseek( $fp, $offset ) ) {
					return null;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$header = fread( $fp, 8 );
				if ( ! is_string( $header ) || strlen( $header ) < 8 ) {
					return null;
				}

				$unpacked = unpack( 'Nsize/a4type', $header );
				if ( ! is_array( $unpacked ) ) {
					return null;
				}

				$box_size    = (int) $unpacked['size'];
				$box_type    = (string) $unpacked['type'];
				$header_size = 8;

				if ( 1 === $box_size ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$ext = fread( $fp, 8 );
					if ( ! is_string( $ext ) || strlen( $ext ) < 8 ) {
						return null;
					}
					$hi          = unpack( 'N2', $ext );
					$box_size    = is_array( $hi ) ? (int) ( ( $hi[1] * 4294967296 ) + $hi[2] ) : 0;
					$header_size = 16;
				} elseif ( 0 === $box_size ) {
					$box_size = $file_size - $offset;
				}

				if ( $box_size < $header_size || ( $offset + $box_size ) > $file_size ) {
					return null;
				}

				$payload_len = $box_size - $header_size;
				if ( 'moov' === $box_type ) {
					$has_moov = true;
					if ( $payload_len > 0 && $payload_len <= self::MAX_METADATA_BYTES ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
						$payload = fread( $fp, $payload_len );
						if ( is_string( $payload ) && strlen( $payload ) === $payload_len ) {
							$moov = $this->parse_moov( $payload );
							if ( null === $moov ) {
								return null;
							}
							$has_audio         = $has_audio || $moov['has_audio'];
							$has_video         = $has_video || $moov['has_video'];
							$width             = $width ?? $moov['width'];
							$height            = $height ?? $moov['height'];
							$movie_duration_ms = $movie_duration_ms ?? $moov['duration_ms'];
							$track_timescales  = $moov['timescales'] + $track_timescales;
							$track_default_dur = $moov['default_durations'] + $track_default_dur;
						}
					}
				} elseif ( 'moof' === $box_type && $payload_len > 0 && $payload_len <= self::MAX_METADATA_BYTES ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$payload = fread( $fp, $payload_len );
					if ( is_string( $payload ) && strlen( $payload ) === $payload_len ) {
						$this->accumulate_moof_ticks( $payload, $track_default_dur, $track_frag_ticks );
					}
				}

				$offset += $box_size;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
		}

		if ( ! $has_moov ) {
			return null;
		}

		$frag_duration_ms = null;
		foreach ( $track_frag_ticks as $track_id => $ticks ) {
			$scale = $track_timescales[ $track_id ] ?? 0;
			if ( $scale > 0 && $ticks > 0 ) {
				$ms = (int) round( ( $ticks / $scale ) * 1000 );
				if ( null === $frag_duration_ms || $ms > $frag_duration_ms ) {
					$frag_duration_ms = $ms;
				}
			}
		}

		if ( null !== $frag_duration_ms && $frag_duration_ms > 0 ) {
			$duration_ms = null !== $movie_duration_ms && $movie_duration_ms > $frag_duration_ms
				? $movie_duration_ms
				: $frag_duration_ms;
		} else {
			$duration_ms = $movie_duration_ms;
		}

		return array(
			'has_audio'   => $has_audio,
			'has_video'   => $has_video,
			'width'       => $width,
			'height'      => $height,
			'duration_ms' => $duration_ms,
		);
	}

	/**
	 * Parse a moov box payload for tracks (soun/vide), dimensions, timescales, and default durations.
	 *
	 * Returns null if mvhd or a media track mdhd declares an invalid zero timescale.
	 *
	 * @param string $data Raw moov payload bytes.
	 * @return array{
	 *     has_audio: bool,
	 *     has_video: bool,
	 *     width: int|null,
	 *     height: int|null,
	 *     duration_ms: int|null,
	 *     timescales: array<int, int>,
	 *     default_durations: array<int, int>
	 * }|null
	 */
	private function parse_moov( string $data ): ?array {
		$has_audio         = false;
		$has_video         = false;
		$width             = null;
		$height            = null;
		$duration_ms       = null;
		$timescales        = array();
		$default_durations = array();

		foreach ( $this->iter_child_boxes( $data ) as $box ) {
			if ( 'mvhd' === $box['type'] ) {
				$mvhd = $this->parse_mvhd( $box['data'] );
				if ( null === $mvhd ) {
					return null;
				}
				if ( null !== $mvhd['duration_ms'] && $mvhd['duration_ms'] > 0 ) {
					$duration_ms = $mvhd['duration_ms'];
				}
			} elseif ( 'trak' === $box['type'] ) {
				$track = $this->parse_trak( $box['data'] );
				if ( 'soun' === $track['handler'] || 'vide' === $track['handler'] ) {
					if ( $track['has_mdhd'] && $track['timescale'] <= 0 ) {
						return null;
					}
				}
				if ( 'soun' === $track['handler'] ) {
					$has_audio = true;
				} elseif ( 'vide' === $track['handler'] ) {
					$has_video = true;
					if ( null === $width && null !== $track['width'] && $track['width'] > 0 ) {
						$width = $track['width'];
					}
					if ( null === $height && null !== $track['height'] && $track['height'] > 0 ) {
						$height = $track['height'];
					}
				}
				if ( $track['track_id'] > 0 && $track['timescale'] > 0 ) {
					$timescales[ $track['track_id'] ] = $track['timescale'];
				}
				if ( null === $duration_ms && null !== $track['duration_ms'] && $track['duration_ms'] > 0 ) {
					$duration_ms = $track['duration_ms'];
				}
			} elseif ( 'mvex' === $box['type'] ) {
				foreach ( $this->iter_child_boxes( $box['data'] ) as $mvex_child ) {
					if ( 'trex' === $mvex_child['type'] && strlen( $mvex_child['data'] ) >= 16 ) {
						$u = unpack( 'Ntrack_id/Ndesc/Ndefault_dur', substr( $mvex_child['data'], 4, 12 ) );
						if ( is_array( $u ) && (int) $u['track_id'] > 0 ) {
							$default_durations[ (int) $u['track_id'] ] = (int) $u['default_dur'];
						}
					}
				}
			}
		}

		return array(
			'has_audio'         => $has_audio,
			'has_video'         => $has_video,
			'width'             => $width,
			'height'            => $height,
			'duration_ms'       => $duration_ms,
			'timescales'        => $timescales,
			'default_durations' => $default_durations,
		);
	}

	/**
	 * Parse a single trak box for track ID, handler ('soun'/'vide'), timescale, duration, and video dimensions.
	 *
	 * @param string $data Raw trak payload.
	 * @return array{track_id: int, handler: string, has_mdhd: bool, timescale: int, duration_ms: int|null, width: int|null, height: int|null}
	 */
	private function parse_trak( string $data ): array {
		$track_id    = 0;
		$handler     = '';
		$has_mdhd    = false;
		$timescale   = 0;
		$duration_ms = null;
		$width       = null;
		$height      = null;

		foreach ( $this->iter_child_boxes( $data ) as $box ) {
			if ( 'tkhd' === $box['type'] && strlen( $box['data'] ) >= 84 ) {
				$ver = ord( $box['data'][0] );
				if ( 0 === $ver ) {
					$tid = unpack( 'N', substr( $box['data'], 12, 4 ) );
					$dim = unpack( 'Nw/Nh', substr( $box['data'], 76, 8 ) );
				} elseif ( 1 === $ver && strlen( $box['data'] ) >= 96 ) {
					$tid = unpack( 'N', substr( $box['data'], 20, 4 ) );
					$dim = unpack( 'Nw/Nh', substr( $box['data'], 88, 8 ) );
				} else {
					$tid = false;
					$dim = false;
				}
				if ( is_array( $tid ) ) {
					$track_id = (int) $tid[1];
				}
				if ( is_array( $dim ) ) {
					$w = (int) $dim['w'] >> 16;
					$h = (int) $dim['h'] >> 16;
					if ( $w > 0 && $h > 0 ) {
						$width  = $w;
						$height = $h;
					}
				}
			} elseif ( 'mdia' === $box['type'] ) {
				foreach ( $this->iter_child_boxes( $box['data'] ) as $mdia_child ) {
					if ( 'hdlr' === $mdia_child['type'] && strlen( $mdia_child['data'] ) >= 12 ) {
						$handler = substr( $mdia_child['data'], 8, 4 );
					} elseif ( 'mdhd' === $mdia_child['type'] && strlen( $mdia_child['data'] ) >= 20 ) {
						$has_mdhd = true;
						$ver      = ord( $mdia_child['data'][0] );
						if ( 0 === $ver ) {
							$u = unpack( 'Nscale/Ndur', substr( $mdia_child['data'], 12, 8 ) );
							if ( is_array( $u ) && (int) $u['scale'] > 0 ) {
								$timescale = (int) $u['scale'];
								if ( (int) $u['dur'] > 0 ) {
									$duration_ms = (int) round( ( (int) $u['dur'] / $timescale ) * 1000 );
								}
							}
						} elseif ( 1 === $ver && strlen( $mdia_child['data'] ) >= 32 ) {
							$s = unpack( 'N', substr( $mdia_child['data'], 20, 4 ) );
							$d = unpack( 'N2', substr( $mdia_child['data'], 24, 8 ) );
							if ( is_array( $s ) && is_array( $d ) && (int) $s[1] > 0 ) {
								$timescale = (int) $s[1];
								$dur       = ( $d[1] * 4294967296 ) + $d[2];
								if ( $dur > 0 ) {
									$duration_ms = (int) round( ( $dur / $timescale ) * 1000 );
								}
							}
						}
					}
				}
			}
		}

		return array(
			'track_id'    => $track_id,
			'handler'     => $handler,
			'has_mdhd'    => $has_mdhd,
			'timescale'   => $timescale,
			'duration_ms' => $duration_ms,
			'width'       => $width,
			'height'      => $height,
		);
	}

	/**
	 * Parse mvhd box timescale and duration in milliseconds (returns null if timescale is 0 or invalid).
	 *
	 * @param string $data Raw mvhd payload.
	 * @return array{timescale: int, duration_ms: int|null}|null
	 */
	private function parse_mvhd( string $data ): ?array {
		if ( strlen( $data ) < 20 ) {
			return null;
		}

		$ver = ord( $data[0] );
		if ( 0 === $ver ) {
			$u = unpack( 'Nscale/Ndur', substr( $data, 12, 8 ) );
			if ( ! is_array( $u ) || (int) $u['scale'] <= 0 ) {
				return null;
			}
			$scale = (int) $u['scale'];
			$dur   = (int) $u['dur'];
			return array(
				'timescale'   => $scale,
				'duration_ms' => $dur > 0 ? (int) round( ( $dur / $scale ) * 1000 ) : null,
			);
		}

		if ( 1 === $ver && strlen( $data ) >= 32 ) {
			$s = unpack( 'N', substr( $data, 20, 4 ) );
			$d = unpack( 'N2', substr( $data, 24, 8 ) );
			if ( ! is_array( $s ) || ! is_array( $d ) || (int) $s[1] <= 0 ) {
				return null;
			}
			$scale = (int) $s[1];
			$dur   = ( $d[1] * 4294967296 ) + $d[2];
			return array(
				'timescale'   => $scale,
				'duration_ms' => $dur > 0 ? (int) round( ( $dur / $scale ) * 1000 ) : null,
			);
		}

		return null;
	}

	/**
	 * Accumulate sample ticks from a moof (Movie Fragment) box per track ID.
	 *
	 * @param string          $moof_data         Raw moof payload.
	 * @param array<int, int> $track_default_dur Default sample durations from mvex/trex.
	 * @param array<int, int> $track_frag_ticks  Accumulated ticks keyed by track ID (modified in place).
	 * @return void
	 */
	private function accumulate_moof_ticks( string $moof_data, array $track_default_dur, array &$track_frag_ticks ): void {
		foreach ( $this->iter_child_boxes( $moof_data ) as $box ) {
			if ( 'traf' !== $box['type'] ) {
				continue;
			}

			$track_id    = 0;
			$default_dur = 0;

			foreach ( $this->iter_child_boxes( $box['data'] ) as $traf_child ) {
				if ( 'tfhd' === $traf_child['type'] && strlen( $traf_child['data'] ) >= 8 ) {
					$tfhd        = $traf_child['data'];
					$flags       = ( ord( $tfhd[1] ) << 16 ) | ( ord( $tfhd[2] ) << 8 ) | ord( $tfhd[3] );
					$tid         = unpack( 'N', substr( $tfhd, 4, 4 ) );
					$track_id    = is_array( $tid ) ? (int) $tid[1] : 0;
					$default_dur = $track_default_dur[ $track_id ] ?? 0;

					$pos = 8;
					if ( 0 !== ( $flags & 0x000001 ) ) {
						$pos += 8; // base_data_offset.
					}
					if ( 0 !== ( $flags & 0x000002 ) ) {
						$pos += 4; // sample_description_index.
					}
					if ( 0 !== ( $flags & 0x000008 ) && ( $pos + 4 ) <= strlen( $tfhd ) ) {
						$dd          = unpack( 'N', substr( $tfhd, $pos, 4 ) );
						$default_dur = is_array( $dd ) ? (int) $dd[1] : $default_dur;
					}
				} elseif ( 'trun' === $traf_child['type'] && $track_id > 0 && strlen( $traf_child['data'] ) >= 8 ) {
					$trun  = $traf_child['data'];
					$flags = ( ord( $trun[1] ) << 16 ) | ( ord( $trun[2] ) << 8 ) | ord( $trun[3] );
					$cnt_u = unpack( 'N', substr( $trun, 4, 4 ) );
					$count = is_array( $cnt_u ) ? (int) $cnt_u[1] : 0;

					$pos = 8;
					if ( 0 !== ( $flags & 0x000001 ) ) {
						$pos += 4; // data_offset.
					}
					if ( 0 !== ( $flags & 0x000004 ) ) {
						$pos += 4; // first_sample_flags.
					}

					$has_dur = 0 !== ( $flags & 0x000100 );
					if ( ! $has_dur ) {
						if ( $default_dur > 0 && $count > 0 ) {
							$track_frag_ticks[ $track_id ] = ( $track_frag_ticks[ $track_id ] ?? 0 ) + ( $count * $default_dur );
						}
						continue;
					}

					$entry_stride = 4
						+ ( 0 !== ( $flags & 0x000200 ) ? 4 : 0 )
						+ ( 0 !== ( $flags & 0x000400 ) ? 4 : 0 )
						+ ( 0 !== ( $flags & 0x000800 ) ? 4 : 0 );

					$trun_len = strlen( $trun );
					$sum      = 0;
					for ( $i = 0; $i < $count && ( $pos + $entry_stride ) <= $trun_len; $i++ ) {
						$du = unpack( 'N', substr( $trun, $pos, 4 ) );
						if ( is_array( $du ) ) {
							$sum += (int) $du[1];
						}
						$pos += $entry_stride;
					}

					if ( $sum > 0 ) {
						$track_frag_ticks[ $track_id ] = ( $track_frag_ticks[ $track_id ] ?? 0 ) + $sum;
					}
				}
			}
		}
	}

	/**
	 * Iterate direct child ISO BMFF boxes within a binary buffer.
	 *
	 * @param string $buffer Container payload bytes.
	 * @return array<int, array{type: string, data: string}>
	 */
	private function iter_child_boxes( string $buffer ): array {
		$len    = strlen( $buffer );
		$offset = 0;
		$out    = array();

		while ( ( $offset + 8 ) <= $len ) {
			$u = unpack( 'Nsize/a4type', substr( $buffer, $offset, 8 ) );
			if ( ! is_array( $u ) ) {
				break;
			}
			$size   = (int) $u['size'];
			$type   = (string) $u['type'];
			$header = 8;

			if ( 1 === $size ) {
				if ( ( $offset + 16 ) > $len ) {
					break;
				}
				$hi     = unpack( 'N2', substr( $buffer, $offset + 8, 8 ) );
				$size   = is_array( $hi ) ? (int) ( ( $hi[1] * 4294967296 ) + $hi[2] ) : 0;
				$header = 16;
			} elseif ( 0 === $size ) {
				$size = $len - $offset;
			}

			if ( $size < $header || ( $offset + $size ) > $len ) {
				break;
			}

			$out[]   = array(
				'type' => $type,
				'data' => substr( $buffer, $offset + $header, $size - $header ),
			);
			$offset += $size;
		}

		return $out;
	}

	/**
	 * Map container magic-byte MIME to canonical audio/video MIME for the verified kind.
	 *
	 * @param string $kind       Verified kind ('audio' | 'video').
	 * @param string $magic_mime Raw magic-byte MIME.
	 * @return string
	 */
	private function canonicalize_mime( string $kind, string $magic_mime ): string {
		if ( 'audio' === $kind ) {
			return match ( $magic_mime ) {
				'video/webm', 'audio/webm' => 'audio/webm',
				'video/mp4', 'audio/mp4'   => 'audio/mp4',
				default                    => $magic_mime,
			};
		}

		return match ( $magic_mime ) {
			'audio/mp4', 'video/mp4' => 'video/mp4',
			default                  => $magic_mime,
		};
	}
}
