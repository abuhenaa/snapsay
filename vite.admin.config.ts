import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const wpVirtualModules: Record<string, string> = {
  react: `
    const R = window.React;
    export default R;
    export const {
      Children, Component, Fragment, Profiler, PureComponent, StrictMode,
      Suspense, cloneElement, createContext, createElement, createRef,
      forwardRef, isValidElement, lazy, memo, startTransition,
      useCallback, useContext, useDebugValue, useDeferredValue, useEffect,
      useId, useImperativeHandle, useInsertionEffect, useLayoutEffect,
      useMemo, useOptimistic, useReducer, useRef, useState, useSyncExternalStore,
      useTransition, version
    } = R;
  `,
  'react-dom': `
    const RD = window.ReactDOM;
    export default RD;
    export const {
      createPortal, flushSync, unmountComponentAtNode,
      render, hydrate, createRoot, hydrateRoot, version
    } = RD;
  `,
  'react-dom/client': `
    const RD = window.ReactDOM;
    export default RD;
    export const { createRoot, hydrateRoot } = RD;
  `,
  'react/jsx-runtime': `
    const JSX = window.ReactJSXRuntime;
    export default JSX;
    export const { jsx, jsxs, jsxDEV, Fragment } = JSX;
  `,
  '@wordpress/i18n': `
    const i18n = window.wp.i18n;
    export default i18n;
    export const { __, _x, _n, _nx, sprintf, setLocaleData, getLocaleData } = i18n;
  `,
  '@wordpress/api-fetch': `
    const apiFetch = window.wp.apiFetch;
    export default apiFetch;
  `,
};

function wpExternalsPlugin(): Plugin {
  const prefix = '\0wp-external:';

  return {
    name: 'snapsay-wp-externals',
    enforce: 'pre',
    resolveId(source) {
      if (source in wpVirtualModules) {
        return prefix + source;
      }
      return null;
    },
    load(id) {
      if (!id.startsWith(prefix)) {
        return null;
      }
      return wpVirtualModules[id.slice(prefix.length)];
    },
    transform(code, id) {
      if (!id.includes(`${path.sep}src${path.sep}admin${path.sep}`) && !id.includes('/src/admin/')) {
        return null;
      }
      if (!code.includes('@wordpress/i18n')) {
        return null;
      }
      // Preserve wp.i18n.__ calls unmangled in the minified bundle so wp i18n make-pot & WordPress.org GlotPress extract JS strings.
      const transformed = code.replace(/(?<![.\w$])(__|_x|_n|_nx)\s*\(/g, 'window.wp.i18n.$1(');
      return { code: transformed, map: null };
    },
  };
}

export default defineConfig({
  plugins: [tailwindcss(), react(), wpExternalsPlugin()],
  resolve: {
    alias: {
      '@shared': path.resolve(__dirname, 'src/shared'),
      '@admin': path.resolve(__dirname, 'src/admin'),
    },
  },
  base: '',
  build: {
    outDir: path.resolve(__dirname, 'build/admin'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: {
        admin: path.resolve(__dirname, 'src/admin/main.tsx'),
      },
      output: {
        entryFileNames: '[name].js',
        chunkFileNames: 'chunks/[name]-[hash].js',
        assetFileNames: '[name][extname]',
      },
    },
  },
});
