import type { ComposerToolDefinition } from '@shared/types';

const tools: ComposerToolDefinition[] = [];
const listeners = new Set<() => void>();

export function registerComposerTool(tool: ComposerToolDefinition): void {
  const idx = tools.findIndex((t) => t.id === tool.id);
  if (idx >= 0) {
    tools[idx] = tool;
  } else {
    tools.push(tool);
  }
  tools.sort((a, b) => (a.order ?? 100) - (b.order ?? 100));
  listeners.forEach((fn) => fn());
}

export function getRegisteredComposerTools(): ComposerToolDefinition[] {
  return [...tools];
}

export function subscribeComposerTools(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function ensureSnapsayGlobal(): void {
  if (typeof window === 'undefined') {
    return;
  }
  if (!window.snapsay) {
    window.snapsay = {
      composer: {
        registerTool: registerComposerTool,
        getTools: getRegisteredComposerTools,
        subscribe: subscribeComposerTools,
      },
    };
    return;
  }
  // Drain any tools queued by the tiny loader before this chunk loaded.
  const existing = window.snapsay.composer.getTools();
  for (const tool of existing) {
    registerComposerTool(tool);
  }
  window.snapsay.composer = {
    registerTool: registerComposerTool,
    getTools: getRegisteredComposerTools,
    subscribe: subscribeComposerTools,
  };
}
