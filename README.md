# Hub

A private, self-hosted Git platform for PHP teams. Today: projects with roles, repositories, Git over HTTPS and SSH, a code browser, a web editor, pipelines that run in Docker on your server, a private registry for Composer and npm that mirrors the public packages your projects depend on and scans them before it serves them, pull requests, releases to your [Cipi](https://cipi.sh) servers with approvals, health checks and previews, a copy of your repositories on GitHub, and an API for all of it.

Documentation: **[hub.web.ap.it](https://hub.web.ap.it/)**. It is built from this file and from `docs/*.md`: see [tools/docs-site](tools/docs-site/README.md).

## What you get

Hub is one Laravel application on a server you own. People sign in, group their repositories into projects, and work on them from Git or from the browser.

| Part | What it does | Read more |
| --- | --- | --- |
| **Projects** | A project keeps its repositories and its people together. Each member has one of four roles. | [Projects and roles](#projects-and-roles) |
| **Repositories** | Bare Git repositories stored on your server, created from the project page. | [Repositories](#repositories) |
| **Git over HTTPS and SSH** | Clone, fetch and push with an access token as the password, or with an SSH key. | [Clone and push](docs/git.md) |
| **Access tokens** | Personal tokens, shown once, stored as a hash, with a level and an optional expiration. | [Access tokens](#access-tokens) |
| **Code browser** | Branches, directories with the last commit of every entry, files with syntax highlighting. | [Code browser and ZIP downloads](#code-browser-and-zip-downloads) |
| **ZIP downloads** | Any branch, tag or commit as an archive. | [Code browser and ZIP downloads](#zip-downloads) |
| **Web editor** | Edit a text file in the browser and commit to the current branch or to a new one. | [Web editor](#web-editor) |
| **Pull requests** | Changes seen in colour, discussed line by line, reviewed and merged, with the state of the pipeline. | [Pull requests](docs/pull-requests.md) |
| **Notifications** | An email when somebody asks for a review, answers, or a pipeline breaks. Everybody chooses their own. | [Notifications](docs/notifications.md) |
| **Protected branches** | Who pushes to `main` and who merges into it, how many approvals, a pipeline that passed. Git itself refuses the rest. | [Protected branches](docs/pull-requests.md#protected-branches) |
| **Security scans** | Keys left in the code, dependencies with a known problem, risky lines: after every push, every night, and on what a pull request brings. A push with a key is refused. | [Security scans](docs/security-scans.md) |
| **Pipelines** | A `.hub.yml` in the repository, and every push runs its stages: Composer, npm, tests, static analysis, a security scan. Each job in a fresh Docker container. | [Pipelines](docs/pipelines.md) |
| **Secrets** | Values the pipelines of a project need, stored encrypted and never shown again. | [Secrets](docs/pipelines.md#secrets) |
| **People** | Invitations, a table of who reaches which project, and accounts that can be suspended, helped back in or deleted, for administrators. | [People](docs/people.md) |
| **Two-factor and passkeys** | A code after the password, or a fingerprint in place of both. A Hub can ask everybody for one. | [Security](docs/security.md#the-second-factor) |
| **Single sign-on** | People come in with the account they have on Checkin, Microsoft Entra ID, Google, Okta, Keycloak or any provider of OpenID Connect. | [Single sign-on](docs/sso.md) |
| **Security log** | Who signed in, pushed, cloned, made a token or changed a role, when and from where. | [Security](docs/security.md#the-security-log) |
| **Private packages** | A Composer repository and an npm registry on your server. A repository with a `composer.json` is a package, its tags the versions; npm packages are sent with `npm publish`. | [Packages](docs/packages.md) |
| **Mirror and proxy of the public registries** | Composer and npm ask Hub instead of Packagist and npm. A public package is copied to your server the first time a project asks for it. New releases wait three days, or as long as you decide for a package, known advisories and malware are refused, and every archive is scanned before it is served. A list names the packages that go direct. | [Mirror and proxy](docs/mirror.md) |
| **Webhooks** | Hub calls an address, signed, when a branch or a tag moves, a pipeline ends, a deployment or a pull request changes. The format is the one of GitHub. | [Webhooks and deploy tokens](docs/webhooks.md) |
| **Deploy tokens** | A key for a server: it reads one repository, and installs the packages the code needs. | [Webhooks and deploy tokens](docs/webhooks.md#deploy-tokens) |
| **A copy on GitHub** | Every push here is there a few seconds later, for the projects that live in both places. Work somebody else did there is never overwritten by itself. | [A copy on GitHub](docs/github.md) |
| **API** | What the browser does, for your scripts: code, pull requests, pipelines, deployments, packages, people and the server. | [API](docs/api.md) |
| **Backups** | Every night, encrypted, to S3 and SFTP: a zip for each repository, and one with the projects, the people and the database. A repository comes back from the browser, a whole server with one command. | [Backups](docs/backups.md) |
| **Updates** | Every night or when you ask, from the releases or from the main branch. The previous version comes back if the new one does not work. | [Updates](docs/updates.md) |
| **Deployments** | A commit goes to its environment when the pipeline and the scan are good. Production can wait for a yes, a release that does not answer is taken back, a pull request gets a preview. | [Deployments](docs/deployments.md) |
| **Cipi** | The servers that run the code. Without environments, a push deploys. | [Deploying with Cipi](docs/cipi.md) |

![The code browser of Hub: the shop-api repository on its main branch, with the last commit of every file and folder](docs/img/shots/code-1080.webp)

### What Hub does not do

There are no issues, no wiki and no forks. The [roadmap](docs/roadmap.md) has the whole list, and [Security](docs/security.md#known-gaps) has the gaps to know about before you rely on it.

## How it works

Hub has two doors onto the same repositories: the browser, and Git itself.

### The browser

The interface is a Laravel application with Inertia and React, built from shadcn/ui components. Every page that shows code asks the `git` command line for it: `ls-tree` for a directory, `cat-file` for a file, `log` for the last commit, `archive` for a ZIP. No command goes through a shell: each one is a list of arguments, and every branch name and path that arrives in an address is checked before it reaches Git.

### Git over HTTPS

`git clone`, `fetch` and `push` talk to `/git/<project>/<repository>.git`. Hub checks the access token and the role of its owner, then hands the request to `git http-backend`, the HTTP server that ships with Git, and streams the answer back. Hub adds who you are and what you may do; the protocol is Git's own. [Clone and push](docs/git.md) has the details.

### Git over SSH

`git clone git@hub.example.com:<project>/<repository>.git` goes through the OpenSSH of the server. It asks Hub whose key it is, and that key can start one thing only: the command of Hub that checks the role and runs `git upload-pack` or `git receive-pack`. There is no shell behind it.

### Where repositories live

Each repository is a bare Git repository under `storage/app/repositories`, or under the directory named in `HUB_REPOSITORIES_PATH`. Its folder is named after a random key, not after the project, so nothing on disk depends on a name. The database holds the rest: people, projects, members and their roles, the list of repositories, the hashes of the access tokens, the SSH keys and the security log.

### Pipelines

A push that brings a `.hub.yml` puts a run in a queue. A runner, a process of its own beside the web application, takes the runs one at a time: for each job it starts a Docker container, copies the files of the commit into it, and runs the steps of the file one after the other, saving what they print as they go. The page of the run asks for the news every two seconds. [Pipelines](docs/pipelines.md) has the format of the file and everything else.

### Packages

Composer and npm reach Hub like Git does: over HTTPS, with an access token, without a session. A name is first looked up among the private packages. If it is not one, and it is not a name you reserved, Hub asks the public registry, keeps its answer, and from then on is the mirror of that package: it answers with the versions the rules allow, and fetches, scans and stores an archive the first time somebody installs it. [Packages](docs/packages.md) has the rules and the scan.

### Commits from the browser

The web editor makes a commit without a working copy. It stores the new file as a Git object, builds the tree and the commit, and moves the branch only if the branch still points at the commit the editor was opened on. If somebody pushed in the meantime, the branch is left alone and the editor says so.

## Requirements

- A server running Ubuntu 24.04 or 26.04, amd64 or arm64, with 1 GB of memory or more (a small server gets a swap file for the build), and a domain with an A record that points to it. The installer does the rest.
- Or, to set it up yourself: PHP 8.3 or newer, 8.6 included, with the extensions Laravel asks for, Git 2.28 or newer with `git http-backend` (on Debian and Ubuntu it is part of the `git` package), Composer, and Node 20 or newer to build the interface
- A database. SQLite is the default and needs no setup. The migrations use nothing specific to SQLite, but the other databases Laravel supports have not been tested yet.
- HTTPS in production: an access token travels with every Git request
- For [pipelines](docs/pipelines.md), which are optional: Docker, and room for it. Count 2 GB of memory and 2 processors for the job that is running, on top of what Hub itself uses.

## Installation

### On a server

```sh
wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/main/installer/install.sh | sudo bash
```

On a fresh Ubuntu server, as root. It asks four things and shows them back before it changes anything:

1. **The domain**, for example `hub.example.com`. Hub answers on one address: the web page and the address Git clones from.
2. **The DNS**: it shows the one `A` record to create and checks that it points to the server.
3. **The first account**: a name and an e-mail. The password is generated and shown to you before the installation starts and again at the end; type your own if you prefer.
4. **Who can register**: closed unless you say yes. Closed, you make the accounts with `hub-admin user`.

Then it installs nginx, a Let's Encrypt certificate, PHP, Git, Composer and Node, builds Hub, creates the first account and starts it. It takes a few minutes. The application is in `/opt/hub`, the database and the repositories are in `/var/lib/hub`, and a backup of both is made every night in `/var/backups/hub`. Add a bucket or an SFTP server under **Backups** and an [encrypted copy](docs/backups.md#to-s3-or-sftp) leaves the server too.

If Let's Encrypt gives no certificate, because the domain does not point to the server yet, the installation still completes, but Hub answers nobody: a password or a token must not travel over plain HTTP. Fix the DNS and run `sudo hub-admin certificate`.

Hub then [updates itself every night](docs/updates.md). Run the same command again later and it updates Hub at once. Every question can be answered beforehand, for a server nobody sits at:

```sh
wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/main/installer/install.sh \
  | sudo HUB_DOMAIN=hub.example.com HUB_ADMIN_NAME="Ada Lovelace" HUB_ADMIN_EMAIL=ada@example.com \
         HUB_REGISTRATION=no HUB_ASSUME_YES=1 bash
```

The installer leaves a command to look after Hub, `hub-admin`:

| Command | What it does |
| --- | --- |
| `sudo hub-admin update` | Installs the newest Hub now, or puts the previous one back if it does not work |
| `sudo hub-admin update channel beta` | Follows the main branch instead of the releases (`stable`) |
| `sudo hub-admin update auto off` | No update by itself every night (`on`) |
| `sudo hub-admin backup` | The database and the repositories, in one archive in `/var/backups/hub` |
| `sudo hub-admin backup offsite` | The same, encrypted, to the S3 and SFTP destinations of the Backups page |
| `sudo hub-admin restore FILE` | Puts back the database and the repositories of a backup |
| `sudo hub-admin restore offsite` | Puts back everything from S3 or SFTP, on a new server too |
| `sudo hub-admin user` | Creates an account |
| `sudo hub-admin password EMAIL` | Sets a new password and signs the account out everywhere |
| `sudo hub-admin reset-two-factor EMAIL` | Lets in somebody who lost their phone and their recovery codes |
| `sudo hub-admin audit` | The security log: who signed in, pushed, made a token |
| `sudo hub-admin ssh enable` | Turns Git over SSH on, on a server that had Hub before it could do it |
| `sudo hub-admin certificate` | Asks Let's Encrypt for the certificate, once the DNS is right |
| `sudo hub-admin status` | What is installed and whether it answers |
| `sudo hub-admin uninstall` | Removes Hub from the server, after a last backup |

### Removing it

```sh
sudo hub-admin uninstall
```

It lists what it is about to remove and asks you to type the domain. Then it makes a last backup and removes the application, its nginx site and PHP-FPM pool, the nightly backup, the certificate, `hub-admin`, the database and the repositories. The backups in `/var/backups/hub` stay, the last one included, so `sudo hub-admin restore FILE` on a new installation brings everything back.

| Option | What changes |
| --- | --- |
| `--keep-data` | The database and the repositories stay in `/var/lib/hub`. A new installation on the same server finds them: the accounts, the projects, the repositories and the tokens are the same |
| `--purge` | The backups are deleted too, and no last one is made: nothing of Hub is left |
| `--yes` | It does not ask |

The packages the installer added (nginx, PHP, Git, Node, certbot) are left in place, because other things on the server may use them.

[Production](docs/production.md) has the details, and what to do if you would rather set it up by hand.

### On your computer

```sh
git clone https://github.com/andreapollastri/hub.git
cd hub
composer run setup
```

`composer run setup` installs the PHP and Node dependencies, creates `.env` with its application key, creates the SQLite database, runs the migrations and builds the interface. Running it again is safe: it keeps the `.env` and the key it finds.

```sh
php artisan serve
```

Open the address it prints and register. On your own computer registration is open; the installer closes it on a server. The first account is an [administrator](docs/people.md#administrators).

For development, `composer run dev` starts the PHP server, the queue worker, the log viewer and Vite together.

### First project, first push

1. **New project**: a name, a description and the stack (Laravel, Symfony, WordPress, Composer package, other PHP). You become its owner.
2. **New repository** on the project page. Leave *Start with a README* ticked, so it can be cloned right away.
3. **Clone** on the page of the repository. The dialog has everything in order: *Create a token for this computer*, the command to copy, and what to answer when Git asks.
4. Git asks for a user name and a password. The user name is your e-mail address, the password is **the token**, not the password of your account.

```sh
git clone https://hub.example.com/git/acme-shop/shop-api.git
```

![The Clone dialog of a repository: HTTPS or SSH, and the steps of each in order](docs/img/shots/clone-1080.webp)

Prefer SSH? Add your public key in **Settings › SSH keys** and choose **SSH** in the same dialog: [Clone and push](docs/git.md#over-ssh).

Read [Production](docs/production.md) before real code goes on it.

## Projects and roles

A project keeps repositories and people together: one project per product, client or team. Whoever creates a project becomes its owner. Every repository of a project is open to every member of it, according to their role.

![A project: its repositories with their default branch and last push, and its members with their roles](docs/img/shots/project-1080.webp)

### Roles

| Role | Browse, clone, download | Push and edit in the browser | Create repositories |
| --- | --- | --- | --- |
| Reporter | Yes | No | No |
| Developer | Yes | Yes | No |
| Maintainer | Yes | Yes | Yes |
| Owner | Yes | Yes | Yes |

A role means the same thing everywhere: the browser, Git over HTTPS and SSH, the API and the web editor ask the same question. Someone who is not a member of a project cannot tell that it exists: its pages and its repositories answer *not found*, never *forbidden*.

What belongs to the project itself is for its **owners**: the members, the [security log](docs/security.md#the-security-log), the name, the end. An [administrator of the server](docs/people.md#administrators) looks after all of that too, without being a member and without reading the code.

### Adding people

**Members**, on the page of the project. Write an email address and choose a role:

- whoever has an account on this Hub is in at once;
- for anybody else Hub makes an [invitation](docs/people.md#invitations): a link to choose a password, which opens the project as soon as the account exists.

A role changes from the same page and counts from the next request. **Remove** takes somebody out, and with **Leave** a person goes away by themselves. A project always keeps an owner: the last one can neither leave nor become something else until there is another.

To see and change every person and every project in one table, administrators have [People](docs/people.md).

### Renaming and deleting

**Settings**, on the page of the project, changes its name, its description, its stack and its address, the first part of the address of every repository in it. The old address goes on working for clones, links and webhooks, until another project takes the name.

Deleting a project takes everything in it from the server: repositories, pipelines, secrets, webhooks, private packages. Hub asks for the name in writing. What the [backups](docs/backups.md) hold stays there, and a repository can come back from them.

### Stacks

The stack of a project (Laravel, Symfony, WordPress, Composer package, other PHP) is a label today. Pipelines and deployments will read it to choose their defaults.

## Repositories

### Creating one

**New repository** on the project page, for owners and maintainers. The name is also the address: lowercase letters, digits, dots, dashes and underscores, starting with a letter or a digit, not ending in `.git`, unique in its project. `repositories`, `members`, `settings` and `new` are reserved.

![The form of a new repository: its name, a description, and a first README](docs/img/shots/new-repository-1080.webp)

With *Start with a README* ticked, Hub makes the first commit in your name, and the repository can be cloned at once. Without it the repository is empty, and its page shows the commands for the first push.

![An empty repository: the commands to start a new one or to push an existing one](docs/img/shots/empty-1080.webp)

### The default branch

New repositories start on `main`. If the first push brings other branches instead, Hub points the repository at one that exists: `main`, else `master`, else the first one.

### What a repository can do

| It | How |
| --- | --- |
| Is backed up every night | On this server and, encrypted, on S3 and SFTP. It comes back [from the browser](docs/backups.md#bringing-back-a-repository), as it was on the day you choose |
| Runs a pipeline on every push | With a `.hub.yml` in it: [Pipelines](docs/pipelines.md) |
| Is a Composer package | With a `composer.json` that has a name: [Private Composer packages](docs/packages.md#private-composer-packages) |
| Gets its dependencies through Hub | From the [mirror](docs/mirror.md) of Packagist and npm, which checks them first |
| Tells other servers that it changed, and lets them read it | [Webhooks and deploy tokens](docs/webhooks.md), under **Integrations** |

### Renaming, moving, deleting

**Settings**, on the page of the repository:

| What | Who | What happens |
| --- | --- | --- |
| Description, default branch | Owners and maintainers | The default branch is what a clone checks out |
| Name | Owners | The address changes with it. The old one goes on working for clones, links, webhooks and the API, until another repository takes the name |
| Project | Owners, towards a project where they are owner or maintainer | The people and the secrets of the new project count from then on. Webhooks, deploy tokens, pipelines and packages go with it, and the old address goes on working for whoever is in the new project |
| Delete | Owners | Branches, tags and history leave the server, with the pipelines, the webhooks and the deploy tokens |

The name of a deleted private package stays reserved in the [rules of the registry](docs/mirror.md#the-rules), so nobody can publish one with that name on Packagist or npm and have it installed in your projects.

## Access tokens

An access token is a password for a program: Git on your laptop, a deploy script, another application. Git over HTTPS signs in with one, and **never with the password of your account**. If you use Git over SSH only, you do not need any.

![A new access token, shown once, above the form and the list of the tokens that exist](docs/img/shots/token-new-1080.webp)

### What a token opens

You choose one of five levels when you create it. Each one includes the one before:

| Level | What it is for | What it does |
| --- | --- | --- |
| **Packages only** | A machine that installs packages and never sees the code | Installs [packages](docs/packages.md): all the ones you can, or the names you write |
| **Read only** | A script or a server that only reads | Clones, fetches, installs [packages](docs/packages.md) |
| **Git** | Your computer | Clones, fetches and pushes, installs and publishes packages |
| **Git and API** | Another application, such as [Studio](https://studio.web.ap.it/) | All of that, and the [API](docs/api.md) for the everyday work |
| **Everything** | A script of yours that manages projects, people or the server | All of that, and [what the pages ask your password for](docs/api.md#two-kinds-of-token). For an administrator, the whole server |

Within its level a token does what you can do in your projects: it reads where you are a member and pushes where you are a developer or more. A token can also be for **one project**: the others do not exist for it. An administrator is one only with a token for *Everything* that is not limited to a project. No token signs in to the web interface. The tokens made before there were levels are *Git*.

### Creating a token

For your computer, the quickest way is **Clone** on the page of a repository: it makes one on the spot. For everything else, **Settings › Access tokens**: a name that says where the token will live (a laptop, a server, a script), a level, and an expiration of 7, 30, 90 or 365 days, or none. The token starts with `hub_pat_` and is shown once. Hub stores only its SHA-256 hash, so nobody can read a token back, not even from the database.

For a server that deploys one repository, a [deploy token](docs/webhooks.md#deploy-tokens) is a better fit: it reads that repository, installs the packages it needs, and belongs to no person. A pipeline needs neither: every run has [a token of its own](docs/packages.md#in-a-pipeline).

### Revoking

**Revoke** deletes a token at once, and the next Git request that carries it is refused. The list says when each token was last used, so the ones nobody uses are easy to find. An expired token stops working by itself. Changing the password of your account does not revoke its tokens.

## Code browser and ZIP downloads

### Directories

The page of a repository lists a directory at a branch: folders first, and next to every entry the last commit that touched it. The bar above the list is the last commit of the directory itself. In a directory with more than 100 entries only the first 100 get their last commit, so the page stays fast.

![A directory of the shop-api repository, with the last commit of each file](docs/img/shots/tree-1080.webp)

The branch selector lists every branch, names with slashes included (`feature/partial-refunds`). In the address of a page, a tag or a commit id works in place of the branch.

### Files

Text files are shown with line numbers and syntax highlighting: PHP, Twig, JavaScript and TypeScript, JSON, YAML and NEON, Markdown, shell scripts, CSS and SCSS, HTML and XML, SQL, INI and `.env` files, diffs and Dockerfiles. Binary files and files larger than 1 MB are not shown; `HUB_MAX_BLOB_BYTES` moves the limit.

![A PHP file in the code browser, with line numbers and syntax highlighting](docs/img/shots/file-1080.webp)

### ZIP downloads

**Download ZIP** sends the branch on screen as `<repository>-<branch>.zip`, with everything inside one folder of the same name. The address takes a tag or a commit id too:

```text
/projects/<project>/<repository>/archive/<branch, tag or commit>.zip
```

Every member can download, reporters included.

## Web editor

**Edit** on a text file opens it in the browser, with the same highlighting as the code browser. It is for developers, maintainers and owners; only files on a branch can be edited, and binary files or files over 1 MB cannot.

![The web editor on a PHP file, with unsaved changes](docs/img/shots/editor-1080.webp)

### Committing

Write a commit message, then choose where the commit goes:

- **Commit directly to the branch** you are on.
- **Create a new branch for this commit**. Hub suggests a name; the branch starts from the commit the editor was opened on. From there it can go on to a [pull request](docs/pull-requests.md). On a [protected branch](docs/pull-requests.md#protected-branches) that does not take your commits, this is the only choice.

The commit is made in your name, with the name and the email of your account. If it carries a key or a password, Hub [asks first](docs/security-scans.md#a-push-with-a-secret-is-refused).

![The commit form of the web editor: a message, and a new branch for the commit](docs/img/shots/commit-1080.webp)

### When somebody pushed in the meantime

A commit to the current branch goes through only if the branch still points where it did when you opened the editor. If it moved, Hub changes nothing and tells you: open the file again, or commit to a new branch instead. A push is never overwritten.

### What it does not do yet

One file per commit. Files are not created, renamed or deleted from the browser.

## Configuration

Everything is in `.env`. Besides the settings of every Laravel application (`APP_URL`, the database, the mailer for password resets), Hub reads:

| Setting | Default | What it is |
| --- | --- | --- |
| `HUB_REPOSITORIES_PATH` | `storage/app/repositories` | Where the bare repositories live. The user that runs PHP must own it. Back it up with the database. |
| `HUB_REGISTRATION` | `true` | Whether whoever reaches the sign-in page can create an account. The installer sets it to `false` unless you ask for it; accounts are then made with `hub-admin user`, or `php artisan hub:make-user`. |
| `HUB_GIT_BINARY` | `git` | The Git to run, when the one on the `PATH` is not the one you want |
| `HUB_MAX_BLOB_BYTES` | `1048576` | The largest file shown or edited in the browser, in bytes |
| `HUB_REQUIRE_TWO_FACTOR` | `false` | Whether every account needs a second factor or a passkey: [Security](docs/security.md#for-everybody) |
| `SSO_OIDC_…` | | A provider of [single sign-on](docs/sso.md#from-the-file-env), for who does not add it in the browser |
| `HUB_SECURITY_ADVISORIES` | `true` | Whether the [security scans](docs/security-scans.md#what-leaves-the-server) ask Packagist and npm which versions have a known problem |
| `HUB_BACKUPS_PATH` | `storage/app/backups` | Where the zips of the [backups](docs/backups.md#to-s3-or-sftp) are made and opened, one at a time. It needs room for twice the largest repository. |
| `HUB_AUDIT_DAYS` | `365` | How many days the lines of the [security log](docs/security.md#the-security-log) are kept. `0` keeps them forever |
| `HUB_SSH` | `false` | Whether Hub answers [over SSH](docs/git.md#over-ssh). `hub-admin ssh enable` sets it, with what the server needs |
| `HUB_SSH_HOST`, `HUB_SSH_PORT`, `HUB_SSH_USER` | the host of `APP_URL`, `22`, `git` | What the SSH addresses are made of |
| `HUB_API_PER_MINUTE` | `300` | How many requests a minute a person can make to the [API](docs/api.md) |
| `HUB_WEBHOOKS_ALLOW_PRIVATE` | `false` | Whether [webhooks](docs/webhooks.md#addresses-hub-does-not-call) may call private addresses, and a [copy](docs/github.md#somewhere-else-than-github) go to one |
| `HUB_WEBHOOKS_TIMEOUT` | `10` | Seconds the call of a webhook may take |
| `HUB_PIPELINES` | `false` | Whether pipelines run. `hub-admin pipelines enable` sets it, with Docker and the runner. The [other settings of pipelines](docs/pipelines.md#settings) are with them. |
| `HUB_PACKAGES` | `true` | Whether the package registry answers. The [other settings of packages](docs/packages.md#settings) are with them. |
| `HUB_PACKAGES_PATH` | `storage/app/packages` | Where the mirrored documents and archives, and the private npm packages, live. Back it up with the database. |

Set `APP_URL` to the public HTTPS address of the installation, and `APP_ENV=production` with `APP_DEBUG=false` on a server.

## Testing

```sh
php artisan test        # feature tests, the Git layer against real repositories included
vendor/bin/pint --test  # PHP code style
npx tsc --noEmit        # TypeScript
npx eslint resources/js
```

The tests create their repositories in a temporary directory and never touch `storage/app/repositories`. The Git transport is tested through `git http-backend` itself, so the server that runs them needs Git.

Pipelines are tested by running them: small `.hub.yml` files, with their steps as real commands in a temporary directory. The tests of the Docker executor need Docker and pull two small images, so they run only when asked:

```sh
HUB_TEST_DOCKER=1 php artisan test --group=docker
```

The command that looks after a server is tested by `tests/installer/hub-admin.test.sh`, which `php artisan test` runs too: `hub-admin` itself, in a directory that stands in for the server, against a repository with real releases, with updates that break at every step, backups and restores.

The package registry is tested against a public registry that exists only in the tests: every request Hub would send to Packagist, GitHub or npm is answered by the test, with real zip and tar archives made on the spot, and the test fails if Hub asks for anything else. The scanner is tested with archives that hold what it must find, and what it must not mistake for it.

To try pipelines on your computer without Docker, set `HUB_PIPELINES=true` and `HUB_PIPELINES_EXECUTOR=local` in `.env` and start `php artisan hub:runner`. The steps then run on your machine, as you: use it on repositories you trust.

## Where things live

| Path | Contents |
| --- | --- |
| `app/Services/Git/GitRepository.php` | Everything that talks to the `git` command line |
| `app/Http/Controllers/GitHttpController.php` | Git over HTTPS: the token, the role, the hand-off to `git http-backend` |
| `app/Services/Ssh/`, `app/Console/Commands/SshServe.php`, `installer/ssh/` | Git over SSH: the keys, what a key may ask for, and what sshd runs |
| `app/Services/Git/PushRecorder.php` | What happens after a push, whichever way it came |
| `app/Http/Controllers/Api/`, `app/Http/Resources/`, `routes/api.php` | The API |
| `app/Services/Mirrors/`, `app/Jobs/SyncMirror.php` | The copy on GitHub: what is sent, and what is left alone |
| `app/Services/Webhooks/`, `app/Jobs/CallWebhooks.php` | What Hub sends when a branch moves, the addresses it does not call, and the calls after a push over SSH |
| `app/Services/Git/BranchRules.php`, `resources/git-hooks/update` | Protected branches: the rules, and the hook with which Git refuses a push |
| `app/Services/PullRequests/`, `app/Services/Git/Diff.php` | Pull requests: what happens to them, what a merge waits for, and how the changes are read |
| `app/Services/People/` | Members, invitations and accounts |
| `app/Services/Sso/`, `app/Http/Controllers/Auth/SsoController.php` | Single sign-on: the client of OpenID Connect, whose account a sign-in opens, and the providers |
| `app/Services/Security/` | The second factor and the sessions, and in `SecurityScans.php` and `Scan/` the scans of the code: what is looked for, and what happens to what is found |
| `app/Services/Git/PushedSecrets.php`, `resources/git-hooks/pre-receive` | How a push that carries a key is refused |
| `app/Services/Audit/AuditLog.php`, `app/Enums/AuditAction.php` | The security log, and everything it can record |
| `app/Http/Controllers/Repository*.php` | The code browser, ZIP downloads and the web editor |
| `app/Services/Packages/Client.php` | Who asks the registry: a person, a server, a pipeline, and what each one gets |
| `app/Models`, `app/Enums` | Projects, repositories, the roles of members, access tokens, deploy tokens, webhooks |
| `routes/web.php`, `routes/git.php`, `routes/api.php` | The routes of the browser, of Git and of the API |
| `resources/js/pages` | The Inertia pages (React, shadcn/ui components) |
| `config/hub.php` | The storage path, the Git binary, the size limits, and the settings of pipelines |
| `app/Services/Pipelines/PipelineConfig.php` | The `.hub.yml` format: every key, every step and the command it becomes |
| `app/Services/Pipelines/PipelineRunner.php`, `PipelineTrigger.php`, `Schedules.php` | What runs a pipeline, and what starts one: a push, a person, the clock |
| `app/Services/Pipelines/Reports.php` | Test results and remarks of the checks, read from what a step leaves |
| `app/Console/Commands/Worker.php`, `Runner.php`, `routes/console.php` | The two services of a server, and what runs by the clock |
| `app/Events`, `app/Listeners` | What happens to pipelines and pull requests, and who hears of it |
| `app/Services/Pipelines/Executors/` | Where the commands run: Docker containers, or the machine itself for development |
| `runner/Dockerfile` | The image a pipeline job runs in |
| `routes/registry.php`, `app/Http/Controllers/Registry/` | The Composer repository under `/composer` and the npm registry under `/npm` |
| `app/Services/Packages/Registry.php` | What a name means when a client asks for it: a private package, a mirror, or nothing |
| `app/Services/Packages/Mirrors/` | The mirrors of Packagist and npm: what is asked upstream, what is stored, what is served |
| `app/Services/Packages/Policy.php`, `PolicyEngine.php` | The rules of the registry, and how they decide about a version |
| `app/Services/Packages/Scan/` | The scanner: how an archive is read, and `Rules.php` with everything it looks for |
| `app/Services/Packages/Composer/`, `Npm/` | Private packages: from a repository for Composer, from `npm publish` for npm |
| `app/Services/Backups/` | The backups to S3 and SFTP: what goes in a zip, what is kept, and how it comes back |
| `installer/hub-admin`, `app/Services/Server/` | What looks after a server: updates, backups, certificate; and how the web pages ask for them |
| `VERSION`, `CHANGELOG.md`, `tools/release-notes.sh` | The version of Hub, what each release brought, and the check that they agree |
| `prototype/` | The design preview: a navigable, single-file mock with sample data, from before Hub was built |
| `tools/docs-site/`, `docs/` | The documentation site: its sources, and what Netlify publishes |

To change the design preview, edit the parts in `prototype/src/` and run `sh prototype/build.sh`.

### Releasing a version

A version is a tag of the form `1.2.3`, and servers on the stable channel install the newest one the night after it is pushed. Two files say what it is: `VERSION` holds the number, which Hub shows under its name, and [CHANGELOG.md](CHANGELOG.md) what it brings.

The numbers follow [Semantic Versioning](https://semver.org/): the first one grows when an update asks something of whoever runs a Hub, the second one with new features, the third one with fixes.

Between two releases, write what changes on `main` in an entry called `## Unreleased`, on top of the changelog. To release, give that entry its number and its date, `## 1.2.3 — 2027-01-31`, and then:

```sh
echo 1.2.3 > VERSION
sh tools/release-notes.sh
php tools/docs-site/build.php
git commit -am "Release 1.2.3"
git tag 1.2.3
git push origin main 1.2.3
```

`tools/release-notes.sh` prints the entry, or says what does not agree between the changelog, `VERSION` and the tag. The [release workflow](.github/workflows/release.yml) runs it again on the tag and publishes the entry as a release on GitHub. A server checks for itself too: it refuses a tag that disagrees with `VERSION`.
