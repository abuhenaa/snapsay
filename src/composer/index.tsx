import { render } from 'preact';
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { SnapsayApiClient } from '@shared/api';
import { SnapsayApiError } from '@shared/errors';
import { t } from '@shared/i18n';
import type {
  ComposerConfigResponse,
  ComposerToolDefinition,
  MediaKind,
  MediaSource,
} from '@shared/types';
import { AttachmentTray } from './components/AttachmentTray';
import { AudioRecorder } from './components/AudioRecorder';
import { VideoRecorder } from './components/VideoRecorder';
import {
  extractAudioWaveformPeaks,
  resizeImageIfNeeded,
} from './media-utils';
import {
  ensureSnapsayGlobal,
  getRegisteredComposerTools,
  subscribeComposerTools,
} from './registry';
import {
  averageUploadProgress,
  canAddItem,
  clearDraftFromStorage,
  hasUploadingItems,
  reorderItems,
  restoreDraftFromStorage,
  saveDraftToStorage,
  serializeClaimTokens,
  type TrayItem,
} from './state';
import { UploadAbortedError, uploadFileInChunks } from './uploader';

export interface ComposerMountOptions {
  contextType: string;
  contextId: number;
  restUrl: string;
  ajaxUrl: string;
  nonce?: string;
  initialAction?: 'photo' | 'voice' | 'video' | null;
  initialFiles?: File[];
}

type ActivePanel = 'none' | 'audio' | 'video' | `tool:${string}`;

function ComposerIsland({
  contextType,
  contextId,
  restUrl,
  ajaxUrl,
  nonce,
  initialAction = null,
  initialFiles = [],
  hostEl,
}: ComposerMountOptions & { hostEl: HTMLElement }) {
  const api = useMemo(
    () => new SnapsayApiClient({ restUrl, ajaxUrl, nonce }),
    [restUrl, ajaxUrl, nonce],
  );

  const [config, setConfig] = useState<ComposerConfigResponse | null>(null);
  const [loadingConfig, setLoadingConfig] = useState(true);
  const [items, setItems] = useState<TrayItem[]>(() =>
    restoreDraftFromStorage(contextType, contextId),
  );
  const [activePanel, setActivePanel] = useState<ActivePanel>('none');
  const [consentChecked, setConsentChecked] = useState(false);
  const [feedback, setFeedback] = useState<string>('');
  const [liveMessage, setLiveMessage] = useState<string>('');
  const [pendingSubmit, setPendingSubmit] = useState(false);
  const [customTools, setCustomTools] = useState<ComposerToolDefinition[]>(() =>
    getRegisteredComposerTools(),
  );

  const imageInputRef = useRef<HTMLInputElement | null>(null);
  const audioInputRef = useRef<HTMLInputElement | null>(null);
  const videoInputRef = useRef<HTMLInputElement | null>(null);
  const customMountRef = useRef<HTMLDivElement | null>(null);
  const controllersRef = useRef<Map<string, AbortController>>(new Map());
  const itemsRef = useRef<TrayItem[]>(items);
  const activePanelRef = useRef<ActivePanel>(activePanel);
  const consentRef = useRef<boolean>(consentChecked);
  const configRef = useRef<ComposerConfigResponse | null>(config);
  const pendingActionUsedRef = useRef(false);

  itemsRef.current = items;
  activePanelRef.current = activePanel;
  consentRef.current = consentChecked;
  configRef.current = config;

  useEffect(() => {
    ensureSnapsayGlobal();
    return subscribeComposerTools(() => setCustomTools(getRegisteredComposerTools()));
  }, []);

  useEffect(() => {
    let active = true;
    setLoadingConfig(true);
    api
      .fetchConfig(contextType, contextId)
      .then((res) => {
        if (active) {
          setConfig(res);
          setLoadingConfig(false);
        }
      })
      .catch(() => {
        if (active) {
          setLoadingConfig(false);
        }
      });
    return () => {
      active = false;
    };
  }, [api, contextType, contextId]);

  // Persist staged draft metadata to sessionStorage for classic POST back-navigation recovery.
  useEffect(() => {
    saveDraftToStorage(contextType, contextId, items);
  }, [contextType, contextId, items]);

  // Auto-submit once queued uploads finish after user clicked Submit.
  useEffect(() => {
    if (!pendingSubmit) {
      return;
    }
    if (hasUploadingItems(items)) {
      return;
    }
    const form = hostEl.closest('form');
    setPendingSubmit(false);
    const hasErrors = items.some((item) => item.status === 'error');
    if (hasErrors || !form) {
      return;
    }
    const hasStaged = items.some((item) => item.status === 'staged');
    if (hasStaged && configRef.current?.consent_text && !consentRef.current) {
      setFeedback(
        t('consentRequired', 'Please accept the attachment consent checkbox before submitting.'),
      );
      return;
    }
    clearDraftFromStorage(contextType, contextId);
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit();
    } else {
      form.submit();
    }
  }, [pendingSubmit, items, hostEl, contextType, contextId]);

  const startUploadForItem = (
    localId: string,
    file: Blob,
    kind: MediaKind,
    source: MediaSource,
    durationMs: number | null,
    waveformPeaks: number[] | null,
    resumeSession?: { sessionUuid: string; sessionToken: string; chunkSize: number },
  ) => {
    const currentConfig = configRef.current;
    if (!currentConfig?.upload_ticket) {
      return;
    }

    const controller = new AbortController();
    controllersRef.current.set(localId, controller);

    void uploadFileInChunks(api, {
      file,
      kind,
      source,
      contextType,
      contextId,
      uploadTicket: currentConfig.upload_ticket,
      durationMs,
      waveformPeaks,
      resumeSession,
      signal: controller.signal,
      onSessionCreated: (session) => {
        setItems((prev) =>
          prev.map((it) =>
            it.localId === localId
              ? { ...it, sessionUuid: session.sessionUuid, sessionToken: session.sessionToken }
              : it,
          ),
        );
      },
      onProgress: (progress) => {
        setItems((prev) =>
          prev.map((it) => (it.localId === localId ? { ...it, progress } : it)),
        );
      },
    })
      .then((completed) => {
        controllersRef.current.delete(localId);
        setItems((prev) =>
          prev.map((it) =>
            it.localId === localId
              ? {
                  ...it,
                  status: 'staged',
                  progress: 100,
                  file: undefined,
                  mimeType: completed.mime_type,
                  sizeBytes: completed.size_bytes,
                  durationMs: completed.duration_ms,
                  width: completed.width,
                  height: completed.height,
                  altText: completed.alt_text,
                  waveformPeaks: completed.waveform_peaks,
                  uuid: completed.uuid,
                  claimToken: completed.claim_token,
                  previewUrl: completed.preview_url,
                  expiresAt: completed.expires_at,
                  errorMessage: undefined,
                }
              : it,
          ),
        );
        setLiveMessage(t('uploadComplete', 'Upload complete.'));
      })
      .catch((err) => {
        controllersRef.current.delete(localId);
        if (err instanceof UploadAbortedError) {
          return;
        }
        const message =
          err instanceof SnapsayApiError
            ? err.message
            : t('connectionLost', 'Connection lost — retry upload.');
        setItems((prev) =>
          prev.map((it) =>
            it.localId === localId ? { ...it, status: 'error', errorMessage: message } : it,
          ),
        );
      });
  };

  const enqueueFile = async (
    rawFile: Blob,
    kind: MediaKind,
    source: MediaSource,
    durationMs: number | null = null,
    providedPeaks: number[] | null = null,
  ) => {
    const limits = configRef.current?.limits ?? null;
    const check = canAddItem(itemsRef.current, limits, kind);
    if (!check.ok) {
      if (check.code === 'max_recordings') {
        setFeedback(t('recordingLimitReached', '1 voice or video clip per comment.'));
      } else if (check.code === 'max_images') {
        setFeedback(t('photoLimitReached', 'Maximum number of photos attached.'));
      } else if (check.code === 'max_total') {
        setFeedback(t('photoLimitReached', 'Maximum number of attachments reached.'));
      }
      return;
    }

    // Reserve the slot synchronously before any async resize/waveform work so multi-file selects obey limits.
    const localId = `item-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const placeholder: TrayItem = {
      localId,
      status: 'uploading',
      kind,
      source,
      progress: 1,
      file: rawFile,
      mimeType: rawFile.type || 'application/octet-stream',
      sizeBytes: rawFile.size,
      durationMs,
      width: null,
      height: null,
      altText: '',
      waveformPeaks: providedPeaks,
    };

    itemsRef.current = [...itemsRef.current, placeholder];
    setItems(itemsRef.current);
    setActivePanel('none');
    setFeedback('');

    let blob: Blob = rawFile;
    if (kind === 'image' && rawFile instanceof File) {
      blob = await resizeImageIfNeeded(rawFile, 2048);
    }

    const maxBytes =
      kind === 'image'
        ? limits?.image.max_bytes
        : kind === 'audio'
          ? limits?.audio.max_bytes
          : limits?.video.max_bytes;

    if (maxBytes && blob.size > maxBytes) {
      itemsRef.current = itemsRef.current.filter((it) => it.localId !== localId);
      setItems(itemsRef.current);
      setFeedback(`File exceeds the ${Math.round(maxBytes / 1048576)} MB limit.`);
      return;
    }

    let waveformPeaks = providedPeaks;
    if (kind === 'audio' && !waveformPeaks) {
      waveformPeaks = await extractAudioWaveformPeaks(blob, 64);
    }

    // Abort cleanly if the user removed this item while resizing/decoding was in flight.
    if (!itemsRef.current.some((it) => it.localId === localId)) {
      return;
    }

    const localPreviewUrl = kind === 'image' ? URL.createObjectURL(blob) : undefined;
    setItems((prev) =>
      prev.map((it) =>
        it.localId === localId
          ? {
              ...it,
              file: blob,
              mimeType: blob.type || 'application/octet-stream',
              sizeBytes: blob.size,
              waveformPeaks,
              localPreviewUrl,
            }
          : it,
      ),
    );
    startUploadForItem(localId, blob, kind, source, durationMs, waveformPeaks);
  };

  // Trigger initial action or picked files from the static shell once config loads.
  useEffect(() => {
    if (!config?.enabled || pendingActionUsedRef.current) {
      return;
    }
    if (initialFiles.length > 0) {
      pendingActionUsedRef.current = true;
      for (const file of initialFiles) {
        void enqueueFile(file, 'image', 'upload');
      }
      return;
    }
    if (!initialAction) {
      return;
    }
    pendingActionUsedRef.current = true;
    if (initialAction === 'photo') {
      imageInputRef.current?.click();
    } else if (initialAction === 'voice') {
      setActivePanel('audio');
    } else if (initialAction === 'video') {
      setActivePanel('video');
    }
  }, [config, initialAction, initialFiles]);

  // Attach form-level submit guard, drag-and-drop, and clipboard paste listeners.
  useEffect(() => {
    const form = hostEl.closest('form');
    if (!form) {
      return;
    }

    const onSubmit = (ev: Event) => {
      const currentItems = itemsRef.current;
      const currentPanel = activePanelRef.current;
      const currentConfig = configRef.current;

      if (currentPanel === 'audio' || currentPanel === 'video') {
        ev.preventDefault();
        setFeedback(
          t('finishRecordingFirst', 'Please finish or cancel your recording before submitting.'),
        );
        return;
      }

      if (hasUploadingItems(currentItems)) {
        ev.preventDefault();
        setPendingSubmit(true);
        setFeedback(
          `${t('finishingUpload', 'Finishing upload…')} ${averageUploadProgress(currentItems)}%`,
        );
        return;
      }

      const hasStaged = currentItems.some((item) => item.status === 'staged');
      if (hasStaged && currentConfig?.consent_text && !consentRef.current) {
        ev.preventDefault();
        setFeedback(
          t('consentRequired', 'Please accept the attachment consent checkbox before submitting.'),
        );
        return;
      }

      clearDraftFromStorage(contextType, contextId);
    };

    const onDragOver = (ev: DragEvent) => {
      if (ev.dataTransfer?.types.includes('Files')) {
        ev.preventDefault();
      }
    };

    const onDrop = (ev: DragEvent) => {
      const files = ev.dataTransfer?.files;
      if (!files || files.length === 0) {
        return;
      }
      ev.preventDefault();
      for (const file of Array.from(files)) {
        if (file.type.startsWith('image/')) {
          void enqueueFile(file, 'image', 'upload');
        } else if (file.type.startsWith('audio/')) {
          void enqueueFile(file, 'audio', 'upload');
        } else if (file.type.startsWith('video/')) {
          void enqueueFile(file, 'video', 'upload');
        }
      }
    };

    const onPaste = (ev: ClipboardEvent) => {
      const clipboardItems = ev.clipboardData?.items;
      if (!clipboardItems) {
        return;
      }
      for (const entry of Array.from(clipboardItems)) {
        if (entry.type.startsWith('image/')) {
          const file = entry.getAsFile();
          if (file) {
            ev.preventDefault();
            void enqueueFile(file, 'image', 'upload');
          }
        }
      }
    };

    form.addEventListener('submit', onSubmit);
    form.addEventListener('dragover', onDragOver);
    form.addEventListener('drop', onDrop);
    form.addEventListener('paste', onPaste);

    return () => {
      form.removeEventListener('submit', onSubmit);
      form.removeEventListener('dragover', onDragOver);
      form.removeEventListener('drop', onDrop);
      form.removeEventListener('paste', onPaste);
    };
  }, [hostEl, contextType, contextId]);

  // Mount framework-agnostic custom addon tool when selected.
  useEffect(() => {
    if (!activePanel.startsWith('tool:') || !customMountRef.current) {
      return;
    }
    const toolId = activePanel.slice(5);
    const tool = customTools.find((entry) => entry.id === toolId);
    if (!tool) {
      return;
    }
    const unmount = tool.mount(customMountRef.current, {
      addFile: (file, meta) => {
        void enqueueFile(file, meta.kind, meta.source, meta.durationMs ?? null, meta.waveformPeaks ?? null);
      },
      getLimits: () => configRef.current?.limits ?? null,
      getState: () => ({
        itemCount: itemsRef.current.length,
        busy: hasUploadingItems(itemsRef.current),
      }),
      i18n: t,
    });
    return () => {
      if (typeof unmount === 'function') {
        unmount();
      }
    };
  }, [activePanel, customTools]);

  const handleRemove = (localId: string) => {
    const target = items.find((it) => it.localId === localId);
    const controller = controllersRef.current.get(localId);
    if (controller) {
      controller.abort();
      controllersRef.current.delete(localId);
    }
    if (target?.localPreviewUrl) {
      URL.revokeObjectURL(target.localPreviewUrl);
    }
    if (target?.status === 'staged' && target.uuid && target.claimToken) {
      void api.discardStagedMedia(target.uuid, target.claimToken).catch(() => undefined);
    }
    setItems((prev) => prev.filter((it) => it.localId !== localId));
  };

  const handleRetry = (localId: string) => {
    const target = items.find((it) => it.localId === localId);
    if (!target || !target.file) {
      return;
    }
    setItems((prev) =>
      prev.map((it) =>
        it.localId === localId ? { ...it, status: 'uploading', errorMessage: undefined } : it,
      ),
    );
    const resume =
      target.sessionUuid && target.sessionToken
        ? {
            sessionUuid: target.sessionUuid,
            sessionToken: target.sessionToken,
            chunkSize: config?.chunk_size ?? 1048576,
          }
        : undefined;
    startUploadForItem(
      localId,
      target.file,
      target.kind,
      target.source,
      target.durationMs,
      target.waveformPeaks,
      resume,
    );
  };

  const handleSaveAlt = async (localId: string, altText: string) => {
    const target = items.find((it) => it.localId === localId);
    if (!target?.uuid || !target.claimToken) {
      return;
    }
    const updated = await api.updateStagedAltText(target.uuid, target.claimToken, altText);
    setItems((prev) =>
      prev.map((it) => (it.localId === localId ? { ...it, altText: updated.alt_text } : it)),
    );
  };

  const tokensJson = serializeClaimTokens(items);

  if (loadingConfig) {
    return (
      <div class="snapsay-composer" data-snapsay-mounted="1">
        <input type="hidden" name="snapsay_tokens" value={tokensJson} />
      </div>
    );
  }

  if (!config || !config.enabled) {
    if (config?.denied_reason?.code === 'snapsay_verified_owner_required') {
      return (
        <div class="snapsay-composer" data-snapsay-mounted="1">
          <p class="snapsay-inline-hint">{config.denied_reason.message}</p>
          <input type="hidden" name="snapsay_tokens" value="[]" />
        </div>
      );
    }
    return <input type="hidden" name="snapsay_tokens" value="[]" />;
  }

  const limits = config.limits;
  const canAddPhoto = canAddItem(items, limits, 'image').ok;
  const canAddAudio = canAddItem(items, limits, 'audio').ok;
  const canAddVideo = canAddItem(items, limits, 'video').ok;
  const hasStaged = items.some((it) => it.status === 'staged');

  return (
    <div
      class="snapsay-composer"
      data-snapsay-mounted="1"
      data-context-type={contextType}
      data-context-id={String(contextId)}
    >
      <input type="hidden" name="snapsay_tokens" value={tokensJson} />

      <div class="snapsay-toolbar" role="toolbar" aria-label="Attach media">
        {limits?.image.enabled && (
          <button
            type="button"
            class="snapsay-trigger"
            disabled={!canAddPhoto}
            title={!canAddPhoto ? t('photoLimitReached', 'Maximum photos attached.') : undefined}
            onClick={() => imageInputRef.current?.click()}
          >
            {t('photo', 'Photo')}
          </button>
        )}

        {limits?.audio.enabled && (
          <button
            type="button"
            class={`snapsay-trigger${activePanel === 'audio' ? ' is-active' : ''}`}
            disabled={!canAddAudio}
            title={
              !canAddAudio
                ? t('recordingLimitReached', '1 voice or video clip per comment.')
                : undefined
            }
            onClick={() => setActivePanel(activePanel === 'audio' ? 'none' : 'audio')}
          >
            {t('voice', 'Voice')}
          </button>
        )}

        {limits?.video.enabled && (
          <button
            type="button"
            class={`snapsay-trigger${activePanel === 'video' ? ' is-active' : ''}`}
            disabled={!canAddVideo}
            title={
              !canAddVideo
                ? t('recordingLimitReached', '1 voice or video clip per comment.')
                : undefined
            }
            onClick={() => setActivePanel(activePanel === 'video' ? 'none' : 'video')}
          >
            {t('video', 'Video')}
          </button>
        )}

        {customTools
          .filter((tool) => !tool.isSupported || tool.isSupported())
          .map((tool) => (
            <button
              key={tool.id}
              type="button"
              class={`snapsay-trigger${activePanel === `tool:${tool.id}` ? ' is-active' : ''}`}
              onClick={() =>
                setActivePanel(activePanel === `tool:${tool.id}` ? 'none' : `tool:${tool.id}`)
              }
            >
              {tool.icon && <span class="snapsay-trigger-icon" aria-hidden="true">{tool.icon}</span>}
              {tool.label}
            </button>
          ))}
      </div>

      <input
        ref={imageInputRef}
        type="file"
        class="snapsay-file-input"
        style={{ display: 'none' }}
        tabIndex={-1}
        aria-hidden="true"
        multiple
        hidden
        accept={limits?.image.accept.join(',') || 'image/jpeg,image/png,image/webp,image/gif'}
        onChange={(ev) => {
          const input = ev.target as HTMLInputElement;
          const files = input.files ? Array.from(input.files) : [];
          input.value = '';
          for (const file of files) {
            void enqueueFile(file, 'image', 'upload');
          }
        }}
      />

      <input
        ref={audioInputRef}
        type="file"
        class="snapsay-file-input"
        style={{ display: 'none' }}
        tabIndex={-1}
        aria-hidden="true"
        hidden
        accept={limits?.audio.accept.join(',') || 'audio/*'}
        onChange={(ev) => {
          const input = ev.target as HTMLInputElement;
          const file = input.files?.[0];
          input.value = '';
          if (file) {
            void enqueueFile(file, 'audio', 'upload');
          }
        }}
      />

      <input
        ref={videoInputRef}
        type="file"
        class="snapsay-file-input"
        style={{ display: 'none' }}
        tabIndex={-1}
        aria-hidden="true"
        hidden
        accept={limits?.video.accept.join(',') || 'video/*'}
        onChange={(ev) => {
          const input = ev.target as HTMLInputElement;
          const file = input.files?.[0];
          input.value = '';
          if (file) {
            void enqueueFile(file, 'video', 'upload');
          }
        }}
      />

      {activePanel === 'audio' && limits?.audio.enabled && (
        <AudioRecorder
          maxDurationMs={limits.audio.max_duration_ms}
          allowUpload={limits.audio.allow_upload}
          allowRecord={limits.audio.allow_record}
          accept={limits.audio.accept}
          onAttach={(blob, durationMs, peaks) => {
            void enqueueFile(blob, 'audio', 'recording', durationMs, peaks);
          }}
          onFallbackUpload={() => audioInputRef.current?.click()}
          onClose={() => setActivePanel('none')}
          onAnnounce={setLiveMessage}
        />
      )}

      {activePanel === 'video' && limits?.video.enabled && (
        <VideoRecorder
          maxDurationMs={limits.video.max_duration_ms}
          allowUpload={limits.video.allow_upload}
          allowRecord={limits.video.allow_record}
          onAttach={(blob, durationMs) => {
            void enqueueFile(blob, 'video', 'recording', durationMs, null);
          }}
          onFallbackUpload={() => videoInputRef.current?.click()}
          onClose={() => setActivePanel('none')}
          onAnnounce={setLiveMessage}
        />
      )}

      {activePanel.startsWith('tool:') && <div ref={customMountRef} class="snapsay-custom-tool" />}

      <AttachmentTray
        items={items}
        onRemove={handleRemove}
        onRetry={handleRetry}
        onMove={(from, to) => setItems((prev) => reorderItems(prev, from, to))}
        onSaveAltText={handleSaveAlt}
      />

      {hasStaged && config.consent_text && (
        <label class="snapsay-consent">
          <input
            type="checkbox"
            checked={consentChecked}
            onChange={(ev) => setConsentChecked((ev.target as HTMLInputElement).checked)}
          />
          <span>{config.consent_text}</span>
        </label>
      )}

      {feedback && (
        <p class="snapsay-feedback" role="alert">
          {feedback}
        </p>
      )}

      <span class="snapsay-sr-only" aria-live="polite">
        {liveMessage}
      </span>
    </div>
  );
}

export function mountComposer(el: HTMLElement, options: ComposerMountOptions): void {
  // Clear static shell children (toolbar + fallback snapsay_tokens="[]") so Preact owns the
  // mount root and never leaves a duplicate trailing hidden input that overrides submitted tokens.
  el.textContent = '';
  render(<ComposerIsland {...options} hostEl={el} />, el);
}
