# API and webhooks

What a script needs to work with Hub without a browser: read projects, repositories, branches and commits, create a repository, start a pipeline, and be told about a push the moment it happens. [Studio](https://studio.web.ap.it/) uses nothing else.

## The first request

Create a token in **Settings › Access tokens** and choose **Git and API**. The other two levels, *Read only* and *Git*, do not open the API.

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
| `GET /repositories` | Every repository you can see, the last pushed first | A member |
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
    "project": { "slug": "acme-shop", "name": "Acme Shop" },
    "description": "Orders, payments and stock",
    "default_branch": "main",
    "can": { "write": true, "manage": true },
    "clone_url": "https://hub.example.com/git/acme-shop/shop-api.git",
    "ssh_url": "git@hub.example.com:acme-shop/shop-api.git",
    "html_url": "https://hub.example.com/projects/acme-shop/shop-api",
    "pushed_at": "2026-12-28T09:12:44+00:00",
    "created_at": "2026-11-02T15:03:10+00:00"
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

## Long lists

A list comes in pages of 50. `per_page` takes up to 100, and `links.next` is the address of the next page, or `null` at the end:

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

## Webhooks

A webhook is a request Hub sends to an address of yours at every push: over HTTPS, over SSH, or from the web editor. Owners and maintainers add one with **Webhooks** on the page of a repository, or with the API:

```sh
curl https://hub.example.com/api/v1/repositories/acme-shop/shop-api/webhooks \
  -H "Authorization: Bearer $HUB_TOKEN" -H "Content-Type: application/json" \
  -d '{"url": "https://deploy.example.com/hooks/hub", "secret": "'"$WEBHOOK_SECRET"'", "branch": "main"}'
```

![The webhooks of a repository, with the answer of the last delivery, and the form to add one](img/shots/webhooks-1080.webp)

`branch` is optional: without it, the webhook hears of every branch and tag. The secret has at least 16 characters, is stored encrypted and is never shown again. A repository has ten webhooks at most.

| Request | What it does |
| --- | --- |
| `GET …/webhooks` | The webhooks, each with the outcome of its last delivery |
| `POST …/webhooks` | Adds one: `url`, `secret`, `branch` |
| `DELETE …/webhooks/{id}` | Removes it |
| `POST …/webhooks/{id}/ping` | Sends a test and says how it went |

### What arrives

One request for each branch or tag that moved:

```text
X-Hub-Event: push
X-Hub-Delivery: 9d3f1c1e-6a0f-4a51-9d0b-3c1d3c0c9f55
X-Hub-Signature-256: sha256=5f0c…
```

```json
{
  "event": "push",
  "ref": "refs/heads/main",
  "before": "1f0e…",
  "after": "93c9…",
  "created": false,
  "deleted": false,
  "repository": {
    "full_name": "acme-shop/shop-api",
    "default_branch": "main",
    "clone_url": "https://hub.example.com/git/acme-shop/shop-api.git",
    "html_url": "https://hub.example.com/projects/acme-shop/shop-api"
  },
  "pusher": { "name": "Ada Lovelace" },
  "head_commit": { "sha": "93c9…", "subject": "Add refunds", "author": "Ada Lovelace", "date": "2026-12-28T09:12:41+00:00" }
}
```

`before` is all zeros for a branch that is new, `after` for one that was deleted. No e-mail address leaves Hub.

### Checking the signature

`X-Hub-Signature-256` is the HMAC-SHA256 of the body, exactly as it arrived, with your secret. Check it before you read anything else:

```php
$expected = 'sha256='.hash_hmac('sha256', $request->getContent(), config('services.hub.secret'));

abort_unless(hash_equals($expected, (string) $request->header('X-Hub-Signature-256')), 401);
```

### Deliveries

Answer with a `2xx` within ten seconds, and do the slow work afterwards. If you do not, Hub tries once more and then waits for the next push: the page of the webhooks shows the last answer it got.

Hub does not deliver to its own machine or to link-local addresses, where a cloud keeps the credentials of the server. A webhook for a service on the same server needs `HUB_WEBHOOKS_ALLOW_LOCAL=true`: turn it on only if you trust everybody who can add one.
