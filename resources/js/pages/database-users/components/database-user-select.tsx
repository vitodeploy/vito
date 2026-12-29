import { useQuery } from '@tanstack/react-query';
import axios from 'axios';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { SelectTriggerProps } from '@radix-ui/react-select';
import { Button } from '@/components/ui/button';
import { LoaderCircleIcon, PlusIcon } from 'lucide-react';
import { useDialog } from '@/hooks/use-dialog';
import { useDialogStore } from '@/stores/dialog-store';
import { DatabaseUser } from '@/types/database-user';
import { Badge } from '@/components/ui/badge';

export default function DatabaseUserSelect({
  serverId,
  serviceId,
  value,
  onValueChange,
  create = true,
  ...props
}: {
  serverId: number;
  serviceId?: number;
  value: string;
  create?: boolean;
  onValueChange: (value: string) => void;
} & SelectTriggerProps) {
  const dialog = useDialog();
  const query = useQuery<DatabaseUser[]>({
    queryKey: ['database-users', serverId],
    queryFn: async () => {
      return (await axios.get(`/servers/${serverId}/database/users/json`)).data;
    },
  });

  return (
    <div className="flex items-center gap-2">
      <Select value={value} onValueChange={onValueChange} disabled={query.isFetching}>
        <SelectTrigger {...props}>
          <SelectValue placeholder={query.isFetching ? 'Loading...' : 'Select a database user'} />
        </SelectTrigger>
        <SelectContent>
          <SelectGroup>
            {query.isSuccess &&
              query.data
                .filter((databaseUser: DatabaseUser) => serviceId === undefined || databaseUser.service_id === serviceId)
                .map((databaseUser: DatabaseUser) => (
                  <SelectItem key={`db-${databaseUser.username}`} value={databaseUser.id.toString()}>
                    {databaseUser.username}
                    <Badge variant="outline">{databaseUser.permission}</Badge>
                  </SelectItem>
                ))}
          </SelectGroup>
        </SelectContent>
      </Select>
      <Button type="button" variant="outline" onClick={() => query.refetch()} disabled={query.isFetching}>
        <LoaderCircleIcon />
      </Button>
      {create && (
        <Button
          type="button"
          variant="outline"
          onClick={() =>
            (useDialogStore.getState().active ? dialog.databaseUserCreate.openNested : dialog.databaseUserCreate.open)({
              server: serverId,
              serviceId,
              onDatabaseUserCreated: () => query.refetch(),
            })
          }
        >
          <PlusIcon />
        </Button>
      )}
    </div>
  );
}
