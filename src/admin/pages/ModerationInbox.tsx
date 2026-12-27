import { useCallback, useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import {
  Clock,
  EyeOff,
  HardDrive,
  Images,
  LayoutGrid,
  Play,
  Search,
  Table2,
} from 'lucide-react';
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
import { getAdminConfig } from '../registry';

type TabKey = 'needs_review' | 'attached' | 'hidden' | 'staged';
type Pending = { kind: 'single'; uuid: string } | { kind: 'bulk' } | null;

export interface ModerationInboxProps {
  initialUuid?: string | null;
}

const WAVEFORM_BARS = [10, 18, 28, 16, 30, 22, 14, 26, 19, 12, 24, 16, 9];

function formatDuration(ms: number | null): string {
  if (!ms || ms <= 0) {
    return '';
  }
  const totalSec = Math.max(1, Math.round(ms / 1000));
  const mins = Math.floor(totalSec / 60);
  const secs = totalSec % 60;
  return `${mins}:${String(secs).padStart(2, '0')}`;
}

function formatShortDate(raw: string): string {
  if (!raw) {
    return '';
  }
  const parsed = new Date(raw.includes('T') ? raw : `${raw.replace(' ', 'T')}Z`);
  if (Number.isNaN(parsed.getTime())) {
    return raw.slice(0, 10);
  }
  return new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric' }).format(parsed);
}

function mediaKindLabel(item: AdminMediaItem): string {
  const dur = formatDuration(item.duration_ms);
  if (item.kind === 'audio') {
    return dur ? `${__('Voice', 'snapsay')} · ${dur}` : __('Voice', 'snapsay');
  }
  if (item.kind === 'video') {
    return dur ? `${__('Video', 'snapsay')} · ${dur}` : __('Video', 'snapsay');
  }
  return __('Photo', 'snapsay');
}

export function ModerationInbox({ initialUuid = null }: ModerationInboxProps): React.JSX.Element {
  const config = getAdminConfig();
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
  const [notice, setNotice] = useState<{ kind: 'info' | 'error'; text: string } | null>(null);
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
      setNotice({ kind: 'error', text: __('Failed to load moderation inbox.', 'snapsay') });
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

  const selectTab = (next: TabKey) => {
    setTab(next);
    setPage(1);
    setSelected([]);
  };

  const openDetail = async (uuid: string) => {
    try {
      setDrawerItem(await getAdminMedia(uuid));
    } catch {
      setNotice({ kind: 'error', text: __('Could not load media details.', 'snapsay') });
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
      setNotice({ kind: 'info', text: __('Moderation action completed.', 'snapsay') });
      void loadData();
    } catch {
      setNotice({ kind: 'error', text: __('Action failed. Please try again.', 'snapsay') });
    }
  };

  const doBulk = async (action: 'hide' | 'unhide' | 'purge') => {
    if (selected.length === 0) {
      return;
    }
    try {
      const res = await bulkModerateMedia(selected, action);
      setSelected([]);
      setNotice({ kind: 'info', text: `${res.succeeded.length} ${__('updated', 'snapsay')}` });
      void loadData();
    } catch {
      setNotice({ kind: 'error', text: __('Bulk action failed.', 'snapsay') });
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

  const hasFilters = kind !== 'all' || search.trim() !== '';
  const hasCloudDrivers = config.storageDrivers.some((d) => d !== 'local');

  const emptyStateCopy = (): { title: string; hint: string } => {
    if (hasFilters) {
      return {
        title: __('No media matches your current filter', 'snapsay'),
        hint: __('Try clearing the search query or switching media kind back to all.', 'snapsay'),
      };
    }
    if (tab === 'needs_review') {
      return {
        title: __('Moderation queue is clear', 'snapsay'),
        hint: __('Attachments from comments held for approval will appear here.', 'snapsay'),
      };
    }
    if (tab === 'hidden') {
      return {
        title: __('No hidden media items', 'snapsay'),
        hint: __('Items hidden by moderators or AI screening are listed here without deleting the parent comment.', 'snapsay'),
      };
    }
    if (tab === 'staged') {
      return {
        title: __('No staged uploads in transit', 'snapsay'),
        hint: __('Temporary uploads waiting for a comment form submission show here until claimed or swept.', 'snapsay'),
      };
    }
    return {
      title: __('No attached media yet', 'snapsay'),
      hint: __('Photos, voice notes, and video clips attached to comments will appear here.', 'snapsay'),
    };
  };

  return (
    <div className="flex flex-col gap-6">
      {/* Top 4-Card KPI Board */}
      <div
        className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4"
        role="region"
        aria-label={__('Media overview', 'snapsay')}
      >
        {!stats ? (
          Array.from({ length: 4 }, (_, i) => <Skeleton key={i} className="h-[112px] rounded-[12px]" />)
        ) : (
          <>
            <KpiCard
              label={__('Total Media', 'snapsay')}
              value={String(stats.attached)}
              icon={Images}
              footer={`${stats.images} ${__('photo', 'snapsay')} · ${stats.audio} ${__('voice', 'snapsay')} · ${stats.video} ${__('video', 'snapsay')}`}
              active={tab === 'attached'}
              onClick={() => selectTab('attached')}
            />
            <KpiCard
              label={__('Pending Review', 'snapsay')}
              value={String(stats.pending_review)}
              icon={Clock}
              alert={stats.pending_review > 0}
              footer={
                stats.pending_review > 0
                  ? __('Awaiting approval', 'snapsay')
                  : __('All caught up', 'snapsay')
              }
              active={tab === 'needs_review'}
              onClick={() => selectTab('needs_review')}
            />
            <KpiCard
              label={__('Hidden Items', 'snapsay')}
              value={String(stats.hidden)}
              icon={EyeOff}
              footer={`${__('Not shown on site', 'snapsay')} · ${stats.staged} ${__('staged', 'snapsay')}`}
              active={tab === 'hidden'}
              onClick={() => selectTab('hidden')}
            />
            <KpiCard
              label={__('Storage Used', 'snapsay')}
              value={formatBytes(stats.storage_bytes)}
              icon={HardDrive}
              footer={
                hasCloudDrivers
                  ? `${__('Local + cloud drivers', 'snapsay')} · ${stats.total} ${__('files', 'snapsay')}`
                  : `${__('Local disk', 'snapsay')} · ${stats.total} ${__('files', 'snapsay')}`
              }
            />
          </>
        )}
      </div>

      {/* Filter & View Toolbar */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <Tabs value={tab} onValueChange={(v) => selectTab(v as TabKey)}>
          <TabsList>
            <TabsTrigger value="needs_review">
              {__('Needs Review', 'snapsay')}
              {stats && (
                <span className="font-mono text-[11px] font-normal text-[var(--muted-foreground)]">
                  {stats.pending_review}
                </span>
              )}
            </TabsTrigger>
            <TabsTrigger value="attached">
              {__('All Attached', 'snapsay')}
              {stats && (
                <span className="font-mono text-[11px] font-normal text-[var(--muted-foreground)]">
                  {stats.attached}
                </span>
              )}
            </TabsTrigger>
            <TabsTrigger value="hidden">
              {__('Hidden', 'snapsay')}
              {stats && (
                <span className="font-mono text-[11px] font-normal text-[var(--muted-foreground)]">
                  {stats.hidden}
                </span>
              )}
            </TabsTrigger>
            <TabsTrigger value="staged">
              {__('Staged', 'snapsay')}
              {stats && (
                <span className="font-mono text-[11px] font-normal text-[var(--muted-foreground)]">
                  {stats.staged}
                </span>
              )}
            </TabsTrigger>
          </TabsList>
        </Tabs>

        <div className="flex flex-wrap items-center gap-2">
          <NativeSelect
            aria-label={__('Filter by media kind', 'snapsay')}
            className="snapsay-control--compact"
            value={kind}
            onChange={(e) => {
              setKind(e.target.value as 'all' | 'image' | 'audio' | 'video');
              setPage(1);
            }}
          >
            <option value="all">{__('All kinds', 'snapsay')}</option>
            <option value="image">{__('Photos', 'snapsay')}</option>
            <option value="audio">{__('Voice', 'snapsay')}</option>
            <option value="video">{__('Video', 'snapsay')}</option>
          </NativeSelect>

          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-1/2 size-[15px] -translate-y-1/2 stroke-[1.5] text-[var(--muted-foreground)]" />
            <Input
              type="search"
              aria-label={__('Search media by UUID or alt text', 'snapsay')}
              className="snapsay-control--search snapsay-control--compact w-56 pl-8"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder={__('Search title or UUID…', 'snapsay')}
            />
          </div>

          <Button
            variant="outline"
            size="icon"
            onClick={() => setView(view === 'grid' ? 'table' : 'grid')}
            aria-label={view === 'grid' ? __('Switch to table view', 'snapsay') : __('Switch to grid view', 'snapsay')}
            title={view === 'grid' ? __('Table View', 'snapsay') : __('Grid View', 'snapsay')}
          >
            {view === 'grid' ? <Table2 /> : <LayoutGrid />}
          </Button>
        </div>
      </div>

      {notice && (
        <div
          role="status"
          className={cn(
            'rounded-[8px] border px-3.5 py-2.5 text-[13px]',
            notice.kind === 'error'
              ? 'border-[#b42318]/25 bg-[var(--destructive-soft)] text-[var(--destructive)]'
              : 'bg-[var(--card)] text-[var(--foreground)]',
          )}
        >
          {notice.text}
        </div>
      )}

      {selected.length > 0 && (
        <div className="sticky top-[92px] z-10 flex flex-wrap items-center gap-2 rounded-[10px] bg-[var(--primary)] px-4 py-2 text-[13px] text-[var(--primary-foreground)] shadow-[var(--shadow-bar)]">
          <span className="font-mono text-[12px]">
            {selected.length} {__('selected', 'snapsay')}
          </span>
          <Button size="sm" variant="ghost" className="text-inherit hover:bg-white/10 hover:text-white" onClick={() => void doBulk('hide')}>
            {__('Hide', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="text-inherit hover:bg-white/10 hover:text-white" onClick={() => void doBulk('unhide')}>
            {__('Unhide', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="text-[#fca5a5] hover:bg-white/10 hover:text-[#fecaca]" onClick={() => setPendingPurge({ kind: 'bulk' })}>
            {__('Purge Permanently', 'snapsay')}
          </Button>
          <Button size="sm" variant="ghost" className="ml-auto text-inherit hover:bg-white/10 hover:text-white" onClick={() => setSelected([])}>
            {__('Clear', 'snapsay')}
          </Button>
        </div>
      )}

      {/* Grid / Table / Empty Content */}
      {loading ? (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {Array.from({ length: 8 }, (_, i) => (
            <Skeleton key={i} className="h-[224px] rounded-[12px]" />
          ))}
        </div>
      ) : items.length === 0 ? (
        <Card className="border-dashed bg-transparent px-6 py-14 text-center shadow-none">
          <p className="text-[14px] font-medium text-[var(--foreground)]">{emptyStateCopy().title}</p>
          <p className="mx-auto mt-1.5 max-w-[440px] text-[13px] text-[var(--muted-foreground)]">
            {emptyStateCopy().hint}
          </p>
          {hasFilters && (
            <div className="mt-4">
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  setKind('all');
                  setSearch('');
                  setPage(1);
                }}
              >
                {__('Reset filters', 'snapsay')}
              </Button>
            </div>
          )}
        </Card>
      ) : view === 'grid' ? (
        <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {items.map((item) => {
            const isSelected = selected.includes(item.uuid);
            const title = item.context?.title || item.uuid.slice(0, 8);
            const isPrivate = item.storage_zone !== 'public';

            return (
              <li key={item.uuid} className="group">
                <Card
                  className={cn(
                    'flex h-full flex-col overflow-hidden transition-[border-color,box-shadow] duration-150 hover:border-[var(--border-strong)]',
                    isSelected && 'border-[var(--foreground)] shadow-[0_0_0_1px_var(--foreground)]',
                  )}
                >
                  <div
                    className={cn(
                      'relative aspect-[16/10] overflow-hidden border-b',
                      item.kind === 'video'
                        ? 'bg-[#1e1e22]'
                        : item.kind === 'image'
                          ? 'bg-[#18181b]'
                          : 'bg-[var(--muted)]',
                    )}
                  >
                    <button
                      type="button"
                      onClick={() => void openDetail(item.uuid)}
                      className="flex size-full items-center justify-center"
                      aria-label={`${__('Inspect', 'snapsay')} ${title}`}
                    >
                      {item.kind === 'image' ? (
                        <img
                          src={item.thumb_url || item.url}
                          alt={item.alt_text || title}
                          loading="lazy"
                          className="size-full object-cover"
                        />
                      ) : item.kind === 'video' ? (
                        <>
                          {item.thumb_url && (
                            <img
                              src={item.thumb_url}
                              alt=""
                              loading="lazy"
                              className="absolute inset-0 size-full object-cover opacity-70"
                            />
                          )}
                          <span
                            aria-hidden="true"
                            className="relative flex size-9 items-center justify-center rounded-full border border-white/25 bg-white/15 text-white"
                          >
                            <Play className="ml-0.5 size-4 fill-current stroke-none" />
                          </span>
                        </>
                      ) : (
                        <div className="flex h-8 items-center gap-[3px]" aria-hidden="true">
                          {WAVEFORM_BARS.map((h, i) => (
                            <span
                              key={i}
                              style={{ height: `${h}px` }}
                              className="w-[3px] rounded-full bg-[#a1a1aa]"
                            />
                          ))}
                        </div>
                      )}
                    </button>

                    <span className="font-mono pointer-events-none absolute bottom-2 left-2 rounded-[5px] bg-[#18181b]/80 px-1.5 py-0.5 text-[11px] font-medium leading-4 text-[#fafafa]">
                      {mediaKindLabel(item)}
                    </span>

                    <span
                      className={cn(
                        'absolute left-2 top-2 rounded-[6px] bg-[var(--card)]/95 p-1 shadow-xs transition-opacity',
                        isSelected
                          ? 'opacity-100'
                          : 'opacity-0 group-hover:opacity-100 focus-within:opacity-100',
                      )}
                    >
                      <Checkbox
                        checked={isSelected}
                        onCheckedChange={() => toggleSelect(item.uuid)}
                        aria-label={`${__('Select', 'snapsay')} ${title}`}
                      />
                    </span>

                    {item.is_hidden && (
                      <Badge variant="review" className="absolute right-2 top-2">
                        <EyeOff className="size-3" />
                        {__('Hidden', 'snapsay')}
                      </Badge>
                    )}
                  </div>

                  <div className="flex flex-1 flex-col gap-2 px-3.5 py-3">
                    <div className="flex items-baseline justify-between gap-2">
                      <span className="truncate text-[13px] font-medium text-[var(--foreground)]" title={title}>
                        {title}
                      </span>
                      <span className="font-mono shrink-0 text-[12px] text-[var(--muted-foreground)]">
                        {formatBytes(item.size_bytes)}
                      </span>
                    </div>

                    <div className="mt-auto flex items-center justify-between gap-2 border-t pt-2 text-[12px] text-[var(--muted-foreground)]">
                      <span className="inline-flex min-w-0 items-center gap-1.5 truncate">
                        <span
                          aria-hidden="true"
                          className={cn(
                            'size-1.5 shrink-0 rounded-full',
                            isPrivate ? 'bg-[var(--safelight)]' : 'bg-[var(--good)]',
                          )}
                        />
                        <span className="capitalize">{item.storage_zone}</span>
                        {item.created_at && (
                          <>
                            <span aria-hidden="true">·</span>
                            <span>{formatShortDate(item.created_at)}</span>
                          </>
                        )}
                      </span>

                      <button
                        type="button"
                        onClick={() => void openDetail(item.uuid)}
                        className="shrink-0 text-[12px] font-medium text-[var(--secondary-foreground)] underline-offset-2 transition-colors hover:text-[var(--foreground)] hover:underline"
                      >
                        {__('Inspect', 'snapsay')}
                      </button>
                    </div>
                  </div>
                </Card>
              </li>
            );
          })}
        </ul>
      ) : (
        <Card className="overflow-x-auto">
          <table className="w-full text-left text-[13px]">
            <thead className="border-b bg-[var(--background)] text-[12px] text-[var(--muted-foreground)]">
              <tr>
                <th className="w-10 px-3.5 py-2.5" />
                <th className="px-3.5 py-2.5 font-medium">{__('Kind', 'snapsay')}</th>
                <th className="px-3.5 py-2.5 font-medium">{__('Post / Context', 'snapsay')}</th>
                <th className="px-3.5 py-2.5 font-medium">{__('Zone', 'snapsay')}</th>
                <th className="px-3.5 py-2.5 text-right font-medium">{__('Size', 'snapsay')}</th>
                <th className="px-3.5 py-2.5 font-medium">{__('Created', 'snapsay')}</th>
                <th className="px-3.5 py-2.5" />
              </tr>
            </thead>
            <tbody>
              {items.map((item) => {
                const isPrivate = item.storage_zone !== 'public';
                return (
                  <tr key={item.uuid} className="border-b transition-colors last:border-0 hover:bg-[var(--background)]">
                    <td className="px-3.5 py-3">
                      <Checkbox
                        checked={selected.includes(item.uuid)}
                        onCheckedChange={() => toggleSelect(item.uuid)}
                        aria-label={__('Select media item', 'snapsay')}
                      />
                    </td>
                    <td className="px-3.5 py-3 font-medium">
                      <span className="inline-flex items-center gap-2">
                        <span>{mediaKindLabel(item)}</span>
                        {item.is_hidden && <Badge variant="review">{__('Hidden', 'snapsay')}</Badge>}
                      </span>
                    </td>
                    <td className="max-w-[280px] truncate px-3.5 py-3">{item.context?.title || '—'}</td>
                    <td className="px-3.5 py-3">
                      <span className="inline-flex items-center gap-1.5 text-[12px] text-[var(--secondary-foreground)]">
                        <span
                          aria-hidden="true"
                          className={cn(
                            'size-1.5 rounded-full',
                            isPrivate ? 'bg-[var(--safelight)]' : 'bg-[var(--good)]',
                          )}
                        />
                        <span className="capitalize">{item.storage_zone}</span>
                      </span>
                    </td>
                    <td className="font-mono px-3.5 py-3 text-right text-[12px]">{formatBytes(item.size_bytes)}</td>
                    <td className="font-mono px-3.5 py-3 text-[12px] text-[var(--muted-foreground)]">
                      {item.created_at}
                    </td>
                    <td className="px-3.5 py-3 text-right">
                      <Button variant="ghost" size="sm" onClick={() => void openDetail(item.uuid)}>
                        {__('Inspect', 'snapsay')}
                      </Button>
                    </td>
                  </tr>
                );
              })}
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
          <Button
            variant="outline"
            size="sm"
            disabled={page >= totalPages}
            onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
          >
            {__('Next', 'snapsay')}
          </Button>
        </div>
      )}

      <Sheet open={drawerItem !== null} onOpenChange={(open) => !open && setDrawerItem(null)}>
        {drawerItem && (
          <SheetContent closeLabel={__('Close', 'snapsay')}>
            <div className="flex flex-col gap-1 border-b px-6 py-5 pr-16">
              <SheetTitle className="text-[15px] font-medium">
                {drawerItem.context?.title || __('Media Details', 'snapsay')}
              </SheetTitle>
              <SheetDescription className="font-mono truncate text-[12px] text-[var(--muted-foreground)]">
                {drawerItem.uuid}
              </SheetDescription>
            </div>

            <div className="flex flex-col gap-6 p-6">
              <div className="overflow-hidden rounded-[10px] border bg-[var(--muted)] p-1.5">
                {drawerItem.kind === 'image' && (
                  <img
                    src={drawerItem.url}
                    alt={drawerItem.alt_text}
                    className="max-h-80 w-full rounded-[6px] object-contain"
                  />
                )}
                {drawerItem.kind === 'audio' && <audio controls src={drawerItem.url} className="w-full" />}
                {drawerItem.kind === 'video' && (
                  <video controls playsInline src={drawerItem.url} className="max-h-80 w-full rounded-[6px]" />
                )}
              </div>

              <div className="flex flex-wrap gap-2">
                {drawerItem.is_hidden ? (
                  <Button size="sm" onClick={() => void doSingle('unhide', drawerItem.uuid)}>
                    {__('Unhide Media', 'snapsay')}
                  </Button>
                ) : (
                  <Button size="sm" variant="outline" onClick={() => void doSingle('hide', drawerItem.uuid)}>
                    {__('Hide Media', 'snapsay')}
                  </Button>
                )}
                <Button
                  size="sm"
                  variant="destructive"
                  onClick={() => setPendingPurge({ kind: 'single', uuid: drawerItem.uuid })}
                >
                  {__('Purge Permanently', 'snapsay')}
                </Button>
                {drawerItem.attachable?.edit_url && (
                  <Button size="sm" variant="outline" asChild>
                    <a href={drawerItem.attachable.edit_url}>{__('Edit Comment', 'snapsay')}</a>
                  </Button>
                )}
              </div>

              <dl className="grid grid-cols-[128px_minmax(0,1fr)] gap-x-4 gap-y-3 text-[13px]">
                <DetailRow label="MIME" value={drawerItem.mime_type} mono />
                <DetailRow label={__('Size', 'snapsay')} value={formatBytes(drawerItem.size_bytes)} mono />
                {drawerItem.duration_ms ? (
                  <DetailRow label={__('Duration', 'snapsay')} value={formatDuration(drawerItem.duration_ms)} mono />
                ) : null}
                {drawerItem.width && drawerItem.height ? (
                  <DetailRow label={__('Dimensions', 'snapsay')} value={`${drawerItem.width} × ${drawerItem.height}`} mono />
                ) : null}
                <DetailRow
                  label={__('Zone (Actual / Desired)', 'snapsay')}
                  value={`${drawerItem.storage_zone} / ${drawerItem.desired_zone}`}
                  mono
                />
                <DetailRow label={__('Driver', 'snapsay')} value={drawerItem.storage_driver} mono />
                <DetailRow label={__('Created', 'snapsay')} value={drawerItem.created_at} mono />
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

function KpiCard({
  label,
  value,
  footer,
  icon: Icon,
  active = false,
  alert = false,
  onClick,
}: {
  label: string;
  value: string;
  footer: string;
  icon: React.ComponentType<{ className?: string }>;
  active?: boolean;
  alert?: boolean;
  onClick?: () => void;
}): React.JSX.Element {
  const baseClass = cn(
    'flex flex-col gap-2.5 rounded-[12px] border bg-[var(--card)] px-5 py-4 text-left shadow-[var(--shadow-xs)] transition-[border-color,box-shadow] duration-150',
    onClick && 'hover:border-[var(--border-strong)]',
    active && 'border-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--foreground)]',
  );

  const inner = (
    <>
      <div className="flex items-center justify-between gap-2">
        <span className="text-[13px] font-normal text-[var(--secondary-foreground)]">{label}</span>
        <Icon className="size-4 shrink-0 stroke-[1.5] text-[var(--muted-foreground)]" />
      </div>
      <div
        className={cn(
          'font-mono text-[28px] font-medium leading-8 tracking-[-0.02em] text-[var(--foreground)]',
          alert && 'text-[var(--safelight)]',
        )}
      >
        {value}
      </div>
      <div className="tabular-nums flex items-center gap-1.5 text-[12px] leading-4 text-[var(--muted-foreground)]">
        {alert && <span aria-hidden="true" className="size-1.5 shrink-0 rounded-full bg-[var(--safelight)]" />}
        <span className="truncate">{footer}</span>
      </div>
    </>
  );

  if (onClick) {
    return (
      <button type="button" onClick={onClick} aria-pressed={active} className={baseClass}>
        {inner}
      </button>
    );
  }

  return <div className={baseClass}>{inner}</div>;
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
