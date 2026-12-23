# Domains

:::info
This page is about managing a domain's **DNS records** through a connected DNS provider. To attach
domains to a specific site and manage their SSL, see [Site Domains](./sites/domains.md).
:::

## Introduction

One of the most frequent actions you need to do when deploying a new website on a new server is to point your domain to that server. For that you need to login to your domain registrar or DNS provider and change the DNS records of that domain to point to your server's IP address.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/domains/domains.dark.webp" />
  <img src="images/domains/domains.light.webp" alt="Domains" width="1024" height="317" loading="lazy" />
</picture>

Vito now supports managing your domains' DNS records directly from VitoDeploy. You can add your [DNS provider](./settings/dns-providers.md) to VitoDeploy and then add your domain from the selected DNS provider. Vito will fetch all existing DNS records and you can manage them directly from VitoDeploy.

Supported record types include `A`, `AAAA`, `CNAME`, `TXT`, `MX`, `SRV`, `NS`, `CAA`, `PTR`, and `SOA`.

## Add domain

To add a new domain, go to the `/domains` page and click on the `Add Domain` button. Then select the DNS provider you've connected and enter your domain name.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/domains/domains-create.dark.webp" />
  <img src="images/domains/domains-create.light.webp" alt="The add domain form" width="576" height="294" loading="lazy" />
</picture>

## Scope

Domains are project-scoped. This means that when you add a new domain, it will be only available for that project.

When you add a new user to VitoDeploy and assign them to a project, they will be able to see and manage the domains of that project.

## Manage Records

Once you've added a domain, you can manage its DNS records directly from VitoDeploy. You can add, edit, and delete DNS records as needed.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/domains/domain-records.dark.webp" />
  <img src="images/domains/domain-records.light.webp" alt="The DNS records of a domain" width="1024" height="366" loading="lazy" />
</picture>

When you add or edit a record, Vito will automatically update the record on your DNS provider.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/domains/domain-records-create.dark.webp" />
  <img src="images/domains/domain-records-create.light.webp" alt="Adding a DNS record" width="576" height="570" loading="lazy" />
</picture>

When you delete a record, Vito will also delete the record from your DNS provider.

## Remove Domain

You have the option to remove a domain from VitoDeploy. Removing a domain will remove it from VitoDeploy, but it will not delete the domain or its records from your DNS provider.
