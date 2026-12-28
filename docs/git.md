# Clone and push

There are two ways to the same repository, and the **Clone** button of its page walks you through both.

| | HTTPS | SSH |
| --- | --- | --- |
| Git signs in with | An access token | A key of your computer |
| You do once | Paste it when Git asks | Add its public half to Hub |
| Good for | Scripts, strict networks | A computer you use every day |

Whichever you choose, your role decides what you can do. The password of your account opens the web pages and nothing else: **Git never takes it**.

## Over HTTPS

**1. Create a token.** The **Clone** button has *Create a token for this computer*. It is shown once: copy it.

**2. Clone.** The user name can be anything; your e-mail address is a good one. The password is the token.

```sh
git clone https://hub.example.com/git/acme-shop/shop-api.git
```

```text
Username for 'https://hub.example.com': ada@example.com
Password for 'https://ada%40example.com@hub.example.com': hub_pat_…
```

**3. Let Git remember it.** macOS and Windows do it by themselves. If yours does not, or on Linux:

```sh
git config --global credential.helper osxkeychain   # macOS
git config --global credential.helper manager       # Windows, Git Credential Manager
git config --global credential.helper store         # Linux: in a file of your home folder, readable
```

If Git keeps sending an old token, make it forget that one, and it asks again:

```sh
printf 'protocol=https\nhost=hub.example.com\n\n' | git credential reject
```

### On a server or in a script

On a server, use a [deploy token](webhooks.md#deploy-tokens): it reads one repository and nothing else, and it can be deleted without touching anybody's laptop. A script that needs more takes an access token of its own, *Read only* if it never pushes, and with an expiration. Pass either from the environment:

```sh
git clone "https://deploy:${HUB_DEPLOY_TOKEN}@hub.example.com/git/acme-shop/shop-api.git"
```

## Over SSH

**1. Find your public key**, or make one:

```sh
cat ~/.ssh/id_ed25519.pub       # is there one already?
ssh-keygen -t ed25519           # if not
```

**2. Add it to Hub** in **Settings › SSH keys**: paste the line that starts with `ssh-ed25519`. The other file, the one without `.pub`, never leaves your computer.

**3. Try it.** Hub answers with your name:

```sh
ssh -T git@hub.example.com
```

```text
Hub: Hi Ada! The key "laptop" works. There is no shell here, only Git: git clone git@hub.example.com:project/repository.git
```

**4. Clone.** The command is in the **Clone** dialog, under **SSH**.

```sh
git clone git@hub.example.com:acme-shop/shop-api.git
```

![The Clone dialog on SSH: add your key once, then copy the command](img/shots/clone-ssh-1080.webp)

The user name is always `git`: the key says who you are. If the server listens on another port the address has a longer form, `ssh://git@hub.example.com:2222/acme-shop/shop-api.git`, and the **Clone** button shows the right one.

The first time, SSH asks whether you trust the server and shows its fingerprint. **Settings › SSH keys** lists the right ones: say yes only to one of those.

Hub takes Ed25519, ECDSA and RSA keys of 2048 bits or more, and hardware keys (`ed25519-sk`, `ecdsa-sk`). A key belongs to one person.

No **SSH** in the Clone dialog? This Hub does not answer over SSH yet: whoever looks after the server turns it on with [`hub-admin ssh enable`](production.md#git-over-ssh).

### From HTTPS to SSH, and back

A copy you have already does not need to be cloned again:

```sh
git remote set-url origin git@hub.example.com:acme-shop/shop-api.git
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
| `The requested URL returned error: 403` | You are a reporter in this project, the token is *Read only*, or it is a deploy token: all three clone and fetch, and do not push |
| `this push was not taken, because it carries a secret` | A key or a password is in one of the commits: [what to do](security-scans.md#a-push-with-a-secret-is-refused) |
| `main is protected: …` | The branch has [rules](pull-requests.md#protected-branches): push to another one and open a pull request |
| `Permission denied (publickey)` | Hub does not know the key your computer offered. `ssh -v` shows which one it is, **Settings › SSH keys** the ones Hub knows |
| `Hub: There is no such repository, or … is not a member of its project` | The same as *not found*, over SSH. The name in it is the one the key belongs to: check that it is you |

## Under the hood

Over HTTPS, Hub answers three addresses per repository: `info/refs`, `git-upload-pack` for clones and fetches, and `git-receive-pack` for pushes. For each request it checks the token and the role, then runs `git http-backend` on the repository and streams the request in and the answer out, so a large clone or push does not pass through PHP's memory. Protocol version 2 and compressed requests go through as Git sends them.

Over SSH, the OpenSSH of the server does the encryption and the keys. It asks Hub who a key belongs to, and Hub lets that key run one thing: its own command, which reads what Git asked for, checks the role and starts `git upload-pack` or `git receive-pack`. There is no shell, no file copy and no tunnel behind it.

After a push, by either way, Hub records when it happened, starts the [pipelines](pipelines.md) and calls the [webhooks](webhooks.md). After the first push, it points the repository at a branch that exists.

## Large pushes

Over HTTPS a push travels through the web server and PHP, so their limits apply to it: [Production](production.md#the-web-server-nginx) lists the ones to raise. Over SSH there are none.

## Not yet

Git LFS is not supported.
