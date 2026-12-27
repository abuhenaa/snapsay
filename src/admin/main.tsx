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

/**
 * Sync WordPress's server-rendered left submenu `.current` class with our SPA hash route
 * so Settings / Health & Tools highlight active (white) immediately on navigation or reload.
 */
function syncWpAdminSubmenu(path: string): void {
  const submenu = document.querySelector('#toplevel_page_snapsay .wp-submenu');
  if (!submenu) {
    return;
  }
  const targetHash = path === '/settings' ? '#/settings' : path === '/health' ? '#/health' : '';
  submenu.querySelectorAll<HTMLLIElement>('li').forEach((li) => {
    const link = li.querySelector<HTMLAnchorElement>('a');
    if (!link) {
      return;
    }
    const href = link.getAttribute('href') ?? '';
    const isMatch = targetHash
      ? href.endsWith(targetHash)
      : !href.includes('#/') && href.includes('page=snapsay');
    li.classList.toggle('current', isMatch);
    link.classList.toggle('current', isMatch);
    if (isMatch) {
      link.setAttribute('aria-current', 'page');
    } else {
      link.removeAttribute('aria-current');
    }
  });
}

const ROUTE_SUBTITLES: Record<string, string> = {
  '/media': __('Inspect, hide, or purge media attached to comments and reviews', 'snapsay'),
  '/settings': __('Configure placement, capture limits, moderation defaults, and storage', 'snapsay'),
  '/health': __('Server diagnostics and on-demand maintenance jobs', 'snapsay'),
};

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

  useEffect(() => {
    syncWpAdminSubmenu(route.path);
  }, [route.path]);

  const coreNavItems: Array<{ path: string; title: string; icon: React.ComponentType<{ className?: string }> }> = [
    { path: '/media', title: __('Moderation', 'snapsay'), icon: Images },
    ...(config.canManage
      ? [
          { path: '/settings', title: __('Settings', 'snapsay'), icon: Settings2 },
          { path: '/health', title: __('Health & Tools', 'snapsay'), icon: Activity },
        ]
      : []),
  ];

  const visibleAddonRoutes = addonRoutes
    .filter((r) => r.capability !== 'manage' || config.canManage)
    .map((r) => ({ path: r.path, title: r.title, icon: r.icon ?? Settings2 }));

  const allNavItems = [...coreNavItems, ...visibleAddonRoutes];
  const activeAddon = addonRoutes.find((r) => r.path === route.path);
  const current = allNavItems.find((n) => n.path === route.path) ?? coreNavItems[0];
  const currentPath = current?.path ?? '/media';
  const subtitle = ROUTE_SUBTITLES[currentPath];
  const hasPro = Boolean((window.snapsayAdminConfig as { pro?: unknown } | undefined)?.pro);

  return (
    <div className="flex min-h-[calc(100vh-32px)] flex-col bg-[var(--background)]">
      {/* Slim Top Workspace Bar: avoids double left-sidebars next to WP Admin and cleanly exposes Pro routes. */}
      <header className="snapsay-workspace-bar flex min-h-[52px] items-center justify-between gap-4 border-b bg-[var(--card)] px-6 md:px-8">
        <div className="flex min-w-0 items-center gap-6">
          <a href="#/media" className="flex shrink-0 items-center gap-2">
            <span
              aria-hidden="true"
              className="flex size-[22px] items-center justify-center rounded-[6px] bg-[var(--primary)]"
            >
              <span className="size-[9px] rounded-full border-[1.5px] border-[var(--primary-foreground)]" />
            </span>
            <span className="text-[14px] font-semibold tracking-[-0.01em] text-[var(--foreground)]">
              {__('Snapsay', 'snapsay')}
            </span>
          </a>

          <nav
            className="flex items-center gap-1 overflow-x-auto py-2"
            aria-label={__('Snapsay workspace navigation', 'snapsay')}
          >
            {coreNavItems.map((item) => {
              const active = currentPath === item.path;
              const Icon = item.icon;
              return (
                <a
                  key={item.path}
                  href={`#${item.path}`}
                  aria-current={active ? 'page' : undefined}
                  className={cn(
                    'inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[8px] px-2.5 text-[13px] font-medium transition-colors',
                    active
                      ? 'bg-[var(--muted)] text-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--border)]'
                      : 'text-[var(--muted-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
                  )}
                >
                  <Icon className="size-[15px] shrink-0 stroke-[1.5]" />
                  {item.title}
                </a>
              );
            })}

            {visibleAddonRoutes.length > 0 && (
              <>
                <span aria-hidden="true" className="mx-1.5 h-4 w-px shrink-0 bg-[var(--border)]" />
                {visibleAddonRoutes.map((item) => {
                  const active = currentPath === item.path;
                  const Icon = item.icon;
                  return (
                    <a
                      key={item.path}
                      href={`#${item.path}`}
                      aria-current={active ? 'page' : undefined}
                      className={cn(
                        'inline-flex h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[8px] px-2.5 text-[13px] font-medium transition-colors',
                        active
                          ? 'bg-[var(--muted)] text-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--border)]'
                          : 'text-[var(--muted-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
                      )}
                    >
                      <Icon className="size-[15px] shrink-0 stroke-[1.5]" />
                      {item.title}
                    </a>
                  );
                })}
              </>
            )}
          </nav>
        </div>

        <div className="flex shrink-0 items-center gap-2">
          {hasPro && (
            <span className="rounded-[5px] bg-[var(--muted)] px-1.5 py-0.5 text-[11px] font-medium text-[var(--secondary-foreground)]">
              {__('Pro', 'snapsay')}
            </span>
          )}
          <span className="font-mono text-[12px] text-[var(--muted-foreground)]">v{config.version}</span>
        </div>
      </header>

      <main
        className="snapsay-enter mx-auto w-full max-w-[1240px] flex-1 px-6 py-7 pb-14 md:px-8"
        key={route.path}
      >
        <div className="mb-6 flex flex-col gap-1">
          <h1 className="text-[22px] font-medium leading-7 tracking-[-0.02em] text-[var(--foreground)]">
            {current?.title}
          </h1>
          {subtitle && (
            <p className="text-[13px] leading-5 text-[var(--muted-foreground)]">{subtitle}</p>
          )}
        </div>

        {route.path === '/settings' && config.canManage ? (
          <SettingsPage />
        ) : route.path === '/health' && config.canManage ? (
          <HealthToolsPage />
        ) : activeAddon ? (
          <activeAddon.component param={route.param} />
        ) : (
          <ModerationInbox initialUuid={route.param} />
        )}
      </main>
    </div>
  );
}

const mountEl = document.getElementById('snapsay-admin-root');
if (mountEl) {
  syncWpAdminSubmenu(parseHash().path);
  createRoot(mountEl).render(<SnapsayAdminApp />);
}
