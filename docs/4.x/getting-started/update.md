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
  repository that nothing deploys automatically any more.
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
By default the script only updates to stable releases. To update to pre-releases, pass the `--beta` or
`--alpha` flag:

```sh
bash scripts/update.sh --beta
```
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
