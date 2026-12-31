import { useEffect, useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import moment from 'moment';
import { BookOpenIcon, MoreVerticalIcon } from 'lucide-react';
import { toast } from 'sonner';
import type { InertiaTableData, Row } from '@forjedio/inertia-table-react';
import AdminLayout from '@/layouts/admin/layout';
import Container from '@/components/container';
import DateTime from '@/components/date-time';
import Heading from '@/components/heading';
import HeaderContainer from '@/components/header-container';
import { VitoTable } from '@/components/vito-table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useDialog } from '@/hooks/use-dialog';
import { cn } from '@/lib/utils';
import Attention from '@/pages/server-keys/components/attention';
import { type SharedKeyServer, sharedKeyWarning } from '@/pages/server-keys/components/shared-key-warning';
import { SharedData } from '@/types';
import { ServerKey } from '@/types/server-key';

type Filter = 'all' | 'attention' | 'custom' | 'provider';

type Page = SharedData & {
  servers: InertiaTableData;
  filter: Filter;
  counts: Record<Filter, number>;
  attention: ServerKey[];
  previousKeyIds: number[];
  sharedKeyServers: SharedKeyServer[];
};

const tabs: { value: Filter; label: string }[] = [
  { value: 'all', label: 'All' },
  { value: 'attention', label: 'Needs attention' },
  { value: 'custom', label: 'Custom' },
  { value: 'provider', label: 'Provider' },
];

const keyOf = (row: Row) => row.key as ServerKey;

function LastRotated({ server }: { server: ServerKey }) {
  if (server.rotated_at) return <DateTime date={server.rotated_at} relative />;

  return (
    <div className="text-muted-foreground">
      <p>Never</p>
      {server.key_age_days !== null && (
        <p className="text-xs">
          Key is {server.key_age_days} {server.key_age_days === 1 ? 'day' : 'days'} old
        </p>
      )}
    </div>
  );
}

function Schedule({ server }: { server: ServerKey }) {
  if (!server.schedule) return <span className="text-muted-foreground">Not scheduled</span>;

  return (
    <div>
      <p>{server.schedule.days === 365 ? 'Every year' : `Every ${server.schedule.days} days`}</p>
      {server.next_rotation_at && (
        <p className="text-muted-foreground text-xs">
          {moment(server.next_rotation_at).isAfter() ? `Next ${moment(server.next_rotation_at).format('D MMM YYYY')}` : 'Due now'}
        </p>
      )}
    </div>
  );
}

function State({ server }: { server: ServerKey }) {
  return (
    <div className="flex flex-col gap-1">
      <Badge variant={server.state_color}>{server.state}</Badge>
      {server.has_previous_key && server.remove_previous_at && (
        <p className="text-muted-foreground text-xs">
          {moment(server.remove_previous_at).isAfter() ? `Removal ${moment(server.remove_previous_at).fromNow()}` : 'Removal due now'}
        </p>
      )}
    </div>
  );
}

export default function ServerKeys() {
  const page = usePage<Page>();
  const { servers, filter, counts, attention, previousKeyIds, sharedKeyServers } = page.props;
  const dialog = useDialog();
  const searchRef = useRef<HTMLInputElement>(null);
  const [selected, setSelected] = useState<number[]>([]);

  useEffect(() => setSelected([]), [page.url]);

  const clear = () => setSelected([]);
  const rows = servers.data.map(keyOf);
  const selectedServers = rows.filter((server) => selected.includes(server.id));
  const selectedPrevious = selectedServers.filter((server) => server.has_previous_key && !server.removal_blocked);
  const count = selectedServers.length;

  const removePrevious = (ids: number[], name?: string) => {
    dialog.confirm.open({
      title: name ? `Remove the previous key of ${name}` : `Remove the previous keys of ${ids.length} ${ids.length === 1 ? 'server' : 'servers'}`,
      description:
        `Download a new backup from Admin > Vito Settings first. Backups made before the rotation cannot log in to these servers once the previous key is gone. ${sharedKeyWarning(sharedKeyServers)}`.trim(),
      variant: 'destructive',
      confirmLabel: ids.length === 1 ? 'Remove previous key' : 'Remove previous keys',
      method: 'post',
      url: '/admin/server-keys/remove-previous',
      data: { servers: ids },
      onSuccess: clear,
    });
  };

  const rotate = (servers: ServerKey[]) => dialog.serverKeyRotate.open({ servers, sharedKeyServers, onSuccess: clear });

  const retry = (server: ServerKey) =>
    router.post(
      '/admin/server-keys/rotate',
      { servers: [server.id] },
      { preserveScroll: true, onSuccess: clear, onError: (errors) => toast.error(Object.values(errors)[0]) },
    );

  const changeFilter = (value: string) => {
    const search = searchRef.current?.value;
    router.get(
      '/admin/server-keys',
      { ...(value === 'all' ? {} : { filter: value }), ...(search ? { search } : {}) },
      { preserveState: true, preserveScroll: true },
    );
  };

  return (
    <AdminLayout>
      <Head title="Server Keys" />

      <Container className="max-w-5xl">
        <HeaderContainer>
          <Heading title="Server Keys" description="Rotate the SSH key Vito uses to log in to each server, now or on a schedule" />
          <div className="flex items-center gap-2">
            <a href="https://vitodeploy.com/docs/admin/server-keys" target="_blank">
              <Button variant="outline">
                <BookOpenIcon />
                <span className="hidden lg:block">Docs</span>
              </Button>
            </a>
            <Button variant="outline" disabled={previousKeyIds.length === 0} onClick={() => removePrevious(previousKeyIds)}>
              Remove previous keys
            </Button>
          </div>
        </HeaderContainer>

        <Attention
          servers={attention}
          onReview={(server) => dialog.serverKeyHeld.open({ server, onSuccess: clear })}
          onRetry={retry}
          onRotate={(server) => rotate([server])}
          onRemovePrevious={(server) => removePrevious([server.id], server.name)}
        />

        <div className="flex flex-wrap items-center justify-between gap-4">
          <Tabs value={filter} onValueChange={changeFilter} className="max-w-full overflow-x-auto">
            <TabsList>
              {tabs.map((tab) => (
                <TabsTrigger key={tab.value} value={tab.value} className="px-3">
                  {tab.label} {counts[tab.value]}
                </TabsTrigger>
              ))}
            </TabsList>
          </Tabs>
          <Input ref={searchRef} aria-label="Search servers" placeholder="Search servers..." className="w-full sm:w-60" />
        </div>

        <div
          className={cn('bg-card flex flex-wrap items-center justify-between gap-2 rounded-lg border px-4 py-2', count > 0 && 'border-primary/40')}
        >
          <div className="flex items-center gap-4 text-sm">
            <span className={cn('font-medium', count === 0 && 'text-muted-foreground')}>
              {count} {count === 1 ? 'server' : 'servers'} selected
            </span>
            {count > 0 && (
              <Button variant="link" className="h-auto p-0" onClick={clear}>
                Clear
              </Button>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Button
              variant="outline"
              disabled={selectedPrevious.length === 0}
              onClick={() => removePrevious(selectedPrevious.map((server) => server.id))}
            >
              Remove previous keys
            </Button>
            <Button
              variant="outline"
              disabled={count === 0}
              onClick={() => dialog.serverKeySchedule.open({ servers: selectedServers, sharedKeyServers, onSuccess: clear })}
            >
              Set schedule
            </Button>
            <Button disabled={count === 0} onClick={() => rotate(selectedServers)}>
              Rotate keys
            </Button>
          </div>
        </div>

        <VitoTable
          tableData={servers}
          searchRef={searchRef}
          rowClassName={(row) => (selected.includes(keyOf(row).id) ? 'bg-muted hover:bg-muted' : '')}
          headerRenderers={{
            select: () => (
              <Checkbox
                aria-label="Select all servers on this page"
                checked={count > 0 && count < rows.length ? 'indeterminate' : count > 0}
                onCheckedChange={(checked) => setSelected(checked === true ? rows.map((server) => server.id) : [])}
              />
            ),
          }}
          cellRenderers={{
            select: ({ row }) => {
              const server = keyOf(row);
              return (
                <Checkbox
                  aria-label={`Select ${server.name}`}
                  checked={selected.includes(server.id)}
                  onCheckedChange={(checked) =>
                    setSelected((current) => (checked === true ? [...current, server.id] : current.filter((id) => id !== server.id)))
                  }
                />
              );
            },
            name: ({ row }) => (
              <div>
                <p className="font-medium">{keyOf(row).name}</p>
                <p className="text-muted-foreground text-xs">{keyOf(row).address}</p>
              </div>
            ),
            last_rotated: ({ row }) => <LastRotated server={keyOf(row)} />,
            schedule: ({ row }) => <Schedule server={keyOf(row)} />,
            state: ({ row }) => <State server={keyOf(row)} />,
          }}
          actions={(row) => {
            const server = keyOf(row);
            return (
              <div className="flex items-center justify-end">
                <DropdownMenu modal={false}>
                  <DropdownMenuTrigger asChild>
                    <Button variant="ghost" className="h-8 w-8 p-0">
                      <span className="sr-only">Open menu</span>
                      <MoreVerticalIcon />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end">
                    {server.can_view && (
                      <DropdownMenuItem asChild>
                        <Link href={`/servers/${server.id}`}>Open server</Link>
                      </DropdownMenuItem>
                    )}
                    <DropdownMenuItem onSelect={() => rotate([server])}>Rotate key</DropdownMenuItem>
                    <DropdownMenuItem onSelect={() => dialog.serverKeySchedule.open({ servers: [server], sharedKeyServers, onSuccess: clear })}>
                      Set schedule
                    </DropdownMenuItem>
                    {server.has_previous_key && !server.removal_blocked && (
                      <DropdownMenuItem onSelect={() => removePrevious([server.id], server.name)}>Remove previous key</DropdownMenuItem>
                    )}
                    {server.state === 'Held' && (
                      <DropdownMenuItem onSelect={() => dialog.serverKeyHeld.open({ server, onSuccess: clear })}>Review</DropdownMenuItem>
                    )}
                  </DropdownMenuContent>
                </DropdownMenu>
              </div>
            );
          }}
        />
      </Container>
    </AdminLayout>
  );
}
