import { describe, expect, it } from 'vitest';
import { openLightbox, showVideoCodecFallback } from '@composer/player';

describe('Public gallery Lightbox and video fallback', () => {
  it('opens an accessible modal dialog, navigates with arrow keys, and restores focus on Escape', () => {
    document.body.innerHTML = `
      <div class="snapsay-gallery" data-snapsay-gallery>
        <a href="https://example.com/1.jpg" data-snapsay-lightbox><img alt="First photo" /></a>
        <a href="https://example.com/2.jpg" data-snapsay-lightbox><img alt="Second photo" /></a>
      </div>
    `;

    const links = document.querySelectorAll<HTMLAnchorElement>('[data-snapsay-lightbox]');
    const first = links[0]!;

    openLightbox(first);

    const dialog = document.querySelector<HTMLElement>('[role="dialog"]');
    expect(dialog).not.toBeNull();
    expect(dialog?.getAttribute('aria-modal')).toBe('true');
    expect(dialog?.querySelector('img')?.getAttribute('alt')).toBe('First photo');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    expect(dialog?.querySelector('img')?.getAttribute('alt')).toBe('Second photo');

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(document.activeElement).toBe(first);
  });

  it('shows download fallback card when video codec playback errors', () => {
    document.body.innerHTML = `
      <div class="snapsay-item snapsay-item--video">
        <video controls><source src="https://example.com/clip.webm" type="video/webm" /></video>
      </div>
    `;

    const video = document.querySelector<HTMLVideoElement>('video')!;
    showVideoCodecFallback(video);

    expect(video.hidden).toBe(true);
    const link = document.querySelector<HTMLAnchorElement>('.snapsay-video-fallback a');
    expect(link?.href).toBe('https://example.com/clip.webm');
  });
});
