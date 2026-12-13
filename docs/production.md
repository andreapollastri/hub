# Production

Hub is a Laravel application and runs wherever one runs. It has two needs of its own: Git on the server, and a directory of repositories that must outlive every deploy.

## Checklist

- `APP_ENV=production`, `APP_DEBUG=false`, and `APP_URL` set to the public HTTPS address
- HTTPS, always: an access token travels with every Git request
- The dependencies and the interface, built for production:

```sh
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
```

- The user that runs PHP owns `storage/` and the directory of the repositories
- A mailer in `.env`, for password resets

## Web server

nginx with PHP-FPM, configured as for any Laravel application: the document root is `public/`, and every address goes to `index.php`. Git requests use the same entry point, so there is nothing to add for them besides the limits below.

## Large pushes

A push is one HTTP request whose body is the pack of the new objects, and a first push of an old repository can be hundreds of megabytes. Raise the limits that stand in its way:

```nginx
client_max_body_size 2g;
fastcgi_read_timeout 600s;
```

```ini
; php.ini
post_max_size = 2G
```

Hub streams the body to Git, so `memory_limit` does not need to grow with it.

## The directory of the repositories

By default the repositories are in `storage/app/repositories`, inside the application. Deploy tools that work with releases usually share `storage/` between them: check that yours does, or point `HUB_REPOSITORIES_PATH` at a directory outside the releases.

```dotenv
HUB_REPOSITORIES_PATH=/home/hub/repositories
```

A deploy that starts from an empty `storage/` would show every repository as missing. The data would still be on disk in the old release, but do not rely on finding it there.

## Backups

Two things hold everything: the database and the directory of the repositories. Back them up together.

```sh
sqlite3 database/database.sqlite ".backup '/var/backups/hub/database.sqlite'"
tar -czf /var/backups/hub/repositories.tar.gz -C storage/app repositories
```

The first line needs the `sqlite3` command-line tool, which makes a consistent copy of a database in use. A push that arrives while the archive is being made can be incomplete in that copy. Run the backup when nobody pushes, or take a snapshot of the filesystem.

To restore, put both back and run `php artisan migrate --force`. Encrypted backups to S3 and SFTP, made by Hub itself, are on the [roadmap](roadmap.md).

## Who can register

Registration is open: whoever reaches the sign-in page can create an account. A new account sees no project until someone adds it to one, but it can create projects of its own and fill your disk.

Until invitations exist, keep Hub on a private network or behind a VPN, or close the registration page at the web server once your team is in:

```nginx
location = /register { return 404; }
```

## Updating

```sh
git pull
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force
php artisan optimize
```

Back up first. Hub has no releases yet: the `platform` branch is the latest state of the work.
