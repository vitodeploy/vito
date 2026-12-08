# Notification Channels

## Introduction

Vito provides integration with some most used platforms to send notifications to you. You can add multiple channels to
your account or project.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/settings/settings-notification-channels.dark.webp" />
  <img src="../images/settings/settings-notification-channels.light.webp" alt="Notification channels" width="1024" height="436" loading="lazy" />
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/settings/settings-notification-channels-create.dark.webp" />
  <img src="../images/settings/settings-notification-channels-create.light.webp" alt="The connect notification channel form" width="512" height="416" loading="lazy" />
</picture>

## Supported Channels

- Slack
- Discord
- Email
- Telegram

### Slack

To add a Slack channel you will need to enter Slack's webhook URL which you can get it by creating a Slack app.

### Discord

To add a Discord channel you will need to enter Discord's webhook URL.

### Email

To add an Email channel you just need to enter the email address that you want to send the notifications to it.

:::warning
You need to [configure](../getting-started/configuration.md#email) Vito to use an email driver first.
:::

### Telegram

To add a Telegram channel you will first need to create a bot with `@BotFather` and then start the bot or add it to a
channel and then get the `chat_id` of that chat/channel and enter the `bot_token` and the `chat_id` to add it to your
Vito instance.

## What triggers a notification

Vito sends notifications for important events, including:

- Server provisioning started, succeeded, or failed
- Server connected / disconnected
- Server OS update failed, and automatic updates completed
- Site installation succeeded or failed
- Deployment completed (or failed), and webhook deployment failed
- Backup failed, and failures deleting a backup file from the storage provider
- SSL certificate expiring, and SSL renewal failed
- Source control disconnected
- Failures deleting a server from the provider

:::info
Notifications are sent to **all** configured channels, regardless of project scope. There is currently no per-event
subscription or delivery scoping — every channel receives every notification.
:::

## Scope

notification channels can be created under a specific project or globally.

If you create a notification channel under a project, it will only be available for that project.

If you create a notification channel globally, it will be available for all projects.

The reason of this feature is when you add a new user to VitoDeploy, you can control which notification channel they can
access.

:::info
In any scope, only you will have access to see or use that channel and other users of the project will not be able to see or use it.
:::
