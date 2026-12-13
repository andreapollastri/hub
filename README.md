# Hub

A private, self-hosted Git platform for PHP teams: projects, code review, pipelines, a Composer registry and zero-downtime deployments to [Cipi](https://cipi.sh) servers.

> **About this branch.** `platform` has no shared history with `main`. `main` holds the hub.ap.it website and is deployed from there. Never merge one into the other.

## Status

Only the navigable UI prototype exists. There is no backend yet: every name, number and ID in the prototype is sample data, and actions such as deploys, downloads and test connections are simulated in the browser.

## Prototype

Open `prototype/index.html` in a browser. It is one self-contained file.

- Syntax highlighting uses highlight.js, loaded from cdnjs. Offline, code is shown as plain text and everything else still works.
- Fonts (Geist, Geist Mono) come from Google Fonts, with system fonts as fallback.

To change it, edit the parts in `prototype/src/` and rebuild:

```sh
sh prototype/build.sh
```

The build concatenates the parts in name order, expands the `{i:name}` icon shorthand, checks the script syntax when Node is installed, and reports icons or in-page links that point nowhere.

| Part | Contents |
| --- | --- |
| `00-head.html` | Design tokens (light and dark) and shared component styles |
| `01-sprite.html` | Icon sprite |
| `02-shell.html` | Sidebar, top bar, project header |
| `10-projects.html` | Projects, project overview |
| `20-code.html` | Code browser, editor, pull requests, pipelines |
| `30-deploy.html` | Deployments, Cipi servers |
| `40-registry.html` | Packages, security, GitHub sync |
| `50-automation.html` | Secrets, webhooks, access tokens, API |
| `60-admin.html` | Members, notifications, backups, audit log |
| `90-end.html` | Dialogs, command menu, script |

## What the prototype covers

- **Projects**: each project groups repositories, packages, environments, secrets and people.
- **Code**: file browser, ZIP download, clone, web editor that commits to a new branch and opens a pull request.
- **Pull requests**: coloured diff with syntax highlighting, inline notes from PHPStan and Pint, merge gated by checks.
- **Pipelines**: build, test, quality, security and deploy stages defined in `.hub.yml`, with masked secrets.
- **Deployments**: zero-downtime release flow on Cipi with required gates (Pest, coverage, PHPStan, Checkpoint, composer audit), approvals, automatic rollback and history.
- **Packages**: private Composer registry with a Packagist mirror, access tokens and policies.
- **Security**: advisories, code findings, detected secrets and blocking policies.
- **Settings**: Cipi servers, GitHub sync, webhooks, API reference, members and roles, fine-grained access tokens, SSH and deploy keys, secrets, notifications, backups to S3 and SFTP, audit log with GDPR requests.

## Roadmap

1. Core: sign-in, projects, repositories over SSH and HTTPS, code browser, ZIP download, web editor.
2. Pull requests, pipelines and runners, secrets.
3. Deployments through the Cipi API with gates, approvals and rollback.
4. Private Composer registry and Packagist mirror.
5. GitHub sync, webhooks, access tokens, public API.
6. Audit log, backups, notifications.
