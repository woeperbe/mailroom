<?php
// Send connector 2: selected domains go to a mail server on the LAN (e.g. Exchange)
declare(strict_types=1);

/** Send connector 2: selected domains go to a mail server on the LAN (e.g. Exchange) */
const LAN_TLS = ['may' => 'STARTTLS when offered (Exchange)', 'encrypt' => 'STARTTLS required', 'none' => 'None'];

function lan_domains(): array
{
    return array_values(array_filter(explode(' ', setting('lan_domains', ''))));
}

/** Where a domain's mail will go with the current connector 2 settings (looked up now, in the server's DNS) */
function lan_route(string $domain, string $mode, string $host, string $port): array
{
    if ($mode === 'host') {
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        return ["$host:$port", $ips ? implode(', ', $ips) : 'host name not found', (bool)$ips];
    }
    $mx = @dns_get_record($domain, DNS_MX) ?: [];
    usort($mx, fn($a, $b) => $a['pri'] <=> $b['pri']);
    if (!$mx) {
        $ips = gethostbynamel($domain) ?: [];
        return ["no MX, A record of $domain", $ips ? implode(', ', $ips) : 'not found', (bool)$ips];
    }
    $first = $mx[0]['target'];
    $ips = gethostbynamel($first) ?: [];
    $priv = $ips && is_private_ip($ips[0]);
    return ['MX ' . implode(', ', array_map(fn($r) => $r['target'], $mx)),
            ($ips ? implode(', ', $ips) : 'not found') . ($ips && !$priv ? ' — public address, not your LAN server' : ''),
            $ips && $priv];
}

function page_lan_card(): void
{
    $on    = setting('lan_enabled', '0') === '1';
    $mode  = setting('lan_mode', 'host');
    $host  = setting('lan_host', '');
    $port  = setting('lan_port', '25');
    $tls   = setting('lan_tls', 'may');
    $doms  = lan_domains();
    $sel = fn(string $v, string $cur) => $v === $cur ? ' selected' : '';
    echo '<section class="card" id="lan"><h2>Send connector 2: selected domains to a server on your network</h2>'
       . '<p>' . ($on ? '<span class="pill ok">active</span> Mail for <b>' . h(implode(', ', $doms)) . '</b> goes to '
                      . ($mode === 'host' ? '<code>' . h("$host:$port") . '</code>' : 'the MX servers in your local DNS (port ' . h($port) . ')')
                      . '; all other mail uses send connector 1.'
                      : '<span class="pill">not used</span> All outgoing mail uses send connector 1.') . '</p>'
       . '<p class="hint">Like an Exchange send connector with an address space: mail from Mailroom users to these domains is '
       . 'handed directly to a mail server on your LAN (for example your Exchange server at 192.168.1.30) instead of going out '
       . 'through the smarthost.</p>'
       . '<p class="hint">You can also tick a domain that exists on Mailroom, for a domain you share with that server '
       . '(like an Exchange <i>internal relay</i> domain): addresses that are a mailbox on Mailroom stay here, every other '
       . 'address of that domain goes to the LAN server. Aliases on Mailroom keep working.</p>';
    $mrDoms = q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);
    $mrDoms = array_map('strtolower', $mrDoms);
    if ($on && $doms) {
        echo '<table class="small"><thead><tr><th>Domain</th><th>Route</th><th>Resolves to (seen from Mailroom)</th><th></th></tr></thead><tbody>';
        foreach ($doms as $d) {
            [$route, $ips, $ok] = lan_route($d, $mode, $host, $port);
            $shared = in_array($d, $mrDoms, true);
            $nmb = $shared ? (int)q('SELECT COUNT(*) FROM mailbox WHERE domain=? AND active=1', [$d])->fetchColumn() : 0;
            echo '<tr><td><b>' . h($d) . '</b>' . ($shared ? '<div class="hint">shared: ' . $nmb . ' mailbox(es) stay on Mailroom</div>' : '') . '</td><td>' . h($route) . '</td><td>' . h($ips) . '</td><td>'
               . ($ok ? '<span class="pill ok">LAN</span>' : '<span class="pill warn">check</span>') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="lan_save">'
       . '<div class="grid2"><div><div class="fieldlabel">Mailroom domains to share with the LAN server</div><div class="checks">'
       . ($mrDoms ? implode('', array_map(fn($d) => '<label class="check"><input type="checkbox" name="shared[]" value="' . h($d) . '"'
                     . (in_array($d, $doms, true) ? ' checked' : '') . '> ' . h($d) . '</label>', $mrDoms)) : '<span class="hint">none</span>')
       . '</div></div>'
       . '<label>Other domains (only on the LAN server) — one per line'
       . '<textarea name="domains" rows="3" placeholder="example.org">' . h(implode("\n", array_diff($doms, $mrDoms))) . '</textarea></label></div>'
       . '<div class="grid2">'
       . '<label>Deliver to<select name="mode" id="lan-mode">'
       . '<option value="host"' . $sel('host', $mode) . '>A fixed mail server (smart host)</option>'
       . '<option value="mx"' . $sel('mx', $mode) . '>MX record lookup in the local DNS</option></select></label></div>'
       . '<div class="grid3">'
       . '<label class="lan-host">Server address (IP or name)<input name="host" placeholder="192.168.1.30" value="' . h($host) . '"></label>'
       . '<label>Port<input type="number" name="port" min="1" max="65535" required value="' . h($port) . '"></label>'
       . '<label>Security<select name="tls">';
    foreach (LAN_TLS as $v => $l) echo '<option value="' . h($v) . '"' . $sel($v, $tls) . '>' . h($l) . '</option>';
    echo '</select></label></div>'
       . '<p class="hint lan-mx">Uses the MX records your LAN DNS returns for each domain — the table above shows what Mailroom '
       . 'sees. If it shows a public address, your local DNS has no internal MX for that domain; use a fixed server instead.</p>'
       . '<p><button class="primary">Save send connector 2</button></p></form>';
    if ($on) {
        echo confirm_btn('lan_off', [], 'Remove send connector 2', 'Send mail for these domains through send connector 1 again?', 'small danger');
        echo '<form method="post" class="test-mail">' . csrf_field() . '<input type="hidden" name="action" value="relay_test">'
           . '<input type="hidden" name="back" value="lan">'
           . '<div class="grid2"><label>Send a test e-mail to<input type="email" name="to" required placeholder="someone@' . h($doms[0] ?? 'example.com') . '"></label></div>'
           . '<p><button>Send test e-mail</button></p></form>';
    }
    echo '</section>';
}

function act_lan_save(): void
{
    $back = '?p=settings#lan';
    $mode = ($_POST['mode'] ?? '') === 'mx' ? 'mx' : 'host';
    $host = strtolower(trim((string)($_POST['host'] ?? '')));
    $port = (int)($_POST['port'] ?? 25);
    $tls  = (string)($_POST['tls'] ?? 'may');
    if (!isset(LAN_TLS[$tls])) { flash('Invalid security setting.', 'err'); redirect($back); }
    if ($port < 1 || $port > 65535) { flash('Invalid port.', 'err'); redirect($back); }
    if ($mode === 'host' && !valid_domain($host) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        flash('Enter the address of the mail server, for example 192.168.1.30.', 'err'); redirect($back);
    }
    $local = array_map('strtolower', q('SELECT domain FROM domain WHERE active=1')->fetchAll(PDO::FETCH_COLUMN));
    $doms = [];
    foreach ((array)($_POST['shared'] ?? []) as $d) {
        if (in_array((string)$d, $local, true)) $doms[(string)$d] = true;
    }
    foreach (preg_split('/[\s,;]+/', strtolower((string)($_POST['domains'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $d) {
        $d = rtrim(preg_replace('/^@/', '', $d), '.');
        if (!valid_domain($d)) { flash("Invalid domain: $d", 'err'); redirect($back); }
        $doms[$d] = true;
    }
    $doms = array_keys($doms);
    if (!$doms || count($doms) > 50) { flash('Tick or enter 1 to 50 domains.', 'err'); redirect($back); }
    $shared = array_values(array_intersect($doms, $local));
    [$rc, $out] = mailroomctl('lan-set', $mode, $mode === 'host' ? $host : '-', (string)$port, $tls, ...$doms);
    if ($rc !== 0) { flash("Saving send connector 2 failed: $out", 'err'); redirect($back); }
    set_setting('lan_enabled', '1');
    set_setting('lan_mode', $mode);
    set_setting('lan_host', $mode === 'host' ? $host : '');
    set_setting('lan_port', (string)$port);
    set_setting('lan_tls', $tls);
    set_setting('lan_domains', implode(' ', $doms));
    q('UPDATE domain SET lan_shared=0');
    foreach ($shared as $d) q('UPDATE domain SET lan_shared=1 WHERE domain=?', [$d]);
    audit('lan_set', "$mode " . ($mode === 'host' ? "$host:$port" : "port $port") . " $tls: " . implode(' ', $doms));
    flash('Mail for ' . implode(', ', $doms) . ' now goes ' . ($mode === 'host' ? "to $host:$port" : 'to the MX found in the local DNS')
        . '.' . ($shared ? ' Shared with Mailroom: ' . implode(', ', $shared) . ' (its mailboxes here stay here).' : '')
        . ' Send a test e-mail to check it.');
    redirect($back);
}

function act_lan_off(): void
{
    [$rc, $out] = mailroomctl('lan-off');
    if ($rc !== 0) { flash("Failed: $out", 'err'); redirect('?p=settings#lan'); }
    set_setting('lan_enabled', '0');
    q('UPDATE domain SET lan_shared=0');
    audit('lan_off');
    flash('Send connector 2 removed. All outgoing mail uses send connector 1 again.');
    redirect('?p=settings#lan');
}

