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
- The encryption keys (`app-keys`): the instance's `APP_KEY` and the keys of the backup it imported.

:::warning
The backup contains your instance's private SSH key, its `APP_KEY` and the full database. Store it
somewhere secure and treat it as sensitive.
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

On an instance without an `.env` file, such as a Docker install, the environment variables stay as they
are and the `.env` of the backup is not used.
:::

:::info
Vito keeps the encryption keys of the backup and uses them to read the imported data, so the new
instance can have another `APP_KEY`. An export made on Docker before version 4.5.0 has no key: before
you import one, give the new instance the `APP_KEY` of the instance that made it.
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
