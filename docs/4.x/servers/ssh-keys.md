# SSH Keys

## Introduction

Vito manages SSH Keys in Profile and Server level. Every user can have multiple SSH Keys attached to their account and
can deploy them to the servers. Also, users can deploy a new SSH Key to the server directly.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-ssh-keys.dark.webp" />
  <img src="../images/servers/server-ssh-keys.light.webp" alt="SSH keys deployed to a server" width="1024" height="266" loading="lazy" />
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="../images/servers/server-ssh-keys-create.dark.webp" />
  <img src="../images/servers/server-ssh-keys-create.light.webp" alt="The deploy SSH key form" width="512" height="294" loading="lazy" />
</picture>

## Personal SSH Keys

You can manage your SSH Keys in the `SSH Keys` section in the `Settings` menu.

## Server SSH Keys

You can manage the SSH Keys of the servers in the `SSH Keys` section in the `Servers` menu.

## SSH to Server

All SSH keys deployed to the server are added to the `vito` user on your server. So after deploying an SSH Key, You can
log in via `vito` user.
