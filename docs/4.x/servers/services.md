# Services

## Introduction

Vito gives you the ability to manage some of the installed services on your server. All the managed services are
`Systemd` services. Here you can run some of the `Systemd` commands on the supported services.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-services.dark.webp" />
  <img src="../images/servers/server-services.light.webp" alt="Services installed on a server" width="1024" height="716" loading="lazy" />
</picture>

## Supported Services

- Nginx
- Caddy (beta)
- [PHP](./php)
- MySQL
- MariaDB
- PostgreSQL
- [ClickHouse](./database.md#clickhouse)
- Redis
- Valkey
- Supervisor
- UFW
- Fail2ban
- [Monitoring](./monitoring) (VitoAgent / RemoteMonitor)
- GoAccess

:::info
To add more services, you can develop a plugin for Vito. You can find more information about plugins in the [Plugins](../plugins.md#register-services) section.
:::

## Supported Operations

- Start
- Stop
- Restart
- Reload (reloads the service's configuration without a full restart, where supported)
- Enable
- Disable
- Uninstall

## Edit Service Configuration

For many services, Vito lets you edit the main configuration file directly from the dashboard. Open the service's `Config` action to view and edit files such as:

- Nginx — `/etc/nginx/nginx.conf`
- MySQL / MariaDB — `/etc/mysql/my.cnf`
- PostgreSQL — `/etc/postgresql/{version}/main/postgresql.conf`
- ClickHouse — `/etc/clickhouse-server/config.xml` and `/etc/clickhouse-server/users.xml`
- Redis — `/etc/redis/redis.conf`
- Valkey — `/etc/valkey/valkey.conf`
- Supervisor — `/etc/supervisor/supervisord.conf`

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-services-config.dark.webp" />
  <img src="../images/servers/server-services-config.light.webp" alt="Editing the nginx configuration" width="1024" height="1000" loading="lazy" />
</picture>

After saving, reload or restart the service for the changes to take effect.

:::warning
Editing configuration files incorrectly can break a service. Make sure you understand the change before saving.
:::

## Service Logs

Services that expose logs (for example Nginx, MySQL, PostgreSQL, ClickHouse, Redis) have their logs available under the [Logs](./logs#service-logs) section of the server.

## Install

You can install new services from the [Supported Services](#supported-services) section.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-services-create.dark.webp" />
  <img src="../images/servers/server-services-create.light.webp" alt="The install service form" width="512" height="294" loading="lazy" />
</picture>

## Uninstall

Vito enables you to uninstall services that you don't want.

A server can run several database services of different engines, for example MySQL and PostgreSQL, so you can install
PostgreSQL or ClickHouse next to MySQL without uninstalling it. MySQL and MariaDB can't be installed on the same server. See
[Multiple database services](./database.md#multiple-database-services).

:::warning
You cannot uninstall a service that is being used by other resources. For example, you cannot uninstall Nginx if you
already have sites running on the server, or a database service that still has databases, users or backups.
:::
