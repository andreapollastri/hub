# API

What you do in the browser, a script does here: read the code and write it, open a pull request and merge it, start a pipeline, send a commit to production, bring people in. [Studio](https://studio.web.ap.it/) and a server with [Cipi](cipi.md) work this way. A few things [stay in the browser](#what-stays-in-the-browser), on purpose.

## The first request

Create a token in **Settings › Access tokens** and choose **Git and API**:

```sh
curl https://hub.example.com/api/v1/user -H "Authorization: Bearer $HUB_TOKEN"
```

```json
{
  "data": {
    "id": 1,
    "name": "Ada Lovelace",
    "email": "ada@example.com",
    "administrator": false,
    "project": null,
    "pipelines": true
  }
}
```

`project` is the one project the token opens, when it was made for one. `pipelines` says whether pipelines are on in this Hub.

Every address starts with `/api/v1`. A request sends and gets JSON, and an answer keeps its content under `data`. Times are in UTC, such as `2026-12-28T09:12:44Z`.

## Two kinds of token

A token does what the person who made it can do: the [roles](../README.md#roles) are the ones of the browser. Two levels open the API:

| Level | What it is for |
| --- | --- |
| **Git and API** | The everyday work: code, pull requests, pipelines, deployments, secrets, packages, webhooks. This is the one for a tool that somebody else wrote |
| **Everything** | That, and what the pages of Hub ask your password for again: the people of a project, its settings, renaming, moving and deleting. For an administrator, the whole server |

With a token for *Git and API* an administrator is a person like the others. So the token of a tool that leaks lets nobody in, deletes nothing and does not touch the server. In the tables below, what needs a token for *Everything* is marked with ●.

## Projects

| Request | What it does | Who |
| --- | --- | --- |
| `GET /projects` | Your projects, with your role in each | A member |
| `POST /projects` | A new one: `name`, `stack` (`laravel`, `symfony`, `wordpress`, `package` or `other`), `description` | Who may [create projects](people.md#who-can-come-in) |
| `GET /projects/{project}` | One project | A member |
| `PUT /projects/{project}` | Changes `name`, `slug`, `description`, `stack`. The old address goes on working | An owner ● |
| `DELETE /projects/{project}?confirmation={project}` | Deletes it, with its repositories and its private packages | An owner ● |
| `GET /projects/{project}/members` | Who is in it, with their role | A member |
| `POST /projects/{project}/members` | Brings somebody in: `email`, `role`. Who has no account gets an [invitation](people.md#invitations), and the answer has its link | An owner ● |
| `PUT /projects/{project}/members/{person}` | Changes their `role` | An owner ● |
| `DELETE /projects/{project}/members/{person}` | Takes them out. With your own `id`, you leave | An owner ●, or the person ● |
| `GET /projects/{project}/invitations` | The invitations that wait | An owner ● |
| `POST /projects/{project}/invitations/{invitation}` | A new link. The one before stops working | An owner ● |
| `DELETE /projects/{project}/invitations/{invitation}` | Withdraws it | An owner ● |
| `GET /projects/{project}/secrets` | The names of the [secrets](pipelines.md#secrets). The values never come out | A maintainer |
| `PUT /projects/{project}/secrets/{name}` | Adds one, or gives it a new `value` | A maintainer |
| `DELETE /projects/{project}/secrets/{name}` | Deletes it | A maintainer |
| `GET /projects/{project}/audit` | The [security log](security.md#the-security-log), the newest line first. `action` and `person` keep some of them | An owner |

In a `PUT`, here and below, what you do not name stays as it is.

## Repositories

| Request | What it does | Who |
| --- | --- | --- |
| `GET /repositories` | Every repository you can see, project by project | A member |
| `GET /projects/{project}/repositories` | The ones of a project | A member |
| `POST /projects/{project}/repositories` | A new one: `name`, and `description` and `readme` (true or false) if you like | A maintainer |
| `GET /repositories/{project}/{repository}` | One repository | A member |
| `PUT /repositories/{project}/{repository}` | Changes `description` and `default_branch`, and for an owner the `name` | A maintainer ● |
| `POST /repositories/{project}/{repository}/move` | To another `project`, where you could create one | An owner ● |
| `DELETE /repositories/{project}/{repository}?confirmation={repository}` | Deletes it, with its history | An owner ● |

A repository says what you need to clone it and what you may do in it:

```json
{
  "data": {
    "full_name": "acme-shop/shop-api",
    "name": "shop-api",
    "project": "acme-shop",
    "description": "Orders, payments and stock",
    "default_branch": "main",
    "role": "maintainer",
    "can": { "write": true, "manage": true },
    "clone_url": "https://hub.example.com/git/acme-shop/shop-api.git",
    "ssh_url": "git@hub.example.com:acme-shop/shop-api.git",
    "html_url": "https://hub.example.com/projects/acme-shop/shop-api",
    "pushed_at": "2026-12-28T09:12:44Z",
    "created_at": "2026-11-02T15:03:10Z"
  }
}
```

`ssh_url` is `null` on a Hub that does not answer [over SSH](git.md#over-ssh).

From here on, `…` stands for `/repositories/{project}/{repository}`.

## Code

| Request | What it does | Who |
| --- | --- | --- |
| `GET …/branches` | The branches, each with its last commit | A member |
| `GET …/tags` | The tags | A member |
| `GET …/commits?ref=main` | The history of a branch, a tag or a commit | A member |
| `GET …/commits/{sha}` | One commit, with the files it changed and the patch | A member |
| `GET …/compare?source=feature&target=main` | What a branch would bring to another: commits, files, patch | A member |
| `GET …/contents/{path}?ref=main` | A file with its `content`, or a directory with its `entries`. The root without a path | A member |
| `PUT …/contents/{path}` | Commits a file, new or changed | A developer |
| `GET …/archive?ref=main` | A ZIP | A member |
| `GET …/branch-rules` | The [protected branches](pull-requests.md#protected-branches) | A maintainer |
| `POST …/branch-rules` | A new rule: `pattern`, `push`, `merge`, `force`, `delete`, `approvals`, `pipeline`, `security` | An owner ● |
| `PUT …/branch-rules/{rule}` | Changes it | An owner ● |
| `DELETE …/branch-rules/{rule}` | Removes it | An owner ● |

To write a file:

```sh
curl -X PUT https://hub.example.com/api/v1/repositories/acme-shop/shop-api/contents/docs/hours.md \
  -H "Authorization: Bearer $HUB_TOKEN" -H "Content-Type: application/json" \
  -d '{"content": "# Opening hours\n", "message": "Add the opening hours", "branch": "docs/hours"}'
```

- `branch`: the default one if you do not say. One that does not exist is made, from the default branch or from the one in `from`.
- `base`: the commit you read the file from. If somebody pushed to the branch since then, the answer is `422` and nothing is written.
- `encoding`: `base64` for a file that is not text.
- `allow_secrets`: `true` for a file that [looks like it holds a key](security-scans.md) and does not.

It is a push like any other: the rules of the branch count, and pipelines, scans and webhooks start.

## Pull requests

| Request | What it does | Who |
| --- | --- | --- |
| `GET …/pulls?status=open` | The [pull requests](pull-requests.md), the newest first: `open`, `merged`, `closed` or `all`. `source` and `target` keep the ones of a branch | A member |
| `POST …/pulls` | Opens one: `source`, `target`, `title`, and `description`, `draft` and `reviewers` (a list of `id`) | A developer |
| `GET …/pulls/{number}` | One, with its reviews, its pipeline, its preview and, under `merge`, what it waits for | A member |
| `PUT …/pulls/{number}` | Changes `title`, `description`, `target`, `draft` | Its author, or a maintainer |
| `PUT …/pulls/{number}/state` | `open`: `false` closes it, `true` opens it again | Its author, or a maintainer |
| `PUT …/pulls/{number}/reviewers` | Who is asked: `reviewers`, a list of `id` | A developer |
| `GET …/pulls/{number}/commits` | Its commits | A member |
| `GET …/pulls/{number}/changes` | The files and the patch | A member |
| `GET …/pulls/{number}/timeline` | What happened and what was said, in order | A member |
| `POST …/pulls/{number}/reviews` | A review: `verdict` (`approved`, `changes` or `comment`) and `body` | A developer |
| `GET …/pulls/{number}/comments` | The conversations | A member |
| `POST …/pulls/{number}/comments` | Says something: `body`. About a line, with `path`, `line` and `side` (`new` or `old`). An answer, with `thread_id` | A member |
| `PUT …/pulls/{number}/comments/{comment}` | Changes the `body` of yours | Its author |
| `DELETE …/pulls/{number}/comments/{comment}` | Deletes it | Its author, or a maintainer |
| `PUT …/pulls/{number}/comments/{comment}/resolved` | `resolved`: `true` or `false` | A developer, or who started the conversation |
| `POST …/pulls/{number}/merge` | Merges it: `method` (`merge` or `squash`), and `delete_branch` | Who the [rules](pull-requests.md#protected-branches) say |
| `DELETE …/pulls/{number}/branch` | Deletes the branch of one that is over | A developer |

A review and a merge are about the newest commit. Send the `head_sha` you looked at, and they are refused if somebody pushed since.

## Pipelines

| Request | What it does | Who |
| --- | --- | --- |
| `GET …/pipelines?ref=main` | The runs, the newest first. `ref` keeps the ones of a branch or a tag | A member |
| `POST …/pipelines` | Runs the pipeline of a `branch` now | A developer |
| `GET …/pipelines/{number}` | One run, with its jobs, their steps, the remarks and the artifacts | A member |
| `GET …/pipelines/{number}/steps/{step}/log` | What a step printed, as plain text | A member |
| `GET …/pipelines/{number}/artifacts/{artifact}` | Downloads an [artifact](pipelines.md#artifacts) | A member |
| `POST …/pipelines/{number}/cancel` | Stops it | A developer |
| `POST …/pipelines/{number}/rerun` | Runs the same commit again | A developer |

## Deployments

| Request | What it does | Who |
| --- | --- | --- |
| `GET /environments` | The [environments](deployments.md) of all your projects: what is live, since when, how far behind | A member |
| `GET …/environments` | The ones of a repository | A member |
| `PUT …/environments/{environment}` | `paused` with a `why`, and `always_ask` for an approval | A maintainer |
| `POST …/environments/{environment}/check` | Asks the server again what is there | A developer |
| `POST …/environments/{environment}/rollback` | Brings the release of before back | A developer, or a maintainer where it takes an approval |
| `POST …/environments/{environment}/application` | Creates the application there: `domain`, and `php` and `database` | A maintainer |
| `GET …/deployments` | What went out, the newest first. `environment` and `status` keep some of them | A member |
| `POST …/deployments` | Sends a commit: `environment`, and `ref`, a branch, a tag or a commit | A developer |
| `GET …/deployments/{number}` | One, step by step | A member |
| `POST …/deployments/{number}/approve` | Lets it go | A maintainer |
| `POST …/deployments/{number}/reject` | Does not, with a `note` | A maintainer |
| `POST …/deployments/{number}/cancel` | Stops one that has not started | A developer |

## Security

| Request | What it does | Who |
| --- | --- | --- |
| `GET /security/findings` | The [problems](security-scans.md) of all your projects, the worst first | A member |
| `GET …/security/findings` | The ones of a repository. `state` is `open`, `dismissed` or `fixed`; `kind` is `secret`, `dependency` or `code` | A member |
| `PUT …/security/findings/{fingerprint}` | Dismisses one: `reason` (`revoked`, `false` or `accepted`) and a `note` | A maintainer |
| `DELETE …/security/findings/{fingerprint}` | Opens it again | A maintainer |
| `GET …/security` | The last scan, and how many problems are open | A member |
| `PUT …/security` | `refuse_secrets`: whether a push with a key is sent back | A maintainer |
| `POST …/security/scan` | Scans the default branch now | A developer |

## Webhooks and deploy tokens

| Request | What it does | Who |
| --- | --- | --- |
| `GET …/webhooks` | The webhooks, each with the outcome of its last call | A maintainer |
| `POST …/webhooks` | Adds one: `url`, `secret`, `branch` to hear of one branch only, and `events`, a list among `push`, `pipeline`, `deployment` and `pull_request` | A maintainer |
| `POST …/webhooks/{webhook}/ping` | Calls it now, and says how it went | A maintainer |
| `DELETE …/webhooks/{webhook}` | Removes it | A maintainer |
| `GET …/deploy-tokens` | The deploy tokens, without their value | A maintainer |
| `POST …/deploy-tokens` | Makes one: `name`, and `packages: false` for a token that reads the code alone. The answer has the `token`, this once | A maintainer |
| `DELETE …/deploy-tokens/{token}` | Deletes it: whatever uses it stops reading at once | A maintainer |

[Webhooks and deploy tokens](webhooks.md) says what each one is for, and what a webhook sends.

## A copy on GitHub

| Request | What it does | Who |
| --- | --- | --- |
| `GET …/mirror` | The [copy](github.md), and how it is. `404` if there is none | A maintainer |
| `PUT …/mirror` | Sets it up or changes it: `url`, `token`, `branches` (a list of names, or `null` for all of them), `tags` | A maintainer |
| `POST …/mirror/sync` | Sends what is new now. With `overwrite: true`, also over what somebody else pushed there | A maintainer |
| `DELETE …/mirror` | Forgets the address and the token. What is there stays | A maintainer |

## Packages

To install and to publish, Composer and npm have [addresses of their own](packages.md). These are for looking after them:

| Request | What it does | Who |
| --- | --- | --- |
| `GET /packages?kind=private&q=pdf` | The packages: `private`, `mirrored`, or `review` for the ones that wait for an administrator | Anybody, the private ones of their projects |
| `GET /packages/{ecosystem}/{name}` | One, `composer` or `npm`, with its versions, its advisories and its history. `version` looks for some of them | The same |
| `POST /packages` | Serves a `repository`, such as `acme-shop/pdf`, as a private Composer package | A maintainer |
| `PUT /packages/{package}` | For a private one `gated`, whether it [waits for its pipeline](packages.md#versions-that-wait-for-their-pipeline). For a mirrored one `status` (`active` or `blocked`) and `cooldown_days`, its [waiting time](mirror.md#a-package-that-waits-more-less-or-not-at-all), or `null` for the one of the rules | A maintainer; for a mirrored one an administrator ● |
| `POST /packages/{package}/sync` | Reads it again | The same |
| `POST /packages/{package}/versions` | Decides about a `version`: an `action` among `approve`, `block`, `clear` and `refetch`, with a `note`; for a private one `release` and `delete` | The same |
| `POST /packages/{package}/projects` | [Shares](packages.md#sharing-a-package) a private one with another `project` of yours | A maintainer |
| `DELETE /packages/{package}/projects/{project}` | Stops sharing it | A maintainer |
| `DELETE /packages/{package}` | Takes it out of the registry | The same as for a change |
| `GET /package-rules` | The [rules](mirror.md#the-rules) of the mirror | Anybody |
| `PUT /package-rules` | Changes the ones you name, such as `cooldown_days` or the `direct` list | An administrator ● |

`{package}` is the `id` that the first two give.

## Notifications

| Request | What it does | Who |
| --- | --- | --- |
| `GET /user/notifications` | What you get [emails](notifications.md) about, and from which projects | You |
| `PUT /user/notifications` | `topics` and `projects`: the lists of the ones that are on | You |

## The server

For administrators, with a token for *Everything* ●. Everybody else gets `403`.

| Request | What it does |
| --- | --- |
| `GET /server` | The version, whether an [update](updates.md) waits, and how the [backups](backups.md) are. The one for a monitor |
| `GET /server/projects` | Every project, also the ones you are not in |
| `PUT /server/updates` | `channel` (`stable` or `beta`), and `automatic`, for the update of every night |
| `POST /server/updates/check` | Looks for a new version |
| `POST /server/updates` | Updates now. With `force: true`, also when there is nothing new |
| `GET /server/backups` | The backups that were made, the newest first |
| `POST /server/backups` | Backs up now, everywhere or to one `destination` |
| `GET /server/people` | [Everybody](people.md), with their projects. `email` looks for one |
| `GET /server/people/{person}` | One person |
| `PUT /server/people/{person}` | Changes `name`, `email`, `admin`, `suspended` |
| `DELETE /server/people/{person}` | Deletes an account: `confirmation`, their email address; `successor`, the `id` of who takes the projects where they are the only owner; `erase`, to take the name out of the security log |
| `DELETE /server/people/{person}/doors` | Signs them out everywhere, and deletes their tokens and keys |
| `GET /server/people/{person}/export` | Everything Hub knows about them |
| `PUT /server/people/{person}/projects/{project}` | Puts them in a project, or changes their `role` there |
| `DELETE /server/people/{person}/projects/{project}` | Takes them out of it |
| `GET /server/people/settings` | Who can come in, who invites, who creates projects |
| `PUT /server/people/settings` | Changes `registration` (true or false), `invitations` (`admins` or `owners`), `projects` (`admins` or `everyone`) |
| `GET /server/invitations` | The invitations that wait |
| `POST /server/invitations` | Invites an `email`, with a `name` and `projects`, such as `{"acme-shop": "developer"}` |
| `POST /server/invitations/{invitation}` | A new link |
| `DELETE /server/invitations/{invitation}` | Withdraws it |
| `GET /server/cipi` | The [servers](deployments.md) Hub deploys to |
| `POST /server/cipi` | Adds one: `name`, `url`, `token`, and `all_projects` or a list of `projects` |
| `GET /server/cipi/{server}` | One server, with what runs there |
| `PUT /server/cipi/{server}` | Changes it. A new `url` asks for the `token` again |
| `POST /server/cipi/{server}/check` | Asks it whether it is there |
| `DELETE /server/cipi/{server}` | Forgets it. What runs there goes on |

A new colleague, in the two projects they work on:

```sh
curl -X POST https://hub.example.com/api/v1/server/invitations \
  -H "Authorization: Bearer $HUB_TOKEN" -H "Content-Type: application/json" \
  -d '{"email": "sara@example.com", "projects": {"acme-shop": "developer", "billing": "reporter"}}'
```

## What stays in the browser

What opens an account, and what opens everything at once. A token, even one that opens *Everything*, does none of this:

- your own password, second factor, passkeys, access tokens and SSH keys
- a link for a new password for somebody else, or their second factor turned off
- the providers of [single sign-on](sso.md): whoever adds one can come in as anybody
- the destinations of the backups, the recovery sheet, and bringing a repository back

So whoever gets hold of a token does not turn it into an account, and cannot read or replace the backups. The API writes in the security log like the browser does, and each line says that it came from there.

## Long lists

Commits, pipelines, pull requests, deployments, packages, findings and the lines of the logs come 50 at a time, everything else whole, up to a thousand. `per_page` asks for pages of up to 100, and `links.next` is the address of the next one, or `null` at the end:

```sh
curl "https://hub.example.com/api/v1/repositories?per_page=100" -H "Authorization: Bearer $HUB_TOKEN"
```

A patch stops at 3 MB, and then says `"complete": false`: for the rest, use Git.

## When Hub says no

A `DELETE` answers `204` and nothing else. The others:

| Answer | Why |
| --- | --- |
| `401` | No token, a wrong one, or one that expired or was revoked |
| `403` | The token does not open the API or this part of it, or your role in the project does not allow this. `message` says which |
| `404` | It does not exist, or you are not a member of its project. Hub does not say which of the two |
| `422` | Something in the request is not right: `errors` says what, field by field |
| `429` | More than 300 requests in a minute (`HUB_API_PER_MINUTE`). `Retry-After` says how many seconds to wait |
