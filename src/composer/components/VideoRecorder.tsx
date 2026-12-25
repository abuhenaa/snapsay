import { useEffect, useRef, useState } from 'preact/hooks';
import { t } from '@shared/i18n';
import {
  formatDuration,
  isRecordingSupported,
  pickSupportedRecorderMime,
  stopMediaStream,
} from '../media-utils';

export interface VideoRecorderProps {
  maxDurationMs: number;
  allowUpload: boolean;
  allowRecord: boolean;
  onAttach: (blob: Blob, durationMs: number) => void;
  onFallbackUpload: () => void;
  onClose: () => void;
  onAnnounce: (message: string) => void;
}

type VideoPhase = 'ready' | 'live' | 'recording' | 'preview' | 'denied';

export function VideoRecorder({
  maxDurationMs,
  allowUpload,
  allowRecord,
  onAttach,
  onFallbackUpload,
  onClose,
  onAnnounce,
}: VideoRecorderProps) {
  const canRecord = allowRecord && isRecordingSupported();
  const [phase, setPhase] = useState<VideoPhase>('ready');
  const [facing, setFacing] = useState<'user' | 'environment'>('user');
  const [hasMultipleCameras, setHasMultipleCameras] = useState(false);
  const [elapsedMs, setElapsedMs] = useState(0);
  const [deniedText, setDeniedText] = useState('');
  const [previewBlob, setPreviewBlob] = useState<Blob | null>(null);
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);

  const liveVideoRef = useRef<HTMLVideoElement | null>(null);
  const streamRef = useRef<MediaStream | null>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const chunksRef = useRef<Blob[]>([]);
  const timerRef = useRef<number | null>(null);
  const startTsRef = useRef(0);
  const warnedTenRef = useRef(false);

  const cleanupHardware = () => {
    if (timerRef.current !== null) {
      window.clearInterval(timerRef.current);
      timerRef.current = null;
    }
    if (recorderRef.current && recorderRef.current.state !== 'inactive') {
      try {
        recorderRef.current.stop();
      } catch {
        // Ignore already-stopped recorder.
      }
    }
    recorderRef.current = null;
    stopMediaStream(streamRef.current);
    streamRef.current = null;
    if (liveVideoRef.current) {
      liveVideoRef.current.srcObject = null;
    }
  };

  useEffect(() => {
    const onPageHide = () => cleanupHardware();
    window.addEventListener('pagehide', onPageHide);
    return () => {
      window.removeEventListener('pagehide', onPageHide);
      cleanupHardware();
    };
  }, []);

  useEffect(() => {
    return () => {
      if (previewUrl) {
        URL.revokeObjectURL(previewUrl);
      }
    };
  }, [previewUrl]);

  const openCamera = async (nextFacing: 'user' | 'environment') => {
    if (!canRecord) {
      onFallbackUpload();
      return;
    }
    cleanupHardware();
    if (previewUrl) {
      URL.revokeObjectURL(previewUrl);
      setPreviewUrl(null);
    }
    setPreviewBlob(null);
    setElapsedMs(0);

    try {
      const stream = await navigator.mediaDevices.getUserMedia({
        video: {
          facingMode: nextFacing,
          width: { ideal: 1280 },
          height: { ideal: 720 },
        },
        audio: true,
      });
      streamRef.current = stream;
      setFacing(nextFacing);
      setPhase('live');

      if (navigator.mediaDevices.enumerateDevices) {
        void navigator.mediaDevices.enumerateDevices().then((devices) => {
          const cams = devices.filter((d) => d.kind === 'videoinput');
          setHasMultipleCameras(cams.length > 1);
        });
      }

      requestAnimationFrame(() => {
        if (liveVideoRef.current) {
          liveVideoRef.current.srcObject = stream;
          void liveVideoRef.current.play().catch(() => undefined);
        }
      });
    } catch (err) {
      cleanupHardware();
      const name = err instanceof Error ? err.name : '';
      if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
        setDeniedText(
          t('deviceNotFound', 'No camera or microphone was found. You can upload a video instead.'),
        );
      } else {
        setDeniedText(
          t(
            'permissionBlocked',
            'Camera or microphone access was blocked. Allow permission in your browser address bar, or upload a file from your device instead.',
          ),
        );
      }
      setPhase('denied');
    }
  };

  const stopRecording = () => {
    if (recorderRef.current && recorderRef.current.state !== 'inactive') {
      recorderRef.current.stop();
    }
  };

  const startRecording = () => {
    const stream = streamRef.current;
    if (!stream) {
      return;
    }
    const mime = pickSupportedRecorderMime('video');
    const options: MediaRecorderOptions = { videoBitsPerSecond: 2_500_000 };
    if (mime) {
      options.mimeType = mime;
    }

    const recorder = new MediaRecorder(stream, options);
    chunksRef.current = [];
    warnedTenRef.current = false;

    recorder.ondataavailable = (ev) => {
      if (ev.data && ev.data.size > 0) {
        chunksRef.current.push(ev.data);
      }
    };

    recorder.onstop = () => {
      const totalMs = startTsRef.current > 0 ? Date.now() - startTsRef.current : 0;
      startTsRef.current = 0;
      const finalMime = recorder.mimeType || mime || 'video/webm';
      const blob = new Blob(chunksRef.current, { type: finalMime });
      cleanupHardware();
      setElapsedMs(totalMs);
      setPreviewBlob(blob);
      setPreviewUrl(URL.createObjectURL(blob));
      setPhase('preview');
      onAnnounce(t('recordingStopped', 'Recording stopped.'));
    };

    recorderRef.current = recorder;
    recorder.start(500);
    startTsRef.current = Date.now();
    setPhase('recording');
    onAnnounce(t('recordingStarted', 'Recording started.'));

    timerRef.current = window.setInterval(() => {
      const current = Date.now() - startTsRef.current;
      setElapsedMs(current);
      const remaining = maxDurationMs - current;
      if (remaining <= 10000 && remaining > 0 && !warnedTenRef.current) {
        warnedTenRef.current = true;
        onAnnounce(t('tenSecondsRemaining', '10 seconds remaining.'));
      }
      if (current >= maxDurationMs) {
        stopRecording();
      }
    }, 200);
  };

  const handleCancel = () => {
    cleanupHardware();
    onClose();
  };

  return (
    <div class="snapsay-recorder-sheet snapsay-recorder-sheet--video">
      {phase === 'ready' && (
        <div class="snapsay-recorder-row">
          {canRecord && (
            <button
              type="button"
              class="snapsay-btn snapsay-btn--primary"
              onClick={() => void openCamera('user')}
            >
              {t('record', 'Record')}
            </button>
          )}
          {allowUpload && (
            <button type="button" class="snapsay-btn snapsay-btn--link" onClick={onFallbackUpload}>
              {t('uploadVideo', 'or upload video')}
            </button>
          )}
          <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
            {t('cancel', 'Cancel')}
          </button>
        </div>
      )}

      {(phase === 'live' || phase === 'recording') && (
        <div class="snapsay-video-stage">
          <video
            ref={liveVideoRef}
            class={`snapsay-live-video${facing === 'user' ? ' is-mirrored' : ''}`}
            playsInline
            muted
            autoPlay
          />
          <div class="snapsay-recorder-actions">
            {phase === 'live' ? (
              <>
                <button type="button" class="snapsay-btn snapsay-btn--danger" onClick={startRecording}>
                  {t('record', 'Record')}
                </button>
                {hasMultipleCameras && (
                  <button
                    type="button"
                    class="snapsay-btn"
                    onClick={() => void openCamera(facing === 'user' ? 'environment' : 'user')}
                  >
                    {t('flipCamera', 'Flip camera')}
                  </button>
                )}
              </>
            ) : (
              <>
                <span class="snapsay-timer">
                  {formatDuration(elapsedMs)} / {formatDuration(maxDurationMs)}
                </span>
                <button type="button" class="snapsay-btn snapsay-btn--danger" onClick={stopRecording}>
                  {t('stop', 'Stop')}
                </button>
              </>
            )}
            <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
              {t('cancel', 'Cancel')}
            </button>
          </div>
        </div>
      )}

      {phase === 'preview' && previewUrl && previewBlob && (
        <div class="snapsay-recorder-preview">
          <video controls playsInline src={previewUrl} class="snapsay-live-video" />
          <div class="snapsay-recorder-actions">
            <button
              type="button"
              class="snapsay-btn snapsay-btn--primary"
              onClick={() => onAttach(previewBlob, elapsedMs)}
            >
              {t('useRecording', 'Attach recording')}
            </button>
            <button type="button" class="snapsay-btn" onClick={() => void openCamera(facing)}>
              {t('reRecord', 'Re-record')}
            </button>
            <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
              {t('discard', 'Discard')}
            </button>
          </div>
        </div>
      )}

      {phase === 'denied' && (
        <div class="snapsay-notice">
          <p>{deniedText}</p>
          <div class="snapsay-recorder-actions">
            {allowUpload && (
              <button type="button" class="snapsay-btn snapsay-btn--primary" onClick={onFallbackUpload}>
                {t('uploadFromDevice', 'Upload from device')}
              </button>
            )}
            <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
              {t('cancel', 'Cancel')}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
