# Webhooks and deploy tokens

Two things connect a repository to a server that deploys it: a **deploy token**, with which the server reads the code, and a **webhook**, with which Hub tells the server that the code changed. Owners and maintainers find both under **Integrations**, on the page of the repository.

A server with [Cipi](cipi.md) adds them by itself. The same page keeps a [copy of the repository on GitHub](github.md).

## Deploy tokens

A deploy token clones and fetches one repository, and installs the [packages](packages.md#on-a-server) its code needs: the private ones of the project, and the mirrored ones. It does not push or publish, it does not open the other repositories of the project, and it does not work with the [API](api.md).

**Integrations › Create a deploy token**: a name that says which server will use it, and whether it installs packages too. The token starts with `hub_dep_` and is shown once; Hub stores only its hash. Use it as the password, with any user name:

```sh
git clone https://hub.example.com/git/acme-shop/shop-api.git
```

```text
Username for 'https://hub.example.com': server
Password for 'https://server@hub.example.com': hub_dep_…
```

It belongs to the repository, not to a person: it keeps working when whoever made it leaves the project. **Delete** stops it at once. The list says when each one was last used, and whether it is for *code only*: the ones made before Hub 1.1 are.

An [access token](../README.md#access-tokens) works on a server too, but it carries the rights of a person in every project of theirs. For a server, a deploy token is the right size.

## Webhooks

Hub calls a webhook when a branch or a tag of the repository is created, moves or is deleted: after a push, over HTTPS or SSH, and after a commit from the web editor.

![Integrations: the webhooks of a repository with the outcome of the last call, and the deploy tokens](img/shots/integrations-1080.webp)

**Integrations › Add a webhook** asks for:

- **Address**: it starts with `https://` and is on the public internet.
- **Secret**: at least 16 characters, from the tool that receives the call or made with **Generate**. It signs every call. It is stored encrypted and never shown again.
- **Branch**, if you like: the webhook then hears of that branch only. A pull request counts for the branch it goes into.
- **What it hears of**: pushes, pipelines, pull requests. Pushes alone, until you say otherwise.

**Test** calls the address at once, with a `ping`, and the list shows what it answered. Next to every webhook is the outcome of its last call: the status, or why there was no answer.

### What Hub sends

A `POST` with a JSON body, one for each branch or tag that moved, ten at most for one push. The format is the one of GitHub, so what receives GitHub's webhooks receives Hub's.

| Header | Value |
| --- | --- |
| `X-GitHub-Event`, `X-Hub-Event` | `push`, `pipeline`, `pull_request`, or `ping` for a test |
| `X-Hub-Signature-256` | `sha256=` and the HMAC-SHA256 of the body, with the secret as the key |
| `X-GitHub-Delivery`, `X-Hub-Delivery` | An identifier of the call |

```json
{
    "ref": "refs/heads/main",
    "before": "5f0c2a9d1e7b4c3a8f6e0d2b9c7a1e4f3b5d6c80",
    "after": "8c6dc74266078d5bf17525ce13721761b4f85c54",
    "created": false,
    "deleted": false,
    "repository": {
        "id": 1,
        "name": "shop-api",
        "full_name": "acme-shop/shop-api",
        "private": true,
        "default_branch": "main",
        "html_url": "https://hub.example.com/projects/acme-shop/shop-api",
        "clone_url": "https://hub.example.com/git/acme-shop/shop-api.git"
    },
    "pusher": { "name": "Sara Conti" },
    "head_commit": {
        "id": "8c6dc74266078d5bf17525ce13721761b4f85c54",
        "message": "Add a file",
        "timestamp": "2026-12-28T17:54:57Z",
        "url": "https://hub.example.com/projects/acme-shop/shop-api/tree/8c6dc74266078d5bf17525ce13721761b4f85c54",
        "author": { "name": "Sara Conti" }
    }
}
```

#### Pipelines, deployments and pull requests

A webhook that asked for them gets a `pipeline` when a run enters the queue (`"action": "started"`) and when it is over (`"finished"`, with the `status` it ended with):

```json
{
    "action": "finished",
    "pipeline": {
        "number": 42,
        "status": "failed",
        "trigger": "push",
        "ref": "main",
        "ref_type": "branch",
        "commit": "8c6dc74266078d5bf17525ce13721761b4f85c54",
        "subject": "Add a file",
        "duration": 61,
        "error": null,
        "html_url": "https://hub.example.com/projects/acme-shop/shop-api/pipelines/42"
    },
    "repository": { "full_name": "acme-shop/shop-api", "…": "as above" },
    "sender": { "name": "Sara Conti" }
}
```

A `deployment` says `waiting` when it needs an approval, `started` when the server begins, and `finished`:

```json
{
    "action": "finished",
    "deployment": {
        "number": 7,
        "kind": "deploy",
        "status": "rolled_back",
        "environment": "staging",
        "pull_request": null,
        "commit": "8c6dc74266078d5bf17525ce13721761b4f85c54",
        "subject": "Add a file",
        "release": "12",
        "url": "https://staging.shop.example.com",
        "duration": 48,
        "error": "The new release does not work: /up answers HTTP 500.",
        "html_url": "https://hub.example.com/projects/acme-shop/shop-api/deployments/7"
    },
    "repository": { "full_name": "acme-shop/shop-api", "…": "as above" },
    "sender": { "name": "Sara Conti" }
}
```

The `status` at the end is `succeeded`, `failed`, `rolled_back`, `blocked` (by the pipeline or the scan), `rejected` or `canceled`. `kind` is `deploy` or `rollback`.

A `pull_request` has `pull_request` in the shape of GitHub (`number`, `title`, `state`, `merged`, `draft`, `head`, `base`, `html_url`) and one of these as its `action`: `opened`, `updated` (new commits), `edited`, `drafted`, `ready`, `reviewed` (with `review.state`), `commented`, `merged`, `closed`, `reopened`.

For a branch that was created, `before` is forty zeros; for one that was deleted, `after` is, and `head_commit` is `null`. The body carries names and no email address.

### Checking the signature

Compute it on the body as it came, before parsing it, and compare in constant time:

```php
$expected = 'sha256='.hash_hmac('sha256', $request->getContent(), config('services.hub.secret'));

abort_unless(hash_equals($expected, (string) $request->header('X-Hub-Signature-256')), 403);
```

### When a call goes out

After the push is answered: whoever pushed does not wait for it. All the webhooks of the repository are called at the same time, and each has ten seconds. A call that fails is not repeated: the list says why, and **Test** or the next push tries again.

### Addresses Hub does not call

The call leaves from the server of Hub, so Hub refuses an address that only that server could reach: `localhost`, private networks, the metadata address of a cloud provider, and names that point to any of them. It calls the address it checked, whatever the DNS says a moment later, and it does not follow redirects.

If the servers to call are on your own network, `HUB_WEBHOOKS_ALLOW_PRIVATE=true` lifts the refusal, for `http://` addresses too. Whoever manages a repository can then make Hub call the machines of that network.

## Settings

| Setting | Default | What it is |
| --- | --- | --- |
| `HUB_WEBHOOKS_ALLOW_PRIVATE` | `false` | Whether webhooks may call private addresses, and `http://` ones |
| `HUB_WEBHOOKS_TIMEOUT` | `10` | Seconds a call may take |
