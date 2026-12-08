# Workers

## Introduction

Vito installs [Supervisor](http://supervisord.org/) on your server and uses it to provide you background worker functionality.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-workers.dark.webp" />
  <img src="../images/servers/server-workers.light.webp" alt="Workers running on a server" width="1024" height="265" loading="lazy" />
</picture>

Modern applications like Laravel use workers for long-running jobs.

## Create Workers

You can create workers by entering the fields.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-workers-create.dark.webp" />
  <img src="../images/servers/server-workers-create.light.webp" alt="The create worker form" width="512" height="638" loading="lazy" />
</picture>

For example, Consider a Laravel application the command might look like this:

```sh
php /home/vito/YOUR-DOMAIN/artisan queue:work --sleep=3
```

You can also specify which user of the OS should run the worker.

Auto Start, Auto Restart and Numprocs are options of Supervisor which you can read more about them at http://supervisord.org

## Stop, Start and Restart

You can do manual actions on the workers such as Starting, Stopping or Restarting them by clicking the corresponding buttons on the workers page.

## Worker Environment Variables

Each worker can have its own environment variables. Open a worker's **Environment** action to add or edit the variables that are passed to the worker process. This is handy for setting things like `APP_ENV` or queue connection details for a specific worker without touching the site's `.env` file.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-workers-env.dark.webp" />
  <img src="../images/servers/server-workers-env.light.webp" alt="Environment variables of a worker" width="896" height="800" loading="lazy" />
</picture>

## Worker Logs

You can view a worker's output directly from the dashboard. Open the worker's **Logs** action to see the latest output captured by Supervisor, which is useful for debugging a crashed or misbehaving worker.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-workers-logs.dark.webp" />
  <img src="../images/servers/server-workers-logs.light.webp" alt="The logs of a worker" width="1024" height="622" loading="lazy" />
</picture>

## Restart All & Resync

- **Restart all**: restarts every worker on the server (or every worker of a site) at once.
- **Resync**: refreshes the workers' statuses from Supervisor. Use this if a worker's status in Vito looks out of date compared to the server.

## Worker Status

A worker can be in one of the following statuses: `running`, `stopped`, `starting`, `stopping`, `restarting`, `creating`, `deleting`, or `failed`. The status updates in real time as actions complete.