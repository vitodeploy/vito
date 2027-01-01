import { ServerLog } from './server-log';

export interface ConfigPath {
  name: string;
  path: string;
  sudo: boolean;
}

export interface Service {
  id: number;
  server_id: number;
  type: string;
  type_data: {
    extensions?: string[];
    defaultCharset?: string;
    [key: string]: unknown;
  };
  config_paths?: ConfigPath[];
  name: string;
  version: string;
  installed_version?: string;
  unit: number;
  is_default: boolean;
  uses_host: boolean | null;
  uses_charsets: boolean | null;
  default_charset: string | null;
  status: string;
  status_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  supports_networking: boolean;
  networking_enabled: boolean;
  networking_managed: boolean;
  networking_effective: boolean | null;
  networking_checked_at: string | null;
  icon: string;
  log?: ServerLog | null;
  created_at: string;
  updated_at: string;
  [key: string]: unknown;
}

export interface DatabaseService {
  id: number;
  server_id: number;
  name: string;
  version: string;
  status: string;
  is_default: boolean;
  uses_host: boolean | null;
  uses_charsets: boolean | null;
  default_charset: string | null;
}
