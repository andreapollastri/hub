# Security

What Hub protects today, how, and what it does not protect yet. The last section is the list of known gaps: read it before real code goes on an installation.

## Your code stays on your server

Repositories are bare Git repositories in a directory you choose, and everything else is one database. Hub sends nothing anywhere by itself: no telemetry, no update check, no font or script loaded from somebody else's server. The only outgoing traffic is the email of a password reset, through the mailer you configure, and the [webhooks](#webhooks-and-deploy-tokens) that the owners and the maintainers of a repository add.

## Accounts

- Passwords are hashed with bcrypt and never stored or logged in clear.
- Five wrong passwords for the same email address from the same IP address lock the sign-in for a minute.
- Password resets go by email, with a link that expires.
- Sessions are kept in the database, and signing out ends them. A password set from the server (`hub-admin password`) ends every session of that account.
- On a server made by the installer, nothing is served over plain HTTP: until the certificate is there Hub answers nobody, and afterwards HTTP only redirects to HTTPS.

There is no second factor yet, and no single sign-on.

## Access tokens

- A token is 40 random characters after the `hub_pat_` prefix. It is shown once.
- Only its SHA-256 hash is stored: a copy of the database does not contain a single usable token.
- A token can expire after 7, 30, 90 or 365 days, and can be revoked at any moment.
- A token works for Git. It works for the [API](api.md) only if that was ticked when it was made, and the ones made before the API existed do not. No token signs in to the web interface.
- The list of your tokens says when each one was last used.

## Webhooks and deploy tokens

- A [deploy token](webhooks.md#deploy-tokens) reads one repository. It cannot push, open another repository or use the API. Only its hash is stored. It stays when the person who made it leaves the project: look at the list when somebody goes.
- The secret of a webhook is stored encrypted with the key of the application and never sent to a browser or by the API. It signs every call.
- A call carries the name of the branch, the commit and its first line, the name of the repository, and the names of who pushed and who committed. No email address, and nothing of the code.
- Hub does not call addresses that only its server can reach: this machine, private networks, the metadata of a cloud provider. The name is resolved once, every address it gives is checked, and the call goes to those; redirects are not followed, and what the address answers is not shown, only its status.
- Only owners and maintainers see, add and delete them.

## Permissions

Every request, from the browser, from Git and from the API alike, is checked against the role of the person in the project: reporters read, developers and above write, maintainers and owners create repositories. Someone who is not a member gets *not found* for the project, its repositories and its Git addresses, so the names of your projects do not leak.

## How Hub runs Git

- No command goes through a shell. Each one is a list of arguments, so nothing in a file name or a branch name can become a command.
- Branch names, tags and commit ids from an address are checked before Git sees them: no spaces, no `..`, no `@{`, no leading dash, none of the characters Git gives a meaning to.
- Paths are checked too: no `..`, no `.git` folder, no backslash, no empty part. Git then takes them literally, not as patterns.
- A repository is found on disk through a random key stored in the database, never through a name typed by a person.

## The web editor

A commit from the browser moves its branch only if the branch still points at the commit the editor was opened on. A push that arrived in the meantime is never overwritten. The commit carries the name and the email address of the account that made it.

## Pipelines

A pipeline runs the code of a repository on your server. That is what it is for, and it is the part of Hub to think about before turning it on: pipelines are off until you run `hub-admin pipelines enable`.

- **Who can run code.** Whoever can push to a repository can start a pipeline with any command in it: developers, maintainers and owners. Reporters cannot.
- **Where it runs.** Each job runs in a Docker container that is thrown away when the job ends. Nothing of the server is mounted in it, no directory and never the Docker socket; it has no Linux capabilities and cannot gain privileges; its memory, processors and number of processes are limited; and it runs as an ordinary user, not as root.
- **What a job can reach.** The network: it needs it for Composer and npm. So a job can also reach whatever the server itself can reach, such as a database that listens on every address without a password. A container is a strong fence, not a second machine: on a server that holds other things you care about, weigh it.
- **Who talks to Docker.** Only the runner, a service of its own. The web application, the part of Hub that faces the internet, does not have the right to.
- **What a job knows.** The files of the commit, the variables listed in [Pipelines](pipelines.md#what-a-step-finds), and the secrets its file asks for. Nothing of Hub's own environment: not its key, not its database.
- **Secrets.** Stored encrypted with the key of the application, never sent to a browser, replaced in the logs. A person who can push can still write a step that reveals one: the replacement in the logs is a courtesy, and the roles of the project are the wall.
- **Logs.** Everybody in the project can read them. What a step prints, the project sees.

## Packages

The [registry](packages.md) is where code that nobody in your team wrote enters your projects. What Hub does about it, and what it does not:

- **Nothing is served without a token**, and a private package only to the members of its project. Somebody who is not a member gets the same answer as for a name that does not exist.
- **Private names never leave.** A name that is a private package, or that is on the reserved list, is never looked up on a public registry, and `npm audit` is passed on without it. Publishing a public package under one of your names does nothing to your projects.
- **One way in.** The metadata Hub serves for a public package points at Hub alone, without the address of its source repository, so a version Hub refuses cannot be fetched around it.
- **What is served is what was checked.** An archive is stored with its SHA-256 the first time it is installed, and that file is the one served from then on. npm archives are compared with the checksum of the registry before they are stored. A release that changes upstream afterwards is flagged, not followed.
- **New releases wait**, three days unless you change it; versions with a known advisory of high severity, and the ones Packagist removed as malware, are refused; every archive is read by the [scanner](packages.md#the-scan) before it is served.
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
| Who added a webhook or a deploy token | The database | It is deleted, or the account is |
| Membership and role in each project | The database | The account is deleted |
| Name and email address in commits | The repositories | For as long as the history exists |
| Who started a pipeline, and the author of its commit | The database | The repository is deleted |

A person deletes their own account under **Settings › Profile**. Their memberships and tokens go with it. Their commits stay as they are, as in every Git history.

An audit log with a retention period, exports for access requests and erasure are on the [roadmap](roadmap.md). They do not exist yet.

## Known gaps

- **Registration is open unless you close it.** The installer closes it (accounts are then made with `hub-admin user`) and your own computer leaves it open. A Hub that is open and reachable by strangers lets them create accounts and fill the disk: see [Production](production.md#who-can-register).
- **No second factor**, no passkeys, no single sign-on.
- **Access tokens are not limited to a project.** A token can do with Git and with the package registry everything its owner can, and with the API too if it was made for it. Deploy tokens are limited to one repository, and do not read packages: a token that only reads packages, for a server or a pipeline, does not exist yet.
- **No protected branches.** A developer can push or commit to any branch, `main` included, and can force-push.
- **No audit log.** Outside the package registry, which keeps its own history, Hub does not record who read or changed what, beyond the Git history itself. That includes who set or deleted a secret, a webhook or a deploy token: only the last change is kept.
- **Pipelines share the server with Hub.** There are no runners on other machines yet, and the caches of Composer and npm are shared by the repositories of a project.
- **No screen for members.** Roles are given from the command line: see [Projects and roles](../README.md#adding-people).

## Reporting a vulnerability

Please do not open a public issue for a vulnerability. Write to the author first, through [web.ap.it](https://web.ap.it).
