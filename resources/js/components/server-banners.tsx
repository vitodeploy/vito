import { Button } from '@/components/ui/button';
import { Server, ServerWarning } from '@/types/server';
import { BannerItem, WarningsBlock } from '@/components/banners';
import { useDialog } from '@/hooks/use-dialog';
import { router } from '@inertiajs/react';
import { updateConfirmation } from '@/lib/server-update';

export default function ServerBanners({ server }: { server: Server }) {
  const dialog = useDialog();
  const warnings: ServerWarning[] = server.warnings ?? [];
  const items: BannerItem[] = [];

  const rebootRequiredWarning = warnings.find((w) => w.key === 'reboot_required');
  const updatesWarning = warnings.find((w) => w.key === 'updates_available');
  const heldBackWarning = warnings.find((w) => w.key === 'held_back_awaiting_approval');
  const kernelUpdateWarning = warnings.find((w) => w.key === 'kernel_update_available');
  const repositoryWarning = warnings.find((w) => w.key === 'repository_problems');
  const updatesUrl = `/servers/${server.id}/security/updates`;

  if (rebootRequiredWarning) {
    items.push({
      key: 'reboot-required',
      title: 'Restart required',
      description: 'The kernel or a critical package has been updated. Restart the server to complete the upgrade.',
      action: (
        <Button
          variant="outline"
          size="sm"
          onClick={() =>
            dialog.confirm.open({
              title: `Restart ${server.name}?`,
              description:
                'Are you sure you want to restart this server? Sites and services hosted on this server will be unavailable while it restarts. Connections in flight will be dropped.',
              confirmLabel: 'Restart',
              method: 'post',
              url: `/servers/${server.id}/reboot`,
            })
          }
        >
          Restart
        </Button>
      ),
    });
  }

  if (updatesWarning) {
    const updatesCount = updatesWarning.count;
    items.push({
      key: 'package-updates',
      title: `${updatesCount} package ${updatesCount === 1 ? 'update' : 'updates'} available`,
      description: <>Install pending OS package updates to keep this server patched.</>,
      action: (
        <Button variant="outline" size="sm" onClick={() => dialog.confirm.open(updateConfirmation(server))}>
          {server.kernel_updates_approved ? <>Update &amp; restart</> : 'Update'}
        </Button>
      ),
    });
  }

  if (heldBackWarning) {
    const heldBackCount = heldBackWarning.count;
    items.push({
      key: 'held-back-updates',
      title: `${heldBackCount} held-back ${heldBackCount === 1 ? 'upgrade needs' : 'upgrades need'} approval`,
      description: <>A normal update skips these packages. Approve them to install them in the next update run.</>,
      action: (
        <Button variant="outline" size="sm" onClick={() => router.visit(updatesUrl)}>
          Review
        </Button>
      ),
    });
  }

  if (kernelUpdateWarning) {
    items.push(
      kernelUpdateWarning.approved
        ? {
            key: 'kernel-update',
            title: 'Kernel update approved',
            description: <>The server will restart after the next update run.</>,
            action: (
              <Button variant="outline" size="sm" onClick={() => dialog.confirm.open(updateConfirmation(server))}>
                Update &amp; restart
              </Button>
            ),
          }
        : {
            key: 'kernel-update',
            title: 'Kernel update needs approval',
            description: <>Approve the pending kernel updates to install them in the next update run, followed by a restart.</>,
            action: (
              <Button variant="outline" size="sm" onClick={() => router.visit(updatesUrl)}>
                Review
              </Button>
            ),
          },
    );
  }

  if (repositoryWarning) {
    const repositoryCount = repositoryWarning.count;
    items.push({
      key: 'repository-problems',
      title: `${repositoryCount} repository ${repositoryCount === 1 ? 'problem needs' : 'problems need'} attention`,
      description: <>A failing repository, signing key problem, outdated source or failed source update can stop this server from getting updates.</>,
      action: (
        <Button variant="outline" size="sm" onClick={() => router.visit(`/servers/${server.id}/security/repositories`)}>
          Review
        </Button>
      ),
    });
  }

  if (items.length === 0) return null;

  return (
    <div className="flex flex-col gap-3">
      <WarningsBlock items={items} summaryLabel={(count) => `${count} server warnings require your attention`} />
    </div>
  );
}
