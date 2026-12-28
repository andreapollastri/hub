#!/usr/bin/env bash
#
# The updates, the backups and the restores of hub-admin, end to end, in a sandbox: a local Git repository stands in for GitHub, a
# directory stands in for /, and the commands that belong to a server (runuser, systemctl, nginx,
# composer, npm, curl…) are stubs that write down what they were asked. Git, PHP and bash are real.
#
#   bash tests/installer/hub-admin.test.sh       (also run by  php artisan test)
#
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ADMIN=$HERE/../../installer/hub-admin
BOX=$(mktemp -d "${TMPDIR:-/tmp}/hub-admin-test.XXXXXX")
REMOTE=$BOX/remote
APP=$BOX/opt/hub/app
DATA=$BOX/var/lib/hub
trap 'rm -rf "$BOX"' EXIT
PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')

fail() {
    printf '\033[31mFAIL\033[0m %s\n--- calls\n' "$*"
    cat "$BOX/calls.log" 2>/dev/null || true
    echo "--- output"; cat "$BOX/output" 2>/dev/null || true
    echo "--- state"; cat "$BOX/var/lib/hub-update/state.json" 2>/dev/null || true
    exit 1
}
ok() { printf '\033[32mok\033[0m   %s\n' "$*"; }
same() { [ "$1" = "$2" ] || fail "$3: «$1», not «$2»"; }
hub_admin() { HUB_ADMIN_SANDBOX=$BOX bash "$BOX/usr/local/bin/hub-admin" "$@" >"$BOX/output" 2>&1 </dev/null; }
state() { php -r '$s = json_decode(file_get_contents($argv[1]), true)[$argv[2]] ?? null; echo is_string($s) ? $s : json_encode($s);' "$BOX/var/lib/hub-update/state.json" "$1"; }
conf() { sed -n "s/^$1=//p" "$BOX/etc/hub/hub.conf"; }
called() { grep -q -- "$1" "$BOX/calls.log"; }
installed() { cat "$APP/build-id"; }
# the application is whole: the code, its dependencies and its interface are of the same build, and it is open
whole() {
    same "$(installed)" "$1" "the code"
    same "$(cat "$APP/vendor/autoload.php")" "vendor of $1" "vendor"
    same "$(cat "$APP/public/build/manifest.json")" "interface of $1" "public/build"
    same "$(cat "$BOX/etc/hub/built" 2>/dev/null)" "$(git -C "$APP" rev-parse HEAD)" "the build on record"
    [ ! -e "$APP/storage/framework/down" ] || fail "Hub was left in maintenance mode"
    [ -z "$(find "$APP" "$DATA" -name '*.old' -o -name '.before-update*')" ] || fail "something of the update was left behind"
}

# ------------------------------------------------------------------- stubs ---

mkdir -p "$BOX/bin" "$BOX/etc/cron.d" "$BOX/etc/logrotate.d" "$BOX/etc/sudoers.d" "$BOX/etc/hub" "$BOX/usr/local/bin" "$BOX/run" \
    "$BOX/etc/nginx/sites-available" "$BOX/etc/nginx/sites-enabled" "$BOX/etc/nginx/snippets" "$BOX/etc/php/$PHP_VERSION/fpm/pool.d" \
    "$BOX/etc/systemd/system" "$BOX/var/log" "$BOX/var/cache" "$BOX/var/backups/hub" "$DATA/repositories" "$BOX/opt/hub"
# a stub finds the sandbox from its own path: what runs as the Hub user gets no environment
stub() { printf '#!/usr/bin/env bash\nBOX=$(cd "$(dirname "$0")/.." && pwd)\n%s\n' "$2" >"$BOX/bin/$1"; chmod +x "$BOX/bin/$1"; }
# shellcheck disable=SC2016
{
    stub runuser 'while [ "$1" != -- ]; do shift; done; shift; exec "$@"'
    stub install 'args=(); while [ $# -gt 0 ]; do case "$1" in -o|-g) shift 2 ;; *) args+=("$1"); shift ;; esac; done; exec /usr/bin/install "${args[@]}"'
    stub systemctl 'echo "systemctl $*" >>"$BOX/calls.log"'
    stub systemd-run 'echo "systemd-run $*" >>"$BOX/calls.log"'
    stub nginx 'exit 0'
    stub "php-fpm$PHP_VERSION" 'exit 0'
    stub visudo 'exit 0'
    stub sleep 'exit 0'
    stub sqlite3 'db=$1; if [ "$1" = -readonly ]; then db=$2; fi; to=${*: -1}; to=${to#*[[:space:]]?}; cp "$db" "${to%?}"'
    # the build of the application on disk may be one that does not answer
    stub curl '[ ! -e "$BOX/opt/hub/app/does-not-answer" ]'
    stub composer 'echo "composer $1 $(cat build-id)" >>"$BOX/calls.log"; [ ! -e composer-fails ] || { echo "could not resolve packagist.org"; exit 1; }
        mkdir -p vendor; printf "vendor of %s" "$(cat build-id)" >vendor/autoload.php'
    stub npm 'echo "npm $*" >>"$BOX/calls.log"; if [ "$1" = run ]; then mkdir -p public/build; printf "interface of %s" "$(cat build-id)" >public/build/manifest.json; fi'
}

# ------------------------------------------------------------------ remote ---

git init -q -b main "$REMOTE"
git -C "$REMOTE" config user.email test@example.com
git -C "$REMOTE" config user.name Test
mkdir -p "$REMOTE/installer" "$REMOTE/public" "$REMOTE/bootstrap/cache" "$REMOTE/storage/framework"
cp -R "$HERE/../../installer/templates" "$REMOTE/installer/templates"
cp "$ADMIN" "$REMOTE/installer/hub-admin"
touch "$REMOTE/public/.keep" "$REMOTE/bootstrap/cache/.keep" "$REMOTE/storage/framework/.keep"
printf '/vendor\n/public/build\n.env\n/storage/framework/down\n' >"$REMOTE/.gitignore"
# an application whose database is a line per migration, and whose migrations can fail half way
cat >"$REMOTE/artisan" <<'ARTISAN'
<?php
$box = dirname(__DIR__, 3);
$build = trim(file_get_contents(__DIR__.'/build-id'));
file_put_contents("$box/calls.log", 'artisan '.implode(' ', array_slice($argv, 1))." [$build]\n", FILE_APPEND);
$down = __DIR__.'/storage/framework/down';
match ($argv[1]) {
    'down' => touch($down),
    'up' => is_file($down) && unlink($down),
    'migrate' => file_put_contents("$box/var/lib/hub/database.sqlite", "migrated by $build\n", FILE_APPEND),
    default => null,
};
// a backup that comes from somewhere else
if ($argv[1] === 'hub:backup-fetch' && ! in_array('--look', $argv, true)) {
    is_file("$box/download-fails") && exit(1);
    file_put_contents("$argv[2]/database.sqlite", "from far away\n");
    file_put_contents("$argv[2]/env", "APP_KEY=base64:old=\nMAIL_FROM_NAME=\"Hub & Co\"\n");
    touch("$argv[2]/packages-are-partial");
    mkdir("$argv[2]/repositories/theirs", 0777, true);
    mkdir("$argv[2]/packages/npm/private", 0777, true);
}
if ($argv[1] === 'migrate' && is_file(__DIR__.'/kill-me')) {
    posix_kill(posix_getppid(), SIGKILL);
    exec('kill -KILL $(cat '.escapeshellarg("$box/pid").')');
}
exit(is_file(__DIR__."/fails-at-$argv[1]") ? 1 : 0);
ARTISAN

commit() { # commit NAME [FILE] — a new build of Hub; FILE makes it misbehave
    echo "$1" >"$REMOTE/build-id"
    rm -f "$REMOTE"/fails-at-* "$REMOTE/does-not-answer" "$REMOTE/composer-fails" "$REMOTE/kill-me"
    if [ -n "${2:-}" ]; then touch "$REMOTE/$2"; fi
    git -C "$REMOTE" add -A
    git -C "$REMOTE" commit -q -m "$1"
}
release() { echo "${1#v}" >"$REMOTE/VERSION"; commit "$1" "${2:-}"; git -C "$REMOTE" tag "$1"; }

# ----------------------------------------------- a server from before the channels ---

commit first
git clone -q "file://$REMOTE" "$APP"
printf 'APP_KEY=base64:x\nHUB_PACKAGES_PATH=/x\n' >"$APP/.env"
mkdir -p "$APP/vendor" "$APP/public/build"
printf 'vendor of first' >"$APP/vendor/autoload.php"
printf 'interface of first' >"$APP/public/build/manifest.json"
git -C "$APP" rev-parse HEAD >"$BOX/etc/hub/built"
echo "the data" >"$DATA/database.sqlite"
cp "$ADMIN" "$BOX/usr/local/bin/hub-admin"
cat >"$BOX/etc/hub/hub.conf" <<CONF
DOMAIN=hub.example.com
APP_URL=http://hub.example.com
APP_DIR=$APP
DATA_DIR=$DATA
BACKUP_DIR=$BOX/var/backups/hub
HUB_REPO=file://$REMOTE
BRANCH=main
HTTP_ONLY=1
CONF

commit second
hub_admin update || fail "the update of a server from before the channels"
whole second
same "$(conf UPDATE_CHANNEL)" stable "the channel it lands on"
same "$(conf AUTO_UPDATE)" 1 "automatic updates"
same "$(state status)" ok "the status"
same "$(state waiting_reason)" no-release "the reason nothing newer is there"
ls "$BOX"/var/backups/hub/hub-*.tar.gz >/dev/null 2>&1 || fail "no backup was made"
grep -q '^23 4 \* \* \* root /usr/local/bin/hub-admin update --auto ' "$BOX/etc/cron.d/hub" || fail "the nightly update is not in cron"
grep -q 'update start --force' "$BOX/etc/sudoers.d/hub-web" || fail "the page cannot ask for an update"
called 'systemctl enable hub-worker' && called 'systemctl restart hub-worker' || fail "the worker was not started"
grep -q "^ExecStart=/usr/bin/php $APP/artisan hub:worker$" "$BOX/etc/systemd/system/hub-worker.service" || fail "the unit of the worker"
grep -q "^HUB_PIPELINES_PATH=$DATA/pipelines$" "$APP/.env" || fail "where the pipelines leave their files"
ok "a server from before the channels takes main one last time, then follows the releases"

# ------------------------------------------------------------------ stable ---

commit third
hub_admin update --auto || fail "the nightly update without a release"
whole second
same "$(state status)" up-to-date "the status"
ok "stable: with no release yet, a commit on main is left alone"

: >"$BOX/calls.log"
hub_admin update --force || fail "--force without a release"
whole second
called 'composer install second' || fail "--force did not build again"
ok "--force builds and installs the installed build again"

release 1.0.0
git -C "$REMOTE" tag 9.9.9-beta.1
hub_admin update check || fail "check"
same "$(state target)/$(state update_available)/$(state latest)" "1.0.0/true/1.0.0" "what check found"
whole second
ok "check finds the release, ignores a pre-release and installs nothing"

hub_admin update auto off
: >"$BOX/calls.log"
hub_admin update --auto || fail "the nightly run with automatic updates off"
whole second
same "$(conf AUTO_UPDATE)/$(state auto)" "0/false" "automatic updates"
! called composer || fail "it built something"
hub_admin update auto on
ok "with automatic updates off the night only looks"

: >"$BOX/calls.log"
hub_admin update --auto || fail "the nightly update to a release"
whole 1.0.0
same "$(state status)/$(state current)/$(state previous)/$(state version)/$(state automatic)" "ok/1.0.0/main-$(git -C "$REMOTE" rev-parse --short=7 HEAD~2)/1.0.0/true" "the state"
same "$(grep -E '^artisan (down|migrate|up)' "$BOX/calls.log" | cut -d' ' -f2 | tr '\n' ' ')" "down migrate up " "the order"
grep -q 'The one of tonight' "$BOX/output" || fail "the nightly update did not use the backup of the night"
ok "the nightly update installs the release"

echo 1.0.0 >"$REMOTE/VERSION"
commit mislabelled
git -C "$REMOTE" tag v1.1.0
if hub_admin update; then fail "a release with the wrong VERSION was installed"; fi
whole 1.0.0
same "$(state status)" failed "the status"
git -C "$REMOTE" tag -d v1.1.0 >/dev/null
ok "a tag that does not match its VERSION is refused"

# -------------------------------------------------------------------- beta ---

commit fourth
hub_admin update channel beta || fail "switching to beta"
same "$(conf UPDATE_CHANNEL)/$(state channel)/$(state target)" "beta/beta/main-$(git -C "$REMOTE" rev-parse --short=7 HEAD)" "the beta channel"
hub_admin update || fail "the update on beta"
whole fourth
hub_admin update channel stable || fail "switching back to stable"
same "$(state waiting_reason)/$(state update_available)" "behind/false" "back on stable"
hub_admin update || fail "an update with nothing to do"
whole fourth
hub_admin update --force || fail "--force on a build newer than the release"
whole fourth
release v1.2.0
hub_admin update || fail "the release that contains it"
whole v1.2.0
same "$(state current)" v1.2.0 "the build"
ok "beta follows main; back on stable, Hub never goes backwards and waits for a release that contains its build"

# -------------------------------------------------------- when things go wrong ---

data=$(cat "$DATA/database.sqlite")
back() { # back WHAT — everything is as it was
    whole v1.2.0
    same "$(cat "$DATA/database.sqlite")" "$data" "the database after $1"
    same "$(state status)/$(state current)/$(state update_available)" "failed/v1.2.0/true" "the state after $1"
    ok "$1: the previous version and its database are back"
}
i=3
for step in package:discover migrate optimize up; do
    release "1.$i.0" "fails-at-$step"
    if hub_admin update --auto; then fail "an update that fails at $step succeeded"; fi
    # an update that fails with "up" leaves nothing else to try: the old "up" works
    back "a failure at artisan $step"
    i=$((i + 1))
done
release "1.$i.0" does-not-answer
if hub_admin update --auto; then fail "an update to a Hub that does not answer succeeded"; fi
back "a new version that does not answer"
i=$((i + 1))

: >"$BOX/calls.log"
release "1.$i.0" composer-fails
if hub_admin update --auto; then fail "an update with a failed build succeeded"; fi
whole v1.2.0
same "$(state status)" failed "the status"
! called 'artisan down' || fail "a failed build put Hub in maintenance mode"
grep -q 'could not resolve packagist.org' "$BOX/var/lib/hub-update/state.json" || fail "the log does not say why"
ok "a build that fails touches nothing, and the log says why"
i=$((i + 1))

# the machine goes down in the middle of the migrations: nobody is there to put things back
release "1.$i.0" kill-me
( HUB_ADMIN_SANDBOX=$BOX exec bash -c 'echo $$ >"$0/pid"; exec bash "$0/usr/local/bin/hub-admin" update --auto' "$BOX" ) >"$BOX/output" 2>&1 </dev/null || true
[ -e "$APP/storage/framework/down" ] || fail "the update was not cut short"
[ ! -e "$BOX/etc/hub/built" ] || fail "a build that is not whole is on record"
i=$((i + 1))
release "1.$i.0"
hub_admin update --auto || fail "the update after one that was cut short"
whole "1.$i.0"
ok "an update cut short by a reboot is made good by the next one"

git -C "$REMOTE" tag -l | xargs git -C "$REMOTE" tag -d >/dev/null
git -C "$REMOTE" checkout -q --orphan other
rm -f "$REMOTE/VERSION"      # and with no number of its own in it, which is no reason to refuse it
commit 3.0.0
git -C "$REMOTE" tag 3.0.0
if ! hub_admin update; then fail "a release with another history"; fi
whole "1.$i.0"
same "$(state waiting_reason)" diverged "the reason"
hub_admin update --force || fail "--force onto another history"
whole 3.0.0
ok "a release with another history is installed only with --force"

mv "$REMOTE" "$REMOTE.gone"
if hub_admin update; then fail "an update without the repository"; fi
whole 3.0.0
same "$(state waiting_reason)/$(state status)" "unreachable/failed" "the state"
mv "$REMOTE.gone" "$REMOTE"
ok "a repository that does not answer changes nothing"

# ----------------------------------------------------------- from the browser ---

: >"$BOX/calls.log"
hub_admin update start --force || fail "start"
called 'systemd-run .*hub-admin update --force' || fail "start did not start a unit of its own"
same "$(state status)" running "the status"
( flock 9; HUB_ADMIN_SANDBOX=$BOX bash "$BOX/usr/local/bin/hub-admin" update start >"$BOX/output" 2>&1 && exit 1; exit 0 ) 9>"$BOX/run/hub-admin.lock" || fail "a second update started next to the first"
if hub_admin update channel nightly; then fail "an unknown channel"; fi
if hub_admin update --frce; then fail "an unknown option"; fi
ok "the page starts one update at a time"

# ----------------------------------------------------------------- backups ---

: >"$BOX/calls.log"
rm -f "$BOX"/var/backups/hub/*
hub_admin backup --nightly || fail "the backup of the night"
ls "$BOX"/var/backups/hub/hub-*.tar.gz >/dev/null 2>&1 || fail "no archive was made"
called 'artisan hub:backup --night' || fail "nothing was sent elsewhere"
grep -q 'hub-admin backup --nightly ' "$BOX/etc/cron.d/hub" || fail "the nightly backup is not in cron"
ok "the night makes an archive here and sends a backup elsewhere"

hub_admin backup start || fail "the backup of the page"
called 'systemd-run .*hub-admin backup queued' || fail "start did not start a unit of its own"
grep -q '/usr/local/bin/hub-admin backup start' "$BOX/etc/sudoers.d/hub-web" || fail "the page cannot ask for a backup"
hub_admin backup queued || fail "what the page asked for"
called 'artisan hub:backup --queued' || fail "the queue was left alone"
if ( flock 9; HUB_ADMIN_SANDBOX=$BOX bash "$BOX/usr/local/bin/hub-admin" backup offsite >"$BOX/output" 2>&1 ) 9>"$BOX/run/hub-admin.lock"; then fail "a backup ran beside an update"; fi
if hub_admin backup offsit; then fail "an unknown kind of backup"; fi
ok "the page asks for a backup, and none runs beside an update"

mkdir -p "$DATA/repositories/ours" "$DATA/packages/npm/mirrored"
echo '{}' >"$BOX/sheet.json"
data=$(cat "$DATA/database.sqlite")
left() { [ -z "$(find "$DATA" -name '.restore*')" ] || fail "something of the restore was left behind"; }
if hub_admin restore offsite "$BOX/sheet.json"; then fail "a restore that nobody confirmed"; fi
same "$(cat "$DATA/database.sqlite")" "$data" "the database"
left
touch "$BOX/download-fails"
if hub_admin restore offsite "$BOX/sheet.json" --yes; then fail "a restore without its files"; fi
rm "$BOX/download-fails"
same "$(cat "$DATA/database.sqlite")" "$data" "the database"
whole 3.0.0
left
: >"$BOX/calls.log"
hub_admin restore offsite "$BOX/sheet.json" --snapshot 20261228-031700 --yes || fail "the restore from elsewhere"
called 'artisan hub:backup-fetch .*/data --snapshot=20261228-031700 --sheet=.*sheet.json --look' || fail "the options were lost"
whole 3.0.0
same "$(head -n 1 "$DATA/database.sqlite")" "from far away" "the database"
if [ ! -d "$DATA/repositories/theirs" ] || [ -d "$DATA/repositories/ours" ]; then fail "the repositories are not the ones of the backup"; fi
if [ ! -d "$DATA/packages/npm/private" ] || [ ! -d "$DATA/packages/npm/mirrored" ]; then fail "the packages"; fi
grep -qx 'APP_KEY=base64:old=' "$APP/.env" && grep -qx 'MAIL_FROM_NAME="Hub & Co"' "$APP/.env" && grep -q '^HUB_PACKAGES_PATH=' "$APP/.env" || fail "the settings: $(cat "$APP/.env")"
grep -q '^APP_KEY=base64:x$' "$BOX/var/backups/hub/env-before-restore" || fail "the settings of before were lost"
same "$(grep -E '^artisan (down|migrate|optimize|up)' "$BOX/calls.log" | cut -d' ' -f2 | tr '\n' ' ')" "down migrate optimize up " "the order"
left
ok "a restore from elsewhere puts back the data and the key, and keeps what the server had aside"

archive=$(ls "$BOX"/var/backups/hub/hub-*.tar.gz | tail -n 1)
hub_admin restore "$archive" --yes || fail "the restore of an archive"
same "$(head -n 1 "$DATA/database.sqlite")" "$(printf '%s' "$data" | head -n 1)" "the database"
if [ ! -d "$DATA/repositories/ours" ] || [ ! -d "$DATA/packages/npm/mirrored" ]; then fail "the archive did not come back"; fi
left
ok "and an archive of this server puts all of that back"

printf '\033[32mhub-admin does what it says.\033[0m\n'
