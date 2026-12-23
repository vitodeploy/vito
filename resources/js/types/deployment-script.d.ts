export interface DeploymentScriptConfigs {
  restart_workers: boolean;
  reload_php_fpm: boolean;
}

export interface DeploymentScript {
  id: number;
  site_id: number | null;
  name: string;
  content: string;
  configs: DeploymentScriptConfigs;
  created_at: string;
  updated_at: string;

  [key: string]: unknown;
}
