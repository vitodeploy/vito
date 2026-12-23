import { Head, router, usePage } from '@inertiajs/react';
import { MouseEvent, useCallback, useState } from 'react';
import moment from 'moment';
import { Server } from '@/types/server';
import { AptRepositoriesState, AptRepository, AptSourceMigration } from '@/types/security';
import ServerLayout from '@/layouts/server/layout';
import HeaderContainer from '@/components/header-container';
import Heading from '@/components/heading';
import Container from '@/components/container';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Pagination, PaginationContent, PaginationItem, PaginationLink, PaginationNext, PaginationPrevious } from '@/components/ui/pagination';
import { useDialog } from '@/hooks/use-dialog';
import { useSocketListener } from '@/hooks/use-socket-events';
import { toast } from 'sonner';
import { LoaderCircleIcon, MoreVerticalIcon, PlusIcon, RefreshCwIcon, TriangleAlertIcon } from 'lucide-react';

function distroName(server: Server): string {
  return server.os.startsWith('debian') ? 'Debian' : 'Ubuntu';
}

function ownerWarning(repository: AptRepository, server: Server): string {
  if (repository.owner.kind === 'system') {
    return ` This is a base ${distroName(server)} repository. Changing it can stop security updates and break package installs.`;
  }

  if (repository.owner.kind === 'service') {
    const label = repository.owner.label ?? 'a service';
    return ` This repository is used by ${label}, installed by Vito. Changing it can break installing or updating ${label}.`;
  }

  return '';
}

function packageImpact(repository: AptRepository): string {
  const count = repository.installed_packages ?? 0;
  if (!repository.enabled || count === 0) {
    return '';
  }

  return ` ${count} installed ${count === 1 ? 'package comes' : 'packages come'} from this repository and will stop receiving updates.`;
}

function repositoryTitle(repository: AptRepository, server: Server): string | null {
  if (repository.owner.kind === 'service') {
    return repository.owner.label;
  }

  if (repository.owner.kind === 'system' && repository.owner.distro) {
    const security = repository.suites.length > 0 && repository.suites.every((suite) => suite.endsWith('-security'));
    return `${distroName(server)} ${security ? 'security' : 'archive'}`;
  }

  return null;
}

function compactSuites(suites: string[]): string {
  const [first, ...rest] = suites;
  if (first === undefined) {
    return '';
  }

  return [first, ...rest.map((suite) => (suite.startsWith(`${first}-`) ? suite.slice(first.length) : suite))].join(', ');
}

type Problem = { kind: 'failing' | 'key' | 'outdated'; text: string };

const KEY_PROBLEMS: AptRepository['key']['status'][] = ['expired', 'missing', 'expiring'];

function keyProblem(repository: AptRepository): string {
  const { status, days } = repository.key;
  if (status === 'expiring') {
    return `Signing key expires in ${days} ${days === 1 ? 'day' : 'days'}`;
  }

  return status === 'expired' ? 'Signing key expired' : 'Signing key missing';
}

function problems(repository: AptRepository, checked: boolean): Problem[] {
  const list: Problem[] = [];

  if (repository.enabled && checked && repository.errors.length > 0 && repository.key_error !== 'expired' && repository.key_error !== 'missing') {
    list.push({ kind: 'failing', text: repository.errors[0] });
  }

  if (repository.enabled && KEY_PROBLEMS.includes(repository.key.status)) {
    list.push({ kind: 'key', text: keyProblem(repository) });
  }

  if (repository.outdated.length > 0) {
    list.push({ kind: 'outdated', text: repository.outdated.join(' ') });
  }

  return list;
}

function OwnerBadge({ repository }: { repository: AptRepository }) {
  if (repository.owner.kind === 'system') {
    return <Badge variant="gray">System</Badge>;
  }

  if (repository.owner.kind === 'service') {
    return <Badge variant="info">Vito service</Badge>;
  }

  if (repository.owner.kind === 'custom') {
    return <Badge variant="default">Added in Vito</Badge>;
  }

  return <Badge variant="outline">Other</Badge>;
}

function StatusBadge({ repository, checked }: { repository: AptRepository; checked: boolean }) {
  const { key_error, errors, enabled, key } = repository;

  if (key_error === 'expired' || key_error === 'missing') {
    return <Badge variant="danger">{key_error === 'expired' ? 'Key expired' : 'Key missing'}</Badge>;
  }

  if (enabled && checked && errors.length > 0) {
    return (
      <>
        <Badge variant="danger">{key_error === 'invalid' ? 'Key invalid' : 'Failing'}</Badge>
        <span className="text-destructive line-clamp-2 text-xs break-all">{errors[0]}</span>
      </>
    );
  }

  if (enabled && (key.status === 'expired' || key.status === 'missing')) {
    return <Badge variant="danger">{key.status === 'expired' ? 'Key expired' : 'Key missing'}</Badge>;
  }

  if (enabled && key.status === 'expiring') {
    return (
      <Badge variant="warning">
        Key expires in {key.days} {key.days === 1 ? 'day' : 'days'}
      </Badge>
    );
  }

  if (!enabled) {
    return <Badge variant="gray">Disabled</Badge>;
  }

  return <span className="text-muted-foreground">{checked ? 'OK' : 'Not checked'}</span>;
}

function StatusCell({
  repository,
  checked,
  busy,
  editable,
  onRefreshKey,
}: {
  repository: AptRepository;
  checked: boolean;
  busy: boolean;
  editable: boolean;
  onRefreshKey: () => void;
}) {
  const title = [
    ...(repository.enabled ? repository.errors : []),
    ...(repository.key.expires_at ? [`Key expires ${moment(repository.key.expires_at).format('YYYY-MM-DD')}`] : []),
    ...(repository.enabled && !checked ? ['Health not checked'] : []),
  ].join('\n');

  return (
    <div className="flex flex-col items-start gap-1" title={title || undefined}>
      <StatusBadge repository={repository} checked={checked} />
      {editable && repository.enabled && repository.refreshable && KEY_PROBLEMS.includes(repository.key.status) && (
        <Button size="sm" variant="outline" onClick={onRefreshKey} disabled={busy}>
          Refresh key
        </Button>
      )}
    </div>
  );
}

const MIGRATION_PER_PAGE = 50;

function MigrationCard({
  migration,
  busy,
  editable,
  onApply,
  onDismiss,
}: {
  migration: AptSourceMigration;
  busy: boolean;
  editable: boolean;
  onApply: () => void;
  onDismiss: () => void;
}) {
  const [page, setPage] = useState(1);
  const pages = Math.max(Math.ceil(migration.packages.length / MIGRATION_PER_PAGE), 1);
  const current = Math.min(page, pages);
  const visible = migration.packages.slice((current - 1) * MIGRATION_PER_PAGE, current * MIGRATION_PER_PAGE);
  const errors = [
    ...(migration.message ? [migration.message] : []),
    ...migration.target_errors,
    ...(migration.nolist ? ['Vito could not read the package list of the current source. Run a repository check and try again.'] : []),
    ...(migration.simulation.ok ? [] : ['apt could not resolve the installed packages from the new source.', ...migration.simulation.errors]),
  ];

  const goTo = (target: number) => (event: MouseEvent<HTMLAnchorElement>) => {
    event.preventDefault();
    setPage(target);
  };

  return (
    <Card>
      <CardHeader>
        <div className="flex items-center justify-between gap-2">
          <div className="space-y-1.5">
            <CardTitle>
              Update {migration.label} source: {migration.from} → {migration.to}
            </CardTitle>
            <CardDescription>
              {migration.outcome === 'restore_failed'
                ? 'The update failed and Vito could not restore the previous apt files. Restore the files from the backup below, then dismiss this message.'
                : migration.outcome
                  ? 'The update failed. Fix the problems below and run the check again.'
                  : migration.result === 'ready'
                    ? `Every installed package from the current source is available from the new one. Checked ${moment(migration.checked_at).fromNow()}.`
                    : 'The source cannot be updated yet. Fix the problems below and run the check again.'}
            </CardDescription>
          </div>
          {editable && (
            <div className="flex items-center gap-2">
              <Button variant="outline" onClick={onDismiss} disabled={busy}>
                Dismiss
              </Button>
              <Button onClick={onApply} disabled={busy || migration.result !== 'ready'}>
                Apply
              </Button>
            </div>
          )}
        </div>
      </CardHeader>
      <CardContent className="flex flex-col gap-4 p-4">
        {errors.length > 0 && (
          <Alert variant="destructive">
            <TriangleAlertIcon />
            <AlertTitle>{migration.outcome ? 'Update failed' : 'Blocked'}</AlertTitle>
            <AlertDescription>
              {errors.map((line) => (
                <p key={line} className="font-mono text-xs break-all">
                  {line}
                </p>
              ))}
            </AlertDescription>
          </Alert>
        )}
        {migration.warnings.length > 0 && (
          <div className="border-warning/40 bg-warning/5 flex items-start gap-4 rounded-lg border px-4 py-3">
            <TriangleAlertIcon className="text-warning mt-0.5 h-4 w-4 shrink-0" />
            <div className="min-w-0 flex-1 text-sm">
              <p className="font-medium">These packages stay at their installed version and get no updates until the new source catches up</p>
              {migration.warnings.map((line) => (
                <p key={line} className="text-muted-foreground mt-0.5 text-xs break-all">
                  {line}
                </p>
              ))}
            </div>
          </div>
        )}
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Package</TableHead>
              <TableHead>Installed</TableHead>
              <TableHead>Available</TableHead>
              <TableHead>Status</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {migration.packages.length === 0 ? (
              <TableRow>
                <TableCell colSpan={4} className="text-muted-foreground py-2">
                  No installed packages come from the current source.
                </TableCell>
              </TableRow>
            ) : (
              visible.map((pkg) => (
                <TableRow key={pkg.name}>
                  <TableCell className="py-2">{pkg.name}</TableCell>
                  <TableCell className="py-2">{pkg.installed}</TableCell>
                  <TableCell className="py-2">{pkg.available ?? '—'}</TableCell>
                  <TableCell className="py-2">
                    <Badge variant={pkg.status === 'missing' ? 'danger' : pkg.status === 'older' ? 'warning' : 'success'}>{pkg.status}</Badge>
                  </TableCell>
                </TableRow>
              ))
            )}
          </TableBody>
        </Table>
        {pages > 1 && (
          <Pagination>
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

export default function Repositories() {
  const page = usePage<{ server: Server; can: { manage: boolean } } & AptRepositoriesState>();
  const dialog = useDialog();
  const { server, repositories, updating, error, status, general_errors, checked_at, health_checked, files, ppa_supported, migration } = page.props;
  const serverId = server.id;
  const [submitting, setSubmitting] = useState(false);
  const [openMenu, setOpenMenu] = useState<string | null>(null);
  const busy = updating || submitting;
  const checked = !!checked_at && health_checked;
  const editable = page.props.can.manage;

  useSocketListener(
    useCallback(
      (event) => {
        const data = event.data;
        const isObject = !!data && typeof data === 'object' && !Array.isArray(data);
        const forServer =
          (event.type === 'security.updated' && isObject && (data as { server_id?: number }).server_id === serverId) ||
          (event.type === 'server.updated' && isObject && (data as { id?: number }).id === serverId);
        if (forServer) {
          router.reload({
            only: [
              'repositories',
              'status',
              'status_color',
              'updating',
              'error',
              'general_errors',
              'checked_at',
              'health_checked',
              'files',
              'migration',
            ],
          });
        }
      },
      [serverId],
    ),
  );

  const check = () => {
    setSubmitting(true);
    router.post(
      `/servers/${serverId}/check-for-updates`,
      {},
      {
        preserveScroll: true,
        onError: (errors) => {
          const first = Object.values(errors)[0];
          toast.error(typeof first === 'string' && first.length > 0 ? first : 'Could not check the repositories.');
        },
        onFinish: () => setSubmitting(false),
      },
    );
  };

  const identity = (repository: AptRepository) => ({
    file: repository.file,
    line: repository.line,
    uri: repository.uris[0],
    hash: files[repository.file] ?? '',
  });

  const toggle = (repository: AptRepository) =>
    dialog.confirm.open({
      title: `${repository.enabled ? 'Disable' : 'Enable'} repository`,
      description: `${repository.enabled ? 'Disable' : 'Enable'} ${repository.uris[0]} in ${repository.file}?${ownerWarning(repository, server)}${packageImpact(repository)}`,
      confirmLabel: repository.enabled ? 'Disable' : 'Enable',
      method: 'post',
      url: `/servers/${serverId}/security/repositories/toggle`,
      data: { ...identity(repository), enabled: !repository.enabled },
    });

  const remove = (repository: AptRepository) =>
    dialog.confirm.open({
      title: 'Remove repository',
      description: `Remove ${repository.uris[0]} from ${repository.file}? This cannot be undone.${ownerWarning(repository, server)}${packageImpact(repository)}`,
      confirmLabel: 'Remove',
      variant: 'destructive',
      method: 'post',
      url: `/servers/${serverId}/security/repositories/remove`,
      data: identity(repository),
    });

  const refreshKey = (repository: AptRepository) =>
    dialog.confirm.open({
      title: 'Refresh key',
      description: `Download the signing key for ${repository.owner.label ?? repository.uris[0]} again and check its fingerprint. The repository list is refreshed afterwards.`,
      confirmLabel: 'Refresh key',
      method: 'post',
      url: `/servers/${serverId}/security/repositories/refresh-key`,
      data: identity(repository),
    });

  const updateSource = (repository: AptRepository) =>
    dialog.confirm.open({
      title: 'Update source',
      description: `${repository.outdated.join(' ')} Vito first checks that every installed package from ${repository.uris[0]} is available from the new source. Nothing is changed yet.`,
      confirmLabel: 'Run check',
      method: 'post',
      url: `/servers/${serverId}/security/repositories/migrate/check`,
      data: identity(repository),
    });

  const applyMigration = (current: AptSourceMigration) =>
    dialog.confirm.open({
      title: 'Apply source update',
      description: 'Switch the source. No packages are installed or upgraded; the previous source is restored automatically if the switch fails.',
      confirmLabel: 'Apply',
      method: 'post',
      url: `/servers/${serverId}/security/repositories/migrate`,
      data: { file: current.file, line: current.line, uri: current.uri, hash: current.hash },
    });

  const rowKey = (repository: AptRepository) => `${repository.file}:${repository.line}`;

  const showActions = (repository: AptRepository) => {
    document.getElementById(`repository-${rowKey(repository)}`)?.scrollIntoView({ block: 'center' });
    setOpenMenu(rowKey(repository));
  };

  const attention = repositories.flatMap((repository) => problems(repository, checked).map((problem) => ({ repository, problem })));

  const dismissMigration = () =>
    dialog.confirm.open({
      title: 'Dismiss source check',
      description: 'Dismiss the result of this check? The source stays as it is.',
      confirmLabel: 'Dismiss',
      method: 'delete',
      url: `/servers/${serverId}/security/repositories/migration`,
    });

  return (
    <ServerLayout>
      <Head title={`Repositories - ${server.name}`} />

      <Container className="max-w-5xl">
        <HeaderContainer>
          <Heading
            title="Repositories"
            description={
              checked_at ? `Last checked ${moment(checked_at).fromNow()}.` : 'Not checked yet. Run a check to list the repositories and their health.'
            }
          />
          {editable && (
            <div className="flex items-center gap-2">
              <Button variant="outline" onClick={check} disabled={busy} aria-label="Check for updates">
                {busy ? <LoaderCircleIcon className="animate-spin" /> : <RefreshCwIcon />}
                <span className="hidden lg:block">Check for updates</span>
              </Button>
              <Button
                onClick={() => dialog.aptRepositoryForm.open({ serverId, ppaSupported: ppa_supported })}
                disabled={busy}
                aria-label="Add repository"
              >
                <PlusIcon />
                <span className="hidden lg:block">Add repository</span>
              </Button>
            </div>
          )}
        </HeaderContainer>

        <div className="flex flex-col gap-4">
          {(status === 'failed' || error) && (
            <Alert variant="destructive">
              <TriangleAlertIcon />
              <AlertTitle>{status === 'failed' ? 'The last repository operation failed' : 'Last repository operation'}</AlertTitle>
              <AlertDescription>{error ?? 'See the server logs for details.'}</AlertDescription>
            </Alert>
          )}
          {general_errors.length > 0 && (
            <div className="border-warning/40 bg-warning/5 flex items-start gap-4 rounded-lg border px-4 py-3">
              <TriangleAlertIcon className="text-warning mt-0.5 h-4 w-4 shrink-0" />
              <div className="min-w-0 flex-1 text-sm">
                <p className="font-medium">apt reported errors not linked to a repository</p>
                {general_errors.map((line) => (
                  <p key={line} className="text-muted-foreground mt-0.5 font-mono text-xs break-all">
                    {line}
                  </p>
                ))}
              </div>
            </div>
          )}
          {attention.length > 0 && (
            <div className="border-warning/40 bg-warning/5 flex items-start gap-4 rounded-lg border px-4 py-3">
              <TriangleAlertIcon className="text-warning mt-0.5 h-4 w-4 shrink-0" />
              <div className="flex min-w-0 flex-1 flex-col gap-2 text-sm">
                <p className="font-medium">Needs attention</p>
                {attention.map(({ repository, problem }) => (
                  <div key={`${rowKey(repository)}:${problem.kind}`} className="flex items-center justify-between gap-4">
                    <p className="text-muted-foreground min-w-0 text-xs break-all">
                      <span className="text-foreground font-medium">{repositoryTitle(repository, server) ?? repository.uris[0]}</span>: {problem.text}
                    </p>
                    {!editable ? null : problem.kind === 'key' && repository.refreshable ? (
                      <Button size="sm" variant="outline" onClick={() => refreshKey(repository)} disabled={busy}>
                        Refresh key
                      </Button>
                    ) : problem.kind === 'outdated' ? (
                      <Button size="sm" variant="outline" onClick={() => updateSource(repository)} disabled={busy}>
                        Update source
                      </Button>
                    ) : (
                      <Button size="sm" variant="outline" onClick={() => showActions(repository)} disabled={busy}>
                        Show actions
                      </Button>
                    )}
                  </div>
                ))}
              </div>
            </div>
          )}
          {migration && (
            <MigrationCard
              migration={migration}
              busy={busy}
              editable={editable}
              onApply={() => applyMigration(migration)}
              onDismiss={dismissMigration}
            />
          )}
          <Card>
            <CardHeader>
              <CardTitle>APT repositories</CardTitle>
              <CardDescription>Package sources configured on this server, from /etc/apt/sources.list and /etc/apt/sources.list.d.</CardDescription>
            </CardHeader>
            <CardContent className="p-4">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Repository</TableHead>
                    <TableHead>File</TableHead>
                    <TableHead>Owner</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className="text-right">Packages</TableHead>
                    <TableHead>
                      <span className="sr-only">Actions</span>
                    </TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {repositories.length === 0 ? (
                    <TableRow>
                      <TableCell colSpan={6} className="text-muted-foreground py-2">
                        {checked_at ? 'No repositories found.' : 'Run a check to list the repositories.'}
                      </TableCell>
                    </TableRow>
                  ) : (
                    repositories.map((repository) => {
                      const title = repositoryTitle(repository, server);

                      return (
                        <TableRow
                          key={rowKey(repository)}
                          id={`repository-${rowKey(repository)}`}
                          className={repository.enabled ? undefined : 'opacity-60'}
                        >
                          <TableCell className="py-2 whitespace-normal">
                            <div className="flex flex-col gap-1">
                              {title !== null ? (
                                <>
                                  <span className="flex items-center gap-2 font-medium">
                                    {title}
                                    {repository.types.includes('deb-src') && (
                                      <Badge variant="outline" title={repository.types.join(', ')}>
                                        source
                                      </Badge>
                                    )}
                                  </span>
                                  {repository.uris.map((uri) => (
                                    <span key={uri} className="text-muted-foreground text-xs break-all">
                                      {uri}
                                    </span>
                                  ))}
                                </>
                              ) : (
                                repository.uris.map((uri, index) => (
                                  <span key={uri} className="flex items-center gap-2 font-medium break-all">
                                    {uri}
                                    {index === 0 && repository.types.includes('deb-src') && (
                                      <Badge variant="outline" title={repository.types.join(', ')}>
                                        source
                                      </Badge>
                                    )}
                                  </span>
                                ))
                              )}
                              <span className="text-muted-foreground text-xs">
                                {[compactSuites(repository.suites), repository.components.join(' '), repository.architectures.join(', ')]
                                  .filter(Boolean)
                                  .join(' · ')}
                              </span>
                            </div>
                          </TableCell>
                          <TableCell className="py-2" title={repository.file}>
                            {repository.file.split('/').pop()}
                          </TableCell>
                          <TableCell className="py-2">
                            <div className="flex flex-wrap items-center gap-1">
                              <OwnerBadge repository={repository} />
                              {repository.outdated.length > 0 && (
                                <>
                                  <Badge variant="warning" title={repository.outdated.join(' ')}>
                                    Outdated
                                  </Badge>
                                  {editable && (
                                    <Button size="sm" variant="outline" onClick={() => updateSource(repository)} disabled={busy}>
                                      Update source
                                    </Button>
                                  )}
                                </>
                              )}
                            </div>
                          </TableCell>
                          <TableCell className="py-2 whitespace-normal">
                            <StatusCell
                              repository={repository}
                              checked={checked}
                              busy={busy}
                              editable={editable}
                              onRefreshKey={() => refreshKey(repository)}
                            />
                          </TableCell>
                          <TableCell className="py-2 text-right tabular-nums" title="Installed packages this repository provides or updates">
                            {repository.installed_packages ?? '—'}
                          </TableCell>
                          <TableCell className="py-2 text-right">
                            {editable && (
                              <DropdownMenu
                                modal={false}
                                open={openMenu === rowKey(repository)}
                                onOpenChange={(open) => setOpenMenu(open ? rowKey(repository) : null)}
                              >
                                <DropdownMenuTrigger asChild>
                                  <Button variant="ghost" className="h-8 w-8 p-0" disabled={busy}>
                                    <span className="sr-only">Open menu</span>
                                    <MoreVerticalIcon />
                                  </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                  {repository.outdated.length > 0 && (
                                    <DropdownMenuItem onSelect={() => updateSource(repository)}>Update source</DropdownMenuItem>
                                  )}
                                  {repository.refreshable && <DropdownMenuItem onSelect={() => refreshKey(repository)}>Refresh key</DropdownMenuItem>}
                                  <DropdownMenuItem onSelect={() => toggle(repository)}>{repository.enabled ? 'Disable' : 'Enable'}</DropdownMenuItem>
                                  <DropdownMenuItem variant="destructive" onSelect={() => remove(repository)}>
                                    Remove
                                  </DropdownMenuItem>
                                </DropdownMenuContent>
                              </DropdownMenu>
                            )}
                          </TableCell>
                        </TableRow>
                      );
                    })
                  )}
                </TableBody>
              </Table>
            </CardContent>
          </Card>
        </div>
      </Container>
    </ServerLayout>
  );
}
