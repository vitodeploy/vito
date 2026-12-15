import { Server } from '@/types/server';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Button } from '@/components/ui/button';
import { LoaderCircleIcon, MoreVerticalIcon } from 'lucide-react';
import { useForm } from '@inertiajs/react';
import { useDialog } from '@/hooks/use-dialog';
import { canUpdate, updateConfirmation } from '@/lib/server-update';

function CheckForUpdates({ server }: { server: Server }) {
  const form = useForm();

  const submit = () => {
    form.post(`/servers/${server.id}/check-for-updates`);
  };

  return (
    <DropdownMenuItem
      className="w-40"
      onSelect={(e) => {
        e.preventDefault();
        submit();
      }}
    >
      {form.processing && <LoaderCircleIcon className="size-4 animate-spin" />}
      Check for updates
    </DropdownMenuItem>
  );
}

function CheckConnection({ server }: { server: Server }) {
  const form = useForm();

  const submit = () => {
    form.patch(`/servers/${server.id}/status`);
  };

  return (
    <DropdownMenuItem
      className="w-40"
      onSelect={(e) => {
        e.preventDefault();
        submit();
      }}
    >
      {form.processing && <LoaderCircleIcon className="size-4 animate-spin" />}
      Check connection
    </DropdownMenuItem>
  );
}

export default function ServerActions({ server }: { server: Server }) {
  const dialog = useDialog();

  return (
    <DropdownMenu modal={false}>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" className="h-8 w-8 p-0">
          <span className="sr-only">Open menu</span>
          <MoreVerticalIcon />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <CheckConnection server={server} />
        <DropdownMenuItem
          onSelect={() =>
            dialog.confirm.open({
              title: `Restart ${server.name}?`,
              description:
                'Are you sure you want to restart this server? Sites and services hosted on this server will be unavailable while it restarts. Connections in flight will be dropped.',
              variant: 'destructive',
              confirmLabel: 'Restart',
              method: 'post',
              url: `/servers/${server.id}/reboot`,
            })
          }
        >
          Restart
        </DropdownMenuItem>
        <CheckForUpdates server={server} />
        <DropdownMenuItem disabled={!canUpdate(server)} onSelect={() => dialog.confirm.open(updateConfirmation(server))}>
          Update
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
