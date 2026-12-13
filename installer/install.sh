#!/usr/bin/env bash
#
# Hub — installer for a fresh Ubuntu 24.04 / 26.04 LTS server.
#
#   wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/platform/installer/install.sh | sudo bash
#
# What it does, in order:
#   1. asks for the domain and shows the DNS record to create (one A record, for the domain itself)
#   2. checks that the domain resolves to this server
#   3. asks for the first account (name, e-mail); the password is generated, or typed,
#      and shown in the summary, before anything is installed, and again at the end
#   4. asks whether anyone who reaches the site may register (no, unless you say yes)
#   5. installs Hub with what it needs: nginx and a Let's Encrypt certificate (certbot), PHP,
#      Git, Composer and Node (to build the interface), in /opt/hub; the data (database and
#      repositories) is in /var/lib/hub, and a backup of both is made every night
#
# Run it again on an installed server and it updates Hub instead (hub-admin update).
# Every prompt reads from the terminal, so piping the script into bash is fine. To run it with
# no one at the terminal, give the answers in the environment:
#
#   HUB_DOMAIN=hub.example.com HUB_ADMIN_NAME="Ada" HUB_ADMIN_EMAIL=ada@example.com \
#   HUB_ADMIN_PASSWORD=...  (empty: generated)  HUB_REGISTRATION=no  HUB_ASSUME_YES=1
#
# Also: HUB_SKIP_DNS_CHECK=1 · HUB_HTTP_ONLY=1 (plain HTTP: no certificate, for a proxy in front of Hub)
#       HUB_ACME_EMAIL=you@example.com (told to Let's Encrypt, for expiry notices; none is sent by default)
#       HUB_REPO / HUB_BRANCH (default: this repository, branch platform)
#
set -Eeuo pipefail

LOG=/var/log/hub-install.log
trap 'printf "\n\033[1;31mERROR: the installer stopped at %s:%s\n  command: %s\n  apt, Composer and npm wrote to %s; its last lines may say why.\n  Fix the cause and run the installer again: it picks up where things are.\033[0m\n" "${BASH_SOURCE[0]##*/}" "$LINENO" "$BASH_COMMAND" "$LOG" >&2' ERR

HUB_REPO=${HUB_REPO:-https://github.com/andreapollastri/hub.git}
HUB_BRANCH=${HUB_BRANCH:-platform}
HUB_HOME=/opt/hub
APP_DIR=$HUB_HOME/app
DATA_DIR=/var/lib/hub
ETC_DIR=/etc/hub

# ---------------------------------------------------------------- helpers ---

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
note() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33m    ! %s\033[0m\n' "$*"; }
die()  { printf '\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

HAVE_TTY=0
if (exec < /dev/tty) 2>/dev/null; then HAVE_TTY=1; fi

ask() { # ask VAR "Question" [default]; a VAR already set (from the environment) is not asked
    local var=$1 q=$2 def=${3:-} ans
    [ -n "${!var:-}" ] && return 0
    [ "$HAVE_TTY" = 1 ] || die "no terminal to ask '$q': give it in the environment (see the top of this script)"
    if [ -n "$def" ]; then printf '%s [%s]: ' "$q" "$def"; else printf '%s: ' "$q"; fi
    read -r ans < /dev/tty || true
    printf -v "$var" '%s' "${ans:-$def}"
}

ask_secret() { # ask_secret VAR "Question"
    local var=$1 q=$2 ans
    printf '%s: ' "$q"
    read -rs ans < /dev/tty || true
    printf '\n'
    printf -v "$var" '%s' "$ans"
}

confirm_no() { # confirm_no "Question" -> 0 yes; Enter alone is no
    local ans
    printf '%s [y/N]: ' "$1"
    read -r ans < /dev/tty || true
    [[ "$ans" =~ ^[Yy] ]]
}

confirm() { # confirm "Question" -> 0 yes; Enter alone is yes
    local ans
    printf '%s [Y/n]: ' "$1"
    read -r ans < /dev/tty || true
    [[ -z "$ans" || "$ans" =~ ^[Yy] ]]
}

# twenty letters and digits: easy to copy, nothing a terminal or a keyboard layout mangles
generate_password() { local p; p=$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9'); printf '%s' "${p:0:20}"; }

banner() { # banner LINE… — black on yellow, every line as wide as the longest
    local l w=0
    for l in "$@"; do if [ "${#l}" -gt "$w" ]; then w=${#l}; fi; done
    printf '\n'
    printf '    \033[1;30;43m  %-*s  \033[0m\n' "$w" ""
    for l in "$@"; do printf '    \033[1;30;43m  %-*s  \033[0m\n' "$w" "$l"; done
    printf '    \033[1;30;43m  %-*s  \033[0m\n' "$w" ""
    printf '\n'
}

credentials_banner() {
    banner "SAVE THESE DETAILS NOW. The password is shown only here and at the end of the" \
        "installation: nobody can read it back later." \
        "" \
        "Address:    ${APP_URL}" \
        "Email:      ${ADMIN_EMAIL}" \
        "Password:   ${ADMIN_PASSWORD}" \
        "" \
        "Change it after the first sign-in, in Settings."
}

public_ip() {
    curl -4 -fsS --max-time 5 https://api.ipify.org 2>/dev/null \
        || curl -4 -fsS --max-time 5 https://ifconfig.me/ip 2>/dev/null \
        || hostname -I | awk '{print $1}'
}

resolve() { # resolve HOST -> first IPv4, through a public resolver (dig) or the system
    if command -v dig >/dev/null 2>&1; then
        dig +short +time=3 +tries=1 @1.1.1.1 A "$1" 2>/dev/null | grep -E '^[0-9.]+$' | head -n1
    else
        getent ahostsv4 "$1" 2>/dev/null | awk '{print $1; exit}'
    fi
}

apt_run() {
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a apt-get -y -q -o Dpkg::Options::=--force-confold "$@" >>"$LOG" 2>&1 && return 0
    warn "apt-get $* failed; the end of $LOG:"
    tail -n 25 "$LOG" | sed 's/^/      /' >&2
    return 1
}

# run COMMAND… as the Hub user
as_hub() { runuser -u hub -- env HOME="$DATA_DIR" COMPOSER_HOME="$DATA_DIR/.composer" "$@"; }

# replace or add KEY=VALUE in an env file
set_env() { # set_env FILE KEY VALUE
    local f=$1 k=$2 v=$3
    { grep -v -E "^#? *${k}=" "$f" || true; printf '%s=%s\n' "$k" "$v"; } > "$f.new"
    cat "$f.new" > "$f"; rm -f "$f.new"
}

render() { # render TEMPLATE DEST KEY=VALUE…  (__KEY__ → value)
    local tpl=$1 dest=$2 out kv; shift 2
    out=$(cat "$tpl")
    for kv in "$@"; do out=${out//"__${kv%%=*}__"/"${kv#*=}"}; done
    printf '%s\n' "$out" > "$dest"
}

# ---------------------------------------------------------------- checks -----

[ "$(id -u)" -eq 0 ] || die "run the installer as root: ... | sudo bash"
: >>"$LOG"; chmod 600 "$LOG"

# shellcheck disable=SC1091
. /etc/os-release 2>/dev/null || true
if [ "${ID:-}" != ubuntu ] || [[ ! "${VERSION_ID:-}" =~ ^(24\.04|26\.04)$ ]]; then
    [ "${HUB_FORCE:-}" = 1 ] || die "Hub's installer is for Ubuntu 24.04 or 26.04 (this is ${PRETTY_NAME:-unknown}). HUB_FORCE=1 tries anyway."
fi
case "$(uname -m)" in x86_64|aarch64) ;; *) die "only amd64 and arm64 servers are supported" ;; esac

# An installed Hub: update it
if [ -r "$ETC_DIR/hub.conf" ]; then
    say "Hub is installed on this server: updating it"
    exec /usr/local/bin/hub-admin update
fi

# ---------------------------------------------------------------- wizard -----

say "1/4 · The domain"
note "Hub answers on one address: a web page, and the address Git clones from."
DOMAIN=${HUB_DOMAIN:-}
while :; do
    ask DOMAIN "Domain (for example hub.example.com)"
    DOMAIN=${DOMAIN,,}
    [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]] && break
    warn "that does not look like a domain"
    [ -n "${HUB_DOMAIN:-}" ] && die "HUB_DOMAIN is not a domain"
    DOMAIN=""
done

SERVER_IP=$(public_ip)
say "2/4 · DNS"
if [ "${HUB_SKIP_DNS_CHECK:-}" = 1 ]; then
    note "DNS check skipped (HUB_SKIP_DNS_CHECK=1)."
else
    note "Create this record at your DNS provider, then come back here:"
    printf '\n      \033[1m%s    A    %s\033[0m\n\n' "$DOMAIN" "$SERVER_IP"
    while :; do
        if [ "$HAVE_TTY" = 1 ]; then
            printf 'Press Enter to check the DNS, or type  s  to skip the check: '
            read -r ans < /dev/tty || true
            if [ "${ans:-}" = s ]; then warn "skipping the DNS check: the certificate will fail until $DOMAIN points here"; break; fi
        fi
        got=$(resolve "$DOMAIN" || true)
        if [ "$got" = "$SERVER_IP" ]; then note "✓ $DOMAIN resolves to $SERVER_IP"; break; fi
        warn "not yet: $DOMAIN → ${got:-nothing} (expected $SERVER_IP). DNS can take a few minutes."
        [ "$HAVE_TTY" = 1 ] || die "the domain does not point here (HUB_SKIP_DNS_CHECK=1 skips this check)"
    done
fi

say "3/4 · The first account"
note "The first person who signs in. Accounts are all equal for now: what a person can do is set by their role in each project."
ADMIN_NAME=${HUB_ADMIN_NAME:-}
ask ADMIN_NAME "Name"
ADMIN_EMAIL=${HUB_ADMIN_EMAIL:-}
while :; do
    ask ADMIN_EMAIL "Email"
    ADMIN_EMAIL=${ADMIN_EMAIL,,}
    [[ "$ADMIN_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[a-z]{2,}$ ]] && break
    warn "that does not look like an email"
    [ -n "${HUB_ADMIN_EMAIL:-}" ] && die "HUB_ADMIN_EMAIL is not an email"
    ADMIN_EMAIL=""
done
ADMIN_PASSWORD=${HUB_ADMIN_PASSWORD:-}
if [ -z "$ADMIN_PASSWORD" ] && [ "$HAVE_TTY" = 1 ] && [ -z "${HUB_ASSUME_YES:-}" ]; then
    while :; do
        ask_secret ADMIN_PASSWORD "Password (at least 8 characters; Enter alone generates one)"
        [ -z "$ADMIN_PASSWORD" ] && break
        if [ "${#ADMIN_PASSWORD}" -lt 8 ]; then warn "at least 8 characters"; continue; fi
        again=""
        ask_secret again "Again"
        [ "$ADMIN_PASSWORD" = "$again" ] && break
        warn "the two passwords differ"
    done
fi
if [ -z "$ADMIN_PASSWORD" ]; then
    ADMIN_PASSWORD=$(generate_password)
    note "The password is generated: the summary below shows it, save it."
fi
[ "${#ADMIN_PASSWORD}" -ge 8 ] || die "the password needs at least 8 characters"

say "4/4 · Who can register"
note "With registration closed (the default), accounts are created by you:  hub-admin user"
note "Open, anyone who reaches the site can create an account, see no project, and fill your disk."
REGISTRATION=${HUB_REGISTRATION:-}
if [ -z "$REGISTRATION" ]; then
    if [ "$HAVE_TTY" = 1 ] && confirm_no "Let anyone who reaches the site register?"; then REGISTRATION=yes; else REGISTRATION=no; fi
fi
case "${REGISTRATION,,}" in yes|true|1) REGISTRATION=true ;; *) REGISTRATION=false ;; esac
# the answer is kept in .env; the variable itself must not reach the artisan commands that run below
unset HUB_REGISTRATION

if [ "${HUB_HTTP_ONLY:-}" = 1 ]; then
    APP_URL="http://$DOMAIN"
else
    APP_URL="https://$DOMAIN"
fi

printf '\n'
note "Domain:        $DOMAIN  (server $SERVER_IP)"
note "Address:       $APP_URL"
note "First account: $ADMIN_NAME <$ADMIN_EMAIL>"
note "Registration:  $([ "$REGISTRATION" = true ] && echo 'open to anyone' || echo 'closed; accounts are made with hub-admin user')"
note "Hub:           branch $HUB_BRANCH of $HUB_REPO"
credentials_banner
if [ "$HAVE_TTY" = 1 ] && [ -z "${HUB_ASSUME_YES:-}" ]; then
    confirm "Saved them? Install now?" || die "aborted"
fi

# ---------------------------------------------------------------- install ----

say "Packages"
note "The details go to $LOG."
apt_run update
apt_run install ca-certificates curl gnupg git unzip openssl sqlite3 cron nginx certbot python3-certbot-nginx \
    php-cli php-fpm php-sqlite3 php-mbstring php-xml php-curl php-zip php-bcmath php-intl composer

PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
note "PHP $PHP_VERSION, $(git --version | cut -d' ' -f3 | sed 's/^/Git /')"

# Node builds the interface; Vite needs 20 or newer, which 24.04 does not ship
node_major() { command -v node >/dev/null 2>&1 && node -p 'process.versions.node.split(".")[0]' 2>/dev/null || echo 0; }
if [ "$(node_major)" -lt 20 ]; then
    note "Installing Node.js 22 (from NodeSource)…"
    curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >>"$LOG" 2>&1
    apt_run install nodejs
fi

# Building the interface wants about 1.5 GB: a small server gets some swap
mem_mb=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo)
swap_mb=$(awk '/^SwapTotal:/ {print int($2/1024)}' /proc/meminfo)
if [ $((mem_mb + swap_mb)) -lt 2500 ] && [ ! -e /swapfile ] && [ "${HUB_NO_SWAP:-}" != 1 ]; then
    note "Only ${mem_mb} MB of memory: adding a 2 GB swap file for the build"
    fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile \
        && { grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab; } \
        || warn "could not create the swap file; the build may run out of memory"
fi

say "Hub"
getent group hub >/dev/null || groupadd --system hub
id hub >/dev/null 2>&1 || useradd --system --gid hub --home-dir "$DATA_DIR" --shell /usr/sbin/nologin hub
mkdir -p "$HUB_HOME" "$DATA_DIR/repositories" "$ETC_DIR"
chown hub:hub "$HUB_HOME" "$DATA_DIR" "$DATA_DIR/repositories"
chmod 755 "$HUB_HOME"; chmod 750 "$DATA_DIR"

if [ -d "$APP_DIR/.git" ]; then
    note "$APP_DIR is there from an earlier run: bringing it up to date"
    as_hub git -C "$APP_DIR" fetch -q --depth 1 origin "$HUB_BRANCH" && as_hub git -C "$APP_DIR" reset -q --hard FETCH_HEAD \
        || die "could not update $APP_DIR from branch $HUB_BRANCH of $HUB_REPO"
else
    rm -rf "$APP_DIR"
    as_hub git clone -q -c advice.detachedHead=false --depth 1 --branch "$HUB_BRANCH" "$HUB_REPO" "$APP_DIR" 2>>"$LOG" \
        || die "could not clone branch $HUB_BRANCH of $HUB_REPO"
fi

ENV_FILE=$APP_DIR/.env
if [ ! -f "$ENV_FILE" ]; then
    cp "$APP_DIR/.env.example" "$ENV_FILE"
    set_env "$ENV_FILE" APP_ENV production
    set_env "$ENV_FILE" APP_DEBUG false
    set_env "$ENV_FILE" LOG_LEVEL warning
    set_env "$ENV_FILE" DB_CONNECTION sqlite
    set_env "$ENV_FILE" DB_DATABASE "$DATA_DIR/database.sqlite"
    set_env "$ENV_FILE" HUB_REPOSITORIES_PATH "$DATA_DIR/repositories"
fi
# the answers of the wizard win on a second run too
set_env "$ENV_FILE" APP_URL "$APP_URL"
set_env "$ENV_FILE" HUB_REGISTRATION "$REGISTRATION"
set_env "$ENV_FILE" SESSION_SECURE_COOKIE "$([ "${HUB_HTTP_ONLY:-}" = 1 ] && echo false || echo true)"
chown hub:hub "$ENV_FILE"; chmod 640 "$ENV_FILE"
[ -f "$DATA_DIR/database.sqlite" ] || as_hub touch "$DATA_DIR/database.sqlite"
chmod 640 "$DATA_DIR/database.sqlite"

say "Web server"
INSTALLER=$APP_DIR/installer
render "$INSTALLER/templates/fpm-pool.conf.tpl" "/etc/php/$PHP_VERSION/fpm/pool.d/hub.conf" DATA_DIR="$DATA_DIR"
# a server without IPv6 (some have it switched off) cannot listen on [::]
LISTEN6="    listen [::]:80;"
[ -e /proc/net/if_inet6 ] || LISTEN6="    # no IPv6 on this server"
render "$INSTALLER/templates/nginx-site.conf.tpl" /etc/nginx/sites-available/hub DOMAIN="$DOMAIN" APP_DIR="$APP_DIR" LISTEN6="$LISTEN6"
ln -sfn /etc/nginx/sites-available/hub /etc/nginx/sites-enabled/hub
# nginx's own welcome site would answer for every other name: take it away, as the package suggests
if [ -L /etc/nginx/sites-enabled/default ] && [ "$(readlink /etc/nginx/sites-enabled/default)" = /etc/nginx/sites-available/default ]; then
    rm -f /etc/nginx/sites-enabled/default
fi
nginx -t >>"$LOG" 2>&1 || die "the nginx configuration is not valid: see $LOG"
"php-fpm$PHP_VERSION" -t >>"$LOG" 2>&1 || die "the PHP-FPM configuration is not valid: see $LOG"

# Written last, so a run that stops half way is not taken for an installation
install -m 0755 "$INSTALLER/hub-admin" /usr/local/bin/hub-admin
cat > "$ETC_DIR/hub.conf.new" <<CONF
# Hub — written by the installer, read by hub-admin.
DOMAIN=$DOMAIN
APP_URL=$APP_URL
APP_DIR=$APP_DIR
DATA_DIR=$DATA_DIR
HUB_REPO=$HUB_REPO
BRANCH=$HUB_BRANCH
PHP_VERSION=$PHP_VERSION
BACKUP_KEEP=7
CONF

say "Building the interface (a few minutes)"
# hub-admin reads its settings from the file: put it in place, and take it away again if the build fails
mv "$ETC_DIR/hub.conf.new" "$ETC_DIR/hub.conf"
trap 'rm -f "$ETC_DIR/hub.conf"; printf "\n\033[1;31mERROR: the installer stopped at line %s (%s).\n  The details are in %s and /var/log/hub-update.log. Fix the cause and run the installer again.\033[0m\n" "$LINENO" "$BASH_COMMAND" "$LOG" >&2' ERR
/usr/local/bin/hub-admin update --first

say "The first account"
if printf '%s' "$ADMIN_PASSWORD" | /usr/local/bin/hub-admin artisan hub:make-user --name="$ADMIN_NAME" --email="$ADMIN_EMAIL" --password-stdin; then
    :
else
    warn "the account was not created (the address may be taken already); create one with:  hub-admin user"
fi

say "Services"
cat > /etc/cron.d/hub <<CRON
# Hub: a backup of the database and the repositories every night (kept in /var/backups/hub)
17 3 * * * root /usr/local/bin/hub-admin backup --quiet
CRON
chmod 644 /etc/cron.d/hub
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
    ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    note "the firewall lets ports 80 and 443 in"
fi
systemctl enable "php$PHP_VERSION-fpm" nginx >/dev/null 2>&1
systemctl restart "php$PHP_VERSION-fpm"
systemctl restart nginx

CERTIFICATE=ok
if [ "${HUB_HTTP_ONLY:-}" != 1 ]; then
    note "Asking Let's Encrypt for a certificate for $DOMAIN…"
    # certbot adds the HTTPS server to the nginx site, sends HTTP to it, and renews by itself (certbot.timer)
    acme_email=(--register-unsafely-without-email)
    [ -n "${HUB_ACME_EMAIL:-}" ] && acme_email=(--email "$HUB_ACME_EMAIL")
    if certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos "${acme_email[@]}" --redirect >>"$LOG" 2>&1; then
        note "✓ certificate issued; it renews by itself"
    else
        CERTIFICATE=failed
        warn "no certificate: is $DOMAIN pointing to $SERVER_IP, with ports 80 and 443 open? The end of $LOG says why."
        warn "Until it is there Hub works on plain HTTP: do not sign in or use a token over it. Then:  certbot --nginx -d $DOMAIN"
    fi
fi

note "Waiting for $APP_URL…"
UP=0
for _ in $(seq 1 10); do
    if curl -fsS --max-time 10 "$APP_URL/up" >/dev/null 2>&1; then UP=1; break; fi
    sleep 3
done
if [ "$UP" = 1 ]; then
    note "✓ Hub answers on $APP_URL"
elif [ "$CERTIFICATE" = ok ]; then
    warn "Hub does not answer on $APP_URL yet. Look at  /var/log/nginx/error.log  and  journalctl -u php$PHP_VERSION-fpm -n 50"
fi

# ---------------------------------------------------------------- done -------

printf '\n\033[1;32m  Hub is installed.\033[0m\n'
credentials_banner
note "Next: sign in, create a project and a repository, then make a token in Settings › Access tokens."
note "Clone with that token as the password:  git clone $APP_URL/git/<project>/<repository>.git"
note "Look after it with  hub-admin:  update · backup · user · password EMAIL · status"
note "Backups are made every night in /var/backups/hub. Copy them off this server: Hub does not yet."
note "Mail (password resets) is off: set MAIL_* in $ENV_FILE, then  hub-admin artisan optimize"
printf '\n'
