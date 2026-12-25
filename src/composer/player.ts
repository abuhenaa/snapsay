import { t } from '@shared/i18n';
import { formatDuration } from './media-utils';

interface LightboxEntry {
  url: string;
  alt: string;
  trigger: HTMLElement;
}

const SPEEDS = [1, 1.5, 2] as const;

export function openLightbox(trigger: HTMLAnchorElement): () => void {
  const gallery = trigger.closest('[data-snapsay-gallery]');
  const links = gallery
    ? Array.from(gallery.querySelectorAll<HTMLAnchorElement>('[data-snapsay-lightbox]'))
    : [trigger];

  const entries: LightboxEntry[] = links.map((link) => ({
    url: link.href,
    alt: link.querySelector('img')?.alt ?? '',
    trigger: link,
  }));

  let index = Math.max(0, links.indexOf(trigger));

  const overlay = document.createElement('div');
  overlay.className = 'snapsay-root snapsay-lightbox';
  overlay.setAttribute('role', 'dialog');
  overlay.setAttribute('aria-modal', 'true');
  overlay.setAttribute('aria-label', entries[index]?.alt || 'Image preview');

  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.className = 'snapsay-lightbox-close';
  closeBtn.setAttribute('aria-label', t('closeLightbox', 'Close image preview'));
  closeBtn.textContent = '×';

  const img = document.createElement('img');
  img.className = 'snapsay-lightbox-img';

  const caption = document.createElement('p');
  caption.className = 'snapsay-lightbox-caption';

  const prevBtn = document.createElement('button');
  prevBtn.type = 'button';
  prevBtn.className = 'snapsay-lightbox-nav snapsay-lightbox-nav--prev';
  prevBtn.setAttribute('aria-label', t('previousImage', 'Previous image'));
  prevBtn.textContent = '‹';

  const nextBtn = document.createElement('button');
  nextBtn.type = 'button';
  nextBtn.className = 'snapsay-lightbox-nav snapsay-lightbox-nav--next';
  nextBtn.setAttribute('aria-label', t('nextImage', 'Next image'));
  nextBtn.textContent = '›';

  const sync = () => {
    const current = entries[index];
    if (!current) {
      return;
    }
    img.src = current.url;
    img.alt = current.alt;
    caption.textContent = current.alt;
    caption.hidden = current.alt.length === 0;
  };

  const close = () => {
    document.removeEventListener('keydown', onKeyDown);
    overlay.remove();
    trigger.focus();
  };

  const step = (delta: number) => {
    index = (index + delta + entries.length) % entries.length;
    sync();
  };

  const onKeyDown = (ev: KeyboardEvent) => {
    if (ev.key === 'Escape') {
      ev.preventDefault();
      close();
    } else if (ev.key === 'ArrowLeft' && entries.length > 1) {
      ev.preventDefault();
      step(-1);
    } else if (ev.key === 'ArrowRight' && entries.length > 1) {
      ev.preventDefault();
      step(1);
    }
  };

  closeBtn.addEventListener('click', close);
  prevBtn.addEventListener('click', () => step(-1));
  nextBtn.addEventListener('click', () => step(1));
  overlay.addEventListener('click', (ev) => {
    if (ev.target === overlay) {
      close();
    }
  });

  overlay.append(closeBtn);
  if (entries.length > 1) {
    overlay.append(prevBtn);
  }
  overlay.append(img, caption);
  if (entries.length > 1) {
    overlay.append(nextBtn);
  }

  sync();
  document.body.appendChild(overlay);
  document.addEventListener('keydown', onKeyDown);
  closeBtn.focus();

  return close;
}

export function enhanceAudioItem(container: HTMLElement): void {
  if (container.dataset.snapsayEnhanced === '1') {
    return;
  }
  const audio = container.querySelector<HTMLAudioElement>('audio');
  const svg = container.querySelector<SVGSVGElement>('.snapsay-waveform');
  if (!audio || !svg) {
    return;
  }

  container.dataset.snapsayEnhanced = '1';
  audio.controls = false;
  audio.hidden = true;

  const playBtn = document.createElement('button');
  playBtn.type = 'button';
  playBtn.className = 'snapsay-voice-play';
  playBtn.setAttribute('aria-label', t('play', 'Play'));
  playBtn.textContent = '▶';

  const speedBtn = document.createElement('button');
  speedBtn.type = 'button';
  speedBtn.className = 'snapsay-voice-speed';
  speedBtn.setAttribute('aria-label', t('playbackSpeed', 'Playback speed'));
  speedBtn.textContent = '1x';

  const durationEl = container.querySelector<HTMLElement>('.snapsay-duration');

  // Make the SVG waveform an accessible slider (click + ArrowLeft/ArrowRight ±5s + Space).
  svg.setAttribute('role', 'slider');
  svg.setAttribute('tabindex', '0');
  svg.setAttribute('aria-label', t('audioProgress', 'Audio playback position'));
  svg.setAttribute('aria-valuemin', '0');
  svg.setAttribute('aria-valuemax', '100');
  svg.setAttribute('aria-valuenow', '0');
  svg.removeAttribute('aria-hidden');

  const bars = Array.from(svg.querySelectorAll('rect'));
  let speedIdx = 0;

  const updateProgress = () => {
    const dur = Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 0;
    const pct = dur > 0 ? Math.min(100, Math.round((audio.currentTime / dur) * 100)) : 0;
    svg.setAttribute('aria-valuenow', String(pct));
    const litCount = Math.round((pct / 100) * bars.length);
    bars.forEach((bar, i) => {
      bar.style.opacity = i < litCount ? '1' : '0.35';
    });
    if (durationEl && dur > 0) {
      durationEl.textContent = formatDuration((dur - audio.currentTime) * 1000);
    }
  };

  const togglePlay = () => {
    if (audio.paused) {
      void audio.play().catch(() => undefined);
    } else {
      audio.pause();
    }
  };

  playBtn.addEventListener('click', togglePlay);

  speedBtn.addEventListener('click', () => {
    speedIdx = (speedIdx + 1) % SPEEDS.length;
    const nextSpeed = SPEEDS[speedIdx] ?? 1;
    audio.playbackRate = nextSpeed;
    speedBtn.textContent = `${nextSpeed}x`;
  });

  svg.addEventListener('click', (ev) => {
    const rect = svg.getBoundingClientRect();
    if (rect.width <= 0 || !Number.isFinite(audio.duration) || audio.duration <= 0) {
      return;
    }
    const ratio = Math.max(0, Math.min(1, (ev.clientX - rect.left) / rect.width));
    audio.currentTime = ratio * audio.duration;
    updateProgress();
  });

  svg.addEventListener('keydown', (ev) => {
    if (ev.key === ' ' || ev.key === 'Enter') {
      ev.preventDefault();
      togglePlay();
    } else if (ev.key === 'ArrowRight' && Number.isFinite(audio.duration)) {
      ev.preventDefault();
      audio.currentTime = Math.min(audio.duration, audio.currentTime + 5);
      updateProgress();
    } else if (ev.key === 'ArrowLeft') {
      ev.preventDefault();
      audio.currentTime = Math.max(0, audio.currentTime - 5);
      updateProgress();
    }
  });

  audio.addEventListener('play', () => {
    playBtn.textContent = '❚❚';
    playBtn.setAttribute('aria-label', t('pauseAudio', 'Pause'));
  });
  audio.addEventListener('pause', () => {
    playBtn.textContent = '▶';
    playBtn.setAttribute('aria-label', t('play', 'Play'));
  });
  audio.addEventListener('ended', () => {
    playBtn.textContent = '▶';
    playBtn.setAttribute('aria-label', t('play', 'Play'));
    updateProgress();
  });
  audio.addEventListener('timeupdate', updateProgress);
  audio.addEventListener('loadedmetadata', updateProgress);

  container.insertBefore(playBtn, svg);
  container.appendChild(speedBtn);
  updateProgress();
}

export function showVideoCodecFallback(video: HTMLVideoElement): void {
  const container = video.closest<HTMLElement>('.snapsay-item--video');
  if (!container || container.querySelector('.snapsay-video-fallback')) {
    return;
  }

  const downloadHref =
    video.querySelector<HTMLSourceElement>('source')?.src ||
    video.querySelector<HTMLAnchorElement>('a')?.href ||
    video.currentSrc;

  video.hidden = true;
  const card = document.createElement('div');
  card.className = 'snapsay-video-fallback';

  const msg = document.createElement('span');
  msg.textContent = t('unsupportedVideoFormat', 'This video format is not supported by your browser.');
  card.appendChild(msg);

  if (downloadHref) {
    const link = document.createElement('a');
    link.href = downloadHref;
    link.className = 'snapsay-btn snapsay-btn--small';
    link.textContent = t('downloadVideo', 'Download video');
    card.appendChild(link);
  }

  container.appendChild(card);
}
