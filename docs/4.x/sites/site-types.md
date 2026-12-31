# Site Types

## Introduction

Vito is built to support deploying PHP applications and currently, it supports any PHP applications. But it has site
types for provide more features out of the box for some specific PHP applications.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/sites/create-site.dark.webp" />
  <img src="../images/sites/create-site.light.webp" alt="The create site form" width="768" height="1100" loading="lazy" />
</picture>

## Supported Site Types

- PHP (Any other PHP applications)
- PHP Blank
- Laravel
- Laravel Rust
- Laravel Go
- Node.js
- Bun
- Blank (Reverse Proxy)
- WordPress
- PHPMyAdmin
- Load Balancer

### PHP

You can deploy any PHP application with this site type if you have the source code on
any [supported source control providers](../settings/source-controls#supported-providers).

**Note:**

To deploy a site this type, You need to have a Webserver and PHP installed on your server in
the [Services](../servers/services) section.

### PHP Blank

PHP Blank site type is simply a blank php website that doesn't require a source control or composer.

:::info
Vito doesn't provide a file manager, and you need to upload your files by connecting to the server via SSH.
:::

### Laravel

Laravel site type is a subtype of the PHP site type. With this separation, We will be able to provide more Laravel
specified features like Artisan commands in the future.   During site creation of a Laravel site, you are asked to
pick a pacakge manager, by default, Laravel uses NPM (Node), but you can select other package managers such as Bun,
pnpm or Yarn during site creation.

Additional tooling can always be installed via the [Site Tooling](./site-tooling.md) menu post site creation if needed. 

### Laravel Rust

Deploys a [Laravel Rust](https://laravel.com/rust/docs) application as a reverse proxy site. You pick the Rust
(1.99 or later) and Node.js versions, the port, and the repository. Install a webserver and Supervisor on the server
first; PHP is not needed. Vito installs the Rust toolchain and Node.js with [Site Tooling](./site-tooling.md) and creates `.env` from
`.env.example` when the site has none.

The default deployment script builds the binary with `cargo build --release`, links the binary built from `src/main.rs` as
`target/release/app` when it has another name, builds the frontend with `npm run build`, generates `APP_KEY` when `.env` has none, and
runs `./target/release/app migrate --force`. The start command is
`env SERVER_HOST=127.0.0.1 SERVER_PORT=<port> ./target/release/app`.

- Review `.env` before the first deploy. It starts as a copy of `.env.example`, so set `APP_ENV=production`,
  `APP_DEBUG=false`, `APP_URL` and `DATABASE_URL`. Outside `local` and `testing`, the app answers only requests for the
  `APP_URL` host and its subdomains. To serve aliases, list them **and** the `APP_URL` host in `trust_hosts` in
  `src/app.rs`, because that list replaces the default.
- The starter supports only PostgreSQL. For MySQL or MariaDB, enable the `database-mysql` Cargo feature.
  `DATABASE_URL` must start with `mysql://` for MySQL and `mariadb://` for MariaDB.
- Add `trust_proxies(["127.0.0.1"])` in `src/app.rs`, so the app sees the visitor's IP address and `https`. Behind a
  [load balancer](./load-balancer.md), add its local IP address too.
- If the app's binary is not built from `src/main.rs`, or a workspace has several, change `app` in the deployment script
  and start command to its name.
- Changing the site's port updates the default start command and restarts the app. If you wrote your own start command,
  change the port there too.
- For queues, add a worker that runs `env ./target/release/app queue:work`. For scheduled tasks, add a cron job that runs
  `cd /home/<user>/<domain> && ./target/release/app schedule:run` every minute.
- Builds run on the server. Allow about 4 GB of memory and 4 GB of disk for the starter.

### Laravel Go

Deploys a [Laravel Go](https://laravel.com/go/docs) application as a reverse proxy site. You pick the Go
(1.27 or later) and Node.js versions, the port, and the repository. Install a webserver and Supervisor on the server
first; PHP is not needed. Vito installs the Go toolchain and Node.js with [Site Tooling](./site-tooling.md) and creates
`.env` from `.env.example` when the site has none.

The default deployment script builds the frontend with `npm run build`, builds the binary with `go build -o app .`,
generates `APP_KEY` when `.env` has none, and runs `./app migrate --force`. The start command is
`env SERVER_HOST=127.0.0.1 SERVER_PORT=<port> ./app`. Vito restarts the app and the site's workers after a deploy.

- Review `.env` before the first deploy. It starts as a copy of `.env.example`, so set `APP_ENV=production`,
  `APP_DEBUG=false`, `APP_URL` and `DATABASE_URL`. Outside `local` and `testing`, the app answers only requests for the
  `APP_URL` host and its subdomains, except `/up`, its health check. To serve aliases, list them **and** the `APP_URL`
  host in `middleware.TrustHosts` in `bootstrap/app.go`, because that list replaces the default.
- The starter registers only the PostgreSQL driver. For MySQL or MariaDB, add `mysql.Driver` to `Drivers` in
  `bootstrap/app.go`. `DATABASE_URL` must start with `mysql://` for MySQL and `mariadb://` for MariaDB.
- Set `m.TrustedProxies = []string{"127.0.0.1"}` in the `Middleware` option in `bootstrap/app.go`, so the app sees the
  visitor's IP address and `https`. Behind a [load balancer](./load-balancer.md), add its local IP address too.
- Changing the site's port updates the default start command and restarts the app. If you wrote your own start command,
  change the port there too.
- For queues, add a worker that runs `env ./app queue:work`. For scheduled tasks, add a cron job that runs
  `cd /home/<user>/<domain> && ./app schedule:run` every minute.
- Builds run on the server. Allow about 2 GB of memory and 2 GB of disk for the starter.

### Node.js & Bun

You can deploy any Node.js or Bun application with these site types including backend and frontend apps like Next.js, 
Nuxt.js, Express.js, etc.  [Site Tooling](./site-tooling.md) will be enabled based on the selected versions of tools selected during site
creation automatically.  You are free to install other tooling as needed. 

These run as reverse proxy sites. Once deployed, you can change the port, environment variables, and start command, and
manage the application worker, from the [Application](./application#reverse-proxy-sites) page.

### Blank (Reverse Proxy)

The Blank site type runs your server as a reverse proxy in front of any application listening on a local port — useful
for languages or runtimes that Vito doesn't have a dedicated site type for. You choose the port to proxy to and an
optional start command, and you can optionally deploy the site from a Git repository.

### WordPress

Vito installs WordPress easily by just submitting a form. You don't need to download WordPress and upload it to your
server.

:::info
Additional to the PHP site type requirements, You also need to have Mysql service in
the [Services](../servers/services) section.
:::

### PHPMyAdmin

Vito supports PHPMyAdmin installation out of the box. It will install PHPMyAdmin and connect it your Mysql service.

### Load Balancer

You can use your server as a load balancer by adding a new site with the Load Balancer site type.

Read more about [Load Balancer](./load-balancer.md).
