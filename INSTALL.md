# Mailroom: installation guide

Step-by-step installation of Mailroom on a VMware virtual machine on the local network, behind an existing Apache reverse proxy.

The examples use this setup. Replace the values with your own where they differ.

| What | Example value |
|---|---|
| Mail domain | `example.com` |
| Server name | `mail.example.com` |
| Mailroom VM IP | `192.168.1.20` |
| Apache proxy IP | `192.168.1.10` (use your proxy's real IP) |
| Internal names for mail apps | `imap.example.com`, `smtp.example.com` |

---

## 1. Create the virtual machine

In VMware:

- **CPU / RAM:** 2 vCPUs, 4 GB RAM
- **Disk:** 40 GB or more
- **Network adapter:** Bridged (the VM gets its own address on the LAN)

Install **Ubuntu Server 24.04 LTS (x86-64)**:

- Choose **Ubuntu Server (minimized)**.
- Network: set a **static IP**, e.g. `192.168.1.20/24`, with your router as gateway. Pick an address outside the router's DHCP range.
- Server name: `mailroom`
- Tick **Install OpenSSH server**.
- Don't select any extra snaps.

After the first boot:

```bash
sudo apt update && sudo apt full-upgrade -y && sudo reboot
```

Then take a **VMware snapshot** called "Clean Ubuntu". You can always return to it to start over.

---

## 2. Install Mailroom

Copy the package from your PC to the VM (Windows terminal / PowerShell):

```
scp mailroom-installer.tar.gz root@192.168.1.20:/root/
```

On the VM, as root:

```bash
cd /root
tar xzf mailroom-installer.tar.gz && cd mailroom
./install.sh --hostname mailroom --domain example.com --lan --timezone Europe/Brussels
```

- `--lan` uses the VM's internal IP and a self-signed certificate. Nothing has to be reachable from the internet.
- The install takes about 5–10 minutes. It ends with **"Mailroom installation complete."** and a **one-time setup token**. Write the token down.
- If it stops with an error, copy `/var/log/mailroom-install.log` off the VM before reverting the snapshot.

Take a **snapshot** called "Mailroom installed".

---

## 3. Make the name work on your network

`mail.example.com` must resolve to the right machine inside your network:

- **With the Apache proxy (recommended):** point `mail.example.com` to the **proxy** in your local DNS (router), so web and ActiveSync use the proxy's real certificate.
- **Without the proxy:** point it to `192.168.1.20`.
- For mail apps that use IMAP/SMTP, add `imap.example.com` and `smtp.example.com` → `192.168.1.20`.

On a Windows PC you can also edit `C:\Windows\System32\drivers\etc\hosts` (open Notepad as administrator) and add for example:

```
192.168.1.20   imap.example.com smtp.example.com
```

---

## 4. Setup page

Open `https://mail.example.com/admin/`, or `https://192.168.1.20/admin/` before the name works. Accept the certificate warning if you're connecting directly to the VM.

The setup wizard asks for:

1. The **setup token** from step 2.
2. An **administrator** user name and password.
3. The **domain**: `example.com`.
4. The **first mailbox**, e.g. `john` with its password. Leave "create postmaster@, abuse@, hostmaster@" ticked.

Then add the other mailboxes on the **Mailboxes** page. There's no limit on the number.

Use the **☾ Dark mode / ☀ Light mode** button at the top right to switch the theme.

---

## 5. Apache reverse proxy

The proxy handles the real certificate and the internet traffic for web and ActiveSync. The config file is in the package under `extras/apache-proxy/mail.example.com.conf`.

On the **proxy server**:

```bash
# certificate first (public DNS for mail.example.com must point to your public IP)
sudo certbot certonly --apache -d mail.example.com

# install the site
sudo cp mail.example.com.conf /etc/apache2/sites-available/
sudo a2enmod ssl proxy proxy_http headers rewrite
sudo a2ensite mail.example.com
sudo apache2ctl configtest && sudo systemctl reload apache2
```

- If `configtest` complains about `/etc/letsencrypt/options-ssl-apache.conf`, remove that line from the file.
- The admin panel (`/admin`) is only reachable from `192.168.1.x` through the proxy.
- Certificate renewal runs automatically with certbot's timer, like your other sites.

### On Mailroom: never ban the proxy

All web logins arrive from the proxy's IP. Tell fail2ban to trust it, so a few wrong passwords never lock everyone out:

```bash
sed -i 's#^ignoreip = .*#ignoreip = 127.0.0.1/8 ::1 192.168.1.10#' /etc/fail2ban/jail.d/mailroom.local
systemctl restart fail2ban
fail2ban-client get sogo-auth ignoreip      # should list 192.168.1.10
```

If the proxy was already banned: `fail2ban-client unban 192.168.1.10`

---

## 6. Certificate names for IMAP/SMTP (optional)

Mail apps that connect directly to Mailroom (`imap.example.com`, `smtp.example.com`) see Mailroom's self-signed certificate. To include those names in it:

```bash
openssl req -x509 -newkey rsa:2048 -nodes -days 825 \
  -keyout /etc/ssl/mailroom/selfsigned.key -out /etc/ssl/mailroom/selfsigned.crt \
  -subj "/CN=mail.example.com" \
  -addext "subjectAltName=DNS:mail.example.com,DNS:imap.example.com,DNS:smtp.example.com,IP:192.168.1.20"
systemctl reload postfix dovecot apache2
```

---

## 7. Connect your devices

| Device / app | Settings |
|---|---|
| **iPhone (ActiveSync)** | Settings → Mail → Accounts → Add Account → **Microsoft Exchange**. E-mail: `john@example.com`. Server: `mail.example.com`. User name: the full e-mail address. Syncs mail, calendar and contacts. To sync older mail too: account → *Mail Days to Sync*. |
| **Webmail** | `https://mail.example.com/SOGo/` |
| **Outlook desktop (ActiveSync)** | Add an account of type **Exchange ActiveSync**. Server: `mail.example.com`. User name: the full e-mail address. Syncs mail, calendar and contacts. |
| **Mail apps (internal)** | Incoming: `imap.example.com`, port 993, SSL/TLS. Outgoing: `smtp.example.com`, port 465, SSL/TLS. User name: the full e-mail address. |
| **Calendar / contacts apps** | CalDAV/CardDAV: `https://mail.example.com/SOGo/dav/` |

---

## 7b. Forwarding a mailbox

On a mailbox's page (Mailboxes → Edit), or already when you create it, choose under **Delivery**:

- **Deliver to this mailbox only**: no forwarding (default).
- **Deliver to this mailbox and forward a copy**.
- **Forward only**: nothing is kept in this mailbox.

The forwarding address must be on a local domain: an existing mailbox or alias on Mailroom, or an address on a domain of send connector 2 (for example `john.smith@example.com` on Exchange). Forwarding loops (a → b → a, also through aliases) are refused. Mail sent to the mailbox's aliases follows the same forwarding. If you delete the mailbox or alias that others forward to, their forwarding is switched off.

## 8. Import an Outlook .pst file

**From the admin panel (easiest):** Mailboxes → Edit → **Import an Outlook .pst file**. Choose the file, choose *in the existing folders* (Inbox, Sent, … — like `--merge`) or *in a separate folder*, and click **Upload and import**. Keep the page open during the upload (a progress bar shows the speed); the import itself then runs on the server in the background, one at a time, and the page shows its status, the number of messages and the log. Contacts and calendar items appear as `contacts.vcf` / `calendar.ics` download links to import in the webmail. The server needs free disk space of about 4× the PST size during the import; the uploaded PST is deleted afterwards.

**From the command line:** copy the PST to the VM (from Windows):

```
scp "C:\Users\John\Documents\archive.pst" root@192.168.1.20:/root/
```

On the VM, take a **snapshot** first, then:

```bash
mailroomctl import-pst john@example.com /root/archive.pst --merge
```

- `--merge` puts Inbox, Sent Items, Deleted Items, Drafts and Junk into the matching Mailroom folders (English, Dutch, French and German names), and creates all other folders at the top level.
- Without `--merge`, everything goes into a separate folder "PST import - MBU".
- Dots in folder names are replaced with `_`; for example "CPM 2.2" becomes "CPM 2_2".
- Imported mail is marked as read (add `--unread` to keep it unread).
- **Don't run the same PST twice**: that creates duplicates.

Optional: remove Outlook's internal folders afterwards:

```bash
U=john@example.com
doveadm mailbox delete -u $U -r -s "Recoverable Items/Deletions" "Recoverable Items"
doveadm mailbox delete -u $U -r -s "Sync Issues/Local Failures" "Sync Issues"
```

**Contacts and calendar** are saved next to the PST, in `/root/MBU-contacts-calendar/`. Copy them to your PC:

```
scp root@192.168.1.20:/root/MBU-contacts-calendar/* .
```

Then in webmail:

- Address Book → menu (⋮) → **Import** → `contacts.vcf`
- Calendar → menu (⋮) next to the calendar → **Import** → `calendar.ics`

Finally, delete the PST from the server: `rm /root/archive.pst`

---

## 9. Updating a running server

Copy the newer `mailroom-installer.tar.gz` to `/root` on the VM, then:

```bash
cd /root && tar xzf mailroom-installer.tar.gz && cd mailroom
./update.sh
```

`update.sh` installs any missing packages and updates the admin panel, helper commands and Apache site. If the new Apache configuration has an error, it puts the old one back. Mail, mailboxes, settings and passwords are kept. Afterwards reload the admin page once with Ctrl+F5.

## 9b. Home screen icon

The setup page and the webmail both carry the Mailroom icon. On the iPhone, open the page in Safari → Share → **Add to Home Screen**. The setup page is named "Mailroom" and the webmail "Webmail"; you can rename them in that dialog. If the iPhone still shows an old icon, remove the bookmark and add it again; iOS caches icons.

---

### Certificate from your Apache proxy (instead of self-signed)

If an Apache proxy with Let's Encrypt sits in front of Mailroom, Mailroom can use the proxy's certificate itself (web on the LAN, IMAP, SMTP). In **Settings → Use the certificate of your Apache proxy**:

1. Click **Create Mailroom's key**.
2. Copy the `authorized_keys` line shown and add it on the proxy to `/root/.ssh/authorized_keys`. That key can only print the certificate files, only from Mailroom's IP; no shell.
3. Enter the proxy's LAN IP, the SSH user (`root`) and the certificate name (see `certbot certificates` on the proxy), then **Save and fetch now**.

Mailroom checks that the certificate matches its host name and its key before installing it, fetches it every night (renewals are picked up automatically) and reloads Postfix, Dovecot and Apache only when it changed. **Stop using the proxy certificate** switches back.

## 10. Going public later

Mail to and from the internet needs:

1. **Router port forwarding** to `192.168.1.20`: 25, 465, 587 and 993. Ports 80 and 443 stay on the proxy.
2. **Public DNS** for `example.com`. The admin panel lists every record with a live status check: A, MX, SPF, DKIM, DMARC and autodiscover. Change the MX record last, after testing.
3. In the panel, **Settings → Server address**: enter your public IP.
4. **Reverse DNS (PTR)** of your public IP set to `mail.example.com`, and outbound port 25 open. Many home internet connections block it; in that case use a smarthost (below).

### Sending through a smarthost (send connector)

In the admin panel, open **Settings → Send connector 1** and fill in:

| Field | Example |
|---|---|
| Smarthost address | your provider's relay, e.g. `relay.example.net` |
| Port | `587` |
| Security | STARTTLS for port 587, SSL/TLS for port 465, None only for port 25 when the provider requires it |
| User name / password | the login your provider gives you; leave empty if the relay doesn't need one |

Click **Save smarthost**, then use **Send test e-mail** to an outside address (e.g. Gmail). The panel shows the smarthost's answer: `status=sent` means it worked.

- The password is stored only in Postfix's protected file `/etc/postfix/sasl_passwd` (root only). To change other fields later, leave the password empty to keep it.
- Add the smarthost to the SPF record of `example.com`, as your provider describes (usually an `include:` part).
- Some relays only accept mail from the address you log in with; check your provider's rules if the test is refused.
- **Stop using the smarthost** switches back to direct delivery.

### Send connector 2: domains on another server in your LAN (e.g. Exchange)

Like an Exchange send connector with an address space: mail from Mailroom users to the domains you list goes straight to a mail server on your network; everything else keeps using send connector 1.

In **Settings → Send connector 2**:

| Field | Example |
|---|---|
| Mailroom domains to share | tick a domain that exists on Mailroom **and** on Exchange, e.g. `example.com` |
| Other domains | domains that only exist on the LAN server, e.g. `example.org` |
| Deliver to | **A fixed mail server**: `192.168.1.30`, port `25` — or **MX record lookup in the local DNS** (only if your LAN DNS has an internal MX for those domains) |
| Security | STARTTLS when offered (works with Exchange's self-signed certificate) |

After saving, the table shows for each domain where Mailroom will deliver it. **LAN** means a private address; **check** means the domain resolves to a public address (wrong DNS, or no internal MX) — then use a fixed server. Send a test e-mail to an address on Exchange to confirm (`status=sent ... relay=192.168.1.30`).

- **Shared domain** (ticked Mailroom domain), like an Exchange *internal relay* domain: addresses that are a mailbox on Mailroom are delivered here; every other address of that domain goes to the LAN server. Aliases on Mailroom keep working. Mailroom accepts any address in a shared domain and lets Exchange reject the unknown ones.
- Send connector 1 has no domain list: it is the `*` address space and handles everything that send connector 2 does not.
- Exchange accepts this mail with its default receive connector (anonymous, port 25, for its accepted domains). If Exchange marks it as spam or refuses it, add a receive connector on Exchange for Mailroom's IP (`192.168.1.20`) with *Externally secured* / *Anonymous users* permissions.
- **Remove send connector 2** sends these domains through send connector 1 again.

---

## 11. Using your own cloud relay server (port 25 blocked at home)

A Postfix server in the cloud is the public face of your mail (the MX). It can keep serving your current setup (e.g. Exchange) while you test Mailroom, and you switch domains one at a time.

```
Internet ──25──▶ relay ──2525──▶ router ──▶ Exchange    (domains not switched yet)
                       ──2526──▶ router ──▶ Mailroom    (domains switched to Mailroom)
Mailroom ──port of your choice──▶ relay ──25──▶ Internet
```

### On Mailroom: the Cloud relay page

| Field | Example | Notes |
|---|---|---|
| Relay server host name / IP | `relay.example.com` / its public IP | |
| Incoming: address | your home public IP or DynDNS name | where the relay delivers |
| Incoming: port | `2526` | **use another port than Exchange** during the test; forward it on your router to Mailroom |
| Incoming: security | TLS required / TLS when available / No encryption | |
| Outgoing: relay port | e.g. `2525` or `2587` | |
| Outgoing: security | STARTTLS / SSL/TLS / No encryption | like the send connector |
| Home public IPv4 | `203.0.113.10` | the only address allowed to send through the relay |
| *Port already exists on the relay* | ticked | use the port Exchange sends through today; no new listener is created |
| Domains routed to Mailroom | none at first | tick a domain when you're ready to switch it |

**Save and apply on Mailroom** applies both directions on Mailroom straight away.

### On the relay: the Relay server setup tab

The **Relay server setup** tab (next to *Mailroom side*) shows what the relay needs, based on what you filled in.

**Options: keep or change.** For each setting that would affect *all* mail on the relay, you choose. **Keep current** is the default.

| Option | Choices |
|---|---|
| Unknown recipients (routed domains only) | reject at the relay by asking Mailroom (recommended) / accept everything as now |
| TLS certificate | keep the current one / use the Let's Encrypt certificate of the relay |
| Maximum message size | keep / raise to 50 MB |
| TLS version | keep / require TLS 1.2 or newer |

A **summary** lists what changes on the relay and what stays as it is.

**A. Automatic.** Download `mailroom-cloud-relay.sh` and run it as root on the relay:

```
bash mailroom-cloud-relay.sh            # apply / update
bash mailroom-cloud-relay.sh --remove   # back to the relay's original settings
```

It backs up `main.cf`/`master.cf`, adds only Mailroom's entries (Mailroom's routes come first, so they win for the ticked domains), runs `postfix check` and puts the backup back on a problem. If a new outgoing port is already in use, it stops. `--remove` restores the original values exactly.

**B. Manual, step by step.** Every file with its path and contents, each with a **Copy** button:

1. backup commands,
2. the map files in `/etc/postfix/mailroom/` and the `postmap` commands,
3. the `main.cf` settings: a table, plus `postconf` commands that keep your existing values,
4. the `master.cf` block for the outgoing port, and the firewall rule,
5. check and reload,
6. tests,
7. undo.

**A typical switch:**

1. **Test phase.** Save with no domains ticked and run the script. Nothing changes for Exchange. Test sending from Mailroom (Settings → Send test e-mail).
2. **Switch.** Tick `example.com`, save, download the script again and run it. New mail for example.com now goes to Mailroom.
3. **Back** (if needed). Untick the domain and run the new script, or run `--remove`.

During the test, mail that Mailroom sends to example.com addresses stays in Mailroom (it's a local domain there); only external recipients go through the relay.

### Security per domain

The **Security checklist** on the Cloud relay page checks live for every domain:

- **DKIM:** Mailroom signs every outgoing message. While Exchange still sends for a domain, keep Exchange's DKIM record too; each uses its own selector. The relay must not change the messages.
- **SPF:** must allow the relay. **DMARC:** present. **MX:** points to the relay.
- **Relay server:** its A record and reverse DNS (PTR) must match.
- **TLS:** the security you chose for both connections.

## 11b. Statistics (Mailroom and the cloud relay)

**Statistics** in the admin panel shows the last 7 days from the mail logs: connections, accepted, refused and spam mail per day, the reasons for refusals, the most refused IP addresses and the top spam signs. Mailroom's own numbers work right away.

For the relay (which refuses most spam before it ever reaches Mailroom), on the Statistics page:

1. **Create Mailroom's key**.
2. Paste the shown block in a root shell on the relay: it installs `/usr/local/sbin/mailroom-mailstats` (reads the mail logs, prints counts only).
3. Add the shown line to `/root/.ssh/authorized_keys` on the relay. The key can only run that script, only from your home IP.
4. Enter the relay address and **Save and read the statistics**.

If your home IP changes, update the `from="…"` part of that line on the relay.

## 12. Deleted mail and backups

### Recoverable folder

Every mailbox has a folder **Recoverable**. When someone empties the Trash or deletes a message permanently (on the iPhone, in Outlook or in the webmail), Dovecot first moves it there. To get it back, open **Recoverable** and drag the message to the Inbox. Messages are removed from it automatically after 30 days; change that in the admin panel under **Backup → Deleted mail** (7 to 90 days). The folder does not count towards the quota.

On a server installed before this version, run `./update.sh` from the new package to switch it on.

### Nightly backup to the NAS

Prepare the NAS first:

- **Synology / QNAP / Windows (SMB):** create a shared folder (e.g. `backup`) and a user with read/write permission on it.
- **NFS:** export a folder and allow Mailroom's LAN IP read/write access with *map root to admin* / `no_root_squash`.

Then in the admin panel, **Backup**:

1. Destination **SMB share**, share `//192.168.1.x/backup` (the NAS IP is more reliable than its name), subfolder `mailroom`, the NAS user name and password.
2. Pick the time (default 02:30) and how many daily backups to keep.
3. Click **Save & test connection**. The test mounts the share, writes a test file and checks whether the share supports hard links.
4. Click **Run backup now** for the first backup (the first one copies all mail and takes a while), then reload the page later to see the result.

Every night this gives a folder per day on the NAS:

```
backup/mailroom/2026-11-19/databases.sql.gz   both databases (mailboxes, aliases, settings, SOGo calendars/contacts)
                           config.tar.gz      /etc/mailroom, Postfix, Dovecot, SOGo, Rspamd, DKIM keys, certificates
                           vmail/             all mail, one file per message
```

Unchanged messages are hard links to the previous day, so 30 days of backups take little more than one copy plus the new mail. If the share does not support hard links, the mail is kept as one mirror in `vmail-mirror/` (the test tells you which).

Log: `/var/log/mailroom-backup.log`. From the command line: `sudo mailroom-backup test` or `sudo mailroom-backup run`.

**Spam that comes in through the relay is never refused by Mailroom.** The relay has already accepted it, so a refusal here would make the relay send a bounce to the (usually forged) sender. Postfix marks the relay port with `milter_macro_daemon_name=mailroom-relay-in`, and `/etc/rspamd/local.d/settings.conf` (written by Mailroom) switches off Rspamd's "reject" action for that mail: it gets the spam header and goes to Junk. The same applies to blocked countries set to "refuse": only mail sent straight to Mailroom is refused.

### Blocked senders per mailbox

Admin panel → **Mailboxes → (mailbox) → Blocked senders**. Enter one address (`name@example.com`) or domain (`@example.com`, includes its subdomains) per line. Before the @ you can use wildcards: `*` = any characters, `?` = one character (`*j@privaterelay.appleid.com`) and choose what happens to their mail:

- **Move to Junk** (default), or
- **Delete it**: the mail disappears without the sender being told.

The list is checked against both the From address shown in the mail and the technical (envelope) sender, also for mail sent to the mailbox's aliases.

Mail is deliberately not *refused*: it arrives through the cloud relay, which would then send a bounce to the sender, and spam senders are usually forged (backscatter). Behind the scenes the panel writes `/etc/dovecot/sieve/blocked-senders.sieve`, which Dovecot runs before every delivery, before the spam-to-Junk rule and the user's own webmail filters. Not applied with forwarding "forward only", or to the forwarded copy.

### Emptying Trash and Junk automatically

Admin panel → **Backup → Deleted mail → Empty Trash and Junk automatically**: choose never, 7, 14, 30, 60, 90, 180 days or 1 year for each. Every night at 03:30 (`mailroomctl folders-clean`, from `/etc/cron.d/mailroom-recoverable`) messages that have been in Trash or Junk longer than that are removed from every mailbox. Messages removed from Trash first go to **Recoverable** and stay there for the period set above; old spam is removed from Junk directly. The setting is stored in `/etc/mailroom/folders.conf`.

### Mail archive

Admin panel → **Backup → Mail archive → Switch archive on**. From then on Postfix gives a copy of every message that passes through Mailroom (received, sent from webmail, iPhone or Outlook, between local mailboxes, and to the LAN server) to a small script that saves it unchanged as one text file:

```
/var/lib/mailroom/archive/spool/20261123-141502-4Fh2K1xYzQ-3121.eml     date-time-queue ID
```

The nightly backup moves that folder aside (new mail keeps being saved in a fresh one), zips everything into

```
backup/mailroom/mail-archive/mail-archive-2026-11-23.zip
```

tests the zip, and only when the whole backup succeeded empties the local folder. If a backup fails, the messages stay on the server and go into the next zip, so nothing is lost. Zips are kept forever by default; choose 1 to 10 years in the panel. They are not removed together with the daily backups.

Good to know:

- A `.eml` file opens in Outlook, Thunderbird and Windows Mail, and can be dragged back into a mailbox.
- **View messages** on the Mail archive card lists what is waiting on the server for the next backup (search by sender, recipient or subject); click a subject to read it, download the `.eml`, or **Delete** it (it is then not in the backup zip; the deletion is recorded under Logging → Admin changes).
- The copy is made when the message arrives: deleting it from a mailbox later does not remove it from the archive. Mail refused as spam is not archived. Bcc recipients are not visible in the file (Postfix removes that header).
- Everyone's mail is archived, including private mail. If other people use this server, tell them.
- Switching it off only stops new copies; the files already saved still go into the next backup.
- Behind the scenes: `always_bcc = journal@archive.mailroom.invalid`, routed by `/etc/postfix/transport_archive` to the pipe service `archive` in `master.cf`, which runs `/usr/local/sbin/mailroom-archive-store` as the user `mailarchive`. These copies are left out of the statistics.

### Restoring

**One message or folder** older than the Recoverable period: copy the message files from `vmail/<domain>/<user>/Maildir/...` in a dated backup back to the same place in `/var/vmail` (e.g. the `cur/` folder of the Inbox), then:

```bash
sudo chown -R vmail:vmail /var/vmail/example.com/john
sudo doveadm force-resync -u john@example.com '*'
```

**A message from the mail archive:** open `mail-archive/mail-archive-<day>.zip` on the NAS and double-click the `.eml` file, or drag it into a folder in Outlook.

**The whole server** (new VM): install Mailroom with the same host name and domain (step 2), then as root:

```bash
mount -t cifs //192.168.1.x/backup /mnt -o username=USER       # NFS: mount nas:/volume1/backup /mnt
B=/mnt/mailroom/2026-11-19                                    # the day you want back
systemctl stop postfix dovecot sogo
zcat $B/databases.sql.gz | mysql                               # mailboxes, aliases, settings, SOGo data
rsync -a --delete $B/vmail/ /var/vmail/ && chown -R vmail:vmail /var/vmail
tar xzf $B/config.tar.gz -C / var/lib/rspamd/dkim etc/rspamd/dkim_selectors.map
systemctl start postfix dovecot sogo; systemctl restart rspamd
umount /mnt
```

The databases are restored with the passwords of the new install (`/etc/mailroom/mailroom.env`), so nothing else needs to change. Then open the admin panel: the Cloud relay, send connector and backup settings are back too; just click **Save** on the Cloud relay page, on send connector 2 and on the Backup page (re-enter the NAS password) so the server files are written again. `config.tar.gz` also holds the old Postfix/Dovecot files if you want to compare anything.

---

## Troubleshooting

| Problem | Check |
|---|---|
| A service is down | Admin panel → Dashboard (status and restart buttons), or `systemctl status sogo dovecot postfix apache2` |
| Webmail / ActiveSync login fails | `tail -f /var/log/sogo/sogo.log` |
| Mail not delivered | `tail -f /var/log/mail.log` and the queue count on the Dashboard |
| Everyone suddenly blocked through the proxy | `fail2ban-client status sogo-auth`, then `fail2ban-client unban <proxy-ip>` and check step 5 |
| Admin page looks old after an update | Ctrl+F5 in the browser |
| Mail from the cloud relay doesn't arrive | `grep relay-in /var/log/mail.log`; check the router forwards 2525 and the relay IP in Settings matches |
| Backup fails | Admin panel → Backup → Backup log; `sudo mailroom-backup test`. "Permission denied" = wrong user/password or no write permission on the share |
| Installer stopped | `/var/log/mailroom-install.log`; fix, then run `install.sh` again (safe to re-run) |

## Files and passwords

| Path | Content |
|---|---|
| `/etc/mailroom/mailroom.env` | Generated database passwords and the setup token (root only) |
| `/var/vmail/` | All mail |
| `/var/lib/rspamd/dkim/` | DKIM keys |
| `/var/log/mailroom-install.log` | Installer log |

**Backups:** see step 12 (nightly backup to the NAS from the admin panel). Before every bigger change, a VMware snapshot is the quickest safety net.
