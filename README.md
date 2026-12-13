# Hub

A private, self-hosted Git platform for PHP teams: projects, code review, pipelines, a Composer registry and zero-downtime deployments to [Cipi](https://cipi.sh) servers.

> **About this branch.** `platform` has no shared history with `main`. `main` holds the hub.ap.it website and is deployed from there. Never merge one into the other.

## What works today

- **Sign-in and accounts**: registration, login, password reset, profile and appearance settings.
- **Projects**: a project groups repositories and people. Members have a role: owner, maintainer, developer or reporter.
- **Repositories**: bare Git repositories stored on the server, created from the project page, optionally with a first README commit.
- **Git over HTTPS**: clone, fetch and push with an access token. Reporters can read, developers and above can push.
- **Access tokens**: created under Settings, shown once, stored as a hash, with an optional expiry.
- **Code browser**: branches (including names with slashes), directories with the last commit per entry, files with syntax highlighting.
- **ZIP download** of any branch, tag or commit.
- **Web editor**: edit a text file in the browser and commit to the current branch or to a new one. A commit never overwrites a push that happened in the meantime.

Not built yet: Git over SSH, pull requests, pipelines, deployments, packages, security scans, webhooks, the public API, audit log, backups and notifications. The [prototype](#prototype) shows how they are meant to look.

## Requirements

- PHP 8.2 or newer with the usual Laravel extensions
- Git 2.28 or newer on the server
- Composer, and Node with npm to build the front end
- A database. SQLite is the default and needs no setup.

## Getting started

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
npm run build
php artisan serve
```

Open the address `php artisan serve` prints, register, create a project and a repository.

For development, `composer run dev` starts the PHP server, the queue worker, the log viewer and Vite together.

## Using Git

1. Create a token under **Settings › Access tokens** and copy it.
2. Clone with the address shown in the repository's **Clone** dialog:

   ```sh
   git clone https://hub.example.com/git/<project>/<repository>.git
   ```

3. When Git asks for credentials, enter any user name and the token as the password.

## Where things live

| Path | Contents |
| --- | --- |
| `app/Services/Git/GitRepository.php` | Everything that talks to the `git` command line |
| `app/Http/Controllers/GitHttpController.php` | Git over HTTPS: authentication, permissions, hand-off to `git http-backend` |
| `app/Http/Controllers/Repository*.php` | Code browser, ZIP download and web editor |
| `app/Models`, `app/Enums` | Projects, repositories, members' roles, access tokens |
| `routes/web.php`, `routes/git.php` | Browser routes and Git routes |
| `resources/js/pages` | Inertia pages (React, shadcn/ui components) |
| `config/hub.php` | Storage path, Git binary and size limits |

Repositories are stored under `storage/app/repositories` unless `HUB_REPOSITORIES_PATH` points elsewhere. Include that directory in your backups together with the database.

## Running in production

- Serve the app with a web server and PHP-FPM as usual for Laravel.
- Pushes can be large. Raise the request body limit of the web server (for nginx, `client_max_body_size`) and of PHP (`post_max_size`), and give Git requests a long timeout.
- The user that runs PHP must own the repository directory.

## Tests and checks

```sh
php artisan test        # feature tests, including the Git layer against real repositories
vendor/bin/pint --test  # PHP code style
npx tsc --noEmit        # TypeScript
npx eslint resources/js
```

## Prototype

`prototype/index.html` is a navigable, single-file mock of the whole platform with sample data. Open it in a browser. It is the reference for screens that are not built yet.

To change it, edit the parts in `prototype/src/` and run `sh prototype/build.sh`.

## Roadmap

1. Core: sign-in, projects, repositories over HTTPS, code browser, ZIP download, web editor (done), repositories over SSH (next).
2. Pull requests with coloured diffs, pipelines and runners, secrets.
3. Deployments through the Cipi API with gates, approvals and rollback.
4. Private Composer registry and Packagist mirror.
5. GitHub sync, webhooks, fine-grained tokens, public API.
6. Audit log, backups, notifications.
