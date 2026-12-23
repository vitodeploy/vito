# PHP

## Introduction

Vito supports multiple PHP versions, and you can install and uninstall them during the server creation or after the
server creation in the `PHP` menu in the server page or in the [Services](./services.md) page.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-php.dark.webp" />
  <img src="../images/servers/server-php.light.webp" alt="Installed PHP versions" width="1024" height="265" loading="lazy" />
</picture>

## Supported PHP Versions

- PHP 5.6
- PHP 7.0
- PHP 7.1
- PHP 7.2
- PHP 7.3
- PHP 7.4
- PHP 8.0
- PHP 8.1
- PHP 8.2
- PHP 8.3
- PHP 8.4
- PHP 8.5

:::info
Vito installs PHP from [packages.sury.org](https://packages.sury.org/php/) on every supported Ubuntu and Debian release.
Servers that still use the older `ondrej/php` Launchpad PPA show it as **Outdated** under **Security > Repositories**,
where **Update source** checks the installed packages and switches the server to packages.sury.org.
:::

## Install and Uninstall

Vito gives you the option to easily install and uninstall different PHP versions.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-php-create.dark.webp" />
  <img src="../images/servers/server-php-create.light.webp" alt="The install PHP form" width="512" height="212" loading="lazy" />
</picture>

:::warning
You cannot uninstall a PHP version if you have a site running with that PHP version. You need to
first [change](../sites/settings#change-php-version) the PHP version of the website first.
:::

## Install PHP Extensions

Vito supports some of the PHP extensions and enables you to install them.

To install a new PHP extension you can go to the `PHP` page and for each PHP version you can click on the `Actions`
dropdown and Install a new extension.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-php-extensions.dark.webp" />
  <img src="../images/servers/server-php-extensions.light.webp" alt="Installing a PHP extension" width="512" height="212" loading="lazy" />
</picture>

Available extensions to install:

- imagick
- exif
- gmagick
- gmp
- intl
- sqlite3
- opcache

:::info
You can also [develop a plugin](../plugins.md#register-services) to add a new PHP extension to Vito.
:::

## Default PHP Cli

Although you can have only one default PHP Cli which can be called by `php` command on the server, But you can switch
the default cli version in the `PHP` page.

## Edit php.ini

Vito enables you to edit the `php.ini` file of each PHP version. You can edit both the `php.ini` file of the CLI and the
FPM.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-php-ini.dark.webp" />
  <img src="../images/servers/server-php-ini.light.webp" alt="Editing the php.ini of a PHP version" width="1024" height="1000" loading="lazy" />
</picture>

## FPM service

Under the `PHP` or `Services` page, you can `start`, `stop`, `restart`, `enable`, or `disable` the FPM service for each
PHP version.

## Troubleshooting

### `apt-get update` fails with "Repository ... changed its 'Label' value"

When installing a PHP version, or updating a server that already has PHP installed, you may see an
error like this:

```text
E: Repository 'https://ppa.launchpadcontent.net/ondrej/php/ubuntu noble InRelease' changed its 'Label' value from 'PPA for PHP' to 'Use packages.sury.org/php instead'
```

Older Ubuntu servers may still install PHP from the `ondrej/php` Launchpad PPA. That PPA is being merged into
[packages.sury.org](https://packages.sury.org/php/), and as part of the move it changed the `Label`
field in its release metadata to announce this. APT treats a changed `Label` (along with `Origin`,
`Suite`, or `Version`) as a potential security concern and refuses to refresh that repository's
package list unless you explicitly allow it — which aborts the whole `apt-get update`, and with it
the PHP install or server update that triggered it.

Vito passes `-o Acquire::AllowReleaseInfoChange::Label=true` to `apt-get update` so this specific, expected
label change no longer blocks installs or updates. To move such a server to packages.sury.org, use **Update source**
on the PPA under **Security > Repositories**.

If a server is still stuck on the old error, run this once on the server as the `vito` user instead
of waiting for a PHP install/reinstall or server update to pick up the fix:

```sh
sudo apt-get update -o Acquire::AllowReleaseInfoChange::Label=true
```

:::info
After that, retry the PHP install or server update in Vito — it should complete normally.
:::