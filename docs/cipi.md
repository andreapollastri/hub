# Deploying with Cipi

> This integration is designed, not built. This page says how it is meant to work, so the design can be discussed before the code exists.

[Cipi](https://cipi.sh/) installs and runs PHP applications on your own VPS, with zero-downtime releases. Hub is meant to be the place where a release is decided, and Cipi the place where it happens.

## How the two will talk

- **Hub calls Cipi with an API token.** One token per server, stored encrypted in Hub. Hub uses it to create applications, start deploys, roll back and read their status.
- **Cipi pulls the code with a deploy key.** Hub adds a read-only key for each linked application, so a server can fetch that one repository and nothing else.
- **Cipi reports back with signed webhooks.** Progress, health checks and the outcome of a deploy arrive as signed events and show up next to the commit that caused them.

![Design preview of the Cipi servers page: how Hub and Cipi talk, and the servers with their status](img/shots/preview-servers-1080.webp)

## A release, step by step

1. A push, or a merged pull request, starts the pipeline: build, tests, static analysis, and a security scan with Checkpoint.
2. The gates decide. If a test fails or the scan finds something serious, nothing is deployed.
3. Staging is deployed by itself. Production waits for the approval of the people the project names.
4. Cipi builds the new release next to the running one, checks its health and switches the traffic in one step. If the check fails the traffic never moves, and going back to the previous release is one click.

![Design preview of the deployments page: production, staging and a preview environment](img/shots/preview-deployments-1080.webp)

## What Hub will manage on Cipi

- The Cipi application of each environment, created when the environment is added
- A preview application for a pull request, removed when it closes
- The secrets of the project, written to the `.env` of the application at deploy time

## Today

None of this exists in Hub yet. What exists is [Git over HTTPS](git.md): a deploy script on any server can clone and pull a repository with an access token of its own.
