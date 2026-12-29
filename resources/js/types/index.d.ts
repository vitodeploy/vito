import type { IconNode, LucideIcon } from 'lucide-react';
import type { Server } from '@/types/server';
import type { DatabaseService } from '@/types/service';
import { Project } from '@/types/project';
import { User } from '@/types/user';
import { Site, SiteType } from '@/types/site';
import { DynamicFieldConfig } from './dynamic-field-config';
import { Application, Environment } from '@/types/application';

export interface Auth {
  user: User;
  currentProject?: Project;
}

export interface BreadcrumbItem {
  title: string;
  href: string;
}

export interface NavGroup {
  title: string;
  items: NavItem[];
}

export interface NavItem {
  title: string;
  href: string;
  onlyActivePath?: string;
  icon?: LucideIcon | null;
  isActive?: boolean;
  isDisabled?: boolean;
  children?: NavItem[];
  hidden?: boolean;
  external?: boolean;
  badge?: string;
  order?: number;
  pluginKey?: string;
  pluginIconNode?: IconNode | null;
}

export interface PluginNavigationItem {
  name: string;
  label: string;
  url: string;
  icon: string;
  icon_node?: IconNode | null;
  order: number;
  location: 'main' | 'server' | 'site';
}

export interface Configs {
  operating_systems: string[];
  colors: string[];
  databases: string[];
  cronjob_intervals: {
    [key: string]: string;
  };
  metrics_periods: string[];

  server_provider: {
    providers: {
      [provider: string]: {
        label: string;
        handler: string;
        form?: DynamicFieldConfig[];
        create_form?: DynamicFieldConfig[];
        edit_form?: DynamicFieldConfig[];
        operating_systems?: string[];
      };
    };
  };
  storage_provider: {
    providers: {
      [provider: string]: {
        label: string;
        handler: string;
        form?: DynamicFieldConfig[];
        edit_form?: DynamicFieldConfig[];
      };
    };
  };
  source_control: {
    providers: {
      [provider: string]: {
        label: string;
        handler: string;
        form?: DynamicFieldConfig[];
        connectable?: boolean;
        usable_for_sites?: boolean;
        editable_fields?: string[];
      };
    };
  };
  dns_provider: {
    providers: {
      [provider: string]: {
        label: string;
        handler: string;
        form?: DynamicFieldConfig[];
        edit_form?: DynamicFieldConfig[];
        proxy_types?: string[];
        supports_created_at?: boolean;
      };
    };
  };
  notification_channel: {
    providers: {
      [channel: string]: {
        label: string;
        handler: string;
        form?: DynamicFieldConfig[];
      };
    };
  };
  service: {
    services: {
      [name: string]: {
        label: string;
        type: string;
        handler: string;
        form?: DynamicFieldConfig[];
        versions: string[];
        unavailable_versions: Record<string, string[]>;
        data?: {
          extensions?: string[];
          default?: boolean;
        };
      };
    };
  };
  site: {
    types: {
      [type: string]: SiteType;
    };
    reserved_user_names: string[];
  };
  application: {
    runtimes: {
      id: string;
      label: string;
      versions: string[];
      web_mode: 'fpm' | 'proxy' | 'static';
      form: DynamicFieldConfig[];
      creation_form: DynamicFieldConfig[];
      capabilities: { id: string; label: string; description: string; form: DynamicFieldConfig[] }[];
      required_services: string[];
      version_service: string | null;
      suggests_database: boolean;
    }[];
    capabilities: {
      id: string;
      label: string;
      description: string;
      surfaces: string[];
    }[];
  };
  github_app: {
    installed: boolean;
  };
  tooling: ToolingDescriptor[];
  navigation_items: PluginNavigationItem[];
  dashboard_urls: {
    horizon: string;
    logs: string;
  };

  [key: string]: unknown;
}

export interface ToolingDescriptor {
  id: string;
  label: string;
  description: string;
  supported_versions: string[];
  commands: string[];
}

export interface SharedData {
  name: string;
  version: string;
  env: string;
  demo: boolean;
  quote: { message: string; author: string };
  auth: Auth;
  server?: Server;
  serverDatabaseServices?: DatabaseService[];
  site?: Site;
  application?: Application;
  projectApplications?: { id: number; name: string }[];
  environment?: Environment;
  csrf_token: string;
  bootstrap_version: string;
  servers_needing_key_attention?: number;
  flash?: {
    status: string;
    success: string;
    error: string;
    info: string;
    warning: string;
    data: unknown;
  };

  [key: string]: unknown;
}

export interface PaginatedData<TData> {
  data: TData[];
  links: PaginationLinks;
  meta: PaginationMeta;
}

export interface PaginationLinks {
  first: string | null;
  last: string | null;
  prev: string | null;
  next: string | null;
}

export interface PaginationMeta {
  current_page: number;
  current_page_url: string;
  from: number | null;
  path: string;
  per_page: number;
  to: number | null;
  total?: number;
  last_page?: number;
}
