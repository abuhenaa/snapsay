import { useState } from 'preact/hooks';
import { t } from '@shared/i18n';
import { formatDuration } from '../media-utils';
import type { TrayItem } from '../state';

export interface AttachmentTrayProps {
  items: readonly TrayItem[];
  onRemove: (localId: string) => void;
  onRetry: (localId: string) => void;
  onMove: (fromIndex: number, toIndex: number) => void;
  onSaveAltText: (localId: string, altText: string) => Promise<void>;
}

export function AttachmentTray({
  items,
  onRemove,
  onRetry,
  onMove,
  onSaveAltText,
}: AttachmentTrayProps) {
  const [editingAltId, setEditingAltId] = useState<string | null>(null);
  const [altDraft, setAltDraft] = useState('');
  const [savingAlt, setSavingAlt] = useState(false);

  if (items.length === 0) {
    return null;
  }

  const startAltEdit = (item: TrayItem) => {
    setEditingAltId(item.localId);
    setAltDraft(item.altText);
  };

  const commitAlt = async (localId: string) => {
    setSavingAlt(true);
    try {
      await onSaveAltText(localId, altDraft);
      setEditingAltId(null);
    } finally {
      setSavingAlt(false);
    }
  };

  return (
    <div class="snapsay-tray" role="list">
      {items.map((item, idx) => {
        const previewSrc = item.localPreviewUrl || item.previewUrl || '';
        return (
          <div key={item.localId} class={`snapsay-tray-card is-${item.status}`} role="listitem">
            <div class="snapsay-tray-media">
              {item.kind === 'image' && previewSrc ? (
                <img src={previewSrc} alt={item.altText} class="snapsay-tray-thumb" />
              ) : (
                <span class="snapsay-tray-kind-pill">
                  {item.kind === 'audio' ? t('voice', 'Voice') : t('video', 'Video')}
                  {item.durationMs ? ` · ${formatDuration(item.durationMs)}` : ''}
                </span>
              )}

              {item.status === 'uploading' && (
                <div class="snapsay-progress" role="progressbar" aria-valuenow={item.progress} aria-valuemin={0} aria-valuemax={100}>
                  <span class="snapsay-progress-fill" style={{ inlineSize: `${item.progress}%` }} />
                </div>
              )}
            </div>

            {item.status === 'error' && (
              <div class="snapsay-tray-error">
                <span>{item.errorMessage || t('connectionLost', 'Upload failed.')}</span>
                <button type="button" class="snapsay-btn snapsay-btn--small" onClick={() => onRetry(item.localId)}>
                  {t('retry', 'Retry')}
                </button>
              </div>
            )}

            <div class="snapsay-tray-controls">
              {item.status === 'staged' && item.kind === 'image' && editingAltId !== item.localId && (
                <button
                  type="button"
                  class="snapsay-btn snapsay-btn--small"
                  onClick={() => startAltEdit(item)}
                >
                  {item.altText ? 'ALT ✓' : t('addAltText', 'Alt')}
                </button>
              )}

              {items.length > 1 && idx > 0 && (
                <button
                  type="button"
                  class="snapsay-icon-btn"
                  aria-label={t('moveLeft', 'Move earlier')}
                  onClick={() => onMove(idx, idx - 1)}
                >
                  ←
                </button>
              )}
              {items.length > 1 && idx < items.length - 1 && (
                <button
                  type="button"
                  class="snapsay-icon-btn"
                  aria-label={t('moveRight', 'Move later')}
                  onClick={() => onMove(idx, idx + 1)}
                >
                  →
                </button>
              )}

              <button
                type="button"
                class="snapsay-icon-btn snapsay-icon-btn--remove"
                aria-label={t('remove', 'Remove attachment')}
                onClick={() => onRemove(item.localId)}
              >
                ×
              </button>
            </div>

            {editingAltId === item.localId && (
              <div class="snapsay-alt-editor">
                <input
                  type="text"
                  maxLength={500}
                  value={altDraft}
                  placeholder={t('altPlaceholder', 'Describe this photo…')}
                  onInput={(e) => setAltDraft((e.target as HTMLInputElement).value)}
                />
                <button
                  type="button"
                  class="snapsay-btn snapsay-btn--small"
                  disabled={savingAlt}
                  onClick={() => void commitAlt(item.localId)}
                >
                  {t('saveAltText', 'Save')}
                </button>
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
