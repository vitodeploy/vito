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
  mocks?: { url: string; json: unknown }[];
  status: 'draft' | 'approved';
};

export type ShotPage = {
  doc: string;
  shots: Shot[];
};

const ENV = [
  ['APP_NAME', 'Acme', false],
  ['APP_ENV', 'production', false],
  ['APP_KEY', 'base64:c2NyZWVuc2hvdHMtb25seS1rZXktbm90LXJlYWw=', true],
  ['APP_URL', 'https://acme.example.com', false],
  ['DB_CONNECTION', 'mysql', false],
  ['DB_DATABASE', 'acme', false],
  ['DB_USERNAME', 'acme', false],
  ['DB_PASSWORD', 'example-password', true],
  ['QUEUE_CONNECTION', 'redis', false],
] as const;

const ENV_FIXTURE = {
  env: ENV.map(([key, value]) => `${key}=${value}`).join('\n'),
  variables: ENV.map(([key, value, is_secret]) => ({ key, value, is_secret })),
  can_edit: true,
};

const PHP_INI = `[PHP]
engine = On
short_open_tag = Off
precision = 14
output_buffering = 4096
zlib.output_compression = Off
implicit_flush = Off
serialize_precision = -1
disable_functions =
expose_php = Off
max_execution_time = 30
max_input_time = 60
memory_limit = 256M
error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT
display_errors = Off
log_errors = On
post_max_size = 64M
upload_max_filesize = 64M
max_file_uploads = 20

[Date]
date.timezone = UTC

[opcache]
opcache.enable = 1
opcache.memory_consumption = 128
opcache.max_accelerated_files = 10000
`;

const NGINX_CONF = `user vito;
worker_processes auto;
pid /run/nginx.pid;
include /etc/nginx/modules-enabled/*.conf;

events {
    worker_connections 768;
}

http {
    sendfile on;
    tcp_nopush on;
    types_hash_max_size 2048;
    server_tokens off;
    client_max_body_size 64M;

    include /etc/nginx/mime.types;
    default_type application/octet-stream;

    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers on;

    access_log /var/log/nginx/access.log;
    error_log /var/log/nginx/error.log;

    gzip on;

    include /etc/nginx/conf.d/*.conf;
    include /etc/nginx/sites-enabled/*;
}
`;

const VHOST = `server {
    listen 80;
    listen [::]:80;
    server_name acme.example.com www.acme.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name acme.example.com www.acme.example.com;
    root /home/vito/acme.example.com/public;

    ssl_certificate /etc/letsencrypt/live/acme.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/acme.example.com/privkey.pem;

    index index.php index.html;
    charset utf-8;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \\.php$ {
        fastcgi_pass unix:/var/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\\.(?!well-known).* {
        deny all;
    }
}
`;

const WORKER_LOGS = [
  '2026-01-15 09:58:02 App\\Jobs\\SendInvoice ........................ RUNNING',
  '2026-01-15 09:58:02 App\\Jobs\\SendInvoice ........................ 182.40ms DONE',
  '2026-01-15 09:58:41 App\\Jobs\\SyncInventory ...................... RUNNING',
  '2026-01-15 09:58:43 App\\Jobs\\SyncInventory ...................... 1.92s DONE',
  '2026-01-15 09:59:10 App\\Jobs\\GenerateReport ..................... RUNNING',
  '2026-01-15 09:59:12 App\\Jobs\\GenerateReport ..................... 2.31s DONE',
  '2026-01-15 09:59:55 App\\Notifications\\OrderShipped ............... RUNNING',
  '2026-01-15 09:59:55 App\\Notifications\\OrderShipped ............... 96.12ms DONE',
].join('\n');

const PEER_CONFIG = {
  config: `[Interface]
Address = 10.100.0.10/32
PrivateKey = kHn2pQ7vS4xW9zB1cE6fJ3mL8rT0uY5aD2gI7oK4wM0=

[Peer]
PublicKey = Zr7fK2mQ9xW4vB1nT6yH3cJ8sL0pD5gA2uE7iO4kR1M=
AllowedIPs = 10.100.0.0/24
Endpoint = 203.0.113.10:51820
PersistentKeepalive = 25

[Peer]
PublicKey = Qa3wE8rT1yU6iO9pA4sD7fG2hJ5kL0zX3cV8bN1mQ4w=
AllowedIPs = 10.100.0.2/32
Endpoint = 203.0.113.11:51820
PersistentKeepalive = 25
`,
  private_key: 'kHn2pQ7vS4xW9zB1cE6fJ3mL8rT0uY5aD2gI7oK4wM0=',
};

const STATS_DAYS = Array.from({ length: 15 }, (_, i) => {
  const visitors = 820 + ((i * 137) % 310) + (i % 7 === 5 || i % 7 === 6 ? -240 : 0);
  return { date: `2026-01-${String(i + 1).padStart(2, '0')}`, visitors, hits: visitors * 7 + ((i * 53) % 400), bandwidth: visitors * 2_400_000 };
});
const STATS_TOTALS = STATS_DAYS.reduce((t, d) => ({ visitors: t.visitors + d.visitors, hits: t.hits + d.hits, bandwidth: t.bandwidth + d.bandwidth }), { visitors: 0, hits: 0, bandwidth: 0 });
const STATS_ROWS = (names: string[], top: number) =>
  names.map((name, i) => {
    const hits = Math.round(top / (i + 1.3));
    return { name, hits, visitors: Math.round(hits / 3.2), bandwidth: hits * 48_000 };
  });

const STATS_FIXTURE = {
  months: ['2025-11', '2025-12', '2026-01'],
  month: '2026-01',
  summary: [
    { month: '2025-11', visitors: 24_310, hits: 171_920, bandwidth: 58_400_000_000 },
    { month: '2025-12', visitors: 27_845, hits: 196_430, bandwidth: 66_900_000_000 },
    { month: '2026-01', ...STATS_TOTALS },
  ],
  detail: {
    generated_at: '2026-01-15T09:30:00Z',
    totals: STATS_TOTALS,
    daily: STATS_DAYS,
    top_pages: STATS_ROWS(['/', '/pricing', '/docs', '/blog', '/login', '/products/widgets', '/contact', '/about'], 31_000),
    referrers: STATS_ROWS(['https://www.google.com/', 'https://news.example.org/', 'https://github.com/', 'https://www.bing.com/', 'https://duckduckgo.com/'], 9_400),
    status_codes: [
      { name: '200 OK', hits: 98_420 },
      { name: '304 Not Modified', hits: 8_310 },
      { name: '301 Moved Permanently', hits: 2_140 },
      { name: '404 Not Found', hits: 612 },
      { name: '500 Internal Server Error', hits: 18 },
    ],
    not_found: STATS_ROWS(['/wp-login.php', '/.env', '/old-page', '/favicon.png'], 260),
  },
  status: { last_success_at: '2026-01-15T09:30:00Z', last_run_finished_at: '2026-01-15T09:30:00Z', exit_code: 0, error: null },
};

export const pages: ShotPage[] = [
  {
    doc: 'dashboard',
    shots: [
      {
        id: 'dashboard',
        route: '/',
        alt: 'The Dashboard with summary tiles, open problems, fleet resources, servers and sites',
        crop: { clip: { x: 0, y: 0, width: 1328, height: 1640 } },
        viewport: { width: 1328, height: 1640 },
        settle: true,
        status: 'approved',
      },
      {
        id: 'dashboard-needs-attention',
        route: '/',
        alt: 'Open problems sorted by severity, each with its server and age',
        crop: { selector: '[data-slot="card"]:has(h2:text-is("Needs attention"))' },
        settle: true,
        status: 'approved',
      },
      {
        id: 'dashboard-fleet-resources',
        route: '/?range=7d',
        alt: 'Average CPU, memory and disk usage of all servers over the last 7 days',
        crop: { selector: '[data-slot="card"]:has(h2:text-is("Fleet resources"))' },
        settle: true,
        status: 'approved',
      },
      {
        id: 'dashboard-servers',
        route: '/',
        alt: 'The Servers table with usage, pending updates and status badges',
        crop: { selector: '[data-slot="card"]:has(h2:text-is("Servers"))' },
        settle: true,
        status: 'approved',
      },
      {
        id: 'dashboard-sites',
        route: '/',
        alt: 'Sites grouped by server with their status',
        crop: { selector: '[data-slot="card"]:has(h2:text-is("Sites"))' },
        settle: true,
        status: 'approved',
      },
    ],
  },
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
      {
        id: 'server-alerts',
        route: '/servers/1',
        alt: 'Server alerts for package updates, held-back upgrades awaiting approval and a kernel update awaiting approval',
        crop: { selector: 'main [data-slot="collapsible"]', padding: 8 },
        steps: [{ click: 'main [data-slot="collapsible-trigger"]' }, { waitFor: 'main [data-slot="collapsible-content"]' }],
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
      {
        id: 'site-deployment-script',
        route: '/servers/1/sites/1',
        alt: 'Editing the deployment script of a site',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main button:right-of(:text("Deploy")) >> nth=0' }, { click: 'role=menuitem[name="Deployment Script"]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        status: 'approved',
      },
      {
        id: 'site-env',
        route: '/servers/1/sites/1',
        alt: 'Editing the environment variables of a site',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main button:right-of(:text("Deploy")) >> nth=0' }, { click: 'role=menuitem[name="Update .env"]' }, { waitFor: '[role="dialog"]' }, { click: '[role="dialog"] h2' }],
        mocks: [{ url: '**/sites/1/env?*', json: ENV_FIXTURE }],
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
      {
        id: 'server-backup-files',
        route: '/servers/1/backups/1/files',
        alt: 'The files of a backup',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-backups-restore',
        route: '/servers/1/backups/1/files',
        alt: 'Restoring a backup file',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 800 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Restore"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'server-database-users-link',
        route: '/servers/1/database/users',
        alt: 'Linking a database user to databases',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 800 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Link"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'server-monitoring-retention',
        route: '/servers/1/monitoring',
        alt: 'Setting how long monitoring data is kept',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 700 },
        steps: [{ click: 'main button:has-text("Open menu") >> nth=-1' }, { click: 'role=menuitem[name="Data retention"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'server-php-extensions',
        route: '/servers/1/php',
        alt: 'Installing a PHP extension',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 700 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Extensions"]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
      {
        id: 'server-php-ini',
        route: '/servers/1/php',
        alt: 'Editing the php.ini of a PHP version',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1000 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Edit fpm ini"]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        mocks: [{ url: '**/php/*/ini*', json: { ini: PHP_INI } }],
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
      {
        id: 'server-security-updates',
        route: '/servers/1/security/updates',
        alt: 'Available package updates grouped into regular, held-back and kernel updates',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-security-updates-auto',
        route: '/servers/2/security/updates',
        alt: 'Info banner showing when automatic updates run next',
        crop: { selector: 'main .border-info\\/40', padding: 8 },
        status: 'approved',
      },
      {
        id: 'server-security-repositories',
        route: '/servers/1/security/repositories',
        alt: 'APT repositories with owner labels, health and a failing repository',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'server-security-repositories-add',
        route: '/servers/1/security/repositories',
        alt: 'Form for adding an APT repository',
        crop: { selector: '[role="dialog"]' },
        steps: [{ click: 'main >> role=button[name="Add repository"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'server-services-config',
        route: '/servers/1/services',
        alt: 'Editing the nginx configuration',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1000 },
        steps: [{ click: 'main tbody tr:has-text("nginx") td:last-child button' }, { click: 'role=menuitem[name="Edit nginx.conf"]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        mocks: [{ url: '**/services/*/config*', json: { content: NGINX_CONF } }],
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
      {
        id: 'server-workers-env',
        route: '/servers/1/workers',
        alt: 'Environment variables of a worker',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 800 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Environment"]' }, { waitFor: '[role="dialog"]' }],
        mocks: [{ url: '**/workers/*/env', json: { variables: ENV_FIXTURE.variables.slice(0, 4) } }],
        status: 'approved',
      },
      {
        id: 'server-workers-logs',
        route: '/servers/1/workers',
        alt: 'The logs of a worker',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 900 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Logs"]' }, { waitFor: '[role="dialog"]' }],
        mocks: [{ url: '**/workers/*/logs', json: { logs: WORKER_LOGS } }],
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
      {
        id: 'site-php-settings',
        route: '/servers/1/sites/1/settings',
        alt: 'Configuring the PHP settings of a site',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'role=button[name="Configure PHP settings"]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
      {
        id: 'site-vhost',
        route: '/servers/1/sites/1/settings',
        alt: 'The generated vhost of a site',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'role=button[name="View VHost"]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        mocks: [{ url: '**/settings/vhost', json: { vhost: VHOST } }],
        status: 'approved',
      },
      {
        id: 'site-vhost-template',
        route: '/servers/1/sites/1/settings',
        alt: 'Editing the webserver template of a site',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'role=button[name="Edit Template"]' }, { waitFor: '[role="dialog"]' }, { waitFor: '.monaco-editor .view-lines' }],
        mocks: [{ url: '**/settings/vhost-template', json: { template: VHOST } }],
        status: 'approved',
      },
      {
        id: 'site-stats',
        route: '/servers/1/sites/1/stats',
        alt: 'Site statistics from GoAccess',
        crop: { selector: 'main .container' },
        mocks: [{ url: '**/stats/json*', json: STATS_FIXTURE }],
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
      {
        id: 'domain-records',
        route: '/domains/1',
        alt: 'The DNS records of a domain',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'domain-records-create',
        route: '/domains/1',
        alt: 'Adding a DNS record',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 900 },
        steps: [{ click: 'role=button[name="Add Record"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'script-executions',
        route: '/scripts/1',
        alt: 'The execution history of a script',
        crop: { selector: 'main .container' },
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
      {
        id: 'workflow-builder',
        route: '/workflows/1',
        alt: 'The workflow builder',
        crop: { selector: '.react-flow' },
        viewport: { width: 1440, height: 760 },
        steps: [{ click: 'role=button[name="Zoom Out"]' }, { click: 'role=button[name="Zoom Out"]' }],
        status: 'approved',
      },
      {
        id: 'workflow-action-edit',
        route: '/workflows/1',
        alt: 'Editing an action in a workflow',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 640 },
        steps: [{ click: '.react-flow__node:has-text("Clear cache")' }, { click: 'role=button[name="Edit"]' }, { waitFor: '[role="dialog"]' }, { click: '[role="dialog"] h2' }],
        status: 'approved',
      },
      {
        id: 'workflow-run',
        route: '/workflows/1',
        alt: 'Running a workflow',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1000 },
        steps: [{ click: 'role=button[name="Run"]' }, { waitFor: '[role="dialog"]' }],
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
      {
        id: 'network-overview',
        route: '/networks/1',
        alt: 'The overview of a network',
        crop: { selector: 'main .container' },
        status: 'approved',
      },
      {
        id: 'network-settings',
        route: '/networks/1/settings',
        alt: 'The settings of a network',
        crop: { selector: 'main .container' },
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
      {
        id: 'network-peer-config',
        route: '/networks/1/peers',
        alt: 'The WireGuard configuration of a peer',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main tbody tr:first-child td:last-child button' }, { click: 'role=menuitem[name="Show config"]' }, { waitFor: '[role="dialog"]' }],
        mocks: [{ url: '**/peers/*/config', json: PEER_CONFIG }],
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
      {
        id: 'application-add-component',
        route: '/applications/1/environments/1',
        alt: 'Adding an app component',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main button:has-text("Create")' }, { click: 'role=menuitem[name="App"]' }, { waitFor: '[role="dialog"]' }],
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
  {
    doc: 'applications/resources',
    shots: [
      {
        id: 'application-attach-database',
        route: '/applications/1/environments/1',
        alt: 'Adding a database to an environment',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'main button:has-text("Create")' }, { click: 'role=menuitem[name="Database"]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'applications/domains',
    shots: [
      {
        id: 'application-component-domain',
        route: '/applications/1/environments/1',
        alt: 'Adding a domain to a component',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 1100 },
        steps: [{ click: 'role=button[name=/^web, /]' }, { click: 'role=tab[name="Domains"]' }, { click: 'role=button[name="Add domain"]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
  {
    doc: 'admin/export-import',
    shots: [
      {
        id: 'admin-import',
        route: '/admin/vito',
        alt: 'Importing a Vito backup',
        crop: { selector: '[role="dialog"]' },
        viewport: { width: 1440, height: 700 },
        steps: [{ click: 'role=button[name="Import"]' }, { waitFor: '[role="dialog"]' }],
        status: 'approved',
      },
    ],
  },
];
