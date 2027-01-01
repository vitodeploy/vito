# Development Guide

This page explains how to run Vito from source on your own machine, for working on Vito itself. To install Vito for real
use, follow the [installation guide](../getting-started/installation) instead.

## Requirements

- PHP 8.4 or newer with these extensions: `redis`, `pdo_sqlite`, `intl`, `ftp`, `zip`, `pcntl` and `posix`
- Composer
- Node.js 20.19 or newer in the 20 line, or 22.12 or newer. Node.js 21 and 22.0 to 22.11 are not supported.
- Redis, reachable on `127.0.0.1:6379`. Queues, cache and sessions all use it by default.

The repository has a `mise.toml`, so [mise](https://mise.jdx.dev) can install PHP, Node.js and Redis for you.

## First-time Setup

```sh
cp .env.example .env
composer install
npm install
php artisan key:generate
touch storage/database.sqlite
php artisan migrate
php artisan ssh-key:generate
php artisan user:create "Your Name" you@example.com
```

`user:create` asks for a password. Set `APP_URL` in `.env` to the address you open Vito on, for example
`http://localhost:8000`.

`ssh-key:generate` creates the key pair Vito uses to connect to servers. Every checkout needs its own.

## Development Processes

Vito needs these running next to the web server:

| Process          | Command                      | What it does                                             |
|------------------|------------------------------|----------------------------------------------------------|
| Vite             | `npm run dev`                | Builds the frontend and reloads it as you edit           |
| Horizon          | `php artisan horizon`        | Runs queued jobs, including everything sent over SSH     |
| Scheduler        | `php artisan schedule:work`  | Runs scheduled tasks                                     |
| WebSocket server | `php artisan ws:serve`       | Serves the terminal and live updates, on port `8085`     |

`composer dev` starts all four together with `php artisan serve` and a log viewer. With mise, run `mise run redis` and
then `mise run dev`.

:::info
Horizon loads your code once when it starts. After changing PHP code, restart it, or run `php artisan horizon:listen`
instead: it restarts Horizon whenever PHP code, config or `.env` changes.
:::

## WebSockets

When `APP_ENV` is `local` and `WS_URL` is not set, the browser connects straight to the WebSocket server on the port in
`WS_PORT`, which is `8085` by default. That works when you open Vito over plain HTTP, which is what `composer dev` gives
you.

If you open Vito over HTTPS through a local proxy, the browser needs a secure WebSocket address, and the WebSocket
server itself does not serve HTTPS. Proxy the `/ws` path of your site to `http://127.0.0.1:8085` and tell Vito to use
it:

```dotenv
WS_URL="${APP_URL}"
```

`WS_ALLOWED_ORIGINS` must include the same address. `.env.example` already sets it to `APP_URL`. Keep both lines below
the `APP_URL` line, because a value can only refer to a variable defined above it.

See [Realtime WebSocket](../getting-started/configuration#realtime-websocket) for what each variable does.

## Yerd

[Yerd](https://yerd.app) is optional. If you use it, the `.yerd.toml` file in the repository sets the project up for
you. It needs Yerd 2.1.3 or newer. Finish the [first-time setup](#first-time-setup), then run this once in the project
folder:

```sh
yerd init
```

It asks you to confirm the commands it will run, so run it in a terminal. After that:

- The site is served over HTTPS on PHP 8.5, under the name of your folder. A checkout in `vito` is at
  `https://vito.test`.
- Vite, Horizon, the scheduler and the WebSocket server start on the first request to the site and stop after 60
  minutes without one.
- Horizon runs through `horizon:listen`, so it reloads when your code changes.
- `/ws` is proxied to the WebSocket server.

You still need to set `WS_URL` in `.env` as shown in [WebSockets](#websockets).

Site settings you change in Yerd, such as the PHP version, HTTPS, the idle timeout and proxy rules, are saved to
`.yerd.local.toml`. That file is not committed, so `.yerd.toml` stays as it is. Yerd versions before 2.1.3 write those
changes into `.yerd.toml` instead. Changes to a process are kept by Yerd itself and are reset to `.yerd.toml` the next
time you run `yerd init`.

## Running More Than One Checkout

You can run several checkouts of Vito on one machine, for example to compare two branches. Each has its own SQLite
database and SSH keys in its `storage` folder, but by default they share everything below.

| Shared by default         | What goes wrong                                                                                       | Set in `.env`    |
|---------------------------|-------------------------------------------------------------------------------------------------------|------------------|
| Redis queues and sessions | Horizon in one checkout runs jobs queued by another, against the wrong database                       | `REDIS_PREFIX`   |
| Horizon's own data        | The Horizon dashboards mix, and `horizon:terminate` stops every checkout                              | `HORIZON_PREFIX` |
| WebSocket port            | Only one server can listen on port `8085`, so the terminal and live updates work in one checkout only | `WS_PORT`        |
| Session cookie            | Signing in to one checkout signs you out of the other, when both use the same hostname                | `SESSION_COOKIE` |

The session cookie only clashes when both checkouts are opened on the same hostname, such as `localhost` on two ports.
Checkouts on different domains, as with Yerd, do not need `SESSION_COOKIE`.

:::warning
Set `REDIS_PREFIX` before you run two checkouts at the same time. Without it a job such as a deployment can be picked
up by the other checkout and run against its database.
:::

Give every extra checkout its own values:

```dotenv
REDIS_PREFIX=vito_second_database_
HORIZON_PREFIX=vito_second_horizon:
WS_PORT=8086
SESSION_COOKIE=vito_second_session
```

`REDIS_PREFIX` also separates the cache.

After changing them, run `php artisan config:clear` and restart Horizon and the WebSocket server if they are already
running. A running process keeps the values it started with, so until it restarts Horizon still uses the old prefixes
and can take another checkout's jobs. `horizon:listen` restarts Horizon by itself when `.env` changes.

`WS_PORT` tells Vito where to send live updates. It does not move the WebSocket server: `ws:serve` listens on `8085`
unless you pass `--port`. How you pass it depends on how you run the checkout.

### Without Yerd

`composer dev` starts `ws:serve` without `--port`, so do not use it for the extra checkout. Start `php artisan serve`
and the [development processes](#development-processes) yourself, with this command for the WebSocket server:

```sh
php artisan ws:serve --port=8086
```

### With Yerd

Yerd starts the WebSocket server for you, so do not start one yourself. Change the extra checkout's site in Yerd:

- Change its `ws` process to `php artisan ws:serve --port=8086` and the port it is checked on to `8086`.
- Point its `/ws` proxy rule at `http://127.0.0.1:8086`.

Then restart the site's processes. Running `yerd init` again resets the `ws` process to port `8085`.

Vite picks a free port on its own, so it needs no change either way.
