# Dashboard

## Introduction

The **Dashboard** shows the health of every server and site in the current project on one page: what is broken, what needs attention soon, and how busy your servers are.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard.dark.webp" />
  <img src="images/dashboard/dashboard.light.webp" alt="The Dashboard with summary tiles, open problems, fleet resources, servers and sites" width="1328" height="1640" loading="lazy" />
</picture>

To open it, click the Vito logo or the **Dashboard** icon at the top of the sidebar. It is the page at `/` of your Vito instance. Signing in takes you there too.

The Dashboard covers one project at a time. When you [switch projects](./settings/projects.md#switching-projects), it shows the project you switched to. [Applications](./applications/concepts.md) are not included.

:::info
CPU, memory and disk figures, and the disk and reboot alerts, need a [monitoring service](./servers/monitoring.md) on the server. Vito also uses it to notice a service that stopped. Update counts come from the daily update check, or from **Check for updates** on the [Updates](./servers/security.md#updates) page.
:::

## Summary Tiles

| Tile | What it counts |
| --- | --- |
| **Servers** | All servers in the project, with how many are critical or have warnings. See [server status](#server-status). |
| **Sites** | All sites on those servers, with how many have a failed latest deployment. |
| **Pending updates** | Packages the next update run installs: regular updates and approved held-back packages. The note shows how many are security updates. |
| **Reboot required** | Servers that need a restart. The note shows how many kernel updates are waiting. |
| **Certificates expiring** | Certificates that expire within 14 days or have expired. A certificate that covers several domains counts once. |

## Needs Attention

This card lists the problems in the table below. Click a row to go to the page where you can fix it.

A disconnected server, or one whose installation failed, is critical too but has no row here. Look for it in the [Servers](#server-status) table.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-needs-attention.dark.webp" />
  <img src="images/dashboard/dashboard-needs-attention.light.webp" alt="Open problems sorted by severity, each with its server and age" width="816" height="528" loading="lazy" />
</picture>

Critical problems come first, then warnings, in the order of this table. Problems of the same type are sorted newest first. Stopped services and failed service installations are sorted together.

| Problem | Level | Shown when | Opens |
| --- | --- | --- | --- |
| **Disk almost full** | Critical | Disk usage is 90% or more | Server's [Monitoring](./servers/monitoring.md) |
| **Service stopped** | Critical | A service is stopped or has failed. Disabled services are not listed. | Server's [Services](./servers/services.md) |
| **Service installation failed** | Critical | Vito could not install a service on the server | Server's [Services](./servers/services.md) |
| **Deployment failed** | Critical | The latest deployment of a site failed | The site |
| **Not reporting** | Warning | A ready server has a Remote Monitor or Vito Agent service, but its last reading is at least 15 minutes old. A server that never sent one is listed 15 minutes after the service was installed. | Server's [Monitoring](./servers/monitoring.md) |
| **Security updates pending** | Warning | The next update run has security updates to install | Server's [Updates](./servers/security.md#updates) |
| **Reboot required** | Warning | The latest reading says the server needs a restart | Server's [Overview](./servers/overview.md) |
| **Repository key expiring** | Warning | The signing key of an enabled repository Vito installs for a service expires within 30 days or has expired | Server's [Repositories](./servers/security.md#repositories) |
| **Certificate expiring** | Warning | A certificate expires within 14 days or has expired | Site's [Domains](./sites/domains.md), or the server's [SSL](./servers/ssl.md) page for a server certificate |
| **Packages held back** | Warning | Held-back packages are waiting for your approval | Server's [Updates](./servers/security.md#approving-held-back-upgrades) |

While a server is not ready, for example because it is disconnected, its rows open the server's overview instead.

For a server certificate, the row shows the **recorded expiry**: the date Vito last saw. The daily SSL expiry check does not cover these certificates, so the date can be out of date if you replaced the certificate outside Vito.

The age on the right depends on the problem:

- **Disk almost full** and **Reboot required**: how long the readings have shown the problem. **over 7 days** means at least that long, because the problem was already there in the oldest reading Vito looked at. Vito looks back 7 days at most.
- **Service stopped**, **Service installation failed** and **Deployment failed**: when the status last changed.
- **Not reporting**: when the last reading arrived. If Vito has no readings for the server, it is when the monitoring service was installed or last changed.
- **Security updates pending**, **Packages held back** and **Repository key expiring**: when Vito last checked the server.
- **Certificate expiring**: when the certificate came within 14 days of its expiry.

## Fleet Resources

This card shows the average CPU, memory and disk usage across your servers.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-fleet-resources.dark.webp" />
  <img src="images/dashboard/dashboard-fleet-resources.light.webp" alt="Average CPU, memory and disk usage of all servers over the last 7 days" width="400" height="528" loading="lazy" />
</picture>

- The large percentage is the current average of the servers that sent a reading in the last 15 minutes.
- The chart shows the average over time.
- **Peak** is the highest point a single server reached in the period, and its name. It is based on averages of 30 minutes, or 3 hours for 7 days, so a short spike can be higher than the peak.

Use the select at the top of the page to switch between **Last 24 hours** and **Last 7 days**. It only changes this card.

## Servers

The table lists every server in the project. Click a row to open the server.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-servers.dark.webp" />
  <img src="images/dashboard/dashboard-servers.light.webp" alt="The Servers table with usage, pending updates and status badges" width="1232" height="431" loading="lazy" />
</picture>

| Column | What it shows |
| --- | --- |
| **CPU** | The last 24 hours as a line, and the latest reading |
| **Memory**, **Disk** | The latest reading. The bar is amber from 70% and red from 90%. |
| **Load** | The latest load average |
| **Sites** | The number of sites on the server |
| **Updates** | Pending updates, and how many are security updates |
| **Status** | A badge for each problem, or **Healthy** |

A **—** means there is no reading from the last 15 minutes, for example because the server is offline, is not reporting, or has no monitoring service.

### Server Status

- **Critical**: the disk is at 90% or more, a service is stopped, has failed or could not be installed, the server is disconnected, or its installation failed.
- **Warning**: the server is not reporting, security updates are pending, a reboot is required, or a repository signing key is expiring or has expired.
- **Healthy**: none of the above.

When a monitored server stops sending readings, its disk alert goes away after 15 minutes, because Vito no longer knows the current usage. A ready server then shows **Not reporting** instead of **Healthy**. A server with no monitoring service, or with a disabled one, can still read **Healthy**: Vito has no usage figures for it.

Failed deployments, expiring certificates and held-back packages are listed under [Needs attention](#needs-attention) but do not change the status of the server. A server that is still installing is not counted in any of the three.

## Sites

Sites are grouped by server, with a colored dot for the status of each one.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-sites.dark.webp" />
  <img src="images/dashboard/dashboard-sites.light.webp" alt="Sites grouped by server with their status" width="1232" height="322" loading="lazy" />
</picture>

| Status | Meaning |
| --- | --- |
| **Healthy** | No problems found |
| **Warning** | A certificate expires within 14 days or has expired |
| **Error** | The latest deployment failed, or the installation failed |
| **Deploying** | A deployment is running, or the site is being installed or deleted |

A site shows one status. A failed deployment or installation comes first, then a running one, then an expiring certificate.

## How Fresh the Data Is

The Dashboard reads what Vito has already stored. Opening it never connects to your servers, so it shows the state from the last reading or check. To stay fast, Vito also keeps the results for a short time:

| Data | Kept for up to |
| --- | --- |
| Tiles, problems, and the current state of servers and sites | 60 seconds |
| 24-hour charts | 5 minutes |
| 7-day charts | 15 minutes |

**Updated … ago** at the top shows the age of the older of the health data and the selected [Fleet resources](#fleet-resources) charts. With **Last 7 days** selected, it does not cover the CPU lines in the Servers table, which always use the separately stored 24-hour data. The page does not refresh by itself: reload it to get newer data.
