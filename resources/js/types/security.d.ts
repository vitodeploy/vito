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
