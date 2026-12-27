import { SnapsayApiError, type SnapsayErrorEnvelope } from './errors';
import type {
  ChunkProgressResponse,
  CompletedPartDescriptor,
  CompleteSessionResponse,
  ComposerConfigResponse,
  MediaKind,
  MediaSource,
  PresignedPartDescriptor,
  SessionStatusResponse,
  UploadSessionResponse,
} from './types';

export interface ApiClientOptions {
  restUrl: string;
  ajaxUrl: string;
  nonce?: string;
  fetchImpl?: typeof fetch;
}

export class SnapsayApiClient {
  private readonly restUrl: string;
  private readonly ajaxUrl: string;
  private nonce: string | null;
  private readonly fetchFn: typeof fetch;

  constructor(options: ApiClientOptions) {
    this.restUrl = options.restUrl.replace(/\/+$/, '');
    this.ajaxUrl = options.ajaxUrl;
    this.nonce = options.nonce && options.nonce.length > 0 ? options.nonce : null;
    this.fetchFn = options.fetchImpl ?? globalThis.fetch.bind(globalThis);
  }

  public getNonce(): string | null {
    return this.nonce;
  }

  public async fetchConfig(contextType: string, contextId: number): Promise<ComposerConfigResponse> {
    const query = new URLSearchParams({
      context_type: contextType,
      context_id: String(contextId),
    });
    return this.requestJson<ComposerConfigResponse>(`/composer/config?${query.toString()}`, {
      method: 'GET',
    });
  }

  public async createSession(payload: {
    upload_ticket: string;
    context_type: string;
    context_id: number;
    kind: MediaKind;
    source: MediaSource;
    declared_mime: string;
    declared_size: number;
    declared_duration_ms?: number | null;
  }): Promise<UploadSessionResponse> {
    return this.requestJson<UploadSessionResponse>('/uploads/sessions', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
  }

  public async getSessionStatus(
    sessionUuid: string,
    sessionToken: string,
  ): Promise<SessionStatusResponse> {
    return this.requestJson<SessionStatusResponse>(
      `/uploads/sessions/${encodeURIComponent(sessionUuid)}`,
      {
        method: 'GET',
        headers: { 'X-Snapsay-Session-Token': sessionToken },
      },
    );
  }

  public async uploadChunkPut(
    sessionUuid: string,
    sessionToken: string,
    offset: number,
    chunk: Blob,
    signal?: AbortSignal,
  ): Promise<ChunkProgressResponse> {
    return this.requestJson<ChunkProgressResponse>(
      `/uploads/sessions/${encodeURIComponent(sessionUuid)}/chunks`,
      {
        method: 'PUT',
        headers: {
          'Content-Type': 'application/octet-stream',
          'X-Snapsay-Session-Token': sessionToken,
          'Upload-Offset': String(offset),
        },
        body: chunk,
        signal,
      },
    );
  }

  public async uploadChunkPost(
    sessionUuid: string,
    sessionToken: string,
    offset: number,
    chunk: Blob,
    signal?: AbortSignal,
  ): Promise<ChunkProgressResponse> {
    const form = new FormData();
    form.append('chunk', chunk, 'chunk.bin');
    form.append('offset', String(offset));

    return this.requestJson<ChunkProgressResponse>(
      `/uploads/sessions/${encodeURIComponent(sessionUuid)}/chunks`,
      {
        method: 'POST',
        headers: {
          'X-Snapsay-Session-Token': sessionToken,
        },
        body: form,
        signal,
      },
    );
  }

  public async signPresignedParts(
    sessionUuid: string,
    sessionToken: string,
    partNumbers: number[],
    signal?: AbortSignal,
  ): Promise<{ parts: PresignedPartDescriptor[] }> {
    return this.requestJson<{ parts: PresignedPartDescriptor[] }>(
      `/uploads/sessions/${encodeURIComponent(sessionUuid)}/parts`,
      {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Snapsay-Session-Token': sessionToken,
        },
        body: JSON.stringify({ part_numbers: partNumbers }),
        signal,
      },
    );
  }

  public async uploadPresignedPart(
    url: string,
    chunk: Blob,
    signal?: AbortSignal,
  ): Promise<{ etag: string }> {
    const res = await this.fetchFn(url, {
      method: 'PUT',
      body: chunk,
      credentials: 'omit',
      signal,
    });

    if (!res.ok) {
      throw new SnapsayApiError(
        res.status,
        `presigned_http_${res.status}`,
        `Direct cloud part upload failed with status ${res.status}`,
        {},
      );
    }

    const rawEtag = res.headers?.get('ETag') ?? res.headers?.get('etag') ?? '';
    return { etag: rawEtag.trim() };
  }

  public async completeSession(
    sessionUuid: string,
    sessionToken: string,
    body: { alt_text?: string; waveform_peaks?: number[] | null; parts?: CompletedPartDescriptor[] },
    signal?: AbortSignal,
  ): Promise<CompleteSessionResponse> {
    return this.requestJson<CompleteSessionResponse>(
      `/uploads/sessions/${encodeURIComponent(sessionUuid)}/complete`,
      {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Snapsay-Session-Token': sessionToken,
        },
        body: JSON.stringify(body),
        signal,
      },
    );
  }

  public async abortSession(sessionUuid: string, sessionToken: string): Promise<void> {
    await this.requestJson<unknown>(`/uploads/sessions/${encodeURIComponent(sessionUuid)}`, {
      method: 'DELETE',
      headers: { 'X-Snapsay-Session-Token': sessionToken },
    });
  }

  public async updateStagedAltText(
    uuid: string,
    claimToken: string,
    altText: string,
  ): Promise<{ uuid: string; alt_text: string }> {
    return this.requestJson<{ uuid: string; alt_text: string }>(
      `/media/staged/${encodeURIComponent(uuid)}`,
      {
        method: 'PATCH',
        headers: {
          'Content-Type': 'application/json',
          'X-Snapsay-Claim-Token': claimToken,
        },
        body: JSON.stringify({ alt_text: altText }),
      },
    );
  }

  public async discardStagedMedia(uuid: string, claimToken: string): Promise<void> {
    await this.requestJson<unknown>(`/media/staged/${encodeURIComponent(uuid)}`, {
      method: 'DELETE',
      headers: { 'X-Snapsay-Claim-Token': claimToken },
    });
  }

  private async requestJson<T>(
    path: string,
    init: RequestInit,
    retriedNonce = false,
  ): Promise<T> {
    const headers = new Headers(init.headers);
    if (this.nonce) {
      headers.set('X-WP-Nonce', this.nonce);
    }

    const res = await this.fetchFn(`${this.restUrl}${path}`, {
      ...init,
      headers,
      credentials: 'same-origin',
    });

    const refreshed = res.headers?.get('X-WP-Nonce');
    if (refreshed && refreshed.length > 0) {
      this.nonce = refreshed;
    }

    if (res.ok) {
      return (await res.json()) as T;
    }

    let envelope: SnapsayErrorEnvelope = {};
    try {
      envelope = (await res.json()) as SnapsayErrorEnvelope;
    } catch {
      // Non-JSON WAF or server error page.
    }

    const code = typeof envelope.code === 'string' ? envelope.code : `http_${res.status}`;
    const message =
      typeof envelope.message === 'string' && envelope.message.length > 0
        ? envelope.message
        : `Request failed with status ${res.status}`;
    const data =
      envelope.data && typeof envelope.data === 'object' ? envelope.data : {};

    // Self-heal stale WP REST nonces (tab left open > 24h) via WP Core's rest-nonce endpoint.
    if (res.status === 403 && code === 'rest_cookie_invalid_nonce' && !retriedNonce) {
      const freshNonce = await this.refreshRestNonce();
      if (freshNonce) {
        this.nonce = freshNonce;
        return this.requestJson<T>(path, init, true);
      }
    }

    throw new SnapsayApiError(res.status, code, message, data);
  }

  private async refreshRestNonce(): Promise<string | null> {
    if (!this.ajaxUrl) {
      return null;
    }
    try {
      const sep = this.ajaxUrl.includes('?') ? '&' : '?';
      const res = await this.fetchFn(`${this.ajaxUrl}${sep}action=rest-nonce`, {
        method: 'GET',
        credentials: 'same-origin',
      });
      if (!res.ok) {
        return null;
      }
      const text = (await res.text()).trim();
      return text.length > 0 && text !== '0' ? text : null;
    } catch {
      return null;
    }
  }
}
