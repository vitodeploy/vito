# Server Keys

## Introduction

Vito logs in to each server with an SSH key. On **Admin > Server Keys**, instance admins see the key state of every server in every
project, rotate keys now or on a schedule, and remove previous keys.

A rotation gives the server a new key pair, checks that Vito can log in with it, and only then starts using it. Your own
[SSH keys](../servers/ssh-keys.md) on the server do not change.

## Rotate Keys

Select one or more servers and click **Rotate keys**, or use **Rotate key** in the menu of a server. Servers that are held, offline or
still installing are skipped, and Vito tells you which ones.

If a rotation fails, the server keeps its previous key and Vito tries again every hour.

:::warning
An export or backup of Vito made before a rotation has the previous key. It cannot log in to the server once that key is removed.
[Export Vito](./export-import.md) after each rotation.
:::

## Previous Keys

After a rotation, the previous key still opens the server until it is removed. You choose when that happens:

- Remove straight away
- Remove after 24 hours (default)
- Remove after 7 days
- Keep until I remove it

An hourly task removes the keys after 24 hours or 7 days, so a removal can be up to an hour late. If a server has more than one previous key, the latest choice
applies to all previous keys still on the server.

Before it removes a previous key, Vito logs in with the new key and checks that the new key differs from every previous key. If a check
fails, Vito keeps the previous key and shows the reason on this page. If Vito cannot tell the keys apart, or the key files do not
match or cannot be read, rotate the key again to fix it.

To remove a previous key yourself, use **Remove previous key** in the menu of the server, or **Remove previous keys** for the selected
servers or for all servers.

A previous key left by the automatic rotation after the update to version 4.4.0 stays until you remove it, or until a later rotation of that
server with a removal time removes all of its previous keys. That key can be the old shared key. Servers that do not have their own key
yet lose access if they are the same machine, and Vito warns you about them before you rotate, schedule or remove.

## Schedules

Select servers and click **Set schedule** to rotate their keys every 30, 60, 90 or 180 days, or every year. The interval counts from the
last rotation of each server. For a server that was never rotated, it counts from the age of its key.

- If the key is already older than the interval, Vito rotates it within the hour after you save the schedule.
- If a server is offline when its rotation is due, Vito tries again every hour.
- A schedule always removes the previous key: straight away, after 24 hours or after 7 days.

Choose **Never** to remove the schedule.

## States

| State | Meaning |
| --- | --- |
| Up to date | The server uses the key of its last rotation. |
| Never rotated | The server still uses its first key. |
| Previous key not removed | The new key is in use, and the previous key still opens the server. |
| Waiting | A rotation is requested and starts soon. |
| Held | Vito is not sure that this is the right machine. See [Held Servers](#held-servers). |
| Failed, tries again | The rotation failed. The server still uses its previous key. |
| Offline | A rotation is waiting or due, but Vito cannot reach the server. |
| Installing | The server is being installed. Its key cannot be rotated yet. |
| Installation failed | Vito never rotates the key of this server. Delete the server. |
| Key file missing | Vito has no key for this server and cannot log in to it. |

A server needs your attention when its rotation cannot finish by itself, or when a previous key will not be removed automatically,
or when a removal is due but Vito cannot reach the server. Vito removes that key as soon as the server is back.
The page lists these servers at the top.

## Held Servers

Vito does not rotate a key when it is not sure that it reached the right machine:

- Another server in Vito has the same address and port.
- The machine already has the key of another server.
- The public key on the machine is not the one Vito stored when it installed the server.

Click **Review** to see the reason. If two servers are the same machine, delete the one you do not know. If you checked the machine and it
is yours, click **Rotate anyway**. This only skips the check. The server still has to be online.

## Servers Created Through a Provider

You can also rotate the keys of servers that Vito created through a [server provider](../settings/server-providers.md). Vito changes the key
on the server, but not the copy at the provider.

:::danger
The provider keeps the original key. If you rebuild a server from the provider's console, the original key is put back and Vito can no
longer log in.
:::

- A new machine that you create from a snapshot can also get the original key.
- AWS and Lightsail also put the original key on their own login user, `ubuntu` or `admin`. It keeps working there until Vito removes the
  previous key.
- On Proxmox, cloud-init may put the original key back. We have not verified this.

## Command Line

The [`servers:rotate-keys`](./terminal.md#rotate-server-ssh-keys) command does the hourly work described on this page.
