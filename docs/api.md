# API

A small REST API for the tools that work with your repositories: a deploy script, a panel, a server with [Cipi](cipi.md). It lists projects and repositories, and manages [webhooks and deploy tokens](webhooks.md). It does not do everything the interface does: creating projects and repositories, for one, is still a matter of the browser.

## Signing in

With an [access token](../README.md#access-tokens) made for it: tick **Use the API too** when you create one. A token made without it, for Git and packages, is refused, and so is a deploy token.

```sh
curl -H "Authorization: Bearer ${HUB_TOKEN}" https://hub.example.com/api/v1/repositories
```

The token has your role in each project, no more: a reporter reads, an owner or a maintainer also manages deploy tokens and webhooks. What you are not a member of answers `404`, like what does not exist.

## Addresses

All under `/api/v1`. A repository is `{project}/{repository}`, as in its Git address without `.git`.

| Request | What it does | Who |
| --- | --- | --- |
| `GET /user` | Whose token this is | Everybody |
| `GET /projects` | Your projects, with your role | Everybody |
| `GET /repositories` | The repositories of your projects | Everybody |
| `GET /repositories/{project}/{repository}` | One repository | Members |
| `GET /repositories/{project}/{repository}/branches` | Its branches, with the commit of each | Members |
| `GET /repositories/{project}/{repository}/pipelines` | Its last 50 pipelines | Members |
| `GET /repositories/{project}/{repository}/deploy-tokens` | Its deploy tokens, without their value | Owners, maintainers |
| `POST /repositories/{project}/{repository}/deploy-tokens` | A new one: `name`. The answer has the `token`, this once | Owners, maintainers |
| `DELETE /repositories/{project}/{repository}/deploy-tokens/{id}` | Deletes one | Owners, maintainers |
| `GET /repositories/{project}/{repository}/webhooks` | Its webhooks, with the outcome of the last call | Owners, maintainers |
| `POST /repositories/{project}/{repository}/webhooks` | A new one: `url`, `secret` | Owners, maintainers |
| `POST /repositories/{project}/{repository}/webhooks/{id}/ping` | Calls it now, and says how it went | Owners, maintainers |
| `DELETE /repositories/{project}/{repository}/webhooks/{id}` | Deletes one | Owners, maintainers |

## Answers

JSON, with what you asked for under `data`:

```json
{
    "data": [
        {
            "full_name": "acme-shop/shop-api",
            "project": "acme-shop",
            "name": "shop-api",
            "description": "The API of the shop",
            "default_branch": "main",
            "pushed_at": "2026-12-28T17:54:57Z",
            "clone_url": "https://hub.example.com/git/acme-shop/shop-api.git",
            "html_url": "https://hub.example.com/projects/acme-shop/shop-api",
            "role": "owner",
            "can": { "write": true, "manage": true }
        }
    ]
}
```

A `DELETE` answers `204` and nothing else. An error has a `message`, and a `422` says under `errors` what is wrong with each field.

| Status | Why |
| --- | --- |
| `401` | No token, a wrong one, or one that expired or was revoked |
| `403` | The token was not made for the API, or your role does not allow this |
| `404` | It does not exist, or you are not a member of its project |
| `422` | A field is missing or will not do |
| `429` | More than 120 requests in a minute |
