import { defineConfig } from 'vite';
import preact from '@preact/preset-vite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
  plugins: [preact()],
  resolve: {
    alias: {
      '@shared': path.resolve(__dirname, 'src/shared'),
      '@composer': path.resolve(__dirname, 'src/composer'),
    },
  },
  base: './',
  build: {
    outDir: path.resolve(__dirname, 'build/composer'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: {
        loader: path.resolve(__dirname, 'src/composer/loader.ts'),
        display: path.resolve(__dirname, 'src/composer/display.css'),
      },
      output: {
        entryFileNames: '[name].js',
        chunkFileNames: 'composer-[hash].js',
        assetFileNames: '[name][extname]',
      },
    },
  },
});
