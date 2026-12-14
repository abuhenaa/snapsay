import { describe, expect, it } from 'vitest';
import { initSnapsayLoader } from '@composer/loader';

describe('Snapsay lazy composer loader', () => {
  it('registers triggers without mounting the composer before interaction', () => {
    const container = document.createElement('div');
    container.innerHTML =
      '<div class="snapsay-composer-shell" data-snapsay-context-type="post" data-snapsay-context-id="42"></div>';

    initSnapsayLoader(container);

    const shell = container.querySelector('[data-snapsay-context-id="42"]');
    expect(shell).not.toBeNull();
    expect(shell?.querySelector('[data-snapsay-mounted="1"]')).toBeNull();
  });
});
