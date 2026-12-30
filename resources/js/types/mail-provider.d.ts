import { DynamicFieldConfig, DynamicFieldValue } from '@/types/dynamic-field-config';

export interface MailError {
  message: string;
  exception: string;
  trace: string;
}

export interface MailProvider {
  id: string;
  label: string;
  form: DynamicFieldConfig[];
  configured: boolean;
  data: Record<string, DynamicFieldValue | null>;
  error: MailError | null;
}

export interface MailEnvironment {
  mailer: string;
  host: string | null;
  port: string | number | null;
  from: string;
}
