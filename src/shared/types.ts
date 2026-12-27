export type MediaKind = 'image' | 'audio' | 'video';
export type MediaSource = 'upload' | 'recording';
export type StorageZone = 'private' | 'public';

export interface ImageKindLimits {
  enabled: boolean;
  max_count: number;
  max_bytes: number;
  accept: string[];
}

export interface TimedKindLimits {
  enabled: boolean;
  allow_upload: boolean;
  allow_record: boolean;
  max_count: number;
  max_bytes: number;
  max_duration_ms: number;
  accept: string[];
}

export interface MediaLimits {
  max_total_items: number;
  max_recordings_per_comment: number;
  image: ImageKindLimits;
  audio: TimedKindLimits;
  video: TimedKindLimits;
}

export interface ComposerConfigResponse {
  enabled: boolean;
  denied_reason: { code: string; message: string } | null;
  upload_ticket: string | null;
  allow_media_only: boolean;
  requires_moderation: boolean;
  consent_text: string | null;
  strategy: 'chunked' | 'presigned';
  strategy_by_kind?: Record<MediaKind, 'chunked' | 'presigned'>;
  chunk_size: number;
  limits: MediaLimits | null;
}

export interface PresignedPartDescriptor {
  part_number: number;
  url: string;
}

export interface CompletedPartDescriptor {
  part_number: number;
  etag: string;
}

export interface UploadSessionResponse {
  session_uuid: string;
  session_token: string;
  strategy: 'chunked' | 'presigned';
  chunk_size: number;
  received_bytes: number;
  expires_at: string;
  parts_endpoint?: string;
}

export interface SessionStatusResponse {
  session_uuid: string;
  status: string;
  strategy: 'chunked' | 'presigned';
  received_bytes: number;
  declared_size: number;
  chunk_size: number;
  expires_at: string;
}

export interface ChunkProgressResponse {
  received_bytes: number;
  declared_size: number;
  remaining_bytes: number;
  expires_at: string;
}

export interface CompleteSessionResponse {
  uuid: string;
  kind: MediaKind;
  source: MediaSource;
  mime_type: string;
  size_bytes: number;
  duration_ms: number | null;
  width: number | null;
  height: number | null;
  alt_text: string;
  waveform_peaks: number[] | null;
  claim_token: string;
  preview_url: string;
  thumb_url: string | null;
  expires_at: string;
}

export interface DraftStagedItem {
  uuid: string;
  kind: MediaKind;
  source: MediaSource;
  mime_type: string;
  size_bytes: number;
  duration_ms: number | null;
  width: number | null;
  height: number | null;
  alt_text: string;
  waveform_peaks: number[] | null;
  claim_token: string;
  preview_url: string;
  expires_at: string;
}

export interface ComposerToolMeta {
  kind: MediaKind;
  source: MediaSource;
  durationMs?: number;
  waveformPeaks?: number[];
}

export interface ComposerToolApi {
  addFile: (file: Blob, meta: ComposerToolMeta) => void;
  getLimits: () => MediaLimits | null;
  getState: () => { itemCount: number; busy: boolean };
  i18n: (key: string, fallback: string) => string;
}

export interface ComposerToolDefinition {
  id: string;
  label: string;
  icon?: string;
  kinds: MediaKind[];
  order?: number;
  isSupported?: () => boolean;
  mount: (el: HTMLElement, api: ComposerToolApi) => () => void;
}

declare global {
  interface Window {
    snapsayConfig?: {
      i18n?: Record<string, string>;
    };
    snapsay?: {
      composer: {
        registerTool: (tool: ComposerToolDefinition) => void;
        getTools: () => ComposerToolDefinition[];
        subscribe: (listener: () => void) => () => void;
      };
    };
  }
}
