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
connect to Custom servers to authenticate, and are then removed from the target server. You can
re-generate them if needed.

```bash
php artisan ssh-key:generate {--force} {--upgrade}
```

`--force` replaces the keys. `--upgrade` replaces them only if they were created before version 4.4.0. Vito runs it for you after an
update.

The keys are located in the `storage` directory.

:::warning
If you put the public key on new machines with a script or an image, use the new key there after you replace it. Servers that are
already in Vito are not affected.
:::

## Maintenance commands

Vito runs a number of background tasks on a schedule (for example checking server connections,
collecting metrics, and renewing certificates). You normally never need to run these yourself, but it
can be useful to trigger one manually, for example to force an immediate check rather than waiting for
the next scheduled run.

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