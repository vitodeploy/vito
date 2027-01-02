import { type DashboardInventory, type DashboardOverview, type DashboardSiteGroupRow, type Tone } from '@/types/dashboard';
import { cn } from '@/lib/utils';
import SectionCard from '@/pages/dashboard/components/section-card';
import { noteClasses, plural, SmallSkeleton, ToneDot } from '@/pages/dashboard/components/tone';

const toneLabels: Record<Tone, string> = { success: 'Healthy', warning: 'Warning', danger: 'Error', info: 'Deploying' };

export default function SitesByServer({ inventory, overview }: { inventory: DashboardInventory; overview?: DashboardOverview }) {
  const groups: DashboardSiteGroupRow[] = overview?.sites ?? inventory.sites;
  const counts = overview?.site_counts;
  const total = counts?.total ?? inventory.site_count;
  const digits = String(total).length;
  const legend: { tone: Tone; count?: number }[] = [
    { tone: 'success', count: counts?.healthy },
    { tone: 'warning', count: counts?.warning },
    { tone: 'danger', count: counts?.error },
    { tone: 'info', count: counts?.deploying },
  ];

  return (
    <SectionCard
      title="Sites"
      description={`${plural(total, 'site')} grouped by server`}
      right={
        <ul className="text-muted-foreground flex flex-wrap gap-x-4 gap-y-1 text-xs">
          {legend.map(({ tone, count }) => (
            <li key={tone} className="flex items-center gap-1.5">
              <ToneDot tone={tone} className="size-[7px]" />
              <div className="flex items-center gap-[3px]">
                {toneLabels[tone]} ·
                <div className="tabular-nums" style={{ minWidth: `${digits}ch` }}>
                  {count ?? <SmallSkeleton className="h-3" style={{ width: `${Math.min(digits, 2)}ch` }} />}
                </div>
              </div>
            </li>
          ))}
        </ul>
      }
    >
      {groups.length === 0 ? (
        <p className="text-muted-foreground p-6 text-center text-sm">No sites yet</p>
      ) : (
        <div className="grid grid-cols-[repeat(auto-fit,minmax(220px,1fr))]">
          {groups.map((group) => (
            <div key={group.server_id} className="-mr-px -mb-px flex min-w-0 flex-col border-r border-b p-4">
              <div className="flex h-6 items-center justify-between gap-2">
                <h3 className="truncate text-xs font-semibold">{group.server}</h3>
                {group.healthy === undefined ? (
                  <SmallSkeleton className="h-3 w-20 shrink-0" />
                ) : (
                  <span className="text-muted-foreground shrink-0 text-[11px]">
                    {group.healthy} of {group.sites.length} healthy
                  </span>
                )}
              </div>
              <ul className="max-h-[235px] overflow-y-auto">
                {group.sites.map((site) => (
                  <li key={site.id} className="flex gap-2 py-[5px]">
                    {site.tone ? (
                      <ToneDot tone={site.tone} className="mt-1.5 size-[7px]" />
                    ) : (
                      <SmallSkeleton className="mt-1.5 size-[7px] shrink-0 rounded-full" />
                    )}
                    <div className="flex min-w-0 flex-col">
                      <span className="truncate text-xs leading-[19px] font-medium" title={site.domain}>
                        {site.domain}
                        {site.tone && <span className="sr-only"> ({toneLabels[site.tone]})</span>}
                      </span>
                      {site.tone && site.note && <span className={cn('truncate text-[11px] leading-4', noteClasses[site.tone])}>{site.note}</span>}
                      {!site.tone && site.noted && (
                        <div className="flex h-4 items-center">
                          <SmallSkeleton className="h-3 w-28" />
                        </div>
                      )}
                    </div>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      )}
    </SectionCard>
  );
}
