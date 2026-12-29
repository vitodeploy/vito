import { Database } from '@/types/database';
import { Select, SelectContent, SelectGroup, SelectItem, SelectLabel, SelectTrigger, SelectValue } from '@/components/ui/select';
import { SelectTriggerProps } from '@radix-ui/react-select';
import { Button } from '@/components/ui/button';
import { PlusIcon } from 'lucide-react';
import { useDatabaseServices, useDatabases } from '@/hooks/use-databases';
import { useDialog } from '@/hooks/use-dialog';
import { useDialogStore } from '@/stores/dialog-store';

export default function DatabaseSelect({
  serverId,
  value,
  createWithUser,
  defaultCharset,
  defaultCollation,
  engines,
  onValueChange,
  ...props
}: {
  serverId: number;
  value: string;
  createWithUser?: boolean;
  defaultCharset?: string;
  defaultCollation?: string;
  engines?: string[];
  onValueChange: (value: string) => void;
} & SelectTriggerProps) {
  const dialog = useDialog();
  const query = useDatabases(serverId);
  const databases = (query.data ?? []).filter((database) => !engines || (database.service_name !== null && engines.includes(database.service_name)));
  const serviceIds = [...new Set(databases.map((database) => database.service_id))];
  const grouped = serviceIds.length > 1;
  const databaseServices = useDatabaseServices(serverId, grouped);

  const groupLabel = (serviceId: number | null): string => {
    const service = databaseServices.services.find((item) => item.id === serviceId);
    return service ? databaseServices.label(service) : (databases.find((database) => database.service_id === serviceId)?.service_name ?? 'Unknown');
  };

  const items = (list: Database[]) =>
    list.map((database) => (
      <SelectItem key={`db-${database.name}`} value={database.id.toString()}>
        {database.name}
      </SelectItem>
    ));

  return (
    <div className="flex items-center gap-2">
      <Select value={value} onValueChange={onValueChange} disabled={query.isFetching}>
        <SelectTrigger {...props}>
          <SelectValue placeholder={query.isFetching ? 'Loading...' : 'Select a database'} />
        </SelectTrigger>
        <SelectContent>
          {grouped ? (
            serviceIds.map((serviceId) => (
              <SelectGroup key={`service-${serviceId}`}>
                <SelectLabel>{groupLabel(serviceId)}</SelectLabel>
                {items(databases.filter((database) => database.service_id === serviceId))}
              </SelectGroup>
            ))
          ) : (
            <SelectGroup>{query.isSuccess && items(databases)}</SelectGroup>
          )}
          {query.isSuccess && engines && databases.length === 0 && (
            <div className="text-muted-foreground px-2 py-1.5 text-sm">
              No {engines.map((engine) => databaseServices.engineLabel(engine)).join(' or ')} databases on this server
            </div>
          )}
        </SelectContent>
      </Select>
      <Button
        type="button"
        variant="outline"
        onClick={() =>
          (useDialogStore.getState().active ? dialog.databaseCreate.openNested : dialog.databaseCreate.open)({
            server: serverId,
            withUser: createWithUser,
            defaultCharset,
            defaultCollation,
            engines,
            onDatabaseCreated: () => query.refetch(),
          })
        }
      >
        <PlusIcon />
      </Button>
    </div>
  );
}
