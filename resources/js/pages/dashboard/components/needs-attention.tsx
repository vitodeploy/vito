import { Link } from '@inertiajs/react';
import { ChevronDownIcon, ChevronRightIcon, ChevronUpIcon, CircleAlertIcon, TriangleAlertIcon } from 'lucide-react';
import moment from 'moment';
import { useRef } from 'react';
import DateTime from '@/components/date-time';
import { Badge } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import { type DashboardAttentionItem, type DashboardOverview } from '@/types/dashboard';
import SectionCard from '@/pages/dashboard/components/section-card';
import { iconClasses, plural, SmallSkeleton, ToneBadge } from '@/pages/dashboard/components/tone';
import { useScrollMeasure } from '@/pages/dashboard/components/use-scroll-measure';

const ageUnits = [
  { word: 'day', seconds: 86400 },
  { word: 'hour', seconds: 3600 },
  { word: 'minute', seconds: 60 },
  { word: 'second', seconds: 1 },
];

function minimumAge(at: string): string {
  const seconds = Math.max(0, moment().diff(at, 'seconds'));
  const unit = ageUnits.find((candidate) => seconds >= candidate.seconds) ?? ageUnits[ageUnits.length - 1];

  return `over ${plural(Math.floor(seconds / unit.seconds), unit.word)}`;
}

function Age({ item }: { item: DashboardAttentionItem }) {
  if (item.at === null) {
    return null;
  }
  if (item.at_is_minimum) {
    return <time dateTime={item.at}>{minimumAge(item.at)}</time>;
  }
  return <DateTime date={item.at} relative />;
}

function ServerBadge({ name }: { name: string }) {
  return (
    <Badge variant="outline" className="bg-muted max-w-full min-w-0 shrink justify-start text-[11px] leading-4" title={name}>
      <span className="truncate">{name}</span>
    </Badge>
  );
}

function AttentionRow({ item }: { item: DashboardAttentionItem }) {
  const Icon = item.tone === 'danger' ? CircleAlertIcon : TriangleAlertIcon;

  return (
    <Link
      href={item.href}
      className="hover:bg-muted/50 focus-visible:ring-ring/50 flex h-20 items-center gap-3 px-4 outline-none focus-visible:ring-[3px] focus-visible:ring-inset sm:h-[52px]"
    >
      <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-sm', iconClasses[item.tone])}>
        <Icon className="size-[15px]" aria-label={item.tone === 'danger' ? 'Critical' : 'Warning'} />
      </span>
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <span className="truncate text-[13px] leading-4 font-medium">{item.title}</span>
        <span className="text-muted-foreground truncate text-xs" title={item.detail}>
          {item.detail}
        </span>
        <span className="text-muted-foreground mt-1 flex items-center gap-2 text-xs whitespace-nowrap sm:hidden">
          <ServerBadge name={item.server} />
          <span className="shrink-0">
            <Age item={item} />
          </span>
        </span>
      </span>
      <span className="hidden w-[130px] shrink-0 sm:flex">
        <ServerBadge name={item.server} />
      </span>
      <span className="text-muted-foreground hidden w-24 shrink-0 text-right text-xs whitespace-nowrap sm:block">
        <Age item={item} />
      </span>
      <ChevronRightIcon className="text-muted-foreground size-3.5 shrink-0" />
    </Link>
  );
}

function LoadingRow({ className }: { className?: string }) {
  return (
    <div className={cn('flex h-20 items-center gap-3 px-4 sm:h-[52px]', className)}>
      <Skeleton className="size-7 shrink-0 rounded-sm" />
      <div className="flex min-w-0 flex-1 flex-col gap-1.5">
        <SmallSkeleton className="h-3 w-32 max-w-full" />
        <SmallSkeleton className="h-3 w-56 max-w-full" />
        <div className="mt-0.5 flex items-center gap-2 sm:hidden">
          <Skeleton className="h-[22px] w-20" />
          <SmallSkeleton className="h-3 w-14" />
        </div>
      </div>
      <div className="hidden w-[130px] shrink-0 sm:block">
        <Skeleton className="h-[22px] w-20" />
      </div>
      <div className="hidden w-24 shrink-0 justify-end sm:flex">
        <SmallSkeleton className="h-3 w-14" />
      </div>
      <div className="size-3.5 shrink-0" />
    </div>
  );
}

const ROW_TOLERANCE = 0.2;
const CARD_HEIGHT = 'h-[512px] sm:h-[528px]';
const PHONE_LOADING_ROWS = 5;

function countPassedRows(scroller: HTMLElement, rowHeight: number): number {
  return Math.floor((scroller.scrollTop + scroller.clientHeight) / rowHeight + ROW_TOLERANCE);
}

function countHiddenRows(scroller: HTMLElement, content: HTMLElement): number | null {
  const rowHeight = content.firstElementChild?.getBoundingClientRect().height;
  if (!rowHeight || content.offsetHeight <= (scroller.parentElement?.clientHeight ?? 0) + rowHeight * ROW_TOLERANCE) {
    return null;
  }

  return Math.max(content.childElementCount - countPassedRows(scroller, rowHeight), 0);
}

export default function NeedsAttention({ overview }: { overview?: DashboardOverview }) {
  const scrollerRef = useRef<HTMLDivElement>(null);
  const { contentRef, value: hiddenRows } = useScrollMeasure(countHiddenRows);

  const scrollList = () => {
    const scroller = scrollerRef.current;
    const content = scroller?.firstElementChild;
    const rowHeight = content?.firstElementChild?.getBoundingClientRect().height;
    if (!scroller || !content || !rowHeight) {
      return;
    }

    const passedRows = countPassedRows(scroller, rowHeight);

    scroller.scrollTop = passedRows >= content.childElementCount ? 0 : passedRows * rowHeight;
  };

  if (!overview) {
    return (
      <SectionCard title="Needs attention" className={CARD_HEIGHT} description={<SmallSkeleton className="my-0.5 h-3 w-48" />}>
        <div className="divide-y">
          {[0, 1, 2, 3, 4, 5, 6, 7, 8].map((row) => (
            <LoadingRow key={row} className={row >= PHONE_LOADING_ROWS ? 'hidden sm:flex' : undefined} />
          ))}
        </div>
      </SectionCard>
    );
  }

  const { critical, warning, servers } = overview.attention_counts;
  const parts = [critical > 0 && `${critical} critical`, warning > 0 && plural(warning, 'warning')].filter(Boolean);

  return (
    <SectionCard
      title="Needs attention"
      className={CARD_HEIGHT}
      description={parts.length > 0 ? `${parts.join(' and ')} across ${plural(servers, 'server')}` : 'No open problems'}
      right={
        <div className="hidden gap-2 sm:flex">
          {critical > 0 && <ToneBadge tone="danger">{critical} critical</ToneBadge>}
          {warning > 0 && <ToneBadge tone="warning">{plural(warning, 'warning')}</ToneBadge>}
        </div>
      }
    >
      {overview.attention.length === 0 ? (
        <p className="text-muted-foreground flex flex-1 items-center justify-center p-6 text-sm">Nothing needs attention</p>
      ) : (
        <div className="flex min-h-0 flex-1 flex-col">
          <div ref={scrollerRef} className="min-h-0 flex-1 overflow-y-auto">
            <div ref={contentRef} className="divide-y">
              {overview.attention.map((item) => (
                <AttentionRow key={item.key} item={item} />
              ))}
            </div>
          </div>
          {hiddenRows !== null && (
            <div className="bg-card relative -mt-px shrink-0 border-t">
              <button
                type="button"
                onClick={scrollList}
                aria-label={hiddenRows > 0 ? `Show ${plural(hiddenRows, 'more problem')}` : 'Back to the first problem'}
                className="text-muted-foreground hover:bg-muted/50 hover:text-foreground focus-visible:ring-ring/50 flex h-[52px] w-full items-center justify-center gap-1.5 text-xs font-medium outline-none focus-visible:ring-[3px] focus-visible:ring-inset"
              >
                {hiddenRows > 0 ? `${hiddenRows} more` : 'Back to top'}
                {hiddenRows > 0 ? <ChevronDownIcon className="size-3.5" /> : <ChevronUpIcon className="size-3.5" />}
              </button>
            </div>
          )}
        </div>
      )}
    </SectionCard>
  );
}
