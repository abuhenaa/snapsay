/**
 * Ultra-lightweight (< 1.5 KB) lazy loader for the Snapsay Preact composer island.
 * Executes zero composer code until the visitor interacts with a comment/review form.
 */

const SHELL_SELECTOR = '[data-snapsay-context-type][data-snapsay-context-id]';

function attachLazyTrigger(shell: HTMLElement): void {
  let loaded = false;

  const load = (): void => {
    if (loaded) {
      return;
    }
    loaded = true;

    const contextType = shell.dataset.snapsayContextType ?? 'post';
    const contextId = Number.parseInt(shell.dataset.snapsayContextId ?? '0', 10);

    void import('./index').then(({ mountComposer }) => {
      mountComposer(shell, { contextType, contextId });
    });
  };

  shell.addEventListener('pointerdown', load, { once: true, passive: true });
  shell.addEventListener('focusin', load, { once: true });
  shell.addEventListener('dragenter', load, { once: true });
}

export function initSnapsayLoader(root: ParentNode = document): void {
  const shells = root.querySelectorAll<HTMLElement>(SHELL_SELECTOR);
  shells.forEach(attachLazyTrigger);
}

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initSnapsayLoader());
  } else {
    initSnapsayLoader();
  }
}
