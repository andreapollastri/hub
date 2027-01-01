# Changelog

What changes in Hub, release by release. A version is a tag, `1.2.3`, and the file `VERSION` holds the same number. Servers on the stable channel [install it by themselves](docs/updates.md) the night after it is pushed.

The numbers follow [Semantic Versioning](https://semver.org/). The first one grows when an update asks something of you: a step by hand on the server, or a change in a `.hub.yml`, in a script that uses the API or in a `hub-admin` command. The second one grows with new features, the third one with fixes.

## 1.2.0 — 2027-01-01

Hub moves to Laravel 13 and runs on PHP 8.6, and so do your pipelines.

### To know before updating

- **Hub needs PHP 8.3 or newer.** The installer's servers have it already: Ubuntu 24.04 comes with 8.3 and 26.04 with 8.5. If you set Hub up yourself on PHP 8.2, whose security fixes ended on 31 December 2026, move PHP first.

### New

- **PHP 8.6 in the pipelines**: `php: 8.6` in a `.hub.yml`. A file that names no version stays on 8.4; `HUB_PIPELINES_DEFAULT_PHP` changes it. The list in `HUB_PIPELINES_PHP_VERSIONS`, if you set one, is yours: add 8.6 to it.

### Changed

- **Laravel 13**, with Guzzle 8. Hub itself runs on PHP 8.3 to 8.6.
- The image of the jobs takes `redis` and `pcov` from their own repositories: PHP 8.6 no longer has `pecl`.

### Security

- **`spomky-labs/cbor-php` 3.5.2**: it reads what a passkey sends at sign-in, and the version before had a known vulnerability (the advisory is public).

### Fixed

- Hub has the MIT license in its repository.

## 1.1.0 — 2026-12-29

From the push to production, with the people around it: pull requests, protected branches, scans of your own code, deployments, single sign-on, and an API for all of it.

### To know before updating

- **A push that carries a key or a password is refused**, in every repository. [How to let one through, and how to turn it off](docs/security-scans.md#a-push-with-a-secret-is-refused).
- **A `deploy:` section in a `.hub.yml`** goes on deploying nothing until an administrator adds its server. From then on it does, and its applications follow a branch of Hub, `hub/<environment>`, that nobody else writes to. Its values are checked now: a file with one that means nothing, such as `approval: maybe`, is refused until it is corrected.
- **Access tokens for *Git and API*** open the new parts of the everyday work, and nothing of what the pages ask the password for. That takes a new token, for *Everything*.
- **A new service**, `hub-worker`. The update installs it. Who looks after Hub by hand runs `php artisan hub:worker` as a service: [Production](docs/production.md#by-hand).

### People, projects and repositories

- **[People](docs/people.md)**, a page for administrators: everybody with the projects they reach, a table where roles are given and taken, invitations, who can come in. An account can be suspended, deleted with a successor for its projects, or helped back in with a link.
- **Members** on the page of a project: add, change a role, remove, leave. A project always keeps an owner.
- **[Renaming, moving and deleting](README.md#renaming-moving-deleting)** repositories and projects. Old addresses go on working for clones, links and the API.
- **Personal data**: a file with everything Hub knows about a person, and erasure from the security log.
- The pages of a project and of a repository have tabs.
- Fixed: a new access token, which is shown once, could stay above the edge of the screen on the page that made it. It comes into view, and so do a new deploy token and a link for somebody.

### Single sign-on

- **[Sign in with Checkin](docs/sso.md)**, Microsoft Entra ID, Google, Okta, Keycloak or any provider of OpenID Connect. Administrators add them under **Single sign-on**, or in `.env` with the `SSO_OIDC_…` variables of the other products. An account is found by its address once, an invitation opens the door, and a provider can make accounts and say who is an administrator.
- **Single sign-on only** leaves passwords and passkeys to the administrators.
- The pages that ask for the password again have the provider ask, for who came in that way.

### Pull requests and branches

- **[Pull requests](docs/pull-requests.md)**: two branches compared, coloured changes, comments that follow their line, reviews, and a merge that keeps every commit or makes one of them.
- **[Protected branches](docs/pull-requests.md#protected-branches)**: who pushes and who merges, how many approvals, a pipeline that has to pass, no force-push and no deletion. Git, the web editor and the pull requests keep to them.
- The **history** of a branch, and a page for each commit with what it changed.

### Security

- **[Security scans](docs/security-scans.md)** of your own code, with nothing to turn on: keys and passwords, dependencies with a known problem, risky lines of PHP, Blade and JavaScript. After every push to the default branch, every night, and on what a pull request brings.
- **A push that carries a key is refused.** `git push -o secrets=allow` lets one through, `hub:ignore` on a line says that it is not one, and the Security tab of a repository turns the refusal off.
- A protected branch can refuse pull requests that bring a problem of high severity or worse.
- What [Checkpoint](https://checkpoint.web.ap.it/) finds in a pipeline is on the page of the run and next to the lines.

### Notifications

- **[By email](docs/notifications.md)**: reviews asked for, answers in a pull request, pipelines that break or work again, a new role in a project. Everybody chooses which and from which projects, and one conversation is one email. It takes [a mailer](docs/production.md#mail).

### Pipelines

- **[By the clock](docs/pipelines.md#by-the-clock)**: `schedule: 0 3 * * *` in the `.hub.yml` of the default branch.
- **[Test results and remarks](docs/pipelines.md#test-results-and-remarks)** outside the log: the tests that failed with their line, and what PHPStan and Pint say, on the page of the run and next to the lines of a pull request.
- **[Artifacts](docs/pipelines.md#artifacts)**: files to download from a run, for as many days as the file says.
- **More runs at the same time**: `sudo hub-admin pipelines runs 3`.
- **Webhooks for pipelines, deployments and pull requests**, for the webhooks that ask for them. The ones there are keep hearing of pushes alone.
- The lines of a file have an address: `#L12` leads to one and marks it.
- Fixed: two processes writing to the database at the same moment could fail with "database is locked".

### Deployments

- **[Deployments](docs/deployments.md)** through [Cipi](https://cipi.sh/): the `deploy:` section of `.hub.yml`, which was only read until now, sends commits to its environments. A commit goes when its pipeline passed and the scan found nothing high or worse, waits for an approval where the environment asks, and is taken back if it does not answer afterwards.
- **Previews**: an application for each open pull request, removed when it closes.
- By hand: deploy a commit, roll back, pause an environment. What is live, since when and how many commits behind, for one repository and for all of them.
- The variables of an environment, with the secrets of the project, are written in its `.env`.
- **Cipi servers**, for administrators: their tokens, and the projects that may deploy there.

### A copy on GitHub

- **[GitHub sync](docs/github.md)**: a repository here, and its copy on GitHub or on another Git server, up to date a few seconds after every push. All the branches or some of them, with or without the tags.
- What somebody else pushes there is never overwritten by itself: the page and an email say which branch is behind, and a person decides.

### API

- **[Everything the interface does](docs/api.md)**: files and commits, pull requests from the proposal to the merge, protected branches, deployments, security problems, packages and their rules, members, secrets, notifications, and for administrators people, servers, updates and backups.
- **A new level for access tokens, *Everything***, for what the pages ask the password for: who gets in, what is deleted, the whole server.

### The server

- **A worker**, `hub-worker`, does what nobody should wait for: webhooks, mail, and what runs by the clock, such as the copies on GitHub.

### Packages

- **Pipelines need no token any more**: every run has [one of its own](docs/packages.md#in-a-pipeline), which Composer and npm find by themselves and which ends with the run.
- **Deploy tokens install packages**, so one key is enough for a server. The ones there are stay limited to the code.
- **Access tokens that open less**: for packages alone, for some names alone, for one project alone.
- **[Sharing](docs/packages.md#sharing-a-package)** a private package with another project.
- **[Versions that wait for their pipeline](docs/packages.md#versions-that-wait-for-their-pipeline)**, and npm packages that only pipelines publish.
- **A waiting time for each package.** A new release still waits three days, or what the rules say; on the page of a mirrored package an administrator can now give it its own number of days, or [no waiting at all](docs/mirror.md#a-package-that-waits-more-less-or-not-at-all). The rules list the packages that have one.
- **Direct packages.** The names on a new list in the rules [go around the mirror](docs/mirror.md#direct-packages): Composer and npm download them from the public registry, and nothing is changed in the projects. Reserved and blocked names never do.

### Docs

- [Updates](docs/updates.md), [Backups](docs/backups.md) and [Mirror and proxy](docs/mirror.md) have pages of their own, in the menu, instead of a section at the end of *Production* and *Packages*.
- New pages for people, pull requests, security scans, notifications, deployments and the copy on GitHub, and the [API](docs/api.md) with every request it answers.
- Every screenshot and every video with the screens of Hub is made again, with the new pages. The home page shows only what is built: the pictures of the design are gone from it.

## 1.0.0 — 2026-12-28

The first release: a private Git platform for PHP teams, on a server you own.

### Projects and code

- **Projects** with four roles: owner, maintainer, developer, reporter.
- **Repositories** created from the browser and kept as bare Git repositories on the server.
- **Git over HTTPS** with an access token, and **over SSH** with a key. A token has a level (read only, Git, Git and API) and an expiration, and is stored as a hash.
- **Code browser** with syntax highlighting and the last commit of every entry, any branch, tag or commit as a **ZIP**, and a **web editor** that commits to the current branch or to a new one.

### Pipelines

- **A `.hub.yml` in the repository**, and every push runs its stages: Composer, npm, tests, static analysis, a security scan. Each job runs in a fresh Docker container.
- **Secrets** for each project, encrypted and hidden in the logs.

### Packages

- **Private packages** for Composer and npm. A repository with a `composer.json` is a package and its tags are the versions; npm packages arrive with `npm publish`.
- **A mirror of Packagist and npm**, filled on demand. New releases wait, known advisories and malware are refused, and every archive is scanned before it is served.

### Integrations

- **Webhooks**, signed, in the format of GitHub, on every branch or tag that moves.
- **Deploy tokens**, which read one repository and nothing else.
- **An API**, under `/api/v1`, for projects, repositories, branches, commits, pipelines, webhooks and deploy tokens.
- **Cipi**: a server connected with a token [deploys on every push](docs/cipi.md).

### Security

- **Two-factor authentication** with recovery codes, **passkeys**, and the list of the browsers an account is signed in with. A Hub can ask everybody for a second factor.
- **A security log** of accounts, projects and code, for each person, each project and the server, with a retention period.

### The server

- **An installer** for Ubuntu 24.04 and 26.04 with nginx, PHP-FPM and the certificate, and `hub-admin` to look after it.
- **Updates** every night or on request, on the stable or the beta channel. The previous version and its database come back if the new one does not work.
- **Backups** every night on the server and, encrypted, to S3 and SFTP: one zip for each repository, and one with the projects, the people and the database. A repository comes back from the browser, a whole server with `hub-admin restore offsite`.

### If you already have a Hub

A server installed before this release takes one last update by hand, with `sudo hub-admin update`. After that it follows the releases, every night.
