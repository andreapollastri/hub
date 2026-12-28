#!/usr/bin/env bash
#
# Hub — installer for a fresh Ubuntu 24.04 / 26.04 LTS server.
#
#   wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/main/installer/install.sh | sudo bash
#
# What it does, in order:
#   1. asks for the domain and shows the DNS record to create (one A record, for the domain itself)
#   2. checks that the domain resolves to this server
#   3. asks for the first account (name, e-mail); the password is generated, or typed,
#      and shown in the summary, before anything is installed, and again at the end
#   4. asks whether anyone who reaches the site may register (no, unless you say yes)
#   5. installs Hub with what it needs: nginx, a Let's Encrypt certificate (certbot), PHP, Git,
#      Composer and Node (to build the interface), in /opt/hub; the data (database and
#      repositories) is in /var/lib/hub, and a backup of both is made every night
#
# Hub then updates itself every night. Run this again on an installed server and it does so at once
# (hub-admin update). To remove Hub: hub-admin uninstall.
#
# Every prompt reads from the terminal, so piping the script into bash is fine. To run it with
# no one at the terminal, give the answers in the environment:
#
#   HUB_DOMAIN=hub.example.com HUB_ADMIN_NAME="Ada" HUB_ADMIN_EMAIL=ada@example.com \
#   HUB_ADMIN_PASSWORD=...  (empty: generated)  HUB_REGISTRATION=no  HUB_ASSUME_YES=1
#
# Also: HUB_SKIP_DNS_CHECK=1
#       HUB_ACME_EMAIL=you@example.com (told to Let's Encrypt; none is given by default)
#       HUB_ACME_SERVER=URL (another ACME directory, such as the staging one of Let's Encrypt)
#       HUB_HTTP_ONLY=1 (plain HTTP and no certificate: for a private network or a trial, not
#           for a proxy that does the HTTPS, because Hub does not read forwarded headers yet)
#       HUB_SSH=no (Git over HTTPS only: hub-admin ssh enable  turns SSH on later)
#       HUB_CHANNEL=stable|beta (what the updates follow: the releases, the default, or the main branch)
#       HUB_REPO / HUB_BRANCH (default: this repository, branch main; another branch means the beta channel)
#
set -Eeuo pipefail
umask 022

LOG=/var/log/hub-install.log
trap 'printf "\n\033[1;31mERROR: the installer stopped at line %s\n  command: %s\n  The details are in %s and /var/log/hub-admin.log.\n  Fix the cause and run the installer again: it asks the same questions and picks up what is there.\033[0m\n" "$LINENO" "$BASH_COMMAND" "$LOG" >&2' ERR

HUB_REPO=${HUB_REPO:-https://github.com/andreapollastri/hub.git}
HUB_BRANCH=${HUB_BRANCH:-main}
HUB_CHANNEL=${HUB_CHANNEL:-$([ "$HUB_BRANCH" = main ] && echo stable || echo beta)}
HUB_HOME=/opt/hub
APP_DIR=$HUB_HOME/app
DATA_DIR=/var/lib/hub
CACHE_DIR=/var/cache/hub
ETC_DIR=/etc/hub

# ---------------------------------------------------------------- helpers ---

say()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
note() { printf '    %s\n' "$*"; }
warn() { printf '\033[1;33m    ! %s\033[0m\n' "$*"; }
die()  { printf '\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

HAVE_TTY=0
if (exec < /dev/tty) 2>/dev/null; then HAVE_TTY=1; fi

ask() { # ask VAR "Question"; a VAR already set (from the environment) is not asked
    local var=$1 q=$2 ans=""
    [ -n "${!var:-}" ] && return 0
    [ "$HAVE_TTY" = 1 ] || die "no terminal to ask '$q': give it in the environment (see the top of this script)"
    printf '%s: ' "$q"
    read -r ans < /dev/tty || true
    printf -v "$var" '%s' "$ans"
}

ask_secret() { # ask_secret VAR "Question" — nothing is echoed, and nothing is trimmed
    local var=$1 q=$2 ans=""
    printf '%s: ' "$q"
    IFS= read -rs ans < /dev/tty || true
    printf '\n'
    printf -v "$var" '%s' "$ans"
}

confirm_no() { # confirm_no "Question" -> 0 yes; Enter alone is no
    local ans=""
    printf '%s [y/N]: ' "$1"
    read -r ans < /dev/tty || true
    [[ "$ans" =~ ^[Yy] ]]
}

confirm() { # confirm "Question" -> 0 yes; Enter alone is yes
    local ans=""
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

# Run COMMAND… as the Hub user, with nothing of this shell's environment but what a download
# needs: a variable left in root's shell must not reach Hub (see hub-admin).
PASS_ENV=()
for v in http_proxy https_proxy no_proxy HTTP_PROXY HTTPS_PROXY NO_PROXY SSL_CERT_FILE SSL_CERT_DIR CURL_CA_BUNDLE GIT_SSL_CAINFO; do
    if [ -n "${!v:-}" ]; then PASS_ENV+=("$v=${!v}"); fi
done
as_hub() {
    runuser -u hub -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
        HOME="$DATA_DIR" LANG=C.UTF-8 "${PASS_ENV[@]}" "$@"
}

# replace or add KEY=VALUE in an env file
set_env() { # set_env FILE KEY VALUE
    local f=$1 k=$2 v=$3
    { grep -v -E "^#? *${k}=" "$f" || true; printf '%s=%s\n' "$k" "$v"; } > "$f.new"
    cat "$f.new" > "$f"; rm -f "$f.new"
}

# ---------------------------------------------------------------- checks -----

[ "$(id -u)" -eq 0 ] || die "run the installer as root: ... | sudo bash"
: >>"$LOG"; chmod 600 "$LOG"

# shellcheck disable=SC1091
. /etc/os-release 2>/dev/null || true
if [ "${ID:-}" != ubuntu ] || [[ ! "${VERSION_ID:-}" =~ ^(24\.04|26\.04)$ ]]; then
    [ "${HUB_FORCE:-}" = 1 ] || die "Hub's installer is for Ubuntu 24.04 or 26.04 (this is ${PRETTY_NAME:-unknown}). HUB_FORCE=1 tries anyway."
fi
[[ "$HUB_CHANNEL" =~ ^(stable|beta)$ ]] || die "HUB_CHANNEL is stable or beta"
case "$(uname -m)" in x86_64|aarch64) ;; *) die "only amd64 and arm64 servers are supported" ;; esac

# An installed Hub: update it
if [ -r "$ETC_DIR/hub.conf" ]; then
    say "Hub is installed on this server: updating it"
    exec /usr/local/bin/hub-admin update
fi

# Another web server on the ports Hub needs? Better to know before anything is installed.
if ! command -v nginx >/dev/null 2>&1 && command -v ss >/dev/null 2>&1; then
    if [ -n "$(ss -H -ltn '( sport = :80 or sport = :443 )' 2>/dev/null || true)" ]; then
        busy=$(ss -H -ltnp '( sport = :80 or sport = :443 )' 2>/dev/null | grep -o 'users:(("[^"]*"' | cut -d'"' -f2 | sort -u | tr '\n' ' ' || true)
        die "ports 80 or 443 are taken already (${busy:-by another program}). The installer is for a server with no web server on it."
    fi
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
    note "If the provider can proxy the traffic (the orange cloud of Cloudflare), leave that off:"
    note "a proxy in the middle limits the size of a push."
    while :; do
        if [ "$HAVE_TTY" = 1 ]; then
            printf 'Press Enter to check the DNS, or type  s  to skip the check: '
            ans=""
            read -r ans < /dev/tty || true
            if [ "$ans" = s ]; then warn "skipping the DNS check: there will be no certificate until $DOMAIN points here"; break; fi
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
while :; do
    ask ADMIN_NAME "Name"
    [ -n "${ADMIN_NAME// /}" ] && break
    warn "a name is needed"
    ADMIN_NAME=""
done
ADMIN_EMAIL=${HUB_ADMIN_EMAIL:-}
while :; do
    ask ADMIN_EMAIL "Email"
    ADMIN_EMAIL=${ADMIN_EMAIL,,}
    [[ "$ADMIN_EMAIL" =~ ^[a-z0-9._%+-]+@([a-z0-9-]+\.)+[a-z]{2,}$ ]] && break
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

if [ "${HUB_HTTP_ONLY:-}" = 1 ]; then
    HTTP_ONLY=1
    APP_URL="http://$DOMAIN"
else
    HTTP_ONLY=0
    APP_URL="https://$DOMAIN"
fi

printf '\n'
note "Domain:        $DOMAIN  (server $SERVER_IP)"
note "Address:       $APP_URL"
note "First account: $ADMIN_NAME <$ADMIN_EMAIL>"
note "Registration:  $([ "$REGISTRATION" = true ] && echo 'open to anyone' || echo 'closed; accounts are made with hub-admin user')"
note "Hub:           $([ "$HUB_CHANNEL" = beta ] && echo "the head of branch $HUB_BRANCH" || echo 'the newest release') of $HUB_REPO"
note "Updates:       every night, by itself (hub-admin update auto off  turns it off)"
credentials_banner
if [ "$HAVE_TTY" = 1 ] && [ -z "${HUB_ASSUME_YES:-}" ]; then
    confirm "Saved them? Install now?" || die "aborted: nothing was installed"
fi

# ---------------------------------------------------------------- install ----

say "Packages"
note "The details go to $LOG."
apt_run update
apt_run install ca-certificates curl gnupg git unzip openssl sqlite3 cron logrotate nginx certbot \
    sudo openssh-server php-cli php-fpm php-sqlite3 php-mbstring php-xml php-curl php-zip php-bcmath php-intl composer

PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
note "PHP $PHP_VERSION, $(git --version | cut -d' ' -f3 | sed 's/^/Git /'), $(nginx -v 2>&1 | sed 's#.*nginx/#nginx #; s/ .Ubuntu.//')"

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
mkdir -p "$HUB_HOME" "$DATA_DIR/repositories" "$CACHE_DIR" "$ETC_DIR"
chown hub:hub "$HUB_HOME" "$DATA_DIR" "$DATA_DIR/repositories" "$CACHE_DIR"
chmod 755 "$HUB_HOME"; chmod 750 "$DATA_DIR" "$CACHE_DIR"

# The newest release; the branch on the beta channel, and as long as there is no release
HUB_REF=""
if [ "$HUB_CHANNEL" = stable ]; then
    HUB_REF=$(as_hub git ls-remote --tags --refs "$HUB_REPO" 2>>"$LOG" | sed 's#.*refs/tags/##' | grep -E '^v?[0-9]+\.[0-9]+\.[0-9]+$' \
        | sed 's/^\(v\{0,1\}\)\(.*\)$/\2 \1\2/' | sort -V | tail -n1 | cut -d' ' -f2 || true)
    [ -n "$HUB_REF" ] || note "Hub has no release yet: installing the head of $HUB_BRANCH. It stays on it until a release contains it."
fi
HUB_REF=${HUB_REF:-$HUB_BRANCH}
if [ -d "$APP_DIR/.git" ]; then
    note "$APP_DIR is there from an earlier run: bringing it up to date"
    as_hub git -C "$APP_DIR" remote set-url origin "$HUB_REPO"
    as_hub git -C "$APP_DIR" fetch -q --depth 1 origin "$HUB_REF" 2>>"$LOG" && as_hub git -C "$APP_DIR" reset -q --hard FETCH_HEAD \
        || die "could not update $APP_DIR from $HUB_REF of $HUB_REPO"
else
    rm -rf "$APP_DIR"
    as_hub git clone -q -c advice.detachedHead=false --depth 1 --branch "$HUB_REF" "$HUB_REPO" "$APP_DIR" 2>>"$LOG" \
        || die "could not clone $HUB_REF of $HUB_REPO"
fi
INSTALLER=$APP_DIR/installer

ENV_FILE=$APP_DIR/.env
if [ ! -f "$ENV_FILE" ]; then
    cp "$APP_DIR/.env.example" "$ENV_FILE"
    set_env "$ENV_FILE" APP_ENV production
    set_env "$ENV_FILE" APP_DEBUG false
    set_env "$ENV_FILE" LOG_STACK daily
    set_env "$ENV_FILE" LOG_LEVEL warning
    set_env "$ENV_FILE" DB_CONNECTION sqlite
    set_env "$ENV_FILE" DB_DATABASE "$DATA_DIR/database.sqlite"
    set_env "$ENV_FILE" HUB_REPOSITORIES_PATH "$DATA_DIR/repositories"
fi
# the answers of the wizard win on a second run too
set_env "$ENV_FILE" APP_URL "$APP_URL"
set_env "$ENV_FILE" HUB_REGISTRATION "$REGISTRATION"
# a session cookie that only travels over HTTPS
set_env "$ENV_FILE" SESSION_SECURE_COOKIE "$([ "$HTTP_ONLY" = 1 ] && echo false || echo true)"
chown hub:hub "$ENV_FILE"; chmod 640 "$ENV_FILE"
[ -f "$DATA_DIR/database.sqlite" ] || as_hub touch "$DATA_DIR/database.sqlite"
chmod 640 "$DATA_DIR/database.sqlite"

# nginx's own welcome site would answer for every other name: take it away, as the package
# suggests. The uninstaller puts it back.
RESTORE_NGINX_DEFAULT=0
if grep -qs '^RESTORE_NGINX_DEFAULT=1' "$ETC_DIR/hub.conf.new"; then RESTORE_NGINX_DEFAULT=1; fi
if [ -L /etc/nginx/sites-enabled/default ] && [ "$(readlink /etc/nginx/sites-enabled/default)" = /etc/nginx/sites-available/default ]; then
    rm -f /etc/nginx/sites-enabled/default
    RESTORE_NGINX_DEFAULT=1
fi
others=$(find /etc/nginx/sites-enabled -mindepth 1 ! -name hub ! -name default 2>/dev/null | wc -l || true)
if [ "$others" -gt 0 ]; then warn "nginx serves $others other site(s) on this server: Hub adds its own next to them"; fi

# What hub-admin needs to know. Until the end of the installation the file has another name, so
# a run that stops half way is not taken for an installed Hub.
{
    echo "# Hub — written by the installer, read by hub-admin."
    printf 'DOMAIN=%q\n' "$DOMAIN"
    printf 'APP_URL=%q\n' "$APP_URL"
    printf 'APP_DIR=%q\n' "$APP_DIR"
    printf 'DATA_DIR=%q\n' "$DATA_DIR"
    printf 'HUB_REPO=%q\n' "$HUB_REPO"
    printf 'BRANCH=%q\n' "$HUB_BRANCH"
    printf 'UPDATE_CHANNEL=%q\n' "$HUB_CHANNEL"
    echo "AUTO_UPDATE=1"
    printf 'HTTP_ONLY=%q\n' "$HTTP_ONLY"
    printf 'ACME_EMAIL=%q\n' "${HUB_ACME_EMAIL:-}"
    printf 'ACME_SERVER=%q\n' "${HUB_ACME_SERVER:-}"
    printf 'RESTORE_NGINX_DEFAULT=%q\n' "$RESTORE_NGINX_DEFAULT"
    echo "BACKUP_KEEP=7"
} > "$ETC_DIR/hub.conf.new"
install -m 0755 "$INSTALLER/hub-admin" /usr/local/bin/hub-admin
export HUB_CONF="$ETC_DIR/hub.conf.new"
systemctl enable "php$PHP_VERSION-fpm" nginx >/dev/null 2>&1 || true

say "Building Hub (a few minutes)"
# builds, migrates the database, writes the nginx site and the PHP-FPM pool, and starts them
/usr/local/bin/hub-admin update --first --force

say "The first account"
ACCOUNT=failed
if out=$(printf '%s' "$ADMIN_PASSWORD" | /usr/local/bin/hub-admin artisan hub:make-user --name="$ADMIN_NAME" --email="$ADMIN_EMAIL" --password-stdin 2>&1); then
    ACCOUNT=created
    note "✓ $ADMIN_EMAIL"
elif grep -q 'already been taken' <<<"$out" \
    && printf '%s' "$ADMIN_PASSWORD" | /usr/local/bin/hub-admin artisan hub:reset-password "$ADMIN_EMAIL" --password-stdin >>"$LOG" 2>&1; then
    # an earlier run, or data kept from an earlier installation: the summary must not show a password that does not open
    ACCOUNT=updated
    note "✓ $ADMIN_EMAIL was there already: its password is now the one in the summary"
else
    printf '%s\n' "$out" | sed 's/^/      /'
    warn "the account was not created; create one with:  hub-admin user"
fi

if [ "${HUB_SSH:-yes}" != no ]; then
    # Not worth stopping an installation for: HTTPS works without it
    /usr/local/bin/hub-admin ssh enable || warn "Git works over HTTPS only for now. Later:  hub-admin ssh enable"
fi

say "Services"
# the directory of the packages, the nightly jobs, the rotation of the logs, the rules of sudo for the Updates page
/usr/local/bin/hub-admin ensure-server || warn "the nightly jobs were not written:  hub-admin update --force  writes them again"
note "a backup every night at 03:17, in /var/backups/hub, and an update at 04:23 when there is one"
if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
    ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    note "the firewall lets ports 80 and 443 in"
fi

CERTIFICATE=none
if [ "$HTTP_ONLY" != 1 ]; then
    say "Certificate"
    note "Asking Let's Encrypt for a certificate for $DOMAIN…"
    if /usr/local/bin/hub-admin certificate; then CERTIFICATE=ok; else CERTIFICATE=failed; fi
fi

# From here on this is an installed Hub
mv "$ETC_DIR/hub.conf.new" "$ETC_DIR/hub.conf"
unset HUB_CONF

# ---------------------------------------------------------------- done -------

say "Hub is installed"
/usr/local/bin/hub-admin status | sed 's/^/    /'

if [ "$CERTIFICATE" = failed ]; then
    banner "THERE IS NO CERTIFICATE YET, SO HUB ANSWERS NOBODY." \
        "" \
        "A password or a token must not travel over plain HTTP. Check that $DOMAIN" \
        "points to $SERVER_IP and that ports 80 and 443 are open, then run:" \
        "" \
        "    sudo hub-admin certificate"
fi
if [ "$ACCOUNT" = failed ]; then
    warn "There is no account yet. Create the first one with:  sudo hub-admin user"
else
    credentials_banner
fi
note "Next: sign in, then create a project and a repository. The Clone button of the repository shows"
note "how to sign in from Git, with an SSH key or with an access token, step by step."
note "Look after it with  hub-admin:  update · backup · restore · user · password · certificate · ssh · status · uninstall"
note "Backups are made every night in /var/backups/hub. For copies off this server, add S3 or SFTP on the Backups page."
note "Pipelines are off: they run the code of your repositories, in Docker.  sudo hub-admin pipelines enable  turns them on."
note "Mail (password resets) is off: set MAIL_* in $ENV_FILE, then  hub-admin artisan optimize"
printf '\n'
