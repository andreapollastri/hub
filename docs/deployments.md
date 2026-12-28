# Deployments

Hub decides when a commit goes out and where, and a server with [Cipi](https://cipi.sh/) carries it out: a new release next to the running one, and the traffic switched in one step. Nothing leaves unless its pipeline passed and the [security scan](security-scans.md) found nothing serious. Production can wait for a person, and a release that does not answer is taken back.

![The deployments of a repository: production with a commit that waits for an approval, staging with a release that was taken back, and the previews of the pull requests](img/shots/deployments-1080.webp)

There is a simpler way too, without environments and approvals: a push that deploys [with a webhook](cipi.md). A repository uses one or the other.

## Connect a server

It takes a server with Cipi and its API, and an administrator of Hub.

1. On the server, turn the API on, if it is not, and make a token for Hub. It can deploy and look after applications, and nothing else: no SSH, no databases, no other tokens.

```sh
cipi api cipi.example.com
```

```sh
cipi api token create --name=hub --abilities=status-view,apps-view,apps-create,apps-edit,apps-delete,apps-env,apps-artisan,deploy-manage,health-view,health-manage,notifications-manage
```

2. In Hub, **Cipi servers › Add server**: a name, the address of the API, the token, and the projects that may deploy there. The name is what the files of the repositories say, so choose one that lasts.
3. The server also has to be able to read the code. That is the [connection in the other direction](cipi.md#connect-a-server), which it may have already:

```sh
cipi git hub-url https://hub.example.com
cipi git hub-token hub_pat_…
```

![The servers of a Hub: their version, the projects they are open to, and the environments on them](img/shots/servers-1080.webp)

Hub keeps the token encrypted and shows it to nobody. It also asks the server to tell when something is deployed there, with a signed call: a release made on the server by hand shows up in Hub within a few seconds. A server that cannot reach Hub is asked once an hour instead.

## Say where the code goes

The `deploy:` section of the `.hub.yml` names the environments of the repository:

```yaml
deploy:
  staging:
    target: cipi://stg-01/shopstaging
    on: develop
    health: /up

  production:
    target: cipi://prod-01/shop
    approval: required
    health: /up
    smoke: php artisan shop:smoke
    env: [GATEWAY_KEY]
```

| Key | What it is | Without it |
| --- | --- | --- |
| `target` | `cipi://<server>/<application>`. The server is the name it has in Hub. | It is needed |
| `on` | What goes there by itself: see below | The default branch |
| `approval` | `required`: every release waits until an owner or a maintainer says yes | `none` |
| `health` | A path of the application, which has to answer 200 after the release | Nobody looks |
| `smoke` | One Artisan command, run on the new release. It fails when the command does. | None |
| `rollback` | What happens when `health` or `smoke` fail: `auto` goes back to the release before, `manual` leaves it and tells | `auto` |
| `env` | What Hub writes in the `.env` before each release: [see below](#secrets-in-the-env) | Nothing is touched |
| `database` | Of a [preview](#previews-of-the-pull-requests): `empty`, `copy` or `none` | What Cipi does by itself |

`on` takes a branch, a list of them, `*` for anything, tags, or nothing at all:

```yaml
on: main
on: [main, release/*]
on: { branches: [main], tags: [v*] }
on: pull_request
on: manual
```

**The file of the default branch is the one that counts.** A branch cannot send itself to production by changing its own copy: the change has to be merged first. A repository has ten environments at most.

If the application is not on the server yet, the page of the environment says so, and an owner or a maintainer creates it there with its domain: Cipi makes the user, the database and the certificate, and keeps their passwords. Hub neither sees nor stores them.

## What happens to a commit

![A release that was taken back: every step with its result, and what the server printed](img/shots/deployment-1080.webp)

1. **The pipeline passed.** A commit without a pipeline, or with one that failed, does not go out. The runs that [start by the clock](pipelines.md#by-the-clock) deploy nothing.
2. **The scan found nothing high or worse.** One that somebody [set aside](security-scans.md#what-to-do-with-a-problem) does not count.
3. **Somebody said yes**, where the environment asks. A newer commit takes the place of one that waits, and asks again.
4. **Its turn came.** One release at a time for each environment.
5. **The `.env`** gets the variables of `env`.
6. **Cipi deploys**: it builds the new release next to the running one, runs the migrations and switches the traffic. What it prints is on the page. If it fails before the switch, the release of before stays where it is.
7. **Does it answer?** Hub has the server ask for the path of `health`, three times at most, and then runs `smoke`.
8. **If it does not**, the release before gets the traffic again.

Two things to know about the last steps. The check comes just after the switch, so a release that does not answer has the traffic for the seconds the check takes. And going back changes the code, not the database: what a migration did stays done, so write migrations that the release before can live with. Cipi can also save the database before each deploy: `cipi app edit shop --predeploy-snapshot`, on the server.

What counts is the commit that was checked. If somebody pushes while a release waits, the new commit does not slip in: it gets its own pipeline and its own turn.

## By hand

**Deploy**, on the page of the deployments, sends a branch, a tag or a commit to an environment. The same rules hold: it has to be a commit that is in what goes there by itself, with a pipeline that passed. A commit that was live there before goes back without being checked again. For an environment with `on: manual`, this is the only way.

**Roll back** gives the traffic to the release before, in a few seconds. It is there while Hub knows which one that is.

**Pause** stops the releases of an environment, with a reason that everybody reads: the week of the sales, a move to another server. When it opens again only the last commit goes. Rolling back works also while it is paused.

**Always ask for an approval** makes an environment wait whatever the file says. It is for who wants the last word to be outside the repository.

| | Reporter | Developer | Maintainer, owner |
| --- | --- | --- | --- |
| See the environments, the releases and their logs | Yes | Yes | Yes |
| Deploy by hand, cancel what has not started | | Yes | Yes |
| Roll back | | Where no approval is needed | Yes |
| Approve, reject, pause, always ask, create the application | | | Yes |

An owner or a maintainer who deploys by hand has said yes by doing it. Who approved, rejected or rolled back is in the [security log](security.md#the-security-log), and Cipi writes their name in its own log.

## Previews of the pull requests

One environment can be the one of the pull requests:

```yaml
deploy:
  previews:
    target: cipi://stg-01/shopstaging
    on: pull_request
```

Every open pull request then gets an application of its own on that server, made like the one in `target`, as soon as its pipeline passes. The address is on the page of the pull request, each push updates it, and it is removed when the pull request is merged or closed.

It takes a domain for the server, a wildcard, so that a preview has an address:

```sh
cipi server domain set *.example.com
```

A preview runs the code of the pull request with what `env` gives it. Give it keys of a sandbox, not the ones of production.

## Secrets in the .env

`env` takes the names of [secrets](pipelines.md#secrets) of the project, or names with a value. A `$` means the secret with that name:

```yaml
env: [GATEWAY_KEY, SENTRY_DSN]
```

```yaml
env:
  APP_NAME: Acme Shop
  GATEWAY_KEY: $GATEWAY_KEY_LIVE
```

Hub writes these variables in the `.env` of the application before each release, and leaves the others as they are. It adds and changes, and never removes: a name that leaves the file stays on the server. The values are hidden in the logs. This is for Laravel applications: Cipi does not write the `.env` of the others.

## The branches called hub/…

Cipi deploys the last commit of a branch, and Hub sends one commit in particular. So it keeps a branch for each environment, `hub/production`, always on the commit that was let through, and has the application follow it. A preview has `hub/pull-12`.

Nobody pushes to them or merges into them, whatever the [rules of the branches](pull-requests.md#protected-branches) say, and they are not in the lists of Hub. `git fetch` brings them along: `hub/production` on your computer is the commit that production runs. After a rollback it goes back too.

An application that was deployed by a push moves to its `hub/` branch with the first release, and from then on a push alone does not deploy it any more. To give it back to the webhook, take the environment out of the file and tell the server:

```sh
cipi app edit shop --branch=main
```

## Who hears of it

An email goes to the owners and the maintainers when a release waits for them, and to who sent it when it fails, is rejected or is taken back: see [Notifications](notifications.md). A [webhook](webhooks.md#pipelines-deployments-and-pull-requests) can ask for the deployments, to write them in a chat.

## When something is not right

| What Hub says | What to do |
| --- | --- |
| There is no server called … for this project | An administrator adds it under **Cipi servers**, or opens it to the project. The name in the file has to be the same. |
| There is no application called … on … | **Create it** on the page of the environment, or correct the file. |
| The application … does not come from this repository | It was made for another one. Hub deploys only what comes from here. |
| The server does not accept the token of Hub | It was revoked, or the server was reinstalled. Make another one and give it to Hub. |
| This project has no secret named … | A maintainer adds it in the secrets of the project. |
| Hub cannot move its branch … | The repository has a branch called `hub`, and Git cannot have both. Rename it. |

A release that a restart of Hub leaves in the middle is picked up within two minutes, and what the server does goes on in the meantime.
