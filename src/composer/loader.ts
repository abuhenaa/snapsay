/**
 * Ultra-lightweight (< 1.5 KB gz) lazy loader for Snapsay's Preact composer and public gallery players.
 * Zero composer or player chunks are downloaded on initial page load before interaction.
 */

import type { ComposerToolDefinition } from '@shared/types';

const SHELL_SELECTOR = '[data-snapsay-context-type][data-snapsay-context-id]';

function bootstrapToolQueue(): void {
  if (typeof window === 'undefined' || window.snapsay) {
    return;
  }
  const queued: ComposerToolDefinition[] = [];
  window.snapsay = {
    composer: {
      registerTool(tool: ComposerToolDefinition): void {
        queued.push(tool);
      },
      getTools(): ComposerToolDefinition[] {
        return [...queued];
      },
      subscribe(): () => void {
        return () => undefined;
      },
    },
  };
}

function attachLazyComposer(shell: HTMLElement): void {
  let loaded = false;

  const load = (
    action: 'photo' | 'voice' | 'video' | null = null,
    initialFiles: File[] = [],
  ): void => {
    if (loaded) {
      return;
    }
    loaded = true;

    const contextType = shell.dataset.snapsayContextType ?? 'post';
    const contextId = Number.parseInt(shell.dataset.snapsayContextId ?? '0', 10);
    const restUrl = shell.dataset.snapsayRestUrl ?? '/wp-json/snapsay/v1';
    const ajaxUrl = shell.dataset.snapsayAjaxUrl ?? '/wp-admin/admin-ajax.php';
    const nonce = shell.dataset.snapsayRestNonce;

    void import('./index').then(({ mountComposer }) => {
      mountComposer(shell, {
        contextType,
        contextId,
        restUrl,
        ajaxUrl,
        nonce,
        initialAction: action,
        initialFiles,
      });
    });
  };

  shell.addEventListener(
    'click',
    (ev) => {
      if (loaded) {
        return;
      }
      const btn = (ev.target as HTMLElement | null)?.closest<HTMLElement>('[data-snapsay-action]');
      const action = btn?.dataset.snapsayAction;
      if (action === 'photo') {
        // Open native picker synchronously inside the user gesture (Safari/Firefox safe).
        const input = document.createElement('input');
        input.type = 'file';
        input.multiple = true;
        input.accept = 'image/jpeg,image/png,image/webp,image/gif';
        input.addEventListener(
          'change',
          () => {
            const picked = input.files ? Array.from(input.files) : [];
            load(null, picked);
          },
          { once: true },
        );
        input.click();
        return;
      }
      if (action === 'voice' || action === 'video') {
        load(action);
      } else {
        load(null);
      }
    },
  );

  shell.addEventListener('dragenter', () => load(null), { once: true });

  // Pre-mount quietly when visitor focuses the comment form or drags/pastes onto it.
  const form = shell.closest('form');
  if (form) {
    form.addEventListener(
      'focusin',
      (ev) => {
        const target = ev.target as HTMLElement | null;
        if (!target?.closest('[data-snapsay-action]')) {
          load(null);
        }
      },
      { once: true },
    );
    form.addEventListener('dragenter', () => load(null), { once: true });
    form.addEventListener('paste', () => load(null), { once: true });
  }
}

function attachLazyGallery(root: ParentNode): void {
  const galleries = root.querySelectorAll<HTMLElement>('[data-snapsay-gallery]');
  if (galleries.length === 0) {
    return;
  }

  let playerPromise: Promise<typeof import('./player')> | null = null;
  const loadPlayer = () => {
    if (!playerPromise) {
      playerPromise = import('./player');
    }
    return playerPromise;
  };

  galleries.forEach((gallery) => {
    gallery.addEventListener('click', (ev) => {
      const target = ev.target as HTMLElement | null;
      const lightboxLink = target?.closest<HTMLAnchorElement>('[data-snapsay-lightbox]');
      if (lightboxLink) {
        ev.preventDefault();
        void loadPlayer().then(({ openLightbox }) => openLightbox(lightboxLink));
        return;
      }

      const audioItem = target?.closest<HTMLElement>('.snapsay-item--audio');
      if (audioItem && audioItem.dataset.snapsayEnhanced !== '1') {
        void loadPlayer().then(({ enhanceAudioItem }) => enhanceAudioItem(audioItem));
      }
    });

    gallery.addEventListener(
      'error',
      (ev) => {
        const el = ev.target as HTMLElement | null;
        const video = el?.tagName === 'VIDEO' ? (el as HTMLVideoElement) : el?.closest<HTMLVideoElement>('video');
        if (video) {
          void loadPlayer().then(({ showVideoCodecFallback }) => showVideoCodecFallback(video));
        }
      },
      true,
    );
  });
}

export function initSnapsayLoader(root: ParentNode = document): void {
  bootstrapToolQueue();
  root.querySelectorAll<HTMLElement>(SHELL_SELECTOR).forEach(attachLazyComposer);
  attachLazyGallery(root);
}

bootstrapToolQueue();

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initSnapsayLoader());
  } else {
    initSnapsayLoader();
  }
}
