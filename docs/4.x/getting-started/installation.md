# Installation

## Install via Docker

Vito provides a single docker image that you can install it easily!

:::info
`WS_BROADCAST_SECRET` is optional but **recommended for production**. It is used to authenticate
realtime WebSocket broadcasts. If you do not set it, Vito falls back to `APP_KEY` and logs a
deprecation warning. See [Configuration](./configuration#ws_broadcast_secret-recommended) for
details.
:::

### Docker Command

```sh
docker run -v vito_storage:/var/www/html/storage \
    -v vito_plugins:/var/www/html/app/Vito/Plugins \
    -e APP_KEY=your_32_character_app_key  \
    -e NAME=admin_name \
    -e EMAIL=admin_email \
    -e APP_URL=http://your-vito-url \
    -e WS_BROADCAST_SECRET=your_websocket_secret \
    -p 80:80 vitodeploy/vito:latest
```

:::info
`APP_KEY` is Laravel's encryption key and should be a 32-character string.

<GenerateAppKey />
:::

:::warning
Make sure you modify the env variables when running the command.
:::

:::warning
In order to make sure the app works properly, Make sure you also set the `APP_URL` environment variable to the URL of your Vito instance.

Some features like Vito Logs works only if you set the `APP_URL` correctly. Otherwise, it will show you an unauthorized error on the logs page.
:::

### First admin

When Vito starts for the first time, it creates an admin with a random password and prints the password once in the log of the container:

```sh
docker logs <container>
```

To choose the password yourself, set `PASSWORD` before the first start. Vito does not accept the value `password` and creates a random one
instead.

Once a user exists, Vito never creates another one at start and ignores `NAME`, `EMAIL` and `PASSWORD`. If you lost the password, add another
admin by hand. The command asks for the password:

```sh
docker exec -it -u www-data <container> php artisan user:create admin_name admin_email
```

### Docker Compose

```yaml
version: '3'
services:
  vito:
    image: vitodeploy/vito:latest
    ports:
      - '8000:80'
    environment:
      APP_KEY: 'your-32-character-app-key'
      NAME: 'vito'
      EMAIL: 'vito@example.com'
      APP_URL: 'http://localhost:8000' # Change this to your Vito URL
      WS_BROADCAST_SECRET: 'your-websocket-secret' # Optional, recommended for production
    volumes:
      - 'vito-storage:/var/www/html/storage'
      - 'vito-plugins:/var/www/html/app/Vito/Plugins'
volumes:
  vito-storage:
    driver: local
  vito-plugins:
    driver: local
```

:::info
`:latest` tag is the latest release of VitoDeploy from the `4.x` branch, which is stable and recommended for production use.

However, if you would like to use the latest code on the `4.x` branch, you may change the image to `vitodeploy/vito:4.x`.
:::

### Services on private networks

To let users who are not instance admins connect services on your private network, or to use a service on the Vito host,
set these variables on the container and recreate it:

```sh
    -e ALLOW_PRIVATE_NETWORKS=true \
    -e ALLOWED_LOCAL_ADDRESSES=172.17.0.1:3000 \
```

Inside the container, `127.0.0.1` is the container itself. A service in another container has a private address. See
[the rules](./configuration#services-on-private-networks).

### ARM based images

Releases published after `4.4.0-beta-1` are multi-architecture: their version tag and `vitodeploy/vito:4.x` work on both amd64 and arm64 hosts. `vitodeploy/vito:latest` follows stable releases only, so it becomes multi-architecture with the first stable release after `4.4.0-beta-1`. Releases also publish architecture-specific `-amd64` and `-arm64` variants of each tag, for example `vitodeploy/vito:4.x-arm64`.

Images up to and including `4.4.0-beta-1` are amd64 only. For arm based architectures, add `-arm64` to the image name, for example `vitodeploy/vito:4.3.0-arm64`.

### Environment Variables

`APP_KEY`: A 32-character string app key used for encryption within the app.

`APP_URL`: The URL of your Vito instance, by default is `http://localhost`

`NAME`: The name of the first admin, by default `vito`

`EMAIL`: The email the first admin logs in with, by default `vito@vitodeploy.com`

`PASSWORD`: The password of the first admin. If it is not set, Vito creates a random one, see [First admin](#first-admin)

`APP_URL`: The URL of your Vito instance, It is required for some features like Vito Logs to work properly.

:::info
`WS_BROADCAST_SECRET` is optional but **recommended for production**.
:::

`WS_BROADCAST_SECRET`: A secret used to authenticate realtime WebSocket broadcasts. If unset, Vito falls back to `APP_KEY` and logs a deprecation warning. See [Configuration](./configuration#ws_broadcast_secret-recommended).

## Install on VPS

Vito can be installed on a **fresh** Ubuntu server with only one single command.

### Requirements

- Ubuntu 24.04 LTS or 26.04 LTS
- 1 GB Memory
- 1 CPU
- 80 and 443 ports should be open

:::info
Other Ubuntu versions have not been tested, and we don't recommend them.
:::

:::warning
You cannot use Vito to install applications into the same server as Vito. Otherwise, It might crash your Vito instance.
:::

### Installation Process

Login to the `root` user of your server via SSH and run the following command:

```sh
bash <(curl -Ls https://raw.githubusercontent.com/vitodeploy/vito/4.x/scripts/install.sh)
```

:::warning
You need to run the command via `root` user!
:::

The installation will ask you for these inputs:

**Email**

This is the admin email that you will use to log into VitoDeploy.

You can also pass this input as an env variable `ADMIN_EMAIL`

**Password**

This is the admin user's password.

You can also pass this input as an env variable `ADMIN_PASSWORD`

### Ready

The installation can take several minutes, and after it is done, It will print an output like bellow:

```txt
🎉 Congratulations!
✅ SSH User: SSH-USER
✅ SSH Password: SSH-PASSWORD
✅ Admin Email: ADMIN-EMAIL
✅ Admin Password: ADMIN-PASSWORD
```

At this step, You can ask VitoDeploy by visiting the IP address of your server on a browser.

:::warning
Make sure that your server is accessible via port 80 and 443.
:::

Now you can [attach a domain and secure it](./securing).

## Install Locally

To run Vito from source without Docker, including the optional Yerd setup and running several checkouts side by side,
see the [Development Guide](../prologue/development-guide).

To contribute to VitoDeploy and run it locally we have Laravel Sail ready!

VitoDeploy is a Laravel project which means you can follow [Laravel Documentation](https://laravel.com) to see how you can run it locally but
here we will recommend only one way.

VitoDeploy uses OpenSSL keys to connect to your servers so you can manage them, Every Vito instance should have its own
public and private key to do so. With the following command, you can generate a key pair after you installed the dependencies.

```sh
php artisan ssh-key:generate
```

### Laravel Sail

:::warning
Sail is not supported for Local Installation anymore. Use [Docker](#install-via-docker) instead.
:::

To run the app locally via Laravel Sail clone the repository into your local machine and then run the following
commands:

Set the envs

```sh
cp .env.sail .env
```

Fill the `.env` file and then

```sh
composer install
```

And then boot up with Sail

```sh
./vendor/bin/sail up -d
```

Generate App Key

```sh
./vendor/bin/sail artisan key:generate
```

Create the `database.sqlite` in the `storage` folder.

Run the migrations

```sh
./vendor/bin/sail artisan migrate
```

Create a new user

```sh
./vendor/bin/sail artisan user:create {name} {email}
```

Vito by default will run on localhost:8000. You can change the port on your `.env` file.

[Sail Documentation](https://laravel.com/docs/13.x/sail)

:::warning
Make sure you set these [environment variables](#environment-variables) properly according docker installation.
:::

