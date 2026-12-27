import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import {
  Camera,
  Check,
  Cloud,
  Database,
  KeyRound,
  LayoutGrid,
  Shield,
  ShoppingBag,
  SlidersHorizontal,
  Sparkles,
} from 'lucide-react';
import { getAdminSettings, updateAdminSettings } from '../api';
import { getAdminConfig, type AdminSettingsTabDefinition } from '../registry';
import {
  Badge,
  Button,
  Card,
  Input,
  Label,
  NativeSelect,
  Skeleton,
  Switch,
} from '../components/ui';
import { cn } from '../lib/utils';

type Settings = Record<string, unknown>;

const CORE_TABS: Array<{
  id: string;
  title: string;
  icon: React.ComponentType<{ className?: string }>;
}> = [
  { id: 'general', title: __('General & Placement', 'snapsay'), icon: LayoutGrid },
  { id: 'capture', title: __('Capture & Limits', 'snapsay'), icon: Camera },
  { id: 'permissions', title: __('Permissions & Trust', 'snapsay'), icon: Shield },
  { id: 'storage', title: __('Storage & Privacy', 'snapsay'), icon: Database },
];

function addonTabIcon(id: string): React.ComponentType<{ className?: string }> {
  if (id === 'pro-cloud') return Cloud;
  if (id === 'pro-ai') return Sparkles;
  if (id === 'pro-woo-growth') return ShoppingBag;
  if (id === 'pro-license') return KeyRound;
  return SlidersHorizontal;
}

function driverLabel(driver: string): string {
  if (driver === 'local') return __('Local WordPress Storage', 'snapsay');
  if (driver === 's3') return __('Cloudflare R2 / S3-Compatible (s3)', 'snapsay');
  if (driver === 'bunny') return __('Bunny Storage + CDN (bunny)', 'snapsay');
  return driver;
}

function postTypeHint(slug: string): string {
  if (slug === 'post') return __('Standard blog comments', 'snapsay');
  if (slug === 'page') return __('Pages with comments open', 'snapsay');
  if (slug === 'product') return __('WooCommerce product reviews', 'snapsay');
  if (slug === 'attachment') return __('Attachment pages', 'snapsay');
  return __('Custom post type comments', 'snapsay');
}

export function SettingsPage(): React.JSX.Element {
  const config = getAdminConfig();
  const [settings, setSettings] = useState<Settings | null>(null);
  const [savedSnapshot, setSavedSnapshot] = useState<Settings | null>(null);
  const [activeTab, setActiveTab] = useState<string>('general');
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);
  const [addonTabs, setAddonTabs] = useState<AdminSettingsTabDefinition[]>(
    () => window.snapsayAdmin?.getSettingsTabs() ?? [],
  );

  useEffect(() => {
    void getAdminSettings().then((data) => {
      setSettings(data);
      setSavedSnapshot(data);
    });
    return window.snapsayAdmin?.subscribe(() => {
      setAddonTabs(window.snapsayAdmin?.getSettingsTabs() ?? []);
    });
  }, []);

  const isDirty =
    settings !== null &&
    savedSnapshot !== null &&
    JSON.stringify(settings) !== JSON.stringify(savedSnapshot);

  useEffect(() => {
    if (!isDirty) {
      return;
    }
    const onBeforeUnload = (e: BeforeUnloadEvent) => {
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', onBeforeUnload);
    return () => window.removeEventListener('beforeunload', onBeforeUnload);
  }, [isDirty]);

  const savePatch = async (patch: Settings) => {
    setSaving(true);
    setNotice(null);
    try {
      const updated = await updateAdminSettings(patch);
      setSettings(updated);
      setSavedSnapshot(updated);
      setNotice({ kind: 'ok', text: __('Settings saved.', 'snapsay') });
    } catch {
      setNotice({ kind: 'err', text: __('Failed to save settings.', 'snapsay') });
    } finally {
      setSaving(false);
    }
  };

  if (!settings) {
    return (
      <div className="snapsay-settings-layout" aria-label={__('Loading settings…', 'snapsay')}>
        <div className="flex flex-col gap-2">
          <Skeleton className="h-8 w-full" />
          <Skeleton className="h-8 w-full" />
          <Skeleton className="h-8 w-full" />
          <Skeleton className="h-8 w-full" />
        </div>
        <Skeleton className="h-80 w-full rounded-[12px]" />
      </div>
    );
  }

  const enabledTypes = Array.isArray(settings.enabled_post_types) ? (settings.enabled_post_types as string[]) : [];
  const set = (key: string, value: unknown) => {
    setNotice(null);
    setSettings({ ...settings, [key]: value });
  };

  const togglePostType = (slug: string) => {
    const next = enabledTypes.includes(slug)
      ? enabledTypes.filter((s) => s !== slug)
      : [...enabledTypes, slug];
    set('enabled_post_types', next);
  };

  const activeAddon = addonTabs.find((t) => t.id === activeTab);
  const proLicenseMode = (window.snapsayAdminConfig as { pro?: { licenseMode?: string } } | undefined)?.pro
    ?.licenseMode;

  return (
    <div className="snapsay-settings-layout">
      {/* Sticky Left Vertical Section Rail (scales seamlessly across Core + Pro tabs without wrapping) */}
      <nav className="snapsay-settings-rail" aria-label={__('Settings sections', 'snapsay')}>
        <div className="snapsay-rail-group-label px-2.5 pb-1.5 pt-1 text-[12px] font-medium text-[var(--muted-foreground)]">
          {__('Core', 'snapsay')}
        </div>
        {CORE_TABS.map((tab) => {
          const Icon = tab.icon;
          const active = activeTab === tab.id;
          return (
            <button
              key={tab.id}
              type="button"
              onClick={() => setActiveTab(tab.id)}
              aria-current={active ? 'page' : undefined}
              className={cn(
                'flex h-[34px] shrink-0 items-center gap-2.5 whitespace-nowrap rounded-[8px] px-2.5 text-left text-[13px] transition-colors',
                active
                  ? 'bg-[var(--card)] font-medium text-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--border),var(--shadow-xs)]'
                  : 'text-[var(--secondary-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
              )}
            >
              <Icon
                className={cn(
                  'size-4 shrink-0 stroke-[1.5]',
                  active ? 'text-[var(--foreground)]' : 'text-[var(--muted-foreground)]',
                )}
              />
              <span>{tab.title}</span>
            </button>
          );
        })}

        {addonTabs.length > 0 && (
          <>
            <div className="snapsay-rail-group-label px-2.5 pb-1.5 pt-4 text-[12px] font-medium text-[var(--muted-foreground)]">
              {__('Pro Extensions', 'snapsay')}
            </div>
            {addonTabs.map((tab) => {
              const Icon = addonTabIcon(tab.id);
              const active = activeTab === tab.id;
              return (
                <button
                  key={tab.id}
                  type="button"
                  onClick={() => setActiveTab(tab.id)}
                  aria-current={active ? 'page' : undefined}
                  className={cn(
                    'flex h-[34px] shrink-0 items-center gap-2.5 whitespace-nowrap rounded-[8px] px-2.5 text-left text-[13px] transition-colors',
                    active
                      ? 'bg-[var(--card)] font-medium text-[var(--foreground)] shadow-[inset_0_0_0_1px_var(--border),var(--shadow-xs)]'
                      : 'text-[var(--secondary-foreground)] hover:bg-[var(--muted)] hover:text-[var(--foreground)]',
                  )}
                >
                  <Icon
                    className={cn(
                      'size-4 shrink-0 stroke-[1.5]',
                      active ? 'text-[var(--foreground)]' : 'text-[var(--muted-foreground)]',
                    )}
                  />
                  <span className="truncate">{tab.title}</span>
                  {tab.id === 'pro-license' && proLicenseMode && (
                    <span
                      className={cn(
                        'ml-auto rounded-[4px] px-1.5 py-0.5 text-[11px] font-medium leading-3',
                        proLicenseMode === 'active'
                          ? 'bg-[var(--good-soft)] text-[var(--good)]'
                          : 'bg-[var(--safelight-soft)] text-[var(--safelight)]',
                      )}
                    >
                      {proLicenseMode === 'active' ? __('Active', 'snapsay') : __('Inactive', 'snapsay')}
                    </span>
                  )}
                </button>
              );
            })}
          </>
        )}
      </nav>

      {/* Right Fluid Content Panel */}
      <div className="flex min-w-0 flex-col gap-4">
        {activeTab === 'general' && (
          <Card className="overflow-hidden">
            <SectionHeader
              title={__('General & Placement', 'snapsay')}
              description={__('Choose where the media composer appears and how comment submissions are validated', 'snapsay')}
            />
            <div className="flex flex-col">
              <div className="flex flex-col gap-3 border-b px-6 py-[18px]">
                <div>
                  <Label>{__('Enabled post types', 'snapsay')}</Label>
                  <p className="mt-0.5 text-[12px] leading-[18px] text-[var(--muted-foreground)]">
                    {__('Show photo, voice, and video attachment controls on comment forms for selected post types', 'snapsay')}
                  </p>
                </div>
                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                  {config.postTypes.map((pt) => {
                    const checked = enabledTypes.includes(pt.slug);
                    return (
                      <button
                        key={pt.slug}
                        type="button"
                        role="checkbox"
                        aria-checked={checked}
                        onClick={() => togglePostType(pt.slug)}
                        className={cn(
                          'flex items-center justify-between gap-3 rounded-[8px] border px-3.5 py-3 text-left transition-colors',
                          checked
                            ? 'border-[var(--foreground)] bg-[var(--background)]'
                            : 'border-[var(--input)] bg-[var(--card)] hover:bg-[var(--background)]',
                        )}
                      >
                        <span className="min-w-0">
                          <span className="block truncate text-[13px] font-medium text-[var(--foreground)]">
                            {pt.label}
                          </span>
                          <span className="block truncate text-[12px] text-[var(--muted-foreground)]">
                            {postTypeHint(pt.slug)}
                          </span>
                        </span>
                        <span
                          aria-hidden="true"
                          className={cn(
                            'flex size-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors',
                            checked
                              ? 'border-[var(--primary)] bg-[var(--primary)] text-white'
                              : 'border-[var(--input)] bg-[var(--card)]',
                          )}
                        >
                          {checked && <Check className="size-3 stroke-[2.5]" />}
                        </span>
                      </button>
                    );
                  })}
                </div>
              </div>

              <SettingSwitchRow
                label={__('Allow media-only comments', 'snapsay')}
                description={__('Let commenters submit photos, voice notes, or video clips without typing body text', 'snapsay')}
                checked={Boolean(settings.allow_media_only_comments)}
                onChange={(v) => set('allow_media_only_comments', v)}
              />

              <div className="flex flex-col gap-2.5 px-6 py-[18px]">
                <div>
                  <Label htmlFor="snapsay-consent">{__('Attachment consent checkbox text', 'snapsay')}</Label>
                  <p className="mt-0.5 text-[12px] leading-[18px] text-[var(--muted-foreground)]">
                    {__('Require commenters to confirm media publication rights before posting. Leave blank to disable', 'snapsay')}
                  </p>
                </div>
                <Input
                  id="snapsay-consent"
                  value={String(settings.consent_text ?? '')}
                  onChange={(e) => set('consent_text', e.target.value)}
                  placeholder={__('Leave blank to disable consent checkbox', 'snapsay')}
                />
              </div>
            </div>
          </Card>
        )}

        {activeTab === 'capture' && (
          <Card className="overflow-hidden">
            <SectionHeader
              title={__('Capture & Limits', 'snapsay')}
              description={__('Enable file upload or live browser recording modes and configure per-comment caps (chunked uploads automatically bypass small server caps)', 'snapsay')}
              trailing={
                <Badge variant="secondary" className="font-mono shrink-0">
                  PHP {config.phpUploadMax} / {config.phpPostMax}
                </Badge>
              }
            />
            <div className="flex flex-col">
              <SettingSwitchRow
                label={__('Photo uploads', 'snapsay')}
                description={__('Accept JPEG, PNG, and WebP images with automatic EXIF metadata stripping', 'snapsay')}
                checked={Boolean(settings.enable_images)}
                onChange={(v) => set('enable_images', v)}
              />
              <SettingSwitchRow
                label={__('Voice file uploads', 'snapsay')}
                description={__('Allow commenters to attach pre-recorded audio files', 'snapsay')}
                checked={Boolean(settings.enable_audio_upload)}
                onChange={(v) => set('enable_audio_upload', v)}
              />
              <SettingSwitchRow
                label={__('Live voice recording', 'snapsay')}
                description={__('Enable in-browser microphone recording directly in the comment form', 'snapsay')}
                checked={Boolean(settings.enable_audio_record)}
                onChange={(v) => set('enable_audio_record', v)}
              />
              <SettingSwitchRow
                label={__('Video file uploads', 'snapsay')}
                description={__('Allow commenters to upload short video files via chunked upload sessions', 'snapsay')}
                checked={Boolean(settings.enable_video_upload)}
                onChange={(v) => set('enable_video_upload', v)}
              />
              <SettingSwitchRow
                label={__('Live video recording', 'snapsay')}
                description={__('Enable in-browser camera recording inside the comment composer', 'snapsay')}
                checked={Boolean(settings.enable_video_record)}
                onChange={(v) => set('enable_video_record', v)}
              />

              <div className="flex flex-col gap-3 px-6 py-[18px]">
                <div>
                  <Label>{__('Per-comment quotas', 'snapsay')}</Label>
                  <p className="mt-0.5 text-[12px] leading-[18px] text-[var(--muted-foreground)]">
                    {__('Enforced both in the frontend composer and server-side upload validation', 'snapsay')}
                  </p>
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                  <UnitNumberField
                    id="snapsay-max-images"
                    label={__('Max photos / comment', 'snapsay')}
                    unit={__('files', 'snapsay')}
                    value={Number(settings.max_images_per_comment ?? 5)}
                    onChange={(v) => set('max_images_per_comment', v)}
                  />
                  <UnitNumberField
                    id="snapsay-max-audio"
                    label={__('Max audio duration', 'snapsay')}
                    unit={__('sec', 'snapsay')}
                    value={Math.round(Number(settings.max_audio_duration_ms ?? 180000) / 1000)}
                    onChange={(v) => set('max_audio_duration_ms', v * 1000)}
                  />
                  <UnitNumberField
                    id="snapsay-max-video"
                    label={__('Max video duration', 'snapsay')}
                    unit={__('sec', 'snapsay')}
                    value={Math.round(Number(settings.max_video_duration_ms ?? 60000) / 1000)}
                    onChange={(v) => set('max_video_duration_ms', v * 1000)}
                  />
                </div>
              </div>
            </div>
          </Card>
        )}

        {activeTab === 'permissions' && (
          <Card className="overflow-hidden">
            <SectionHeader
              title={__('Permissions & Trust', 'snapsay')}
              description={__('Control who can attach media and which formats automatically route through moderation', 'snapsay')}
            />
            <div className="flex flex-col">
              <SettingSwitchRow
                label={__('Allow guests to attach media', 'snapsay')}
                description={__('Logged-out visitor uploads are stored in the private zone and always held for manual moderation', 'snapsay')}
                checked={Boolean(settings.allow_guests)}
                onChange={(v) => set('allow_guests', v)}
              />
              {config.hasWooCommerce && (
                <SettingSwitchRow
                  label={__('WooCommerce verified owners only', 'snapsay')}
                  description={__('Restrict product review photo, voice, and video attachments to verified purchasers', 'snapsay')}
                  checked={Boolean(settings.woo_verified_owners_only)}
                  onChange={(v) => set('woo_verified_owners_only', v)}
                />
              )}
              <SettingSwitchRow
                label={__('Always hold video comments for moderation', 'snapsay')}
                description={__('Keep video attachments in private storage until a moderator approves the comment', 'snapsay')}
                checked={Boolean(settings.moderate_video_comments)}
                onChange={(v) => set('moderate_video_comments', v)}
              />
              <SettingSwitchRow
                label={__('Always hold voice notes for moderation', 'snapsay')}
                description={__('Keep audio attachments in private storage until approved in the Moderation queue', 'snapsay')}
                checked={Boolean(settings.moderate_audio_comments)}
                onChange={(v) => set('moderate_audio_comments', v)}
                last
              />
            </div>
          </Card>
        )}

        {activeTab === 'storage' && (
          <Card className="overflow-hidden">
            <SectionHeader
              title={__('Storage & Privacy', 'snapsay')}
              description={__('Choose the active storage backend, retention windows, and cleanup behavior', 'snapsay')}
            />
            <div className="flex flex-col">
              <div className="flex flex-wrap items-center justify-between gap-4 border-b px-6 py-[18px]">
                <div className="min-w-0 max-w-[520px]">
                  <Label htmlFor="snapsay-driver">{__('Active storage driver', 'snapsay')}</Label>
                  <p className="mt-0.5 text-[12px] leading-[18px] text-[var(--muted-foreground)]">
                    {__('Configure cloud bucket credentials under Cloud Storage before switching away from Local', 'snapsay')}
                  </p>
                </div>
                <NativeSelect
                  id="snapsay-driver"
                  className="w-64"
                  value={String(settings.storage_driver ?? 'local')}
                  onChange={(e) => set('storage_driver', e.target.value)}
                >
                  {config.storageDrivers.map((d) => (
                    <option key={d} value={d}>
                      {driverLabel(d)}
                    </option>
                  ))}
                </NativeSelect>
              </div>

              <div className="flex flex-col gap-3 border-b px-6 py-[18px]">
                <div>
                  <Label>{__('Capacity & retention', 'snapsay')}</Label>
                  <p className="mt-0.5 text-[12px] leading-[18px] text-[var(--muted-foreground)]">
                    {__('Set a soft cap for local disk (0 = unlimited) and background pruning windows', 'snapsay')}
                  </p>
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                  <UnitNumberField
                    id="snapsay-soft-cap"
                    label={__('Local storage soft cap', 'snapsay')}
                    unit="MB"
                    value={Number(settings.max_local_storage_mb ?? 0)}
                    onChange={(v) => set('max_local_storage_mb', v)}
                  />
                  <UnitNumberField
                    id="snapsay-orphan-ttl"
                    label={__('Staged orphan TTL', 'snapsay')}
                    unit={__('sec', 'snapsay')}
                    value={Number(settings.staged_ttl_seconds ?? 7200)}
                    onChange={(v) => set('staged_ttl_seconds', v)}
                  />
                  <UnitNumberField
                    id="snapsay-retention"
                    label={__('Audit log retention', 'snapsay')}
                    unit={__('days', 'snapsay')}
                    value={Number(settings.event_retention_days ?? 180)}
                    onChange={(v) => set('event_retention_days', v)}
                  />
                </div>
              </div>

              <SettingSwitchRow
                label={__('Delete all Snapsay data on plugin uninstall', 'snapsay')}
                description={__('Permanently removes custom tables, plugin settings, and local media files when deleting Snapsay', 'snapsay')}
                checked={Boolean(settings.delete_data_on_uninstall)}
                onChange={(v) => set('delete_data_on_uninstall', v)}
                last
              />
            </div>
          </Card>
        )}

        {activeAddon && <activeAddon.component settings={settings} onSave={savePatch} />}

        {/* Sticky Dirty-Aware Save Bar for Core Tabs */}
        {!activeAddon && (
          <div
            className="sticky bottom-4 z-15 flex flex-wrap items-center justify-between gap-3 rounded-[12px] border border-[var(--border-strong)] bg-[var(--card)] px-5 py-3 shadow-[var(--shadow-bar)]"
            role="region"
            aria-label={__('Save settings bar', 'snapsay')}
          >
            <div className="flex items-center gap-2 text-[13px]" role="status">
              {isDirty ? (
                <>
                  <span aria-hidden="true" className="size-[7px] shrink-0 rounded-full bg-[var(--safelight)]" />
                  <span className="font-medium text-[var(--foreground)]">
                    {__('You have unsaved changes', 'snapsay')}
                  </span>
                </>
              ) : notice ? (
                <span
                  className={cn(
                    'font-medium',
                    notice.kind === 'err' ? 'text-[var(--destructive)]' : 'text-[var(--good)]',
                  )}
                >
                  {notice.text}
                </span>
              ) : (
                <span className="text-[var(--muted-foreground)]">{__('All changes saved', 'snapsay')}</span>
              )}
            </div>

            <div className="flex items-center gap-2">
              {isDirty && savedSnapshot && (
                <Button
                  variant="ghost"
                  size="sm"
                  disabled={saving}
                  onClick={() => {
                    setSettings(savedSnapshot);
                    setNotice(null);
                  }}
                >
                  {__('Discard', 'snapsay')}
                </Button>
              )}
              <Button size="sm" disabled={saving} onClick={() => void savePatch(settings)}>
                {saving ? __('Saving…', 'snapsay') : __('Save Settings', 'snapsay')}
              </Button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

function SectionHeader({
  title,
  description,
  trailing,
}: {
  title: string;
  description: string;
  trailing?: React.ReactNode;
}): React.JSX.Element {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3 border-b px-6 py-5">
      <div className="min-w-0 max-w-[640px]">
        <h2 className="text-[15px] font-medium leading-6 text-[var(--foreground)]">{title}</h2>
        <p className="mt-0.5 text-[13px] leading-5 text-[var(--muted-foreground)]">{description}</p>
      </div>
      {trailing}
    </div>
  );
}

function SettingSwitchRow({
  label,
  description,
  checked,
  onChange,
  last = false,
}: {
  label: string;
  description: string;
  checked: boolean;
  onChange: (value: boolean) => void;
  last?: boolean;
}): React.JSX.Element {
  return (
    <label
      className={cn(
        'flex cursor-pointer items-center justify-between gap-6 px-6 py-[18px]',
        !last && 'border-b',
      )}
    >
      <span className="min-w-0 max-w-[560px]">
        <span className="block text-[13px] font-medium leading-5 text-[var(--foreground)]">{label}</span>
        <span className="mt-0.5 block text-[12px] leading-[18px] text-[var(--muted-foreground)]">
          {description}
        </span>
      </span>
      <Switch checked={checked} onCheckedChange={onChange} />
    </label>
  );
}

function UnitNumberField({
  id,
  label,
  unit,
  value,
  onChange,
}: {
  id: string;
  label: string;
  unit: string;
  value: number;
  onChange: (value: number) => void;
}): React.JSX.Element {
  return (
    <div className="flex flex-col gap-1.5">
      <Label htmlFor={id} className="text-[12px] font-normal text-[var(--muted-foreground)]">
        {label}
      </Label>
      <div className="relative flex items-center">
        <Input
          id={id}
          type="number"
          min={0}
          className="snapsay-control--unit font-mono"
          value={value}
          onChange={(e) => onChange(Number.parseInt(e.target.value || '0', 10))}
        />
        <span className="pointer-events-none absolute right-3 text-[12px] text-[var(--muted-foreground)]">
          {unit}
        </span>
      </div>
    </div>
  );
}
