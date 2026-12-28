# Deploying with Cipi

[Cipi](https://cipi.sh/) installs and runs PHP applications on your own VPS, with zero-downtime releases. Connect a server to Hub once, and every application on it that comes from a Hub repository is deployed by a push.

This page is about the server, and about the simple way: a push deploys. With environments, approvals and previews, it is Hub that [decides the release](deployments.md).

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

## Releases that Hub decides

With a webhook a push deploys, whatever is in it. Hub can also be the one that decides: a commit goes out when its pipeline passed and the scan found nothing serious, production waits for an approval, a release that does not answer is taken back, and every pull request can have a preview. It asks Cipi through its API. [Deployments](deployments.md) says how to begin.

The connection of this page stays as it is: the server still reads the code with it.
