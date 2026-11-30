#!/usr/bin/env bash
# =============================================================================
#  Mailroom update: apply a newer package to a running server.
#  Keeps all mail, mailboxes, settings and passwords.
#
#  Usage (as root, from the unpacked package folder):  ./update.sh
# =============================================================================
set -Eeuo pipefail

SRC_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
ENV_FILE=/etc/mailroom/mailroom.env
WEB_DIR=/var/www/mailroom
SITE=/etc/apache2/sites-available/mailroom.conf

c_info=$'\e[1;34m'; c_ok=$'\e[1;32m'; c_err=$'\e[1;31m'; c_off=$'\e[0m'
info() { echo "${c_info}==>${c_off} $*"; }
ok()   { echo "${c_ok}  ✓${c_off} $*"; }
die()  { echo "${c_err}ERROR:${c_off} $*" >&2; exit 1; }
trap 'die "failed at line $LINENO"' ERR

[[ $EUID -eq 0 ]] || die "run as root"
[[ -r $ENV_FILE ]] || die "$ENV_FILE not found - is Mailroom installed? (use install.sh for a new server)"
# shellcheck disable=SC1090
source "$ENV_FILE"

info "Installing missing packages"
export DEBIAN_FRONTEND=noninteractive
apt-get install -y -q pst-utils libsasl2-modules python3 rsync cifs-utils nfs-common zip unzip >/dev/null
ok "packages up to date"

PHP_VERSION=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
PHP_FPM_SOCK=/run/php/php${PHP_VERSION}-fpm.sock
SOGO_RESOURCES=$(find /usr/lib /usr/local/lib -type d -path '*SOGo/WebServerResources' -print -quit 2>/dev/null || true)
[[ -n $SOGO_RESOURCES ]] || die "SOGo WebServerResources not found"
export MAIL_HOSTNAME PHP_FPM_SOCK SOGO_RESOURCES

render() { # src dst
  local tmp; tmp=$(mktemp)
  perl -pe 's/\{\{(\w+)\}\}/defined $ENV{$1} ? $ENV{$1} : die "undefined template variable $1\n"/ge' "$1" > "$tmp"
  install -m 0644 "$tmp" "$2"; rm -f "$tmp"
}

info "Checking file permissions for Rspamd"
# earlier versions wrote some Rspamd files readable for root only: Rspamd then fails at the next start
# mail from the relay port: never refused by Rspamd (that made the relay bounce spam to forged senders)
"$SRC_DIR/bin/mailroomctl" inbound-fixup || true
# blocked countries "refuse": rewrite the rule (score instead of a forced reject, see above)
if [[ -r /etc/mailroom/geo.state ]]; then
  read -r gmode gcodes < /etc/mailroom/geo.state || true
  # shellcheck disable=SC2086
  if [[ ${gmode:-} == reject && -n ${gcodes:-} ]]; then "$SRC_DIR/bin/mailroomctl" geo-set reject $gcodes >/dev/null || true; fi
fi
find /etc/rspamd/local.d /etc/rspamd -maxdepth 1 -type f \( -name "*.conf" -o -name "*.map" -o -name "*.inc" \) -exec chmod a+r {} + 2>/dev/null || true
systemctl is-active --quiet rspamd || systemctl restart rspamd || true
ok "Rspamd files readable"

info "Updating the database and Postfix lookups"
bash "$SRC_DIR/sql/migrate.sh" "${DB_NAME:-mailroom}"
sed "s/mailroom\./\`${DB_NAME:-mailroom}\`./g" "$SRC_DIR/sql/sogo.sql" | mysql --protocol=socket -uroot "${DB_SOGO_NAME:-sogo}"
export DB_NAME DB_MAIL_USER DB_MAIL_PASS
for f in "$SRC_DIR"/templates/postfix/mysql-*.cf; do
  tmp=$(mktemp)
  perl -pe 's/\{\{(\w+)\}\}/defined $ENV{$1} ? $ENV{$1} : die "undefined template variable $1\n"/ge' "$f" > "$tmp"
  install -m 0640 -o root -g postfix "$tmp" "/etc/postfix/sql/$(basename "$f")"; rm -f "$tmp"
done
# shared domains for send connector 2 (local mailboxes here, the rest to the LAN server)
rd=$(postconf -hx relay_domains)
if [[ -z ${rd// /} ]]; then
  postconf -e "relay_domains = mysql:/etc/postfix/sql/mysql-relay-domains.cf"
elif [[ $rd != *mysql-relay-domains.cf* ]]; then
  echo "  note: relay_domains is already set ($rd) - shared domains for send connector 2 are not enabled"
fi
tm=$(postconf -hx transport_maps)
if [[ $tm != *mysql-transport-shared.cf* ]]; then
  postconf -e "transport_maps = mysql:/etc/postfix/sql/mysql-transport-shared.cf${tm:+, $tm}"
fi
# shared domains: check unknown addresses with the LAN server before accepting them (no backscatter)
rr=$(postconf -hx smtpd_recipient_restrictions)
if [[ $rr != *mysql-shared-verify.cf* && $rr == *reject_unauth_destination* ]]; then
  postconf -e "smtpd_recipient_restrictions = ${rr/reject_unauth_destination/reject_unauth_destination, check_recipient_access mysql:/etc/postfix/sql/mysql-shared-verify.cf}"
fi
systemctl reload postfix
ok "database and Postfix lookups up to date (forwarding, shared domains, recipient check)"

info "Updating admin panel and web files"
cp -a "$SRC_DIR/web/admin/."  "$WEB_DIR/admin/"
cp -a "$SRC_DIR/web/app/."    "$WEB_DIR/app/"
cp -a "$SRC_DIR/web/public/." "$WEB_DIR/public/"
chown -R root:root "$WEB_DIR"
find "$WEB_DIR" -type f -exec chmod 0644 {} +
ok "web files updated"

info "Updating helper commands"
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
ok "mailroomctl, PST import and backup script updated"

info "Updating Dovecot (recoverable deleted mail)"
DOVECOT_CONF=/etc/dovecot/dovecot.conf
RECOVER_DAYS=$(sed -n 's/^[[:space:]]*autoexpunge = \([0-9]*\)d.*/\1/p' "$DOVECOT_CONF" | head -n1 || true)
RECOVER_DAYS=${RECOVER_DAYS:-30}
if [[ -f /usr/share/dovecot/dh.pem ]]; then DOVECOT_SSL_DH="ssl_dh = </usr/share/dovecot/dh.pem"; else DOVECOT_SSL_DH=""; fi
export RECOVER_DAYS DOVECOT_SSL_DH VMAIL_UID PRIMARY_DOMAIN
# the blocked-senders script must exist before Dovecot reads its configuration
install -d -m 0755 /etc/dovecot/sieve
if [[ ! -f /etc/dovecot/sieve/blocked-senders.sieve ]]; then
  printf '# Blocked senders per mailbox - written by the Mailroom admin panel\n' > /etc/dovecot/sieve/blocked-senders.sieve
  chmod 0644 /etc/dovecot/sieve/blocked-senders.sieve
  sievec /etc/dovecot/sieve/blocked-senders.sieve
fi
cp -a "$DOVECOT_CONF" "$DOVECOT_CONF.bak"
render "$SRC_DIR/templates/dovecot/dovecot.conf" "$DOVECOT_CONF"
if ! doveconf -n >/dev/null 2>&1; then
  doveconf -n >/dev/null || true
  mv "$DOVECOT_CONF.bak" "$DOVECOT_CONF"
  die "the new Dovecot configuration has an error - the previous one was restored"
fi
systemctl reload dovecot
ok "Dovecot reloaded (deleted mail kept $RECOVER_DAYS days in \"Recoverable\")"

info "Updating the Apache site"
a2enmod -q ssl proxy proxy_http proxy_fcgi headers rewrite setenvif alias substitute filter >/dev/null
cp -a "$SITE" "$SITE.bak"
render "$SRC_DIR/templates/apache/mailroom.conf" "$SITE"
if ! apache2ctl configtest >/dev/null 2>&1; then
  apache2ctl configtest || true
  mv "$SITE.bak" "$SITE"
  die "the new Apache configuration has an error - the previous one was restored"
fi
systemctl reload apache2 "php${PHP_VERSION}-fpm"
ok "Apache reloaded"

trap - ERR
echo
echo "${c_ok}Mailroom updated.${c_off} Reload the admin page in your browser (Ctrl+F5 once)."
