#!/usr/bin/env bash
#
# Hub — removes what installer/install.sh put on a server.
#
#   sudo hub-admin uninstall
#   (or: wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/main/installer/uninstall.sh | sudo bash)
#
# It says what it is about to do and asks you to type the domain before it does anything.
# Then it makes a last backup and removes Hub: the application, its nginx site and PHP-FPM
# pool, the nightly backup, hub-admin, the certificate, the database and the repositories.
# The backups in /var/backups/hub stay, the last one included: nothing is lost for good until
# you delete that directory yourself, and  hub-admin restore  on a new installation brings
# everything back.
#
#   --keep-data   leave the database and the repositories where they are, in /var/lib/hub:
#                 a new installation on this server finds them and uses them
#   --purge       delete the backups too, and make no last one: nothing of Hub is left
#   --yes         do not ask (also HUB_ASSUME_YES=1)
#
# What it leaves in every case: the packages the installer added (nginx, PHP, Git, Node,
# certbot…, and Docker if pipelines were turned on), because other things on the server may use
# them; the swap file; the firewall rules.
#
set -Eeuo pipefail
umask 022

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
note() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33m    ! %s\033[0m\n' "$*" >&2; }
die()  { printf '\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

KEEP_DATA=0
PURGE=0
YES=0
if [ "${HUB_ASSUME_YES:-}" = 1 ]; then YES=1; fi
for a in "$@"; do
    case "$a" in
        --keep-data) KEEP_DATA=1 ;;
        --purge)     PURGE=1 ;;
        --yes|-y)    YES=1 ;;
        -h|--help)   sed -n '2,/^set -E/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *)           die "unknown option: $a (see --help)" ;;
    esac
done
[ "$KEEP_DATA" = 1 ] && [ "$PURGE" = 1 ] && die "--keep-data and --purge cannot go together"
[ "$(id -u)" -eq 0 ] || die "run it as root: sudo hub-admin uninstall"

# The settings of the installation; of one that stopped half way, if that is all there is
CONF=""
for f in /etc/hub/hub.conf /etc/hub/hub.conf.new; do
    if [ -r "$f" ]; then CONF=$f; break; fi
done
DOMAIN=""
RESTORE_NGINX_DEFAULT=0
if [ -n "$CONF" ]; then
    # shellcheck disable=SC1090
    . "$CONF"
fi
# Fixed paths, whatever the file says: this script deletes them
APP_HOME=/opt/hub
DATA_DIR=/var/lib/hub
BACKUP_DIR=/var/backups/hub

found=0
for p in "$APP_HOME" "$DATA_DIR" /etc/hub /usr/local/bin/hub-admin /etc/nginx/sites-available/hub; do
    if [ -e "$p" ]; then found=1; fi
done
[ "$found" = 1 ] || die "there is no Hub on this server"

# ---------------------------------------------------------------- the plan ---

size() { du -sh "$1" 2>/dev/null | cut -f1; }
HAS_DATA=0
if [ -s "$DATA_DIR/database.sqlite" ]; then HAS_DATA=1; fi
HAS_CERT=0
if [ -n "$DOMAIN" ] && [ -d "/etc/letsencrypt/live/$DOMAIN" ]; then HAS_CERT=1; fi

say "Uninstall Hub${DOMAIN:+ ($DOMAIN)}"
note "Removed: the application in $APP_HOME, its nginx site and PHP-FPM pool, the nightly backup,"
note "         hub-admin$([ "$HAS_CERT" = 1 ] && echo ", the certificate of $DOMAIN")"
if [ "$KEEP_DATA" = 1 ]; then
    note "Kept:    the database and the repositories in $DATA_DIR ($(size "$DATA_DIR")), and the backups"
elif [ "$PURGE" = 1 ]; then
    note "Removed: the database and the repositories in $DATA_DIR ($(size "$DATA_DIR"))"
    note "Removed: every backup in $BACKUP_DIR ($(size "$BACKUP_DIR" || true))"
    warn "With --purge nothing is left: no repository, no account, no backup."
else
    note "Removed: the database and the repositories in $DATA_DIR ($(size "$DATA_DIR")), after a last backup"
    note "Kept:    the backups in $BACKUP_DIR, the last one included"
fi
note "Kept:    the packages (nginx, PHP, Git, Node, certbot), the swap file, the firewall rules"

if [ "$YES" != 1 ]; then
    (exec </dev/tty) 2>/dev/null || die "no terminal to ask for confirmation: pass --yes"
    word=${DOMAIN:-uninstall}
    printf '\nType  %s  to go on: ' "$word"
    ans=""
    read -r ans </dev/tty || true
    [ "$ans" = "$word" ] || die "nothing was removed"
fi

# ---------------------------------------------------------------- backup -----

LAST_BACKUP=""
if [ "$KEEP_DATA" = 0 ] && [ "$PURGE" = 0 ] && [ "$HAS_DATA" = 1 ]; then
    say "A last backup"
    # Without it the data would be gone: if it cannot be made, stop here
    [ -x /usr/local/bin/hub-admin ] && [ -n "$CONF" ] \
        || die "hub-admin is missing, so no backup can be made. Copy $DATA_DIR yourself, then run this again with --purge or --keep-data"
    HUB_CONF="$CONF" /usr/local/bin/hub-admin backup \
        || die "the backup failed: nothing was removed"
    # shellcheck disable=SC2012
    LAST_BACKUP=$(ls -1t "$BACKUP_DIR"/hub-*.tar.gz 2>/dev/null | head -n1 || true)
    [ -n "$LAST_BACKUP" ] && tar -tzf "$LAST_BACKUP" database.sqlite >/dev/null 2>&1 \
        || die "the backup cannot be read back: nothing was removed"
fi

# ---------------------------------------------------------------- remove -----

say "Removing Hub"
rm -f /etc/cron.d/hub /etc/logrotate.d/hub /etc/sudoers.d/hub-web

# the web server: the site, and the default one of nginx if the installer took it away
rm -f /etc/nginx/sites-enabled/hub /etc/nginx/sites-available/hub /etc/nginx/sites-available/hub.previous \
    /etc/nginx/snippets/hub-app.conf /etc/nginx/snippets/hub-app.conf.previous
if [ "$RESTORE_NGINX_DEFAULT" = 1 ] && [ -f /etc/nginx/sites-available/default ] && [ ! -e /etc/nginx/sites-enabled/default ]; then
    ln -s /etc/nginx/sites-available/default /etc/nginx/sites-enabled/default
fi
if command -v nginx >/dev/null 2>&1; then
    if nginx -t >/dev/null 2>&1; then
        systemctl reload nginx 2>/dev/null || true
    else
        warn "nginx does not accept its configuration now: look at  nginx -t"
    fi
fi
note "the nginx site"

# Git over SSH: sshd and sudo forget about it, and the user of the addresses goes with it
rm -f /etc/ssh/sshd_config.d/60-hub.conf /etc/sudoers.d/hub-ssh
rm -rf /usr/local/lib/hub
if systemctl is-active --quiet ssh 2>/dev/null; then systemctl reload ssh 2>/dev/null || true; fi
ssh_user=$(getent passwd | awk -F: '$5 == "Hub, Git over SSH" {print $1; exit}')
if [ -n "$ssh_user" ]; then
    userdel "$ssh_user" 2>/dev/null || warn "the user  $ssh_user  could not be removed: userdel $ssh_user"
    note "Git over SSH, with the user  $ssh_user"
fi

for pool in /etc/php/*/fpm/pool.d/hub.conf; do
    [ -e "$pool" ] || continue
    version=$(printf '%s' "$pool" | cut -d/ -f4)
    rm -f "$pool" "$pool.previous"
    systemctl reload-or-restart "php$version-fpm" 2>/dev/null || true
done
note "the PHP-FPM pool"

if [ -f /etc/systemd/system/hub-worker.service ]; then
    systemctl disable --now hub-worker >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/hub-worker.service
    systemctl daemon-reload 2>/dev/null || true
    note "the worker"
fi

# the runner of the pipelines, and what they left in Docker. Docker itself stays, like the other packages
if [ -f /etc/systemd/system/hub-runner.service ]; then
    systemctl disable --now hub-runner >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/hub-runner.service
    systemctl daemon-reload 2>/dev/null || true
    note "the runner of the pipelines"
fi
if command -v docker >/dev/null 2>&1 && docker version >/dev/null 2>&1; then
    docker ps --all --quiet --filter label=hub.run 2>/dev/null | xargs -r docker rm --force --volumes >/dev/null 2>&1 || true
    docker network ls --quiet --filter label=hub.run 2>/dev/null | xargs -r docker network rm >/dev/null 2>&1 || true
    docker volume ls --quiet --filter label=hub.run 2>/dev/null | xargs -r docker volume rm >/dev/null 2>&1 || true
    docker volume ls --quiet --filter label=hub.cache 2>/dev/null | xargs -r docker volume rm >/dev/null 2>&1 || true
    docker image ls --format '{{.Repository}}:{{.Tag}}' 2>/dev/null | grep '^hub-runner:' | xargs -r docker image rm >/dev/null 2>&1 || true
    note "the containers, caches and images of the pipelines"
fi

if [ "$HAS_CERT" = 1 ] && command -v certbot >/dev/null 2>&1; then
    if certbot delete --cert-name "$DOMAIN" --non-interactive >/dev/null 2>&1; then
        note "the certificate of $DOMAIN"
    else
        warn "the certificate of $DOMAIN could not be removed: certbot delete --cert-name $DOMAIN"
    fi
fi
rm -rf /var/www/hub-acme

rm -rf "$APP_HOME" /var/cache/hub /var/lib/hub-update /etc/hub /run/hub-admin.lock
rm -f /usr/local/bin/hub-admin /usr/local/bin/hub-admin.new
rm -f /var/log/hub-install.log* /var/log/hub-admin.log* /var/log/hub-update.log* /var/log/hub-backup.log* /var/log/hub-packages.log*
note "the application, hub-admin, the settings and the logs"

if [ "$KEEP_DATA" = 1 ]; then
    note "(the database and the repositories stay in $DATA_DIR, with the user  hub  that owns them)"
else
    pkill -u hub 2>/dev/null || true
    rm -rf "$DATA_DIR"
    if id hub >/dev/null 2>&1; then userdel hub 2>/dev/null || warn "the user  hub  could not be removed: userdel hub"; fi
    if getent group hub >/dev/null; then groupdel hub 2>/dev/null || true; fi
    note "the database, the repositories and the user  hub"
fi

if [ "$PURGE" = 1 ]; then
    rm -rf "$BACKUP_DIR"
    note "the backups"
fi

# ---------------------------------------------------------------- done -------

printf '\n\033[1;32m  Hub is removed from this server.\033[0m\n\n'
if [ "$KEEP_DATA" = 1 ]; then
    note "The data is in $DATA_DIR. Install Hub again on this server and it uses it:"
    note "the accounts, the projects, the repositories and the tokens are the same."
elif [ "$PURGE" = 0 ] && [ -d "$BACKUP_DIR" ]; then
    if [ -n "$LAST_BACKUP" ]; then note "The last backup: $LAST_BACKUP ($(size "$LAST_BACKUP"))"; fi
    note "The backups are in $BACKUP_DIR. To bring them back, on this server or another:"
    note "install Hub, then  sudo hub-admin restore FILE"
    note "To delete them too:  sudo rm -rf $BACKUP_DIR"
fi
if [ -f /etc/nginx/snippets/hub-local.conf ]; then note "Your own /etc/nginx/snippets/hub-local.conf is left where it is."; fi
printf '\n'
