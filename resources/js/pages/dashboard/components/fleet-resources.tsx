import moment from 'moment';
import { Area, AreaChart, ReferenceLine, YAxis } from 'recharts';
import { type ChartConfig, ChartContainer, ChartTooltip, ChartTooltipContent } from '@/components/ui/chart';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { type DashboardOverview, type DashboardResources, type FleetMetric } from '@/types/dashboard';
import SectionCard from '@/pages/dashboard/components/section-card';
import { plural, SmallSkeleton } from '@/pages/dashboard/components/tone';

const metrics: { key: FleetMetric; label: string }[] = [
  { key: 'cpu', label: 'CPU' },
  { key: 'memory', label: 'Memory' },
  { key: 'disk', label: 'Disk' },
];

const color = { light: 'var(--primary)', dark: 'var(--brand)' };

const chartConfig = {
  cpu: { label: 'CPU', theme: color },
  memory: { label: 'Memory', theme: color },
  disk: { label: 'Disk', theme: color },
} satisfies ChartConfig;

function axisLabels({ range, points, generated_at }: DashboardResources): string[] {
  if (range === '24h') {
    return ['24h ago', '18h', '12h', '6h', 'Now'];
  }

  const start = moment(points[0].at);
  const step = moment(generated_at).diff(start) / 4;

  const labels = [0, 1, 2, 3].map((index) =>
    moment(start)
      .add(step * index, 'ms')
      .format('ddd HH:mm'),
  );

  return [...labels, 'Now'];
}

interface FleetDotProps {
  key: string;
  index: number;
  cx: number;
  cy: number;
  width: number;
  height: number;
  points: { y: number | null }[];
  stroke: string;
}

function isolatedDot({ key, index, cx, cy, width, height, points, stroke }: FleetDotProps) {
  const filled = (position: number) => typeof points[position]?.y === 'number';

  if (!filled(index) || filled(index - 1) || filled(index + 1)) {
    return <g key={key} />;
  }
  return <circle key={key} cx={Math.min(Math.max(cx, 2), width - 2)} cy={Math.min(Math.max(cy, 2), height - 1)} r={2} fill={stroke} />;
}

function FleetChart({ metric, resources }: { metric: FleetMetric; resources: DashboardResources }) {
  return (
    <ChartContainer config={chartConfig} className="aspect-auto h-[72px] w-full">
      <AreaChart accessibilityLayer data={resources.points} margin={{ left: 0, right: 0, top: 1, bottom: 1 }}>
        <YAxis hide domain={[0, 100]} />
        <ReferenceLine y={50} stroke="var(--border)" strokeDasharray="3 3" />
        <ReferenceLine y={0} stroke="var(--border)" />
        <ChartTooltip
          content={
            <ChartTooltipContent
              labelFormatter={(_, payload) => moment(payload[0].payload.at).format('MMM D, HH:mm')}
              formatter={(value) => (
                <span className="flex flex-1 items-center justify-between gap-2">
                  <span className="text-muted-foreground">{chartConfig[metric].label}</span>
                  <span className="font-mono font-medium tabular-nums">{Math.round(Number(value))}%</span>
                </span>
              )}
            />
          }
        />
        <Area
          dataKey={metric}
          type="linear"
          stroke={`var(--color-${metric})`}
          strokeWidth={2}
          fill={`var(--color-${metric})`}
          fillOpacity={0.12}
          dot={isolatedDot}
          isAnimationActive={false}
        />
      </AreaChart>
    </ChartContainer>
  );
}

export default function FleetResources({
  overview,
  resources,
  loading,
}: {
  overview?: DashboardOverview;
  resources?: DashboardResources;
  loading: boolean;
}) {
  return (
    <SectionCard
      title="Fleet resources"
      description={
        resources ? (
          `Average across ${plural(resources.servers, 'server')}, last ${resources.range === '24h' ? '24 hours' : '7 days'}`
        ) : (
          <SmallSkeleton className="my-0.5 h-3 w-52" />
        )
      }
      className="lg:min-h-[528px]"
    >
      <div className={cn('divide-y transition-opacity', loading && 'opacity-50')} aria-busy={loading}>
        {metrics.map(({ key, label }, index) => {
          const current = overview?.current[key];
          const peak = resources?.peak[key];

          return (
            <div key={key} className="flex flex-col gap-2 px-4 py-3">
              <div className="flex items-end justify-between gap-4">
                <div className="flex shrink-0 flex-col">
                  <span className="text-muted-foreground text-xs leading-4 font-medium">{label}</span>
                  {current === undefined ? (
                    <div className="flex h-7 items-center">
                      <Skeleton className="h-5 w-12" />
                    </div>
                  ) : (
                    <span className="text-[22px] leading-7 font-semibold tabular-nums">{current === null ? '—' : `${Math.round(current)}%`}</span>
                  )}
                </div>
                {!resources && (
                  <div className="flex h-6 items-center">
                    <SmallSkeleton className="h-3 w-28" />
                  </div>
                )}
                {peak && (
                  <span className="text-muted-foreground min-w-0 truncate text-xs leading-6">
                    Peak {Math.round(peak.value)}% on {peak.server}
                  </span>
                )}
              </div>
              <div className="flex flex-col gap-1">
                {resources ? <FleetChart metric={key} resources={resources} /> : <Skeleton className="h-[72px] w-full" />}
                {index === metrics.length - 1 && !resources && (
                  <div className="flex h-4 items-center">
                    <SmallSkeleton className="h-3 w-full" />
                  </div>
                )}
                {index === metrics.length - 1 && resources && (
                  <div className="text-muted-foreground flex justify-between text-[11px] leading-4">
                    {axisLabels(resources).map((axisLabel, position) => (
                      <span key={position}>{axisLabel}</span>
                    ))}
                  </div>
                )}
              </div>
            </div>
          );
        })}
      </div>
    </SectionCard>
  );
}
