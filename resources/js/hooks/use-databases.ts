import { useQuery } from '@tanstack/react-query';
import { usePage } from '@inertiajs/react';
import axios from 'axios';
import { useConfigs } from '@/stores/bootstrap-store';
import { Configs, SharedData } from '@/types';
import { Database } from '@/types/database';
import { DatabaseService } from '@/types/service';

type ServiceLabelInput = Pick<DatabaseService, 'name' | 'version' | 'is_default'>;

export function databaseServiceLabel(configs: Configs | null, service: ServiceLabelInput, withDefault = false): string {
  return `${configs?.service.services[service.name]?.label ?? service.name} ${service.version}${withDefault && service.is_default ? ' (default)' : ''}`;
}

type PreferableService = Pick<DatabaseService, 'id' | 'status' | 'is_default'>;

export function preferredDatabaseService<T extends PreferableService>(list: T[], selectedId?: string): T | undefined {
  const ready = [...list].sort((a, b) => a.id - b.id).filter((item) => item.status === 'ready');
  return ready.find((item) => item.id.toString() === selectedId) ?? ready.find((item) => item.is_default) ?? ready[0];
}

export function useDatabases(serverId: number, enabled = true) {
  return useQuery<Database[]>({
    queryKey: ['databases', serverId],
    queryFn: async () => (await axios.get(`/servers/${serverId}/database/json`)).data,
    enabled: enabled && !!serverId,
  });
}

export function useDatabaseServices(serverId: number, enabled = true) {
  const configs = useConfigs();
  const page = usePage<SharedData>().props;
  const query = useQuery<DatabaseService[]>({
    queryKey: ['database-services', serverId],
    initialData: page.server?.id === serverId ? page.serverDatabaseServices : undefined,
    initialDataUpdatedAt: 0,
    queryFn: async () => (await axios.get(`/servers/${serverId}/database/services`)).data,
    enabled: enabled && !!serverId,
  });

  const engineLabel = (name: string): string => configs?.service.services[name]?.label ?? name;
  const label = (service: DatabaseService, withDefault = false): string => databaseServiceLabel(configs, service, withDefault);

  const services = [...(query.data ?? [])].sort((a, b) => a.id - b.id);

  return { services, loaded: query.data !== undefined || query.isError, preferred: preferredDatabaseService<DatabaseService>, engineLabel, label };
}
