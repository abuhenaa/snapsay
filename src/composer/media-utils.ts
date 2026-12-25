import type { MediaKind } from '@shared/types';

export function formatDuration(ms: number): string {
  const totalSeconds = Math.max(0, Math.round(ms / 1000));
  const mins = Math.floor(totalSeconds / 60);
  const secs = totalSeconds % 60;
  return `${mins}:${secs < 10 ? '0' : ''}${secs}`;
}

/**
 * Downsample mono PCM samples into barCount integer peaks clamped 0..100 (16..128 bars).
 */
export function downsamplePeaks(samples: Float32Array, barCount = 64): number[] {
  const bars = Math.max(16, Math.min(128, Math.floor(barCount)));
  if (samples.length === 0) {
    return new Array<number>(bars).fill(0);
  }

  const step = samples.length / bars;
  const raw: number[] = [];
  let maxVal = 0;

  for (let i = 0; i < bars; i++) {
    const start = Math.floor(i * step);
    const end = Math.max(start + 1, Math.floor((i + 1) * step));
    let peak = 0;
    for (let j = start; j < end && j < samples.length; j++) {
      const abs = Math.abs(samples[j] ?? 0);
      if (abs > peak) {
        peak = abs;
      }
    }
    raw.push(peak);
    if (peak > maxVal) {
      maxVal = peak;
    }
  }

  if (maxVal <= 0) {
    return new Array<number>(bars).fill(0);
  }

  return raw.map((v) => Math.max(0, Math.min(100, Math.round((v / maxVal) * 100))));
}

/**
 * Decode an audio Blob in-browser via Web Audio API and return 64-bar normalized waveform peaks.
 */
export async function extractAudioWaveformPeaks(
  blob: Blob,
  barCount = 64,
): Promise<number[] | null> {
  const AudioCtx =
    typeof window !== 'undefined'
      ? window.AudioContext || (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext
      : undefined;

  if (!AudioCtx) {
    return null;
  }

  let ctx: AudioContext | null = null;
  try {
    ctx = new AudioCtx();
    const arrayBuffer = await blob.arrayBuffer();
    const decoded = await ctx.decodeAudioData(arrayBuffer);
    const channel = decoded.getChannelData(0);
    return downsamplePeaks(channel, barCount);
  } catch {
    return null;
  } finally {
    if (ctx && typeof ctx.close === 'function') {
      void ctx.close().catch(() => undefined);
    }
  }
}

/**
 * Resize oversized JPEG/PNG/WebP images on the client (max 2048px edge, quality 0.85).
 * Animated GIFs are returned untouched so animation frames are preserved.
 */
export async function resizeImageIfNeeded(file: File, maxEdge = 2048): Promise<Blob> {
  if (file.type === 'image/gif' || typeof document === 'undefined') {
    return file;
  }

  let url: string | null = null;
  try {
    url = URL.createObjectURL(file);
    const img = await loadImageElement(url);
    const width = img.naturalWidth || img.width;
    const height = img.naturalHeight || img.height;

    if (width <= 0 || height <= 0 || (width <= maxEdge && height <= maxEdge)) {
      return file;
    }

    const ratio = Math.min(maxEdge / width, maxEdge / height);
    const targetW = Math.max(1, Math.round(width * ratio));
    const targetH = Math.max(1, Math.round(height * ratio));

    const canvas = document.createElement('canvas');
    canvas.width = targetW;
    canvas.height = targetH;
    const ctx = canvas.getContext('2d');
    if (!ctx) {
      return file;
    }

    ctx.drawImage(img, 0, 0, targetW, targetH);
    const targetMime = file.type === 'image/png' ? 'image/png' : 'image/jpeg';
    const resized = await new Promise<Blob | null>((resolve) => {
      canvas.toBlob((blob) => resolve(blob), targetMime, 0.85);
    });

    return resized && resized.size > 0 && resized.size < file.size ? resized : file;
  } catch {
    return file;
  } finally {
    if (url) {
      URL.revokeObjectURL(url);
    }
  }
}

export function pickSupportedRecorderMime(
  kind: Extract<MediaKind, 'audio' | 'video'>,
  isTypeSupported?: (mime: string) => boolean,
): string {
  const check =
    isTypeSupported ??
    ((mime: string) =>
      typeof MediaRecorder !== 'undefined' &&
      typeof MediaRecorder.isTypeSupported === 'function' &&
      MediaRecorder.isTypeSupported(mime));

  const candidates =
    kind === 'audio'
      ? [
          'audio/mp4;codecs=mp4a.40.2',
          'audio/mp4',
          'audio/webm;codecs=opus',
          'audio/ogg;codecs=opus',
          'audio/webm',
        ]
      : [
          'video/mp4;codecs=avc1.42E01E,mp4a.40.2',
          'video/mp4',
          'video/webm;codecs=vp8,opus',
          'video/webm',
        ];

  for (const mime of candidates) {
    if (check(mime)) {
      return mime;
    }
  }
  return '';
}

export function isRecordingSupported(): boolean {
  if (typeof window === 'undefined' || typeof navigator === 'undefined') {
    return false;
  }
  if (window.isSecureContext === false) {
    return false;
  }
  return Boolean(navigator.mediaDevices?.getUserMedia) && typeof MediaRecorder !== 'undefined';
}

export function stopMediaStream(stream: MediaStream | null): void {
  if (!stream) {
    return;
  }
  for (const track of stream.getTracks()) {
    try {
      track.stop();
    } catch {
      // Ignore already-stopped tracks.
    }
  }
}

function loadImageElement(src: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => resolve(img);
    img.onerror = () => reject(new Error('Failed to decode image'));
    img.src = src;
  });
}
