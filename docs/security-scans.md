# Security scans

Hub reads the code of your repositories and says what is wrong with it: a key somebody left in a file, a dependency with a known problem, a line that trusts what a request sends. There is nothing to turn on and nothing to add to a `.hub.yml`.

![The security page: open problems by severity, a key in the code, a vulnerable dependency, a query made with the text of a request](img/shots/findings-1080.webp)

It looks:

- **at a push, before it is accepted**, for [keys and passwords](#a-push-with-a-secret-is-refused);
- **after every push** to the default branch, at the whole code;
- **at every [pull request](pull-requests.md)**, for what it brings that the branch it goes into has not;
- **every night**, because the known problems of the dependencies change while your code does not.

**Security**, in the menu, has the open problems of all your projects. The tab with the same name, on the page of a repository, has the ones of its default branch, and **Look again**.

## What it finds

| Kind | What | Severity |
| --- | --- | --- |
| **Secrets** | Private keys, and the keys and tokens of AWS, GitHub, GitLab, Stripe, Slack, Discord, Google, OpenAI, Anthropic, SendGrid, Mailgun, Mailchimp, npm, PyPI, DigitalOcean, Shopify, Telegram, Azure and Hub. The `APP_KEY` of a Laravel application, and an `.env` with its passwords | Critical, the `.env` high |
| **Dependencies** | The versions in `composer.lock`, `package-lock.json`, `npm-shrinkwrap.json`, `yarn.lock` and `pnpm-lock.yaml` that have an advisory on Packagist or npm, or that Packagist removed as malware, with the version that fixes them. What only development uses is said to be so, and counts one step less | The one of the advisory |
| **Code** | In PHP, Blade and JavaScript: SQL, commands, file names and `unserialize` made with what a request sends, output that is not escaped, passwords hashed with `md5`, tokens made with `rand`, certificates that are not checked, CSRF protection turned off, `create($request->all())`, passwords written in the code, and the obfuscated code the [mirror](mirror.md#the-scan) looks for in packages | Medium to critical |

`vendor`, `node_modules`, built files and files over 1 MB are not read, and tests are read for secrets only. The rules look at one line at a time, and they are made to be right when they speak: a clean page means that nothing obvious is there, not that the code is safe. For a deeper look add [Checkpoint](https://checkpoint.web.ap.it/) or PHPStan to a [pipeline](pipelines.md#steps): what they say stands next to the lines of a pull request too.

## A push with a secret is refused

A key in the history stays there for whoever has a clone, also when the next commit takes it out. So Hub looks before it accepts:

```
remote: Hub: this push was not taken, because it carries a secret.
remote:
remote:   config/pay.php:3  A secret key of Stripe  sk_live_aZ••••••  in commit 5d3f3c5
remote:
 ! [remote rejected] main -> main (pre-receive hook declined)
```

What to do:

- **It is a real key.** Take it out of the commit that has it, not in a new one after it: `git commit --amend` for the last, `git rebase -i` for an older one. Put it in the `.env` of the server, or in the [secrets](pipelines.md#secrets) of the project. If it was already pushed somewhere else, make a new one.
- **It is not a key**, but an example or a test. Write `hub:ignore` in a comment on that line, and the scans leave it alone too.
- **It has to go in anyway.** Say so, and it is written in the [security log](security.md#the-security-log) with your name:

```sh
git push -o secrets=allow
```

The web editor asks the same question before it commits. Only what a push adds is read: a repository imported with an old key in it can be pushed to, and the key is on the Security page. Whoever manages the repository can turn the refusal off, at the bottom of its Security tab.

## What to do with a problem

**Fix it.** When the line or the version is gone from the default branch, the next scan closes it by itself.

A secret is different: taking it out of the files does not take it out of the history. It stays open, and says that it is only in the history, until somebody revokes the key where it was made and says so.

**Dismiss it**, if it is not a problem. Owners and maintainers can, with a reason (revoked, not a problem, a risk we take) and a note for whoever reads it later. It is written in the security log, it holds for the pull requests that have the same line, and it can be opened again.

A dismissed problem stays so when the line moves in its file. If the line changes, it is another problem.

## In a pull request

The box where a pull request is merged says what it brings, and in **Changes** each problem stands next to its line. What the target branch has already is not counted against it.

By itself this stops nothing. A [protected branch](pull-requests.md#protected-branches) can ask for more: with **A pull request brings no problem of security**, one that has something of high severity or worse is not merged until it is fixed or dismissed.

## Who is told

Owners and maintainers get an [email](notifications.md) when a push to the default branch opens a problem of high severity or worse, and when the night finds a new advisory. Everybody can turn it off for themselves, or for a project.

## What leaves the server

Your code never does. To know which versions have a problem, Hub asks Packagist and npm, with the names of the public packages in your lock files, and for npm their versions. Your private packages, the [reserved names](mirror.md#names) and whatever was installed from another registry are left out.

`HUB_SECURITY_ADVISORIES=false` in the `.env` turns this off, and with it the search for vulnerable dependencies.

## On the server

The scans are done by the worker, `hub-worker`. One of a repository with 11,000 files takes about five seconds. By hand:

```sh
php artisan hub:security-scan              # every repository
php artisan hub:security-scan shop/api     # one
```
