import { Server } from '@/types/server';
import { ConfirmationDialogProps } from '@/components/dialogs/confirmation-dialog';

export function installableUpdates(server: Server): number {
  const warning = (server.warnings ?? []).find((w) => w.key === 'updates_available');

  return warning && 'count' in warning ? warning.count : 0;
}

export function heldBackAwaitingApproval(server: Server): number {
  const warning = (server.warnings ?? []).find((w) => w.key === 'held_back_awaiting_approval');

  return warning && 'count' in warning ? warning.count : 0;
}

export function canUpdate(server: Server): boolean {
  return installableUpdates(server) > 0 || server.kernel_updates_approved;
}

export function updateConfirmation(server: Server): Omit<ConfirmationDialogProps, 'open' | 'onOpenChange'> {
  const count = installableUpdates(server);
  const packages = count > 0 ? `${count} pending OS package ${count === 1 ? 'update' : 'updates'}` : null;

  if (server.kernel_updates_approved) {
    return {
      title: `Update & restart ${server.name}?`,
      description: `${packages ? `Apply ${packages} and install` : 'Install'} the approved kernel updates on this server? The server will restart after the update finishes, so it will be unavailable for a minute or two and connections in flight will be dropped.`,
      variant: 'destructive',
      confirmLabel: 'Update & restart',
      method: 'post',
      url: `/servers/${server.id}/update`,
      data: { kernel_approved: true },
    };
  }

  return {
    title: `Update ${server.name}?`,
    description: `Apply ${packages ?? 'the pending OS package updates'} to this server? The upgrade can take several minutes and may briefly restart affected services. A server restart may be required afterwards.`,
    variant: 'destructive',
    confirmLabel: 'Update',
    method: 'post',
    url: `/servers/${server.id}/update`,
    data: { kernel_approved: false },
  };
}
