import { Link, usePage } from '@inertiajs/react';
import { SharedData } from '@/types';
import { WarningsBlock } from '@/components/banners';
import Container from '@/components/container';
import { Button } from '@/components/ui/button';

export default function ServerKeyBanner() {
  const page = usePage<SharedData>();
  const count = page.props.servers_needing_key_attention ?? 0;

  if (count === 0 || page.url.startsWith('/admin/server-keys')) return null;

  return (
    <Container className="max-w-5xl pb-0">
      <WarningsBlock
        items={[
          {
            key: 'server-key-rotation',
            title: count === 1 ? 'The SSH key of 1 server needs your attention' : `The SSH keys of ${count} servers need your attention`,
            description: 'A rotation is held or failed, or a previous key is still on a server.',
            action: (
              <Button variant="outline" size="sm" asChild>
                <Link href="/admin/server-keys?filter=attention">Open Server Keys</Link>
              </Button>
            ),
          },
        ]}
      />
    </Container>
  );
}
