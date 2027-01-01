# Server Overview

## Introduction

The Overview page is the landing page for a server. It gives you a quick health check at a glance:
any alerts that need attention, basic monitoring stats, recent activity, and the common server
actions.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-overview.dark.webp" />
  <img src="../images/servers/server-overview.light.webp" alt="The server overview with monitoring stats and recent logs" width="1024" height="1072" loading="lazy" />
</picture>

## Monitoring stats

At the top of the page Vito shows summary cards for the server's core resources:

- **CPU Load**
- **Memory Usage**
- **Disk Usage**

Each card reflects the latest collected metric and links through to the
[Monitoring](/docs/4.x/servers/monitoring) page, where you can see the full history and more detailed
charts.

:::info
Monitoring stats are collected by the Vito agent on the server. If the agent is not installed or is
out of date, some stats may be empty.
:::

## Recent logs

Below the stats, the Overview lists the server's most recent logs (provisioning steps, service
actions, and other operations Vito has run). The full history is available on the
[Logs](/docs/4.x/servers/logs) page.

## Server actions

The actions menu in the top right of the server pages gives you quick access to common operations:

- **Check connection** - re-checks that Vito can reach the server over SSH and updates its status.
- **Restart** - reboots the server.
- **Check for updates** - asks the server how many OS package updates are pending.
- **Update** - installs the pending OS package updates. This is only available when updates are
  available.

## Server alerts

Vito surfaces **server alerts** to flag conditions that need your attention. They appear at the top
of the server's pages and on the servers listing, and each includes a call to action so you can
resolve it quickly. Alerts update in real time and clear automatically once the underlying condition
is resolved. The [Dashboard](/docs/4.x/dashboard) lists problems such as full disks,
stopped services, failed deployments and pending security updates for all servers in the project
together.

The following alerts can appear:

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-alerts.dark.webp" />
  <img src="../images/servers/server-alerts.light.webp" alt="Server alerts for package updates, held-back upgrades awaiting approval and a kernel update awaiting approval" width="1008" height="259" loading="lazy" />
</picture>

### Restart required

Shown when the kernel or a critical package has been updated and the server needs a reboot to
complete the upgrade. Provides a **Restart** action.

On Ubuntu, Vito relies on the system's own reboot-required flag. Debian doesn't always set it, so on Debian servers Vito also compares the running kernel with the installed one: the alert appears when a newer kernel of the same flavour is installed, or when the running kernel's package has been updated in place.

### Package updates available

Shown when the server has pending OS package updates. It includes the number of packages the next
update run will install (regular updates plus approved held-back upgrades) and provides an **Update**
action to install them. If kernel updates are approved, the confirmation warns that the server will
restart after the update.

### Held-back upgrades need approval

Shown when packages are held back by a normal upgrade and have not been approved. Provides a
**Review** action that opens the [Updates](/docs/4.x/servers/security#updates) page, where you can
approve them.

### Kernel update

Shown when kernel updates are pending. Until they are approved it reads **Kernel update needs
approval** and provides a **Review** action. Once approved it reads **Kernel update approved** and
provides an **Update & restart** action: the next update run installs the kernel packages and then
restarts the server.

:::info
If **Check for updates** or **Update** fails with an APT error about a repository changing its
`Label` (or `Origin`/`Suite`/`Version`) value, see
[PHP › Troubleshooting](/docs/4.x/servers/php#troubleshooting) — the same underlying issue also
affects PHP installs, and the fix there resolves both.
:::
