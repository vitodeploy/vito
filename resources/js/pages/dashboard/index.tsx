import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCwIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import DateTime from '@/components/date-time';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import Layout from '@/layouts/app/layout';
import { type SharedData } from '@/types';
import {
  type DashboardInventory,
  type DashboardOverview,
  type DashboardRange,
  type DashboardResources,
  type DashboardSparklines,
} from '@/types/dashboard';
import FleetResources from '@/pages/dashboard/components/fleet-resources';
import KpiTiles from '@/pages/dashboard/components/kpi-tiles';
import NeedsAttention from '@/pages/dashboard/components/needs-attention';
import SectionCard from '@/pages/dashboard/components/section-card';
import ServersTable from '@/pages/dashboard/components/servers-table';
import SitesByServer from '@/pages/dashboard/components/sites-by-server';
import { SmallSkeleton } from '@/pages/dashboard/components/tone';

interface DashboardProps extends SharedData {
  project_id: number;
  range: DashboardRange;
  inventory: DashboardInventory;
  overview?: DashboardOverview;
  resources?: DashboardResources;
  sparklines?: DashboardSparklines;
}

export default function Dashboard() {
  const { auth, project_id, range, inventory, ...computed } = usePage<DashboardProps>().props;
  const [pendingRange, setPendingRange] = useState<DashboardRange | null>(null);
  const [hiddenFor, setHiddenFor] = useState<number>();
  const projectId = auth.currentProject?.id;
  const mismatch = project_id !== projectId;
  const switched = mismatch || (hiddenFor !== undefined && hiddenFor === projectId);
  const overview = switched ? undefined : computed.overview;
  const resources = switched ? undefined : computed.resources;
  const sparklines = switched ? undefined : computed.sparklines;
  const hasServers = (overview ?? inventory).servers.length > 0;
  const updatedAt = overview && resources && (overview.generated_at < resources.generated_at ? overview.generated_at : resources.generated_at);

  useEffect(() => {
    if (hiddenFor !== undefined && hiddenFor !== projectId) {
      setHiddenFor(undefined);
      return;
    }
    if (!mismatch || hiddenFor === projectId) {
      return;
    }
    setHiddenFor(projectId);
    router.reload({ onSuccess: () => setHiddenFor(undefined) });
  }, [mismatch, hiddenFor, projectId]);

  const changeRange = (value: DashboardRange) => {
    router.reload({
      data: { range: value },
      only: ['range', 'resources'],
      onStart: () => setPendingRange(value),
      onFinish: () => setPendingRange(null),
    });
  };

  return (
    <Layout>
      <Head title="Dashboard" />

      <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-6" aria-busy={!overview || !resources}>
        <div className="flex flex-wrap items-center justify-between gap-4">
          <div className="flex flex-col gap-1">
            <h1 className="text-2xl font-semibold tracking-tight">Dashboard</h1>
            <p className="text-muted-foreground text-[13px]">Health of every server and site in the {auth.currentProject?.name} project</p>
          </div>
          <div className="flex items-center gap-3">
            <div className="flex min-w-44 items-center justify-end">
              {updatedAt ? (
                <span className="text-muted-foreground flex items-center gap-1.5 text-xs">
                  <RefreshCwIcon className="size-3" aria-hidden="true" />
                  <span>
                    Updated <DateTime date={updatedAt} relative />
                  </span>
                </span>
              ) : (
                <SmallSkeleton className="h-3 w-full" />
              )}
            </div>
            <Select value={pendingRange ?? range} onValueChange={changeRange} disabled={!overview || !resources || pendingRange !== null}>
              <SelectTrigger aria-label="Time range" className="h-[30px] w-auto gap-3 py-0 text-[13px] font-medium [&_svg]:size-3.5">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="24h">Last 24 hours</SelectItem>
                <SelectItem value="7d">Last 7 days</SelectItem>
              </SelectContent>
            </Select>
          </div>
        </div>

        <KpiTiles inventory={inventory} overview={overview} />

        {hasServers ? (
          <>
            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_400px]">
              <NeedsAttention overview={overview} />
              <FleetResources overview={overview} resources={resources} loading={pendingRange !== null} />
            </div>

            <ServersTable inventory={inventory} overview={overview} sparklines={sparklines} />

            <SitesByServer inventory={inventory} overview={overview} />
          </>
        ) : (
          <SectionCard title="Servers" description="This project has no servers yet">
            <div className="flex justify-center p-6">
              <Button variant="outline" asChild>
                <Link href="/servers">Go to servers</Link>
              </Button>
            </div>
          </SectionCard>
        )}
      </div>
    </Layout>
  );
}
