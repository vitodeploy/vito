# Backups

## Introduction

Vito provides a simple interface so you can backup your server's files, directories or even databases.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-backups.dark.webp" />
  <img src="../images/servers/server-backups.light.webp" alt="Database backups of a server" width="1024" height="265" loading="lazy" />
</picture>

## Storage Provider

In order to start backing up, you need to first configure a storage provider where the backups will be stored.

See [Storage Providers](../settings/storage-providers.md) documentation for more information.

:::warning
Dropbox accepts backup files up to 150 MiB. A larger backup fails, so use another storage provider for it.
:::

## Database Backups

Navigate to the `Backups` section in the server's menu and click on the `Create Backup` button. Select `Database` as backup type and then select the database to backup and storage provider and how many backups you want vito to keep and then backup interval and start the backup.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-backups-create.dark.webp" />
  <img src="../images/servers/server-backups-create.light.webp" alt="The create backup form" width="768" height="600" loading="lazy" />
</picture>

On a server with more than one database service, the databases are grouped by service. The chosen database decides
which engine takes the backup.

Vito will backup the selected databases into the connected storage provider automatically when you choose one of the predefined intervals.

Database dumps are streamed directly into a compressed `.sql.gz` archive as they are created. Nothing uncompressed is written to disk first, so backups use minimal space on your server and upload faster. MySQL and MariaDB dumps are taken with a consistent, non-locking snapshot (`--single-transaction`), so backing up your transactional (InnoDB) tables does not interrupt your application. Non-transactional engines such as MyISAM are not covered by this snapshot and may briefly lock during the dump.

ClickHouse databases are backed up with ClickHouse's own `BACKUP` command into a compressed `.tar.gz` archive. The archive is written to the server's disk before it is uploaded.

Vito's scheduled backup worker runs every minute and triggers each backup whose interval is due, so the predefined intervals (hourly, daily, weekly, monthly), `Every Minute`, and custom cron expressions are all run automatically. You can also trigger any backup on demand at any time with the **Run** action on the backup.

:::info
Older backups are deleted automatically based on the number of backups you want to keep. See [How Many Backups Are Kept](#how-many-backups-are-kept).
:::

### Faster compression with pigz

By default, Vito compresses database dumps with `gzip`, which is single-threaded. For large databases the compression step can become the slowest part of a backup.

If [`pigz`](https://zlib.net/pigz/) (a parallel, multi-core drop-in replacement for gzip) is installed on the server, Vito detects it automatically and uses it instead — compressing across all available CPU cores and significantly reducing backup time on large databases.

Install it on the server with:

```bash
sudo apt install pigz
```

:::tip
Installing `pigz` is completely optional. If it is not installed, Vito falls back to `gzip` automatically. The output format is identical either way (a standard `.sql.gz` archive), so backups created with or without `pigz` restore the same way — there is nothing else to configure. ClickHouse compresses its own backups and doesn't use `pigz`.
:::

### Large databases

A single backup run has a time limit (60 minutes by default). Very large databases may need more time. You can raise the limit by setting `BACKUP_RUN_TIMEOUT` (in seconds) in your Vito instance's `.env` file:

```dotenv
BACKUP_RUN_TIMEOUT=7200
```

The limit also applies to restores. Before you lower it again, wait until running backups and restores have finished.

Installing `pigz` (see above) and the streamed compression also help large dumps finish well within the limit.

## Restore Database Backup

To restore a database backup, navigate to the `Backups` section and find the backup you want to restore and then navigate to its files by selecting the actions dropdown and then `Files`.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-backup-files.dark.webp" />
  <img src="../images/servers/server-backup-files.light.webp" alt="The files of a backup" width="1024" height="778" loading="lazy" />
</picture>

In the files section, select the backup file you want to restore and then click on the `Restore` button.

Select the target database and then click on the `Restore` button.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-backups-restore.dark.webp" />
  <img src="../images/servers/server-backups-restore.light.webp" alt="Restoring a backup file" width="448" height="338" loading="lazy" />
</picture>

:::tip
You can restore a database backup to another database.
:::

The target list only shows databases of the engine the backup was taken from. A MySQL backup can't be restored into a
PostgreSQL database.

:::warning
Restoring a ClickHouse backup replaces the whole target database. Vito deletes the database first, including tables that are
not in the backup, and then restores the backup in its place. Vito first checks that the backup file is a complete archive, and
leaves the database as it is if the check fails. If the restore fails after that check, the data of the target database can be lost.
:::


:::warning
Everything in a backup file runs with full database rights on the target server: as the `root` user on MySQL and MariaDB, as the superuser `postgres` on PostgreSQL, and as the `default` administrator on ClickHouse. Restore a backup to another server only if you trust the server it was taken from.
:::

:::warning
Database backups created in **v3.x are stored as `.zip` and cannot be restored in v4.x**. v4 stores database backups as compressed `.sql.gz` archives and can only restore backups created in v4. After upgrading, take a fresh database backup so you have a restorable v4 copy. See [Breaking Changes](../prologue/breaking-changes#database-backup-format) for details. (File/directory backups are unaffected.)
:::

## Download Backup Files

To keep an offline copy of a backup, open the backup's **Files** page and select **Download** from the actions menu of a completed backup file. You need write access to the project.

Downloading is supported for all built-in storage providers: **Local**, **FTP**, **SFTP**, **Amazon S3 / S3-compatible**, and **Dropbox**. Database backups are downloaded as `.sql.gz` files (`.tar.gz` for ClickHouse), and file/directory backups as `.tar.gz` archives. Downloads are available for files with status `created`, `restored`, or `restore_failed`.

Vito streams the existing archive to your browser over an authenticated request, without staging a copy on the Vito controller or loading the entire archive into memory. Local archives are read from the managed server over SFTP; other archives are read directly from the configured storage provider. The Vito controller must be able to reach that server or provider. No restore takes place, and the original backup is left unchanged. Only members authorized to view backup files can download them.

Missing archives return a not-found error. Downloads include the archive's size so browsers can detect interrupted transfers. Changing a storage provider's path does not move existing archives; keep the path pointing at the archives you want to download.

Local and SFTP downloads use a 60-second read timeout to stop stalled transfers. Set `BACKUP_DOWNLOAD_READ_TIMEOUT` in your Vito instance's `.env` file to adjust it. This timeout applies to each SFTP packet, not the total download duration; values below one second are treated as one second.

:::warning
Keep downloaded archives secure: database dumps and site file backups may contain personal data, credentials, and other sensitive information. Consider encrypting your off-server copies.
:::

## File/Directory Backups

Navigate to the `Backups` section in the server's menu and click on the `Create Backup` button. Select `File Backup` as backup type and then enter the path on your server that you want to backup and storage provider and how many backups you want vito to keep and then backup interval and start the backup.

Vito will compress the given path with `tar` and then upload it to the connected storage provider automatically when you choose one of the predefined intervals.

:::info
Older backups are deleted automatically based on the number of backups you want to keep. See [How Many Backups Are Kept](#how-many-backups-are-kept).
:::

## Restore File/Directory Backup

To restore a file/directory backup, navigate to the `Backups` section and find the backup you want to restore and then navigate to its files by selecting the actions dropdown and then `Files`.

In the files section, select the backup file you want to restore and then click on the `Restore` button.

Select the target path on your server and then click on the `Restore` button.

:::warning
Target path is the final path the file/directory will be restored to. For example if you have backed up `/home/vito/your-site.com`, and you want to restore it to `/home/vito/other-site.com`, you need to enter `/home/vito/other-site.com` as target path.

If there was `index.php` inside `your-site.com`, it will be now in `/home/vito/other-site.com/index.php`.
:::

## Backup File Names

Every new backup file name contains the ID of its backup, the time of the run and random characters. This keeps files apart, even when several backups of the same database or folder name share a storage provider:

```
site-a-wordpress-12-20260619100000-k3x9qa.sql.gz
```

| Part | Meaning |
|------|---------|
| `site-a` | Your optional prefix |
| `wordpress` | The database name, or the last part of the backed up path. Very long names are shortened |
| `12` | The ID of the backup in Vito |
| `20260619100000` | The date and time of the run in UTC |
| `k3x9qa` | Six random characters |

Files are stored in a folder named after the database or the last part of the path.

To tell backups apart at a glance, set **File Name Prefix** when you create or edit a backup. It can contain up to 50 letters, numbers, dashes and underscores, and is saved in lowercase.

:::info
Changing the prefix only affects new backup files. Existing files, including those created before Vito added the ID and the random characters, keep their names and can still be restored, downloaded and deleted.
:::

## How Many Backups Are Kept

Vito deletes the oldest backups only after a new one is stored successfully. While a backup runs, your storage therefore holds one file more than the number you chose, so leave room for it.

- **Failed or unfinished runs** don't count as backups and never cause a good backup to be deleted.
- **Failed entries** stay in the files list until they are no longer among the latest runs. If you keep 5 backups, a failed entry is removed after the next successful backup once there are 5 newer runs. Vito also deletes anything the failed run left in your storage. If your storage refuses that, the entry stays, shows the reason, and Vito tries again after later successful backups.
- **A backup that is being restored** is not deleted, and you can't delete it by hand until the restore ends. If it is due for deletion, it goes after a later successful backup.
- **A backup whose last restore failed** doesn't count either, because its file may be missing. It goes once there are enough newer backups.
- **A lower number to keep** takes effect after the next successful backup.
- **Files that couldn't be deleted** are marked `delete_failed`, don't count, and are not retried. Delete them yourself from the files list.

## Enabling & Disabling Backups

You can pause a scheduled backup without deleting it. Open the actions dropdown on a backup and choose **Disable** to stop it from running on its schedule, and **Enable** to resume it. A disabled backup is clearly marked in the backups list.

This is useful when you want to temporarily stop a schedule — for example during maintenance or a large migration — without losing the backup's configuration and history.

:::info
Disabling a backup only stops future scheduled runs. The backup files you have already created remain in your storage provider and can still be restored.
:::

## Backup Failures & Notifications

If a backup or restore fails, Vito records what went wrong and surfaces it instead of failing silently:

- The failed backup file is marked as failed in the backups list, and you can hover the error indicator next to its status to see the reason.
- A notification is sent to your configured [notification channels](../settings/notification-channels.md) when a backup fails, and when a restore fails.

A failed run does **not** disable the schedule — Vito will try again at the next interval. If a backup job is interrupted (for example the server is rebooted mid-run), Vito automatically reconciles any backup left in a stuck state and marks it as failed so it no longer appears to be in progress.
