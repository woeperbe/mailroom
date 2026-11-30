<?php
// Backup page: recoverable deleted mail + nightly backup to a NAS
declare(strict_types=1);

const BACKUP_TYPES = [
    'smb'   => 'SMB share (Synology, QNAP, Windows)',
    'nfs'   => 'NFS export',
    'local' => 'Folder on this server',
];
const RECOVER_CHOICES = [7, 14, 30, 60, 90];

/** Parses "key=value" lines from mailroomctl */
function kv_lines(string $out): array
{
    $r = [];
    foreach (preg_split('/\R/', $out) as $line) {
        if (preg_match('/^([A-Za-z_]+)=(.*)$/', $line, $m)) {
            $v = $m[2];
            // values written with printf %q: undo the shell quoting for display
            if (preg_match('/^\$?\'(.*)\'$/s', $v, $q)) $v = $q[1];
            $v = preg_replace('/\\\\(.)/', '$1', $v);
            $r[$m[1]] = $v;
        }
    }
    return $r;
}

function backup_cfg(): array
{
    [, $out] = mailroomctl('backup-show');
    $c = kv_lines($out) + ['TYPE' => '', 'SHARE' => '', 'SUBDIR' => 'mailroom', 'KEEP' => '30', 'TIME' => '02:30',
                           'USER_NAME' => '', 'HAS_PASSWORD' => 'no', 'ENABLED' => 'no'];
    if ($c['SUBDIR'] === '') $c['SUBDIR'] = 'mailroom';
    return $c;
}

function page_backup(): void
{
    head('Backup');
    [$rc, $days] = mailroomctl('recover-days');
    $days = ($rc === 0 && ctype_digit(trim($days))) ? (int)trim($days) : 0;

    // ---------------------------------------------------- deleted mail ---
    $opts = '';
    $choices = RECOVER_CHOICES;
    if ($days && !in_array($days, $choices, true)) { $choices[] = $days; sort($choices); }
    foreach ($choices as $d) {
        $opts .= '<option value="' . $d . '"' . ($d === ($days ?: 30) ? ' selected' : '') . '>' . $d . ' days</option>';
    }
    echo '<section class="card"><h2>Deleted mail</h2>'
       . '<p>When someone empties the Trash (or deletes a message permanently), Mailroom first moves it to a folder named '
       . '<b>Recoverable</b> in the same mailbox. It is visible in the webmail, on the iPhone and in Outlook, and the user can '
       . 'simply drag a message back to the Inbox. Messages are removed from <b>Recoverable</b> automatically after the period '
       . 'below, and they do not count towards the mailbox quota.</p>'
       . ($days
            ? '<p><span class="pill ok">active</span> deleted mail is kept <b>' . $days . ' days</b></p>'
            : '<p><span class="pill">not active</span> run <code>./update.sh</code> from the newest package to switch it on.</p>')
       . '<form method="post" class="grid3">' . csrf_field() . '<input type="hidden" name="action" value="retention_save">'
       . '<label>Keep deleted mail<select name="days"' . ($days ? '' : ' disabled') . '>' . $opts . '</select></label>'
       . '<div class="formbtn"><button class="primary"' . ($days ? '' : ' disabled') . '>Save</button></div><div></div>'
       . '</form>';

    // Trash and Junk are emptied by a nightly job (mailroomctl folders-clean, 03:30)
    [, $fo] = mailroomctl('folders-show');
    $f = kv_lines($fo) + ['TRASH' => '0', 'JUNK' => '0'];
    $sel = function (string $name, string $cur): string {
        $choices = FOLDER_CHOICES;
        if (ctype_digit($cur) && !isset($choices[(int)$cur])) { $choices[(int)$cur] = $cur . ' days'; ksort($choices); }
        $o = '';
        foreach ($choices as $d => $label) {
            $o .= '<option value="' . $d . '"' . ((string)$d === $cur ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        return '<select name="' . $name . '">' . $o . '</select>';
    };
    $summary = [];
    if ((int)$f['TRASH'] > 0) $summary[] = 'Trash after <b>' . (int)$f['TRASH'] . ' days</b>';
    if ((int)$f['JUNK'] > 0)  $summary[] = 'Junk after <b>' . (int)$f['JUNK'] . ' days</b>';
    echo '<h3>Empty Trash and Junk automatically</h3>'
       . '<p>' . ($summary ? '<span class="pill ok">active</span> every night, messages are removed from ' . implode(' and ', $summary) . '.'
                           : '<span class="pill">off</span> Trash and Junk keep everything until the user empties them.') . '</p>'
       . '<p class="hint">Counted from the day a message landed in the folder, for every mailbox. Messages removed from Trash first '
       . 'go to <b>Recoverable</b> (kept the period above); old spam is removed from Junk directly.</p>'
       . '<form method="post" class="grid3">' . csrf_field() . '<input type="hidden" name="action" value="folders_save">'
       . '<label>Empty Trash after' . $sel('trash', (string)(int)$f['TRASH']) . '</label>'
       . '<label>Empty Junk after' . $sel('junk', (string)(int)$f['JUNK']) . '</label>'
       . '<div class="formbtn"><button class="primary">Save</button></div>'
       . '</form></section>';

    // ------------------------------------------------------- NAS backup ---
    $c = backup_cfg();
    [, $st] = mailroomctl('backup-status');
    $s = kv_lines($st) + ['state' => 'none', 'message' => '', 'time' => '', 'last_ok' => '', 'count' => ''];
    $pill = match ($s['state']) {
        'ok'      => '<span class="pill ok">last backup OK</span>',
        'running' => '<span class="pill warn">running now</span>',
        'error'   => '<span class="pill bad">last backup failed</span>',
        default   => '<span class="pill">no backup made yet</span>',
    };
    $sched = ($c['TYPE'] !== '' && $c['ENABLED'] === 'yes')
        ? 'Nightly at <b>' . h($c['TIME']) . '</b>, keeping <b>' . h($c['KEEP']) . '</b> daily backups.'
        : ($c['TYPE'] !== '' ? '<span class="pill">nightly backup stopped</span>' : '');

    echo '<section class="card"><h2>Nightly backup to your NAS</h2>'
       . '<p>' . $pill . ' ' . ($s['time'] !== '' ? h($s['time']) . ' — ' . h($s['message']) : '') . '</p>'
       . ($s['state'] !== 'ok' && $s['last_ok'] !== '' ? '<p class="hint">Last successful backup: ' . h($s['last_ok']) . '</p>' : '')
       . ($sched ? '<p>' . $sched . '</p>' : '')
       . '<p class="hint">Every night Mailroom writes a dated folder (<code>2026-11-19</code>, …) with both databases, the '
       . 'configuration (including the DKIM keys and certificates) and all mail. Messages that did not change are not stored '
       . 'again — each extra day only takes the space of the new mail. Folders older than the number of days you choose are removed.</p>';

    $type = $c['TYPE'] ?: 'smb';
    $pwHint = $c['HAS_PASSWORD'] === 'yes' ? 'leave empty to keep the stored password' : '';
    echo '<form method="post" id="backupform">' . csrf_field()
       . '<div class="grid3">'
       . '<label>Destination<select name="type" id="bk-type">' . select_opts(BACKUP_TYPES, $type) . '</select></label>'
       . '<label><span id="bk-share-label">Share</span><input name="share" id="bk-share" required value="' . h($c['SHARE']) . '" '
       .   'placeholder="//nas.local/backup"></label>'
       . '<label>Subfolder on the share<input name="subdir" required pattern="[A-Za-z0-9._-]{1,64}" value="' . h($c['SUBDIR']) . '"></label>'
       . '</div>'
       . '<div class="grid3 bk-smb">'
       . '<label>NAS user name<input name="user" autocomplete="off" value="' . h($c['USER_NAME']) . '" placeholder="backup or DOMAIN\\user"></label>'
       . '<label>NAS password<input type="password" name="pass" autocomplete="new-password" placeholder="' . h($pwHint) . '"></label>'
       . '<div></div></div>'
       . '<div class="grid3">'
       . '<label>Time (every night)<input type="time" name="time" required value="' . h($c['TIME']) . '"></label>'
       . '<label>Keep daily backups for<select name="keep">'
       .   select_opts(['7' => '7 days', '14' => '14 days', '30' => '30 days', '60' => '60 days', '90' => '90 days',
                        '180' => '180 days', '365' => '365 days'], (string)$c['KEEP']) . '</select></label>'
       . '<div></div></div>'
       . '<p class="hint bk-hint" data-type="smb">On a Synology: create a shared folder (e.g. <code>backup</code>) and a user with '
       .   'read/write permission on it, then enter <code>//IP-of-the-NAS/backup</code>.</p>'
       . '<p class="hint bk-hint" data-type="nfs">Enter <code>nas:/volume1/backup</code>. On the NAS, allow this server\'s IP '
       .   '(<code>' . h(server_ip()) . '</code>) read/write access with "map root to admin" (no_root_squash).</p>'
       . '<p class="hint bk-hint" data-type="local">An absolute folder such as <code>/srv/backup</code> — best on a second virtual disk.</p>'
       . '<div class="actions">'
       . '<button name="action" value="backup_save" class="primary">Save</button> '
       . '<button name="action" value="backup_test">Save &amp; test connection</button> '
       . ($c['TYPE'] !== '' ? '<button name="action" value="backup_run" formnovalidate>Run backup now</button> ' : '')
       . ($c['ENABLED'] === 'yes' ? '<button name="action" value="backup_off" class="danger" formnovalidate '
       .   'data-confirm="Stop the nightly backup? Existing backups on the NAS are kept.">Stop nightly backup</button>' : '')
       . '</div></form>';

    [, $log] = mailroomctl('backup-log');
    if (trim($log) !== '') {
        echo '<details><summary>Backup log (last lines)</summary><pre class="small">' . h($log) . '</pre></details>';
    }
    echo '</section>';

    // ----------------------------------------------------- mail archive ---
    page_archive_card($c);

    // ---------------------------------------------------------- restore ---
    echo '<section class="card"><h2>Restoring</h2>'
       . '<p><b>One message or folder someone deleted</b> — if it is less than ' . ($days ?: 30) . ' days ago: open the '
       . '<b>Recoverable</b> folder and drag it back. Older: copy it from a dated backup folder on the NAS '
       . '(<code>vmail/domain/user/Maildir/</code>, one file per message) back into the mailbox on the server, then run '
       . '<code>doveadm force-resync -u user@domain \'*\'</code>.</p>'
       . '<p><b>The whole server</b> — install a fresh Mailroom with the same host name, then as root:</p>'
       . '<pre class="small">mount -t cifs //nas/backup /mnt -o username=USER     # or: mount nas:/volume1/backup /mnt
B=/mnt/mailroom/2026-11-19                              # the day you want back
systemctl stop postfix dovecot sogo
zcat $B/databases.sql.gz | mysql
rsync -a --delete $B/vmail/ /var/vmail/ &amp;&amp; chown -R vmail:vmail /var/vmail
tar xzf $B/config.tar.gz -C / var/lib/rspamd/dkim etc/rspamd/dkim_selectors.map
systemctl start postfix dovecot sogo; systemctl restart rspamd</pre>'
       . '<p><b>A message from the mail archive</b> — open the zip of that day in <code>mail-archive/</code> on the NAS and '
       . 'double-click the <code>.eml</code> file: it opens in Outlook, Thunderbird or Windows Mail, or drag it into a mailbox folder.</p>'
       . '<p class="hint">The full steps are in INSTALL.md, section "Backup and restore".</p></section>';

}

const ARCHIVE_KEEP = ['0' => 'forever', '365' => '1 year', '730' => '2 years', '1825' => '5 years',
                      '2555' => '7 years', '3650' => '10 years'];

function page_archive_card(array $backup): void
{
    [, $out] = mailroomctl('archive-show');
    $a = kv_lines($out) + ['ENABLED' => 'no', 'ACTIVE' => 'no', 'KEEP' => '0', 'FILES' => '0', 'BYTES' => '0', 'QUEUED' => '0'];
    $on = $a['ACTIVE'] === 'yes';
    $files = (int)$a['FILES'];
    $pill = $on ? '<span class="pill ok">on</span>' : '<span class="pill">off</span>';
    $noBackup = $backup['TYPE'] === '' || $backup['ENABLED'] !== 'yes';

    echo '<section class="card"><h2>Mail archive</h2>'
       . '<p>' . $pill . ' '
       . ($on || $files ? '<b>' . number_format($files, 0, ',', '.') . '</b> messages'
           . ($files ? ' (' . h(fmt_bytes((int)$a['BYTES'])) . ')' : '') . ' waiting on this server for the next backup.'
           . ' <a class="btn" href="?p=archive">View messages</a>'
         : 'Every message is saved as a text file when the archive is on.')
       . ((int)$a['QUEUED'] > 0 ? ' <span class="pill warn">' . (int)$a['QUEUED'] . ' copies waiting in the mail queue</span>' : '')
       . '</p>'
       . '<p class="hint">When the archive is on, Mailroom saves a copy of <b>every message that passes through it</b> — received, '
       . 'sent from the webmail, iPhone or Outlook, between local mailboxes, and to the LAN server — as one standard '
       . '<code>.eml</code> text file in a folder on this server. Each night the backup puts them all in one zip, '
       . '<code>mail-archive/mail-archive-YYYY-MM-DD.zip</code> next to the daily backups on the NAS, and then empties the folder. '
       . 'The copy is taken when the message arrives, so deleting it from a mailbox later does not remove it from the archive. '
       . 'Mail refused as spam is not archived; Bcc recipients are not visible in the saved file.</p>'
       . ($noBackup ? '<p class="hint"><span class="pill warn">note</span> the nightly backup is not running: the archive folder '
         . 'keeps growing until a backup has emptied it.</p>' : '')
       . '<form method="post" class="grid3">' . csrf_field()
       . '<label>Keep the zips on the NAS<select name="keep">' . select_opts(ARCHIVE_KEEP, (string)(int)$a['KEEP']) . '</select></label>'
       . '<div class="formbtn">'
       . ($on ? '<button name="action" value="archive_on" class="primary">Save</button>'
              : '<button name="action" value="archive_on" class="primary">Switch archive on</button>')
       . ($on ? ' <button name="action" value="archive_off" class="danger" '
              . 'data-confirm="Stop archiving new mail? The messages already saved still go into the next backup.">Switch off</button>' : '')
       . '</div><div></div></form></section>';
}

const ARCHIVE_NAME_RE = '/^[0-9]{8}-[0-9]{6}-[A-Za-z0-9]{1,40}-[0-9]{1,10}\.eml$/';

/** "20261123-141502-..." -> "2026-11-23 14:15:02" */
function archive_time(string $name): string
{
    return preg_match('/^(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)(\d\d)/', $name, $m)
        ? "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]" : '';
}

/** Messages in the mail archive folder that are waiting for the next backup */
function page_archive(): void
{
    $name = (string)($_GET['m'] ?? '');
    if ($name !== '') { page_archive_message($name); return; }
    head('Mail archive');
    [$rc, $out] = mailroomctl('archive-list', '500');
    $d = $rc === 0 ? json_decode($out, true) : null;
    echo '<p><a href="?p=backup">← Backup</a></p>';
    if (!is_array($d)) {
        echo '<section class="card"><p class="err">Could not read the archive folder: ' . h($out) . '</p></section>';
        return;
    }
    $q = trim((string)($_GET['q'] ?? ''));
    $items = $d['items'] ?? [];
    $listed = count($items);
    if ($q !== '') {
        $items = array_values(array_filter($items, fn($i) => stripos($i['from'] . ' ' . $i['to'] . ' ' . $i['subject'], $q) !== false));
    }
    $total = (int)($d['total'] ?? 0);
    echo '<section class="card"><h2>Mail archive — waiting for the next backup</h2>'
       . '<p class="hint">These messages are in <code>/var/lib/mailroom/archive/spool/</code> on this server. The nightly backup zips '
       . 'them into <code>mail-archive/</code> on the NAS, and then this list starts empty again. Older messages are in the zips on the NAS.</p>'
       . '<form method="get" class="searchrow"><input type="hidden" name="p" value="archive">'
       . '<input type="search" name="q" value="' . h($q) . '" placeholder="Search sender, recipient or subject">'
       . '<button>Search</button>' . ($q !== '' ? '<a class="btn" href="?p=archive">Show all</a>' : '') . '</form>'
       . '<p class="hint">' . number_format($total, 0, ',', '.') . ' messages'
       . ($total > $listed ? ', the newest ' . $listed . ' are listed' : '')
       . ($q !== '' ? ' — ' . count($items) . ' match "' . h($q) . '"' : '') . '.</p>';
    echo '<table class="small arch"><thead><tr><th>Received</th><th>From</th><th>To</th><th>Subject</th><th class="r">Size</th><th></th><th></th></tr></thead><tbody>';
    if (!$items) echo '<tr><td colspan="7" class="empty">No messages.</td></tr>';
    foreach ($items as $i) {
        $enc = rawurlencode($i['name']);
        echo '<tr><td class="nw">' . h(archive_time($i['name']))
           . ($i['where'] !== 'waiting' ? ' <span class="pill warn" title="kept from a backup that failed; goes into the next zip">retry</span>' : '') . '</td>'
           . '<td>' . h($i['from']) . '</td><td>' . h($i['to']) . '</td>'
           . '<td><a href="?p=archive&amp;m=' . $enc . '">' . h($i['subject'] !== '' ? $i['subject'] : '(no subject)') . '</a></td>'
           . '<td class="r">' . h(fmt_bytes(max(1, (int)$i['size']))) . '</td>'
           . '<td class="r"><a href="?p=archive_file&amp;m=' . $enc . '" title="Download">.eml</a></td>'
           . '<td class="r">' . archive_delete_button($i['name'], $q, true) . '</td></tr>';
    }
    echo '</tbody></table></section>';
}

function page_archive_message(string $name): void
{
    head('Archived message');
    echo '<p><a href="?p=archive">← Mail archive</a></p>';
    if (!preg_match(ARCHIVE_NAME_RE, $name)) { echo '<section class="card"><p class="err">Invalid message name.</p></section>'; return; }
    [$rc, $out] = mailroomctl('archive-view', $name);
    $m = $rc === 0 ? json_decode($out, true) : null;
    if (!is_array($m)) {
        echo '<section class="card"><p class="err">' . h(preg_replace('/^ERROR:\s*/', '', $out)) . '</p></section>';
        return;
    }
    $row = fn($k, $v) => $v !== '' ? '<tr><th>' . $k . '</th><td>' . h($v) . '</td></tr>' : '';
    echo '<section class="card"><h2>' . h($m['subject'] !== '' ? $m['subject'] : '(no subject)') . '</h2>'
       . '<table class="kv"><tbody>'
       . $row('From', $m['from']) . $row('To', $m['to']) . $row('Cc', $m['cc']) . $row('Date', $m['date'])
       . $row('Archived', archive_time($name)) . $row('Size', fmt_bytes(max(1, (int)$m['size'])))
       . ($m['attachments'] ? $row('Attachments', implode(', ', $m['attachments'])) : '')
       . $row('File', $name)
       . '</tbody></table>'
       . '<div class="actions"><a class="btn primary" href="?p=archive_file&amp;m=' . rawurlencode($name) . '">Download .eml</a>'
       . archive_delete_button($name, '', false) . '</div>'
       . '<h3>Text' . ($m['kind'] === 'text/html' ? ' <span class="hint">(taken from the HTML version)</span>' : '') . '</h3>'
       . '<pre class="small msgtext">' . h($m['text'] !== '' ? $m['text'] : '(no text)') . ($m['text_cut'] ? "\n\n[…]" : '') . '</pre>'
       . '<details><summary>Source of the message</summary><pre class="small">' . h($m['raw'])
       . ($m['raw_cut'] ? "\n\n[… only the first 200 KB is shown — download the .eml for all of it]" : '') . '</pre></details>'
       . '</section>';
}

/** Delete button (its own small form) for one archived message */
function archive_delete_button(string $name, string $q, bool $small): string
{
    return '<form method="post" class="inline">' . csrf_field()
         . '<input type="hidden" name="action" value="archive_delete">'
         . '<input type="hidden" name="m" value="' . h($name) . '">'
         . ($q !== '' ? '<input type="hidden" name="q" value="' . h($q) . '">' : '')
         . '<button class="danger' . ($small ? ' small' : '') . '" '
         . 'data-confirm="Delete this message from the archive? It will not be in the backup zip.">Delete</button></form>';
}

function act_archive_delete(): void
{
    $name = (string)($_POST['m'] ?? '');
    $q = trim((string)($_POST['q'] ?? ''));
    $back = '?p=archive' . ($q !== '' ? '&q=' . rawurlencode($q) : '');
    if (!preg_match(ARCHIVE_NAME_RE, $name)) { flash('Invalid message name.', 'err'); redirect($back); }
    // keep sender and subject in the admin log, so it is clear what was removed
    [, $info] = mailroomctl('archive-view', $name);
    $m = json_decode($info, true);
    [$rc, $out] = mailroomctl('archive-delete', $name);
    if ($rc === 0) {
        audit('archive_delete', $name . (is_array($m) ? ' — ' . $m['from'] . ' — ' . $m['subject'] : ''));
        flash('Message deleted from the archive.');
    } else {
        flash('Could not delete it: ' . preg_replace('/^ERROR:\s*/', '', $out), 'err');
    }
    redirect($back);
}

/** Download one archived message as an .eml file */
function archive_file(): never
{
    $name = (string)($_GET['m'] ?? '');
    if (!preg_match(ARCHIVE_NAME_RE, $name)) { http_response_code(404); exit('Not found'); }
    [$rc, $out] = mailroomctl('archive-get', $name);
    $data = $rc === 0 ? base64_decode($out, true) : false;
    if ($data === false) { http_response_code(404); exit('Not found'); }
    audit('archive_download', $name);
    header('Content-Type: message/rfc822');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . strlen($data));
    header('X-Content-Type-Options: nosniff');
    echo $data;
    exit;
}

// --------------------------------------------------------------- actions ---
function act_archive_on(): void
{
    $keep = (string)($_POST['keep'] ?? '0');
    if (!isset(ARCHIVE_KEEP[$keep])) { flash('Choose how long to keep the archive.', 'err'); redirect('?p=backup'); }
    [$rc, $out] = mailroomctl('archive-set', 'on', $keep);
    if ($rc === 0) audit('archive_on', 'keep ' . ARCHIVE_KEEP[$keep]);
    flash($rc === 0 ? 'Mail archive is on: every new message is saved and zipped into the nightly backup (kept '
                      . ARCHIVE_KEEP[$keep] . ').'
                    : 'Could not switch the archive on: ' . preg_replace('/^ERROR:\s*/', '', $out), $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}

function act_archive_off(): void
{
    [, $out] = mailroomctl('archive-show');
    $keep = kv_lines($out)['KEEP'] ?? '0';
    [$rc, $out] = mailroomctl('archive-set', 'off', ctype_digit($keep) ? $keep : '0');
    if ($rc === 0) audit('archive_off');
    flash($rc === 0 ? 'Mail archive switched off. Messages already saved go into the next backup.' : $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}

const FOLDER_CHOICES = [0 => 'never', 7 => '7 days', 14 => '14 days', 30 => '30 days', 60 => '60 days',
                        90 => '90 days', 180 => '180 days', 365 => '1 year'];

function act_folders_save(): void
{
    $t = (string)($_POST['trash'] ?? '0');
    $j = (string)($_POST['junk'] ?? '0');
    foreach ([$t, $j] as $v) {
        if (!ctype_digit($v) || (int)$v > 365) { flash('Choose a period from the list.', 'err'); redirect('?p=backup'); }
    }
    [$rc, $out] = mailroomctl('folders-set', $t, $j);
    $lab = fn($v) => (int)$v ? (int)$v . ' days' : 'never';
    if ($rc === 0) audit('folders_set', 'Trash ' . $lab($t) . ', Junk ' . $lab($j));
    flash($rc === 0 ? 'Saved: Trash is emptied after ' . $lab($t) . ', Junk after ' . $lab($j) . '. The cleanup runs every night at 03:30.'
                    : 'Could not save it: ' . $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}

function act_retention_save(): void
{
    $d = (int)($_POST['days'] ?? 0);
    if ($d < 1 || $d > 365) { flash('Choose between 1 and 365 days.', 'err'); redirect('?p=backup'); }
    [$rc, $out] = mailroomctl('retention-set', (string)$d);
    if ($rc === 0) audit('retention_set', "$d days");
    flash($rc === 0 ? "Deleted mail is now kept $d days." : "Could not change it: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}

function backup_save_from_post(): bool
{
    $type = (string)($_POST['type'] ?? '');
    if (!isset(BACKUP_TYPES[$type])) { flash('Choose a destination type.', 'err'); return false; }
    $share  = trim((string)($_POST['share'] ?? ''));
    $subdir = trim((string)($_POST['subdir'] ?? ''));
    $keep   = (string)(int)($_POST['keep'] ?? 30);
    $time   = (string)($_POST['time'] ?? '');
    $user   = $type === 'smb' ? trim((string)($_POST['user'] ?? '')) : '';
    $pass   = $type === 'smb' ? (string)($_POST['pass'] ?? '') : '';
    if ($type === 'smb') {
        $share = str_replace('\\', '/', $share);          // \\nas\backup -> //nas/backup
        $share = rtrim($share, '/');
    }
    if (preg_match('/^\d:\d\d$/', $time)) $time = '0' . $time;
    $args = ['backup-set', $type, $share, $subdir, $keep, $time];
    if ($user !== '') $args[] = $user;
    [$rc, $out] = mailroomctl_input($pass, ...$args);
    if ($rc !== 0) { flash('Not saved: ' . preg_replace('/^ERROR:\s*/', '', $out), 'err'); return false; }
    audit('backup_set', "$type $share/$subdir keep $keep at $time");
    return true;
}

function act_backup_save(): void
{
    if (backup_save_from_post()) flash('Backup settings saved. Use "Save & test connection" to check the NAS.');
    redirect('?p=backup');
}

function act_backup_test(): void
{
    if (backup_save_from_post()) {
        [$rc, $out] = mailroomctl('backup-test');
        $s = kv_lines($out);
        $msg = $s['message'] ?? $out;
        flash(($rc === 0 && ($s['state'] ?? '') === 'ok') ? 'Saved. Test OK: ' . $msg : 'Saved, but the test failed: ' . $msg,
              ($rc === 0 && ($s['state'] ?? '') === 'ok') ? 'ok' : 'err');
    }
    redirect('?p=backup');
}

function act_backup_run(): void
{
    [$rc, $out] = mailroomctl('backup-run');
    if ($rc === 0) audit('backup_run');
    flash($rc === 0 ? 'Backup started. It runs in the background — reload this page in a few minutes to see the result.'
                    : "Could not start the backup: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}

function act_backup_off(): void
{
    [$rc, $out] = mailroomctl('backup-off');
    if ($rc === 0) audit('backup_off');
    flash($rc === 0 ? 'Nightly backup stopped. The backups already on the NAS are kept.' : $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=backup');
}
