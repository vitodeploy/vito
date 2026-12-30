export type ServerKeyState =
  | 'Installing'
  | 'Key file missing'
  | 'Installation failed'
  | 'Held'
  | 'Offline'
  | 'Failed, tries again'
  | 'Waiting'
  | 'Previous key not removed'
  | 'Never rotated'
  | 'Up to date';

export interface ServerKey {
  id: number;
  name: string;
  address: string;
  project: string;
  provider: string;
  provider_label: string;
  is_custom: boolean;
  state: ServerKeyState;
  state_color: 'gray' | 'success' | 'info' | 'warning' | 'danger';
  error: string | null;
  held_reason: string | null;
  held_by: { id: number; name: string; project: string; can_view: boolean } | null;
  has_previous_key: boolean;
  removal_blocked: boolean;
  remove_previous_at: string | null;
  rotated_at: string | null;
  key_age_days: number | null;
  schedule: { days: number; remove_previous_after: number } | null;
  next_rotation_at: string | null;
  skip_reason: string | null;
  can_view: boolean;
}
