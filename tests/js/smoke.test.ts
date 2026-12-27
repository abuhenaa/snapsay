import { render } from 'preact';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { initSnapsayLoader } from '@composer/loader';
import { mountComposer } from '@composer/index';

describe('Snapsay lazy composer loader', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('registers triggers without mounting the composer before interaction', () => {
    const container = document.createElement('div');
    container.innerHTML =
      '<div class="snapsay-composer-shell" data-snapsay-context-type="post" data-snapsay-context-id="42"></div>';

    initSnapsayLoader(container);

    const shell = container.querySelector('[data-snapsay-context-id="42"]');
    expect(shell).not.toBeNull();
    expect(shell?.querySelector('[data-snapsay-mounted="1"]')).toBeNull();
  });

  it('clears static shell fallback input and keeps file inputs hidden on mount', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValue({
        ok: true,
        status: 200,
        json: async () => ({
          enabled: true,
          upload_ticket: 'ticket-123',
          chunk_size: 1048576,
          consent_text: '',
          limits: {
            max_total_items: 5,
            max_recordings_per_comment: 1,
            image: { enabled: true, max_count: 5, max_bytes: 10485760, accept: ['image/jpeg'] },
            audio: { enabled: true, max_bytes: 10485760, max_duration_ms: 60000, allow_record: true, allow_upload: true, accept: ['audio/webm'] },
            video: { enabled: true, max_bytes: 26214400, max_duration_ms: 60000, allow_record: true, allow_upload: true, accept: ['video/webm'] },
          },
        }),
      }),
    );

    const shell = document.createElement('div');
    shell.className = 'snapsay-root snapsay-composer-shell';
    shell.innerHTML =
      '<div class="snapsay-toolbar"><button type="button" data-snapsay-action="photo">Photo</button></div><input type="hidden" name="snapsay_tokens" value="[]" />';

    mountComposer(shell, {
      contextType: 'post',
      contextId: 1,
      restUrl: 'http://example.test/wp-json/snapsay/v1',
      ajaxUrl: 'http://example.test/wp-admin/admin-ajax.php',
    });

    await vi.waitFor(() => {
      expect(shell.querySelectorAll('input[type="file"]').length).toBe(3);
    });

    expect(shell.querySelectorAll('input[name="snapsay_tokens"]').length).toBe(1);
    shell.querySelectorAll<HTMLInputElement>('input[type="file"]').forEach((input) => {
      expect(input.hidden).toBe(true);
      expect(input.classList.contains('snapsay-file-input')).toBe(true);
      expect(input.style.display).toBe('none');
    });

    render(null, shell);
  });
});
