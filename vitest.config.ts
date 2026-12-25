import { defineConfig } from 'vitest/config';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
  esbuild: {
    jsx: 'automatic',
    jsxImportSource: 'preact',
  },
  resolve: {
    alias: {
      '@shared': path.resolve(__dirname, 'src/shared'),
      '@admin': path.resolve(__dirname, 'src/admin'),
      '@composer': path.resolve(__dirname, 'src/composer'),
    },
  },
  test: {
    environment: 'jsdom',
    include: ['tests/js/**/*.test.{ts,tsx}'],
  },
});
