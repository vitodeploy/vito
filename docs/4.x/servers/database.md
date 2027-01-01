# Database

## Introduction

Vito provides a simple interface to manage your databases disregards to their type, and you can create databases, users,
and
link users to databases.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-databases.dark.webp" />
  <img src="../images/servers/server-databases.light.webp" alt="Databases of a server" width="1024" height="265" loading="lazy" />
</picture>

## Supported databases

- MySQL 8.4
- MySQL 9.7
- MariaDB 10.11
- MariaDB 11.4
- MariaDB 11.8
- MariaDB 12.3
- PostgreSQL 15
- PostgreSQL 16
- PostgreSQL 17
- PostgreSQL 18
- ClickHouse 26.3 LTS
- ClickHouse 26.8 LTS

:::info
MariaDB 10.11 and 11.4 are not available on Ubuntu 26.04 and Debian 13.
:::

## Install database service

To install a database, you can select the database type and version during the server creation.

Vito also allows you to install databases after the server creation in the [Services](./services.md#install) section.

## Multiple database services

A server can run more than one database service, for example MySQL 8.4 and PostgreSQL 17. The first database service
you install is the default one. Vito uses it whenever you don't choose a service.

When a server has more than one database service:

- The `Databases` and `Database Users` tables show a `Service` column.
- The create forms ask which service to use. The charsets and collations come from the chosen service.
- A database user can only be linked to databases of its own service.
- `Sync` covers every database service of the server.

:::info
Every database service must be a different engine. You can't install the same engine twice, and you can't install
MySQL and MariaDB on the same server because their packages conflict. PostgreSQL and ClickHouse run next to any other engine.
:::

## ClickHouse

ClickHouse differs from the other engines in a few ways:

- It has no charsets and collations, so the create form doesn't ask for them.
- The databases `default`, `system`, `information_schema` and `INFORMATION_SCHEMA` and the user `default` belong to
  ClickHouse. Vito doesn't list them, and you can't create a database or a user with one of these names.
- Vito manages ClickHouse through the `default` user, which can only connect from the server itself. Its generated
  password is stored only on the server, in `/etc/clickhouse-client/vito.xml`, which only `root` can read. Don't change
  this user or the file.
- Clients connect with the native protocol on port 9000. The HTTP interface on port 8123 is only available on the server
  itself.
- The service's `Networking` option opens port 9000 only. To connect from another server, also allow `9000/tcp` on the
  [Firewall](./firewall.md) page. The connection isn't encrypted.
- Remote sources, such as the `url` and `remote` table functions and dictionaries that read from another service, are
  disabled by default. To allow a host, add it under `remote_url_allow_hosts` in an extra file in
  `/etc/clickhouse-server/config.d`, such as `zz-remote-hosts.xml`, and restart the service.
- It can't be attached to an [application](../applications/resources.md) environment.

To open a ClickHouse console as the administrator, run this on the server:

```bash
sudo clickhouse-client --config-file=/etc/clickhouse-client/vito.xml
```

:::tip
ClickHouse needs more memory than the other engines. Use a server with at least 2 GB of memory, and more if it runs next to
another database service.
:::

## Uninstall database

To uninstall a database, you can go to the [Services](./services.md#uninstall) section and `Uninstall` the database you
want to
remove.

:::warning
Vito won't allow the database service to be uninstalled if there are any databases or users or backups created for that.
You will need to delete them first.
:::

On a server that already had more than one database service before upgrading, Vito can't tell which databases belong to
which service. Before you can uninstall one of those services, make sure every database service of the server is
running, then run `Sync` on both the `Databases` and the `Database Users` pages.

## Create database

To create a database, you can go to the `Databases` section in the server's menu and click on the `Create` button.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-databases-create.dark.webp" />
  <img src="../images/servers/server-databases-create.light.webp" alt="The create database form" width="512" height="416" loading="lazy" />
</picture>

Enter a unique name for the database and select a charset and collation for the database.

The charsets and collations are fetched from the database server when the database service is installed. ClickHouse has
neither, so you only enter a name.

## Delete database

To delete a database, you can go to the `Databases` section in the server's menu and click on the `Delete` in the
database menu. Vito will ask you to confirm the deletion of the database.

## Sync databases

Sometimes you might need to create a database manually on the server, or you might have created a database using the
command line.

Vito allows you to sync the databases that are created manually on the server with the Vito's database management
system.

To sync the databases, you can go to the `Databases` section in the server's menu and click on the `Sync` button.

:::info
Syncing databases will also sync the charsets and collations of the databases again.
:::

## Create database user

To create a database user, you can go to the `Database Users` section in the server's menu and click on the `Create`

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-database-users.dark.webp" />
  <img src="../images/servers/server-database-users.light.webp" alt="Database users of a server" width="1024" height="265" loading="lazy" />
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-database-users-create.dark.webp" />
  <img src="../images/servers/server-database-users-create.light.webp" alt="The create database user form" width="512" height="416" loading="lazy" />
</picture>

You can allow a database user to be accessed from outside the server by checking the `Allow remote access`. Then you
will need to provide the IP address or hostname of the remote machine that will access the database.

Users can have the following permissions:

**MySQL/MariaDB:**

- READ: SELECT, SHOW VIEW
- WRITE: SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, LOCK TABLES, REFERENCES, SHOW VIEW, TRIGGER, CREATE VIEW, EXECUTE (excludes DROP and TRUNCATE)
- ADMIN: ALL PRIVILEGES

**PostgreSQL:**

- READ: CONNECT, USAGE, SELECT on database, schemas, tables, and sequences
- WRITE: CONNECT, USAGE, CREATE, SELECT, INSERT, UPDATE, DELETE, REFERENCES, TRIGGER, EXECUTE (excludes DROP and TRUNCATE)
- ADMIN: ALL PRIVILEGES on database, tables, and sequences

**ClickHouse:**

- READ: SHOW, SELECT, dictGet
- WRITE: SHOW, SELECT, dictGet, INSERT, ALTER, CREATE TABLE, CREATE VIEW, CREATE DICTIONARY, OPTIMIZE (excludes DROP and TRUNCATE, but ALTER can delete rows and columns)
- ADMIN: ALL on the database

When Sync finds a ClickHouse user that was created outside Vito, it lists a database as linked only if the user can
`SELECT` from the whole database, and it sets the permission to the lowest level the user holds across those databases.
Grants on single tables or columns, and global grants, are not shown. Linking the user or changing its permission in Vito
replaces the grants made directly to the user with the ones listed above. Changing the permission of a user with no linked
database removes its direct grants. Access a user gets through a ClickHouse role is not shown and not changed by Vito;
manage roles in ClickHouse.

## Link user to database

Creating a database and a user is not enough to use the database, You need to link the user to the database.

Vito provides a simple interface to link users to databases. You can simply link a user to multiple databases in the
`Database Users` section.

MySQL and MariaDB take at most 64 characters for a database name in a grant, and each `%` and `\` in it counts twice. Vito
refuses to link a user to a database with a longer name, which can only come from a [sync](#sync-databases). A user who
already has such a database can't get another permission or host until you link it without that one. This doesn't apply to
MySQL with partial revokes on. You can still link such a user to a new database while you [create it](#create-database).

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-database-users-link.dark.webp" />
  <img src="../images/servers/server-database-users-link.light.webp" alt="Linking a database user to databases" width="512" height="216" loading="lazy" />
</picture>

:::info
Before version 4.4.0, a link in MySQL or MariaDB to a database with `_` in its name, such as `my_app`, also gave access to databases
with another character in that place, such as `my-app`. To limit an existing database user, link it to its databases again.

You can't link users of an application environment by hand. [Detach](../applications/resources.md#detach) the database from the
environment, attach it again with the same alias, and redeploy. Your data stays, but the application can't reach the database until
the redeploy is done.
:::

## Sync database users

Sometimes you might need to create a database user manually on the server, or you might have created a user using the
command line.

Vito allows you to sync the database users that are created manually on the server with the Vito's database management
system.

In MySQL and MariaDB, a user can have access to databases by a pattern, such as `tenant_%`, or to a database that Vito
doesn't know. Vito shows these names, but can't change the permission or host of such a user until you link it to databases.
After that, it has access to only those databases. If a database exists on the server, [sync](#sync-databases) the databases
and the database users first.

You can still link such a user to a new database while you [create it](#create-database). The user's other access stays as it
is, unless the new database has the same name as a pattern. For example, the pattern `my_app` also covers `my-app`. If you
create `my_app` for this user, it loses the access to `my-app`.

## Backup

Backups are explained [Here](./backups.md#database-backups)
