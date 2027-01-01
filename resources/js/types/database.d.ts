export interface Database {
  id: number;
  server_id: number;
  service_id: number | null;
  service_name: string | null;
  name: string;
  collation: string | null;
  charset: string | null;
  status: string;
  status_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  created_at: string;
  updated_at: string;

  [key: string]: unknown;
}
