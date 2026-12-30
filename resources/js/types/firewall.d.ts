export interface FirewallRule {
  id: number;
  name: string;
  server_id: number;
  type: string;
  protocol: string;
  port: string;
  source: string | null;
  mask: string | null;
  note: string;
  component_managed?: boolean;
  status: string;
  status_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  created_at: string;
  updated_at: string;
}
