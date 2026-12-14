export type MediaKind = 'image' | 'audio' | 'video';
export type MediaSource = 'upload' | 'recording';
export type StorageZone = 'private' | 'public';

export interface MediaLimits {
  max_total_items: number;
  max_recordings_per_comment: number;
}

export interface ComposerConfigResponse {
  enabled: boolean;
  denied_reason: { code: string; message: string } | null;
  upload_ticket: string | null;
  allow_media_only: boolean;
  requires_moderation: boolean;
  consent_text: string | null;
  strategy: 'chunked' | 'presigned';
  chunk_size: number;
  limits: MediaLimits;
}
