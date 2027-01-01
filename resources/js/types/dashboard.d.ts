export type Tone = 'danger' | 'warning' | 'info' | 'success';

export type DashboardRange = '24h' | '7d';

export type FleetMetric = 'cpu' | 'memory' | 'disk';

export interface DashboardInventoryServer {
  id: number;
  name: string;
  ip: string;
  os: string;
  sites_count: number;
  badges: { tone: Tone; label: string }[];
}

export interface DashboardServerHealth {
  tone: Tone;
  cpu: number | null;
  memory: number | null;
  disk: number | null;
  load: number | null;
  updates: number;
  updates_checked: boolean;
  security_updates: number;
}

export type DashboardServer = DashboardInventoryServer & DashboardServerHealth;

export type DashboardServerRow = DashboardInventoryServer & Partial<DashboardServerHealth>;

export interface DashboardAttentionItem {
  key: string;
  tone: 'danger' | 'warning';
  title: string;
  detail: string;
  server: string;
  at: string | null;
  at_is_minimum: boolean;
  href: string;
}

export interface DashboardSiteGroup {
  server_id: number;
  server: string;
  healthy: number;
  sites: { id: number; domain: string; tone: Tone; note: string | null }[];
}

export interface DashboardInventory {
  servers: DashboardInventoryServer[];
  sites: { server_id: number; server: string; sites: { id: number; domain: string; noted: boolean }[] }[];
  site_count: number;
}

export interface DashboardSiteGroupRow {
  server_id: number;
  server: string;
  healthy?: number;
  sites: { id: number; domain: string; noted?: boolean; tone?: Tone; note?: string | null }[];
}

export interface DashboardOverview {
  project_id: number;
  generated_at: string;
  servers: DashboardServer[];
  server_counts: { critical: number; warning: number; healthy: number };
  current: Record<FleetMetric, number | null>;
  attention: DashboardAttentionItem[];
  attention_counts: { critical: number; warning: number; servers: number };
  updates: { pending: number; security: number; kernel: number; unchecked: number; reboot_required: number };
  certificates_expiring: number;
  sites: DashboardSiteGroup[];
  site_counts: { total: number; healthy: number; warning: number; error: number; deploying: number; failed_deployments: number };
}

export type FleetPoint = { at: string } & Record<FleetMetric, number | null>;

export interface DashboardResources {
  project_id: number;
  generated_at: string;
  range: DashboardRange;
  servers: number;
  points: FleetPoint[];
  peak: Record<FleetMetric, { value: number; server: string } | null>;
}

export interface DashboardSparklines {
  project_id: number;
  servers: Record<number, (number | null)[]>;
}
