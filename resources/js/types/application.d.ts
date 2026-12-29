import { Configs } from '@/types';
import { DynamicFieldConfig, DynamicFieldValue } from '@/types/dynamic-field-config';

export interface Application {
  id: number;
  project_id: number;
  source_control_id: number | null;
  name: string;
  repository: string;
  runtime: string;
  status: string;
  status_color: 'success' | 'danger' | 'warning' | 'gray';
  created_at: string;
  updated_at: string;
}

export interface Environment {
  id: number;
  application_id: number;
  name: string;
  slug: string;
  branch: string;
  runtime_version: string | null;
  primary_component_id: number | null;
  components_count?: number;
  needs_redeploy: boolean;
  live_run_id: number | null;
  shared_paths: string[];
  keep_releases: number;
  can_deploy: boolean;
  auto_deploy: boolean;
  deploy_on_ready: boolean;
  last_error: string | null;
  status: string;
  status_color: 'success' | 'danger' | 'warning' | 'gray';
  created_at: string;
  updated_at: string;
}

export interface TopologyNode {
  id: string;
  type: 'load_balancer' | 'app' | 'external' | 'database' | 'redis';
  name: string;
  record_id: number | null;
  server_id: number | null;
  server_name: string | null;
  status: string;
  status_color: 'default' | 'success' | 'danger' | 'warning' | 'gray' | 'info';
  url: string;
  capabilities: string[];
  domains: string[];
  needs_redeploy: boolean;
}

export type EnvironmentSummary = Pick<Environment, 'id' | 'name' | 'branch' | 'status' | 'status_color'>;

export type ApplicationPermissions = { update: boolean; createEnvironment: boolean };

export interface EnvironmentTopology {
  nodes: TopologyNode[];
  edges: { id: string; source: string; target: string }[];
}

export type DeploymentStage = 'clone' | 'build' | 'Release command' | 'release' | 'post-release';

export interface ComponentDeployment {
  id: number;
  component_id: number | null;
  component_name: string | null;
  component_type: 'app' | 'load_balancer' | null;
  server_id: number | null;
  server_name: string | null;
  log_id: number | null;
  current_stage: DeploymentStage | null;
  status: 'deploying' | 'finished' | 'failed';
  status_color: 'warning' | 'success' | 'danger';
  active: boolean;
}

export interface EnvironmentDeployment {
  id: number;
  environment_id: number;
  status: 'pending' | 'running' | 'finished' | 'failed' | 'partial' | 'cancelled' | 'rolled_back' | 'superseded';
  status_color: 'warning' | 'success' | 'danger' | 'gray';
  current_stage: DeploymentStage | null;
  commit_id: string | null;
  commit_data: { message?: string | null } | null;
  release: string;
  branch: string;
  primary_component_id: number | null;
  triggered_by: string | null;
  is_join: boolean;
  is_recovering: boolean;
  rollback_of_id: number | null;
  last_error: string | null;
  stage_deadline_at: string | null;
  cancellable: boolean;
  rollback_available: boolean;
  started_at: string | null;
  finished_at: string | null;
  created_at: string;
  deployments: ComponentDeployment[];
}

export type EnvironmentDeploymentSummary = Omit<EnvironmentDeployment, 'deployments' | 'triggered_by'>;

export interface EnvironmentDomain {
  id: number;
  environment_id: number;
  component_id: number;
  host: string;
  type: 'alias' | 'redirect';
  type_color: string;
  redirect_to_domain_id: number | null;
  ssl_method: 'disabled' | 'letsencrypt' | 'custom';
  ssl_method_color: string;
  ssl_id: number | null;
  force_ssl: boolean;
  status: 'pending' | 'updating' | 'active';
  status_color: string;
  error: string | null;
  dns_managed: boolean;
}

export interface EnvironmentDomainOptions {
  dns_domains: { id: number; domain: string; provider: string }[];
  components: { id: number; name: string; server_id: number; server_name: string; server_ip: string }[];
  aliases: { id: number; host: string; component_id: number }[];
  certificates: { id: number; server_id: number; domains: string[] }[];
}

export interface EnvironmentAttachment {
  id: number;
  environment_id: number;
  alias: string | null;
  kind: 'database' | 'redis';
  name: string | null;
  server_id: number;
  server_name: string;
  status: 'pending' | 'ready' | 'failed' | 'deleting' | 'deletion_failed';
  status_color: 'warning' | 'success' | 'danger';
  last_error: string | null;
}

export interface EnvironmentResourceOptions {
  component_server_ids: number[];
  services: {
    id: number;
    name: string;
    type: string;
    server_id: number;
    server_name: string;
    databases: { id: number; name: string }[];
    taken_names: string[];
    charsets: Record<string, { default: string | null; list: string[] }>;
    default_charset: string;
  }[];
}

export interface EnvironmentVariable {
  id: number | null;
  key: string;
  value: string | null;
  is_secret: boolean;
  has_value: boolean;
  source: string;
  component_name: string | null;
}

export type EnvironmentVariablePreview = Pick<EnvironmentVariable, 'key' | 'is_secret'>;

export interface Component {
  id: number;
  environment_id: number;
  environment_status?: string;
  application_status?: string;
  server_id: number;
  server_name: string;
  name: string;
  type: string;
  type_color: 'info' | 'warning';
  user: string;
  path: string;
  status: string;
  status_color: 'success' | 'danger' | 'warning' | 'gray';
  last_error: string | null;
  needs_redeploy: boolean;
  ssh_key: string | null;
  load_balancer_method: string | null;
  backends?: ComponentBackend[];
  webserver_supports_weighted_backends?: boolean;
  capabilities: string[];
  capability_configs: (CapabilityConfiguration & { status: string; status_color: Component['status_color'] })[];
  surfaces: string[];
  created_at: string;
  updated_at: string;
}

export interface ComponentBackend {
  id: number;
  target_component_id: number | null;
  target_name?: string | null;
  ip: string | null;
  port: number;
  weight: number | null;
  backup: boolean;
}

export type BackendTarget = { id: number; name: string; server_name: string };

export interface ComponentOptions {
  servers: {
    id: number;
    name: string;
    services: Record<string, string[]>;
    database: string | null;
    database_services: { id: number; name: string; version: string; is_default: boolean; status: string }[];
  }[];
  component_names: string[];
  capabilities: { id: string; label: string; description: string; form: DynamicFieldConfig[] }[];
}

export type CapabilityConfiguration = { capability: string; config: Record<string, DynamicFieldValue> };
export type ComponentProcessOwner = { user: string; url: string };
export type PrimaryCandidate = { id: number; name: string };
export type RuntimePreset = Configs['application']['runtimes'][number];

export type EnvironmentFormData = {
  name: string;
  branch: string;
  runtime_version: string;
  [key: string]: DynamicFieldValue;
};
