# Update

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
