import { useCallback, useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { AudioLines, EyeOff, LayoutGrid, Search, Table2, Video } from 'lucide-react';
import {
  bulkModerateMedia,
  formatBytes,
  getAdminMedia,
  getAdminStats,
  hideAdminMedia,
  listAdminMedia,
  purgeAdminMedia,
  unhideAdminMedia,
  type AdminMediaItem,
  type AdminStats,
} from '../api';
import {
  Badge,
  Button,
  Card,
  Checkbox,
  ConfirmDialog,
  Input,
  NativeSelect,
  Sheet,
  SheetContent,
  SheetDescription,
  SheetTitle,
  Skeleton,
  Tabs,
  TabsList,
  TabsTrigger,
} from '../components/ui';
import { cn } from '../lib/utils';

type TabKey = 'needs_review' | 'attached' | 'hidden' | 'staged';
type Pending = { kind: 'single'; uuid: string } | { kind: 'bulk' } | null;

export interface ModerationInboxProps {
  initialUuid?: string | null;
}

const KIND_ICON = { audio: AudioLines, video: Video } as const;

export function ModerationInbox({ initialUuid = null }: ModerationInboxProps): React.JSX.Element {
  const [stats, setStats] = useState<AdminStats | null>(null);
  const [tab, setTab] = useState<TabKey>('attached');
  const [kind, setKind] = useState<'all' | 'image' | 'audio' | 'video'>('all');
  const [search, setSearch] = useState('');
  const [view, setView] = useState<'grid' | 'table'>('grid');
  const [page, setPage] = useState(1);
  const [items, setItems] = useState<AdminMediaItem[]>([]);
  const [totalPages, setTotalPages] = useState(1);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState<string[]>([]);
  const [drawerItem, setDrawerItem] = useState<AdminMediaItem | null>(null);
  const [notice, setNotice] = useState<string>('');
  const [pendingPurge, setPendingPurge] = useState<Pending>(null);

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const query: Record<string, string | number> = { page, per_page: 24, kind, search };
      if (tab === 'needs_review') {
        query.status = 'attached';
        query.attachable_status = 'hold';
      } else if (tab === 'hidden') {
        query.status = 'attached';
        query.visibility = 'hidden';
      } else if (tab === 'staged') {
        query.status = 'staged';
      } else {
        query.status = 'attached';
      }

      const [listRes, statsRes] = await Promise.all([listAdminMedia(query), getAdminStats()]);
      setItems(listRes.items);
      setTotalPages(Math.max(1, listRes.totalPages));
      setStats(statsRes);
    } catch {
      setNotice(__('Failed to load moderation inbox.', 'snapsay'));
    } finally {
      setLoading(false);
    }
  }, [tab, kind, search, page]);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  useEffect(() => {
    if (initialUuid) {
      void getAdminMedia(initialUuid)
        .then(setDrawerItem)
        .catch(() => undefined);
    }
  }, [initialUuid]);

  const openDetail = async (uuid: string) => {
    try {
      setDrawerItem(await getAdminMedia(uuid));
    } catch {
      setNotice(__('Could not load media details.', 'snapsay'));
    }
  };

  const toggleSelect = (uuid: string) => {
    setSelected((prev) =>
      prev.includes(uuid) ? prev.filter((u) => u !== uuid) : prev.length < 50 ? [...prev, uuid] : prev,
    );
  };

  const doSingle = async (action: 'hide' | 'unhide' | 'purge', uuid: string) => {
    try {
      if (action === 'hide') {
        setDrawerItem(await hideAdminMedia(uuid));
      } else if (action === 'unhide') {
        setDrawerItem(await unhideAdminMedia(uuid));
      } else {
        await purgeAdminMedia(uuid);
        setDrawerItem(null);
      }
      setNotice(__('Moderation action completed.', 'snapsay'));
      void loadData();
    } catch {
      setNotice(__('Action failed. Please try again.', 'snapsay'));
    }
  };

  const doBulk = async (action: 'hide' | 'unhide' | 'purge') => {
    if (selected.length === 0) {
      return;
    }
    try {
      const res = await bulkModerateMedia(selected, action);
      setSelected([]);
      setNotice(`${res.succeeded.length} ${__('updated', 'snapsay')}`);
      void loadData();
    } catch {
      setNotice(__('Bulk action failed.', 'snapsay'));
    }
  };

  const confirmPurge = () => {
    const pending = pendingPurge;
    setPendingPurge(null);
    if (pending?.kind === 'single') {
      void doSingle('purge', pending.uuid);
    } else if (pending?.kind === 'bulk') {
      void doBulk('purge');
    }
  };

  const frameNo = (idx: number) => String((page - 1) * 24 + idx + 1).padStart(2, '0');

  return (
    <div className="flex flex-col gap-8">
      {stats && (
        <dl className="grid grid-cols-2 gap-x-8 gap-y-4 border-b pb-8 md:grid-cols-4">
          <Metric label={__('Total Media', 'snapsay')} value={String(stats.attached)} />
          <Metric
            label={__('Pending Review', 'snapsay')}
            value={String(stats.pending_review)}
            accent={stats.pending_review > 0}
          />
          <Metric label={__('Hidden Items', 'snapsay')} value={String(stats.hidden)} />
          <Metric label={__('Storage Used', 'snapsay')} value={formatBytes(stats.storage_bytes)} />
        </dl>
      )}

      <div className="flex flex-wrap items-center justify-between gap-3">
        <Tabs
          value={tab}
          onValueChange={(v) => {
            setTab(v as TabKey);
            setPage(1);
          }}
        >
          <TabsList>
            <TabsTrigger value="needs_review">{__('Needs Review', 'snapsay')}</TabsTrigger>
            <TabsTrigger value="attached">{__('All Attached', 'snapsay')}</TabsTrigger>
            <TabsTrigger value="hidden">{__('Hidden', 'snapsay')}</TabsTrigger>
            <TabsTrigger value="staged">{__('Staged', 'snapsay')}</TabsTrigger>
          </TabsList>
        </Tabs>

        <div className="flex flex-wrap items-center gap-2">
          <NativeSelect
            aria-label={__('All Kinds', 'snapsay')}
            value={kind}
            onChange={(e) => {
              setKind(e.target.value as 'all' | 'image' | 'audio' | 'video');
              setPage(1);
            }}
          >
            <option value="all">{__('All Kinds', 'snapsay')}</option>
            <option value="image">{__('Photos', 'snapsay')}</option>
            <option value="audio">{__('Voice', 'snapsay')}</option>
            <option value="video">{__('Video', 'snapsay')}</option>
          </NativeSelect>

          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 stroke-[1.5] text-[var(--muted-foreground)]" />
            <Input
              type="search"
              className="snapsay-control--search w-60 pl-8"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder={__('Search UUID or alt text…', 'snapsay')}
            />
          </div>

          <Button
            variant="outline"
            size="icon"
            className="size-9"
            onClick={() => setView(view === 'grid' ? 'table' : 'grid')}
            aria-label={view === 'grid' ? __('Table View', 'snapsay') : __('Grid View', 'snapsay')}
            title={view === 'grid' ? __('Table View', 'snapsay') : __('Grid View', 'snapsay')}
          >
            {view === 'grid' ? <Table2 /> : <LayoutGrid />}
          </Button>
        </div>
      </div>

      {notice && (
        <p role="status" className="rounded-[8px] border bg-[var(--card)] px-3 py-2 text-[13px]">
          {notice}
        </p>
      )}

      {selected.length > 0 && (
        <div className="sticky top-10 z-10 flex flex-wrap items-center gap-2 rounded-[10px] bg-[var(--primary)] px-4 py-2 text-[13px] text-[var(--primary-foreground)]">
          <span className="font-mono">
            {selected.length} {__('selected', 'snapsay')}
          </span>
          <Button size="sm" variant="ghost" className="text-inherit hover:bg-white/10" onClick={() => void doBulk('hide')}>
            {__('Hide', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="text-inherit hover:bg-white/10" onClick={() => void doBulk('unhide')}>
            {__('Unhide', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="text-[#fca5a5] hover:bg-white/10" onClick={() => setPendingPurge({ kind: 'bulk' })}>
            {__('Purge Permanently', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="ml-auto text-inherit hover:bg-white/10" onClick={() => setSelected([])}>
            {__('Clear', 'snapsay')}
          </Button>
        </div>
      )}

      {loading ? (
        <div className="grid grid-cols-2 gap-5 lg:grid-cols-4">
          {Array.from({ length: 8 }, (_, i) => (
            <Skeleton key={i} className="aspect-[4/3]" />
          ))}
        </div>
      ) : items.length === 0 ? (
        <Card className="border-dashed bg-transparent py-16 text-center text-[13px] text-[var(--muted-foreground)]">
          {__('No media items match this filter.', 'snapsay')}
        </Card>
      ) : view === 'grid' ? (
        <ul className="grid grid-cols-2 gap-5 lg:grid-cols-4">
          {items.map((item, idx) => {
            const KindIcon = item.kind === 'image' ? null : KIND_ICON[item.kind];
            return (
              <li key={item.uuid} className="group flex flex-col gap-2">
                <div
                  className={cn(
                    'relative aspect-[4/3] overflow-hidden rounded-[10px] border bg-[var(--muted)] transition-shadow',
                    selected.includes(item.uuid) && 'shadow-[0_0_0_2px_var(--foreground)]',
                  )}
                >
                  <button
                    type="button"
                    onClick={() => void openDetail(item.uuid)}
                    className="flex size-full items-center justify-center"
                    aria-label={`${__('Inspect', 'snapsay')} ${frameNo(idx)}`}
                  >
                    {item.kind === 'image' ? (
                      <img src={item.thumb_url || item.url} alt={item.alt_text} className="size-full object-cover" />
                    ) : (
                      KindIcon && <KindIcon className="size-8 stroke-[1.25] text-[var(--muted-foreground)]" />
                    )}
                  </button>
                  <span className="font-mono pointer-events-none absolute bottom-2 left-2 rounded-[4px] bg-black/55 px-1.5 text-[11px] leading-5 text-white">
                    {frameNo(idx)}
                  </span>
                  <span
                    className={cn(
                      'absolute left-2 top-2 rounded-[4px] bg-[var(--card)]/90 p-0.5 transition-opacity',
                      selected.includes(item.uuid) ? 'opacity-100' : 'opacity-0 group-hover:opacity-100 focus-within:opacity-100',
                    )}
                  >
                    <Checkbox
                      checked={selected.includes(item.uuid)}
                      onCheckedChange={() => toggleSelect(item.uuid)}
                      aria-label={__('Select media item', 'snapsay')}
                    />
                  </span>
                  {item.is_hidden && (
                    <Badge variant="review" className="absolute right-2 top-2">
                      <EyeOff className="size-3" />
                      {__('Hidden', 'snapsay')}
                    </Badge>
                  )}
                </div>
                <div className="flex items-baseline justify-between gap-2 px-0.5">
                  <span className="truncate text-[13px] font-medium">
                    {item.context?.title || item.uuid.slice(0, 8)}
                  </span>
                  <span className="font-mono shrink-0 text-[12px] text-[var(--muted-foreground)]">
                    {formatBytes(item.size_bytes)}
                  </span>
                </div>
                <div className="flex items-center justify-between px-0.5 text-[12px] text-[var(--muted-foreground)]">
                  <span className="font-mono">{item.storage_zone}</span>
                  <button type="button" onClick={() => void openDetail(item.uuid)} className="underline-offset-2 hover:text-[var(--foreground)] hover:underline">
                    {__('Inspect', 'snapsay')}
                  </button>
                </div>
              </li>
            );
          })}
        </ul>
      ) : (
        <Card className="overflow-hidden">
          <table className="w-full text-left text-[13px]">
            <thead className="border-b text-[12px] text-[var(--muted-foreground)]">
              <tr>
                <th className="w-10 p-3" />
                <th className="p-3 font-normal">{__('Kind', 'snapsay')}</th>
                <th className="p-3 font-normal">{__('Context', 'snapsay')}</th>
                <th className="p-3 font-normal">{__('Zone', 'snapsay')}</th>
                <th className="p-3 text-right font-normal">{__('Size', 'snapsay')}</th>
                <th className="p-3 font-normal">{__('Created', 'snapsay')}</th>
                <th className="p-3" />
              </tr>
            </thead>
            <tbody>
              {items.map((item) => (
                <tr key={item.uuid} className="border-b transition-colors last:border-0 hover:bg-[var(--muted)]/60">
                  <td className="p-3">
                    <Checkbox
                      checked={selected.includes(item.uuid)}
                      onCheckedChange={() => toggleSelect(item.uuid)}
                      aria-label={__('Select media item', 'snapsay')}
                    />
                  </td>
                  <td className="p-3 capitalize">
                    {item.kind} {item.is_hidden ? `(${__('Hidden', 'snapsay')})` : ''}
                  </td>
                  <td className="max-w-[280px] truncate p-3">{item.context?.title || '—'}</td>
                  <td className="font-mono p-3">{item.storage_zone}</td>
                  <td className="font-mono p-3 text-right">{formatBytes(item.size_bytes)}</td>
                  <td className="font-mono p-3 text-[12px] text-[var(--muted-foreground)]">{item.created_at}</td>
                  <td className="p-3 text-right">
                    <Button variant="ghost" size="sm" onClick={() => void openDetail(item.uuid)}>
                      {__('Inspect', 'snapsay')}
                    </Button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </Card>
      )}

      {totalPages > 1 && (
        <div className="flex items-center justify-end gap-3">
          <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage((p) => Math.max(1, p - 1))}>
            {__('Previous', 'snapsay')}
          </Button>
          <span className="font-mono text-[12px] text-[var(--muted-foreground)]">
            {page} / {totalPages}
          </span>
          <Button variant="outline" size="sm" disabled={page >= totalPages} onClick={() => setPage((p) => Math.min(totalPages, p + 1))}>
            {__('Next', 'snapsay')}
          </Button>
        </div>
      )}

      <Sheet open={drawerItem !== null} onOpenChange={(open) => !open && setDrawerItem(null)}>
        {drawerItem && (
          <SheetContent closeLabel={__('Close', 'snapsay')}>
            <div className="flex flex-col gap-1 border-b px-6 py-5 pr-16">
              <SheetTitle className="text-[15px] font-medium">{__('Media Details', 'snapsay')}</SheetTitle>
              <SheetDescription className="font-mono truncate text-[12px] text-[var(--muted-foreground)]">
                {drawerItem.uuid}
              </SheetDescription>
            </div>

            <div className="flex flex-col gap-6 p-6">
              <div className="overflow-hidden rounded-[10px] border bg-[var(--muted)] p-1.5">
                {drawerItem.kind === 'image' && (
                  <img src={drawerItem.url} alt={drawerItem.alt_text} className="max-h-80 w-full rounded-[6px] object-contain" />
                )}
                {drawerItem.kind === 'audio' && <audio controls src={drawerItem.url} className="w-full" />}
                {drawerItem.kind === 'video' && (
                  <video controls playsInline src={drawerItem.url} className="max-h-80 w-full rounded-[6px]" />
                )}
              </div>

              <div className="flex flex-wrap gap-2">
                {drawerItem.is_hidden ? (
                  <Button onClick={() => void doSingle('unhide', drawerItem.uuid)}>{__('Unhide Media', 'snapsay')}</Button>
                ) : (
                  <Button variant="outline" onClick={() => void doSingle('hide', drawerItem.uuid)}>
                    {__('Hide Media', 'snapsay')}
                  </Button>
                )}
                <Button variant="destructive" onClick={() => setPendingPurge({ kind: 'single', uuid: drawerItem.uuid })}>
                  {__('Purge Permanently', 'snapsay')}
                </Button>
                {drawerItem.attachable?.edit_url && (
                  <Button variant="outline" asChild>
                    <a href={drawerItem.attachable.edit_url}>{__('Edit Comment', 'snapsay')}</a>
                  </Button>
                )}
              </div>

              <dl className="grid grid-cols-[120px_minmax(0,1fr)] gap-x-4 gap-y-3 text-[13px]">
                <DetailRow label="MIME" value={drawerItem.mime_type} mono />
                <DetailRow label={__('Size', 'snapsay')} value={formatBytes(drawerItem.size_bytes)} mono />
                <DetailRow
                  label={__('Zone (Actual / Desired)', 'snapsay')}
                  value={`${drawerItem.storage_zone} / ${drawerItem.desired_zone}`}
                  mono
                />
                <DetailRow label={__('Driver', 'snapsay')} value={drawerItem.storage_driver} mono />
                <DetailRow label="SHA-256" value={drawerItem.checksum_sha256} mono truncate />
              </dl>
            </div>
          </SheetContent>
        )}
      </Sheet>

      <ConfirmDialog
        open={pendingPurge !== null}
        title={__('Purge Permanently', 'snapsay')}
        description={
          pendingPurge?.kind === 'bulk'
            ? __('Permanently delete all selected media items?', 'snapsay')
            : __('Permanently delete this media item and its files?', 'snapsay')
        }
        confirmLabel={__('Purge Permanently', 'snapsay')}
        cancelLabel={__('Cancel', 'snapsay')}
        onConfirm={confirmPurge}
        onCancel={() => setPendingPurge(null)}
      />
    </div>
  );
}

function Metric({ label, value, accent = false }: { label: string; value: string; accent?: boolean }): React.JSX.Element {
  return (
    <div className="flex flex-col gap-1">
      <dt className="text-[13px] text-[var(--muted-foreground)]">{label}</dt>
      <dd
        className={cn(
          'font-mono text-[28px] font-medium leading-9 tracking-[-0.02em]',
          accent && 'text-[var(--safelight)]',
        )}
      >
        {value}
      </dd>
    </div>
  );
}

function DetailRow({
  label,
  value,
  mono = false,
  truncate = false,
}: {
  label: string;
  value: string;
  mono?: boolean;
  truncate?: boolean;
}): React.JSX.Element {
  return (
    <>
      <dt className="text-[var(--muted-foreground)]">{label}</dt>
      <dd className={cn(mono && 'font-mono text-[12px] leading-5', truncate && 'truncate')} title={truncate ? value : undefined}>
        {value}
      </dd>
    </>
  );
}
