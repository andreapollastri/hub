# Backups

Two backups are made every night at 03:17: one stays on this server, for an update or a command that went wrong, and one goes to another place, for the day this server is gone. The second starts when you add a destination under **Backups**, in the browser.

| What went wrong | What brings it back |
| --- | --- |
| A bad push, a deleted branch, a repository that is gone | [One repository](#bringing-back-a-repository), from the browser, as it was on the day you choose |
| A command or an update that damaged the data | The [archive on this server](#on-this-server) |
| The whole server | [Everything](#bringing-back-everything), with one command on a new one |

## On this server

An archive in `/var/backups/hub` holds a consistent copy of the database, the whole directory of the repositories and the one of the [packages](packages.md). The last seven are kept (`BACKUP_KEEP` in `/etc/hub/hub.conf`), so they take seven times that space. `sudo hub-admin backup` makes one when you want. To restore one:

```sh
sudo hub-admin restore /var/backups/hub/hub-20261213-031700.tar.gz
```

It asks first, backs up what is there now, puts Hub in maintenance mode, replaces the database and the repositories with the ones of the archive, and migrates the database in case the archive comes from an older Hub.

A push that arrives while an archive is being made can be incomplete in that copy. The nightly time is chosen for it; run a manual backup when nobody pushes.

An archive does not hold the `.env` of the application, and so not its `APP_KEY`. If you take one to another server, copy that line too: without it the secrets of the pipelines and of the webhooks cannot be read. The backups to another place hold it.

## To S3 or SFTP

![The Backups page of Hub: a bucket and an SFTP server that work, how long backups are kept, and the history](img/shots/backups-1080.webp)

An administrator adds one or more destinations under **Backups**: a bucket of Amazon S3 or of any service that speaks its language (Backblaze B2, Cloudflare R2, Hetzner, MinIO…), or a directory of an SFTP server. For SFTP, Hub shows the public key to add to `~/.ssh/authorized_keys` over there, or signs in with a password. A destination is saved after Hub wrote a file there, read it back and deleted it. Give each Hub a bucket or a directory of its own: it refuses one that holds the backups of another.

**Then download the recovery sheet** and keep it somewhere that is not this server, in a password manager for example. The backups are encrypted, and the sheet has the only other copy of their key, with how to sign in at the destinations. The page reminds you until it is done, and again when a destination changes.

What is there:

| File | What it holds |
| --- | --- |
| `repositories/shop/api/….zip` | One repository: a [Git bundle](https://git-scm.com/docs/git-bundle) with its whole history, its settings, and what its branches pointed to |
| `packages/npm/@acme/ui/….zip` | One private package. Mirrored ones only if you ask for them: they can be downloaded again, as long as they are public |
| `snapshots/20261228-031700/hub.zip` | Hub itself, for each backup: `projects.json` with the projects, their members and roles and the zip of every repository; the database; the settings in `.env` that belong to Hub and not to the server |
| `snapshots/20261228-031700/manifest.json` | The list of the zips this backup is made of, with their checksums, signed |

A repository that did not change is not sent again: the new backup points to the zip that is there. So a backup of every night costs what changed that day, and each of them is whole. Hub keeps the last one of seven days, of four weeks and of twelve months, or as you set it on the page, and deletes a zip when no backup needs it any more.

Every zip is read back after it is sent and compared with the one that left. Once a week Hub also rehearses a restore: it opens the last backup, checks the database and rebuilds one repository, a different one each time. When something fails, a red mark appears beside **Backups** in the menu, and administrators get one e-mail if [mail](production.md#mail) is set up. A repository that cannot be read does not stop the others, and its last good zip stays.

The zips are encrypted with AES-256. Whoever can read the bucket still sees the names of the projects, of the repositories and of the private packages, how large they are and when they changed, and the address of Hub. The code, the people and the settings are in the zips.

| Command | What it does |
| --- | --- |
| `sudo hub-admin backup offsite` | Sends a backup to every destination now |
| `sudo hub-admin backup test` | Rehearses a restore now |

Making a backup needs free space for twice the largest repository. No update runs meanwhile: the one of the night waits for an hour, then for the next night.

## Bringing back a repository

Under **Backups**, open the destination and choose the day. The page lists every repository as it was then, with the zip that holds it.

![A backup opened from Hub: the day, and every repository in it with its zip, its size and a Restore button](img/shots/backup-1080.webp)

Press **Restore** beside the repository. It comes back in one of two ways:

- **as a new repository**, beside the one that is there. Nothing else changes: compare, take what you need, or carry on with it. This is also how a repository that was deleted comes back.
- **over the one that is there**: its branches and tags become what they were. The ones of now are kept in the repository itself, under `refs/hub/before-restore/`, so this too can be undone. No pipeline and no webhook starts.

![The restore of a repository: as a new repository in a project, or over the one that is there](img/shots/restore-1080.webp)

## Bringing back everything

On a new server, [install Hub](../README.md#on-a-server), copy the recovery sheet to it, and run:

```sh
sudo hub-admin restore offsite hub-recovery.json
```

It says which backup it found, the newest of all the destinations, and asks before it changes anything. Projects, people, roles, tokens, repositories, private packages and settings come back, with the `APP_KEY` that opens the secrets. The domain, the certificate and what belongs to the server stay the ones of the new one. Delete the sheet from the server afterwards. If the old server still runs, stop its backups first: two copies of the same Hub would write in the same place.

On the server that made the backups the sheet is not needed:

```sh
sudo hub-admin restore offsite --snapshot 20261228-031700
```

`--destination NAME` takes it from one destination instead of the best one. The Hub that is installed must be as new as the one that made the backup: if it is not, the command says so, and `hub-admin update` comes first.

## Opening a backup without Hub

The zips are ordinary ones. With the recovery key, dashes included, 7-Zip or Keka opens them, and Git reads the bundle:

```sh
7z x repositories/shop/api/20261228-031700-1a2b3c4d.zip
git clone repository.bundle api
```
