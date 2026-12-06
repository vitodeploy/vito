# Site Types

## Introduction

Vito is built to support deploying PHP applications and currently, it supports any PHP applications. But it has site
types for provide more features out of the box for some specific PHP applications.

## Supported Site Types

- PHP (Any other PHP applications)
- PHP Blank
- Laravel
- Laravel Rust (beta)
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

### Laravel Rust (beta)

Select **Laravel Rust**, an isolated user, the repository/branch, Rust **1.99**,
Node **24** (or 22), and an unused port. Install a webserver and Supervisor first;
PHP-FPM and Composer are not required. The server needs a native C compiler,
linker, `pkg-config` and OpenSSL headers (on Ubuntu: `build-essential pkg-config
libssl-dev`). Builds run on the server, for its architecture.

This preset targets one application at the repository root. It follows the
[official deployment contract](https://laravel.com/rust/docs/deployment) and the
[official starter](https://github.com/laravel/cloud-starter-laravel-rust/tree/12cf9c6462d8efd4bafa130c8ebd0c682b198567),
whose lockfile uses `laravel-rust` 0.1.4. The framework is beta; pin and test your
application's dependencies before upgrading.

Vito enables release directories during installation. **Build** runs a release
Cargo build (`--locked` when a lockfile exists), resolves the root package's single
binary using Cargo metadata, and copies it to `.vito/bin/app` in that release.
The original binary name need not be `app`. A repository with multiple binaries
needs edited build/start commands. If `package.json` exists, frontend dependencies
and `npm run build` are required; a failed frontend build fails deployment.
Without that manifest, frontend building is skipped. `public/` and
`resources/views/` stay in the release. Classic deployment is not supported.

Before the first deploy, review **Environment variables**. Vito initializes
`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` and a secret `APP_KEY` when there
is no `.env`. Import your existing key when moving an application. Configure
`DATABASE_URL` with URL-encoded credentials and `DB_CONNECTION=postgres` (not
`pgsql`) or `mysql`. Create the database/user through the existing database
controls. The starter enables PostgreSQL; other drivers require their framework
Cargo features. The editable **Pre-flight** default runs
`./.vito/bin/app migrate --force --no-interaction`.

`.env` and `storage/` are shared across releases. Redeploys do not regenerate keys
or replace user configuration. The managed web worker starts with
`env ./.vito/bin/app` from the application root, binds `SERVER_HOST=127.0.0.1`,
and takes `SERVER_PORT` from the site's port. Keep `env` before relative binary
paths so Supervisor resolves them from that directory.
After changing the port, restart the worker. Use the existing deployment logs,
worker logs and restart controls. Each release builds a separate binary so a
running executable is not overwritten.

Queues and scheduling are opt-in. Add a site worker running
`env ./.vito/bin/app queue:work` and a site cron job running
`cd /home/USER/DOMAIN/current && ./.vito/bin/app schedule:run` every minute,
replacing `USER` and `DOMAIN` with the site's values. Use the isolated account;
cron does not enter the site directory automatically. Keep **Restart workers** enabled on the Pre-flight
script so queue workers load the new release. Database queue/cache/session
backends require migrations. Code rollback does **not** reverse database changes.
