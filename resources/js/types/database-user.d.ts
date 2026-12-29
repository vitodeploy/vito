export interface DatabaseUser {
  id: number;
  server_id: number;
  service_id: number | null;
  username: string;
  databases: string[];
  permission: string;
  permission_color: 'gray' | 'success' | 'info' | 'warning' | 'danger' | 'default';
  host?: string;
  status: string;
  status_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  created_at: string;
  updated_at: string;

  [key: string]: unknown;
}
