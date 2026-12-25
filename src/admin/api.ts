import apiFetch from '@wordpress/api-fetch';

export interface AdminMediaItem {
  uuid: string;
  kind: 'image' | 'audio' | 'video';
  source: 'upload' | 'recording';
  mime_type: string;
  size_bytes: number;
  duration_ms: number | null;
  width: number | null;
  height: number | null;
  alt_text: string;
  checksum_sha256: string;
  status: string;
  is_hidden: boolean;
  hidden_reason: string | null;
  storage_driver: string;
  storage_zone: string;
  desired_zone: string;
  url: string;
  thumb_url: string | null;
  variants: Array<Record<string, unknown>>;
  attachable: { type: string; id: number; edit_url: string } | null;
  context: { type: string; id: number; title: string; post_type: string; view_url: string } | null;
  created_at: string;
  events?: Array<Record<string, unknown>>;
}

export interface AdminStats {
  total: number;
  attached: number;
  staged: number;
  hidden: number;
  pending_review: number;
  images: number;
  audio: number;
  video: number;
  storage_bytes: number;
}

export interface HealthCheckItem {
  id: string;
  label: string;
  status: 'good' | 'recommended' | 'critical';
  description: string;
  remediation: string;
}

export async function listAdminMedia(params: Record<string, string | number>): Promise<{
  items: AdminMediaItem[];
  total: number;
  totalPages: number;
}> {
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== '' && v !== 0 && v !== 'all') {
      qs.set(k, String(v));
    }
  });
  const res = (await apiFetch({
    path: `/snapsay/v1/admin/media?${qs.toString()}`,
    parse: false,
  })) as Response;
  const items = (await res.json()) as AdminMediaItem[];
  const total = Number.parseInt(res.headers.get('X-WP-Total') ?? String(items.length), 10);
  const totalPages = Number.parseInt(res.headers.get('X-WP-TotalPages') ?? '1', 10);
  return { items, total, totalPages };
}

export function getAdminMedia(uuid: string): Promise<AdminMediaItem> {
  return apiFetch<AdminMediaItem>({ path: `/snapsay/v1/admin/media/${encodeURIComponent(uuid)}` });
}

export function hideAdminMedia(uuid: string, reason = 'moderator'): Promise<AdminMediaItem> {
  return apiFetch<AdminMediaItem>({
    path: `/snapsay/v1/admin/media/${encodeURIComponent(uuid)}/hide`,
    method: 'POST',
    data: { reason },
  });
}

export function unhideAdminMedia(uuid: string): Promise<AdminMediaItem> {
  return apiFetch<AdminMediaItem>({
    path: `/snapsay/v1/admin/media/${encodeURIComponent(uuid)}/unhide`,
    method: 'POST',
  });
}

export function purgeAdminMedia(uuid: string): Promise<{ purged: boolean }> {
  return apiFetch<{ purged: boolean }>({
    path: `/snapsay/v1/admin/media/${encodeURIComponent(uuid)}`,
    method: 'DELETE',
  });
}

export function bulkModerateMedia(
  uuids: string[],
  action: 'hide' | 'unhide' | 'purge',
  reason?: string,
): Promise<{ succeeded: string[]; failed: Record<string, string> }> {
  return apiFetch({
    path: '/snapsay/v1/admin/media/bulk',
    method: 'POST',
    data: { uuids, action, reason },
  });
}

export function getAdminStats(): Promise<AdminStats> {
  return apiFetch<AdminStats>({ path: '/snapsay/v1/admin/stats' });
}

export function getAdminSettings(): Promise<Record<string, unknown>> {
  return apiFetch<Record<string, unknown>>({ path: '/snapsay/v1/admin/settings' });
}

export function updateAdminSettings(patch: Record<string, unknown>): Promise<Record<string, unknown>> {
  return apiFetch<Record<string, unknown>>({
    path: '/snapsay/v1/admin/settings',
    method: 'PATCH',
    data: patch,
  });
}

export function getAdminHealth(): Promise<{ checks: HealthCheckItem[] }> {
  return apiFetch<{ checks: HealthCheckItem[] }>({ path: '/snapsay/v1/admin/health' });
}

export function runAdminTool(
  action: 'sweep-orphans' | 'reconcile-zones' | 'rebuild-comment-meta',
): Promise<Record<string, unknown>> {
  return apiFetch<Record<string, unknown>>({
    path: `/snapsay/v1/admin/tools/${action}`,
    method: 'POST',
  });
}

export function formatBytes(bytes: number): string {
  if (bytes < 1024) {
    return `${bytes} B`;
  }
  if (bytes < 1048576) {
    return `${(bytes / 1024).toFixed(1)} KB`;
  }
  if (bytes < 1073741824) {
    return `${(bytes / 1048576).toFixed(1)} MB`;
  }
  return `${(bytes / 1073741824).toFixed(2)} GB`;
}
