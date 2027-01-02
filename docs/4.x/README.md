# VitoDeploy Documentation — 4.x

> **Reading this as an LLM?** Append `/plain` to any docs URL for that page's raw Markdown.

VitoDeploy is a free, open-source, self-hosted server management tool. Provision servers, manage
databases, deploy sites, and more — all from a clean dashboard.

## Prologue

| Page | What's in it |
| --- | --- |
| [Release Notes](prologue/release-notes.md) | What's new in this release |
| [Breaking Changes](prologue/breaking-changes.md) | Changes that may break upgrades |
| [Upgrade Guide](prologue/upgrade.md) | How to upgrade to this version |
| [Contribution Guide](prologue/contribution-guide.md) | How to contribute to VitoDeploy |

## Getting Started

| Page | What's in it |
| --- | --- |
| [Introduction](getting-started/introduction.md) | What Vito is and what it can do |
| [Installation](getting-started/installation.md) | Install via Docker or on a VPS |
| [Securing](getting-started/securing.md) | Attach a domain and secure your instance |
| [Configuration](getting-started/configuration.md) | Configure your Vito instance |
| [Update](getting-started/update.md) | Keep your instance up to date |

## Dashboard

| Page | What's in it |
| --- | --- |
| [Dashboard](dashboard.md) | The health of every server and site in a project |

## Networks

| Page | What's in it |
| --- | --- |
| [Overview](networks/overview.md) | Private networking between your servers |
| [Creating a Network](networks/create.md) | Create a WireGuard or custom network |
| [Provider Networks](networks/provider-networks.md) | Discover and sync VPCs from your cloud provider |
| [Network Servers](networks/servers.md) | Manage the servers in a network |
| [Peers](networks/peers.md) | Connect laptops and other devices |
| [Network Firewall](networks/firewall.md) | Control traffic between members |

## Servers

| Page | What's in it |
| --- | --- |
| [Overview](servers/overview.md) | Servers overview |
| [Create](servers/create.md) | Create a server |
| [Backups](servers/backups.md) | Database backups |
| [Database](servers/database.md) | Manage databases and users |
| [PHP](servers/php.md) | Install and manage PHP versions |
| [Firewall](servers/firewall.md) | Manage firewall rules |
| [Cron Jobs](servers/cronjobs.md) | Schedule recurring tasks |
| [Workers](servers/workers.md) | Run background workers |
| [SSH Keys](servers/ssh-keys.md) | Deploy SSH keys |
| [Services](servers/services.md) | Manage server services |
| [Monitoring](servers/monitoring.md) | Monitor CPU, memory, and disk |
| [Console](servers/console.md) | Run commands from the dashboard |
| [Redis](servers/redis.md) | Install and manage Redis & Valkey |
| [Security](servers/security.md) | Harden the server (Fail2ban, SSH, auto-updates) |
| [Network](servers/network.md) | Manage server IP addresses |
| [SSL Certificates](servers/ssl.md) | Server-level SSL certificates |
| [Settings](servers/settings.md) | Server settings |
| [Logs](servers/logs.md) | View server logs |

## Sites

| Page | What's in it |
| --- | --- |
| [Create](sites/create.md) | Create a site |
| [Site Types](sites/site-types.md) | Supported site types |
| [Application](sites/application.md) | Deploy and manage applications |
| [Domains](sites/domains.md) | Manage site domains |
| [Site Tooling](sites/site-tooling.md) | Tools available per site |
| [Commands](sites/commands.md) | Run site commands |
| [Settings](sites/settings.md) | Site settings |
| [Isolation](sites/isolation.md) | Per-site user isolation |
| [Load Balancer](sites/load-balancer.md) | Configure a load balancer |
| [Redirects](sites/redirects.md) | Manage redirects |
| [Modern Deployment](sites/modern-deployment.md) | Zero-downtime deployments |

## Applications (Beta)

| Page | What's in it |
| --- | --- |
| [Concepts](applications/concepts.md) | Applications, environments, presets and web modes |
| [Components](applications/components.md) | Server placements, capabilities and processes |
| [Variables](applications/variables.md) | Secrets, import and environment files |
| [Deployments](applications/deployments.md) | Stages, scripts, rollback and auto-deploy |
| [Domains and SSL](applications/domains.md) | Routing, verification and certificates |
| [Load Balancing](applications/load-balancing.md) | Private backends and traffic distribution |
| [Resources](applications/resources.md) | Database/Redis access and connection variables |

## Scripts

| Page | What's in it |
| --- | --- |
| [Scripts](scripts.md) | Run and manage server scripts |

## Workflows & Automation

| Page | What's in it |
| --- | --- |
| [Workflows](workflows.md) | Automate repetitive tasks |
| [Automation & Scheduled Tasks](automation.md) | Background tasks Vito runs automatically |

## Domains

| Page | What's in it |
| --- | --- |
| [Domains](domains.md) | Manage domains and DNS records |

## Plugins

| Page | What's in it |
| --- | --- |
| [Plugins](plugins.md) | Extend Vito with plugins |
| [Laravel Octane](plugins/laravel-octane.md) | Run Laravel Octane |
| [Laravel Reverb](plugins/laravel-reverb.md) | Run Laravel Reverb |
| [Tiny File Manager](plugins/tiny-file-manager.md) | Browse server files |

## Settings

| Page | What's in it |
| --- | --- |
| [Profile](settings/profile.md) | Manage your profile |
| [Projects](settings/projects.md) | Organize servers into projects |
| [Server Providers](settings/server-providers.md) | Connect cloud providers |
| [Source Controls](settings/source-controls.md) | Connect Git providers |
| [Notification Channels](settings/notification-channels.md) | Configure notifications |
| [Storage Providers](settings/storage-providers.md) | Connect storage providers |
| [DNS Providers](settings/dns-providers.md) | Connect DNS providers |
| [API Keys](settings/api-keys.md) | Manage API keys |
| [Vito Settings](settings/vito-settings.md) | Instance-wide settings |

## API

| Page | What's in it |
| --- | --- |
| [API](api.md) | Use the REST API to automate Vito |

## Admin

| Page | What's in it |
| --- | --- |
| [Users](admin/users.md) | Manage users |
| [Export & Import](admin/export-import.md) | Back up and migrate config |
| [Plugins](admin/plugins.md) | Manage installed plugins |
| [GitHub App](admin/github-app.md) | Configure the GitHub App |
| [Server Keys](admin/server-keys.md) | Rotate the SSH keys of your servers |
| [Mail](admin/mail.md) | Choose how Vito sends emails |
| [Terminal](admin/terminal.md) | Instance terminal |

## Diagnoses

| Page | What's in it |
| --- | --- |
| [Diagnoses](diagnoses.md) | Diagnose and troubleshoot issues |
