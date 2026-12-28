import { useQuery } from '@tanstack/react-query';
import axios from 'axios';
import { useConfigs } from '@/stores/bootstrap-store';
import { Configs } from '@/types';
import { Database } from '@/types/database';
import { Service } from '@/types/service';

type ServiceLabelInput = Pick<Service, 'name' | 'version' | 'is_default'>;

export function databaseServiceLabel(configs: Configs | null, service: ServiceLabelInput, withDefault = false): string {
  return `${configs?.service.services[service.name]?.label ?? service.name} ${service.version}${withDefault && service.is_default ? ' (default)' : ''}`;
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
  const query = useQuery<Service[]>({
    queryKey: ['database-services', serverId],
    queryFn: async () => (await axios.get(`/servers/${serverId}/database/services`)).data,
    enabled: enabled && !!serverId,
  });

  const engineLabel = (name: string): string => configs?.service.services[name]?.label ?? name;
  const label = (service: Service, withDefault = false): string => databaseServiceLabel(configs, service, withDefault);

  return { services: query.data ?? [], isFetched: query.isFetched, engineLabel, label };
}
