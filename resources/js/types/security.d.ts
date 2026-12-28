export type SecurityStatusColor = 'gray' | 'success' | 'info' | 'warning' | 'danger';

export interface SecurityCheck {
  key: string;
  label: string;
  passed: boolean;
}

export interface SecurityScore {
  score: number;
  passed: number;
  total: number;
  checks: SecurityCheck[];
}

export interface AutoUpdateState {
  enabled: boolean;
  schedule?: string | null;
  next_run_at?: string | null;
  timezone?: string;
}

export interface PasswordAuthState {
  enabled: boolean;
  detected?: boolean | null;
  status: string;
  status_color: SecurityStatusColor;
}

export interface RootLoginState {
  enabled: boolean;
  detected?: boolean | null;
  status: string;
  status_color: SecurityStatusColor;
  manageable: boolean;
}

export interface UpdatePackage {
  name: string;
  current: string;
  candidate: string;
  security: boolean;
  kind: 'regular' | 'held_back' | 'kernel';
  approved: boolean;
  ignored: boolean;
  skipped_reason: string | null;
}

export interface AptRepository {
  file: string;
  format: 'list' | 'sources';
  line: number;
  end_line: number;
  field_line: number;
  enabled_line: number | null;
  types: string[];
  uris: string[];
  suites: string[];
  components: string[];
  architectures: string[];
  signed_by: string | null;
  enabled: boolean;
  owner: { kind: 'system' | 'service' | 'custom' | 'other'; label: string | null; distro: boolean };
  errors: string[];
  key_error: 'expired' | 'missing' | 'invalid' | null;
  managed: string | null;
  key: { status: 'ok' | 'expiring' | 'expired' | 'missing' | 'invalid' | 'unknown'; days: number | null; expires_at: string | null };
  refreshable: boolean;
  outdated: string[];
  installed_packages: number | null;
}

export interface AptSourceMigrationPackage {
  name: string;
  installed: string;
  available: string | null;
  status: 'same' | 'newer' | 'older' | 'missing';
}

export interface AptSourceMigration {
  file: string;
  line: number;
  uri: string;
  hash: string;
  from: string;
  to: string;
  label: string;
  target?: { rekey?: { file: string; hash: string; lines: string }[] };
  packages: AptSourceMigrationPackage[];
  simulation: { ok: boolean; errors: string[] };
  target_errors: string[];
  nolist: boolean;
  result: 'ready' | 'blocked';
  warnings: string[];
  checked_at: string;
  outcome?: 'failed' | 'rolled_back' | 'restore_failed';
  message?: string;
}

export interface AptKeyWarning {
  label: string;
  uri: string;
  status: 'expired' | 'expiring';
  days: number | null;
}

export type AptRepositoriesState = {
  repositories: AptRepository[];
  status: string;
  status_color: SecurityStatusColor;
  updating: boolean;
  error: string | null;
  general_errors: string[];
  checked_at: string | null;
  health_checked: boolean;
  files: Record<string, string>;
  ppa_supported: boolean;
  migration: AptSourceMigration | null;
};
