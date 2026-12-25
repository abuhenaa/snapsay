import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { getAdminSettings, updateAdminSettings } from '../api';
import { getAdminConfig, type AdminSettingsTabDefinition } from '../registry';
import {
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Checkbox,
  Input,
  Label,
  NativeSelect,
  Separator,
  Skeleton,
  Switch,
  Tabs,
  TabsList,
  TabsTrigger,
} from '../components/ui';

type Settings = Record<string, unknown>;

export function SettingsPage(): React.JSX.Element {
  const config = getAdminConfig();
  const [settings, setSettings] = useState<Settings | null>(null);
  const [activeTab, setActiveTab] = useState<string>('general');
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState('');
  const [addonTabs, setAddonTabs] = useState<AdminSettingsTabDefinition[]>(
    () => window.snapsayAdmin?.getSettingsTabs() ?? [],
  );

  useEffect(() => {
    void getAdminSettings().then(setSettings);
    return window.snapsayAdmin?.subscribe(() => {
      setAddonTabs(window.snapsayAdmin?.getSettingsTabs() ?? []);
    });
  }, []);

  const savePatch = async (patch: Settings) => {
    setSaving(true);
    setMessage('');
    try {
      const updated = await updateAdminSettings(patch);
      setSettings(updated);
      setMessage(__('Settings saved.', 'snapsay'));
    } catch {
      setMessage(__('Failed to save settings.', 'snapsay'));
    } finally {
      setSaving(false);
    }
  };

  if (!settings) {
    return (
      <div className="flex max-w-[720px] flex-col gap-4" aria-label={__('Loading settings…', 'snapsay')}>
        <Skeleton className="h-9 w-96" />
        <Skeleton className="h-64" />
      </div>
    );
  }

  const enabledTypes = Array.isArray(settings.enabled_post_types) ? (settings.enabled_post_types as string[]) : [];
  const set = (key: string, value: unknown) => setSettings({ ...settings, [key]: value });

  const togglePostType = (slug: string) => {
    const next = enabledTypes.includes(slug)
      ? enabledTypes.filter((s) => s !== slug)
      : [...enabledTypes, slug];
    set('enabled_post_types', next);
  };

  const tabs = [
    { id: 'general', title: __('General & Placement', 'snapsay') },
    { id: 'capture', title: __('Capture & Limits', 'snapsay') },
    { id: 'permissions', title: __('Permissions & Trust', 'snapsay') },
    { id: 'storage', title: __('Storage & Privacy', 'snapsay') },
    ...addonTabs.map((t) => ({ id: t.id, title: t.title })),
  ];
  const activeAddon = addonTabs.find((t) => t.id === activeTab);

  return (
    <div className="flex max-w-[760px] flex-col gap-6">
      <Tabs value={activeTab} onValueChange={setActiveTab}>
        <TabsList className="h-auto flex-wrap">
          {tabs.map((tab) => (
            <TabsTrigger key={tab.id} value={tab.id}>
              {tab.title}
            </TabsTrigger>
          ))}
        </TabsList>
      </Tabs>

      {message && (
        <p role="status" className="rounded-[8px] border bg-[var(--card)] px-3 py-2 text-[13px]">
          {message}
        </p>
      )}

      {activeTab === 'general' && (
        <Card>
          <CardHeader>
            <CardTitle>{__('General & Placement', 'snapsay')}</CardTitle>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            <div className="flex flex-col gap-3">
              <Label>{__('Enabled Post Types', 'snapsay')}</Label>
              <div className="flex flex-wrap gap-x-6 gap-y-3">
                {config.postTypes.map((pt) => (
                  <label key={pt.slug} className="flex items-center gap-2 text-[13px]">
                    <Checkbox
                      checked={enabledTypes.includes(pt.slug)}
                      onCheckedChange={() => togglePostType(pt.slug)}
                    />
                    {pt.label}
                  </label>
                ))}
              </div>
            </div>
            <Separator />
            <SwitchRow
              label={__('Allow media-only comments (no text required when attachments are present)', 'snapsay')}
              checked={Boolean(settings.allow_media_only_comments)}
              onChange={(v) => set('allow_media_only_comments', v)}
            />
            <Separator />
            <div className="flex flex-col gap-2">
              <Label htmlFor="snapsay-consent">{__('Optional Attachment Consent Checkbox Text', 'snapsay')}</Label>
              <Input
                id="snapsay-consent"
                value={String(settings.consent_text ?? '')}
                onChange={(e) => set('consent_text', e.target.value)}
                placeholder={__('Leave blank to disable consent checkbox', 'snapsay')}
              />
            </div>
          </CardContent>
        </Card>
      )}

      {activeTab === 'capture' && (
        <Card>
          <CardHeader>
            <CardTitle>{__('Capture & Limits', 'snapsay')}</CardTitle>
            <CardDescription>
              {__('Server PHP caps:', 'snapsay')}{' '}
              <span className="font-mono">
                upload_max_filesize={config.phpUploadMax}, post_max_size={config.phpPostMax}
              </span>{' '}
              {__('(chunked uploads automatically bypass small server caps)', 'snapsay')}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            <div className="flex flex-col gap-4">
              <SwitchRow
                label={__('Enable Photo Uploads', 'snapsay')}
                checked={Boolean(settings.enable_images)}
                onChange={(v) => set('enable_images', v)}
              />
              <SwitchRow
                label={__('Enable Voice File Uploads', 'snapsay')}
                checked={Boolean(settings.enable_audio_upload)}
                onChange={(v) => set('enable_audio_upload', v)}
              />
              <SwitchRow
                label={__('Enable Live Voice Recording', 'snapsay')}
                checked={Boolean(settings.enable_audio_record)}
                onChange={(v) => set('enable_audio_record', v)}
              />
              <SwitchRow
                label={__('Enable Video File Uploads', 'snapsay')}
                checked={Boolean(settings.enable_video_upload)}
                onChange={(v) => set('enable_video_upload', v)}
              />
              <SwitchRow
                label={__('Enable Live Video Recording', 'snapsay')}
                checked={Boolean(settings.enable_video_record)}
                onChange={(v) => set('enable_video_record', v)}
              />
            </div>
            <Separator />
            <div className="grid gap-4 sm:grid-cols-3">
              <NumberField
                label={__('Max Photos / Comment', 'snapsay')}
                value={Number(settings.max_images_per_comment ?? 5)}
                onChange={(v) => set('max_images_per_comment', v)}
              />
              <NumberField
                label={__('Max Audio Duration (sec)', 'snapsay')}
                value={Math.round(Number(settings.max_audio_duration_ms ?? 180000) / 1000)}
                onChange={(v) => set('max_audio_duration_ms', v * 1000)}
              />
              <NumberField
                label={__('Max Video Duration (sec)', 'snapsay')}
                value={Math.round(Number(settings.max_video_duration_ms ?? 60000) / 1000)}
                onChange={(v) => set('max_video_duration_ms', v * 1000)}
              />
            </div>
          </CardContent>
        </Card>
      )}

      {activeTab === 'permissions' && (
        <Card>
          <CardHeader>
            <CardTitle>{__('Permissions & Trust', 'snapsay')}</CardTitle>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <SwitchRow
              label={__('Allow guests (logged-out visitors) to attach media — always held for moderation', 'snapsay')}
              checked={Boolean(settings.allow_guests)}
              onChange={(v) => set('allow_guests', v)}
            />
            {config.hasWooCommerce && (
              <>
                <Separator />
                <SwitchRow
                  label={__('WooCommerce: Only verified owners can attach media to product reviews', 'snapsay')}
                  checked={Boolean(settings.woo_verified_owners_only)}
                  onChange={(v) => set('woo_verified_owners_only', v)}
                />
              </>
            )}
            <Separator />
            <SwitchRow
              label={__('Always hold comments containing video for moderation', 'snapsay')}
              checked={Boolean(settings.moderate_video_comments)}
              onChange={(v) => set('moderate_video_comments', v)}
            />
            <Separator />
            <SwitchRow
              label={__('Always hold comments containing voice notes for moderation', 'snapsay')}
              checked={Boolean(settings.moderate_audio_comments)}
              onChange={(v) => set('moderate_audio_comments', v)}
            />
          </CardContent>
        </Card>
      )}

      {activeTab === 'storage' && (
        <Card>
          <CardHeader>
            <CardTitle>{__('Storage & Privacy', 'snapsay')}</CardTitle>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            <div className="flex flex-col gap-2">
              <Label htmlFor="snapsay-driver">{__('Active Storage Driver', 'snapsay')}</Label>
              <NativeSelect
                id="snapsay-driver"
                className="w-64"
                value={String(settings.storage_driver ?? 'local')}
                onChange={(e) => set('storage_driver', e.target.value)}
              >
                {config.storageDrivers.map((d) => (
                  <option key={d} value={d}>
                    {d === 'local' ? __('Local WordPress Storage', 'snapsay') : d}
                  </option>
                ))}
              </NativeSelect>
            </div>
            <div className="grid gap-4 sm:grid-cols-3">
              <NumberField
                label={__('Local Storage Soft Cap (MB, 0 = unlimited)', 'snapsay')}
                value={Number(settings.max_local_storage_mb ?? 0)}
                onChange={(v) => set('max_local_storage_mb', v)}
              />
              <NumberField
                label={__('Staged Orphan TTL (seconds)', 'snapsay')}
                value={Number(settings.staged_ttl_seconds ?? 7200)}
                onChange={(v) => set('staged_ttl_seconds', v)}
              />
              <NumberField
                label={__('Audit Log Retention (days)', 'snapsay')}
                value={Number(settings.event_retention_days ?? 180)}
                onChange={(v) => set('event_retention_days', v)}
              />
            </div>
            <Separator />
            <SwitchRow
              label={__('Delete all Snapsay tables, settings, and local media files on plugin uninstall', 'snapsay')}
              checked={Boolean(settings.delete_data_on_uninstall)}
              onChange={(v) => set('delete_data_on_uninstall', v)}
            />
          </CardContent>
        </Card>
      )}

      {activeAddon && <activeAddon.component settings={settings} onSave={savePatch} />}

      {!activeAddon && (
        <div>
          <Button disabled={saving} onClick={() => void savePatch(settings)}>
            {saving ? __('Saving…', 'snapsay') : __('Save Settings', 'snapsay')}
          </Button>
        </div>
      )}
    </div>
  );
}

function SwitchRow({
  label,
  checked,
  onChange,
}: {
  label: string;
  checked: boolean;
  onChange: (value: boolean) => void;
}): React.JSX.Element {
  return (
    <label className="flex items-center justify-between gap-6 text-[13px]">
      <span className="max-w-[560px] leading-5">{label}</span>
      <Switch checked={checked} onCheckedChange={onChange} />
    </label>
  );
}

function NumberField({
  label,
  value,
  onChange,
}: {
  label: string;
  value: number;
  onChange: (value: number) => void;
}): React.JSX.Element {
  return (
    <div className="flex flex-col gap-2">
      <Label className="text-[12px] font-normal text-[var(--muted-foreground)]">{label}</Label>
      <Input
        type="number"
        min={0}
        className="font-mono"
        value={value}
        onChange={(e) => onChange(Number.parseInt(e.target.value || '0', 10))}
      />
    </div>
  );
}
