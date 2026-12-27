import type { ComponentType } from 'react';

export interface AdminRouteDefinition {
  path: string;
  title: string;
  component: ComponentType<{ param?: string | null }>;
  icon?: ComponentType<{ className?: string }>;
  capability?: 'moderate' | 'manage';
}

export interface AdminSettingsTabDefinition {
  id: string;
  title: string;
  component: ComponentType<{ settings: Record<string, unknown>; onSave: (patch: Record<string, unknown>) => Promise<void> }>;
  order?: number;
}

export interface SnapsayAdminConfig {
  version: string;
  restBase: string;
  canManage: boolean;
  hasWooCommerce: boolean;
  postTypes: Array<{ slug: string; label: string }>;
  storageDrivers: string[];
  adminUrl: string;
  phpUploadMax: string;
  phpPostMax: string;
}

declare global {
  interface Window {
    snapsayAdminConfig?: SnapsayAdminConfig;
    snapsayAdmin?: {
      registerRoute: (route: AdminRouteDefinition) => void;
      registerSettingsTab: (tab: AdminSettingsTabDefinition) => void;
      getRoutes: () => AdminRouteDefinition[];
      getSettingsTabs: () => AdminSettingsTabDefinition[];
      subscribe: (listener: () => void) => () => void;
    };
  }
}

const routes: AdminRouteDefinition[] = [];
const settingsTabs: AdminSettingsTabDefinition[] = [];
const listeners = new Set<() => void>();

function notify(): void {
  listeners.forEach((fn) => fn());
}

export function initAdminRegistry(): void {
  if (typeof window === 'undefined') {
    return;
  }
  const existingRoutes = window.snapsayAdmin?.getRoutes?.() ?? [];
  const existingTabs = window.snapsayAdmin?.getSettingsTabs?.() ?? [];

  const api = {
    registerRoute(route: AdminRouteDefinition): void {
      const idx = routes.findIndex((r) => r.path === route.path);
      if (idx >= 0) {
        routes[idx] = route;
      } else {
        routes.push(route);
      }
      notify();
    },
    registerSettingsTab(tab: AdminSettingsTabDefinition): void {
      const idx = settingsTabs.findIndex((t) => t.id === tab.id);
      if (idx >= 0) {
        settingsTabs[idx] = tab;
      } else {
        settingsTabs.push(tab);
      }
      settingsTabs.sort((a, b) => (a.order ?? 100) - (b.order ?? 100));
      notify();
    },
    getRoutes(): AdminRouteDefinition[] {
      return [...routes];
    },
    getSettingsTabs(): AdminSettingsTabDefinition[] {
      return [...settingsTabs];
    },
    subscribe(listener: () => void): () => void {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
  };

  existingRoutes.forEach((r) => api.registerRoute(r));
  existingTabs.forEach((t) => api.registerSettingsTab(t));
  window.snapsayAdmin = api;
}

export function getAdminConfig(): SnapsayAdminConfig {
  return (
    window.snapsayAdminConfig ?? {
      version: '1.0.0',
      restBase: '/snapsay/v1',
      canManage: true,
      hasWooCommerce: false,
      postTypes: [
        { slug: 'post', label: 'Posts' },
        { slug: 'page', label: 'Pages' },
      ],
      storageDrivers: ['local'],
      adminUrl: '',
      phpUploadMax: '2M',
      phpPostMax: '8M',
    }
  );
}
