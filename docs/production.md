# Production

Hub is a Laravel application and runs wherever one runs. On a fresh Ubuntu server the [installer](../README.md#on-a-server) sets it up; this page says what it put where, how to look after it, and what to do if you would rather set it up by hand.

## What the installer sets up

| What | Where |
| --- | --- |
| The application | `/opt/hub/app`, a checkout of the branch it installs. Its settings are in `/opt/hub/app/.env` |
| The database (SQLite) | `/var/lib/hub/database.sqlite` |
| The repositories | `/var/lib/hub/repositories` |
| Backups | `/var/backups/hub` |
| What `hub-admin` needs to know | `/etc/hub/hub.conf` |
| The web server | nginx, with the site `hub` and a Let's Encrypt certificate that certbot renews by itself |
| PHP | PHP-FPM, with a pool of its own that runs as the user `hub` |
| Logs | `/var/log/hub-install.log`, `/var/log/hub-update.log`, and those of nginx and PHP-FPM |

The code is in one place and the data in another on purpose: the application directory can be thrown away and fetched again, the data cannot.

## hub-admin

The installer leaves one command to look after Hub.

| Command | What it does |
| --- | --- |
| `sudo hub-admin update` | Backs up, fetches the newest build, rebuilds it and migrates the database |
| `sudo hub-admin backup` | The database and the repositories, in one archive |
| `sudo hub-admin user` | Creates an account: asks for a name, an e-mail and a password |
| `sudo hub-admin password EMAIL` | Sets a new password |
| `sudo hub-admin artisan …` | Runs `php artisan` as the Hub user |
| `sudo hub-admin status` | What is installed, and whether nginx and PHP-FPM run |

## Updating

```sh
sudo hub-admin update
```

Running the installer again does the same. Nothing updates by itself: you decide when. Hub has no releases yet, so the update fetches the newest commit of the branch it was installed from, and that is the latest state of the work. The update takes a backup first, rebuilds in place, and keeps the site in maintenance mode only while the database migrates. While the interface is being built, which takes a minute or two, a page can be served half-way between two builds.

## Backups

Every night at 03:17 a backup is made in `/var/backups/hub`, and the last seven are kept (`BACKUP_KEEP` in `/etc/hub/hub.conf`). An archive holds a consistent copy of the database and the whole directory of the repositories. `sudo hub-admin backup` makes one when you want.

They are on the same server as Hub, so they do not protect against losing the server: copy them somewhere else, with `rsync`, `rclone` or whatever you already use. Encrypted backups to S3 and SFTP, made by Hub itself, are on the [roadmap](roadmap.md).

A push that arrives while an archive is being made can be incomplete in that copy. The nightly time is chosen for it; run a manual backup when nobody pushes.

To restore, put both back:

```sh
sudo systemctl stop nginx
mkdir /tmp/restore && sudo tar -xzf /var/backups/hub/hub-20261213-031700.tar.gz -C /tmp/restore
sudo cp /tmp/restore/database.sqlite /var/lib/hub/database.sqlite
sudo rm -rf /var/lib/hub/repositories && sudo cp -a /tmp/restore/repositories /var/lib/hub/repositories
sudo chown -R hub:hub /var/lib/hub/repositories /var/lib/hub/database.sqlite
sudo hub-admin artisan migrate --force
sudo systemctl start nginx
```

## Who can register

The installer asks, and the answer is closed unless you say yes. Open, anyone who reaches the sign-in page can create an account. A new account sees no project until someone adds it to one, but it can create projects of its own and fill your disk.

With registration closed, you make the accounts:

```sh
sudo hub-admin user
```

and then add each person to their projects. There is no screen for it yet: [Adding people](../README.md#adding-people) shows how. To open or close registration later, set `HUB_REGISTRATION=true` or `false` in `/opt/hub/app/.env` and run `sudo hub-admin artisan optimize`. Until invitations exist, keep a Hub that is open on a private network or behind a VPN.

## Mail

Hub sends mail for password resets only, and the installer does not set a mailer: until you do, the messages go to the log. Put your SMTP server in `/opt/hub/app/.env` (`MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`), then run `sudo hub-admin artisan optimize`. Until then, `sudo hub-admin password EMAIL` sets a new password from the server.

## HTTPS

An access token travels with every Git request, so Hub is for HTTPS. The installer asks Let's Encrypt for a certificate for the domain, with no e-mail address unless you set `HUB_ACME_EMAIL`, and certbot renews it by itself. If the certificate could not be issued (the domain did not point to the server yet, or port 80 was closed), Hub works on plain HTTP until you run:

```sh
sudo certbot --nginx -d hub.example.com
```

Do not sign in, and do not use a token, until it is done. To run Hub behind a proxy or a load balancer that does the HTTPS, install with `HUB_HTTP_ONLY=1`.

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

### The web server: nginx

Use nginx with PHP-FPM, configured as for any Laravel application: the document root is `public/`, and every address goes to `index.php`. Git requests use the same entry point. There is one thing a push needs, and it is the reason the installer uses nginx.

Git sends a pack bigger than 1 MB with no length declared (`Transfer-Encoding: chunked`), and PHP-FPM needs a request whose length is known. nginx keeps the first megabyte in memory, the rest in a temporary file, and hands PHP a request of a known length. A web server that cannot do that either refuses the push or holds all of it in memory: Caddy 2.11 answers `411 Length Required` to such a push unless it buffers the whole body, which costs the size of the push in memory.

```nginx
client_max_body_size 2g;
client_body_buffer_size 1m;
fastcgi_read_timeout 600s;
```

```ini
; php.ini, or the pool
post_max_size = 2G
```

Hub streams the body to Git, so `memory_limit` does not need to grow with it. The temporary file is in `/var/lib/nginx/body`: that disk needs as much free space as the biggest push you expect.

### The directory of the repositories

By default the repositories are in `storage/app/repositories`, inside the application. Deploy tools that work with releases usually share `storage/` between them: check that yours does, or point `HUB_REPOSITORIES_PATH` at a directory outside the releases.

```dotenv
HUB_REPOSITORIES_PATH=/home/hub/repositories
```

A deploy that starts from an empty `storage/` would show every repository as missing. The data would still be on disk in the old release, but do not rely on finding it there.

### Backups, by hand

Two things hold everything: the database and the directory of the repositories. Back them up together.

```sh
sqlite3 database/database.sqlite ".backup '/var/backups/hub/database.sqlite'"
tar -czf /var/backups/hub/repositories.tar.gz -C storage/app repositories
```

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
