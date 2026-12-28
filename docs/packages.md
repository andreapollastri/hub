# Packages

Hub is a private registry for Composer and for npm. It serves two kinds of packages from the same address:

- **Private packages**: the ones your projects publish. Only the members of a project can install them.
- **Mirrored packages**: public packages from packagist.org and registry.npmjs.org. A package is copied to your server the first time a project asks for it, and no version reaches a developer or a server before the rules allowed it and its archive was scanned.

A project that points Composer and npm at Hub, and at nothing else, gets every dependency through your server. That is the point: one place decides what enters your code.

![The Packages page of Hub: the mirrored packages with the versions stored, their installs and their state](img/shots/packages-1080.webp)

## Using the registry

Both registries want an [access token](../README.md#access-tokens) of your account. The same token works for Git. A token of the level *Read only* installs and does not publish: it is the one for a server, a pipeline or a colleague who only runs `composer install`.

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

A [pipeline](pipelines.md) installs through Hub like any other machine. Create a *Read only* token for it, store it as a [secret](pipelines.md#secrets) of the project named `COMPOSER_AUTH`, with this value, and list the secret in `.hub.yml`:

```json
{"http-basic": {"hub.example.com": {"username": "token", "password": "YOUR_ACCESS_TOKEN"}}}
```

For npm, store the token as `NPM_TOKEN` and write the line `//hub.example.com/npm/:_authToken=${NPM_TOKEN}` in the `.npmrc` of the project.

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

## Mirrored packages

Hub is also a proxy of packagist.org and registry.npmjs.org. You do not add a public package: a project asks for it, Hub copies it to your server, checks it, and serves it from there from then on. A new release is served [three days after it was published](mirror.md#the-waiting-time), unless an administrator changed that for the server or for the package, and a package can also [go around the proxy](mirror.md#direct-packages). [Mirror and proxy](mirror.md) has how that goes, the rules that decide which versions are served, and the scan of every archive.

## Who can do what

| | Reporter | Developer | Maintainer, owner | Administrator |
| --- | --- | --- | --- | --- |
| Install the private packages of the project | Yes | Yes | Yes | |
| Install mirrored packages | Yes | Yes | Yes | Yes |
| Publish an npm package into the project | | Yes | Yes | |
| Publish a repository as a Composer package, remove a package or a version | | | Yes | |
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

- A token made by Hub for each pipeline run and for each Cipi server. Today a pipeline uses a token you store as a secret.
- Tokens that open only packages and not Git, or only some packages.
- Private packages that wait for their pipeline to pass before a tag becomes a version.
- `npm login`, `npm unpublish`, `npm dist-tag` and `npm search` from the command line. Tokens are made in the browser, versions are removed from the page of the package.
- A copy of the Git history of a public package. Hub mirrors what Composer and npm install, which is the archive of each version.
- Rules about licences.
