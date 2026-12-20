# Security

## Introduction

Each server has a **Security** section that acts as a hardening dashboard. From here you can review your server's security posture, harden SSH, manage the firewall and Fail2ban, and enable automatic package updates.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-security.dark.webp" />
  <img src="../images/servers/server-security.light.webp" alt="Server security settings" width="1024" height="1118" loading="lazy" />
</picture>

Vito calculates an overall **security score** based on the controls below, and you can run an on-demand check to refresh the current state.

## Security Score & Check

The Security page shows a score summarizing how hardened the server is. Click **Check** to re-run the on-demand security check, which inspects the server's current SSH configuration and installed security services and updates the displayed state.

## SSH Hardening

You can toggle two SSH controls from the Security page:

- **Password Authentication**: disable SSH password authentication so the server only accepts key-based logins. This is strongly recommended.
- **Root Login**: disable direct root SSH login. This control is only available when Vito connects as a non-root user.

:::warning
Make sure key-based access works before disabling password authentication, otherwise you could lock yourself out.
:::

## Firewall

If the server has no firewall yet, you can install [UFW](./firewall) directly from the Security page. Once installed, manage individual rules from the [Firewall](./firewall) section.

## Fail2ban

[Fail2ban](https://github.com/fail2ban/fail2ban) scans logs and bans IP addresses that show malicious signs, such as too many failed login attempts.

You can install and configure Fail2ban from the Security page with the following options:

- **maxretry**: number of failures before an IP is banned (default `5`).
- **findtime**: the window in which failures are counted, e.g. `10m`, `1h` (default `10m`).
- **bantime**: how long an IP stays banned, e.g. `10m`, `1h`, or `-1` for a permanent ban (default `10m`).
- **ignoreip**: a list of IP addresses or CIDR ranges to never ban (such as your own IP).

You can update these values later, or uninstall Fail2ban entirely, from the same page.

## Automatic Updates

You can enable automatic OS package updates on a schedule. When enabled, Vito runs unattended package updates on the server according to the schedule you set (a cron expression). You'll receive a notification when an automatic update completes.

:::info
Automatic updates apply OS package updates only. For upgrading installed services to new major versions, use the [Services](./services) page.
:::

## Updates

The **Updates** page, under **Security**, shows every package that can be upgraded on the server. Vito fills it in each time it checks for updates: on its periodic check, when you click **Check for updates**, and after every update run.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-security-updates.dark.webp" />
  <img src="../images/servers/server-security-updates.light.webp" alt="Available package updates grouped into regular, held-back and kernel updates" width="1024" height="1378" loading="lazy" />
</picture>

A banner at the top of the page shows the state of [automatic updates](#automatic-updates). When they are off, it warns that regular updates, approved held-back upgrades and approved kernel updates are only applied when someone runs **Update**, and links to **Enable automatic updates**. When they are on, it shows when the next run is due, with a **Change schedule** link.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-security-updates-auto.dark.webp" />
  <img src="../images/servers/server-security-updates-auto.light.webp" alt="Info banner showing when automatic updates run next" width="1008" height="104" loading="lazy" />
</picture>

Each package shows its current and candidate version, and a **security** badge when the new version comes from the distribution's security pocket (for example `noble-security`). Packages without the badge are regular bug-fix or feature updates.

Packages are split into three groups:

- **Regular updates**: packages a normal upgrade installs. Every update run applies them, whether you start it with **Update** or it runs on the [automatic updates](#automatic-updates) schedule.
- **Held-back upgrades**: packages a normal upgrade skips. This happens when the new version needs new dependencies or would remove a package, or when Ubuntu is still rolling the update out in phases. Previously, Vito counted these as available updates but never installed them, so the update count could never reach 0.
- **Kernel updates**: kernel packages that a normal upgrade would not install, usually because they bring in a new kernel. These are installed only once you approve them, followed by a restart, see [Kernel Updates](#kernel-updates). Kernel-related packages that upgrade in place, such as `linux-tools-common`, are listed as regular updates.

Packages pinned with `apt-mark hold` are excluded from every group, as Vito never upgrades them.

### Approving Held-back Upgrades

Each held-back package has a **Status**: **pending** (awaiting a decision), **approved** or **ignored**. Use the **⋮** menu at the end of the row to **Approve** a package, include it in the next update run (manual or scheduled), or **Revoke approval** before the run starts. **Approve all pending** in the card header approves every pending package at once; ignored packages are left as they are.

Approvals are one-shot: they are cleared when the next update run starts, whether or not the package installs. If the upgrade step itself fails, for example on an SSH or apt error, Vito puts back the approvals it used (errors after the packages were applied don't), except for packages that have a newer version or were ignored in the meantime. If a package is still held back after a completed run, approve it again to retry. Approvals for packages that are no longer held back are dropped on the next check.

If you'd rather wait, choose **Ignore**. An ignored package stays in the list but no longer counts towards the **held-back upgrades need approval** alert. This suits phased updates, which Ubuntu rolls out gradually: once the rollout reaches your server, the package becomes a regular update, the next update run installs it, and the ignore is dropped automatically. Approvals work the same way: an approval covers the version shown when you approved it. The update run installs exactly that version. If a newer version has appeared by the time the run starts, the package is skipped and returns to pending so you can approve the new version; kernel updates are skipped as a group. If a newer version is found by a check before the run, the approval is cleared and the package needs approving again. Kernel approval is cleared if any kernel package gets a newer version. Ignoring an approved package removes its approval. Choose **Unignore** to set it back to pending, or **Approve** to approve it directly.

An ignore applies to the version you ignored. If a newer version of the package is published while it is still held back, the ignore is cleared, its status returns to **pending**, and it counts towards the alert again.

:::info
An approved package is installed without removing any other package. Before installing, Vito checks each approved package, then the approved packages together. A package that would remove another package, or that apt can't plan, is skipped while the rest still install, and the Updates page shows **Skipped in an earlier update run** with the reason under the package until a newer version appears. If the approved packages only conflict together, all of them are skipped. A package whose install would also upgrade kernel packages is skipped too, even if the kernel update is approved in the same run: install the kernel update first, then approve the package again. The only removals an update run makes are the usual `apt-get autoremove` clean-up of automatically installed dependencies that nothing needs any more, which runs before the approved packages install.
:::

### Kernel Updates

Kernel updates need your approval too, but they are approved as a group. Click **Approve** on the **Kernel updates** card to install all pending kernel packages in the next update run, manual or scheduled, or **Revoke** to withdraw the approval before the run starts.

Each update run installs packages in a fixed order: the regular updates first, then the approved held-back upgrades, then the approved kernel packages. Like held-back upgrades, kernel packages are installed without removing any other package, and the approval is one-shot. They are checked as a group the same way: if the group would remove a package or can't be planned, every kernel package is skipped with the reason shown, the server is not restarted, and the held-back upgrades in that run still install.

When the run installs or upgrades at least one approved kernel package, Vito restarts the server afterwards to boot the new kernel. The server is unavailable for a minute or two while it restarts. If the kernel step installs nothing, for example because the packages were already upgraded by hand, the server is not restarted. Without an approved kernel update, an update run never restarts the server. An update started through the [API](../api.md) never installs kernel updates or restarts the server; the kernel approval stays in place for the next manual or scheduled update.

:::warning
While a kernel update is approved, every **Update** action warns that the server will restart, and its button reads **Update & restart**. Approve kernel updates when a short outage is acceptable, or before a scheduled update that runs at a quiet time.
:::

### Server Alerts

The updates also show up as [server alerts](./overview#server-alerts) at the top of the server's pages:

- **Package updates available**: the number of packages the next update run installs, that is the regular updates plus the approved held-back upgrades. Provides an **Update** action.
- **Held-back upgrades need approval**: the number of held-back upgrades that are not approved yet. **Review** opens the Updates page.
- **Kernel update needs approval**: kernel updates are pending but not approved. **Review** opens the Updates page.
- **Kernel update approved**: the server will restart after the next update run. Provides an **Update & restart** action.

### Notifications

When a new held-back or kernel update appears, Vito emails the owners and admins of the project with the new package names and a link to the Updates page. Each version is reported once, so the same updates don't trigger an email on every check. If a newer version of a pending or ignored package is published, Vito emails again.

### Configuration Files

Updates always run non-interactively. When a package ships a new version of a configuration file you have changed, such as `sshd_config`, Vito keeps your existing file instead of stopping at a prompt, so update runs can no longer hang waiting for input.
