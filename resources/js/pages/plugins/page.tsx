import { Head, usePage } from '@inertiajs/react';
import { Server } from '@/types/server';
import ServerLayout from '@/layouts/server/layout';
import Layout from '@/layouts/app/layout';
import { visitPluginLink } from '@/lib/plugin-navigation';
import { type SyntheticEvent } from 'react';

type Page = {
  server?: Server;
  title: string;
  html: string;
};

function handleLinkClick(event: MouseEvent) {
  const link = (event.target as Element).closest<HTMLAnchorElement>('a[href]');

  if (!link?.protocol || link.hasAttribute('target') || link.hasAttribute('download') || link.getAttribute('href')?.startsWith('#')) {
    return;
  }

  if (link.protocol === 'javascript:') {
    link.target = '_self';
    return;
  }

  visitPluginLink(event, link.href);
}

export default function PluginPage() {
  const page = usePage<Page>();

  const handleLoad = (event: SyntheticEvent<HTMLIFrameElement>) => {
    event.currentTarget.contentDocument?.addEventListener('click', handleLinkClick);
  };

  const Comp = page.props.server ? ServerLayout : Layout;

  return (
    <Comp>
      <Head title={page.props.title} />

      <iframe
        data-plugin-page
        key={page.url}
        title={page.props.title}
        srcDoc={page.props.html}
        onLoad={handleLoad}
        className="min-h-96 w-full flex-1 scheme-light dark:scheme-dark"
      />
    </Comp>
  );
}
