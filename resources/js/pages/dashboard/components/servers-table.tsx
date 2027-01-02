import { Link } from '@inertiajs/react';
import { ChevronRightIcon } from 'lucide-react';
import { type ReactNode } from 'react';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { cn } from '@/lib/utils';
import { type DashboardInventory, type DashboardOverview, type DashboardServerRow, type DashboardSparklines } from '@/types/dashboard';
import SectionCard from '@/pages/dashboard/components/section-card';
import { plural, SmallSkeleton, ToneBadge, ToneDot } from '@/pages/dashboard/components/tone';
import { useScrollMeasure } from '@/pages/dashboard/components/use-scroll-measure';

const headClasses = 'text-muted-foreground h-[35px] px-0 text-xs';
const cellClasses = 'px-0 py-2 text-xs';

function Sparkline({ values }: { values?: (number | null)[] }) {
  const points = (values ?? []).flatMap((value, index, all) => {
    if (value === null) {
      return [];
    }
    const starts = (all[index - 1] ?? null) === null;
    const isolated = starts && (all[index + 1] ?? null) === null;
    return [{ x: (index / (all.length - 1)) * 64, y: 21 - (Math.min(value, 100) / 100) * 20, starts, isolated }];
  });
  const path = points
    .filter((point) => !point.isolated)
    .map((point) => `${point.starts ? 'M' : 'L'}${point.x.toFixed(1)} ${point.y.toFixed(1)}`)
    .join('');

  return (
    <svg viewBox="0 0 64 22" className="h-[22px] w-16 shrink-0" aria-hidden="true">
      <path d={path} fill="none" strokeWidth={1.5} strokeLinejoin="round" className="stroke-primary dark:stroke-brand" />
      {points
        .filter((point) => point.isolated)
        .map((point) => (
          <circle
            key={point.x}
            cx={Math.min(Math.max(point.x, 2), 62)}
            cy={Math.min(Math.max(point.y, 2), 20)}
            r={2}
            className="fill-primary dark:fill-brand"
          />
        ))}
    </svg>
  );
}

function Meter({ value, label }: { value?: number | null; label: string }) {
  if (value === undefined) {
    return (
      <div className="flex items-center gap-2">
        <SmallSkeleton className="h-1.5 w-16 shrink-0" />
        <SmallSkeleton className="h-3 w-7" />
      </div>
    );
  }
  if (value === null) {
    return <span className="text-muted-foreground">—</span>;
  }

  const color =
    value >= 90
      ? '[&>[data-slot=progress-indicator]]:bg-danger'
      : value >= 70
        ? '[&>[data-slot=progress-indicator]]:bg-warning'
        : 'dark:[&>[data-slot=progress-indicator]]:bg-brand';

  return (
    <div className="flex items-center gap-2">
      <Progress value={Math.min(value, 100)} aria-label={label} className={cn('bg-muted h-1.5 w-16 shrink-0', color)} />
      <span className="font-medium tabular-nums">{Math.round(value)}%</span>
    </div>
  );
}

function RowCell({ serverId, className, children }: { serverId: number; className?: string; children: ReactNode }) {
  return (
    <TableCell className={cn(cellClasses, 'relative', className)}>
      {children}
      <Link href={`/servers/${serverId}`} tabIndex={-1} aria-hidden="true" className="absolute inset-0" />
    </TableCell>
  );
}

function Updates({ server }: { server: DashboardServerRow }) {
  if (server.updates === undefined || server.security_updates === undefined) {
    return <SmallSkeleton className="h-3 w-16" />;
  }
  if (server.updates === 0) {
    return <span className="text-muted-foreground">{server.updates_checked === false ? 'Not checked' : 'Up to date'}</span>;
  }

  return (
    <span className="flex gap-1.5">
      <span className="font-medium tabular-nums">{server.updates}</span>
      <span className="text-muted-foreground">{server.security_updates > 0 ? `· ${server.security_updates} security` : 'pending'}</span>
    </span>
  );
}

function summary({ servers, server_counts: counts }: DashboardOverview): string {
  const parts = [
    counts.critical > 0 && `${counts.critical} critical`,
    counts.warning > 0 && `${counts.warning} with warnings`,
    counts.healthy > 0 && `${counts.healthy} healthy`,
  ].filter(Boolean);

  return [plural(servers.length, 'server'), parts.join(', ')].filter(Boolean).join(' · ');
}

function hasMoreRight(scroller: HTMLElement): boolean {
  return scroller.scrollWidth - scroller.clientWidth - scroller.scrollLeft > 1;
}

export default function ServersTable({
  inventory,
  overview,
  sparklines,
}: {
  inventory: DashboardInventory;
  overview?: DashboardOverview;
  sparklines?: DashboardSparklines;
}) {
  const { contentRef, value: hasMore } = useScrollMeasure(hasMoreRight);
  const servers: DashboardServerRow[] = overview?.servers ?? inventory.servers;

  return (
    <SectionCard
      title="Servers"
      description={
        overview ? (
          summary(overview)
        ) : (
          <div className="flex items-center gap-[3px]">
            {plural(servers.length, 'server')} · <SmallSkeleton className="h-3 w-48" />
          </div>
        )
      }
      right={
        <Link href="/servers" className="text-muted-foreground hover:text-foreground flex items-center gap-2 text-xs font-medium">
          All servers
          <ChevronRightIcon className="size-3" />
        </Link>
      }
    >
      {servers.length === 0 ? (
        <p className="text-muted-foreground p-6 text-center text-sm">No servers yet</p>
      ) : (
        <div className="relative contain-inline-size">
          <Table ref={contentRef} className="min-w-[1000px] table-fixed">
            <TableHeader className="bg-muted/50">
              <TableRow className="hover:bg-transparent">
                <TableHead className={cn(headClasses, 'w-[216px] pl-4')}>Server</TableHead>
                <TableHead className={cn(headClasses, 'w-[130px]')}>CPU</TableHead>
                <TableHead className={cn(headClasses, 'w-[130px]')}>Memory</TableHead>
                <TableHead className={cn(headClasses, 'w-[130px]')}>Disk</TableHead>
                <TableHead className={cn(headClasses, 'w-[50px]')}>Load</TableHead>
                <TableHead className={cn(headClasses, 'w-[40px]')}>Sites</TableHead>
                <TableHead className={cn(headClasses, 'w-[120px]')}>Updates</TableHead>
                <TableHead className={headClasses}>Status</TableHead>
                <TableHead className={cn(headClasses, 'w-[38px]')} aria-hidden="true" />
              </TableRow>
            </TableHeader>
            <TableBody>
              {servers.map((server) => (
                <TableRow key={server.id} className="h-14">
                  <TableCell className={cn(cellClasses, 'relative pr-3 pl-4')}>
                    <div className="flex items-center gap-3">
                      {server.tone ? <ToneDot tone={server.tone} className="size-2" /> : <SmallSkeleton className="size-2 shrink-0 rounded-full" />}
                      <div className="flex min-w-0 flex-col gap-0.5">
                        <Link
                          href={`/servers/${server.id}`}
                          className="focus-visible:after:ring-ring/50 truncate text-[13px] leading-4 font-medium outline-none after:absolute after:inset-0 focus-visible:after:ring-[3px] focus-visible:after:ring-inset"
                        >
                          {server.name}
                        </Link>
                        <span className="text-muted-foreground truncate text-[11px] leading-4">
                          {server.ip} · {server.os}
                        </span>
                      </div>
                    </div>
                  </TableCell>
                  <RowCell serverId={server.id}>
                    <div className="flex items-center gap-2">
                      <Sparkline values={sparklines?.servers[server.id]} />
                      {server.cpu === undefined ? (
                        <SmallSkeleton className="h-3 w-7" />
                      ) : server.cpu === null ? (
                        <span className="text-muted-foreground">—</span>
                      ) : (
                        <span className="font-medium tabular-nums">{Math.round(server.cpu)}%</span>
                      )}
                    </div>
                  </RowCell>
                  <RowCell serverId={server.id}>
                    <Meter value={server.memory} label={`Memory used on ${server.name}`} />
                  </RowCell>
                  <RowCell serverId={server.id}>
                    <Meter value={server.disk} label={`Disk used on ${server.name}`} />
                  </RowCell>
                  <RowCell serverId={server.id} className={cn('tabular-nums', server.load === null && 'text-muted-foreground')}>
                    {server.load === undefined ? <SmallSkeleton className="h-3 w-7" /> : server.load === null ? '—' : server.load.toFixed(2)}
                  </RowCell>
                  <RowCell serverId={server.id} className="tabular-nums">
                    {server.sites_count}
                  </RowCell>
                  <RowCell serverId={server.id}>
                    <Updates server={server} />
                  </RowCell>
                  <RowCell serverId={server.id} className="py-0">
                    <div className="flex flex-wrap gap-2">
                      {server.badges.map((badge, index) => (
                        <ToneBadge key={index} tone={badge.tone}>
                          {badge.label}
                        </ToneBadge>
                      ))}
                      {!overview && <Skeleton className="h-[22px] w-20" />}
                    </div>
                  </RowCell>
                  <RowCell serverId={server.id} className="pr-4">
                    <ChevronRightIcon className="text-muted-foreground ml-auto size-3.5" />
                  </RowCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
          {hasMore && (
            <div className="from-foreground/15 pointer-events-none absolute inset-y-0 right-0 w-4 bg-linear-to-l to-transparent dark:from-black/60" />
          )}
        </div>
      )}
    </SectionCard>
  );
}
