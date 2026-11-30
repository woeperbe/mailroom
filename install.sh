#!/usr/bin/env bash
# =============================================================================
#  Mailroom - mail server installer for a clean Ubuntu 24.04 LTS server
#
#  Postfix (SMTP) + Dovecot (IMAP/LMTP/Sieve) + Rspamd (spam, DKIM)
#  + SOGo (webmail, calendar, contacts, Exchange ActiveSync)
#  + MySQL (domains, mailboxes, aliases) + Apache 2 + PHP setup/admin panel
#
#  Usage:  sudo ./install.sh --hostname mailroom --domain example.com \
#                            --email you@somewhere.tld [options]
#  Run ./install.sh --help for all options. Safe to re-run.
# =============================================================================
set -Eeuo pipefail

SRC_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
LOG=/var/log/mailroom-install.log
CONF_DIR=/etc/mailroom
SECRETS=$CONF_DIR/mailroom.env
WEB_DIR=/var/www/mailroom

MAIL_HOSTNAME=""; PRIMARY_DOMAIN=""; LE_EMAIL=""; TIMEZONE=""
USE_LE=yes; USE_UFW=yes; ASSUME_YES=no; FORCE=no; LAN_MODE=no; SERVER_IP=""

c_info=$'\e[1;34m'; c_ok=$'\e[1;32m'; c_warn=$'\e[1;33m'; c_err=$'\e[1;31m'; c_off=$'\e[0m'
info() { echo "${c_info}==>${c_off} $*"; }
ok()   { echo "${c_ok}  ✓${c_off} $*"; }
warn() { echo "${c_warn}  !${c_off} $*"; }
die()  { echo "${c_err}ERROR:${c_off} $*" >&2; exit 1; }
trap 'die "failed at line $LINENO (see $LOG)"' ERR

usage() {
  cat <<EOF
Usage: sudo $0 [options]

  --hostname NAME      Server host name, e.g. mailroom.example.com, or just "mailroom"
                       (completed with --domain; default: mailroom.<domain>)
  --domain DOMAIN      First mail domain, e.g. example.com (required)
  --email ADDRESS      Contact e-mail for Let's Encrypt (required unless --no-letsencrypt)
  --timezone TZ        Time zone for webmail/calendar (default: system zone)
  --lan                Local network only: use the server's internal IP and a
                       self-signed certificate (switch to public later in the panel)
  --ip ADDRESS         IP address to publish in DNS (default: public IP, or the
                       internal IP with --lan)
  --no-letsencrypt     Keep the self-signed certificate (request one later in the panel)
  --no-firewall        Do not configure ufw
  --force              Continue on an Ubuntu release other than 24.04
  -y, --yes            Do not ask for confirmation
EOF
}

while [[ $# -gt 0 ]]; do
  case $1 in
    --hostname) MAIL_HOSTNAME=${2,,}; shift 2 ;;
    --domain)   PRIMARY_DOMAIN=${2,,}; shift 2 ;;
    --email)    LE_EMAIL=$2; shift 2 ;;
    --timezone) TIMEZONE=$2; shift 2 ;;
    --no-letsencrypt) USE_LE=no; shift ;;
    --lan) LAN_MODE=yes; USE_LE=no; shift ;;
    --ip) SERVER_IP=$2; shift 2 ;;
    --no-firewall) USE_UFW=no; shift ;;
    --force) FORCE=yes; shift ;;
    -y|--yes) ASSUME_YES=yes; shift ;;
    -h|--help) usage; exit 0 ;;
    *) usage; die "unknown option $1" ;;
  esac
done

# ----------------------------------------------------------------- checks ---
[[ $EUID -eq 0 ]] || die "run as root (sudo $0 ...)"
# shellcheck disable=SC1091
. /etc/os-release
if [[ ${ID:-} != ubuntu || ${VERSION_ID:-} != 24.04 ]]; then
  [[ $FORCE == yes ]] || die "written for Ubuntu 24.04 LTS (found ${PRETTY_NAME:-unknown}); use --force to try anyway"
  warn "Untested release ${PRETTY_NAME}; continuing because of --force"
fi

ARCH=$(dpkg --print-architecture)
[[ $ARCH == amd64 ]] || die "SOGo (webmail + ActiveSync) is only packaged for amd64 (x86-64) on Ubuntu 24.04; this machine is $ARCH"

# Re-use answers from a previous run
if [[ -r $SECRETS ]]; then
  _ip=$SERVER_IP; _lan=$LAN_MODE
  # shellcheck disable=SC1090
  source "$SECRETS"
  [[ -n $_ip ]] && SERVER_IP=$_ip
  [[ $_lan == yes ]] && LAN_MODE=yes
  [[ $LAN_MODE == yes ]] && USE_LE=no
  MAIL_HOSTNAME=${MAIL_HOSTNAME:-}; PRIMARY_DOMAIN=${PRIMARY_DOMAIN:-}
fi

ask() { local v; read -r -p "$1: " v; echo "${v,,}"; }
[[ -n $PRIMARY_DOMAIN ]] || PRIMARY_DOMAIN=$(ask "First mail domain (e.g. example.com)")
[[ -n $MAIL_HOSTNAME ]] || MAIL_HOSTNAME=$(ask "Server host name [mailroom.$PRIMARY_DOMAIN]")
MAIL_HOSTNAME=${MAIL_HOSTNAME:-mailroom}
# a bare name like "mailroom" becomes mailroom.<domain>
[[ $MAIL_HOSTNAME == *.* ]] || MAIL_HOSTNAME="$MAIL_HOSTNAME.$PRIMARY_DOMAIN"
if [[ $USE_LE == yes && -z ${LE_EMAIL:-} ]]; then
  read -r -p "E-mail for Let's Encrypt notices: " LE_EMAIL
fi
[[ -n $TIMEZONE ]] || TIMEZONE=$(timedatectl show -p Timezone --value 2>/dev/null || echo UTC)

re_dom='^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$'
[[ $MAIL_HOSTNAME =~ $re_dom ]] || die "invalid host name: $MAIL_HOSTNAME"
[[ $PRIMARY_DOMAIN =~ $re_dom ]] || die "invalid domain: $PRIMARY_DOMAIN"
[[ $USE_LE == no || $LE_EMAIL == *@*.* ]] || die "invalid e-mail: $LE_EMAIL"

LAN_IP=$( (ip -4 route get 1.1.1.1 2>/dev/null || true) | awk '{for(i=1;i<=NF;i++) if($i=="src" && !p){print $(i+1); p=1}}')
LAN_IP=${LAN_IP:-$(hostname -I | awk '{print $1}')}
if [[ -n $SERVER_IP ]]; then
  PUBLIC_IP=$SERVER_IP
elif [[ $LAN_MODE == yes ]]; then
  PUBLIC_IP=$LAN_IP
else
  PUBLIC_IP=$(curl -4 -fsS --max-time 5 https://api.ipify.org 2>/dev/null || echo "$LAN_IP")
fi
[[ $PUBLIC_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "could not determine the server IP; pass --ip"
cat <<EOF

  ${c_info}Mailroom installer${c_off}

  Host name      : $MAIL_HOSTNAME
  First domain   : $PRIMARY_DOMAIN
  Server IP      : $PUBLIC_IP $([[ $LAN_MODE == yes ]] && echo "(local network only)")
  Time zone      : $TIMEZONE
  Web server     : Apache 2
  Let's Encrypt  : $USE_LE ${LE_EMAIL:+($LE_EMAIL)}
  Firewall (ufw) : $USE_UFW

EOF
if [[ $ASSUME_YES != yes ]]; then
  read -r -p "Continue? [y/N] " a; [[ ${a,,} == y* ]] || exit 1
fi

exec > >(tee -a "$LOG") 2>&1
echo "---- install started $(date -Is) ----" >> "$LOG"

# ----------------------------------------------------------------- secrets ---
gen() { openssl rand -hex 20; }
install -d -m 0750 -o root -g root "$CONF_DIR"
DB_NAME=${DB_NAME:-mailroom}
DB_SOGO_NAME=${DB_SOGO_NAME:-sogo}
DB_MAIL_USER=${DB_MAIL_USER:-mailuser};   DB_MAIL_PASS=${DB_MAIL_PASS:-$(gen)}
DB_ADMIN_USER=${DB_ADMIN_USER:-mailadmin}; DB_ADMIN_PASS=${DB_ADMIN_PASS:-$(gen)}
DB_SOGO_USER=${DB_SOGO_USER:-sogo};       DB_SOGO_PASS=${DB_SOGO_PASS:-$(gen)}
RSPAMD_PASS=${RSPAMD_PASS:-$(gen)}
VMAIL_UID=${VMAIL_UID:-5000}
SETUP_TOKEN=${SETUP_TOKEN:-$(openssl rand -hex 8)}

write_secrets() {
  umask 077
  cat > "$SECRETS" <<EOF
# Generated by install.sh - keep private
MAIL_HOSTNAME=$MAIL_HOSTNAME
PRIMARY_DOMAIN=$PRIMARY_DOMAIN
LE_EMAIL=$LE_EMAIL
TIMEZONE=$TIMEZONE
LAN_MODE=$LAN_MODE
SERVER_IP=$PUBLIC_IP
DB_NAME=$DB_NAME
DB_SOGO_NAME=$DB_SOGO_NAME
DB_MAIL_USER=$DB_MAIL_USER
DB_MAIL_PASS=$DB_MAIL_PASS
DB_ADMIN_USER=$DB_ADMIN_USER
DB_ADMIN_PASS=$DB_ADMIN_PASS
DB_SOGO_USER=$DB_SOGO_USER
DB_SOGO_PASS=$DB_SOGO_PASS
RSPAMD_PASS=$RSPAMD_PASS
VMAIL_UID=$VMAIL_UID
SETUP_TOKEN=$SETUP_TOKEN
PHP_VERSION=${PHP_VERSION:-}
EOF
  umask 022
}
write_secrets

# Render {{VAR}} placeholders from the environment; fails on unknown vars.
render() { # src dst [mode] [owner:group]
  local src=$1 dst=$2 mode=${3:-0644} own=${4:-root:root} tmp
  tmp=$(mktemp)
  perl -pe 's/\{\{(\w+)\}\}/defined $ENV{$1} ? $ENV{$1} : die "undefined template variable $1\n"/ge' "$src" > "$tmp"
  install -m "$mode" -o "${own%%:*}" -g "${own##*:}" "$tmp" "$dst"
  rm -f "$tmp"
}
export MAIL_HOSTNAME PRIMARY_DOMAIN TIMEZONE DB_NAME DB_SOGO_NAME DB_MAIL_USER DB_MAIL_PASS \
       DB_ADMIN_USER DB_ADMIN_PASS DB_SOGO_USER DB_SOGO_PASS VMAIL_UID
# days that deleted mail stays in the "Recoverable" folder (changeable in the admin panel)
export RECOVER_DAYS=${RECOVER_DAYS:-30}

backup_once() { [[ -e $1 && ! -e $1.orig ]] && cp -a "$1" "$1.orig" || true; }

# --------------------------------------------------------------- hostname ---
info "Setting host name"
hostnamectl set-hostname "$MAIL_HOSTNAME"
if ! grep -qE "[[:space:]]$MAIL_HOSTNAME([[:space:]]|$)" /etc/hosts; then
  sed -i "/^127\.0\.1\.1[[:space:]]/d" /etc/hosts
  echo "127.0.1.1 $MAIL_HOSTNAME ${MAIL_HOSTNAME%%.*}" >> /etc/hosts
fi
echo "$MAIL_HOSTNAME" > /etc/mailname
timedatectl set-timezone "$TIMEZONE" 2>/dev/null || warn "could not set time zone $TIMEZONE"
ok "host name $MAIL_HOSTNAME"

# --------------------------------------------------------------- packages ---
info "Installing packages (this takes a few minutes)"
export DEBIAN_FRONTEND=noninteractive
debconf-set-selections <<EOF
postfix postfix/main_mailer_type select Internet Site
postfix postfix/mailname string $MAIL_HOSTNAME
EOF
apt-get update -q
apt-get install -y -q software-properties-common >/dev/null
add-apt-repository -y universe >/dev/null
apt-get update -q

# SOGo is not in the Ubuntu 24.04 archive: use the SOGo project's own repository
# (capture first: "cmd | grep -q" can fail under pipefail when grep exits early)
has_candidate() { local out; out=$(apt-cache policy "$1" 2>/dev/null || true); [[ $out =~ Candidate:\ [0-9] ]]; }
SOGO_KEYRING=/etc/apt/keyrings/sogo.gpg
SOGO_KEY_FPR=74FFC6D72B925A34B5D356BDF8A27B36A6E2EAE9
if ! has_candidate sogo-activesync; then
  info "Adding the SOGo package repository"
  apt-get install -y -q gnupg curl ca-certificates >/dev/null
  install -d -m 0755 /etc/apt/keyrings
  if [[ ! -s $SOGO_KEYRING ]]; then
    curl -fsSL "https://keys.openpgp.org/vks/v1/by-fingerprint/$SOGO_KEY_FPR" | gpg --dearmor > "$SOGO_KEYRING.tmp"
    mv "$SOGO_KEYRING.tmp" "$SOGO_KEYRING"; chmod 0644 "$SOGO_KEYRING"
  fi
  echo "deb [arch=amd64 signed-by=$SOGO_KEYRING] https://packagingv2.sogo.nu/sogo-nightly-ubuntu/ noble main" \
    > /etc/apt/sources.list.d/sogo.list
  upd=$(apt-get update 2>&1 || true)
  # if the repository is signed with an additional key, fetch exactly that key ID
  missing_keys=$(grep -o 'NO_PUBKEY [0-9A-F]*' <<<"$upd" | awk '{print $2}' | sort -u || true)
  for kid in $missing_keys; do
    warn "importing SOGo repository key $kid from keyserver.ubuntu.com"
    gh=$(mktemp -d)
    GNUPGHOME=$gh gpg -q --keyserver hkps://keyserver.ubuntu.com --recv-keys "$kid"
    GNUPGHOME=$gh gpg -q --export "$kid" >> "$SOGO_KEYRING"
    rm -rf "$gh"
  done
  apt-get update -q
  if ! has_candidate sogo-activesync; then
    echo "---- apt-get update output ----"; echo "$upd"
    echo "---- apt-cache policy ----"; apt-cache policy sogo sogo-activesync 2>&1 || true
    ls -l /var/lib/apt/lists/ 2>/dev/null | grep -i sogo || echo "(no SOGo package lists downloaded)"
    die "SOGo packages not available from packagingv2.sogo.nu (details above and in $LOG)"
  fi
  ok "SOGo repository added"
fi
apt-get install -y -q --no-install-recommends \
  mysql-server \
  postfix postfix-mysql libsasl2-modules \
  dovecot-core dovecot-imapd dovecot-lmtpd dovecot-mysql dovecot-sieve dovecot-managesieved \
  rspamd redis-server \
  sogo sogo-activesync sope4.9-gdl1-mysql memcached \
  apache2 php-fpm php-cli php-mysql php-mbstring php-xml php-intl \
  certbot openssl ca-certificates curl dnsutils sudo fail2ban ufw rsyslog perl \
  python3 pst-utils rsync cifs-utils nfs-common zip unzip
PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
PHP_FPM_SOCK=/run/php/php${PHP_VERSION}-fpm.sock
export PHP_VERSION PHP_FPM_SOCK
write_secrets
ok "packages installed (PHP $PHP_VERSION)"

# ------------------------------------------------------------------ MySQL ---
info "Configuring MySQL"
systemctl enable --now mysql >/dev/null
cat > /etc/mysql/mysql.conf.d/zz-mailroom.cnf <<'EOF'
[mysqld]
bind-address = 127.0.0.1
mysqlx-bind-address = 127.0.0.1
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
# SOGo's MySQL adaptor authenticates with mysql_native_password
# ("loose-" keeps MySQL 8.0, where it is always on, from refusing the option)
loose-mysql_native_password = ON
# Fewer disk writes: SOGo stores ActiveSync sync state in MySQL
# (flush the log once per second instead of after every change)
innodb_flush_log_at_trx_commit = 2
innodb_buffer_pool_size = 512M
EOF
systemctl restart mysql
sqlq() { mysql --protocol=socket -uroot "$@"; }
mkuser() { # user pass
  for h in localhost 127.0.0.1; do
    sqlq -e "CREATE USER IF NOT EXISTS '$1'@'$h' IDENTIFIED WITH mysql_native_password BY '$2';
             ALTER USER '$1'@'$h' IDENTIFIED WITH mysql_native_password BY '$2';"
  done
}
grant() { # privileges on-object user
  for h in localhost 127.0.0.1; do sqlq -e "GRANT $1 ON $2 TO '$3'@'$h';"; done
}
sqlq -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
         CREATE DATABASE IF NOT EXISTS \`$DB_SOGO_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
sqlq "$DB_NAME" < "$SRC_DIR/sql/schema.sql"
bash "$SRC_DIR/sql/migrate.sh" "$DB_NAME"
mkuser "$DB_MAIL_USER"  "$DB_MAIL_PASS"
mkuser "$DB_ADMIN_USER" "$DB_ADMIN_PASS"
mkuser "$DB_SOGO_USER"  "$DB_SOGO_PASS"
grant "SELECT" "\`$DB_NAME\`.*" "$DB_MAIL_USER"
grant "SELECT, INSERT, UPDATE, DELETE" "\`$DB_NAME\`.*" "$DB_ADMIN_USER"
grant "ALL PRIVILEGES" "\`$DB_SOGO_NAME\`.*" "$DB_SOGO_USER"
sed "s/mailroom\./\`$DB_NAME\`./g" "$SRC_DIR/sql/sogo.sql" | sqlq "$DB_SOGO_NAME"
sqlq -e "FLUSH PRIVILEGES;"
ok "databases $DB_NAME and $DB_SOGO_NAME ready"

# ------------------------------------------------------------ vmail + TLS ---
info "Creating mail storage and TLS certificate"
getent group vmail  >/dev/null || groupadd -g "$VMAIL_UID" vmail
getent passwd vmail >/dev/null || useradd -u "$VMAIL_UID" -g vmail -d /var/vmail -M -s /usr/sbin/nologin vmail
install -d -m 0770 -o vmail -g vmail /var/vmail
install -d -m 0755 /etc/ssl/mailroom /var/www/letsencrypt
if [[ ! -e /etc/ssl/mailroom/fullchain.pem ]]; then
  openssl req -x509 -newkey rsa:2048 -nodes -days 825 \
    -keyout /etc/ssl/mailroom/selfsigned.key -out /etc/ssl/mailroom/selfsigned.crt \
    -subj "/CN=$MAIL_HOSTNAME" \
    -addext "subjectAltName=DNS:$MAIL_HOSTNAME,DNS:autodiscover.$PRIMARY_DOMAIN,DNS:autoconfig.$PRIMARY_DOMAIN,IP:$LAN_IP" 2>/dev/null
  chmod 0600 /etc/ssl/mailroom/selfsigned.key
  ln -sfn /etc/ssl/mailroom/selfsigned.crt /etc/ssl/mailroom/fullchain.pem
  ln -sfn /etc/ssl/mailroom/selfsigned.key /etc/ssl/mailroom/privkey.pem
  ok "temporary self-signed certificate created"
fi

# ---------------------------------------------------------------- Postfix ---
info "Configuring Postfix"
backup_once /etc/postfix/main.cf; backup_once /etc/postfix/master.cf
install -d -m 0750 -o root -g postfix /etc/postfix/sql
for f in "$SRC_DIR"/templates/postfix/*.cf; do
  render "$f" "/etc/postfix/sql/$(basename "$f")" 0640 root:postfix
done
postconf -e \
  "myhostname = $MAIL_HOSTNAME" \
  "mydomain = $PRIMARY_DOMAIN" \
  "myorigin = \$myhostname" \
  "mydestination = localhost" \
  "mynetworks = 127.0.0.0/8 [::1]/128" \
  "inet_interfaces = all" \
  "inet_protocols = all" \
  "smtpd_banner = \$myhostname ESMTP" \
  "biff = no" \
  "append_dot_mydomain = no" \
  "recipient_delimiter = +" \
  "message_size_limit = 52428800" \
  "mailbox_size_limit = 0" \
  "virtual_mailbox_domains = mysql:/etc/postfix/sql/mysql-virtual-domains.cf" \
  "virtual_mailbox_maps = mysql:/etc/postfix/sql/mysql-virtual-mailboxes.cf" \
  "virtual_alias_maps = mysql:/etc/postfix/sql/mysql-virtual-mailbox-self.cf, mysql:/etc/postfix/sql/mysql-virtual-aliases.cf" \
  "virtual_transport = lmtp:unix:private/dovecot-lmtp" \
  "relay_domains = mysql:/etc/postfix/sql/mysql-relay-domains.cf" \
  "transport_maps = mysql:/etc/postfix/sql/mysql-transport-shared.cf" \
  "smtpd_sender_login_maps = mysql:/etc/postfix/sql/mysql-sender-login.cf" \
  "smtpd_tls_cert_file = /etc/ssl/mailroom/fullchain.pem" \
  "smtpd_tls_key_file = /etc/ssl/mailroom/privkey.pem" \
  "smtpd_tls_security_level = may" \
  "smtpd_tls_auth_only = yes" \
  "smtpd_tls_mandatory_protocols = >=TLSv1.2" \
  "smtpd_tls_protocols = >=TLSv1.2" \
  "smtpd_tls_loglevel = 1" \
  "smtp_tls_security_level = may" \
  "smtp_tls_loglevel = 1" \
  "smtp_tls_CApath = /etc/ssl/certs" \
  "smtpd_sasl_type = dovecot" \
  "smtpd_sasl_path = private/auth" \
  "smtpd_sasl_auth_enable = no" \
  "smtpd_helo_required = yes" \
  "disable_vrfy_command = yes" \
  "smtpd_helo_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_invalid_helo_hostname, reject_non_fqdn_helo_hostname" \
  "smtpd_sender_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_non_fqdn_sender, reject_unknown_sender_domain" \
  "smtpd_recipient_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_non_fqdn_recipient, reject_unknown_recipient_domain, reject_unauth_destination, check_recipient_access mysql:/etc/postfix/sql/mysql-shared-verify.cf, check_policy_service inet:127.0.0.1:12340" \
  "smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination" \
  "smtpd_milters = inet:127.0.0.1:11332" \
  "non_smtpd_milters = inet:127.0.0.1:11332" \
  "milter_protocol = 6" \
  "milter_default_action = accept" \
  "milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}"

sub_opts=(
  "syslog_name=postfix/SVC"
  "smtpd_sasl_auth_enable=yes"
  "smtpd_client_restrictions=permit_sasl_authenticated,reject"
  "smtpd_sender_restrictions=reject_authenticated_sender_login_mismatch,permit_sasl_authenticated,reject"
  "smtpd_recipient_restrictions=permit_sasl_authenticated,reject"
  "smtpd_relay_restrictions=permit_sasl_authenticated,reject"
  "milter_macro_daemon_name=ORIGINATING"
)
postconf -M "submission/inet=submission inet n - y - - smtpd"
postconf -M "submissions/inet=submissions inet n - y - - smtpd"
for o in "${sub_opts[@]}"; do
  postconf -P "submission/inet/${o/SVC/submission}" "submissions/inet/${o/SVC/submissions}"
done
postconf -P "submission/inet/smtpd_tls_security_level=encrypt" \
            "submissions/inet/smtpd_tls_wrappermode=yes"
ok "Postfix configured (25, 465, 587)"

# ---------------------------------------------------------------- Dovecot ---
info "Configuring Dovecot"
backup_once /etc/dovecot/dovecot.conf
if [[ -f /usr/share/dovecot/dh.pem ]]; then
  export DOVECOT_SSL_DH="ssl_dh = </usr/share/dovecot/dh.pem"
else
  export DOVECOT_SSL_DH=""
fi
render "$SRC_DIR/templates/dovecot/dovecot.conf" /etc/dovecot/dovecot.conf 0644
render "$SRC_DIR/templates/dovecot/dovecot-sql.conf.ext" /etc/dovecot/dovecot-sql.conf.ext 0640 root:dovecot
install -d -m 0755 /etc/dovecot/sieve
install -m 0644 "$SRC_DIR/templates/dovecot/spam-to-junk.sieve" /etc/dovecot/sieve/spam-to-junk.sieve
sievec /etc/dovecot/sieve/spam-to-junk.sieve
# the blocked-senders script must exist before Dovecot reads its configuration
install -d -m 0755 /etc/dovecot/sieve
if [[ ! -f /etc/dovecot/sieve/blocked-senders.sieve ]]; then
  printf '# Blocked senders per mailbox - written by the Mailroom admin panel\n' > /etc/dovecot/sieve/blocked-senders.sieve
  chmod 0644 /etc/dovecot/sieve/blocked-senders.sieve
  sievec /etc/dovecot/sieve/blocked-senders.sieve
fi
doveconf -n >/dev/null
ok "Dovecot configured (143, 993, LMTP, Sieve)"

# ----------------------------------------------------------------- Rspamd ---
info "Configuring Rspamd"
RSPAMD_PASS_HASH=$(rspamadm pw -p "$RSPAMD_PASS" | tail -n1)
export RSPAMD_PASS_HASH
install -d -m 0755 /etc/rspamd/local.d
for f in "$SRC_DIR"/templates/rspamd/*; do
  render "$f" "/etc/rspamd/local.d/$(basename "$f")" 0644
done
chmod 0640 /etc/rspamd/local.d/worker-controller.inc
chgrp "$(stat -c %G /var/lib/rspamd)" /etc/rspamd/local.d/worker-controller.inc
touch /etc/rspamd/dkim_selectors.map
install -d -m 0750 -o "$(stat -c %U /var/lib/rspamd)" -g "$(stat -c %G /var/lib/rspamd)" /var/lib/rspamd/dkim
rspamadm configtest >/dev/null
ok "Rspamd configured (spam filter + DKIM signing)"

# ------------------------------------------------------------------- SOGo ---
info "Configuring SOGo (webmail + ActiveSync)"
SOGO_WORKERS=${SOGO_WORKERS:-10}
SOGO_RESOURCES=$(find /usr/lib /usr/local/lib -type d -path '*SOGo/WebServerResources' -print -quit 2>/dev/null || true)
[[ -n $SOGO_RESOURCES ]] || die "SOGo WebServerResources not found"
export SOGO_WORKERS SOGO_RESOURCES
backup_once /etc/sogo/sogo.conf
render "$SRC_DIR/templates/sogo/sogo.conf" /etc/sogo/sogo.conf 0640 root:sogo
# The Debian unit passes -WOWorkersCount ${PREFORK}; keep it in sync
if [[ -f /etc/default/sogo ]] && grep -q '^PREFORK=' /etc/default/sogo; then
  sed -i "s/^PREFORK=.*/PREFORK=$SOGO_WORKERS/" /etc/default/sogo
else
  echo "PREFORK=$SOGO_WORKERS" >> /etc/default/sogo
fi
cat > /etc/cron.d/sogo-mailroom <<'EOF'
# SOGo housekeeping
* * * * *   sogo  /usr/sbin/sogo-tool expire-sessions 60 >/dev/null 2>&1
* * * * *   sogo  /usr/sbin/sogo-ealarms-notify >/dev/null 2>&1
EOF
ok "SOGo configured (resources: $SOGO_RESOURCES)"

# ----------------------------------------------- web panel + autodiscover ---
info "Installing setup/admin panel"
install -d -m 0755 "$WEB_DIR" "$WEB_DIR/admin" "$WEB_DIR/public" "$WEB_DIR/app"
cp -a "$SRC_DIR/web/admin/."  "$WEB_DIR/admin/"
cp -a "$SRC_DIR/web/public/." "$WEB_DIR/public/"
cp -a "$SRC_DIR/web/app/."    "$WEB_DIR/app/"
chown -R root:root "$WEB_DIR"; find "$WEB_DIR" -type f -exec chmod 0644 {} +
SETUP_TOKEN_HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$SETUP_TOKEN")
umask 027
cat > "$CONF_DIR/config.php" <<EOF
<?php
// Generated by install.sh
return [
  'db_dsn'        => 'mysql:host=127.0.0.1;dbname=$DB_NAME;charset=utf8mb4',
  'db_user'       => '$DB_ADMIN_USER',
  'db_pass'       => '$DB_ADMIN_PASS',
  'hostname'      => '$MAIL_HOSTNAME',
  'primary_domain'=> '$PRIMARY_DOMAIN',
  'public_ip'     => '$PUBLIC_IP',
  'lan_mode'      => $([[ $LAN_MODE == yes ]] && echo true || echo false),
  'le_email'      => '$LE_EMAIL',
  'setup_token_hash' => '$SETUP_TOKEN_HASH',
  'mailroomctl'       => '/usr/local/sbin/mailroomctl',
];
EOF
umask 022
chown root:www-data "$CONF_DIR" "$CONF_DIR/config.php"
chmod 0750 "$CONF_DIR"; chmod 0640 "$CONF_DIR/config.php"
chmod 0600 "$SECRETS"

install -m 0750 -o root -g root "$SRC_DIR/bin/mailroomctl" /usr/local/sbin/mailroomctl
install -d -m 0755 /usr/local/lib/mailroom
install -m 0750 -o root -g root "$SRC_DIR/bin/pst-import.py" /usr/local/lib/mailroom/pst-import.py
install -m 0750 -o root -g root "$SRC_DIR/bin/mailroom-backup" /usr/local/sbin/mailroom-backup
install -m 0750 -o root -g root "$SRC_DIR/bin/mailroom-dnscheck" /usr/local/sbin/mailroom-dnscheck
install -m 0755 -o root -g root "$SRC_DIR/bin/mailroom-mailstats" /usr/local/sbin/mailroom-mailstats
install -m 0755 -o root -g root "$SRC_DIR/bin/mailroom-archive-store" /usr/local/sbin/mailroom-archive-store
install -d -m 0755 /usr/local/lib/mailroom
install -m 0750 -o root -g root "$SRC_DIR/bin/archive-read.py" /usr/local/lib/mailroom/archive-read.py
install -m 0644 "$SRC_DIR/templates/logrotate/mailroom-backup" /etc/logrotate.d/mailroom-backup
install -d -m 0755 /var/lib/mailroom
cat > /etc/cron.d/mailroom-recoverable <<'EOF'
# empty old mail from Trash and Junk (if set), and the "Recoverable" folders after the retention period
30 3 * * *  root  /usr/local/sbin/mailroomctl folders-clean >/dev/null 2>&1
40 3 * * *  root  /usr/local/sbin/mailroomctl recoverable-clean >/dev/null 2>&1
# remove abandoned PST uploads and old import reports
50 3 * * *  root  /usr/local/sbin/mailroomctl pst-clean >/dev/null 2>&1
EOF
# PST import from the admin panel: uploads (web server) and import jobs (root)
install -d -m 0700 -o www-data -g www-data /var/lib/mailroom/pst-upload
install -d -m 0755 -o root -g root /var/lib/mailroom/pst-jobs
cat > /etc/sudoers.d/mailroom <<'EOF'
# The admin panel may run the validated helper - and nothing else - as root
www-data ALL=(root) NOPASSWD: /usr/local/sbin/mailroomctl
EOF
chmod 0440 /etc/sudoers.d/mailroom
visudo -cf /etc/sudoers.d/mailroom >/dev/null

a2enmod -q ssl proxy proxy_http proxy_fcgi headers rewrite setenvif alias substitute filter >/dev/null
a2dismod -q "php$PHP_VERSION" mpm_prefork >/dev/null 2>&1 || true
a2enmod -q mpm_event >/dev/null
a2dissite -q 000-default default-ssl >/dev/null 2>&1 || true
# The SOGo package may ship its own Apache snippet; ours replaces it
a2disconf -q SOGo >/dev/null 2>&1 || true
cat > /etc/apache2/conf-available/mailroom-hardening.conf <<'EOF2'
ServerTokens Prod
ServerSignature Off
TraceEnable Off
# ActiveSync keeps one connection per device open for up to an hour
<IfModule mpm_event_module>
    ServerLimit          16
    ThreadsPerChild      64
    MaxRequestWorkers    1024
</IfModule>
EOF2
a2enconf -q mailroom-hardening >/dev/null
render "$SRC_DIR/templates/apache/mailroom.conf" /etc/apache2/sites-available/mailroom.conf 0644
a2ensite -q mailroom >/dev/null
apache2ctl configtest 2>&1 | tail -n 1
sed -i 's/^;\?expose_php = .*/expose_php = Off/' "/etc/php/$PHP_VERSION/fpm/php.ini"
ok "Apache configured; panel at https://$MAIL_HOSTNAME/admin/"

# --------------------------------------------------------------- fail2ban ---
info "Configuring fail2ban"
install -m 0644 "$SRC_DIR/templates/fail2ban/jail.local" /etc/fail2ban/jail.d/mailroom.local
install -d -m 0750 -o sogo -g sogo /var/log/sogo; touch /var/log/sogo/sogo.log; chown sogo:sogo /var/log/sogo/sogo.log
ok "fail2ban jails: sshd, postfix, dovecot, sogo"

# --------------------------------------------------------------- firewall ---
if [[ $USE_UFW == yes ]]; then
  info "Configuring firewall"
  SSH_PORT=$( (sshd -T 2>/dev/null || true) | awk '/^port / && !p {print $2; p=1}')
  ufw allow "${SSH_PORT:-22}/tcp" >/dev/null
  for p in 25 80 143 443 465 587 993; do ufw allow "$p/tcp" >/dev/null; done
  ufw --force enable >/dev/null
  ok "ufw: ssh(${SSH_PORT:-22}) 25 80 143 443 465 587 993 open"
fi

# --------------------------------------------------------------- services ---
info "Starting services"
for s in mysql redis-server memcached rspamd dovecot postfix "php${PHP_VERSION}-fpm" sogo apache2 fail2ban; do
  systemctl enable "$s" >/dev/null 2>&1 || true
  systemctl restart "$s"
  ok "$s $(systemctl is-active "$s")"
done

# ---------------------------------------------------------- Let's Encrypt ---
if [[ $USE_LE == yes ]]; then
  info "Requesting Let's Encrypt certificate for $MAIL_HOSTNAME"
  if /usr/local/sbin/mailroomctl cert-request "$LE_EMAIL"; then
    ok "certificate installed (auto-renews via certbot.timer)"
  else
    warn "certificate request failed - check that $MAIL_HOSTNAME points to $PUBLIC_IP,"
    warn "then use Settings → TLS certificate in the admin panel."
  fi
fi

trap - ERR
cat <<EOF

${c_ok}Mailroom installation complete.${c_off}

  1. Open the setup page:   https://$MAIL_HOSTNAME/admin/
     One-time setup token:  ${c_warn}$SETUP_TOKEN${c_off}
     (creates your admin account, first domain and mailbox, shows DNS records)

  2. Webmail:               https://$MAIL_HOSTNAME/SOGo/
     ActiveSync server:     $MAIL_HOSTNAME  (URL https://$MAIL_HOSTNAME/Microsoft-Server-ActiveSync)

  Secrets are in $SECRETS (root only). Install log: $LOG

EOF
if [[ $LAN_MODE == yes ]]; then
  cat <<EOF
  ${c_warn}Local network mode${c_off}: the server uses $PUBLIC_IP and a self-signed certificate.
  - Make mailroom resolve to $PUBLIC_IP on your network (a DNS A record
    $MAIL_HOSTNAME -> $PUBLIC_IP, or your router's local DNS).
  - Devices will warn about the certificate once; accept/trust it.
  - Going public later: forward the ports, then in the panel use
    Settings -> Server address and Settings -> TLS certificate.
EOF
else
  cat <<EOF
  Before sending mail, set the PTR (reverse DNS) of $PUBLIC_IP to $MAIL_HOSTNAME
  at your provider, and check that outbound port 25 is not blocked.
EOF
fi
