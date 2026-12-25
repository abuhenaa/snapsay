import type {
  DraftStagedItem,
  MediaKind,
  MediaLimits,
  MediaSource,
} from '@shared/types';

export type TrayItemStatus = 'uploading' | 'staged' | 'error';

export interface TrayItem {
  localId: string;
  status: TrayItemStatus;
  kind: MediaKind;
  source: MediaSource;
  progress: number;
  file?: Blob;
  mimeType: string;
  sizeBytes: number;
  durationMs: number | null;
  width: number | null;
  height: number | null;
  altText: string;
  waveformPeaks: number[] | null;
  localPreviewUrl?: string;
  sessionUuid?: string;
  sessionToken?: string;
  uuid?: string;
  claimToken?: string;
  previewUrl?: string;
  expiresAt?: string;
  errorMessage?: string;
}

export interface AddValidationResult {
  ok: boolean;
  code?: 'max_total' | 'max_images' | 'max_recordings' | 'kind_disabled';
}

export function canAddItem(
  items: readonly TrayItem[],
  limits: MediaLimits | null,
  kind: MediaKind,
): AddValidationResult {
  if (!limits) {
    return { ok: false, code: 'kind_disabled' };
  }

  if (items.length >= limits.max_total_items) {
    return { ok: false, code: 'max_total' };
  }

  if (kind === 'image') {
    if (!limits.image.enabled) {
      return { ok: false, code: 'kind_disabled' };
    }
    const imageCount = items.filter((item) => item.kind === 'image').length;
    if (imageCount >= limits.image.max_count) {
      return { ok: false, code: 'max_images' };
    }
    return { ok: true };
  }

  if (kind === 'audio' && !limits.audio.enabled) {
    return { ok: false, code: 'kind_disabled' };
  }
  if (kind === 'video' && !limits.video.enabled) {
    return { ok: false, code: 'kind_disabled' };
  }

  const recordingCount = items.filter((item) => item.kind === 'audio' || item.kind === 'video').length;
  if (recordingCount >= limits.max_recordings_per_comment) {
    return { ok: false, code: 'max_recordings' };
  }

  return { ok: true };
}

export function reorderItems<T>(items: readonly T[], fromIndex: number, toIndex: number): T[] {
  if (
    fromIndex < 0 ||
    toIndex < 0 ||
    fromIndex >= items.length ||
    toIndex >= items.length ||
    fromIndex === toIndex
  ) {
    return [...items];
  }
  const next = [...items];
  const [moved] = next.splice(fromIndex, 1);
  if (moved !== undefined) {
    next.splice(toIndex, 0, moved);
  }
  return next;
}

export function serializeClaimTokens(items: readonly TrayItem[]): string {
  const tokens = items
    .filter((item) => item.status === 'staged' && typeof item.claimToken === 'string' && item.claimToken.length > 0)
    .map((item, idx) => ({
      token: item.claimToken as string,
      alt_text: item.altText,
      sort_order: idx,
    }));

  return JSON.stringify(tokens);
}

export function hasUploadingItems(items: readonly TrayItem[]): boolean {
  return items.some((item) => item.status === 'uploading');
}

export function averageUploadProgress(items: readonly TrayItem[]): number {
  const active = items.filter((item) => item.status === 'uploading');
  if (active.length === 0) {
    return 100;
  }
  const sum = active.reduce((acc, item) => acc + item.progress, 0);
  return Math.round(sum / active.length);
}

export function draftStorageKey(contextType: string, contextId: number): string {
  return `snapsay_draft:${contextType}:${contextId}`;
}

export function saveDraftToStorage(
  contextType: string,
  contextId: number,
  items: readonly TrayItem[],
  storage?: Storage,
): void {
  const store = storage ?? safeSessionStorage();
  if (!store) {
    return;
  }

  const staged: DraftStagedItem[] = items
    .filter(
      (item): item is TrayItem & { uuid: string; claimToken: string; previewUrl: string; expiresAt: string } =>
        item.status === 'staged' &&
        Boolean(item.uuid) &&
        Boolean(item.claimToken) &&
        Boolean(item.previewUrl) &&
        Boolean(item.expiresAt),
    )
    .map((item) => ({
      uuid: item.uuid,
      kind: item.kind,
      source: item.source,
      mime_type: item.mimeType,
      size_bytes: item.sizeBytes,
      duration_ms: item.durationMs,
      width: item.width,
      height: item.height,
      alt_text: item.altText,
      waveform_peaks: item.waveformPeaks,
      claim_token: item.claimToken,
      preview_url: item.previewUrl,
      expires_at: item.expiresAt,
    }));

  const key = draftStorageKey(contextType, contextId);
  try {
    if (staged.length === 0) {
      store.removeItem(key);
    } else {
      store.setItem(key, JSON.stringify(staged));
    }
  } catch {
    // Ignore storage quota or private-mode errors.
  }
}

export function restoreDraftFromStorage(
  contextType: string,
  contextId: number,
  nowMs = Date.now(),
  storage?: Storage,
): TrayItem[] {
  const store = storage ?? safeSessionStorage();
  if (!store) {
    return [];
  }

  const key = draftStorageKey(contextType, contextId);
  try {
    const raw = store.getItem(key);
    if (!raw) {
      return [];
    }
    const parsed = JSON.parse(raw) as unknown;
    if (!Array.isArray(parsed)) {
      return [];
    }

    const valid: TrayItem[] = [];
    for (const entry of parsed) {
      if (!entry || typeof entry !== 'object') {
        continue;
      }
      const item = entry as Partial<DraftStagedItem>;
      if (!item.uuid || !item.claim_token || !item.preview_url || !item.expires_at || !item.kind) {
        continue;
      }
      const expTs = Date.parse(item.expires_at);
      if (Number.isNaN(expTs) || expTs <= nowMs) {
        continue;
      }

      valid.push({
        localId: `draft-${item.uuid}`,
        status: 'staged',
        kind: item.kind,
        source: item.source ?? 'upload',
        progress: 100,
        mimeType: item.mime_type ?? '',
        sizeBytes: Number(item.size_bytes ?? 0),
        durationMs: item.duration_ms ?? null,
        width: item.width ?? null,
        height: item.height ?? null,
        altText: item.alt_text ?? '',
        waveformPeaks: Array.isArray(item.waveform_peaks) ? item.waveform_peaks : null,
        uuid: item.uuid,
        claimToken: item.claim_token,
        previewUrl: item.preview_url,
        expiresAt: item.expires_at,
      });
    }
    return valid;
  } catch {
    return [];
  }
}

export function clearDraftFromStorage(
  contextType: string,
  contextId: number,
  storage?: Storage,
): void {
  const store = storage ?? safeSessionStorage();
  if (!store) {
    return;
  }
  try {
    store.removeItem(draftStorageKey(contextType, contextId));
  } catch {
    // Ignore storage errors.
  }
}

function safeSessionStorage(): Storage | null {
  try {
    return typeof window !== 'undefined' && window.sessionStorage ? window.sessionStorage : null;
  } catch {
    return null;
  }
}
