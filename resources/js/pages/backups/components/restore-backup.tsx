import { Backup } from '@/types/backup';
import { BackupFile } from '@/types/backup-file';
import { Server } from '@/types/server';
import { useForm, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import { LoaderCircleIcon, TriangleAlertIcon } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Form, FormField, FormFields } from '@/components/ui/form';
import { Label } from '@/components/ui/label';
import { Input } from '@/components/ui/input';
import InputError from '@/components/ui/input-error';
import DatabaseSelect from '@/pages/databases/components/database-select';
import ServerSelect from '@/pages/servers/components/server-select';

const restoreUsers: Record<string, string> = {
  mysql: 'MySQL root user',
  mariadb: 'MariaDB root user',
  postgresql: 'PostgreSQL superuser',
  clickhouse: 'ClickHouse admin user',
};

export default function RestoreBackup({
  open,
  onOpenChange,
  backup,
  file,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  backup: Backup;
  file: BackupFile;
}) {
  const page = usePage<{ server?: Server }>();
  const sourceServerName = page.props.server?.name ?? 'Original server';
  const [targetServerId, setTargetServerId] = useState(backup.server_id);
  const [targetServerName, setTargetServerName] = useState<string | undefined>(sourceServerName);
  const sshUser = page.props.server?.ssh_user;
  const restoreUser = file.database_engine ? restoreUsers[file.database_engine] : undefined;
  const defaultOwner = sshUser ? `${sshUser}:${sshUser}` : '';

  const form = useForm({
    database: '',
    path: '',
    owner: defaultOwner,
    permissions: '755',
  });

  const submit = (e: FormEvent) => {
    e.preventDefault();
    form.post(`/servers/${backup.server_id}/backups/${backup.id}/files/${file.id}/restore`, {
      onSuccess: () => onOpenChange(false),
    });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-md" onCloseAutoFocus={(e) => e.preventDefault()}>
        <DialogHeader>
          <DialogTitle>Restore backup</DialogTitle>
          <DialogDescription className="sr-only">Restore backup</DialogDescription>
        </DialogHeader>
        <Form id="restore-backup-form" onSubmit={submit} className="p-4">
          <FormFields>
            {backup.type === 'database' && (
              <>
                <div className="text-muted-foreground text-sm">
                  {file.database_engine
                    ? `Source: ${file.database_engine} ${file.database_version ?? ''}`.trim()
                    : 'Source database engine/version unknown - this file can only be restored to its original server.'}
                </div>
                <FormField>
                  <Label htmlFor="target-server">To server</Label>
                  <ServerSelect
                    id="target-server"
                    value={String(targetServerId)}
                    placeholder={targetServerName ?? 'Select server...'}
                    onValueChange={(server) => {
                      if (server) {
                        setTargetServerId(server.id);
                        setTargetServerName(server.name);
                      } else {
                        setTargetServerId(backup.server_id);
                        setTargetServerName(sourceServerName);
                      }
                      form.setData('database', '');
                    }}
                  />
                </FormField>
                <FormField>
                  <Label htmlFor="database">To database</Label>
                  <DatabaseSelect
                    id="database"
                    name="database"
                    serverId={targetServerId}
                    engines={file.database_engine ? [file.database_engine] : undefined}
                    value={form.data.database}
                    onValueChange={(value) => form.setData('database', value)}
                  />
                  <InputError message={form.errors.database} />
                </FormField>
                {restoreUser && targetServerId !== backup.server_id && (
                  <Alert>
                    <TriangleAlertIcon className="text-warning!" />
                    <AlertDescription>
                      This backup comes from another server. Everything in the file runs as the {restoreUser} of the target server, so only continue
                      if you trust the server the backup comes from.
                    </AlertDescription>
                  </Alert>
                )}
              </>
            )}
            {backup.type === 'file' && (
              <>
                <FormField>
                  <Label htmlFor="path">Restore to path</Label>
                  <Input
                    id="path"
                    name="path"
                    type="text"
                    placeholder="/home/username/restore-path"
                    value={form.data.path}
                    onChange={(e) => form.setData('path', e.target.value)}
                  />
                  <InputError message={form.errors.path} />
                </FormField>

                <FormField>
                  <Label htmlFor="owner">Owner *</Label>
                  <Input
                    id="owner"
                    name="owner"
                    type="text"
                    placeholder={defaultOwner || 'user:group'}
                    value={form.data.owner}
                    onChange={(e) => form.setData('owner', e.target.value)}
                  />
                  <div className="text-muted-foreground mt-1 text-sm">
                    Defaults to the server&apos;s SSH user. If using isolated users, change this field. Examples: "user1", "user1:group1", "root:root"
                  </div>
                  <InputError message={form.errors.owner} />
                </FormField>

                <FormField>
                  <Label htmlFor="permissions">Permissions *</Label>
                  <Input
                    id="permissions"
                    name="permissions"
                    type="text"
                    placeholder="755"
                    value={form.data.permissions}
                    onChange={(e) => form.setData('permissions', e.target.value)}
                  />
                  <div className="text-muted-foreground mt-1 text-sm">Format: 3-4 digits (e.g., 755, 644, 0755)</div>
                  <InputError message={form.errors.permissions} />
                </FormField>
              </>
            )}
          </FormFields>
        </Form>
        <DialogFooter>
          <DialogClose asChild>
            <Button type="button" variant="outline" disabled={form.processing}>
              Cancel
            </Button>
          </DialogClose>
          <Button form="restore-backup-form" type="submit" disabled={form.processing}>
            {form.processing && <LoaderCircleIcon className="animate-spin" />}
            Restore
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
