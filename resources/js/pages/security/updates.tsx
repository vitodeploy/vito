import { Head, Link, router, usePage } from '@inertiajs/react';
import { MouseEvent, ReactNode, useCallback, useState } from 'react';
import moment from 'moment';
import { Server } from '@/types/server';
import { AptKeyWarning, AutoUpdateState, UpdatePackage } from '@/types/security';
import ServerLayout from '@/layouts/server/layout';
import HeaderContainer from '@/components/header-container';
import Heading from '@/components/heading';
import Container from '@/components/container';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Pagination, PaginationContent, PaginationItem, PaginationLink, PaginationNext, PaginationPrevious } from '@/components/ui/pagination';
import { useDialog } from '@/hooks/use-dialog';
import { canUpdate, updateConfirmation } from '@/lib/server-update';
import { useSocketListener } from '@/hooks/use-socket-events';
import { toast } from 'sonner';
import { InfoIcon, LoaderCircleIcon, MoreVerticalIcon, RefreshCwIcon, TriangleAlertIcon } from 'lucide-react';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';

function PackagesCard({
  title,
  description,
  packages,
  empty,
  action,
  renderStatus,
  renderAction,
  perPage,
}: {
  title: string;
  description: string;
  packages: UpdatePackage[];
  empty: string;
  action?: ReactNode;
  renderStatus?: (pkg: UpdatePackage) => ReactNode;
  renderAction?: (pkg: UpdatePackage) => ReactNode;
  perPage?: number;
}) {
  const [page, setPage] = useState(1);
  const pages = perPage ? Math.max(Math.ceil(packages.length / perPage), 1) : 1;
  const current = Math.min(page, pages);
  const visible = perPage ? packages.slice((current - 1) * perPage, current * perPage) : packages;

  const goTo = (target: number) => (event: MouseEvent<HTMLAnchorElement>) => {
    event.preventDefault();
    setPage(target);
  };

  return (
    <Card>
      <CardHeader>
        <div className="flex items-center justify-between gap-2">
          <div className="space-y-1.5">
            <CardTitle>{title}</CardTitle>
            <CardDescription>{description}</CardDescription>
          </div>
          {action}
        </div>
      </CardHeader>
      <CardContent className="p-4">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Package</TableHead>
              <TableHead>Current</TableHead>
              <TableHead>Candidate</TableHead>
              <TableHead>Type</TableHead>
              {renderStatus && <TableHead>Status</TableHead>}
              {renderAction && (
                <TableHead>
                  <span className="sr-only">Actions</span>
                </TableHead>
              )}
            </TableRow>
          </TableHeader>
          <TableBody>
            {packages.length === 0 ? (
              <TableRow>
                <TableCell colSpan={4 + (renderStatus ? 1 : 0) + (renderAction ? 1 : 0)} className="text-muted-foreground py-2">
                  {empty}
                </TableCell>
              </TableRow>
            ) : (
              visible.map((pkg) => (
                <TableRow key={pkg.name}>
                  <TableCell className="py-2">
                    <div className="flex flex-col gap-0.5">
                      <span>{pkg.name}</span>
                      {pkg.skipped_reason && <span className="text-warning text-xs">Skipped in an earlier update run: {pkg.skipped_reason}</span>}
                    </div>
                  </TableCell>
                  <TableCell className="py-2">{pkg.current}</TableCell>
                  <TableCell className="py-2">{pkg.candidate}</TableCell>
                  <TableCell className="py-2">
                    <Badge variant={pkg.security ? 'danger' : 'gray'}>{pkg.security ? 'security' : 'regular'}</Badge>
                  </TableCell>
                  {renderStatus && <TableCell className="py-2">{renderStatus(pkg)}</TableCell>}
                  {renderAction && <TableCell className="py-2 text-right">{renderAction(pkg)}</TableCell>}
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
        {pages > 1 && (
          <Pagination className="pt-4">
            <PaginationContent>
              <PaginationItem>
                <PaginationPrevious
                  href="#"
                  onClick={goTo(Math.max(current - 1, 1))}
                  aria-disabled={current === 1}
                  className={current === 1 ? 'pointer-events-none opacity-50' : undefined}
                />
              </PaginationItem>
              {Array.from({ length: pages }, (_, index) => index + 1).map((number) => (
                <PaginationItem key={number}>
                  <PaginationLink href="#" isActive={number === current} onClick={goTo(number)}>
                    {number}
                  </PaginationLink>
                </PaginationItem>
              ))}
              <PaginationItem>
                <PaginationNext
                  href="#"
                  onClick={goTo(Math.min(current + 1, pages))}
                  aria-disabled={current === pages}
                  className={current === pages ? 'pointer-events-none opacity-50' : undefined}
                />
              </PaginationItem>
            </PaginationContent>
          </Pagination>
        )}
      </CardContent>
    </Card>
  );
}

function AutoUpdateBanner({ serverId, autoUpdate, editable }: { serverId: number; autoUpdate: AutoUpdateState; editable: boolean }) {
  const settingsUrl = `/servers/${serverId}/security#automatic-updates`;

  if (!autoUpdate.enabled) {
    return (
      <div className="border-warning/40 bg-warning/5 flex items-center gap-4 rounded-lg border px-4 py-3">
        <TriangleAlertIcon className="text-warning h-4 w-4 shrink-0" />
        <div className="min-w-0 flex-1 text-sm">
          <p className="font-medium">Automatic updates are off</p>
          <p className="text-muted-foreground mt-0.5">
            Regular updates, approved held-back upgrades and approved kernel updates are only applied when someone runs Update manually.
          </p>
        </div>
        {editable && (
          <Button variant="outline" size="sm" asChild>
            <Link href={settingsUrl}>Enable automatic updates</Link>
          </Button>
        )}
      </div>
    );
  }

  const nextRun = autoUpdate.next_run_at ? moment.parseZone(autoUpdate.next_run_at) : null;

  return (
    <div className="border-info/40 bg-info/5 flex items-center gap-4 rounded-lg border px-4 py-3">
      <InfoIcon className="text-info h-4 w-4 shrink-0" />
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-medium">
          {nextRun
            ? `Automatic updates run next ${nextRun.format('ddd D MMM, HH:mm')} ${autoUpdate.timezone ?? ''} (${nextRun.fromNow()})`
            : 'Automatic updates are on'}
        </p>
        <p className="text-muted-foreground mt-0.5">
          Each run applies regular updates plus any approved held-back upgrades and approved kernel updates. Approved kernel updates restart the
          server after the run.
        </p>
      </div>
      {editable && (
        <Button variant="outline" size="sm" asChild>
          <Link href={settingsUrl}>Change schedule</Link>
        </Button>
      )}
    </div>
  );
}

function RepositoryErrorsBanner({ serverId, errors }: { serverId: number; errors: string[] }) {
  return (
    <div className="border-warning/40 bg-warning/5 flex items-center gap-4 rounded-lg border px-4 py-3">
      <TriangleAlertIcon className="text-warning h-4 w-4 shrink-0" />
      <div className="min-w-0 flex-1 text-sm">
        <p className="font-medium">Some repositories failed during the last check or update</p>
        {errors.slice(0, 3).map((line) => (
          <p key={line} className="text-muted-foreground mt-0.5 font-mono text-xs break-all">
            {line}
          </p>
        ))}
      </div>
      <Button variant="outline" size="sm" asChild>
        <Link href={`/servers/${serverId}/security/repositories`}>Manage repositories</Link>
      </Button>
    </div>
  );
}

function KeyExpiryBanner({ serverId, warnings }: { serverId: number; warnings: AptKeyWarning[] }) {
  return (
    <div className="border-warning/40 bg-warning/5 flex items-center gap-4 rounded-lg border px-4 py-3">
      <TriangleAlertIcon className="text-warning h-4 w-4 shrink-0" />
      <div className="min-w-0 flex-1 text-sm">
        {warnings.map((warning) => (
          <p key={`${warning.label}:${warning.uri}`} className="font-medium">
            Signing key for {warning.label}{' '}
            {warning.status === 'expired' ? 'expired' : `expires in ${warning.days} ${warning.days === 1 ? 'day' : 'days'}`}
            <span className="text-muted-foreground ml-1 font-mono text-xs font-normal break-all">{warning.uri}</span>
          </p>
        ))}
      </div>
      <Button variant="outline" size="sm" asChild>
        <Link href={`/servers/${serverId}/security/repositories`}>Manage repositories</Link>
      </Button>
    </div>
  );
}

export default function Updates() {
  const page = usePage<{
    server: Server;
    packages: UpdatePackage[];
    autoUpdate: AutoUpdateState;
    aptErrors: string[];
    aptKeyWarnings: AptKeyWarning[];
    can: { update: boolean };
  }>();
  const dialog = useDialog();
  const server = page.props.server;
  const serverId = server.id;
  const updating = server.status === 'updating';
  const [checking, setChecking] = useState(false);

  useSocketListener(
    useCallback(
      (event) => {
        const data = event.data;
        if (event.type === 'server.updated' && !!data && typeof data === 'object' && 'id' in data && data.id === serverId) {
          router.reload({ only: ['packages', 'server', 'autoUpdate', 'aptErrors', 'aptKeyWarnings'] });
        }
      },
      [serverId],
    ),
  );

  const check = () => {
    setChecking(true);
    router.post(`/servers/${serverId}/check-for-updates`, {}, { preserveScroll: true, onFinish: () => setChecking(false) });
  };

  const post = (url: string, data: Record<string, string | boolean | Record<string, string>>) =>
    router.post(url, data, {
      preserveScroll: true,
      onError: (errors) => {
        const first = Object.values(errors)[0];
        toast.error(typeof first === 'string' && first.length > 0 ? first : 'Could not update the approval.');
      },
    });

  const approve = (data: Record<string, string | boolean | Record<string, string>>) => post(`/servers/${serverId}/security/updates/approvals`, data);

  const byKind = (kind: UpdatePackage['kind']) => page.props.packages.filter((pkg) => pkg.kind === kind);
  const kernelPackages = byKind('kernel');
  const kernelApproved = server.kernel_updates_approved;
  const can = page.props.can;

  return (
    <ServerLayout>
      <Head title={`Updates - ${server.name}`} />

      <Container className="max-w-5xl">
        <HeaderContainer>
          <Heading
            title="Updates"
            description={server.last_update_check ? `Last checked ${moment(server.last_update_check).fromNow()}.` : 'Not checked yet.'}
          />
          {can.update && (
            <div className="flex items-center gap-2">
              <Button variant="outline" onClick={check} disabled={checking || updating} aria-label="Check for updates">
                {checking ? <LoaderCircleIcon className="animate-spin" /> : <RefreshCwIcon />}
                <span className="hidden lg:block">Check for updates</span>
              </Button>
              <Button onClick={() => dialog.confirm.open(updateConfirmation(server))} disabled={updating || !canUpdate(server)}>
                {updating && <LoaderCircleIcon className="animate-spin" />}
                {kernelApproved ? 'Update & restart' : 'Update'}
              </Button>
            </div>
          )}
        </HeaderContainer>

        <div className="flex flex-col gap-4">
          {page.props.aptErrors.length > 0 && <RepositoryErrorsBanner serverId={serverId} errors={page.props.aptErrors} />}
          {page.props.aptKeyWarnings.length > 0 && <KeyExpiryBanner serverId={serverId} warnings={page.props.aptKeyWarnings} />}
          <AutoUpdateBanner serverId={serverId} autoUpdate={page.props.autoUpdate} editable={can.update} />
          <PackagesCard
            title="Regular updates"
            description="Installed by the next update run."
            packages={byKind('regular')}
            empty="No regular updates available."
            perPage={10}
          />
          <PackagesCard
            title="Held-back upgrades"
            description="Skipped by a normal upgrade. Approve a package to install it in the next update run (approvals are cleared once the run starts), or ignore it until it becomes a regular update."
            packages={byKind('held_back')}
            action={
              can.update ? (
                <Button
                  variant="outline"
                  disabled={updating || !byKind('held_back').some((pkg) => !pkg.approved && !pkg.ignored)}
                  onClick={() =>
                    post(`/servers/${serverId}/security/updates/approve-pending`, {
                      candidates: Object.fromEntries(
                        byKind('held_back')
                          .filter((pkg) => !pkg.approved && !pkg.ignored)
                          .map((pkg) => [pkg.name, pkg.candidate]),
                      ),
                    })
                  }
                >
                  Approve all pending
                </Button>
              ) : undefined
            }
            empty="No held-back upgrades available."
            renderStatus={(pkg) =>
              pkg.approved ? (
                <Badge variant="success">approved</Badge>
              ) : pkg.ignored ? (
                <Badge variant="gray">ignored</Badge>
              ) : (
                <Badge variant="warning">pending</Badge>
              )
            }
            renderAction={
              can.update
                ? (pkg) => (
                    <div className="flex items-center justify-end">
                      <DropdownMenu modal={false}>
                        <DropdownMenuTrigger asChild>
                          <Button variant="ghost" className="h-8 w-8 p-0" disabled={updating}>
                            <span className="sr-only">Open menu</span>
                            <MoreVerticalIcon />
                          </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                          {pkg.approved && (
                            <DropdownMenuItem onSelect={() => approve({ package: pkg.name, candidate: pkg.candidate, approved: false })}>
                              Revoke approval
                            </DropdownMenuItem>
                          )}
                          {pkg.ignored && (
                            <DropdownMenuItem onSelect={() => approve({ package: pkg.name, candidate: pkg.candidate, ignored: false })}>
                              Unignore
                            </DropdownMenuItem>
                          )}
                          {!pkg.approved && (
                            <DropdownMenuItem onSelect={() => approve({ package: pkg.name, candidate: pkg.candidate, approved: true })}>
                              Approve
                            </DropdownMenuItem>
                          )}
                          {!pkg.ignored && (
                            <DropdownMenuItem onSelect={() => approve({ package: pkg.name, candidate: pkg.candidate, ignored: true })}>
                              Ignore
                            </DropdownMenuItem>
                          )}
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </div>
                  )
                : undefined
            }
          />
          <PackagesCard
            title="Kernel updates"
            description="Approved kernel updates are installed by the next update run, then the server restarts."
            packages={kernelPackages}
            empty="No kernel updates available."
            action={
              <div className="flex items-center gap-2">
                {kernelApproved && <Badge variant="success">approved</Badge>}
                {can.update && (
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={updating || (!kernelApproved && kernelPackages.length === 0)}
                    onClick={() =>
                      approve(
                        kernelApproved
                          ? { kernel: true, approved: false }
                          : { kernel: true, approved: true, candidates: Object.fromEntries(kernelPackages.map((pkg) => [pkg.name, pkg.candidate])) },
                      )
                    }
                  >
                    {kernelApproved ? 'Revoke' : 'Approve'}
                  </Button>
                )}
              </div>
            }
          />
        </div>
      </Container>
    </ServerLayout>
  );
}
