# Packages

Hub is a private registry for Composer and for npm. It serves two kinds of packages from the same address:

- **Private packages**: the ones your projects publish. The members of a project install them, with its pipelines and its servers, and the projects you [share](#sharing-a-package) them with.
- **Mirrored packages**: public packages from packagist.org and registry.npmjs.org. A package is copied to your server the first time a project asks for it, and no version reaches a developer or a server before the rules allowed it and its archive was scanned.

A project that points Composer and npm at Hub, and at nothing else, gets every dependency through your server. That is the point: one place decides what enters your code.

![The Packages page of Hub: the mirrored packages with the versions stored, their installs and their state](img/shots/packages-1080.webp)

## Using the registry

Both registries want an [access token](../README.md#access-tokens) of your account. The same token works for Git. A token of the level *Read only* or *Packages only* installs and does not publish. Pipelines and servers have tokens of their own.

### Composer

In the project:

```bash
composer config repositories.hub composer https://hub.example.com/composer
composer config repositories.packagist.org false
```

On each machine that installs it, once:

```bash
composer config --global --auth http-basic.hub.example.com token YOUR_ACCESS_TOKEN
```

The first two lines change `composer.json`: commit them. The third writes the token to the `auth.json` of your user, outside the repository. From then on `composer require spatie/laravel-pdf` asks Hub, and Hub answers with the versions it serves.

Leave out the second line and Composer keeps asking Packagist too: your private packages still come from Hub, the public ones go around it and the rules do not apply to them.

### npm

In the project:

```bash
npm config set registry https://hub.example.com/npm/ --location=project
```

On each machine, once:

```bash
npm config set //hub.example.com/npm/:_authToken YOUR_ACCESS_TOKEN
```

The first line writes an `.npmrc` in the project: commit it. The second writes the token to the `.npmrc` of your user. pnpm reads the same settings.

### In a pipeline

Nothing to do. Every run of a [pipeline](pipelines.md) gets a token of its own, and Composer and npm find it where they look for one. It installs the private packages of the project and the mirrored ones, publishes npm packages into the project, clones the other repositories of the project, and stops working when the run ends.

It belongs to the project, not to the person who pushed: a package of another project has to be [shared](#sharing-a-package) with this one, whoever starts the run. If a project needs a wider token, store it as a [secret](pipelines.md#secrets) named `COMPOSER_AUTH`, or as another one your `.npmrc` names: what you write wins over what Hub puts there.

### On a server

The [deploy token](webhooks.md#deploy-tokens) of the server installs packages too, when it was made for that: the private ones of the project of its repository, the ones shared with it, and the mirrored ones. It is the password of Composer, with any user name:

```bash
composer config --global --auth http-basic.hub.example.com server hub_dep_…
```

### For somebody outside

A customer, a supplier, another CI: **Settings › Access tokens**, the level *Packages only*. It never opens Git, and it can be good for some names alone, such as `acme/invoice-pdf` or `acme/*`.

## Private Composer packages

A private Composer package is a repository of Hub that has a `composer.json` with a `name`. **Packages › Add package**, choose the repository, **Publish**. You need to be an owner or a maintainer of its project.

Hub reads the repository the way Packagist reads a public one:

| In the repository | In Composer |
| --- | --- |
| A tag that is a version, such as `v1.4.0` or `2.0.0-beta.1` | That version |
| The branch `main` | `dev-main` |
| The branch `feature/retries` | `dev-feature/retries` |
| The branch `2.x` | `2.x-dev` |
| A tag that is not a version, such as `nightly` | Nothing |

Every push brings the versions up to date: a new tag is installable a moment after it is pushed, and a deleted tag is gone. A tag whose `composer.json` carries another name is skipped, so the history of a repository from before it was a package does no harm.

The archive Composer downloads is the repository at that commit, made by Git when it is asked for. Nothing is copied or stored twice.

### Versions that wait for their pipeline

A tag is a version the moment it is pushed. To have only tested code come out, turn on **New versions wait for their pipeline** on the page of the package: a tag then becomes a version when a [pipeline](pipelines.md) of its commit has passed. Until then the page says what the version waits for, and Composer does not see it.

- A commit that was already tested on its branch does not wait again.
- What is out stays out, also if a later run of the same commit fails. A tag that moves to another commit is new code, and waits.
- **Publish anyway** lets one out by hand, and the history of the package says who did.
- Branches do not wait: they are development versions.

## Private npm packages

npm packages are built before they are published, so they are sent with `npm publish`, from your machine or from a pipeline. In the `package.json` of the package:

```json
{
    "name": "@acme/ui-kit",
    "repository": "https://hub.example.com/git/shop-platform/ui-kit.git",
    "publishConfig": { "registry": "https://hub.example.com/npm/" }
}
```

Then `npm publish`, with the token you already use to install. `repository` is where the code of the package lives: Hub puts a new package in the project of that repository, and its page links to it. Later versions go to the same project, whatever they say.

A package whose code is not in a repository of Hub names its project in the address instead. npm wants a token for that address too, because it does not reuse the one of the registry for another path:

```bash
npm config set //hub.example.com/npm/-/projects/shop-platform/:_authToken YOUR_ACCESS_TOKEN
npm publish --registry https://hub.example.com/npm/-/projects/shop-platform/
```

Three things must hold:

1. The name has a scope, such as `@acme/ui-kit`.
2. The name is [reserved](mirror.md#names) in the rules, for example with `@acme/*`. A name that is not reserved could also exist on the public registry, and one day somebody else's package would answer to it.
3. You are a developer or more in the project. The members of the project can install the package; nobody else can see it.

A version is published once: sending `1.2.0` again is refused, as on the public registry. A maintainer can remove a version, or the whole package, from its page.

**Only pipelines publish new versions**, on the page of the package, refuses `npm publish` from a computer. In a step of a pipeline of the project it works as it is, with the token of the run:

```yaml
stages:
  test:
    - run: { name: Tests, command: npm ci && npm test }
  publish:
    - run: { name: Publish, command: 'test "$HUB_REF_TYPE" != tag || npm publish' }
```

## Sharing a package

A private package belongs to a project. Under **Who installs it**, on its page, an owner or a maintainer shares it with another project of theirs: its members, its pipelines and its servers install the package from then on, and see its page. They do not see the repository it comes from, but the archive is its code.

## Mirrored packages

Hub is also a proxy of packagist.org and registry.npmjs.org. You do not add a public package: a project asks for it, Hub copies it to your server, checks it, and serves it from there from then on. A new release is served [three days after it was published](mirror.md#the-waiting-time), unless an administrator changed that for the server or for the package, and a package can also [go around the proxy](mirror.md#direct-packages). [Mirror and proxy](mirror.md) has how that goes, the rules that decide which versions are served, and the scan of every archive.

## Who can do what

| | Reporter | Developer | Maintainer, owner | Administrator |
| --- | --- | --- | --- | --- |
| Install the private packages of the project | Yes | Yes | Yes | |
| Install mirrored packages | Yes | Yes | Yes | Yes |
| Publish an npm package into the project | | Yes | Yes | |
| Publish a repository as a Composer package, share a package, make it wait for its pipeline, remove it or a version | | | Yes | |
| Approve or block versions, change the rules, the waiting times and the direct list, delete a mirror | | | | Yes |

Any account of the server can install mirrored packages and see the Packages pages, with or without a project.

## Settings

In `.env`:

| Setting | Default | What it is |
| --- | --- | --- |
| `HUB_PACKAGES` | `true` | Whether the registry answers at all |
| `HUB_PACKAGES_PATH` | `storage/app/packages` | Where the upstream documents and the archives are kept. The installer sets it to `/var/lib/hub/packages`. |
| `HUB_PACKAGES_METADATA_TTL` | `300` | Seconds a mirror answers from what it has before it asks upstream again |
| `HUB_PACKAGES_GITHUB_TOKEN` | | A GitHub token with no scope. Archives are fetched without one, from the host GitHub does not count against its hourly allowance; set a token if your server is still limited. It is sent to GitHub only. |
| `HUB_PACKAGES_MAX_ARCHIVE_BYTES` | 200 MB | The largest archive mirrored |
| `HUB_PACKAGES_MAX_PUBLISH_BYTES` | 50 MB | The largest npm package published |
| `HUB_PACKAGES_COMPOSER_UPSTREAM`, `HUB_PACKAGES_NPM_UPSTREAM` | The public registries | Another registry to mirror instead |

Hub fetches archives only over HTTPS and only from public addresses. The address of an archive is written in the metadata of a package by its author: without that check, a package could make your server fetch something from its own network.

## What is not built yet

- `npm login`, `npm unpublish`, `npm dist-tag` and `npm search` from the command line. Tokens are made in the browser, versions are removed from the page of the package.
- A copy of the Git history of a public package. Hub mirrors what Composer and npm install, which is the archive of each version.
- Rules about licences.
