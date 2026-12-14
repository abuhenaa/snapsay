import { render } from 'preact';

export interface ComposerMountOptions {
  contextType: string;
  contextId: number;
}

function ComposerIsland({ contextType, contextId }: ComposerMountOptions) {
  return (
    <div
      class="snapsay-composer"
      data-snapsay-mounted="1"
      data-context-type={contextType}
      data-context-id={String(contextId)}
    />
  );
}

export function mountComposer(el: HTMLElement, options: ComposerMountOptions): void {
  render(<ComposerIsland {...options} />, el);
}
