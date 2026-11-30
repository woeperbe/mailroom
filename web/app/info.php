<?php
// Info page: how to set up mail clients, ports and server details
declare(strict_types=1);

function info_cmd(string $cmd): string
{
    if (!function_exists('shell_exec')) return '';
    return trim((string)@shell_exec($cmd . ' 2>/dev/null'));
}

function mailroom_version(): string
{
    return trim((string)@file_get_contents(__DIR__ . '/VERSION')) ?: '?';
}

/** System facts for the dashboard: [label, html] rows */
function system_facts(): array
{
    $os = info_cmd('. /etc/os-release && echo "$PRETTY_NAME"') ?: php_uname('s');
    $up = '';
    if (is_readable('/proc/uptime')) {
        $sec = (int)(float)explode(' ', (string)file_get_contents('/proc/uptime'))[0];
        $d = intdiv($sec, 86400); $hh = intdiv($sec % 86400, 3600); $mm = intdiv($sec % 3600, 60);
        $up = ($d ? "$d day" . ($d > 1 ? 's' : '') . ', ' : '') . "{$hh}h " . sprintf('%02d', $mm) . 'm';
    }
    $disk = function (string $path): string {
        $t = @disk_total_space($path); $f = @disk_free_space($path);
        if (!$t) return '?';
        $used = $t - $f; $pct = (int)round($used * 100 / $t);
        return '<b>' . h(fmt_bytes((int)$used)) . '</b> used of ' . h(fmt_bytes((int)$t)) . " ($pct%) · " . h(fmt_bytes((int)$f)) . ' free'
             . '<meter min="0" max="100" low="75" high="90" optimum="0" value="' . $pct . '"></meter>';
    };
    $rows = [
        ['Mailroom', 'version <b>' . h(mailroom_version()) . '</b>'],
        ['Linux', h($os) . ' <span class="hint">· kernel ' . h(php_uname('r')) . '</span>'],
        ['Uptime', h($up ?: '?')],
        ['Disk (system)', $disk('/')],
    ];
    // separate line for the mail storage when it is on another disk
    if (@stat('/var/vmail') && @stat('/')['dev'] !== @stat('/var/vmail')['dev']) $rows[] = ['Disk (mail)', $disk('/var/vmail')];
    if (is_readable('/proc/meminfo')) {
        $mi = [];
        foreach (file('/proc/meminfo') as $l) if (preg_match('/^(\w+):\s+(\d+)/', $l, $m)) $mi[$m[1]] = (int)$m[2] * 1024;
        if (!empty($mi['MemTotal'])) {
            $used = $mi['MemTotal'] - ($mi['MemAvailable'] ?? 0);
            $rows[] = ['Memory', h(fmt_bytes($used)) . ' used of ' . h(fmt_bytes($mi['MemTotal']))];
        }
    }
    $la = @sys_getloadavg();
    if ($la) $rows[] = ['Load', h(implode(' · ', array_map(fn($x) => number_format($x, 2), $la)))
                               . ' <span class="hint">(' . (int)info_cmd('nproc') . ' CPUs)</span>'];
    return $rows;
}

function page_info(): void
{
    head('Info');
    $host = h(cfg('hostname'));
    $example = q('SELECT username FROM mailbox WHERE active=1 ORDER BY username LIMIT 1')->fetchColumn() ?: 'name@example.com';

    // ------------------------------------------------------ client settings ---
    echo '<section class="card"><h2>Client settings</h2><table class="kv"><tbody>'
       . "<tr><th>Exchange ActiveSync</th><td>Server <code>$host</code>, SSL on, user name = full e-mail address"
       . '<div class="hint">iPhone/iPad: Settings → Mail → Accounts → Add Account → Microsoft Exchange. '
       . 'Outlook: File → Add Account, enter the e-mail address (found by autodiscover).</div></td></tr>'
       . "<tr><th>IMAP</th><td><code>$host</code> port 993 (SSL/TLS)</td></tr>"
       . "<tr><th>SMTP</th><td><code>$host</code> port 465 (SSL/TLS) or 587 (STARTTLS), authentication on</td></tr>"
       . "<tr><th>User name / password</th><td>the full e-mail address (e.g. <code>" . h($example) . "</code>) and its mailbox password</td></tr>"
       . "<tr><th>CalDAV / CardDAV</th><td><code>https://$host/SOGo/dav/</code>"
       . '<div class="hint">calendar of a user: <code>https://' . $host . '/SOGo/dav/' . h($example) . '/Calendar/personal/</code></div></td></tr>'
       . "<tr><th>Webmail</th><td><a href=\"/SOGo/\">https://$host/SOGo/</a></td></tr>"
       . "<tr><th>Autodiscover</th><td><code>https://autodiscover.&lt;domain&gt;/autodiscover/autodiscover.xml</code> (Outlook, ActiveSync) and "
       . "<code>http://autoconfig.&lt;domain&gt;/mail/config-v1.1.xml</code> (Thunderbird) — needs the DNS records on the domain's page</td></tr>"
       . '</tbody></table></section>';

    // ------------------------------------------------------------- ports ---
    $rows = [
        ['443',  'HTTPS', 'webmail, ActiveSync, CalDAV/CardDAV, autodiscover, this admin panel'],
        ['80',   'HTTP',  'redirect to HTTPS, Let\'s Encrypt checks, Thunderbird autoconfig'],
        ['993',  'IMAPS', 'mail clients (IMAP over TLS)'],
        ['465',  'SMTPS', 'mail clients sending mail (TLS)'],
        ['587',  'Submission', 'mail clients sending mail (STARTTLS)'],
        ['25',   'SMTP',  'incoming mail from other servers'],
    ];
    if (setting('inbound_enabled', '0') === '1') {
        $rows[] = [h(setting('inbound_port', '2526')), 'SMTP', 'incoming mail from your cloud relay'];
    }
    echo '<section class="card"><h2>Ports on this server</h2><table class="kv"><tbody>';
    foreach ($rows as [$p, $n, $d]) echo "<tr><th>$p</th><td><b>" . h($n) . '</b> — ' . h($d) . '</td></tr>';
    echo '</tbody></table>';
    $out = [];
    if (setting('relay_enabled', '0') === '1') $out[] = 'all outgoing mail through <code>' . h(setting('relay_host') . ':' . setting('relay_port', '25')) . '</code> (send connector 1)';
    if (setting('lan_enabled', '0') === '1') {
        $out[] = 'mail for <b>' . h(str_replace(' ', ', ', setting('lan_domains', ''))) . '</b> to '
               . (setting('lan_mode', 'host') === 'host' ? '<code>' . h(setting('lan_host') . ':' . setting('lan_port', '25')) . '</code>' : 'the MX in the local DNS')
               . ' (send connector 2)';
    }
    if ($out) echo '<p class="hint">Outgoing: ' . implode('; ', $out) . '. <a href="?p=sendconn">Send connectors →</a></p>';
    echo '</section>';

    // ------------------------------------------------------------ server ---
    $ver = fn(string $pkg) => info_cmd("dpkg-query -W -f='\${Version}' " . escapeshellarg($pkg));
    $os = info_cmd('. /etc/os-release && echo "$PRETTY_NAME"');
    $up = info_cmd('uptime -p');
    $vfree = @disk_free_space('/var/vmail');
    $vtot = @disk_total_space('/var/vmail');
    $items = [
        ['Host name', "<code>$host</code>"],
        ['IP address', '<code>' . h(server_ip()) . '</code>'],
        ['Mailroom', 'version ' . h(mailroom_version())],
        ['System', h($os ?: php_uname('s') . ' ' . php_uname('r')) . ($up ? ' <span class="hint">· ' . h($up) . '</span>' : '')],
        ['Mail storage', ($vtot ? h(fmt_bytes((int)$vfree)) . ' free of ' . h(fmt_bytes((int)$vtot)) . ' on <code>/var/vmail</code>' : '?')],
    ];
    $pk = [];
    foreach (['postfix' => 'Postfix', 'dovecot-core' => 'Dovecot', 'sogo' => 'SOGo', 'rspamd' => 'Rspamd',
              'mysql-server' => 'MySQL', 'apache2' => 'Apache'] as $p => $n) {
        $v = $ver($p);
        if ($v !== '') $pk[] = "$n <code>" . h(preg_replace('/[-+~].*$/', '', $v)) . '</code>';
    }
    $pk[] = 'PHP <code>' . h(PHP_VERSION) . '</code>';
    $items[] = ['Software', implode(' · ', $pk)];
    echo '<section class="card"><h2>Server</h2><table class="kv"><tbody>';
    foreach ($items as [$k, $v]) echo '<tr><th>' . h($k) . "</th><td>$v</td></tr>";
    echo '</tbody></table>'
       . '<p class="hint">Command line on the server: <code>sudo mailroomctl status</code>, <code>sudo mailroom-dnscheck --all</code>, '
       . '<code>sudo mailroom-backup test</code>, <code>sudo doveadm quota get -A</code>. Guides: README.md and INSTALL.md in the Mailroom package.</p>'
       . '</section>';
    foot();
}
