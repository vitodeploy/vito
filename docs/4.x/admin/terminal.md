# Terminal

## Introduction

Some of your Vito instance can be managed from the command line. These commands are run on the Vito
host itself, from the project root (for example `/home/vito/vito`). For the Docker version, run them
inside the container as `www-data`, so the files they create stay readable by Vito, for example
`docker exec -u www-data <container> php artisan logs:clear`.

## Clear Logs

Delete all server logs from the database.

```bash
php artisan logs:clear
```

## Create User

Create a new user for your Vito instance. The role defaults to `admin`. The command asks for the password
with a hidden prompt. For automation, pipe it in with `--password-stdin` so it never shows up in the process list.

```bash
php artisan user:create [name] [email] [--role=admin]
printf '%s' "$PASSWORD" | php artisan user:create [name] [email] --password-stdin
```

Passing the password as a third argument still works but is deprecated, because other users on the machine can
read process arguments.

## Delete older metrics

Delete older monitoring metrics from the database to keep it lean.

```bash
php artisan metrics:delete-older-metrics
```

## Generate SSH Keys

Vito has a default public/private SSH key pair created on installation. These keys are used to
connect to Custom servers for the first time, and are then removed from the target server. You can
re-generate them if needed.

```bash
php artisan ssh-key:generate {--force} {--upgrade}
```

`--force` replaces the keys. `--upgrade` replaces keys from before version 4.4.0 once. Vito runs it for you after an update and every
hour, but never replaces your keys a second time.

The keys are located in the `storage` directory.

:::warning
If you put the public key on new machines with a script or an image, use the new key there after you replace it. Servers that are
already in Vito are not affected.
:::

To use a private key of your own, or the one from before version 4.4.0, store it as `ssh-private.pem` in the `storage` directory,
readable only by the user of Vito. Then let Vito write the public key for it:

```bash
php artisan ssh-key:generate --upgrade
```

## Maintenance commands

Vito runs a number of background tasks on a schedule (for example checking server connections,
collecting metrics, and renewing certificates). You normally never need to run these yourself, but it
can be useful to trigger one manually, for example to force an immediate check rather than waiting for
the next scheduled run.

### Rotate server SSH keys

Custom servers added before version 4.4.0 used the SSH key of the instance. Vito gives each of them its own key pair every hour and
keeps the previous key on the server until you remove it. This command starts the rotation and lists the state of every custom server.

```bash
php artisan servers:rotate-keys
```

The hourly run also starts [scheduled rotations](./server-keys.md#schedules) and removes previous keys whose time has passed, for servers
of every provider. Instance admins can do all of this in the panel on the [Server Keys](./server-keys.md) page, and see a notice while a
server needs their attention.

| State | Meaning |
|---|---|
| Waiting, Offline | Vito rotates the key as soon as it can reach the server. |
| Failed, tries again | The server still uses its previous key. Vito tries again every hour. |
| Held | Vito is not sure that this is the right machine. Check the server first. Delete it if you do not know it. |
| Skipped, the installation failed | Vito never rotates these. Delete the server. |
| Key file missing | Vito has no key for this server and cannot log in to it. |
| Has its own key, previous key not removed | The server works with its own key. |
| Done | Nothing is left to do. |

If two servers turn out to be the same machine, delete the one you do not know. Then rotate the key of the held server:

```bash
php artisan servers:rotate-keys --server=ID
```

[Export Vito](./export-import), then remove the previous key from every server that has its own key:

```bash
php artisan servers:rotate-keys --finish
```

Do this on the day of the update. **Until then, the old shared key still opens your servers.** Do not wait for servers that are offline or held:
run the command again when they have their own key.

:::warning
Exports and backups made before the rotation cannot log in to these servers after you remove the previous key.
:::

### Check server connections

Re-check the SSH connection status of all servers.

```bash
php artisan servers:check
```

### Check for server updates

Check each server for available OS package updates.

```bash
php artisan servers:check-updates
```

### Check pending domains

Check DNS resolution for hosted domains that are still pending, activating any that now resolve.

```bash
php artisan domains:check-pending
```

### Sync GitHub App installations

Reconcile your local GitHub App source controls with the installations on GitHub. This is the same
action as the **Sync** button on the [GitHub App](/docs/4.x/admin/github-app) page.

```bash
php artisan github-app:sync
```