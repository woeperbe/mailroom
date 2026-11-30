#!/usr/bin/env bash
# Brings an existing Mailroom database up to the current schema (safe to run again).
#   usage: migrate.sh DBNAME      (as root, uses the MySQL root socket login)
set -euo pipefail
DB=$1
sqlq() { mysql --protocol=socket -uroot "$@"; }
add_col() { # table column definition
  local n
  n=$(sqlq -N -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$DB' AND TABLE_NAME='$1' AND COLUMN_NAME='$2'")
  if [[ $n == 0 ]]; then
    sqlq "$DB" -e "ALTER TABLE \`$1\` ADD COLUMN \`$2\` $3"
    echo "  added $1.$2"
  fi
}
add_col mailbox forward_to   "VARCHAR(255) NOT NULL DEFAULT '' AFTER active"
add_col mailbox forward_mode "VARCHAR(8) NOT NULL DEFAULT 'local' AFTER forward_to"
add_col domain lan_shared "TINYINT(1) NOT NULL DEFAULT 0 AFTER dkim_selector"
# admin "keep me signed in" tokens (table added in 1.8)
sqlq "$DB" -e "CREATE TABLE IF NOT EXISTS admin_remember (
  selector CHAR(24) NOT NULL PRIMARY KEY, token_hash CHAR(64) NOT NULL, admin_id INT UNSIGNED NOT NULL,
  expires DATETIME NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, user_agent VARCHAR(255) NOT NULL DEFAULT '',
  CONSTRAINT fk_remember_admin FOREIGN KEY (admin_id) REFERENCES admin(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
add_col mailbox send_as "VARCHAR(255) NOT NULL DEFAULT '' AFTER forward_mode"
add_col domain dmarc_policy "VARCHAR(10) NOT NULL DEFAULT 'quarantine' AFTER lan_shared"
add_col domain dmarc_align "CHAR(1) NOT NULL DEFAULT 's' AFTER dmarc_policy"
add_col mailbox blocked_senders "TEXT NULL AFTER send_as"
add_col mailbox block_mode "VARCHAR(8) NOT NULL DEFAULT 'junk' AFTER blocked_senders"
