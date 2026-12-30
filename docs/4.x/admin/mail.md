# Mail

## Introduction

The Mail page in the admin area shows how your Vito instance sends its emails, such as notifications, project invitations and
password resets. The choice applies to the whole instance, and only admins can see or change it.

SMTP is always available and is the default. Its settings come from the environment, so the page shows the host, port and from
address but you cannot edit them there. See [Configuration](/docs/4.x/getting-started/configuration#email).

The SMTP option uses the mailer named in `MAIL_MAILER`. It only sends over SMTP when that is `smtp`, which is the default. With
`log`, `array` or another configured mailer, Vito uses that mailer instead.

[Plugins](/docs/4.x/admin/plugins) can add other mail providers. This is useful when your server provider blocks the SMTP ports.
To build one, see [Register mail providers](/docs/4.x/plugins#register-mail-providers).

## Switching to another provider

1. Install and enable the provider's plugin on **Admin > Plugins**.
2. Open **Admin > Mail** and click **Configure** on the provider. Its settings are stored encrypted.
3. Click **Make active**. All emails now go through this provider.

You can only activate a provider once its settings are complete. To go back, click **Make active** on SMTP.

When you edit a provider later, its secret fields are empty. Leave them blank to keep the current values.

:::info
The sender is always `MAIL_FROM_ADDRESS` from the environment. Most providers only accept a sender on a domain you have verified
with them.
:::

## Sending a test email

Click **Send test email** to send a message to your own address through the active provider. Vito waits for the result. If it
fails, the page shows the error message and its stack trace.

## When a provider is unavailable

If you disable or uninstall the plugin of the active provider, Vito sends emails through SMTP and the Mail page shows a warning.
Enable the plugin again to go back to its provider, or click **Keep using SMTP** to clear the selection.

Background workers that were already running keep using the plugin until they restart. Clicking **Keep using SMTP** or
activating another provider restarts them.

After you enable the plugin again or update it, save the provider's settings, or switch to SMTP and back. This restarts Vito's
background workers, which otherwise keep sending the way they did before the change.

Vito does not fall back to SMTP when an available provider rejects a message. The email fails, so send a test email after every
change.
