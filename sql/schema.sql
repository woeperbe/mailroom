-- Mailroom schema (database: mailroom)
-- Passwords for mailboxes are stored as {SHA512-CRYPT}$6$... so that
-- Dovecot, SOGo and the admin panel all understand the same hash.

CREATE TABLE IF NOT EXISTS domain (
  domain          VARCHAR(255) NOT NULL PRIMARY KEY,
  description     VARCHAR(255) NOT NULL DEFAULT '',
  max_mailboxes   INT UNSIGNED NOT NULL DEFAULT 0,          -- 0 = unlimited
  default_quota   BIGINT UNSIGNED NOT NULL DEFAULT 0,       -- bytes, 0 = unlimited
  dkim_selector   VARCHAR(63)  NOT NULL DEFAULT 'mail',
  lan_shared      TINYINT(1)   NOT NULL DEFAULT 0,          -- 1 = shared with the server of send connector 2
  dmarc_policy    VARCHAR(10)  NOT NULL DEFAULT 'quarantine', -- suggested DMARC record: none | quarantine | reject
  dmarc_align     CHAR(1)      NOT NULL DEFAULT 's',          -- DKIM/SPF alignment: s(trict) | r(elaxed)
  active          TINYINT(1)   NOT NULL DEFAULT 1,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mailbox (
  username        VARCHAR(255) NOT NULL PRIMARY KEY,         -- full e-mail address
  password        VARCHAR(255) NOT NULL,
  name            VARCHAR(255) NOT NULL DEFAULT '',
  local_part      VARCHAR(64)  NOT NULL,
  domain          VARCHAR(255) NOT NULL,
  quota           BIGINT UNSIGNED NOT NULL DEFAULT 0,       -- bytes, 0 = unlimited
  active          TINYINT(1)   NOT NULL DEFAULT 1,
  forward_to      VARCHAR(255) NOT NULL DEFAULT '',          -- forwarding address (local domains only)
  forward_mode    VARCHAR(8)   NOT NULL DEFAULT 'local',     -- local | both | forward
  send_as         VARCHAR(255) NOT NULL DEFAULT '',          -- default From address ('' = the mailbox address)
  blocked_senders TEXT         NULL,                         -- blocked senders, one per line (user@dom or @dom)
  block_mode      VARCHAR(8)   NOT NULL DEFAULT 'junk',      -- junk | discard
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_mailbox_domain (domain),
  CONSTRAINT fk_mailbox_domain FOREIGN KEY (domain) REFERENCES domain(domain)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS alias (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  address         VARCHAR(255) NOT NULL,                     -- user@domain or @domain (catch-all)
  goto            TEXT         NOT NULL,                     -- comma separated destinations
  domain          VARCHAR(255) NOT NULL,
  active          TINYINT(1)   NOT NULL DEFAULT 1,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_alias_address (address),
  KEY idx_alias_domain (domain),
  CONSTRAINT fk_alias_domain FOREIGN KEY (domain) REFERENCES domain(domain)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username        VARCHAR(64)  NOT NULL UNIQUE,
  password        VARCHAR(255) NOT NULL,                     -- PHP password_hash()
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login      DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Keep me signed in" on the admin panel: one row per remembered browser
CREATE TABLE IF NOT EXISTS admin_remember (
  selector        CHAR(24)     NOT NULL PRIMARY KEY,
  token_hash      CHAR(64)     NOT NULL,                     -- sha256 of the secret part of the cookie
  admin_id        INT UNSIGNED NOT NULL,
  expires         DATETIME     NOT NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_agent      VARCHAR(255) NOT NULL DEFAULT '',
  CONSTRAINT fk_remember_admin FOREIGN KEY (admin_id) REFERENCES admin(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  name            VARCHAR(64)  NOT NULL PRIMARY KEY,
  value           TEXT         NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ts              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  admin           VARCHAR(64)  NOT NULL,
  action          VARCHAR(64)  NOT NULL,
  details         TEXT         NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
