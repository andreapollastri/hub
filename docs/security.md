# Security

What Hub protects today, how, and what it does not protect yet. The last section is the list of known gaps: read it before real code goes on an installation.

## Your code stays on your server

Repositories are bare Git repositories in a directory you choose, and everything else is one database. Hub sends nothing anywhere by itself: no telemetry, no font or script loaded from somebody else's server. The only outgoing traffic is the email of a password reset, an invitation or a [notification](notifications.md), through the mailer you configure; a server's [nightly look](updates.md) at the public repository of Hub, for updates, which says nothing about you; what the [package registry](packages.md) mirrors; the names of the public packages in your lock files, to know [which have a problem](security-scans.md#what-leaves-the-server); the provider of [single sign-on](sso.md), if there is one, when somebody signs in; the [webhooks](#webhooks-and-deploy-tokens) that the owners and the maintainers of a repository add; the [copies on GitHub](#a-copy-on-github) they set up; the [backups](backups.md), encrypted, to the storage you name; the [Cipi servers](deployments.md#connect-a-server) you add, which are told what to deploy and get the variables of the environment; and what the jobs of a [pipeline](pipelines.md) download.

## Accounts

- Passwords are hashed with bcrypt and never stored or logged in clear.
- Five wrong passwords for the same email address from the same IP address lock the sign-in for a minute.
- Password resets go by email, with a link that expires.
- Sessions are kept in the database, and signing out ends them. **Settings › Security** lists the browsers you are signed in with and signs out the others. A new password does it too, whether you change it, reset it by email or have it set from the server.
- Pages that can open an account or the code to others (tokens, SSH keys, the second factor, a new email address) ask for the password again when it was typed more than three hours ago, or for a passkey, or have the [provider](sso.md#the-second-factor) ask.
- On a server made by the installer, nothing is served over plain HTTP: until the certificate is there Hub answers nobody, and afterwards HTTP only redirects to HTTPS.

### The second factor

**Settings › Security** turns on a code after the password: six digits from an authenticator app (TOTP). It counts from the moment you type the first code, so a phone that did not read the QR code locks nobody out.

![The Security page of a person: the authenticator app, the passkeys, and the browsers they are signed in with](img/shots/security-1080.webp)

- A code lasts half a minute and works once. Five wrong ones lock the sign-in of that account for a minute, wherever they come from.
- Ten recovery codes, shown once, open the account in place of the phone. Each one works once, and only their hashes are stored.
- The key shared with the app is stored encrypted with the `APP_KEY` of the installation, and never shown again.

### Passkeys

A fingerprint, a face or a security key in place of the password and the code. The key stays on the device, Hub keeps the public half, and a site that only looks like Hub cannot ask for it. Passkeys need HTTPS, and they belong to the domain of `APP_URL`: on another domain they have to be made again.

### For everybody

`HUB_REQUIRE_TWO_FACTOR=true` asks every account for one of the two. Whoever has neither can still sign in, and finds only the page where to add one. Tokens and SSH keys go on working, so nobody's deploy stops.

Somebody who lost the phone, the codes and the passkeys is let in by an administrator, on [their page](people.md#when-a-door-is-lost), or from the server with `sudo hub-admin reset-two-factor EMAIL`: the password alone opens the account again until they add another.

### Single sign-on

With a [provider of OpenID Connect](sso.md) Hub sees no password at all. An account is found by the address the provider checked, once, and by the person from then on; an address that somebody wrote on their own account without anybody confirming it finds nothing. *Single sign-on only* leaves passwords and passkeys to the administrators.

## Access tokens

- A token is 40 random characters after the `hub_pat_` prefix. It is shown once.
- Only its SHA-256 hash is stored: a copy of the database does not contain a single usable token.
- A token can expire after 7, 30, 90 or 365 days, and can be revoked at any moment.
- A token has one of five levels: *Packages only* installs packages, all of them or some names, *Read only* also clones and fetches, *Git* also pushes and publishes, *Git and API* also opens the [API](api.md) for the everyday work, *Everything* opens all of the API. None of them signs in to the web interface. A token for one project opens no other one, and goes away with it.
- The list of your tokens says when each one was last used.

## SSH keys

- Hub stores the public half of a key, which opens nothing by itself.
- A key runs one command, Hub's own. No shell, no file copy, no tunnel, whatever the client asks for: sshd enforces it, not Hub.
- The rules are in a file of their own (`/etc/ssh/sshd_config.d/60-hub.conf`) and apply to the user `git` only. How you sign in to the server does not change.
- That user owns nothing. It may do one thing as the user of Hub, through one `sudo` rule: start the command that checks the key and the role.
- RSA keys under 2048 bits and DSA keys are refused, and one key belongs to one person.

## Webhooks and deploy tokens

- A [deploy token](webhooks.md#deploy-tokens) reads one repository and, unless it was made without, installs the packages of its project. It cannot push, open another repository or use the API. Only its hash is stored. The security log says who made it, what it fetched and who deleted it. It stays when the person who made it leaves the project: look at the list when somebody goes.
- The secret of a webhook is stored encrypted with the key of the application and never sent to a browser or by the API. It signs every call.
- A call carries the name of the branch, the commit and its first line, the name of the repository, and the names of who pushed and who committed. No email address, and nothing of the code.
- Hub does not call addresses that only its server can reach: this machine, private networks, the metadata of a cloud provider. The name is resolved once, every address it gives is checked, and the call goes to those; redirects are not followed, and what the address answers is not shown, only its status.
- Only owners and maintainers see, add and delete them.

## Permissions

Every request, from the browser, from Git and from the API alike, is checked against the role of the person in the project: reporters read, developers and above write, maintainers and owners create repositories. Someone who is not a member gets *not found* for the project, its repositories and its Git addresses, so the names of your projects do not leak. A project that was renamed answers at its old address only to whoever may see it.

**Administrators of the server** look after every project (its members, its name, its end) and read the code of the ones they are members of. The software keeps to that and shows the owners when an administrator adds themselves; whoever has root on the server can read everything on it, as on every server.

A link for an [invitation](people.md#invitations) or a new password opens an account to whoever has it. Hub keeps its hash, shows it once, and lets it work once and for a limited time.

## The security log

Hub writes down who did what, when, from which address and through which door: the browser, the API, Git over HTTPS, Git over SSH, or the server.

- **Accounts**: sign-ins and the way they were made, the ones that failed, passwords, the second factor, passkeys, tokens, SSH keys, who was invited, suspended, deleted or made an administrator.
- **Projects**: members and their roles, repositories and projects that are new, renamed, moved or deleted, secrets, webhooks, private packages published and removed. The [package registry](packages.md) also keeps a history of its own, with every refusal and every decision.
- **Code**: pushes with the commits they moved, clones and fetches (one line an hour for each person, repository and door), downloads. A push that took commits away, a force-push or a deleted branch, is told apart: the old commit is in its line, so it can be found again.

![The security log of a project: a push, a force-push told apart, a download, each with the person, the door and the address](img/shots/audit-1080.webp)

| Who | Sees | Where |
| --- | --- | --- |
| Everybody | What was done with their own account, by them or by an administrator | **Settings › Activity** |
| The owners of a project | What happened in it | **Security log** on the page of the project, also as a CSV file |
| Whoever looks after the server | Everything | `sudo hub-admin audit`, with `--person`, `--project`, `--action`, `--days`, and `--json` for another program |

A line never holds a secret: a token, a key or a secret is there with its name, a webhook with its host. Nothing in Hub deletes a line by hand, and only a [request of erasure](people.md#requests-about-personal-data) changes one: it takes the name out. Lines go away by themselves after a year, or after the days in `HUB_AUDIT_DAYS`. Whoever has root on the server can change the database, so for a log that must stand against them, send the lines of `hub-admin audit --json` somewhere else.

## The API

The API asks every request for a token of the level *Git and API* or *Everything*, checks the same roles as the browser, and takes 300 requests a minute from each person.

What the pages ask the password for again (who gets in, what is renamed, moved or deleted, the whole server) asks here for a token for *Everything*. With any other one an administrator is a person like the others, so the token of a tool that leaks lets nobody in and deletes nothing. And no token at all changes a password, a second factor, a key or another token, or touches the destinations of the backups: [what stays in the browser](api.md#what-stays-in-the-browser).

## A copy on GitHub

A [copy](github.md) sends the code, with its whole history, to the place that an owner or a maintainer wrote. Who can open the repository there, Hub does not know. The token is stored encrypted with the key of the application, never shown again, and sent only to the address it was given for: a new address asks for a token again, and redirects are not followed. Hub connects over HTTPS, to public addresses, at the address it checked. What somebody else pushed there is overwritten only when a person says so, and that is in the security log.

## How Hub runs Git

- No command goes through a shell. Each one is a list of arguments, so nothing in a file name or a branch name can become a command.
- Branch names, tags and commit ids from an address are checked before Git sees them: no spaces, no `..`, no `@{`, no leading dash, none of the characters Git gives a meaning to.
- Paths are checked too: no `..`, no `.git` folder, no backslash, no empty part. Git then takes them literally, not as patterns.
- A repository is found on disk through a random key stored in the database, never through a name typed by a person.

## The web editor

A commit from the browser moves its branch only if the branch still points at the commit the editor was opened on. A push that arrived in the meantime is never overwritten. The commit carries the name and the email address of the account that made it.

## Your own code

Hub [scans](security-scans.md) every repository for keys, vulnerable dependencies and risky code. A push that carries a key is refused before it is in the history. The files are read, never run, and nothing of them leaves the server. A key that is found is stored and shown with its first characters only.

## Pipelines

A pipeline runs the code of a repository on your server. That is what it is for, and it is the part of Hub to think about before turning it on: pipelines are off until you run `hub-admin pipelines enable`.

- **Who can run code.** Whoever can push to a repository can start a pipeline with any command in it: developers, maintainers and owners. Reporters cannot.
- **Where it runs.** Each job runs in a Docker container that is thrown away when the job ends. Nothing of the server is mounted in it, no directory and never the Docker socket; it has no Linux capabilities and cannot gain privileges; its memory, processors and number of processes are limited; and it runs as an ordinary user, not as root.
- **What a job can reach.** The network: it needs it for Composer and npm. So a job can also reach whatever the server itself can reach, such as a database that listens on every address without a password. A container is a strong fence, not a second machine: on a server that holds other things you care about, weigh it.
- **Who talks to Docker.** Only the runner, a service of its own. The web application, the part of Hub that faces the internet, does not have the right to.
- **What a job knows.** The files of the commit, the variables listed in [Pipelines](pipelines.md#what-a-step-finds), and the secrets its file asks for. Nothing of Hub's own environment: not its key, not its database.
- **Secrets.** Stored encrypted with the key of the application, never sent to a browser, replaced in the logs. A person who can push can still write a step that reveals one: the replacement in the logs is a courtesy, and the roles of the project are the wall.
- **Logs.** Everybody in the project can read them. What a step prints, the project sees.

## Deployments

- **A server gives Hub a token that deploys and looks after applications**, and nothing more: no shell, no databases, no other tokens. It is stored encrypted with the key of the application and never sent to a browser. Changing the address of a server asks for its token again, so it cannot be sent somewhere else by mistake.
- **Only the `.hub.yml` of the default branch counts**, and a server is open to the projects an administrator chose. Protect that branch, and nobody reaches production alone.
- **Nothing goes out without a pipeline that passed and a scan without high findings**, by hand either. Hub deploys the commit that was checked, from a branch nobody else can write to.
- **The secrets of an environment** are written in the `.env` of its application, on that server, and replaced in the logs. The code that runs there can read them, the code of a pull request in its [preview](deployments.md#previews-of-the-pull-requests) too.
- Hub believes what a server tells only if it is signed, and then asks it what is there.

## Packages

The [registry](packages.md) is where code that nobody in your team wrote enters your projects. What Hub does about it, and what it does not:

- **Nothing is served without a token**, and a private package only to the members, the pipelines and the servers of its project, and of the projects it is shared with. Everybody else gets the same answer as for a name that does not exist.
- **Private names never leave.** A name that is a private package, or that is on the reserved list, is never looked up on a public registry, and `npm audit` is passed on without it. Publishing a public package under one of your names does nothing to your projects.
- **One way in.** The metadata Hub serves for a public package points at Hub alone, without the address of its source repository, so a version Hub refuses cannot be fetched around it.
- **What is served is what was checked.** An archive is stored with its SHA-256 the first time it is installed, and that file is the one served from then on. npm archives are compared with the checksum of the registry before they are stored. A release that changes upstream afterwards is flagged, not followed.
- **New releases wait**, three days unless an administrator changes it, for the server or [for one package](mirror.md#a-package-that-waits-more-less-or-not-at-all); versions with a known advisory of high severity, and the ones Packagist removed as malware, are refused; every archive is read by the [scanner](mirror.md#the-scan) before it is served.
- **The direct list is a hole you open yourself.** The names on it [go around the mirror](mirror.md#direct-packages) and all these checks. It starts empty, only administrators change it, every change is in the security log, and a reserved name never goes that way.
- **The scanner reads, it does not run.** Archives are never unpacked to disk and nothing in them is executed on the server: a file name that tries to leave its directory is a finding, not a file.
- **What Hub fetches.** The address of an archive comes from the metadata of a package, which its author writes. Hub connects only over HTTPS and only to public addresses, and checks every redirect the same way, so a package cannot make your server read from its own network.
- **Who decides.** Only administrators change the rules or approve a version the rules refuse, and each of those is written in the history of the registry with their name and their note.

What it does not do: the scanner finds crude and known things, not a careful attacker, and a package that is malicious in a way that looks like ordinary code passes it. The archives of Composer packages have no signature to check, on any registry: Hub can pin them, not prove where they came from. And the rules cover what is installed through Hub: a project that still lists Packagist, or a developer with the public registry configured, goes around them.

## Personal data and the GDPR

Hub is software you run: you are the controller of the data in it, and Hub adds no vendor of its own. The data goes to nobody but the server you chose. What it holds about a person:

| Data | Where | Until |
| --- | --- | --- |
| Name, email address, password hash | The database | The account is deleted |
| Sessions, with IP address and browser | The database | They expire, or the person signs out |
| Access tokens: name, hash, last use | The database | Revoked, or the account is deleted |
| SSH keys and passkeys: name, public key, last use | The database | Deleted, or the account is deleted |
| The key of the authenticator app (encrypted) and the hashes of the recovery codes | The database | The second factor is turned off, or the account is deleted |
| The security log: name, action, IP address, browser | The database | A year, or `HUB_AUDIT_DAYS` |
| Who added a webhook, a deploy token or a copy on GitHub | The database | It is deleted, or the account is |
| What they want to hear of by email, and the emails that wait to leave | The database | The account is deleted; an email, when it leaves or after a day |
| Membership and role in each project | The database | The account is deleted |
| An invitation: email address, projects, who made it | The database | It is accepted or withdrawn |
| Name and email address in commits | The repositories | For as long as the history exists |
| Who started a pipeline, and the author of its commit | The database | The repository is deleted |

With a [backup to another place](backups.md#to-s3-or-sftp), an encrypted copy of all this is there too, for as long as backups are kept: a year, unless you change it. The provider of the bucket is then a processor you chose.

A person deletes their own account under **Settings › Profile**. Their memberships, tokens and keys go with it. Their commits stay as they are, as in every Git history, and so do their lines in the security log, with their name, until they are old enough: that is what a log is for. Choose the days with that in mind.

For a request of access, **Settings › Profile** and the page of a person under **People** download everything in one file. For a request of erasure, an administrator deletes the account and takes the name out of the security log in one step: [People](people.md#requests-about-personal-data). The encrypted backups keep a copy until they are old enough to go.

## Updates

An administrator can start an update of Hub from the browser, and an update runs as root. The web server can ask root for eight commands and no other, and root takes what it installs from its own copy of the repository of Hub: [what the page can ask of the server](updates.md#what-the-page-can-ask-of-the-server). The page asks for the password again, and every update started there and every change of its settings is in the security log. What you trust is the repository of Hub on GitHub: turn automatic updates off if you want to read a release before it runs.

## Backups to another place

A [backup on S3 or SFTP](backups.md#to-s3-or-sftp) is encrypted on this server, with AES-256, before it leaves. Its list is signed with the same key, so a zip that somebody changed, or swapped for another, is refused by a restore. Names and sizes can be read there, contents cannot.

- **The recovery key** is made by Hub and never sent to a destination. It is in the database, encrypted with the `APP_KEY`, and in the recovery sheet an administrator downloads. Who has the sheet can read every backup: treat it like the server itself. Each download is in the security log.
- **The backups page is for administrators**, asks for the password again, and never shows a password or a secret key that was saved. Each destination that is added, changed or removed, and each repository that is brought back, is in the security log.
- **An SFTP server is recognised by its key**, as SSH does: if another one answers in its place, Hub sends it neither the password nor a file.
- **Sessions, reset links and queued jobs are left out**, so nobody is signed in by a restore.
- **Hub can delete what it wrote**, because it deletes old backups. Against somebody who takes over the whole server, turn on versioning or object lock in the bucket, or use an SFTP server that makes snapshots.

## Known gaps

- **Registration is open unless you close it.** The installer closes it (people then come in with an [invitation](people.md#invitations)) and your own computer leaves it open. A Hub that is open and reachable by strangers lets them create accounts and fill the disk: see [who can come in](people.md#who-can-come-in).
- **A provider does not close tokens and keys.** Who is removed on the provider of [single sign-on](sso.md#when-somebody-leaves) cannot sign in again, and goes on using Git until they are suspended in Hub.
- **Access tokens are limited to a project, not to a repository.** Without a project, one reaches every project its owner is a member of, and the package registry. Deploy tokens are limited to one repository.
- **The password does not unlock tokens and keys.** Changing it signs out the browsers, not Git: revoke the tokens and delete the SSH keys that may be known to somebody else.
- **Branches are not protected until you say so.** Without a [rule](pull-requests.md#protected-branches), a developer can push or commit to any branch, `main` included, and can force-push. Tags have no rules.
- **Reading is only partly in the security log.** It says who cloned, fetched or downloaded a repository, not who opened a file in the browser. Which packages were installed is counted, by day, without a name.
- **Pipelines share the server with Hub.** There are no runners on other machines, and the caches of Composer and npm are shared by the repositories of a project.

## Reporting a vulnerability

Please do not open a public issue for a vulnerability. Write to the author first, through [web.ap.it](https://web.ap.it).
