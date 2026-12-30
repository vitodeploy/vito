# Export & Import

## Introduction

Vito can export everything it has stored into a single backup file, and import it back into another
instance. This is useful for migrating to a new Vito instance, or for keeping a backup of your
current one.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/settings/admin-vito-settings.dark.webp" />
  <img src="../images/settings/admin-vito-settings.light.webp" alt="Vito settings" width="1024" height="273" loading="lazy" />
</picture>

## Export

From **Admin > Export & Import**, click **Export** to download a backup. The file is a zip named
`vito-backup-YYYY-MM-DD.zip` and contains:

- The Vito database (`database.sqlite`), which holds your servers, sites, projects, users, logs, and
  all other records.
- The instance's environment file (`.env`).
- The instance's SSH key pair (`ssh-public.key` and `ssh-private.pem`).
- The server key pairs.
- The stored server logs.

:::warning
The backup contains your instance's private SSH key and the full database. Store it somewhere secure
and treat it as sensitive.
:::

## Import

Click **Import** and upload a previously exported zip file to restore it.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/admin/admin-import.dark.webp" />
  <img src="../images/admin/admin-import.light.webp" alt="Importing a Vito backup" width="512" height="212" loading="lazy" />
</picture>

:::danger
Importing **replaces** the current database, environment file, SSH keys, key pairs, and server logs
with the contents of the backup. It is a full restore, not a merge. Only import into a fresh instance,
or one whose current data you are intentionally overwriting.
:::

:::info
Because the SSH key pairs are part of the backup, an imported instance can continue to connect to your
existing servers without re-adding them. Make a new export after you
[remove the previous keys of your servers](./terminal#rotate-server-ssh-keys), because older exports can no longer log in to them.
Make one after each [key rotation](./server-keys.md) too.

If the export was made before version 4.4.0, Vito replaces the instance's SSH key pair right after the import. Your servers keep
working, but new custom servers need the new public key.

If the export was made with an older version of Vito, run `php artisan migrate --force` after the import.
:::
