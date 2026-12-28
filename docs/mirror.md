# Mirror and proxy

Hub stands between your projects and the public registries, packagist.org and registry.npmjs.org. It works as a **proxy**: Composer and npm ask Hub, and Hub asks the public registry when it has to. And it keeps a **mirror**: what was asked for once is stored on your server and served from there.

No version reaches a developer or a server before the [rules](#the-rules) allowed it and its archive was [scanned](#the-scan). To send a project through it, [point Composer and npm at Hub](packages.md#using-the-registry). A new release [waits three days](#the-waiting-time), and an administrator can change that for each package, or send a package [around the mirror](#direct-packages).

![The Packages page of Hub: the mirrored packages with the versions stored, their installs and their state](img/shots/packages-1080.webp)

## How a package gets here

You do not add a public package to Hub. You ask for it:

1. A project runs `composer require spatie/laravel-pdf`, or installs from a lock file that names it.
2. Hub does not know the package. It asks Packagist, stores what Packagist answers, fetches the known advisories of the package, and lists it under **Packages › Mirrored** with the name of whoever asked first.
3. Hub answers Composer with the versions the [rules](#the-rules) allow. The others are left out, so Composer resolves to one that is served.
4. Composer downloads the version it chose. Hub fetches that archive from the code host, [scans](#the-scan) it, stores it, and serves it. If the scan refuses it, the download fails with the reason, and the version is left out from then on.
5. The next install of the same version is served from your server. Nothing is asked to anybody.

npm works the same way, with registry.npmjs.org.

Only the versions somebody installs are stored. A package with a thousand releases costs a document of a few hundred kilobytes and the few archives your lock files name.

## What a mirror gives you besides the rules

- **Installs that keep working.** When Packagist, GitHub or npm are slow or down, what is stored is served, and the versions list is the last one Hub saw.
- **Releases that do not change.** Once Hub has stored a version, that archive is the one it serves, whatever happens upstream. If a tag is moved on the code host, Hub keeps the commit it has, writes the change in the history of the package, and marks the version. If a release that Hub never stored changes after being public for more than two days, it is refused until an administrator looks at it. Moving a tag is how a stolen maintainer account is used.
- **No way around it.** The metadata Hub serves has no link to the source repository of a public package, because Composer falls back to cloning from it when a download fails. A version Hub refuses cannot be installed from the same `composer.json`.
- **`composer audit` and `npm audit` still work.** Composer gets the advisories from Hub. The question npm asks is passed on to the public registry without the names of your private packages.

## Keeping mirrors fresh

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
| Waiting time for new releases | 3 days | A version is served this many days after it was published. Trusted names skip it, and a package can have [a number of its own](#a-package-that-waits-more-less-or-not-at-all). |

None of them applies to a [direct package](#direct-packages), except the blocked names.

### The waiting time

Most poisoned releases are found and removed within hours or days: somebody notices, the registry takes the version down. A project that installs a release the day it comes out is the one that gets hurt. With a waiting time, your projects never install a version in its first days, and you lose nothing but those days. When a release fixes something you need today, an administrator approves that version.

For Composer the clock starts when Packagist first saw the release, not at the date written in the tag, which its author chooses. For npm it starts when the registry received the version. A version the registry gives no date for does not wait: there is nothing to count from.

#### A package that waits more, less or not at all

The rule is the same for every package until an administrator says otherwise. The page of a mirrored package has **Waiting time for new releases**, with three answers:

| Choice | What happens |
| --- | --- |
| **As the rules say** | The number of days of the server, or none if the name is on the trusted list. Every package starts like this. |
| **No waiting for this package** | A new release is served as soon as Hub sees it. For a package whose fixes you want the same day. |
| **Its own number of days** | From 1 to 90. For a package that worries you more than the others. |

![The waiting time of one package: seven days, chosen by an administrator, instead of the three of the server](img/shots/package-wait-1080.webp)

The number of the package wins over the rule of the server and over the trusted names. The other rules go on: a release that does not wait is still scanned, and refused if it has a finding or an advisory.

A higher number also applies to what is out already. A release that was served and is younger than the new number waits again, and a lock file that names it does not install until then.

Everybody sees how long a package waits and who decided it, in its history and in the [security log](security.md#the-security-log). **Packages › Rules** lists the packages that have a number of their own. The number belongs to the mirror: if you delete the mirror, the package starts again from the rules.

### What the default rules do to an existing project

The first `composer install` through Hub can fail on a version your lock file names: it has a known advisory of high severity, and Hub refuses it. The message says which advisory. That is the registry doing what it is for, on the day you turn it on. You can update the package, approve that one version with a note, or lower the rule to **Refuse critical only** and raise it again when the project is clean.

### Names

Five lists, one name per line. A star stands for anything: `spatie/*` is every Composer package of that vendor, `@acme/*` every npm package of that scope, `esbuild` one npm package.

| List | What it means |
| --- | --- |
| **Reserved** | Your own names. Hub never asks a public registry for them. See below. |
| **Trusted** | Public packages that skip the waiting time and the rule about install scripts. Advisories and the scan still apply. |
| **Direct** | Public packages that go around the mirror. [See below](#direct-packages). |
| **Blocked** | Public packages that are never served. |
| **Allowed only** | Empty: any public package can be mirrored. With names: only those. |

#### Reserved names and dependency confusion

If your packages are called `acme/shop-sdk` and `@acme/ui-kit`, anybody can publish a public package called `acme/billing-client` with a very high version number, and a project that asks both a private and a public registry may install the stranger's one. This is called dependency confusion.

Hub closes it in two ways. A name that exists as a private package is always answered with the private package, and never looked up in public, whoever asks, a member of its project or not. And the names on the reserved list are never looked up in public at all, also the ones you have not published yet. Reserve your vendor and your scope: `acme/*` and `@acme/*`.

### Direct packages

A name on the **Direct** list, under **Packages › Rules**, does not go through the proxy: Composer and npm download the package from the public registry, as if Hub were not there. The project changes nothing in its `composer.json` or `.npmrc`.

![The lists of names: reserved, trusted, direct, blocked and allowed](img/shots/package-names-1080.webp)

It is for the packages the mirror is of no use for: one with archives of hundreds of megabytes, one with a release a day that you follow closely, one from an author you trust as much as yourself.

What you give up, for those names:

- **The rules.** No waiting time, no scan, no malware list, and an advisory does not hold a version back. A version you blocked or approved by hand is not looked at either.
- **The copy.** If the public registry is down, or a release disappears from it, the install fails.
- **The history.** Hub does not know who installs what.

What stays:

- **Reserved and blocked names never go direct**, whatever the list says, and neither does a private package or a mirror an administrator blocked.
- **`composer audit` and `npm audit`** answer for these packages too.
- **The lock files you have.** One written while the package was mirrored names Hub as the address, and Hub sends the client on to the public archive.
- **Your token.** Composer, npm and pnpm do not pass it on to the public registry.

The machines that install need to reach the public registries: `repo.packagist.org` and the code host, usually GitHub, or `registry.npmjs.org`. Composer writes the public address in the lock file. npm keeps writing the address of Hub, which forwards it.

A package that was mirrored before keeps its page, marked **Direct**, with the archives stored until then. Take the name off the list and the mirror and its rules are back at the next install.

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

The rules belong to the whole server, so changing them is not a matter of a role in a project. Administrators can change the rules and the lists of names, give a package its own waiting time, approve and block versions and packages, sync a mirror now, and delete one.

The first account of a server is an administrator. To give the right to somebody else, or to take it away:

```bash
sudo hub-admin artisan hub:admin ada@example.com
sudo hub-admin artisan hub:admin ada@example.com --revoke
sudo hub-admin artisan hub:admin
```

The last line lists them. `hub:make-user --admin` creates an account that is one.

## History

The page of a package keeps the list of what happened to it: who asked for it first, every download that was refused and why (once an hour for the same version, however many times a client retries), every version the scan flagged, every change upstream, every approval and block with its note and its author, every change of its waiting time.
