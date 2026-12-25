import { describe, expect, it } from 'vitest';
import type { MediaLimits } from '@shared/types';
import {
  canAddItem,
  clearDraftFromStorage,
  reorderItems,
  restoreDraftFromStorage,
  saveDraftToStorage,
  serializeClaimTokens,
  type TrayItem,
} from '@composer/state';

const LIMITS: MediaLimits = {
  max_total_items: 6,
  max_recordings_per_comment: 1,
  image: { enabled: true, max_count: 5, max_bytes: 10485760, accept: ['image/jpeg'] },
  audio: {
    enabled: true,
    allow_upload: true,
    allow_record: true,
    max_count: 1,
    max_bytes: 26214400,
    max_duration_ms: 180000,
    accept: ['audio/webm'],
  },
  video: {
    enabled: true,
    allow_upload: true,
    allow_record: true,
    max_count: 1,
    max_bytes: 104857600,
    max_duration_ms: 60000,
    accept: ['video/mp4'],
  },
};

function stagedItem(overrides: Partial<TrayItem>): TrayItem {
  return {
    localId: 'local-1',
    status: 'staged',
    kind: 'image',
    source: 'upload',
    progress: 100,
    mimeType: 'image/jpeg',
    sizeBytes: 1200,
    durationMs: null,
    width: 800,
    height: 600,
    altText: 'Sample',
    waveformPeaks: null,
    uuid: '11111111-1111-4111-8111-111111111111',
    claimToken: 'tok-1',
    previewUrl: 'https://example.com/stream',
    expiresAt: '2030-01-01T00:00:00Z',
    ...overrides,
  };
}

describe('Composer state helpers', () => {
  it('enforces single-recording rule (D13) and photo count limits', () => {
    const withAudio = [stagedItem({ kind: 'audio', source: 'recording', localId: 'a1' })];

    expect(canAddItem(withAudio, LIMITS, 'video')).toEqual({ ok: false, code: 'max_recordings' });
    expect(canAddItem(withAudio, LIMITS, 'audio')).toEqual({ ok: false, code: 'max_recordings' });
    expect(canAddItem(withAudio, LIMITS, 'image')).toEqual({ ok: true });

    const fivePhotos = Array.from({ length: 5 }, (_, i) => stagedItem({ localId: `p${i}` }));
    expect(canAddItem(fivePhotos, LIMITS, 'image')).toEqual({ ok: false, code: 'max_images' });
    expect(canAddItem(fivePhotos, LIMITS, 'audio')).toEqual({ ok: true });
  });

  it('reorders items and serializes staged claim tokens in exact order', () => {
    const items = [
      stagedItem({ localId: '1', claimToken: 't1', altText: 'First' }),
      stagedItem({ localId: '2', claimToken: 't2', altText: 'Second' }),
    ];
    const swapped = reorderItems(items, 0, 1);
    const parsed = JSON.parse(serializeClaimTokens(swapped)) as Array<{
      token: string;
      alt_text: string;
      sort_order: number;
    }>;

    expect(parsed).toEqual([
      { token: 't2', alt_text: 'Second', sort_order: 0 },
      { token: 't1', alt_text: 'First', sort_order: 1 },
    ]);
  });

  it('persists staged drafts to sessionStorage and filters expired entries on restore', () => {
    const live = stagedItem({
      uuid: '11111111-1111-4111-8111-111111111111',
      expiresAt: '2030-01-01T00:00:00Z',
    });
    const expired = stagedItem({
      localId: 'local-2',
      uuid: '22222222-2222-4222-8222-222222222222',
      claimToken: 'tok-2',
      expiresAt: '2020-01-01T00:00:00Z',
    });

    saveDraftToStorage('post', 42, [live, expired]);
    const restored = restoreDraftFromStorage('post', 42, Date.parse('2026-12-23T00:00:00Z'));

    expect(restored).toHaveLength(1);
    expect(restored[0]?.uuid).toBe(live.uuid);

    clearDraftFromStorage('post', 42);
    expect(restoreDraftFromStorage('post', 42)).toEqual([]);
  });
});
