import { DynamicFieldConfig } from '@/types/dynamic-field-config';

export interface Server {
  id: number;
  project_id: number;
  services: {
    [key: string]: string;
  };
  user_id: number;
  name: string;
  ssh_user: string;
  ssh_users: string[];
  ip: string;
  local_ip?: string;
  port: number;
  os: string;
  type: string;
  type_data: string;
  provider: string;
  provider_id: number;
  provider_data: string;
  authentication: string;
  public_key: string;
  status: string;
  auto_update: boolean;
  auto_update_schedule?: string | null;
  progress?: string;
  progress_step?: string;
  updates: number;
  kernel_updates: number;
  kernel_updates_approved: boolean;
  last_update_check?: string;
  features: ServerFeature[];
  created_at: string;
  updated_at: string;
  status_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  warnings?: ServerWarning[];
  [key: string]: unknown;
}

export type ServerWarning =
  | { key: 'updates_available'; count: number }
  | { key: 'reboot_required' }
  | { key: 'held_back_awaiting_approval'; count: number }
  | { key: 'kernel_update_available'; count: number; approved: boolean }
  | { key: 'repository_problems'; count: number };

export interface ServerFeature {
  label: string;
  description?: string;
  actions?: {
    [key: string]: ServerFeatureAction;
  };
}

export interface ServerFeatureAction {
  label: string;
  handler: string;
  form?: DynamicFieldConfig[];
  active?: boolean;
}
