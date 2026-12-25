import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { __ } from '@wordpress/i18n';
import { Activity, Images, Settings2 } from 'lucide-react';
import './admin.css';
import { cn } from './lib/utils';
import { HealthToolsPage } from './pages/HealthToolsPage';
import { ModerationInbox } from './pages/ModerationInbox';
import { SettingsPage } from './pages/SettingsPage';
import { getAdminConfig, initAdminRegistry, type AdminRouteDefinition } from './registry';

initAdminRegistry();

function parseHash(): { path: string; param: string | null } {
  const raw = window.location.hash.replace(/^#/, '') || '/media';
  const parts = raw.split('/').filter(Boolean);
  const root = `/${parts[0] || 'media'}`;
  return { path: root, param: parts[1] ?? null };
}

function SnapsayAdminApp(): React.JSX.Element {
  const config = getAdminConfig();
  const [route, setRoute] = useState(parseHash);
  const [addonRoutes, setAddonRoutes] = useState<AdminRouteDefinition[]>(
    () => window.snapsayAdmin?.getRoutes() ?? [],
  );

  useEffect(() => {
    const onHash = () => setRoute(parseHash());
    window.addEventListener('hashchange', onHash);
    const unsub = window.snapsayAdmin?.subscribe(() => {
      setAddonRoutes(window.snapsayAdmin?.getRoutes() ?? []);
    });
    return () => {
      window.removeEventListener('hashchange', onHash);
      unsub?.();
    };
  }, []);

  const navItems: Array<{ path: string; title: string; icon: typeof Images }> = [
    { path: '/media', title: __('Moderation', 'snapsay'), icon: Images },
    ...(config.canManage
      ? [
          { path: '/settings', title: __('Settings', 'snapsay'), icon: Settings2 },
          { path: '/health', title: __('Health & Tools', 'snapsay'), icon: Activity },
        ]
      : []),
    ...addonRoutes
      .filter((r) => r.capability !== 'manage' || config.canManage)
      .map((r) => ({ path: r.path, title: r.title, icon: Settings2 })),
  ];

  const activeAddon = addonRoutes.find((r) => r.path === route.path);
  const current = navItems.find((n) => n.path === route.path) ?? navItems[0];

  return (
    <div className="flex min-h-[calc(100vh-32px)] bg-[var(--background)]">
      <aside className="sticky top-8 hidden h-[calc(100vh-32px)] w-[232px] shrink-0 flex-col border-r bg-[var(--card)] px-4 py-6 md:flex">
        <div className="flex items-center gap-2 px-2">
          <span
            aria-hidden="true"
            className="flex size-6 items-center justify-center rounded-[6px] bg-[var(--primary)]"
          >
            <span className="size-2.5 rounded-full border-[1.5px] border-[var(--primary-foreground)]" />
          </span>
          <span className="text-[15px] font-medium tracking-[-0.01em]">{__('Snapsay', 'snapsay')}</span>
        </div>

        <nav className="mt-8 flex flex-col gap-0.5" aria-label={__('Snapsay navigation', 'snapsay')}>
          {navItems.map((item) => {
            const active = route.path === item.path || (!activeAddon && item === navItems[0] && route.path === '/media');
            const Icon = item.icon;
            return (
              <a
                key={item.path}
                href={`#${item.path}`}
                aria-current={active ? 'page' : undefined}
                className={cn(
                  'flex h-8 items-center gap-2.5 rounded-[8px] px-2.5 text-[13px] transition-colors',
                  active
                    ? 'bg-[var(--muted)] font-medium text-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--border)]'
                    : 'text-[var(--muted-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
                )}
              >
                <Icon className="size-4 shrink-0 stroke-[1.5]" />
                {item.title}
              </a>
            );
          })}
        </nav>

        <p className="font-mono mt-auto px-2 text-[12px] text-[var(--muted-foreground)]">
          v{config.version}
        </p>
      </aside>

      <div className="min-w-0 flex-1">
        {/* Narrow screens: sidebar collapses into a top nav. */}
        <nav
          className="flex gap-1 overflow-x-auto border-b bg-[var(--card)] px-4 py-2 md:hidden"
          aria-label={__('Snapsay navigation', 'snapsay')}
        >
          {navItems.map((item) => (
            <a
              key={item.path}
              href={`#${item.path}`}
              className={cn(
                'whitespace-nowrap rounded-[8px] px-3 py-1.5 text-[13px]',
                route.path === item.path ? 'bg-[var(--muted)] font-medium' : 'text-[var(--muted-foreground)]',
              )}
            >
              {item.title}
            </a>
          ))}
        </nav>

        <main className="snapsay-enter mx-auto w-full max-w-[1280px] px-6 py-8 md:px-10" key={route.path}>
          <h1 className="mb-8 text-[24px] font-medium leading-8 tracking-[-0.02em]">{current?.title}</h1>
          {route.path === '/settings' && config.canManage ? (
            <SettingsPage />
          ) : route.path === '/health' && config.canManage ? (
            <HealthToolsPage />
          ) : activeAddon ? (
            <activeAddon.component />
          ) : (
            <ModerationInbox initialUuid={route.param} />
          )}
        </main>
      </div>
    </div>
  );
}

const mountEl = document.getElementById('snapsay-admin-root');
if (mountEl) {
  createRoot(mountEl).render(<SnapsayAdminApp />);
}
