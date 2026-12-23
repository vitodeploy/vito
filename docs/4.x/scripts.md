# Scripts

## Introduction

Scripts allows you to create bash scripts and execute them on your servers any time you want.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/scripts/scripts.dark.webp" />
  <img src="images/scripts/scripts.light.webp" alt="Scripts" width="1024" height="322" loading="lazy" />
</picture>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/scripts/scripts-create.dark.webp" />
  <img src="images/scripts/scripts-create.light.webp" alt="The create script form" width="1024" height="810" loading="lazy" />
</picture>

:::info
Scripts are project-scoped. A script you create is only visible to members of the project it belongs
to.
:::

## Variables

VitoDeploy allows you to define variables in your script.

To define a variable you can just wrap them into `${YOUR_VARIABLE_NAME}` inside the content of your script.

An example script with variables:

```bash
echo "Hello ${NAME}"
```

## Execute Script

Vito enables you to execute the scripts on every server you want.

While executing, You can select the system user that you want to execute the script with.

:::warning
Be careful when executing scripts with root user, as it can cause damage to your server.
:::

## Script Logs

After the script execution, you can see the logs of the script execution you can go to the Executions list of the script
and see the output of your script execution.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="images/scripts/script-executions.dark.webp" />
  <img src="images/scripts/script-executions.light.webp" alt="The execution history of a script" width="1024" height="423" loading="lazy" />
</picture>