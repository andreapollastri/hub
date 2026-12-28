# A copy on GitHub

You work on Hub, and a repository of yours lives on GitHub too: an open-source project that people find there, a copy for a customer, a second place for the code. Hub keeps that copy up to date by itself. Every push, every merge and every commit from the web editor is there a few seconds later.

It goes one way, from Hub to GitHub. Owners and maintainers set it up under **Integrations › GitHub sync**, on the page of the repository.

## Setting it up

**1. Create the repository on GitHub**, empty: no README, no license, no `.gitignore`. Hub sends the whole history, and two histories that never met cannot be put together.

**2. Make a token for it.** On GitHub, **Settings › Developer settings › Fine-grained tokens › Generate new token**:

- **Repository access**: *Only select repositories*, and that one repository.
- **Permissions**: **Contents**, *Read and write*. If the repository has GitHub Actions in `.github/workflows`, **Workflows**, *Read and write*, too: GitHub refuses the files of that folder without it.
- **Expiration**: as long as you like. When it expires the copy stops, and Hub [writes to you](#when-it-stops).

**3. Give both to Hub**: the address, such as `https://github.com/acme/shop-api`, and the token. Hub tries them at once and says what is wrong, then sends every branch and every tag.

![GitHub sync on the page of a repository: the address, the branches that go there, and when the copy was last up to date](img/shots/github-sync-1080.webp)

> Whoever can open the repository on GitHub reads all of the code and all of its history, not only what is there today. If the repository there is public, look for what should not be in it first: the [security scan](security-scans.md) finds keys in the code of now, not in the commits of last year.

## What goes there

Every branch and every tag, unless you say otherwise:

- **Branches**: a list of names, such as `main, release/*`. Only those go. A branch that you take out of the list stays on GitHub as it is.
- **Tags**: with or without.

A branch deleted here is deleted there, and one whose history was rewritten here is rewritten there. The branches of Hub itself, `hub/…`, which [deployments](deployments.md) use, never go. Neither do pull requests, comments, pipelines, members and the rest of what Hub knows: this is a copy of the code.

The first branch Hub sends to an empty repository is the default one, and GitHub makes it its default too. If you change it here later, change it there as well: the token cannot do it.

## When somebody pushes on GitHub

It happens: a pull request merged with the button there, a typo fixed in the browser. Hub **never throws that work away**. The branch stays as they left it, the page says *Behind* and names the branch, and the other branches go on. You choose:

- **Bring it here**, with Git. Then the two agree again, and the copy goes on by itself:

  ```sh
  git remote add github https://github.com/acme/shop-api.git
  git fetch github
  git switch main
  git merge github/main
  git push origin main
  ```

- **Overwrite it**, with the button on the page: what is there becomes what is here. Hub does it only if the branch is still where the page showed it. If somebody pushed again in the meantime, it stops and shows you that.

A branch that exists only on GitHub is not touched at all. That makes contributions simple: people open pull requests on GitHub, you fetch the branch, push it here, and it goes through your [pull requests](pull-requests.md) and your pipelines like the others. When it is merged here, GitHub sees its commits arrive in the default branch and closes the pull request there as merged, unless they were squashed into one.

## When it stops

Under the address the page says how it is: *Up to date*, *Sending*, *Behind* when a branch cannot go, *No answer* when nothing can.

If GitHub does not answer, Hub tries again after ten minutes, then less and less often, every six hours at most. **Send now** tries at once. And every night Hub compares all the copies, so what slipped through is put right.

The owners and the maintainers of the project get an [email](notifications.md), *Copies on GitHub*, after three tries that failed, or as soon as a branch cannot go. One email, until it works again.

| What the page says | What to do |
| --- | --- |
| The token is not accepted | It expired, it was revoked, or it cannot write there. Make another one and **Save** |
| The other side refused a branch | A rule of GitHub protects it, such as *Require a pull request before merging*. Let the owner of the token bypass it, or take the branch out of the list |
| The other side refused a branch, and there are files in `.github/workflows` | The token needs **Workflows**, *Read and write* |
| The repository has another address now | It was renamed or moved there. Write the new address, with a token for it |

## Somewhere else than GitHub

Any Git server that speaks HTTPS and takes a token as the password works: GitLab, Codeberg, a Gitea of your own, another Hub. The token there must be able to push, and for branches rewritten here it must be able to force. Hub connects only to public addresses over HTTPS, as for [webhooks](webhooks.md#addresses-hub-does-not-call). For a server on your own network, `HUB_WEBHOOKS_ALLOW_PRIVATE=true` opens both.

## What Hub keeps

The token is stored encrypted, with the key of the application. It is never shown again, neither by a page nor by the API, and never written in a log. Hub sends it to the address it was given for and does not follow redirects. Changing the address asks for a token again, so nobody can send yours somewhere else.

**Remove** forgets the address and the token. The repository on GitHub stays, with what it has. So it does when the repository here is deleted. Who added, changed, overwrote and removed a copy is in the [security log](security.md#the-security-log).

From a script: [the API](api.md#a-copy-on-github).
