# Server Monitoring

## Introduction

VitoDeploy enables you to monitor your servers' resource usages like CPU Load, Memory, and Disk usage.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-monitoring.dark.webp" />
  <img src="../images/servers/server-monitoring.light.webp" alt="Monitoring charts of a server" width="1024" height="660" loading="lazy" />
</picture>

Vito offers 2 ways of monitoring servers, which differ in how the metrics are collected:

- **Remote Monitor** - your Vito instance **polls** each server over SSH every minute.
- **VitoAgent** - an agent on each server **pushes** metrics to your Vito instance.

:::warning
If Vito is managing more than around 8-10 servers, or runs on a lower-specification node, we
recommend using **VitoAgent** rather than Remote Monitor. Because Remote Monitor opens an SSH
connection to every server every minute, the cost grows with each server you add and is borne
entirely by the Vito instance. VitoAgent pushes metrics from each server instead, spreading the work
out and keeping your Vito instance responsive at scale.
:::

## Remote Monitor

If you chose to use the Remote Monitor, Vito will poll your servers over SSH every minute to extract
their resource usages.

To install Remote Monitor you just need to go to the Services and hit the Install button on the Remote Monitor service
under the Supported Services section.

After the installation was successful, You can navigate to the Metrics page and view the statistics.

Keep in mind that it will take a couple of minutes to collect enough data to visualize them.

:::info
Remote Monitor is simple to set up and works well for a handful of servers. As your fleet grows,
switch to [VitoAgent](#vito-agent) for better scalability.
:::

## Vito Agent

To enable Vito to monitor your servers you need to install the VitoAgent service first on your server.

[VitoAgent](https://github.com/vitodeploy/agent) is a program written in Golang that collects the resource usages and
sends them to your Vito instance.

:::warning
Since VitoAgent sends these information through internet, It won't be possible to use monitoring if you are using Vito
on your local computer!
:::

To install VitoAgent simply navigate to the [Services](./services) and click on the Install button for `VitoAgent`
service.

You can uninstall VitoAgent anytime through the `Services` page.

## Monitoring

After you installed VitoAgent, The `Metrics` item will be visible on the sidebar and you can navigate there and wait for
the data coming from your server.

:::info
VitoAgent sends information to Vito instance once per minute.
:::

The [Dashboard](../dashboard.md) uses the same metrics to show the resource usage of all servers in the project together.

### A Server Is Not Reporting

If a ready server with a ready Remote Monitor or Vito Agent service sends no readings for 15 minutes, the Dashboard marks it [Not reporting](../dashboard.md#not-reporting). What to check depends on the service:

- **Remote Monitor**: use **Check connection** in the [server actions](./overview.md#server-actions) to see whether Vito can reach the server over SSH. Vito's [scheduler](../automation.md) reads these servers every minute, so if all of them show **Not reporting** at once, check that the scheduler is running.
- **VitoAgent**: restart the service on the [Services](./services.md) page, and check that the server can reach the URL of your Vito instance.

## Data Retention

In the `Metrics` page you can modify the data retention time (in days) so Vito will delete older data
to keep your Vito's database faster. The default is **7 days**. Vito prunes metrics older than the
retention window automatically once a day.


<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-monitoring-retention.dark.webp" />
  <img src="../images/servers/server-monitoring-retention.light.webp" alt="Setting how long monitoring data is kept" width="448" height="212" loading="lazy" />
</picture>