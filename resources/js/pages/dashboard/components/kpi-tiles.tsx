import { Card } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { type DashboardInventory, type DashboardOverview, type Tone } from '@/types/dashboard';
import { plural, SmallSkeleton, ToneDot } from '@/pages/dashboard/components/tone';

type Tile = { label: string; value?: number; note?: string; tone?: Tone | 'muted' };

type TileBuilder = (inventory?: DashboardInventory, overview?: DashboardOverview) => Tile;

const serversTile: TileBuilder = (inventory, overview) => {
  const tile = { label: 'Servers', value: (overview ?? inventory)?.servers.length };

  if (tile.value === 0) {
    return { ...tile, note: 'No servers yet', tone: 'muted' };
  }
  if (!overview) {
    return tile;
  }

  const counts = overview.server_counts;
  const parts = [counts.critical > 0 && `${counts.critical} critical`, counts.warning > 0 && `${counts.warning} warning`].filter(Boolean);

  if (parts.length === 0) {
    return { ...tile, note: 'No problems found', tone: 'success' };
  }
  return { ...tile, note: parts.join(' · '), tone: counts.critical > 0 ? 'danger' : 'warning' };
};

const sitesTile: TileBuilder = (inventory, overview) => {
  const tile = { label: 'Sites', value: overview?.site_counts.total ?? inventory?.site_count };

  if (tile.value === 0) {
    return { ...tile, note: 'No sites yet', tone: 'muted' };
  }
  if (!overview) {
    return tile;
  }

  const counts = overview.site_counts;

  if (counts.failed_deployments === 0) {
    return { ...tile, note: 'No failed deployments', tone: 'success' };
  }
  return { ...tile, note: plural(counts.failed_deployments, 'failed deployment'), tone: 'danger' };
};

const updatesTile: TileBuilder = (_, overview) => {
  if (!overview) {
    return { label: 'Pending updates' };
  }

  const updates = overview.updates;
  const tile = { label: 'Pending updates', value: updates.pending };
  const unchecked = updates.unchecked > 0 && `${updates.unchecked} unchecked`;

  if (updates.pending === 0) {
    return unchecked ? { ...tile, note: unchecked, tone: 'muted' } : { ...tile, note: 'Up to date', tone: 'success' };
  }

  const note = [updates.security === 0 ? 'No security updates' : `${updates.security} security`, unchecked].filter(Boolean).join(' · ');

  return { ...tile, note, tone: updates.security === 0 ? 'info' : 'warning' };
};

const rebootTile: TileBuilder = (_, overview) => {
  if (!overview) {
    return { label: 'Reboot required' };
  }

  const updates = overview.updates;
  const tile = { label: 'Reboot required', value: updates.reboot_required };

  if (updates.kernel > 0) {
    return { ...tile, note: `${plural(updates.kernel, 'kernel update')} waiting`, tone: 'warning' };
  }
  if (updates.reboot_required > 0) {
    return { ...tile, note: 'Restart to finish updating', tone: 'warning' };
  }
  return { ...tile, note: 'No restarts needed', tone: 'success' };
};

const certificatesTile: TileBuilder = (_, overview) => {
  if (!overview) {
    return { label: 'Certificates expiring' };
  }

  const expiring = overview.certificates_expiring;

  return {
    label: 'Certificates expiring',
    value: expiring,
    note: expiring > 0 ? 'Within 14 days' : 'None within 14 days',
    tone: expiring > 0 ? 'warning' : 'success',
  };
};

export default function KpiTiles({ inventory, overview }: { inventory?: DashboardInventory; overview?: DashboardOverview }) {
  const tiles = [serversTile, sitesTile, updatesTile, rebootTile, certificatesTile].map((tile) => tile(inventory, overview));

  return (
    <div className="grid grid-cols-2 gap-4 md:grid-cols-3 lg:grid-cols-5">
      {tiles.map((tile) => (
        <Card key={tile.label} className="h-28 justify-center gap-2 p-4">
          <span className="text-muted-foreground truncate text-xs leading-4 font-medium">{tile.label}</span>
          <div className="flex h-[30px] items-center text-[28px] leading-[30px] font-semibold tabular-nums">
            {tile.value ?? <Skeleton className="h-6 w-10" />}
          </div>
          <div className="text-muted-foreground flex h-4 min-w-0 items-center gap-1.5 text-xs leading-4">
            {tile.tone ? <ToneDot tone={tile.tone} className="size-1.5" /> : <SmallSkeleton className="size-1.5 shrink-0 rounded-full" />}
            {tile.note ? (
              <span className="truncate" title={tile.note}>
                {tile.note}
              </span>
            ) : (
              <SmallSkeleton className="h-3 w-24" />
            )}
          </div>
        </Card>
      ))}
    </div>
  );
}
