import { describe, expect, it, vi } from 'vitest';
import { SnapsayApiClient } from '@shared/api';
import { uploadFileInChunks } from '@composer/uploader';

function jsonResponse(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  });
}

describe('SnapsayApiClient and chunked uploader', () => {
  it('handles multi-chunk upload, WAF 405 POST fallback, and 409 offset resume', async () => {
    const calls: Array<{ method: string; url: string }> = [];
    let chunkAttempt = 0;

    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = init?.method ?? 'GET';
      calls.push({ method, url });

      if (url.endsWith('/uploads/sessions') && method === 'POST') {
        return jsonResponse(
          {
            session_uuid: 's-1',
            session_token: 'tok-abc',
            strategy: 'chunked',
            chunk_size: 5,
            received_bytes: 0,
            expires_at: '2030-01-01T00:00:00Z',
          },
          201,
        );
      }

      if (url.endsWith('/uploads/sessions/s-1/chunks')) {
        chunkAttempt += 1;
        // Attempt 1: WAF rejects PUT with 405 -> uploader must switch to POST multipart!
        if (chunkAttempt === 1 && method === 'PUT') {
          return jsonResponse({ code: 'waf_blocked', message: 'Method Not Allowed' }, 405);
        }
        // Attempt 2: POST fallback succeeds for bytes 0..5.
        if (chunkAttempt === 2 && method === 'POST') {
          return jsonResponse({
            received_bytes: 5,
            declared_size: 10,
            remaining_bytes: 5,
            expires_at: '2030-01-01T00:00:00Z',
          });
        }
        // Attempt 3: server reports 409 offset mismatch -> uploader resumes from expected_offset=5.
        if (chunkAttempt === 3 && method === 'POST') {
          return jsonResponse(
            {
              code: 'snapsay_offset_mismatch',
              message: 'Offset mismatch',
              data: { expected_offset: 5 },
            },
            409,
          );
        }
        // Attempt 4: final chunk succeeds.
        return jsonResponse({
          received_bytes: 10,
          declared_size: 10,
          remaining_bytes: 0,
          expires_at: '2030-01-01T00:00:00Z',
        });
      }

      if (url.endsWith('/uploads/sessions/s-1/complete') && method === 'POST') {
        return jsonResponse(
          {
            uuid: 'm-1',
            kind: 'image',
            source: 'upload',
            mime_type: 'image/jpeg',
            size_bytes: 10,
            duration_ms: null,
            width: 100,
            height: 100,
            alt_text: '',
            waveform_peaks: null,
            claim_token: 'claim-1',
            preview_url: 'https://example.com/stream',
            thumb_url: null,
            expires_at: '2030-01-01T00:00:00Z',
          },
          201,
        );
      }

      return jsonResponse({}, 404);
    });

    const api = new SnapsayApiClient({
      restUrl: 'https://example.com/wp-json/snapsay/v1',
      ajaxUrl: 'https://example.com/wp-admin/admin-ajax.php',
      fetchImpl: mockFetch as unknown as typeof fetch,
    });

    const blob = new Blob(['0123456789'], { type: 'image/jpeg' });
    const result = await uploadFileInChunks(api, {
      file: blob,
      kind: 'image',
      source: 'upload',
      contextType: 'post',
      contextId: 42,
      uploadTicket: 'ticket-1',
      backoffBaseMs: 1,
    });

    expect(result.uuid).toBe('m-1');
    expect(result.claim_token).toBe('claim-1');
    // Verify PUT was tried once, then POST fallback used for all subsequent chunk calls.
    const chunkMethods = calls.filter((c) => c.url.endsWith('/chunks')).map((c) => c.method);
    expect(chunkMethods).toEqual(['PUT', 'POST', 'POST', 'POST']);
  });

  it('self-heals stale WP REST nonce on 403 rest_cookie_invalid_nonce', async () => {
    let configCalls = 0;

    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes('action=rest-nonce')) {
        return new Response('fresh_nonce_999', { status: 200 });
      }
      if (url.includes('/composer/config')) {
        configCalls += 1;
        const headers = new Headers(init?.headers);
        if (headers.get('X-WP-Nonce') === 'stale_nonce') {
          return jsonResponse({ code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed' }, 403);
        }
        return jsonResponse({ enabled: true, denied_reason: null, upload_ticket: 't1', limits: null }, 200);
      }
      return jsonResponse({}, 404);
    });

    const api = new SnapsayApiClient({
      restUrl: 'https://example.com/wp-json/snapsay/v1',
      ajaxUrl: 'https://example.com/wp-admin/admin-ajax.php',
      nonce: 'stale_nonce',
      fetchImpl: mockFetch as unknown as typeof fetch,
    });

    const config = await api.fetchConfig('post', 42);
    expect(config.enabled).toBe(true);
    expect(configCalls).toBe(2);
    expect(api.getNonce()).toBe('fresh_nonce_999');
  });

  it('starts a fresh session on retry when the previous session is no longer open', async () => {
    const calls: Array<{ method: string; url: string }> = [];

    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = init?.method ?? 'GET';
      calls.push({ method, url });

      if (url.endsWith('/uploads/sessions/s-old') && method === 'GET') {
        return jsonResponse({
          session_uuid: 's-old',
          status: 'rejected',
          strategy: 'chunked',
          received_bytes: 6,
          declared_size: 6,
          chunk_size: 1024,
          expires_at: '2030-01-01T00:00:00Z',
        });
      }

      if (url.endsWith('/uploads/sessions') && method === 'POST') {
        return jsonResponse(
          {
            session_uuid: 's-new',
            session_token: 'tok-new',
            strategy: 'chunked',
            chunk_size: 1024,
            received_bytes: 0,
            expires_at: '2030-01-01T00:00:00Z',
          },
          201,
        );
      }

      if (url.endsWith('/uploads/sessions/s-new/chunks') && method === 'PUT') {
        return jsonResponse({
          received_bytes: 6,
          declared_size: 6,
          remaining_bytes: 0,
          expires_at: '2030-01-01T00:00:00Z',
        });
      }

      if (url.endsWith('/uploads/sessions/s-new/complete') && method === 'POST') {
        return jsonResponse(
          {
            uuid: 'm-new',
            kind: 'audio',
            source: 'recording',
            mime_type: 'audio/mp4',
            size_bytes: 6,
            duration_ms: 1500,
            width: null,
            height: null,
            alt_text: '',
            waveform_peaks: null,
            claim_token: 'claim-new',
            preview_url: 'https://example.com/stream',
            thumb_url: null,
            expires_at: '2030-01-01T00:00:00Z',
          },
          201,
        );
      }

      return jsonResponse({}, 404);
    });

    const api = new SnapsayApiClient({
      restUrl: 'https://example.com/wp-json/snapsay/v1',
      ajaxUrl: 'https://example.com/wp-admin/admin-ajax.php',
      fetchImpl: mockFetch as unknown as typeof fetch,
    });

    const onSessionCreated = vi.fn();
    const result = await uploadFileInChunks(api, {
      file: new Blob(['123456'], { type: 'audio/mp4' }),
      kind: 'audio',
      source: 'recording',
      contextType: 'post',
      contextId: 1,
      uploadTicket: 'ticket-1',
      resumeSession: {
        sessionUuid: 's-old',
        sessionToken: 'tok-old',
        chunkSize: 1024,
      },
      onSessionCreated,
    });

    expect(result.uuid).toBe('m-new');
    expect(onSessionCreated).toHaveBeenCalledWith({
      sessionUuid: 's-new',
      sessionToken: 'tok-new',
      chunkSize: 1024,
    });
    expect(calls.some((c) => c.url.includes('/s-old/complete'))).toBe(false);
  });

  it('completes presigned multipart direct-to-cloud uploads with ETag capture', async () => {
    const completeBodies: unknown[] = [];
    const partRequests: Array<{ url: string; credentials?: RequestCredentials }> = [];

    const mockFetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      const method = init?.method ?? 'GET';

      if (url.endsWith('/uploads/sessions') && method === 'POST') {
        return jsonResponse(
          {
            session_uuid: 's-pre',
            session_token: 'tok-pre',
            strategy: 'presigned',
            chunk_size: 4,
            received_bytes: 0,
            expires_at: '2030-01-01T00:00:00Z',
            parts_endpoint: 'https://example.com/wp-json/snapsay/v1/uploads/sessions/s-pre/parts',
          },
          201,
        );
      }

      if (url.endsWith('/uploads/sessions/s-pre/parts') && method === 'POST') {
        return jsonResponse({
          parts: [
            { part_number: 1, url: 'https://r2.example.com/bucket/tmp?partNumber=1&sig=aaa' },
            { part_number: 2, url: 'https://r2.example.com/bucket/tmp?partNumber=2&sig=bbb' },
          ],
        });
      }

      if (url.startsWith('https://r2.example.com/') && method === 'PUT') {
        partRequests.push({ url, credentials: init?.credentials });
        const partNum = url.includes('partNumber=1') ? '1' : '2';
        return new Response('', { status: 200, headers: { ETag: `"etag-${partNum}"` } });
      }

      if (url.endsWith('/uploads/sessions/s-pre/complete') && method === 'POST') {
        completeBodies.push(JSON.parse(String(init?.body ?? '{}')));
        return jsonResponse(
          {
            uuid: 'm-pre',
            kind: 'video',
            source: 'upload',
            mime_type: 'video/mp4',
            size_bytes: 7,
            duration_ms: 3000,
            width: 1280,
            height: 720,
            alt_text: '',
            waveform_peaks: null,
            claim_token: 'claim-pre',
            preview_url: 'https://r2.example.com/signed',
            thumb_url: null,
            expires_at: '2030-01-01T00:00:00Z',
          },
          201,
        );
      }

      return jsonResponse({}, 404);
    });

    const api = new SnapsayApiClient({
      restUrl: 'https://example.com/wp-json/snapsay/v1',
      ajaxUrl: 'https://example.com/wp-admin/admin-ajax.php',
      fetchImpl: mockFetch as unknown as typeof fetch,
    });

    const result = await uploadFileInChunks(api, {
      file: new Blob(['1234567'], { type: 'video/mp4' }),
      kind: 'video',
      source: 'upload',
      contextType: 'post',
      contextId: 10,
      uploadTicket: 'ticket-pre',
      backoffBaseMs: 1,
    });

    expect(result.uuid).toBe('m-pre');
    expect(partRequests).toHaveLength(2);
    expect(partRequests.every((r) => r.credentials === 'omit')).toBe(true);
    expect(completeBodies[0]).toEqual({
      alt_text: '',
      waveform_peaks: null,
      parts: [
        { part_number: 1, etag: '"etag-1"' },
        { part_number: 2, etag: '"etag-2"' },
      ],
    });
  });
});
