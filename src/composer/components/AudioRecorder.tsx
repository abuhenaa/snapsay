import { useEffect, useRef, useState } from 'preact/hooks';
import { t } from '@shared/i18n';
import {
  extractAudioWaveformPeaks,
  formatDuration,
  isRecordingSupported,
  pickSupportedRecorderMime,
  stopMediaStream,
} from '../media-utils';

export interface AudioRecorderProps {
  maxDurationMs: number;
  allowUpload: boolean;
  allowRecord: boolean;
  accept: string[];
  onAttach: (blob: Blob, durationMs: number, waveformPeaks: number[] | null) => void;
  onFallbackUpload: () => void;
  onClose: () => void;
  onAnnounce: (message: string) => void;
}

type RecorderPhase = 'ready' | 'requesting' | 'recording' | 'paused' | 'preview' | 'denied';

export function AudioRecorder({
  maxDurationMs,
  allowUpload,
  allowRecord,
  onAttach,
  onFallbackUpload,
  onClose,
  onAnnounce,
}: AudioRecorderProps) {
  const canRecord = allowRecord && isRecordingSupported();
  const [phase, setPhase] = useState<RecorderPhase>('ready');
  const [elapsedMs, setElapsedMs] = useState(0);
  const [levels, setLevels] = useState<number[]>(() => new Array<number>(20).fill(8));
  const [deniedText, setDeniedText] = useState('');
  const [previewBlob, setPreviewBlob] = useState<Blob | null>(null);
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  const [peaks, setPeaks] = useState<number[] | null>(null);

  const streamRef = useRef<MediaStream | null>(null);
  const recorderRef = useRef<MediaRecorder | null>(null);
  const chunksRef = useRef<Blob[]>([]);
  const audioCtxRef = useRef<AudioContext | null>(null);
  const rafRef = useRef<number | null>(null);
  const timerRef = useRef<number | null>(null);
  const startTsRef = useRef(0);
  const accumulatedRef = useRef(0);
  const warnedTenRef = useRef(false);

  const cleanupHardware = () => {
    if (rafRef.current !== null) {
      cancelAnimationFrame(rafRef.current);
      rafRef.current = null;
    }
    if (timerRef.current !== null) {
      window.clearInterval(timerRef.current);
      timerRef.current = null;
    }
    if (audioCtxRef.current) {
      void audioCtxRef.current.close().catch(() => undefined);
      audioCtxRef.current = null;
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

  const stopRecording = () => {
    if (recorderRef.current && recorderRef.current.state !== 'inactive') {
      recorderRef.current.stop();
    }
  };

  const startRecording = async () => {
    if (!canRecord) {
      onFallbackUpload();
      return;
    }

    if (previewUrl) {
      URL.revokeObjectURL(previewUrl);
      setPreviewUrl(null);
    }
    setPreviewBlob(null);
    setPeaks(null);
    setElapsedMs(0);
    accumulatedRef.current = 0;
    warnedTenRef.current = false;
    setPhase('requesting');

    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      streamRef.current = stream;

      const mime = pickSupportedRecorderMime('audio');
      const recorder = mime
        ? new MediaRecorder(stream, { mimeType: mime })
        : new MediaRecorder(stream);

      chunksRef.current = [];
      recorder.ondataavailable = (ev) => {
        if (ev.data && ev.data.size > 0) {
          chunksRef.current.push(ev.data);
        }
      };

      recorder.onstop = () => {
        const totalMs = accumulatedRef.current + (startTsRef.current > 0 ? Date.now() - startTsRef.current : 0);
        startTsRef.current = 0;
        const finalMime = recorder.mimeType || mime || 'audio/webm';
        const blob = new Blob(chunksRef.current, { type: finalMime });
        cleanupHardware();
        setElapsedMs(totalMs);
        setPreviewBlob(blob);
        setPreviewUrl(URL.createObjectURL(blob));
        setPhase('preview');
        onAnnounce(t('recordingStopped', 'Recording stopped.'));
        void extractAudioWaveformPeaks(blob, 64).then((p) => setPeaks(p));
      };

      recorderRef.current = recorder;
      recorder.start(250);
      startTsRef.current = Date.now();
      setPhase('recording');
      onAnnounce(t('recordingStarted', 'Recording started.'));

      // Live microphone analyser meter.
      const AudioCtx =
        window.AudioContext ||
        (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
      if (AudioCtx) {
        try {
          const ctx = new AudioCtx();
          audioCtxRef.current = ctx;
          const source = ctx.createMediaStreamSource(stream);
          const analyser = ctx.createAnalyser();
          analyser.fftSize = 64;
          source.connect(analyser);
          const data = new Uint8Array(analyser.frequencyBinCount);
          const tick = () => {
            analyser.getByteFrequencyData(data);
            const bars: number[] = [];
            for (let i = 0; i < 20; i++) {
              const val = data[i] ?? 0;
              bars.push(Math.max(8, Math.round((val / 255) * 100)));
            }
            setLevels(bars);
            rafRef.current = requestAnimationFrame(tick);
          };
          rafRef.current = requestAnimationFrame(tick);
        } catch {
          // Live meter is optional; recording still proceeds.
        }
      }

      timerRef.current = window.setInterval(() => {
        if (startTsRef.current <= 0) {
          return;
        }
        const current = accumulatedRef.current + (Date.now() - startTsRef.current);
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
    } catch (err) {
      cleanupHardware();
      const name = err instanceof Error ? err.name : '';
      if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
        setDeniedText(
          t('deviceNotFound', 'No microphone was found. You can upload an audio file instead.'),
        );
      } else {
        setDeniedText(
          t(
            'permissionBlocked',
            'Microphone access was blocked. Allow permission in your browser address bar, or upload a file from your device instead.',
          ),
        );
      }
      setPhase('denied');
    }
  };

  const togglePause = () => {
    const rec = recorderRef.current;
    if (!rec) {
      return;
    }
    if (rec.state === 'recording' && typeof rec.pause === 'function') {
      accumulatedRef.current += Date.now() - startTsRef.current;
      startTsRef.current = 0;
      rec.pause();
      setPhase('paused');
    } else if (rec.state === 'paused' && typeof rec.resume === 'function') {
      startTsRef.current = Date.now();
      rec.resume();
      setPhase('recording');
    }
  };

  const handleCancel = () => {
    cleanupHardware();
    onClose();
  };

  const isFinalTen = phase === 'recording' && maxDurationMs - elapsedMs <= 10000;

  return (
    <div class="snapsay-recorder-sheet snapsay-recorder-sheet--audio">
      {phase === 'ready' && (
        <div class="snapsay-recorder-row">
          {canRecord && (
            <button type="button" class="snapsay-btn snapsay-btn--primary" onClick={() => void startRecording()}>
              {t('record', 'Record')}
            </button>
          )}
          {allowUpload && (
            <button type="button" class="snapsay-btn snapsay-btn--link" onClick={onFallbackUpload}>
              {t('uploadAudio', 'or upload audio')}
            </button>
          )}
          <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
            {t('cancel', 'Cancel')}
          </button>
        </div>
      )}

      {phase === 'requesting' && (
        <div class="snapsay-recorder-row">
          <span class="snapsay-status-text">{t('recordingStarted', 'Requesting microphone…')}</span>
          <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
            {t('cancel', 'Cancel')}
          </button>
        </div>
      )}

      {(phase === 'recording' || phase === 'paused') && (
        <div class="snapsay-recorder-live">
          <div class="snapsay-live-meter" aria-hidden="true">
            {levels.map((pct, i) => (
              <span key={i} class="snapsay-live-bar" style={{ blockSize: `${pct}%` }} />
            ))}
          </div>
          <span class={`snapsay-timer${isFinalTen ? ' is-warning' : ''}`}>
            {formatDuration(elapsedMs)} / {formatDuration(maxDurationMs)}
          </span>
          <div class="snapsay-recorder-actions">
            <button type="button" class="snapsay-btn" onClick={togglePause}>
              {phase === 'paused' ? t('resume', 'Resume') : t('pause', 'Pause')}
            </button>
            <button type="button" class="snapsay-btn snapsay-btn--danger" onClick={stopRecording}>
              {t('stop', 'Stop')}
            </button>
            <button type="button" class="snapsay-btn snapsay-btn--ghost" onClick={handleCancel}>
              {t('cancel', 'Cancel')}
            </button>
          </div>
        </div>
      )}

      {phase === 'preview' && previewUrl && previewBlob && (
        <div class="snapsay-recorder-preview">
          <audio controls src={previewUrl} class="snapsay-preview-audio" />
          <div class="snapsay-recorder-actions">
            <button
              type="button"
              class="snapsay-btn snapsay-btn--primary"
              onClick={() => onAttach(previewBlob, elapsedMs, peaks)}
            >
              {t('useRecording', 'Attach recording')}
            </button>
            <button type="button" class="snapsay-btn" onClick={() => void startRecording()}>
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
