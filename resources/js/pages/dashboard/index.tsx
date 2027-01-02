import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCwIcon } from 'lucide-react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import DateTime from '@/components/date-time';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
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

const deferredProps = ['overview', 'resources', 'sparklines'] as const;

export default function Dashboard() {
  const { auth, project_id, range, ...data } = usePage<DashboardProps>().props;
  const [pendingRange, setPendingRange] = useState<DashboardRange | null>(null);
  const [failedRange, setFailedRange] = useState<DashboardRange>();
  const [correction, setCorrection] = useState<'pending' | 'failed'>();
  const [unloaded, setUnloaded] = useState<string[]>([]);
  const mismatch = project_id !== auth.currentProject?.id;
  const current = <T extends { project_id: number }>(payload?: T) => (!mismatch && payload?.project_id === project_id ? payload : undefined);
  const inventory = mismatch ? undefined : data.inventory;
  const overview = current(data.overview);
  const resources = current(data.resources);
  const sparklines = current(data.sparklines);
  const loaded = { overview, resources, sparklines };
  const missing = deferredProps.filter((prop) => !loaded[prop]);
  const incomplete = failedRange !== undefined || missing.some((prop) => unloaded.includes(prop));
  const failed = mismatch ? correction === 'failed' : correction !== 'pending' && incomplete;
  const missingRef = useRef<string[]>(missing);
  const hasServers = !inventory || (overview ?? inventory).servers.length > 0;
  const updatedAt = overview && resources && (overview.generated_at < resources.generated_at ? overview.generated_at : resources.generated_at);

  const correct = useCallback(() => {
    let succeeded = false;
    setCorrection('pending');
    router.reload({
      onSuccess: () => {
        succeeded = true;
      },
      onFinish: () => setCorrection(succeeded ? undefined : 'failed'),
    });
  }, []);

  useEffect(() => {
    if (mismatch && !correction) {
      correct();
    }
    if (!mismatch && correction === 'failed') {
      setCorrection(undefined);
    }
  }, [mismatch, correction, correct]);

  useLayoutEffect(() => {
    missingRef.current = missing;
  });

  useEffect(() => {
    const forget = (requested: string[]) => setUnloaded((props) => props.filter((prop) => !requested.includes(prop)));
    const removeListeners = [
      router.on('beforeUpdate', ({ detail: { page } }) => {
        const requested = Object.values(page.deferredProps ?? {}).flat();
        forget(requested);
        if (requested.length > 0) {
          setFailedRange(undefined);
        }
      }),
      router.on('start', ({ detail: { visit } }) => forget(visit.only)),
      router.on('finish', ({ detail: { visit } }) => {
        if (visit.completed) {
          setUnloaded((props) => [...props, ...visit.only.filter((prop) => missingRef.current.includes(prop))]);
        }
      }),
    ];

    return () => removeListeners.forEach((remove) => remove());
  }, []);

  const changeRange = (value: DashboardRange) => {
    const fail = () => setFailedRange(value);

    router.reload({
      data: { range: value },
      only: ['range', 'resources'],
      onStart: () => {
        setPendingRange(value);
        setFailedRange(undefined);
      },
      onHttpException: fail,
      onNetworkError: fail,
      onFinish: () => setPendingRange(null),
    });
  };

  const retry = () => {
    if (mismatch) {
      correct();
    } else if (failedRange) {
      changeRange(failedRange);
    } else {
      router.reload({ only: missing });
    }
  };

  return (
    <Layout>
      <Head title="Dashboard" />

      <div className="mx-auto flex w-full max-w-7xl flex-col gap-6 p-6" aria-busy={!failed && (!overview || !resources)}>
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

        {failed && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-md border px-4 py-2 text-sm">
            Couldn't load the latest data.
            <Button variant="outline" size="sm" onClick={retry}>
              Retry
            </Button>
          </div>
        )}

        <KpiTiles inventory={inventory} overview={overview} />

        {hasServers ? (
          <>
            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_400px]">
              <NeedsAttention overview={overview} />
              <FleetResources overview={overview} resources={resources} loading={pendingRange !== null} />
            </div>

            {inventory ? (
              <>
                <ServersTable inventory={inventory} overview={overview} sparklines={sparklines} />

                <SitesByServer inventory={inventory} overview={overview} />
              </>
            ) : (
              ['Servers', 'Sites'].map((title) => (
                <SectionCard key={title} title={title} description={<SmallSkeleton className="my-0.5 h-3 w-48" />}>
                  <Skeleton className="m-4 h-40" />
                </SectionCard>
              ))
            )}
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
