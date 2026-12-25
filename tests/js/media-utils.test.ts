import { describe, expect, it } from 'vitest';
import {
  downsamplePeaks,
  formatDuration,
  pickSupportedRecorderMime,
} from '@composer/media-utils';

describe('Media utilities', () => {
  it('downsamples PCM samples into normalized 0..100 integer waveform bars', () => {
    const samples = new Float32Array(256);
    for (let i = 0; i < samples.length; i++) {
      samples[i] = i < 128 ? 0.25 : 1.0;
    }

    const peaks = downsamplePeaks(samples, 32);
    expect(peaks).toHaveLength(32);
    expect(peaks[0]).toBe(25);
    expect(peaks[31]).toBe(100);
    for (const p of peaks) {
      expect(Number.isInteger(p)).toBe(true);
      expect(p).toBeGreaterThanOrEqual(0);
      expect(p).toBeLessThanOrEqual(100);
    }

    // Silence produces all zeros without NaN.
    expect(downsamplePeaks(new Float32Array(128), 16)).toEqual(new Array(16).fill(0));
  });

  it('formats durations cleanly as m:ss', () => {
    expect(formatDuration(0)).toBe('0:00');
    expect(formatDuration(9000)).toBe('0:09');
    expect(formatDuration(125000)).toBe('2:05');
  });

  it('picks Safari-first MP4 MIME and falls back to WebM/Ogg cleanly', () => {
    expect(pickSupportedRecorderMime('audio', (m) => m === 'audio/mp4')).toBe('audio/mp4');
    expect(pickSupportedRecorderMime('audio', (m) => m === 'audio/ogg;codecs=opus')).toBe(
      'audio/ogg;codecs=opus',
    );
    expect(pickSupportedRecorderMime('video', (m) => m === 'video/webm')).toBe('video/webm');
    expect(pickSupportedRecorderMime('video', () => false)).toBe('');
  });
});
