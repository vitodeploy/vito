import { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import moment from 'moment';
import { type BannerItem, WarningsBlock } from '@/components/banners';
import { Button } from '@/components/ui/button';
import { ServerKey } from '@/types/server-key';

function sentence(text: string | null): string {
  if (!text) return '';

  return /[.!?]$/.test(text) ? `${text} ` : `${text}. `;
}

export default function Attention({
  servers,
  onReview,
  onRetry,
  onRotate,
  onRemovePrevious,
}: {
  servers: ServerKey[];
  onReview: (server: ServerKey) => void;
  onRetry: (server: ServerKey) => void;
  onRotate: (server: ServerKey) => void;
  onRemovePrevious: (server: ServerKey) => void;
}) {
  const button = (label: string, onClick: () => void): ReactNode => (
    <Button variant="outline" size="sm" onClick={onClick}>
      {label}
    </Button>
  );

  const openServer = (server: ServerKey): ReactNode =>
    server.can_view && (
      <Button variant="outline" size="sm" asChild>
        <Link href={`/servers/${server.id}`}>Open server</Link>
      </Button>
    );

  const describe = (server: ServerKey): Omit<BannerItem, 'key'> => {
    switch (server.state) {
      case 'Held':
        return {
          title: `${server.name} is held`,
          description: `${sentence(server.held_reason)}Check which machine is yours before you rotate its key.`,
          action: button('Review', () => onReview(server)),
        };
      case 'Failed, tries again':
        return {
          title: `The rotation of ${server.name} failed`,
          description: `${sentence(server.error)}Vito tries again every hour.`,
          action: button('Try again', () => onRetry(server)),
        };
      case 'Offline':
        return {
          title: `${server.name} is offline`,
          description: `${sentence(server.error)}Vito rotates its key as soon as it can reach the server.`,
          action: openServer(server),
        };
      case 'Installation failed':
        return {
          title: `The installation of ${server.name} failed`,
          description: 'Vito never rotates the key of this server. Delete the server.',
          action: openServer(server),
        };
      default:
        if (
          !server.error &&
          !server.removal_blocked &&
          server.skip_reason === 'offline' &&
          server.remove_previous_at &&
          !moment(server.remove_previous_at).isAfter()
        ) {
          return {
            title: `${server.name} is offline`,
            description: 'Vito removes its previous key as soon as it can reach the server.',
            action: openServer(server),
          };
        }

        if (server.removal_blocked) {
          return {
            title: `${server.name} still accepts its previous key`,
            description: `${sentence(server.error ?? 'Vito cannot remove it because of a problem with the SSH key files of this server')}Rotate the key of ${server.name} again to fix this.`,
            action: server.skip_reason === 'offline' ? openServer(server) : button('Rotate key', () => onRotate(server)),
          };
        }

        return {
          title: `${server.name} still accepts its previous key`,
          description: server.error
            ? `${sentence(server.error)}The previous key still opens ${server.name}.`
            : `The previous key opens ${server.name} until you remove it. Download a new Vito backup first.`,
          action: server.skip_reason === 'offline' ? openServer(server) : button('Remove previous key', () => onRemovePrevious(server)),
        };
    }
  };

  return (
    <WarningsBlock
      items={servers.map((server) => ({ key: String(server.id), ...describe(server) }))}
      summaryLabel={(count) => `${count} servers need your attention`}
    />
  );
}
