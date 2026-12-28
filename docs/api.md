# API

What a script needs to work with Hub without a browser: read projects, repositories, branches and commits, create a repository, start a pipeline, add a [webhook or a deploy token](webhooks.md). [Studio](https://studio.web.ap.it/) and a server with [Cipi](cipi.md) use nothing else.

## The first request

Create a token in **Settings › Access tokens** and choose **Git and API**. The other two levels, *Read only* and *Git*, do not open the API, and neither does a deploy token.

```sh
curl https://hub.example.com/api/v1/user -H "Authorization: Bearer $HUB_TOKEN"
```

```json
{
  "data": {
    "name": "Ada Lovelace",
    "email": "ada@example.com",
    "pipelines": true
  }
}
```

`pipelines` says whether pipelines are on in this Hub.

Every address starts with `/api/v1`. A request sends and gets JSON, and an answer keeps its content under `data`. A token does what the person who made it can do: the [roles](../README.md#roles) are the ones of the browser.

## Projects and repositories

| Request | What it does | Needs |
| --- | --- | --- |
| `GET /projects` | Your projects, with your role in each | A member |
| `POST /projects` | A new project: `name`, `stack`, and `description` if you like | Anybody |
| `GET /projects/{project}` | One project | A member |
| `GET /projects/{project}/repositories` | Its repositories | A member |
| `POST /projects/{project}/repositories` | A new repository: `name`, and `description` and `readme` (true or false) if you like | A maintainer |
| `GET /repositories` | Every repository you can see, project by project | A member |
| `GET /repositories/{project}/{repository}` | One repository | A member |
| `GET /repositories/{project}/{repository}/branches` | Its branches, each with its last commit | A member |
| `GET /repositories/{project}/{repository}/tags` | Its tags | A member |
| `GET /repositories/{project}/{repository}/commits?ref=main` | The history of a branch, a tag or a commit | A member |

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

## Pipelines

| Request | What it does | Needs |
| --- | --- | --- |
| `GET …/pipelines?ref=main` | The runs, the newest first. `ref` keeps the ones of a branch or a tag | A member |
| `POST …/pipelines` | Runs the pipeline of a `branch` now | A developer |
| `GET …/pipelines/{number}` | One run, with its jobs and their steps | A member |
| `GET …/pipelines/{number}/steps/{step}/log` | What a step printed, as plain text | A member |
| `POST …/pipelines/{number}/cancel` | Stops it | A developer |
| `POST …/pipelines/{number}/rerun` | Runs the same commit again | A developer |

`…` stands for `/repositories/{project}/{repository}`.

## Webhooks and deploy tokens

| Request | What it does | Needs |
| --- | --- | --- |
| `GET …/webhooks` | The webhooks, each with the outcome of its last call | A maintainer |
| `POST …/webhooks` | Adds one: `url`, `secret`, `branch` to hear of one branch only, and `events`, a list among `push`, `pipeline` and `pull_request` | A maintainer |
| `POST …/webhooks/{id}/ping` | Calls it now, and says how it went | A maintainer |
| `DELETE …/webhooks/{id}` | Removes it | A maintainer |
| `GET …/deploy-tokens` | The deploy tokens, without their value | A maintainer |
| `POST …/deploy-tokens` | Makes one: `name`, and `packages: false` for a token that reads the code alone. The answer has the `token`, this once | A maintainer |
| `DELETE …/deploy-tokens/{id}` | Deletes it: whatever uses it stops reading at once | A maintainer |

[Webhooks and deploy tokens](webhooks.md) says what each one is for, and what a webhook sends. A `DELETE` answers `204` and nothing else.

## Long lists

Commits and pipelines come 50 at a time, everything else whole, up to a thousand. `per_page` asks for pages of up to 100, and `links.next` is the address of the next one, or `null` at the end:

```sh
curl "https://hub.example.com/api/v1/repositories?per_page=100" -H "Authorization: Bearer $HUB_TOKEN"
```

## When Hub says no

| Answer | Why |
| --- | --- |
| `401` | No token, a wrong one, or one that expired or was revoked |
| `403` | The token does not open the API, or your role in the project does not allow this |
| `404` | It does not exist, or you are not a member of its project. Hub does not say which of the two |
| `422` | Something in the request is not right: `errors` says what, field by field |
| `429` | More than 300 requests in a minute (`HUB_API_PER_MINUTE`). `Retry-After` says how many seconds to wait |
