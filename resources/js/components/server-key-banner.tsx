import { usePage } from '@inertiajs/react';
import { SharedData } from '@/types';
import { WarningsBlock } from '@/components/banners';
import Container from '@/components/container';

export default function ServerKeyBanner() {
  const count = usePage<SharedData>().props.servers_needing_key_attention ?? 0;

  if (count === 0) return null;

  return (
    <Container className="max-w-5xl pb-0">
      <WarningsBlock
        items={[
          {
            key: 'server-key-rotation',
            title: `The SSH key rotation of ${count} custom ${count === 1 ? 'server' : 'servers'} needs your attention`,
            description: (
              <>
                Run <code className="bg-muted rounded px-1 py-0.5 font-mono text-xs">php artisan servers:rotate-keys</code> on your Vito instance to
                see what is left to do.
              </>
            ),
          },
        ]}
      />
    </Container>
  );
}
