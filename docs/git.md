# Git over HTTPS

Hub speaks Git's own smart HTTP protocol. The Git command line, an IDE, a deploy script: anything that clones from an HTTPS address works with it.

## The address

```text
https://hub.example.com/git/<project>/<repository>.git
```

The **Clone** button of a repository shows it and copies it.

## Signing in

Git asks for a user name and a password. The password is an [access token](../README.md#access-tokens), never the password of your account. The user name can be anything.

```sh
git clone https://hub.example.com/git/acme-shop/shop-api.git
```

```text
Username for 'https://hub.example.com': andrea
Password for 'https://andrea@hub.example.com': hub_pat_…
```

To stop typing it, let Git keep the token in the keychain of your system:

```sh
git config --global credential.helper osxkeychain   # macOS
git config --global credential.helper manager       # Windows, Git Credential Manager
git config --global credential.helper cache         # Linux: in memory, for a while
```

On a server, use a [deploy token](webhooks.md#deploy-tokens) instead: it reads one repository and nothing else, and it can be deleted without touching anybody's laptop. A script can pass it from the environment:

```sh
git clone "https://deploy:${HUB_DEPLOY_TOKEN}@hub.example.com/git/acme-shop/shop-api.git"
```

## Who can do what

| Role | Clone and fetch | Push |
| --- | --- | --- |
| Reporter | Yes | No |
| Developer, maintainer, owner | Yes | Yes |
| A deploy token | Yes, its repository only | No |

## When Git says no

| What you see | Why |
| --- | --- |
| `Authentication failed` | No token, a wrong one, or one that expired or was revoked |
| `repository … not found` | The repository does not exist, or you are not a member of its project. Hub does not say which of the two. |
| `The requested URL returned error: 403` | The token is fine, but its owner is a reporter in this project and cannot push, or it is a deploy token |

## Under the hood

Hub answers three addresses per repository: `info/refs`, `git-upload-pack` for clones and fetches, and `git-receive-pack` for pushes. For each request it checks the token and the role, then runs `git http-backend` on the repository and streams the request in and the answer out, so a large clone or push does not pass through PHP's memory. Protocol version 2 and compressed requests go through as Git sends them.

After a push, Hub records when it happened, starts the [pipelines](pipelines.md) and calls the [webhooks](webhooks.md). After the first push, it points the repository at a branch that exists.

## Large pushes

A push travels through the web server and PHP, so their limits apply to it: [Production](production.md#the-web-server-nginx) lists the ones to raise.

## Not yet

Git over SSH, with keys, is next on the [roadmap](roadmap.md). Git LFS is not supported.
