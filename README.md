# Mailroom

A one-command mail server installer for Ubuntu 24.04 LTS.

One script turns a clean Ubuntu 24.04 server into a complete mail server:

| Part | Software | What it does |
|---|---|---|
| SMTP | Postfix | Receives mail (25) and sends mail for users (465 / 587) |
| IMAP | Dovecot | Mailboxes (993 / 143), quotas, Sieve filters, vacation |
| Webmail + groupware | SOGo | Webmail, calendar, contacts, **Exchange ActiveSync**, CalDAV/CardDAV |
| Spam + DKIM | Rspamd + Redis | Spam filtering, greylisting, DKIM/ARC signing |
| Database | MySQL 8 | Domains, mailboxes, aliases, admins (`mailroom` db) + SOGo data (`sogo` db) |
| Web | Apache 2 + PHP-FPM | HTTPS, setup/admin panel, autodiscover |
| Security | Let's Encrypt, fail2ban, ufw | Trusted TLS, brute-force bans, firewall |

**Step-by-step guide:** see [INSTALL.md](INSTALL.md) (VMware VM on the LAN, behind an Apache reverse proxy, PST import, updates).

### The admin panel

Everything after the install is done from a web-based admin panel:

- **Domains, mailboxes and aliases** with quotas, mailbox sizes, a default sending address per mailbox, forwarding (keep a copy or forward only) and **blocked senders** per mailbox (to Junk or deleted).
- **DNS check** for every domain (A, MX, SPF, DKIM, DMARC with a per-domain policy), against your local DNS or the public internet.
- **Send connectors:** a smart host / cloud relay for outgoing mail, plus a second connector that hands selected domains to a mail server on the LAN (e.g. Exchange).
- **Receive connectors:** mail delivered by your own relay server, and mail refused or sent to Junk by country.
- **Certificates:** Let's Encrypt, or the certificate of your reverse proxy fetched automatically every night.
- **Statistics** for Mailroom and the relay: received, delivered, spam, refused, per day, with charts.
- **Backup** to a NAS (SMB, NFS) or a local disk: nightly snapshots of all mail, the databases and the configuration; a **Recoverable** folder for deleted mail; Trash and Junk emptied automatically; an optional **mail archive** that saves every message as an `.eml` file and zips it into the backup.
- **PST import**, logging (admin changes, mail log, relay log) and a dashboard with services, system info and a mail chart.

## Get it

```bash
git clone https://github.com/woeperbe/mailroom.git
cd mailroom
```

Or download a release as `mailroom-installer.tar.gz`; the commands below work from either.

## Before you start

1. A fresh **Ubuntu 24.04** server on **x86-64 (amd64)** with at least 4 GB RAM. SOGo is installed from the SOGo project's own repository (packagingv2.sogo.nu), because Ubuntu 24.04 does not include it.
2. A DNS **A record**: `mailroom.example.com → server IP`. It's needed for the Let's Encrypt certificate.
3. **Reverse DNS (PTR)** of the IP set to `mailroom.example.com`, at your hosting provider.
4. Outbound port **25** open. Some cloud providers block it until you ask.

## Install

```bash
cd mailroom
sudo ./install.sh --hostname mailroom --domain example.com --email you@example.com
# Local network only (internal IP, self-signed certificate):
sudo ./install.sh --hostname mailroom --domain example.com --lan --timezone Europe/Brussels
```

To update an installed server to a newer package, run `./update.sh` from the unpacked package (see INSTALL.md).

Options: `--lan`, `--ip ADDRESS`, `--timezone Europe/Brussels`, `--no-letsencrypt`, `--no-firewall`, `-y`, `--force`.
You can run the script again safely. It reuses the passwords from the first run.

At the end the installer prints a **one-time setup token**.

## Setup page

Open `https://mailroom.example.com/admin/`. The first visit runs the setup wizard:

1. Enter the setup token.
2. Create your administrator account.
3. Create the first domain and mailbox. It also creates postmaster@, abuse@ and hostmaster@ aliases.
4. You land on the domain's **DNS page**. It lists every record to publish (MX, SPF, DKIM, DMARC, autodiscover, SRV) and checks each one live.

After that the same address is the admin panel:

- **Dashboard**: service status with restart buttons, mail queue, system (Mailroom version, Linux version, uptime, disk use, memory, load), certificate status.
- **Domains**: add, disable or delete domains, mailbox limits, default quota, DKIM keys, DNS records.
- **Mailboxes**: create mailboxes, change passwords, set quotas, disable, delete; size and message count of every mailbox (sortable, with total). **Import an Outlook .pst file** from the browser (upload with progress bar, import in the background). Per mailbox **sending address** (send as the mailbox address or one of its aliases, e.g. firstname.lastname@) and **forwarding**: deliver here only, deliver here and forward a copy, or forward only — to a local address (a Mailroom mailbox or alias, or a domain of send connector 2). Deleted mail folders are moved to `/var/vmail/.deleted/`.
- **Aliases**: forwarding to internal or external addresses, multiple destinations, catch-all (`@domain`).
- **Cloud relay**: use an outside Postfix server as MX and outgoing relay, with a per-domain security checklist (DKIM, SPF, DMARC, MX, PTR, TLS) and a generated setup script for the relay server
- **Backup**: how long deleted mail stays in the **Recoverable** folder, and the nightly backup to your NAS (SMB/NFS) with test, run-now, status and restore steps.
- **Settings**: send connector 1 (all outgoing mail, direct or through a smarthost) and send connector 2 (selected domains to a server on your LAN, e.g. Exchange; Mailroom domains can be shared with it) with test e-mail buttons, incoming mail from your own relay server on another port (receive connector), server address, request or renew the Let's Encrypt certificate (optionally with `autodiscover.<domain>` names) or **use the certificate of your Apache proxy** (fetched every night), manage administrators (with "sign out everywhere" for remembered devices), audit log. The sign-in page has **Keep me signed in on this device for 30 days**.
- **Statistics**: last 7 days of connections, accepted, refused and spam mail per day (chart and table), why connections were refused and by whom, top spam signs — for Mailroom and, over a restricted SSH key, for the cloud relay.
- **Blocked countries** (Settings): move mail from sending servers in chosen countries to Junk, or refuse it (Rspamd country lookup of the real sender behind the relay); hits per country on the Statistics page.
- **Info**: client settings (ActiveSync, IMAP, SMTP, CalDAV/CardDAV, webmail, autodiscover), the ports in use and server details with software versions.

## Local network first, public later

With `--lan`, Mailroom uses the server's internal IP and a self-signed certificate. Nothing needs to be reachable from the internet.

- Make the host name resolve to the internal IP. One way is a public DNS A record such as `mailroom.example.com → 192.168.1.50`. The other is your router's local DNS. Some routers block public DNS answers that contain private IPs ("DNS rebinding protection"); then use the router's local DNS.
- Phones and mail apps warn about the certificate once. Accept or trust it.
- Mail between your own mailboxes works. Mail to and from the internet only works after you go public.

To go public: forward ports 25, 80, 443, 465, 587 and 993 on your router to the server. Then, in the panel, open **Settings → Server address** and enter your public IP, and use **Settings → TLS certificate** to get a Let's Encrypt certificate.

## Connecting clients

| Client | Settings |
|---|---|
| iPhone / Android / Outlook mobile (ActiveSync / "Exchange") | Server `mailroom.example.com`, user = full e-mail address, SSL on. Syncs mail, calendar and contacts. |
| Thunderbird, etc. | Detected automatically (autoconfig). Otherwise IMAP 993 SSL, SMTP 465 SSL. |
| Webmail | `https://mailroom.example.com/SOGo/` |
| CalDAV / CardDAV | `https://mailroom.example.com/SOGo/dav/` |

Desktop Outlook can also connect with ActiveSync (Exchange ActiveSync account type), which syncs mail, calendar and contacts. Otherwise use IMAP for mail only.

## Send connectors

- **Send connector 1** (Settings): all outgoing mail directly, or through a smarthost / your cloud relay.
- **Send connector 2** (Settings): mail for the domains you list goes to a server on your LAN, e.g. Exchange at `192.168.1.30`, either to a fixed address or to the MX in your local DNS. See INSTALL.md, step 10.

## Importing an Outlook .pst file

In the admin panel: Mailboxes → Edit → **Import an Outlook .pst file** (upload with progress bar, import in the background). Or from the command line:

Copy the .pst file to the server, then run:

```bash
sudo mailroomctl import-pst john@example.com ~/archive.pst            # into a new folder "PST import - archive"
sudo mailroomctl import-pst john@example.com ~/archive.pst --merge    # Inbox/Sent/Deleted/Drafts/Junk into the existing folders
```

- The PST's folder structure and the original dates are kept. Imported mail is marked as read; add `--unread` to keep it unread.
- English, Dutch, French and German Outlook folder names are recognised for `--merge`.
- Contacts and calendar items are saved next to the PST as `contacts.vcf` and `calendar.ics`. Import them in webmail through the Address Book or Calendar menu → **Import**.
- Importing the same PST twice creates duplicates. Password-protected PST files are not supported.

## How it fits together

- Mailbox passwords are stored once in MySQL as `{SHA512-CRYPT}` hashes. Dovecot reads them directly. SOGo reads them through the `sogo.sogo_users` view, so a password changed in webmail also works in IMAP and ActiveSync.
- Postfix looks up domains, mailboxes and aliases in MySQL (`/etc/postfix/sql/*.cf`) and delivers to Dovecot over LMTP.
- The web panel runs as `www-data`. Its only root access is `/usr/local/sbin/mailroomctl`, through sudo, and that helper validates every argument. The helper handles DKIM keys, mail folders, service restarts and certificates.
- Mail that Rspamd marks as spam goes to the user's **Junk** folder.

## Files

| Path | Content |
|---|---|
| `/etc/mailroom/mailroom.env` | Generated DB and service passwords (root only) |
| `/etc/mailroom/config.php` | Panel configuration |
| `/var/www/mailroom/` | Panel and autodiscover code |
| `/var/vmail/<domain>/<user>/Maildir` | Mail storage |
| `/var/lib/rspamd/dkim/` | DKIM private keys |
| `/var/log/mailroom-install.log` | Installer log |
| `/var/log/mail.log`, `/var/log/sogo/sogo.log` | Service logs |

## Backups

- **Deleted mail:** permanently deleted messages go to a folder **Recoverable** in the same mailbox first and stay there 30 days (changeable under **Backup** in the admin panel).
- **DNS check from the internet:** `sudo mailroom-dnscheck <domain>` (or `--all`) compares the records with a public DNS server, next to the panel's check with the local DNS.
- **Nightly backup:** admin panel → **Backup**: an SMB or NFS share on a NAS, or a local folder. Each night a dated folder with both databases, the configuration and all mail; unchanged messages are hard-linked, so extra days cost little space. Restore steps are in [INSTALL.md](INSTALL.md), step 12.
- **Blocked senders:** per mailbox, on the mailbox page: addresses or whole domains whose mail goes to Junk or is deleted.
- **Mail archive:** admin panel → **Backup → Mail archive**. Every message that passes through Mailroom is saved as an `.eml` text file; each nightly backup zips them into `mail-archive/mail-archive-YYYY-MM-DD.zip` on the NAS and empties the local folder.

## License

Mailroom is released under the [MIT License](LICENSE). It installs and configures third-party software (Postfix, Dovecot, SOGo, Rspamd, MySQL, Apache and others), each under its own license.
