# Update

## Before you update to 4.4.0

From 4.4.0, Vito checks the addresses it connects to. Look for connections that need a change:

| Connection | After the update | What to do |
| --- | --- | --- |
| GitLab, Gitea, S3, FTP, SFTP or Proxmox on a private network, created by a user who is not an instance admin, or no longer is, or whose account was deleted | Refused | Set `ALLOW_PRIVATE_NETWORKS=true` |
| Any of these on the Vito host itself | Refused, also for instance admins | Add its address and port to `ALLOWED_LOCAL_ADDRESSES`. If an instance admin did not create it, also set `ALLOW_PRIVATE_NETWORKS=true` |
| Slack or Discord compatible webhook on a private network, for example Mattermost | Refused, also for instance admins | Add its address and port to `ALLOWED_LOCAL_ADDRESSES`. If an instance admin did not create it, also set `ALLOW_PRIVATE_NETWORKS=true` |
| An address that redirects to another one, for example `http://` to `https://` | Refused | Connect the final address |
| A name that has both allowed and refused addresses, for example a public and a private one | Refused | Connect the IP address, or give the service a name with only allowed addresses |

What you see when an address is refused:

- **Scheduled backups keep running**, because your servers upload them. Downloading one in Vito, and changing the
  connection settings of the storage provider, shows the reason.
- **Sites keep deploying**, without the commit details. The repository and branch lists show the reason. Deployments of
  a specific commit and of application environments fail with the reason.
- **Some deploy keys and webhooks stay at the refused source control.** Remove these there by hand: the deploy key of a
  component you deleted, or of a site or an application you moved to another source control, and the webhook of a
  repository that nothing deploys automatically any more. Keep the deploy key if the new connection points to the same
  GitLab or Gitea and the same repository, for example because an instance admin connected it again. It can be the same
  key, and removing it stops deployments.
- **Notifications are not sent.** The channel shows a warning with the reason in the list of notification channels.
- **Proxmox**: creating a server shows the reason. Existing servers keep running. If you delete one in Vito, its VM stays on
  Proxmox and Vito notifies you, as for every failed deletion.

See [Services on private networks](./configuration#services-on-private-networks) for the settings.

## Update VPS

If you've installed VitoDeploy on a VPS, you can update it by running the bundled update script from the
project directory as the `vito` user:

:::warning
Make sure you run this as the `vito` user. If you logged in via the `root` user then switch to it first with
`su vito`.
:::

```sh
cd /home/vito/vito
bash scripts/update.sh
```

The script discards any local changes, checks out the latest stable `4.x` tag, installs dependencies, runs
migrations, clears and rebuilds the cache, and restarts the workers.

:::info
If your instance still runs PHP 8.4, the update moves it to PHP 8.5 from packages.sury.org and switches Nginx and the
workers over. PHP 8.4 stays installed but its FPM service is stopped. Any extra PHP 8.4 extensions you installed are
installed for PHP 8.5 too. PHP 8.5 starts with fresh `php.ini` and pool files, so copy any custom settings from
`/etc/php/8.4` to `/etc/php/8.5` yourself. If a step fails, Vito keeps running on PHP 8.4 and the next update tries
again.
:::

:::info
By default the script only updates to stable releases. To update to pre-releases, pass the `--beta` or
`--alpha` flag:

```sh
bash scripts/update.sh --beta
```

To get from 4.4.0-beta-1 or older to 4.4.0, run the script without a flag. With `--beta` or `--alpha` it stays on the last beta.
:::

## Update Docker

If you've installed VitoDeploy on a docker container, You just need to pull the latest version and recreate the
container

Pull the latest version:

```sh
docker pull vitodeploy/vito:latest
```

And then recreate the container!

:::info
To get the `alpha` or `beta` releases of VitoDeploy you can use the version tags like `vitodeploy/vito:4.0.0-beta-10` or use the `4.x` tag to get the latest code on the `4.x` branch.
:::

## Update to 4.4.0

:::danger
**On Docker, check your admin accounts.** Earlier versions created an admin at every start: `vito@vitodeploy.com` with the password `password`
if `EMAIL` and `PASSWORD` were not set. If you never set `PASSWORD`, or set it to `password`, change the password now.
If you changed your email in Vito, an admin with the old email and password may exist again. Delete it in **Admin > Users**.
:::

The first update to 4.4.0 replaces the SSH key pair of your Vito instance once.

- Servers that are already in Vito keep working. Each custom server gets its own key, see
  [Rotate server SSH keys](/docs/4.x/admin/terminal#rotate-server-ssh-keys).
- **If you put Vito's public key on new machines with a script, a template or an image, switch it to the new key.** The create server
  form shows it.
- If you prepared a machine with the old public key but did not add it to Vito yet, add the new key to it.
- Vito keeps the old private key as `previous-ssh-private.pem` in the `storage` directory. Your servers in Vito do not need it. Delete
  it when no new machine depends on the old public key any more. Until then you can
  [put it back](/docs/4.x/admin/terminal#generate-ssh-keys).
- If you restore an older backup by copying its files over a newer `storage` directory, Vito keeps the old key pair. Replace it with
  `php artisan ssh-key:generate --force`.
