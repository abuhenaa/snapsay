import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { RotateCw } from 'lucide-react';
import { getAdminHealth, runAdminTool, type HealthCheckItem } from '../api';
import { Badge, Button, Card, CardContent, CardDescription, CardHeader, CardTitle, Separator, Skeleton } from '../components/ui';

type ToolAction = 'sweep-orphans' | 'reconcile-zones' | 'rebuild-comment-meta';

const TOOLS: Array<{ action: ToolAction; label: string; hint: string }> = [
  {
    action: 'sweep-orphans',
    label: __('Sweep Expired Orphans Now', 'snapsay'),
    hint: __('Removes expired upload sessions and unclaimed staged files', 'snapsay'),
  },
  {
    action: 'reconcile-zones',
    label: __('Reconcile Storage Zones Now', 'snapsay'),
    hint: __('Moves files to the zone their comment status requires', 'snapsay'),
  },
  {
    action: 'rebuild-comment-meta',
    label: __('Rebuild Comment Media Meta Index', 'snapsay'),
    hint: __('Recomputes the review filter index for every comment', 'snapsay'),
  },
];

const STATUS_BADGE = { good: 'good', recommended: 'review', critical: 'critical' } as const;
const STATUS_LABEL = {
  good: __('Good', 'snapsay'),
  recommended: __('Recommended', 'snapsay'),
  critical: __('Critical', 'snapsay'),
} as const;

export function HealthToolsPage(): React.JSX.Element {
  const [checks, setChecks] = useState<HealthCheckItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [toolOutput, setToolOutput] = useState('');
  const [runningTool, setRunningTool] = useState<string | null>(null);

  const loadHealth = async () => {
    setLoading(true);
    try {
      const res = await getAdminHealth();
      setChecks(res.checks);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void loadHealth();
  }, []);

  const triggerTool = async (action: ToolAction) => {
    setRunningTool(action);
    setToolOutput('');
    try {
      const res = await runAdminTool(action);
      setToolOutput(JSON.stringify(res));
    } catch {
      setToolOutput(__('Tool execution failed.', 'snapsay'));
    } finally {
      setRunningTool(null);
    }
  };

  return (
    <div className="grid gap-6 lg:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
      <Card>
        <CardHeader className="flex-row items-start justify-between">
          <div className="flex flex-col gap-1">
            <CardTitle>{__('Automated Diagnostics', 'snapsay')}</CardTitle>
            <CardDescription>{__('Server checks that keep private media private', 'snapsay')}</CardDescription>
          </div>
          <Button variant="outline" size="sm" onClick={() => void loadHealth()} disabled={loading}>
            <RotateCw />
            {__('Re-run Checks', 'snapsay')}
          </Button>
        </CardHeader>
        <CardContent className="pt-4">
          {loading ? (
            <div className="flex flex-col gap-3" aria-label={__('Running checks…', 'snapsay')}>
              <Skeleton className="h-14" />
              <Skeleton className="h-14" />
              <Skeleton className="h-14" />
            </div>
          ) : (
            <ul className="flex flex-col">
              {checks.map((check, i) => (
                <li key={check.id}>
                  {i > 0 && <Separator />}
                  <div className="flex flex-col gap-2 py-4">
                    <div className="flex items-center justify-between gap-3">
                      <h3 className="text-[14px] font-medium">{check.label}</h3>
                      <Badge variant={STATUS_BADGE[check.status]}>{STATUS_LABEL[check.status] ?? check.status}</Badge>
                    </div>
                    <p className="text-[13px] leading-5 text-[var(--muted-foreground)]">{check.description}</p>
                    {check.remediation && (
                      <pre className="font-mono overflow-x-auto rounded-[8px] bg-[var(--primary)] p-3 text-[12px] leading-5 text-[var(--primary-foreground)]">
                        <code>{check.remediation}</code>
                      </pre>
                    )}
                  </div>
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>

      <Card className="self-start">
        <CardHeader>
          <CardTitle>{__('Maintenance Tools', 'snapsay')}</CardTitle>
          <CardDescription>{__('Run scheduled jobs on demand', 'snapsay')}</CardDescription>
        </CardHeader>
        <CardContent className="flex flex-col gap-1 pt-4">
          {TOOLS.map((tool, i) => (
            <div key={tool.action}>
              {i > 0 && <Separator />}
              <div className="flex items-center justify-between gap-4 py-3">
                <div className="min-w-0">
                  <p className="text-[13px] font-medium">{tool.label}</p>
                  <p className="text-[12px] leading-4 text-[var(--muted-foreground)]">{tool.hint}</p>
                </div>
                <Button
                  variant="outline"
                  size="sm"
                  disabled={runningTool !== null}
                  onClick={() => void triggerTool(tool.action)}
                >
                  {runningTool === tool.action ? __('Running…', 'snapsay') : __('Run', 'snapsay')}
                </Button>
              </div>
            </div>
          ))}
          {toolOutput && (
            <pre className="font-mono mt-3 overflow-x-auto rounded-[8px] bg-[var(--muted)] p-3 text-[12px] leading-5">
              {toolOutput}
            </pre>
          )}
        </CardContent>
      </Card>
    </div>
  );
}
