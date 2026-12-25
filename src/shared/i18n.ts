export function t(key: string, fallback: string): string {
  if (typeof window !== 'undefined' && window.snapsayConfig?.i18n) {
    const value = window.snapsayConfig.i18n[key];
    if (typeof value === 'string' && value.length > 0) {
      return value;
    }
  }
  return fallback;
}
