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
2. The name is [reserved](#names) in the rules, for example with `@acme/*`. A name that is not reserved could also exist on the public registry, and one day somebody else's package would answer to it.
3. You are a developer or more in the project. The members of the project can install the package; nobody else can see it.

A version is published once: sending `1.2.0` again is refused, as on the public registry. A maintainer can remove a version, or the whole package, from its page.

## Mirrored packages

You do not add a public package to Hub. You ask for it:

1. A project runs `composer require spatie/laravel-pdf`, or installs from a lock file that names it.
2. Hub does not know the package. It asks Packagist, stores what Packagist answers, fetches the known advisories of the package, and lists it under **Packages › Mirrored** with the name of whoever asked first.
3. Hub answers Composer with the versions the [rules](#the-rules) allow. The others are left out, so Composer resolves to one that is served.
4. Composer downloads the version it chose. Hub fetches that archive from the code host, [scans](#the-scan) it, stores it, and serves it. If the scan refuses it, the download fails with the reason, and the version is left out from then on.
5. The next install of the same version is served from your server. Nothing is asked to anybody.

npm works the same way, with registry.npmjs.org.

Only the versions somebody installs are stored. A package with a thousand releases costs a document of a few hundred kilobytes and the few archives your lock files name.

### What a mirror gives you besides the rules

- **Installs that keep working.** When Packagist, GitHub or npm are slow or down, what is stored is served, and the versions list is the last one Hub saw.
- **Releases that do not change.** Once Hub has stored a version, that archive is the one it serves, whatever happens upstream. If a tag is moved on the code host, Hub keeps the commit it has, writes the change in the history of the package, and marks the version. If a release that Hub never stored changes after being public for more than two days, it is refused until an administrator looks at it. Moving a tag is how a stolen maintainer account is used.
- **No way around it.** The metadata Hub serves has no link to the source repository of a public package, because Composer falls back to cloning from it when a download fails. A version Hub refuses cannot be installed from the same `composer.json`.
- **`composer audit` and `npm audit` still work.** Composer gets the advisories from Hub. The question npm asks is passed on to the public registry without the names of your private packages.

### Keeping mirrors fresh

A mirror asks upstream again when somebody asks Hub for the package and the last look is more than five minutes old (`HUB_PACKAGES_METADATA_TTL`). So a new release, or a new commit on a branch, is seen at the next install.

Every night `hub-admin` runs `php artisan hub:packages-sync`, which for every mirror:

- fetches the news from the public registry;
- fetches the advisories again: a version that was fine yesterday can have a CVE today, and from then on it is refused;
- fetches the list of the packages Packagist removed as malware;
- for the packages somebody installs, downloads and scans the latest release once the rules allow it, so that what the scanner thinks of it is known before the next `composer update`.

**Sync now**, on the page of a package, does the first two at once.

## The rules

One set of rules for the whole server, under **Packages › Rules**. Everybody can read them; [administrators](#administrators) change them. Every change is written in the history with the name of who made it.

![The rules of the registry: mirrors, the waiting time for new releases, advisories, the archive scan and the lists of names](img/shots/package-rules-1080.webp)

A version is in one of three states: **served**, **waiting** (it will be served, not yet) or **refused**. The rules are applied in this order, and the first that matches decides:

| Rule | Default | What it does |
| --- | --- | --- |
| A decision of an administrator | | **Approve** serves a version whatever the rules below say. **Block** refuses it. Both ask for a note and are written in the history. |
| Blocked names, allowed names | Empty | A package on the blocked list is never served. If the allowed list has names, only those are mirrored. |
| New packages | Mirror at once | With **Wait for an administrator**, a package nobody asked for before is listed under **Needs review** and serves nothing until it is approved. |
| The malware list of Packagist | Always on | Versions Packagist removed as malware are refused, also when Hub stored them before they were found. |
| The archive scan | Refuse from high | A version whose archive has a finding of this severity, or worse, is refused. |
| Security advisories | Refuse from high | A version a published advisory of this severity, or worse, applies to is refused. Lower ones are shown on the page of the package. |
| npm install scripts | Serve and label | With **Refuse unless trusted**, npm packages that run a script when they are installed are refused, except the trusted names. |
| Development versions | Served | Branches of Composer packages (`dev-main`). The waiting time cannot apply to something that moves with every commit; their archives are scanned like the others. |
| Waiting time for new releases | 3 days | A version is served this many days after it was published. Trusted names skip it. |

### Why a waiting time

Most poisoned releases are found and removed within hours or days: somebody notices, the registry takes the version down. A project that installs a release the day it comes out is the one that gets hurt. With a waiting time, your projects never install a version in its first days, and you lose nothing but those days. When a release fixes something you need today, an administrator approves that version.

For Composer the clock starts when Packagist first saw the release, not at the date written in the tag, which its author chooses.

### What the default rules do to an existing project

The first `composer install` through Hub can fail on a version your lock file names: it has a known advisory of high severity, and Hub refuses it. The message says which advisory. That is the registry doing what it is for, on the day you turn it on. You can update the package, approve that one version with a note, or lower the rule to **Refuse critical only** and raise it again when the project is clean.

### Names

Four lists, one name per line. A star stands for anything: `spatie/*` is every Composer package of that vendor, `@acme/*` every npm package of that scope, `esbuild` one npm package.

| List | What it means |
| --- | --- |
| **Reserved** | Your own names. Hub never asks a public registry for them. See below. |
| **Trusted** | Public packages that skip the waiting time and the rule about install scripts. Advisories and the scan still apply. |
| **Blocked** | Public packages that are never served. |
| **Allowed only** | Empty: any public package can be mirrored. With names: only those. |

#### Reserved names and dependency confusion

If your packages are called `acme/shop-sdk` and `@acme/ui-kit`, anybody can publish a public package called `acme/billing-client` with a very high version number, and a project that asks both a private and a public registry may install the stranger's one. This is called dependency confusion.

Hub closes it in two ways. A name that exists as a private package is always answered with the private package, and never looked up in public, whoever asks, a member of its project or not. And the names on the reserved list are never looked up in public at all, also the ones you have not published yet. Reserve your vendor and your scope: `acme/*` and `@acme/*`.

## The scan

Hub reads every archive before it serves it. It does not unpack it to disk and does not run anything in it.

| Severity | What is looked for |
| --- | --- |
| **Critical** | PHP that executes code stored encoded (`eval(base64_decode(…))` and its relatives). Code that executes what a web request sends. Code that downloads PHP and runs it. The marks of known web shells. PHP inside a picture or a font. A reverse shell. An npm install script that pipes a download into a shell. A file name that leaves the directory it is unpacked into. An archive that unpacks to more than the server accepts, or that cannot be read. |
| **High** | The name of a dangerous function built from pieces (`"base"."64_decode"`). A long encoded block next to code that can run it. JavaScript that went through an obfuscator, or that runs code stored encoded. A file that reads several kinds of credentials (npm, SSH, cloud, wallets) and talks to the network. A link that points outside the package. An npm archive whose `package.json` says another name or version than the registry does, or that runs an install script the registry does not declare. A release that changed after it was published. |
| **Medium** | A compiled program inside a Composer package. An address of a service that is often used to collect stolen data. A serialisation of every environment variable. |
| **Low** | An npm package with an install script. A Composer plugin. A compiled program inside an npm package. |

Medium and low findings are things honest packages do too: they are shown, and with the default rules they refuse nothing.

The rules were tried on every package Hub itself depends on, about five hundred from both registries, the Laravel framework and Symfony among them: nothing above low was found, apart from the Windows helper that `symfony/console` ships. A scanner that cries wolf teaches people to approve without looking.

The page of a package shows each finding with its file, its line and the text that matched.

![The page of a mirrored package: its versions with their state, a version refused by the scan with the finding, and the history](img/shots/package-1080.webp)

### What the scan is not

It is a reader of patterns, not an antivirus and not a review. Somebody who writes malicious code that looks like ordinary code passes it. The scan is one layer of four: the waiting time keeps you away from fresh releases, the advisories and the malware list bring in what the world already found, the pinned archives make sure what was checked is what is served, and the scan catches the crude cases the day they appear. Treat a clean scan as "nothing obvious", not as "safe".

## Administrators

The rules belong to the whole server, so changing them is not a matter of a role in a project. Administrators can change the rules, approve and block versions and packages, sync a mirror now, and delete one.

The first account of a server is an administrator. To give the right to somebody else, or to take it away:

```bash
sudo hub-admin artisan hub:admin ada@example.com
sudo hub-admin artisan hub:admin ada@example.com --revoke
sudo hub-admin artisan hub:admin
```

The last line lists them. `hub:make-user --admin` creates an account that is one.

## Who can do what

| | Reporter | Developer | Maintainer, owner | Administrator |
| --- | --- | --- | --- | --- |
| Install the private packages of the project | Yes | Yes | Yes | |
| Install mirrored packages | Yes | Yes | Yes | Yes |
| Publish an npm package into the project | | Yes | Yes | |
| Publish a repository as a Composer package, remove a package or a version | | | Yes | |
| Approve or block versions, change the rules, delete a mirror | | | | Yes |

Any account of the server can install mirrored packages and see the Packages pages, with or without a project.

## History

The page of a package keeps the list of what happened to it: who asked for it first, every download that was refused and why (once an hour for the same version, however many times a client retries), every version the scan flagged, every change upstream, every approval and block with its note and its author.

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
