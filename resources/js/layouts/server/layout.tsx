import { type NavItem } from '@/types';
import {
  ArchiveIcon,
  BoxIcon,
  ChartLineIcon,
  ClockIcon,
  CloudIcon,
  CloudUploadIcon,
  CogIcon,
  CommandIcon,
  DatabaseIcon,
  FlameIcon,
  GlobeIcon,
  HomeIcon,
  KeyIcon,
  ListEndIcon,
  ListIcon,
  LockIcon,
  LogsIcon,
  MousePointerClickIcon,
  NetworkIcon,
  PackageIcon,
  RocketIcon,
  Settings2Icon,
  ShieldIcon,
  SignpostIcon,
  UsersIcon,
  WrenchIcon,
} from 'lucide-react';
import { ReactNode, useEffect } from 'react';
import { Server } from '@/types/server';
import ServerHeader from '@/pages/servers/components/header';
import Layout from '@/layouts/app/layout';
import { usePage } from '@inertiajs/react';
import { Site } from '@/types/site';
import PHPIcon from '@/icons/php';
import siteHelper from '@/lib/site-helper';
import { useRealtimeRecord } from '@/hooks/use-socket-events';
import { useConfigs } from '@/stores/bootstrap-store';
import { withPluginItems } from '@/lib/plugin-navigation';

export default function ServerLayout({ children }: { children: ReactNode }) {
  const page = usePage<{
    server: Server;
    site?: Site;
  }>();

  const server = useRealtimeRecord<Server>(page.props.server, 'server')!;
  const isMenuDisabled = server.status !== 'ready';
  const storedSite = siteHelper.getStoredSite();
  const site = page.props.site || (storedSite?.server_id === page.props.server.id ? storedSite : null) || null;

  useEffect(() => {
    if (storedSite && storedSite.server_id !== page.props.server.id) {
      siteHelper.storeSite(undefined);
    }
  }, [page.props.server.id, storedSite]);

  const navigationItems = useConfigs()?.navigation_items;

  if (typeof window === 'undefined') {
    return null;
  }

  const sidebarNavItems: NavItem[] = [
    {
      title: 'Overview',
      href: `/servers/${page.props.server.id}`,
      order: 0,
      onlyActivePath: `/servers/${page.props.server.id}`,
      icon: HomeIcon,
    },
    {
      title: 'Database',
      href: `/servers/${page.props.server.id}/database`,
      order: 50,
      icon: DatabaseIcon,
      isDisabled: isMenuDisabled,
      hidden: !page.props.server.services['database'],
      children: [
        {
          title: 'Databases',
          href: `/servers/${page.props.server.id}/database`,
          onlyActivePath: `/servers/${page.props.server.id}/database`,
          icon: DatabaseIcon,
        },
        {
          title: 'Users',
          href: `/servers/${page.props.server.id}/database/users`,
          icon: UsersIcon,
        },
      ],
    },
    {
      title: 'Backups',
      href: `/servers/${page.props.server.id}/backups`,
      order: 100,
      icon: CloudUploadIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Sites',
      href: `/servers/${page.props.server.id}/sites`,
      order: 150,
      icon: MousePointerClickIcon,
      isDisabled: isMenuDisabled,
      hidden: !page.props.server.services['webserver'],
      children:
        site && site.id
          ? withPluginItems(
              [
                {
                  title: 'All sites',
                  href: `/servers/${page.props.server.id}/sites`,
                  order: 0,
                  onlyActivePath: `/servers/${page.props.server.id}/sites`,
                  icon: ListIcon,
                },
                {
                  title: 'Application',
                  href: `/servers/${page.props.server.id}/sites/${site.id}`,
                  order: 0,
                  onlyActivePath: `/servers/${page.props.server.id}/sites/${site.id}`,
                  icon: RocketIcon,
                },
                {
                  title: 'Domains',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/domains`,
                  order: 50,
                  onlyActivePath: `/servers/${page.props.server.id}/sites/${site.id}/domains`,
                  icon: GlobeIcon,
                },
                {
                  title: 'Features',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/features`,
                  order: 100,
                  icon: BoxIcon,
                },
                {
                  title: 'Tooling',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/tooling`,
                  order: 150,
                  icon: WrenchIcon,
                  hidden: site.user === page.props.server.ssh_user || site.status !== 'ready',
                },
                {
                  title: 'Commands',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/commands`,
                  order: 200,
                  icon: CommandIcon,
                },
                {
                  title: 'Workers',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/workers`,
                  order: 250,
                  icon: ListEndIcon,
                  isDisabled: isMenuDisabled,
                  hidden: !page.props.server.services['process_manager'],
                },
                {
                  title: 'CronJobs',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/cronjobs`,
                  order: 300,
                  icon: ClockIcon,
                  isDisabled: isMenuDisabled,
                },
                {
                  title: 'Redirects',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/redirects`,
                  order: 350,
                  icon: SignpostIcon,
                },
                {
                  title: 'Logs',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/logs`,
                  order: 400,
                  icon: LogsIcon,
                },
                {
                  title: 'Stats',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/stats`,
                  order: 450,
                  icon: ChartLineIcon,
                  isDisabled: isMenuDisabled,
                  hidden: !page.props.server.services['log_analysis'] || !site.stats_enabled,
                },
                {
                  title: 'Settings',
                  href: `/servers/${page.props.server.id}/sites/${site.id}/settings`,
                  order: 500,
                  icon: Settings2Icon,
                },
              ],
              navigationItems,
              'site',
              { server: page.props.server.id, site: site.id },
              isMenuDisabled,
            )
          : [],
    },
    {
      title: 'PHP',
      href: `/servers/${page.props.server.id}/php`,
      order: 200,
      icon: PHPIcon,
      isDisabled: isMenuDisabled,
      hidden: !page.props.server.services['php'],
    },
    {
      title: 'Security',
      href: `/servers/${page.props.server.id}/security`,
      order: 250,
      icon: ShieldIcon,
      isDisabled: isMenuDisabled,
      children: [
        {
          title: 'General',
          href: `/servers/${page.props.server.id}/security`,
          onlyActivePath: `/servers/${page.props.server.id}/security`,
          icon: ShieldIcon,
        },
        {
          title: 'Updates',
          href: `/servers/${page.props.server.id}/security/updates`,
          onlyActivePath: `/servers/${page.props.server.id}/security/updates`,
          icon: PackageIcon,
        },
        {
          title: 'Repositories',
          href: `/servers/${page.props.server.id}/security/repositories`,
          onlyActivePath: `/servers/${page.props.server.id}/security/repositories`,
          icon: ArchiveIcon,
        },
        {
          title: 'Firewall',
          href: `/servers/${page.props.server.id}/firewall`,
          onlyActivePath: `/servers/${page.props.server.id}/firewall`,
          icon: FlameIcon,
          hidden: !page.props.server.services['firewall'],
        },
      ],
    },
    {
      title: 'Network',
      href: `/servers/${page.props.server.id}/network`,
      order: 300,
      icon: NetworkIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'CronJobs',
      href: `/servers/${page.props.server.id}/cronjobs`,
      order: 350,
      icon: ClockIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Workers',
      href: `/servers/${page.props.server.id}/workers`,
      order: 400,
      icon: ListEndIcon,
      isDisabled: isMenuDisabled,
      hidden: !page.props.server.services['process_manager'],
    },
    {
      title: 'SSH Keys',
      href: `/servers/${page.props.server.id}/ssh-keys`,
      order: 450,
      icon: KeyIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'SSL',
      href: `/servers/${page.props.server.id}/ssl`,
      order: 500,
      icon: LockIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Services',
      href: `/servers/${page.props.server.id}/services`,
      order: 550,
      icon: CogIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Monitoring',
      href: `/servers/${page.props.server.id}/monitoring`,
      order: 600,
      icon: ChartLineIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Logs',
      href: `/servers/${page.props.server.id}/logs`,
      order: 650,
      icon: LogsIcon,
      children: [
        {
          title: 'Server logs',
          href: `/servers/${page.props.server.id}/logs`,
          onlyActivePath: `/servers/${page.props.server.id}/logs`,
          icon: LogsIcon,
        },
        {
          title: 'Service logs',
          href: `/servers/${page.props.server.id}/logs/services`,
          onlyActivePath: `/servers/${page.props.server.id}/logs/services`,
          icon: CogIcon,
        },
        {
          title: 'Custom logs',
          href: `/servers/${page.props.server.id}/logs/remote`,
          onlyActivePath: `/servers/${page.props.server.id}/logs/remote`,
          icon: CloudIcon,
        },
      ],
    },
    {
      title: 'Features',
      href: `/servers/${page.props.server.id}/features`,
      order: 700,
      icon: BoxIcon,
      isDisabled: isMenuDisabled,
    },
    {
      title: 'Settings',
      href: `/servers/${page.props.server.id}/settings`,
      order: 750,
      icon: Settings2Icon,
    },
  ];

  return (
    <Layout
      secondNavItems={withPluginItems(sidebarNavItems, navigationItems, 'server', { server: page.props.server.id }, isMenuDisabled)}
      secondNavTitle={page.props.server.name}
      header={<ServerHeader server={server} site={page.props.site} />}
    >
      <div className="flex flex-1 flex-col">{children}</div>
    </Layout>
  );
}
