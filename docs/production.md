# Production

Hub is a Laravel application and runs wherever one runs. On a fresh Ubuntu server the [installer](../README.md#on-a-server) sets it up; this page says what it put where, how to look after it, and what to do if you would rather set it up by hand.

## What the installer sets up

| What | Where |
| --- | --- |
| The application | `/opt/hub/app`, a checkout of the branch it installs. Its settings are in `/opt/hub/app/.env` |
| The database (SQLite) | `/var/lib/hub/database.sqlite` |
| The repositories | `/var/lib/hub/repositories` |
| The packages: mirrored documents and archives, private npm packages | `/var/lib/hub/packages` |
| Backups | `/var/backups/hub` |
| Git over SSH | `/etc/ssh/sshd_config.d/60-hub.conf`, `/usr/local/lib/hub`, `/etc/sudoers.d/hub-ssh` and the user `git` |
| What `hub-admin` needs to know | `/etc/hub/hub.conf` |
| The web server | nginx: the site `hub`, whose rules are in `/etc/nginx/snippets/hub-app.conf` |
| The certificate | Let's Encrypt, asked for by certbot, which renews it by itself and reloads nginx |
| PHP | PHP-FPM, with a pool of its own that runs as the user `hub` |
| Caches of Composer and npm | `/var/cache/hub` |
| Logs | `/var/log/hub-install.log`, `/var/log/hub-admin.log`, `/var/log/hub-backup.log`, `/var/log/hub-update.log`, `/var/log/hub-packages.log`, and those of nginx and PHP-FPM. Hub's own log is in `/opt/hub/app/storage/logs`, one file a day |

The code is in one place and the data in another on purpose: the application directory can be thrown away and fetched again, the data cannot.

## hub-admin

The installer leaves one command to look after Hub.

| Command | What it does |
| --- | --- |
| `sudo hub-admin update` | Installs the newest Hub now, or puts the previous one back if it does not work. [More below](#updating) |
| `sudo hub-admin backup` | The database, the repositories and the packages, in one archive |
| `sudo hub-admin backup offsite` | The same, encrypted, to the [S3 and SFTP destinations](#to-s3-or-sftp). `backup test` rehearses a restore |
| `sudo hub-admin restore FILE` | Puts back the database, the repositories and the packages of a backup |
| `sudo hub-admin restore offsite` | Puts back [everything](#bringing-back-everything) from S3 or SFTP, on this server or on a new one |
| `sudo hub-admin user` | Creates an account: asks for a name, an e-mail and a password |
| `sudo hub-admin password EMAIL` | Sets a new password and signs the account out everywhere |
| `sudo hub-admin reset-two-factor EMAIL` | Takes the second factor and the passkeys off an account, for somebody who lost their phone and their recovery codes |
| `sudo hub-admin audit` | The [security log](security.md#the-security-log) of the last week. `--days`, `--person`, `--project` and `--action` choose, `--json` is for another program |
| `sudo hub-admin certificate` | Asks Let's Encrypt for the certificate, once the DNS is right |
| `sudo hub-admin ssh enable` | Turns [Git over SSH](#git-over-ssh) on. `disable` turns it off, `status` says how it is |
| `sudo hub-admin configure` | Writes the nginx and PHP-FPM configuration again and reloads them |
| `sudo hub-admin pipelines enable` | Installs Docker, starts the runner and turns [pipelines](#pipelines) on. `disable` turns them off, `build` builds an image, `status` says how they are |
| `sudo hub-admin artisan …` | Runs `php artisan` as the Hub user, with the settings of `.env` and nothing of your shell |
| `sudo hub-admin status` | What is installed, whether it answers, until when the certificate is good |
| `sudo hub-admin uninstall` | Removes Hub from the server, after a last backup |

Run `php artisan` through `hub-admin artisan`, not as root in the application directory: files that root creates there are files Hub cannot write afterwards.

## Updating

Hub updates itself every night at 04:23, after the nightly backup, when there is something newer to install. An administrator follows it under **Updates**, where the same buttons start an update now. From a shell:

| Command | What it does |
| --- | --- |
| `sudo hub-admin update` | Installs the newest build of the channel now |
| `sudo hub-admin update --force` | Builds and installs it again even when it is the one that runs, which also repairs an installation somebody changed by hand |
| `sudo hub-admin update check` | Says what there is, and installs nothing |
| `sudo hub-admin update channel stable` or `beta` | Chooses the builds to follow |
| `sudo hub-admin update auto off` or `on` | The update of every night. Off, Hub still looks, and the page says what it found |
| `sudo hub-admin update status` | The last check and the last update with its log, as JSON |

### The two channels

- **stable**, the default, follows the releases: the tags such as `1.2.3` or `v1.2.3`. A tag with something after the numbers, such as `1.3.0-rc.1`, is not one of them.
- **beta** follows the head of the `main` branch: every commit, the night after it lands and before it is part of a release.

An update never goes backwards: a build is installed only if it contains the commit that runs. Back on stable after beta, Hub keeps its build until a release contains it. `--force` does not change that. It does install a release whose history does not contain the installed commit, which a normal update refuses.

What each release brings is in the [changelog](../CHANGELOG.md), which the page links too. The version that runs is under the name of Hub, at the top of the menu.

A server installed before the channels existed takes `main` one last time with its next `hub-admin update`, then follows stable, with the update of every night on. A repository without releases, such as a fork, works too: on stable, Hub is installed from its `main` branch and stays on that commit until there is one.

### What an update does

It makes a backup first (the one of 03:17 will do for the update of the same night). Then the new version is built aside, in `/opt/hub/next`, while the one that is installed keeps answering. If the build fails, because a download did not come or the server ran out of memory, nothing has changed. Only when the build is done does Hub go into maintenance mode, for the seconds it takes to put the new code in place, migrate the database, write the configuration of nginx and PHP-FPM again and reload them. A clone or a push that is running at that moment is cut off and has to be repeated. The runner of the pipelines starts again with the new code: a pipeline that is running is stopped and marked as failed, to be run again.

Before Hub opens again, the new version has to answer its health check. If it does not, or if any step of the switch fails, the previous version comes back with its database as it was, and the page and `hub-admin update status` say what went wrong. An update cut short by a restart of the server is made good by the next one.

What happens during the night is in `/var/log/hub-update.log`.

### What the page can ask of the server

The web server runs as `hub`, which is not an administrator of the machine. `/etc/sudoers.d/hub-web` lets it run eight commands as root, written out word for word: the check, the update with and without `--force`, the two channels, automatic updates on and off, and the start of the [backups](#to-s3-or-sftp) somebody asked for. What root then installs comes from a copy of the Hub repository that belongs to root, in `/var/lib/hub-update`, and not from files the web server could have changed. To do without, delete the file: the page still shows everything, and only its buttons stop working until the next update writes it again.

## Backups

Two backups are made every night at 03:17: one stays on this server, for an update or a command that went wrong, and one goes to another place, for the day this server is gone. The second starts when you add a destination under **Backups**, in the browser.

### On this server

An archive in `/var/backups/hub` holds a consistent copy of the database, the whole directory of the repositories and the one of the [packages](packages.md). The last seven are kept (`BACKUP_KEEP` in `/etc/hub/hub.conf`), so they take seven times that space. `sudo hub-admin backup` makes one when you want. To restore one:

```sh
sudo hub-admin restore /var/backups/hub/hub-20261213-031700.tar.gz
```

It asks first, backs up what is there now, puts Hub in maintenance mode, replaces the database and the repositories with the ones of the archive, and migrates the database in case the archive comes from an older Hub.

A push that arrives while an archive is being made can be incomplete in that copy. The nightly time is chosen for it; run a manual backup when nobody pushes.

An archive does not hold the `.env` of the application, and so not its `APP_KEY`. If you take one to another server, copy that line too: without it the secrets of the pipelines and of the webhooks cannot be read. The backups to another place hold it.

### To S3 or SFTP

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

Every zip is read back after it is sent and compared with the one that left. Once a week Hub also rehearses a restore: it opens the last backup, checks the database and rebuilds one repository, a different one each time. When something fails, a red mark appears beside **Backups** in the menu, and administrators get one e-mail if [mail](#mail) is set up. A repository that cannot be read does not stop the others, and its last good zip stays.

The zips are encrypted with AES-256. Whoever can read the bucket still sees the names of the projects, of the repositories and of the private packages, how large they are and when they changed, and the address of Hub. The code, the people and the settings are in the zips.

| Command | What it does |
| --- | --- |
| `sudo hub-admin backup offsite` | Sends a backup to every destination now |
| `sudo hub-admin backup test` | Rehearses a restore now |

Making a backup needs free space for twice the largest repository. No update runs meanwhile: the one of the night waits for an hour, then for the next night.

### Bringing back a repository

Under **Backups**, open the destination, choose the day and press **Restore** beside the repository. It comes back in one of two ways:

- **as a new repository**, beside the one that is there. Nothing else changes: compare, take what you need, or carry on with it. This is also how a repository that was deleted comes back.
- **over the one that is there**: its branches and tags become what they were. The ones of now are kept in the repository itself, under `refs/hub/before-restore/`, so this too can be undone. No pipeline and no webhook starts.

### Bringing back everything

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

### Opening a backup without Hub

The zips are ordinary ones. With the recovery key, dashes included, 7-Zip or Keka opens them, and Git reads the bundle:

```sh
7z x repositories/shop/api/20261228-031700-1a2b3c4d.zip
git clone repository.bundle api
```

## Git over SSH

A new installation has it on, unless you set `HUB_SSH=no`. On a server that has had Hub for longer, turn it on when you want to:

```sh
sudo hub-admin ssh enable
```

It creates the user `git`, which owns nothing and has no password, and tells sshd to ask Hub about the keys of that user, in a file of its own. It checks the result before it reloads sshd, and puts everything back if sshd does not like it. Nothing changes for the other users of the server, and nothing in your way of signing in to it.

- **The port** is the one sshd listens on. If it is not 22, the addresses Hub shows have it in them.
- **A firewall** must let that port through, for the people who clone too.
- **`AllowUsers` or `AllowGroups`** in your sshd configuration keep everybody else out: add `git` to them. `hub-admin ssh enable` tells you when they are there.
- **Another host name for SSH**, when the domain of the web pages goes through a CDN: `HUB_SSH_HOST` in `.env`, then `sudo hub-admin artisan optimize`.

`sudo hub-admin ssh disable` takes the file away and leaves the keys in Hub.

## Packages

The [package registry](packages.md) needs nothing turned on: Composer and npm reach it at `/composer` and `/npm` of the address of Hub.

- **The night.** At 02:41 `hub-admin` runs `php artisan hub:packages-sync`: the news of every mirrored package, the advisories, the malware list of Packagist, and a scan of the latest release of the packages somebody installs. What it prints is in `/var/log/hub-packages.log`. A server that was installed before Hub had packages gets this job at its next `sudo hub-admin update`.
- **What the server must reach.** `repo.packagist.org`, `packagist.org` and `registry.npmjs.org`, and the code hosts the archives of Composer packages come from: `codeload.github.com` for nearly all of them, `gitlab.com` and `bitbucket.org` for a few. Hub connects only over HTTPS and only to public addresses.
- **The disk.** A mirrored package costs its document (kilobytes for most, a few megabytes compressed for the largest npm packages) and the archives of the versions that were installed. The archives are the larger part, and only the versions somebody installed are kept. `sudo hub-admin status` shows the size.
- **Administrators.** The first account can change the rules. `sudo hub-admin artisan hub:admin EMAIL` makes another account an administrator.

## Pipelines

Pipelines are off after the installation. They run the code of your repositories, so turning them on is a decision: [Security](security.md#pipelines) says what it means.

```sh
sudo hub-admin pipelines enable
```

It installs Docker if the server does not have it, turns pipelines on, starts the runner (the `hub-runner` service) and builds the image the jobs run in, which takes a few minutes. After that, a push that brings a `.hub.yml` runs: [Pipelines](pipelines.md) has the format.

| Command | What it does |
| --- | --- |
| `sudo hub-admin pipelines status` | Whether they are on, the runner, Docker, the images that are built |
| `sudo hub-admin pipelines build 8.3` | Builds the image of a PHP version now, instead of at its first pipeline |
| `sudo hub-admin pipelines disable` | Stops the runner and turns pipelines off. Docker, the images and the runs of the past stay |
| `journalctl -u hub-runner -n 50` | What the runner has been doing |

A job gets 2 GB of memory and 2 processors, and one run goes at a time. On a small server, lower `HUB_PIPELINES_MEMORY` and `HUB_PIPELINES_CPUS`, or give the server more: a job that runs out of memory is killed, and its step fails.

The runs and their logs are in the database, so they are in the backups, and so are the secrets, encrypted with the `APP_KEY` of `.env`. A restore on another server needs that key to read them. What Docker holds (images, caches) is not backed up: it is built again when needed.

## Who can register

The installer asks, and the answer is closed unless you say yes. Open, anyone who reaches the sign-in page can create an account. A new account sees no project until someone adds it to one, but it can create projects of its own and fill your disk.

With registration closed, you make the accounts:

```sh
sudo hub-admin user
```

and then add each person to their projects. There is no screen for it yet: [Adding people](../README.md#adding-people) shows how. To open or close registration later, set `HUB_REGISTRATION=true` or `false` in `/opt/hub/app/.env` and run `sudo hub-admin artisan optimize`. Until invitations exist, keep a Hub that is open on a private network or behind a VPN.

## Mail

Hub sends mail for password resets only, and the installer does not set a mailer: until you do, the messages go to the log. Put your SMTP server in `/opt/hub/app/.env` (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`), then run `sudo hub-admin artisan optimize`. Until then, `sudo hub-admin password EMAIL` sets a new password from the server. It also signs that account out everywhere; its access tokens and SSH keys keep working, so revoke them if they may be known to someone else, and it still asks for the second factor if there is one.

## HTTPS

A password travels with every sign-in and an access token with every Git request, so Hub is for HTTPS. The installer asks Let's Encrypt for a certificate for the domain, with no e-mail address unless you set `HUB_ACME_EMAIL`, and certbot renews it by itself.

If the certificate could not be issued (the domain did not point to the server yet, or port 80 was closed), the installation completes, but Hub answers nobody except the server itself and Let's Encrypt: nothing is served over plain HTTP while HTTPS is what was asked for. Fix the cause, then:

```sh
sudo hub-admin certificate
```

Two things Hub does not do yet:

- **Behind a proxy that does the HTTPS.** Hub does not read the headers such a proxy adds, so it would build `http://` addresses. `HUB_HTTP_ONLY=1` installs Hub on plain HTTP with no certificate, which is for a private network or a trial, not for this.
- **Behind a CDN that proxies the traffic**, such as Cloudflare with the orange cloud on. Those limit the size of a request, and a push is one request. Keep the DNS record as DNS only.

## Changing the nginx configuration

`/etc/nginx/sites-available/hub`, `/etc/nginx/snippets/hub-app.conf` and the PHP-FPM pool are written again at every update, so a change made there is lost. Put your own directives in `/etc/nginx/snippets/hub-local.conf`: it is included at the end of the rules and never touched. Then:

```sh
sudo hub-admin configure
```

checks the result with `nginx -t` before it reloads anything, and puts the previous files back if the check fails.

## Removing Hub

```sh
sudo hub-admin uninstall
```

It lists what it is about to remove and asks you to type the domain. Then it makes a last backup and removes the application, the nginx site, the PHP-FPM pool, the nightly backup, the certificate, `hub-admin`, the user `hub`, the database and the repositories. The backups in `/var/backups/hub` stay, the last one included: nothing is lost for good until you delete that directory.

| Option | What changes |
| --- | --- |
| `--keep-data` | The database and the repositories stay in `/var/lib/hub`. A new installation on the same server finds them and uses them; the first account you name then gets the password of that installation |
| `--purge` | The backups are deleted too, and no last one is made: nothing of Hub is left |
| `--yes` | It does not ask |

The packages the installer added (nginx, PHP, Git, Node, certbot), the swap file and the firewall rules are left in place. If the installation never finished, the same script removes what is there: `wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/main/installer/uninstall.sh | sudo bash`.

## By hand

Hub runs wherever a Laravel application does. It has two needs of its own: Git on the server, and a directory of repositories that must outlive every deploy.

- `APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL` set to the public HTTPS address
- The dependencies and the interface, built for production:

```sh
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
```

- The user that runs PHP owns `storage/` and the directory of the repositories, which you point `HUB_REPOSITORIES_PATH` at when it is outside the application
- A mailer in `.env`, for password resets
- For Git over SSH: OpenSSH on the server, and what `hub-admin ssh enable` writes. `installer/templates/sshd.conf.tpl` and `installer/ssh/` have the three small scripts and say what each one is for. Then `HUB_SSH=true`
- For the webhooks of a push over SSH: `php artisan queue:work --queue=webhooks --stop-when-empty`, which the script in `installer/ssh/run` starts after each push. The ones of a push over HTTPS need nothing
- For pipelines: Docker, `HUB_PIPELINES=true`, and a process that runs `php artisan queue:work --queue=pipelines --tries=1 --timeout=0` as a user that may talk to Docker, kept alive by systemd or Supervisor. Give that right to the runner alone, not to the user of the web application: `installer/templates/hub-runner.service.tpl` shows how.

### The web server: nginx

Use nginx with PHP-FPM. The document root is `public/`, and every address goes to `index.php`; Git requests use the same entry point. The configuration the installer writes is in `installer/templates/`, and it is the one to start from, because Hub differs from an ordinary Laravel application in two ways.

**Addresses that look like files.** The page of `app/Models/User.php` in a repository is `…/blob/main/app/Models/User.php`, and the one of `.env.example` is `…/blob/main/.env.example`. The nginx configuration most Laravel guides give sends every address that ends in `.php` to a file of that name (`location ~ \.php$`) and refuses every address with a name that starts with a dot (`location ~ /\.`). With those two rules no PHP file and no dot file of any repository can be opened. Run PHP for the front controller only, and refuse dot files at the top of `public/` only:

```nginx
location / {
    try_files $uri /index.php?$query_string;
}

location = /index.php {
    include fastcgi.conf;
    fastcgi_pass unix:/run/php/hub.sock;
    fastcgi_read_timeout 3600s;
}

location ~ ^/\.(?!well-known/) {
    return 404;
}
```

**Big requests with no length.** Git sends a pack bigger than 1 MB with no length declared (`Transfer-Encoding: chunked`), and PHP-FPM needs a request whose length is known. nginx keeps the first megabyte in memory, the rest in a temporary file, and hands PHP a request of a known length. A web server that cannot do that either refuses the push or holds all of it in memory: the Caddy we tried answered `411 Length Required` to such a push.

```nginx
client_max_body_size 2g;
client_body_buffer_size 1m;
```

```ini
; the PHP-FPM pool
php_admin_value[post_max_size] = 2G
request_terminate_timeout = 3600s
```

Hub streams the body to Git, so `memory_limit` does not need to grow with it. The temporary file is in `/var/lib/nginx/body`: that disk needs as much free space as the biggest push you expect. Hub gives a clone or a push an hour; the timeouts above match it.

**Files the web server must read.** nginx serves the built interface, `public/build`, itself. If the user that builds has a restrictive umask (077, 027) and is not the user nginx runs as, the pages come out blank: the files must be readable by nginx.

### The directory of the repositories

By default the repositories are in `storage/app/repositories`, inside the application. Deploy tools that work with releases usually share `storage/` between them: check that yours does, or point `HUB_REPOSITORIES_PATH` at a directory outside the releases.

```dotenv
HUB_REPOSITORIES_PATH=/home/hub/repositories
```

A deploy that starts from an empty `storage/` would show every repository as missing. The data would still be on disk in the old release, but do not rely on finding it there.

### Backups, by hand

Three things hold everything: the database, the directory of the repositories and the one of the packages. Back them up together.

```sh
sqlite3 database/database.sqlite ".backup '/var/backups/hub/database.sqlite'"
tar -czf /var/backups/hub/repositories.tar.gz -C storage/app repositories packages
```

Without `hub-admin` there is no nightly job either: run `php artisan hub:packages-sync` and `php artisan hub:backup --night` from cron once a day, as the user of PHP. The second one sends the [backups to S3 and SFTP](#to-s3-or-sftp), which work here too, except the restore of the whole Hub: that is a command of `hub-admin`.

The first line needs the `sqlite3` command-line tool, which makes a consistent copy of a database in use. To restore, put both back and run `php artisan migrate --force`.

### Updating, by hand

```sh
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
```

Back up first.
