# Dashboard

## Introduction

The **Dashboard** shows the health of every server and site in the current project on one page: the problems Vito knows about, what needs attention soon, and how busy your servers are.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard.dark.webp" />
  <img src="images/dashboard/dashboard.light.webp" alt="The Dashboard with summary tiles, open problems, fleet resources, servers and sites" width="1328" height="1640" loading="lazy" />
</picture>

To open it, click the Vito logo or the **Dashboard** icon at the top of the sidebar. It is the page at `/` of your Vito instance. Signing in takes you there too, unless you were sent to the login page from another page: then you return to that page.

The Dashboard covers one project at a time. When you [switch projects](./settings/projects.md#switching-projects), it shows the project you switched to. Everyone with access to the project can see it, whatever their [role](./settings/projects.md#project-roles). [Applications](./applications/concepts.md) are not included.

:::info
CPU, memory and disk figures, and the disk and reboot alerts, need a [monitoring service](./servers/monitoring.md) on the server. Vito also uses it to notice a service that stopped. Update counts come from the last [update check](./servers/security.md#updates): the daily one, one you start with **Check for updates**, or the one after an update run.
:::

## Summary Tiles

| Tile | What it counts |
| --- | --- |
| **Servers** | All servers in the project, with how many are critical or have warnings. See [server status](#server-status). |
| **Sites** | All sites on those servers, with how many have a failed latest deployment. A site whose installation failed is not in that number. |
| **Pending updates** | Packages the next update run installs: regular updates and approved held-back packages. Kernel updates are not included. The note shows how many are security updates. **unchecked** counts the servers that no update check has succeeded on yet, leaving out servers that are disconnected, still installing or failed to install. |
| **Reboot required** | Servers that need a restart, according to their last reading. If kernel updates are waiting on any server, the note shows how many. |
| **Certificates expiring** | Certificates that expire within 14 days or have expired: those used by a site's domain, and the [server certificates](./servers/ssl.md). A certificate that covers several domains counts once. |

## Needs Attention

This card lists the problems in the table below. Click a row to go to the page where you can fix it. When there are more problems than fit, click **N more** at the bottom of the card to scroll down, and **Back to top** at the end of the list to return.

Some problems have no row of their own here: a disconnected server, or one whose installation failed, shows in the [Servers](#server-status) table.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-needs-attention.dark.webp" />
  <img src="images/dashboard/dashboard-needs-attention.light.webp" alt="Open problems sorted by severity, each with its server and age" width="816" height="528" loading="lazy" />
</picture>

Critical problems come first, then warnings, in the order of this table. Problems of the same type are sorted newest first, except certificates and repository keys: the most urgent comes first, so expired ones are at the top. Stopped services and failed service installations are sorted together.

| Problem | Level | Shown when | Opens |
| --- | --- | --- | --- |
| **Disk almost full** | Critical | Disk usage is 90% or more in a reading from the last 15 minutes | Server's [Monitoring](./servers/monitoring.md) |
| **Service stopped** | Critical | A service is stopped or has failed. Disabled services are not listed. | Server's [Services](./servers/services.md) |
| **Service installation failed** | Critical | Vito could not install a service on the server | Server's [Services](./servers/services.md) |
| **Deployment failed** | Critical | The latest deployment of a site failed | The site |
| **Site installation failed** | Critical | Vito could not install a site. If its latest deployment failed too, only this row is shown. | The site |
| **Not reporting** | Warning | A monitored server has sent no reading for 15 minutes. See [Not reporting](#not-reporting). | Server's [Monitoring](./servers/monitoring.md) |
| **Security updates pending** | Warning | The next update run has security updates to install. Kernel updates do not count. | Server's [Updates](./servers/security.md#updates) |
| **Reboot required** | Warning | The last reading, however old, says the server needs a restart | Server's [Overview](./servers/overview.md) |
| **Repository key expiring** | Warning | The signing key of an enabled repository Vito installs for a service expires within 30 days or has expired | Server's [Repositories](./servers/security.md#repositories) |
| **Certificate expiring** | Warning | A certificate used by a site's domain, or a server certificate, expires within 14 days or has expired | Site's [Domains](./sites/domains.md), or the server's [SSL](./servers/ssl.md) page for a server certificate |
| **Packages held back** | Warning | Held-back packages are waiting for your approval. Ignored ones do not count. | Server's [Updates](./servers/security.md#approving-held-back-upgrades) |

While a server is disconnected, still installing or failed to install, its rows open the server's overview instead. While a site is not ready, its certificate row opens the site.

**Deployment failed** looks only at the newest deployment of a site. Rollbacks are not considered: rolling back to an older release does not create a deployment, so a rollback that is running or has failed is not shown, and a failed deployment stays listed after a successful rollback until the next deployment. A rollback also restarts the age of the row.

For a server certificate, the row shows the **recorded expiry**: the date Vito last saw. The daily SSL expiry check does not cover these certificates, so the date can be out of date if you replaced the certificate outside Vito.

The age on the right depends on the problem:

- **Disk almost full** and **Reboot required**: since when the readings have shown the problem without a break. **over**, for example **over 7 days**, means at least that long, because the problem was already there in the oldest reading Vito looked at. Vito looks back 7 days at most, and shows no age if the last reading is older than that.
- **Service stopped**, **Service installation failed**, **Deployment failed** and **Site installation failed**: when Vito last updated the service, deployment or site, normally when it stopped or failed.
- **Not reporting**: when the last reading arrived. If Vito has no stored readings for the server, it is when the monitoring service was installed or last changed, or when you last used **Reset** on the Monitoring page.
- **Security updates pending**, **Packages held back** and **Repository key expiring**: when Vito last checked the server for updates.
- **Certificate expiring**: when the certificate came within 14 days of its expiry.

### Not Reporting

A server is **Not reporting** when all of these are true:

- Its status is **Ready**. A server that is updating, disconnected or installing is not marked.
- It has a ready Remote Monitor or Vito Agent service. A disabled service, or a plugin's own monitoring service, does not count. A Vito Agent you stopped is listed as **Service stopped** instead.
- Its last reading is at least 15 minutes old. If Vito has no stored readings for it, the monitoring service must have been installed or last changed, or its metrics deleted with **Reset** on the Monitoring page, at least 15 minutes ago.

After an update or an outage of 15 minutes or more, a server can show **Not reporting** until its next reading arrives, usually within a minute or two. To fix a server that stays this way, see [A server is not reporting](./servers/monitoring.md#a-server-is-not-reporting).

A server can show **Not reporting** and **Reboot required** together, because the reboot alert uses the last reading, whatever its age. The disk alert does not: it goes away after 15 minutes without a reading, because Vito no longer knows the current usage.

## Fleet Resources

This card shows the average CPU, memory and disk usage across the servers in the project that send readings.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-fleet-resources.dark.webp" />
  <img src="images/dashboard/dashboard-fleet-resources.light.webp" alt="Average CPU, memory and disk usage of all servers over the last 7 days" width="400" height="528" loading="lazy" />
</picture>

- The large percentage is the current average of the servers that sent a reading in the last 15 minutes, or **—** if none did.
- The chart shows the average over time. It only covers the readings Vito still stores, see [Data retention](./servers/monitoring.md#data-retention).
- **Peak** is the highest point a single server reached in the period, with the name of that server. It is based on averages of 30 minutes, or 3 hours for 7 days, so a short spike can be higher than the peak.

Use the select at the top of the page to switch between **Last 24 hours** and **Last 7 days**. It only changes this card.

## Servers

The table lists every server in the project. Click a row to open the server. On a narrow screen, scroll the table sideways to see all columns.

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
| **Updates** | Pending updates, and how many are security updates. **Up to date** means the last check found nothing for the next update run to install. **Not checked** means no update check has succeeded on the server yet. Kernel updates and held-back packages you have not approved are not counted. |
| **Status** | A badge for each problem that affects the [server status](#server-status), or **Healthy** |

A **—** means there is no reading from the last 15 minutes, for example because the server is offline, is not reporting, or has no monitoring service. It can also mean that the reading does not include that figure.

### Server Status

The dot next to the name shows the worst status that applies:

- **Critical**: the disk is at 90% or more, a service is stopped, has failed or could not be installed, the server is disconnected, or its installation failed.
- **Warning**: the server is not reporting, security updates are pending, a reboot is required, or a repository signing key is expiring or has expired.
- **Healthy**: none of the above.

**Healthy** does not always mean Vito has recent usage figures. A server that is updating, has no Remote Monitor or Vito Agent service, or has it disabled is not marked [Not reporting](#not-reporting), so it can read **Healthy** with a **—** in the usage columns.

Failed deployments and site installations, expiring certificates and held-back packages are listed under [Needs attention](#needs-attention) but do not change the status of the server. A server that is still installing is not counted in any of the three, unless it already has a critical problem.

## Sites

Sites are grouped by server, with a colored dot for the status of each one. Servers without sites are not shown.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/dashboard/dashboard-sites.dark.webp" />
  <img src="images/dashboard/dashboard-sites.light.webp" alt="Sites grouped by server with their status" width="1232" height="322" loading="lazy" />
</picture>

| Status | Meaning |
| --- | --- |
| **Healthy** | None of the below. Other site alerts, such as a failed worker, are not included. |
| **Warning** | A certificate used by one of its domains expires within 14 days or has expired |
| **Error** | The latest deployment failed, or the installation failed |
| **Deploying** | A deployment is running, or the site is being installed or deleted |

A site shows one status. A failed installation comes first, then a failed deployment, then a running deployment or installation, then an expiring certificate.

## How Fresh the Data Is

The Dashboard reads what Vito has already stored. Opening it never connects to your servers, so it shows the state from the last reading or check. To stay fast, Vito also keeps the results for a short time. Servers and sites you add, rename or remove show up the next time you load the page.

| Data | Kept for up to |
| --- | --- |
| Tiles, problems, and the current state of servers and sites | 60 seconds |
| 24-hour charts, and the CPU lines in the Servers table | 5 minutes |
| 7-day charts | 15 minutes |

**Updated … ago** at the top shows the age of the older of the health data and the selected [Fleet resources](#fleet-resources) charts. With **Last 7 days** selected, it does not cover the CPU lines in the Servers table, which always use the separately stored 24-hour data. The page does not refresh by itself: reload it to get newer data.

### Loading and Errors

The server and site names and counts appear at once. Health data that Vito has not kept from a recent visit, and the charts, fill in after that: a grey placeholder means they are still loading, while **—** means there is no recent reading.

**Couldn't load the latest data.** appears when loading the health data or charts, switching the range, or reloading after a project change failed. Click **Retry** to request the same data again. What was already loaded stays on the page, and after a failed range switch the charts keep the previous range. The exception is a project change, for example in another tab: the page hides the data of the previous project until the new data arrives.
