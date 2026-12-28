# Security

What Hub protects today, how, and what it does not protect yet. The last section is the list of known gaps: read it before real code goes on an installation.

## Your code stays on your server

Repositories are bare Git repositories in a directory you choose, and everything else is one database. Hub sends nothing anywhere: no telemetry, no update check, no font or script loaded from somebody else's server. The only outgoing traffic is the email of a password reset, through the mailer you configure.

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
- Tokens work for Git only. They do not sign in to the web interface.
- The list of your tokens says when each one was last used.

## Permissions

Every request, from the browser and from Git alike, is checked against the role of the person in the project: reporters read, developers and above write, maintainers and owners create repositories. Someone who is not a member gets *not found* for the project, its repositories and its Git addresses, so the names of your projects do not leak.

## How Hub runs Git

- No command goes through a shell. Each one is a list of arguments, so nothing in a file name or a branch name can become a command.
- Branch names, tags and commit ids from an address are checked before Git sees them: no spaces, no `..`, no `@{`, no leading dash, none of the characters Git gives a meaning to.
- Paths are checked too: no `..`, no `.git` folder, no backslash, no empty part. Git then takes them literally, not as patterns.
- A repository is found on disk through a random key stored in the database, never through a name typed by a person.

## The web editor

A commit from the browser moves its branch only if the branch still points at the commit the editor was opened on. A push that arrived in the meantime is never overwritten. The commit carries the name and the email address of the account that made it.

## Personal data and the GDPR

Hub is software you run: you are the controller of the data in it, and Hub adds no vendor of its own. The data goes to nobody but the server you chose. What it holds about a person:

| Data | Where | Until |
| --- | --- | --- |
| Name, email address, password hash | The database | The account is deleted |
| Sessions, with IP address and browser | The database | They expire, or the person signs out |
| Access tokens: name, hash, last use | The database | Revoked, or the account is deleted |
| Membership and role in each project | The database | The account is deleted |
| Name and email address in commits | The repositories | For as long as the history exists |

A person deletes their own account under **Settings › Profile**. Their memberships and tokens go with it. Their commits stay as they are, as in every Git history.

An audit log with a retention period, exports for access requests and erasure are on the [roadmap](roadmap.md). They do not exist yet.

## Known gaps

- **Registration is open unless you close it.** The installer closes it (accounts are then made with `hub-admin user`) and your own computer leaves it open. A Hub that is open and reachable by strangers lets them create accounts and fill the disk: see [Production](production.md#who-can-register).
- **No second factor**, no passkeys, no single sign-on.
- **Tokens are not scoped.** A token can do with Git everything its owner can.
- **No protected branches.** A developer can push or commit to any branch, `main` included, and can force-push.
- **No audit log.** Hub does not record who read or changed what, beyond the Git history itself.
- **No screen for members.** Roles are given from the command line: see [Projects and roles](../README.md#adding-people).

## Reporting a vulnerability

Please do not open a public issue for a vulnerability. Write to the author first, through [web.ap.it](https://web.ap.it).
