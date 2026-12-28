# Deploying with Cipi

[Cipi](https://cipi.sh/) installs and runs PHP applications on your own VPS, with zero-downtime releases. Connect a server to Hub once, and every application on it that comes from a Hub repository is deployed by a push.

The first half of this page works today. The second, [Hub in charge of the release](#hub-in-charge-of-the-release), is a design.

## Connect a server

1. In Hub, **Settings › Access tokens**: create a token for the server, of the level **Git and API**. Its owner must be an owner or a maintainer of the projects the server will deploy.
2. On the server, tell Cipi where Hub is and give it the token:

```sh
cipi git hub-url https://hub.example.com
cipi git hub-token hub_pat_…
```

`cipi git status` says that it is connected, and `cipi git remove-hub` forgets both.

## Create an application

With the address of the repository, the one the **Clone** button gives:

```sh
cipi app create --user=shop --domain=shop.example.com --repository=https://hub.example.com/git/acme-shop/shop-api.git --branch=main
```

Cipi asks Hub for what the application needs, and both show up under **Integrations** in the repository:

- **A deploy token**, `cipi:shop`, which reads that repository, installs its [packages](packages.md#on-a-server), and nothing else. It is kept in the home of the application, readable by its user only. The token you gave to the server stays with Cipi and never reaches an application.
- **A webhook**, signed with a secret of its own. After a push to the branch of the application, Cipi deploys it.

`cipi git refresh shop` makes both again, and deleting the application removes them from Hub.

## The address of the webhook

Give the server a domain of its own, a wildcard, before the first application:

```sh
cipi server domain set *.example.com
```

The webhooks then go to `https://webhooks.example.com/<application>`, one address for every kind of application, instead of a path on the domain of each one. A domain that no application uses is the best choice: a webhook then keeps working while an application is broken, changes its domain, or is behind a password. [A domain for the server](https://cipi.sh/docs/server-domain) has the details.

Hub calls public `https://` addresses. If the server is on your own network, see [the addresses Hub does not call](webhooks.md#addresses-hub-does-not-call).

## Without giving Cipi a token

It works by hand too. Tell Cipi the address of Hub (`cipi git hub-url`), create the application, then under **Integrations**:

1. create a deploy token, and give it to the application on the server:

```sh
cipi git hub-deploy-token shop hub_dep_…
```

2. add the webhook, with the address and the secret that Cipi printed. `cipi app webhook show shop` says them again.

## Hub in charge of the release

> What follows is designed, not built. It says how it is meant to work, so the design can be discussed before the code exists.

Today a push deploys. The plan is that Hub decides the release, and Cipi carries it out:

- **Hub calls Cipi with an API token.** One token per server, stored encrypted in Hub. Hub uses it to create applications, start deploys, roll back and read their status.
- **Cipi reports back with signed webhooks.** Progress, health checks and the outcome of a deploy arrive as signed events and show up next to the commit that caused them.

![Design preview of the Cipi servers page: how Hub and Cipi talk, and the servers with their status](img/shots/preview-servers-1080.webp)

### A release, step by step

1. A push, or a merged pull request, starts the pipeline: build, tests, static analysis, and a security scan with Checkpoint.
2. The gates decide. If a test fails or the scan finds something serious, nothing is deployed.
3. Staging is deployed by itself. Production waits for the approval of the people the project names.
4. Cipi builds the new release next to the running one, checks its health and switches the traffic in one step. If the check fails the traffic never moves, and going back to the previous release is one click.

![Design preview of the deployments page: production, staging and a preview environment](img/shots/preview-deployments-1080.webp)

### What Hub will manage on Cipi

- The Cipi application of each environment, created when the environment is added
- A preview application for a pull request, removed when it closes
- The secrets of the project, written to the `.env` of the application at deploy time
