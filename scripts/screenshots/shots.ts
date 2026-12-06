export type Theme = 'light' | 'dark';

export type Step = { click: string } | { hover: string } | { fill: [string, string] } | { waitFor: string };

export type Shot = {
  id: string;
  route: string;
  alt: string;
  crop: { selector: string; padding?: number } | { clip: { x: number; y: number; width: number; height: number } };
  viewport?: { width: number; height: number };
  scale?: number;
  steps?: Step[];
  themes?: Theme[];
  settle?: boolean;
  status: 'draft' | 'approved';
};

export type ShotPage = {
  doc: string;
  shots: Shot[];
};

export const pages: ShotPage[] = [
  {
    doc: 'servers/create',
    shots: [
      {
        id: 'servers-list',
        route: '/servers',
        alt: 'The servers list',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'create-server',
        route: '/servers',
        alt: 'The create server form',
        crop: { selector: '[data-slot="sheet-content"]' },
        viewport: { width: 1440, height: 1060 },
        steps: [{ click: 'role=button[name="Create server"]' }, { waitFor: '[data-slot="sheet-content"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/overview',
    shots: [
      {
        id: 'server-overview',
        route: '/servers/1',
        alt: 'The server overview with monitoring stats and recent logs',
        crop: { selector: 'main .container' },
        settle: true,
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/application',
    shots: [
      {
        id: 'site-application',
        route: '/servers/1/sites/1',
        alt: 'The site application page with recent deployments',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/backups',
    shots: [
      {
        id: 'server-backups',
        route: '/servers/1/backups',
        alt: 'Database backups of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-backups-create',
        route: '/servers/1/backups',
        alt: 'The create backup form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 600 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/cronjobs',
    shots: [
      {
        id: 'server-cronjobs',
        route: '/servers/1/cronjobs',
        alt: 'Cron jobs of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-cronjobs-create',
        route: '/servers/1/cronjobs',
        alt: 'The create cron job form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/database',
    shots: [
      {
        id: 'server-databases',
        route: '/servers/1/database',
        alt: 'Databases of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-databases-create',
        route: '/servers/1/database',
        alt: 'The create database form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
      {
        id: 'server-database-users',
        route: '/servers/1/database/users',
        alt: 'Database users of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-database-users-create',
        route: '/servers/1/database/users',
        alt: 'The create database user form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/firewall',
    shots: [
      {
        id: 'server-firewall',
        route: '/servers/1/firewall',
        alt: 'Firewall rules of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-firewall-create',
        route: '/servers/1/firewall',
        alt: 'The create firewall rule form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/logs',
    shots: [
      {
        id: 'server-logs',
        route: '/servers/1/logs',
        alt: 'Logs of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/monitoring',
    shots: [
      {
        id: 'server-monitoring',
        route: '/servers/1/monitoring',
        alt: 'Monitoring charts of a server',
        crop: { selector: 'main .container' },
        settle: true,
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/network',
    shots: [
      {
        id: 'server-network',
        route: '/servers/1/network',
        alt: 'IP addresses of a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-network-create',
        route: '/servers/1/network',
        alt: 'The add IP address form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Add IP"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/php',
    shots: [
      {
        id: 'server-php',
        route: '/servers/1/php',
        alt: 'Installed PHP versions',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-php-create',
        route: '/servers/1/php',
        alt: 'The install PHP form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Install"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/security',
    shots: [
      {
        id: 'server-security',
        route: '/servers/1/security',
        alt: 'Server security settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/services',
    shots: [
      {
        id: 'server-services',
        route: '/servers/1/services',
        alt: 'Services installed on a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-services-create',
        route: '/servers/1/services',
        alt: 'The install service form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Install"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/settings',
    shots: [
      {
        id: 'server-settings',
        route: '/servers/1/settings',
        alt: 'Server settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/ssh-keys',
    shots: [
      {
        id: 'server-ssh-keys',
        route: '/servers/1/ssh-keys',
        alt: 'SSH keys deployed to a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-ssh-keys-create',
        route: '/servers/1/ssh-keys',
        alt: 'The deploy SSH key form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Deploy key"s]' }, { waitFor: '[role="dialog"] >> text=Select a key' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/ssl',
    shots: [
      {
        id: 'server-ssl',
        route: '/servers/1/ssl',
        alt: 'SSL certificates on a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-ssl-create',
        route: '/servers/1/ssl',
        alt: 'The add SSL certificate form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 225 },
        steps: [{ click: 'main >> role=button[name="Add"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'servers/workers',
    shots: [
      {
        id: 'server-workers',
        route: '/servers/1/workers',
        alt: 'Workers running on a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-workers-create',
        route: '/servers/1/workers',
        alt: 'The create worker form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/create',
    shots: [
      {
        id: 'sites-list',
        route: '/servers/1/sites',
        alt: 'Sites on a server',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'create-site',
        route: '/servers/1/sites',
        alt: 'The create site form',
        crop: { selector: '[data-slot="sheet-content"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'role=button[name="Create site"]' }, { waitFor: '[data-slot="sheet-content"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/commands',
    shots: [
      {
        id: 'site-commands',
        route: '/servers/1/sites/1/commands',
        alt: 'Commands of a site',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'site-commands-create',
        route: '/servers/1/sites/1/commands',
        alt: 'The create command form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/domains',
    shots: [
      {
        id: 'site-domains',
        route: '/servers/1/sites/1/domains',
        alt: 'Domains of a site',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'site-domains-create',
        route: '/servers/1/sites/1/domains',
        alt: 'The add domain form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Add Domain"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/redirects',
    shots: [
      {
        id: 'site-redirects',
        route: '/servers/1/sites/1/redirects',
        alt: 'Redirects of a site',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'site-redirects-create',
        route: '/servers/1/sites/1/redirects',
        alt: 'The create redirect form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create redirect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/settings',
    shots: [
      {
        id: 'site-settings',
        route: '/servers/1/sites/1/settings',
        alt: 'Site settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'sites/site-tooling',
    shots: [
      {
        id: 'site-tooling',
        route: '/servers/1/sites/1/tooling',
        alt: 'Site tooling',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/api-keys',
    shots: [
      {
        id: 'settings-api-keys',
        route: '/settings/api-keys',
        alt: 'API keys',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-api-keys-create',
        route: '/settings/api-keys',
        alt: 'The create API key form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/dns-providers',
    shots: [
      {
        id: 'settings-dns-providers',
        route: '/settings/dns-providers',
        alt: 'DNS providers',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-dns-providers-create',
        route: '/settings/dns-providers',
        alt: 'The connect DNS provider form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Connect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/notification-channels',
    shots: [
      {
        id: 'settings-notification-channels',
        route: '/settings/notification-channels',
        alt: 'Notification channels',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-notification-channels-create',
        route: '/settings/notification-channels',
        alt: 'The connect notification channel form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Connect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/profile',
    shots: [
      {
        id: 'settings-profile',
        route: '/settings/profile',
        alt: 'Profile settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/projects',
    shots: [
      {
        id: 'settings-projects',
        route: '/settings/projects',
        alt: 'Projects',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-projects-create',
        route: '/settings/projects',
        alt: 'The create project form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create project"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/server-providers',
    shots: [
      {
        id: 'settings-server-providers',
        route: '/settings/server-providers',
        alt: 'Server providers',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-server-providers-create',
        route: '/settings/server-providers',
        alt: 'The connect server provider form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Connect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/source-controls',
    shots: [
      {
        id: 'settings-source-controls',
        route: '/settings/source-controls',
        alt: 'Source controls',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-source-controls-create',
        route: '/settings/source-controls',
        alt: 'The connect source control form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Connect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/storage-providers',
    shots: [
      {
        id: 'settings-storage-providers',
        route: '/settings/storage-providers',
        alt: 'Storage providers',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'settings-storage-providers-create',
        route: '/settings/storage-providers',
        alt: 'The connect storage provider form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Connect"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'settings/vito-settings',
    shots: [
      {
        id: 'admin-vito-settings',
        route: '/admin/vito',
        alt: 'Vito settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'admin/users',
    shots: [
      {
        id: 'admin-users',
        route: '/admin/users',
        alt: 'Users',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'admin-users-create',
        route: '/admin/users',
        alt: 'The create user form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create user"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'admin/plugins',
    shots: [
      {
        id: 'admin-plugins',
        route: '/admin/plugins',
        alt: 'Plugins',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'admin-plugins-create',
        route: '/admin/plugins',
        alt: 'The install plugin form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Install"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'admin/github-app',
    shots: [
      {
        id: 'admin-github-app',
        route: '/admin/github-app',
        alt: 'GitHub App settings',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'domains',
    shots: [
      {
        id: 'domains',
        route: '/domains',
        alt: 'Domains',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'domains-create',
        route: '/domains',
        alt: 'The add domain form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Add Domain"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'scripts',
    shots: [
      {
        id: 'scripts',
        route: '/scripts',
        alt: 'Scripts',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'scripts-create',
        route: '/scripts',
        alt: 'The create script form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 810 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'workflows',
    shots: [
      {
        id: 'workflows',
        route: '/workflows',
        alt: 'Workflows',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'workflows-create',
        route: '/workflows',
        alt: 'The create workflow form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'networks/overview',
    shots: [
      {
        id: 'networks',
        route: '/networks',
        alt: 'Networks',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'networks-create',
        route: '/networks',
        alt: 'The create network form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Create"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'networks/servers',
    shots: [
      {
        id: 'network-servers',
        route: '/networks/1/servers',
        alt: 'Servers in a network',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'network-servers-create',
        route: '/networks/1/servers',
        alt: 'The add server to network form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Add server"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
      {
        id: 'network-servers-edit',
        route: '/networks/2/servers',
        alt: 'Changing the private IP a server uses in a custom network',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [
          { click: 'main >> role=button[name="Open menu"]' },
          { click: 'role=menuitem[name="Edit"]' },
          { waitFor: '[role="dialog"]' },
        ],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'networks/firewall',
    shots: [
      {
        id: 'network-firewall',
        route: '/networks/1/firewall',
        alt: 'Firewall of a network',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'network-firewall-create',
        route: '/networks/1/firewall',
        alt: 'The create network firewall rule form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Rule"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'networks/peers',
    shots: [
      {
        id: 'network-peers',
        route: '/networks/1/peers',
        alt: 'Peers of a network',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'network-peers-create',
        route: '/networks/1/peers',
        alt: 'The add peer form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="Add peer"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'applications/concepts',
    shots: [
      {
        id: 'applications',
        route: '/applications',
        alt: 'Applications',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'applications-create',
        route: '/applications',
        alt: 'The new application form',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main >> role=button[name="New application"s]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'applications/components',
    shots: [
      {
        id: 'application-environment',
        route: '/applications/1/environments/1',
        alt: 'An application environment',
        crop: { selector: 'main' },
        viewport: { width: 1440, height: 560 },
        status: 'approved',
      },
    ],
  },
  {
    doc: 'applications/deployments',
    shots: [
      {
        id: 'application-deployments',
        route: '/applications/1/environments/1/deployments',
        alt: 'Deployments of an environment',
        crop: { selector: '[data-slot="sheet-content"]' },
        viewport: { width: 1440, height: 340 },
        steps: [{ waitFor: '[data-slot="sheet-content"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'applications/variables',
    shots: [
      {
        id: 'application-variables',
        route: '/applications/1/environments/1/variables',
        alt: 'Variables of an environment',
        crop: { selector: '[data-slot="sheet-content"]' },
        viewport: { width: 1440, height: 495 },
        steps: [{ waitFor: '[data-slot="sheet-content"]' }],
        status: 'approved',
      },
    ],
  },
];
