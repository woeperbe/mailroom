<?php
// Statistics page: connections, received/sent mail, spam and rejections - on Mailroom and on the cloud relay
declare(strict_types=1);

const STAT_LABELS = [
    'connections'   => ['Connections', 'SMTP connections from other servers and clients'],
    'received'      => ['Accepted', 'messages accepted into the queue'],
    'delivered'     => ['Delivered', 'delivered into mailboxes on this server'],
    'sent'          => ['Sent out', 'sent to other servers (internet or relay)'],
    'to_lan'        => ['To LAN server', 'handed to the server of send connector 2 (Exchange)'],
    'clean'         => ['Clean', 'scanned by Rspamd: no spam'],
    'spam'          => ['Spam', 'scanned by Rspamd: marked as spam (Junk folder)'],
    'greylist'      => ['Greylisted', 'asked to retry later'],
    'spam_rejected' => ['Spam refused', 'refused by the spam filter'],
    'rejected'      => ['Refused', 'connections refused by Postfix (unknown user, blocklists, …)'],
    'deferred'      => ['Deferred', 'delivery attempts that will be retried'],
    'bounced'       => ['Bounced', 'messages that could not be delivered'],
];

function stats_load(string $cmd, bool $fresh): array
{
    [$rc, $out] = $fresh ? mailroomctl($cmd, 'fresh') : mailroomctl($cmd);
    if ($rc !== 0) return ['error' => preg_replace('/^ERROR:\s*/', '', trim($out))];
    $d = json_decode($out, true);
    return is_array($d) && isset($d['days']) ? $d : ['error' => 'no valid answer'];
}

function stats_sum(array $days, string $k): int
{
    return array_sum(array_map(fn($d) => (int)($d[$k] ?? 0), $days));
}

/** stacked bars per day: clean / spam / refused */
function stats_chart(array $days, bool $rspamd, int $w = 640): string
{
    $series = $rspamd
        ? [['clean', 'Clean', 'c1'], ['spam', 'Spam', 'c2'], ['rejected', 'Refused', 'c3']]
        : [['received', 'Accepted', 'c1'], ['rejected', 'Refused', 'c3']];
    $max = 1;
    foreach ($days as $d) {
        $max = max($max, array_sum(array_map(fn($s) => (int)($d[$s[0]] ?? 0), $series)));
    }
    $h = $w < 600 ? 150 : ($w > 800 ? 220 : 170); $pad = 24; $n = count($days); $slot = ($w - 40) / max(1, $n); $bw = min(46, $slot * 0.55);
    $svg = '<svg class="statchart" viewBox="0 0 ' . $w . ' ' . ($h + $pad) . '" role="img" aria-label="Messages per day">';
    // recessive grid: 0, half, max
    foreach ([0, 0.5, 1] as $f) {
        $y = round($h - $f * ($h - 10), 1);
        $svg .= '<line class="grid" x1="36" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '"/>'
              . '<text class="ax" x="30" y="' . ($y + 4) . '" text-anchor="end">' . number_format((int)round($max * $f), 0, ',', '.') . '</text>';
    }
    foreach (array_values($days) as $i => $d) {
        $x = 40 + $i * $slot + ($slot - $bw) / 2;
        $y = $h;
        $tip = [];
        foreach ($series as [$k, $label, $cls]) {
            $v = (int)($d[$k] ?? 0);
            $tip[] = "$label: " . number_format($v, 0, ',', '.');
            if (!$v) continue;
            $hh = max(2, ($h - 10) * $v / $max);
            $y -= $hh;
            $svg .= '<rect class="s-' . $cls . '" x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bw, 1)
                  . '" height="' . round(max(1, $hh - 2), 1) . '" rx="3"><title>' . h($d['date'] . ' — ' . "$label: $v") . '</title></rect>';
        }
        // full-height hit target with the whole day in the tooltip
        $svg .= '<rect class="hit" x="' . round(40 + $i * $slot, 1) . '" y="0" width="' . round($slot, 1) . '" height="' . $h . '">'
              . '<title>' . h(date('D j M', strtotime($d['date'])) . "\n" . implode("\n", $tip)) . '</title></rect>'
              . '<text class="ax" x="' . round($x + $bw / 2, 1) . '" y="' . ($h + 16) . '" text-anchor="middle">'
              . h(date('D j', strtotime($d['date']))) . '</text>';
    }
    $svg .= '</svg><div class="legend">';
    foreach ($series as [, $label, $cls]) $svg .= '<span><i class="sw s-' . $cls . '"></i>' . h($label) . '</span>';
    return $svg . '</div>';
}

function stats_block(string $title, array $s, string $id): void
{
    if (isset($s['error'])) {
        echo '<p><span class="pill bad">not available</span> ' . h($s['error']) . '</p>';
        return;
    }
    $days = $s['days'];
    $today = end($days);
    $rs = !empty($s['rspamd']);
    $keys = array_keys(STAT_LABELS);
    $used = array_values(array_filter($keys, fn($k) => stats_sum($days, $k) > 0 || in_array($k, ['connections', 'received', 'rejected'], true)
                                                       || ($rs && in_array($k, ['clean', 'spam'], true))));
    // headline tiles: 7 days
    $scanned = stats_sum($days, 'clean') + stats_sum($days, 'spam') + stats_sum($days, 'spam_rejected') + stats_sum($days, 'greylist');
    $conn = stats_sum($days, 'connections');
    $tiles = [
        ['Connections', $conn, 'today ' . number_format((int)$today['connections'], 0, ',', '.')],
        ['Refused', stats_sum($days, 'rejected'), $conn ? round(stats_sum($days, 'rejected') * 100 / $conn) . '% of the connections' : ''],
    ];
    if ($rs) {
        $tiles[] = ['Spam', stats_sum($days, 'spam') + stats_sum($days, 'spam_rejected'),
                    $scanned ? round((stats_sum($days, 'spam') + stats_sum($days, 'spam_rejected')) * 100 / $scanned) . '% of the scanned mail' : ''];
    }
    $tiles[] = ['Accepted', stats_sum($days, 'received'), 'today ' . number_format((int)$today['received'], 0, ',', '.')];
    echo '<div class="tiles">';
    foreach ($tiles as [$l, $v, $sub]) {
        echo '<div class="tile"><div class="tl">' . h($l) . ' <span class="hint">· 7 days</span></div><div class="tv">'
           . number_format((int)$v, 0, ',', '.') . '</div><div class="hint">' . h($sub) . '</div></div>';
    }
    echo '</div>';
    echo stats_chart($days, $rs, 1000);

    echo '<details' . ($id === 'local' ? '' : '') . '><summary>Per day</summary><div class="tablewrap"><table class="small statdays"><thead><tr><th>Day</th>';
    foreach ($used as $k) echo '<th class="r" title="' . h(STAT_LABELS[$k][1]) . '">' . h(STAT_LABELS[$k][0]) . '</th>';
    echo '</tr></thead><tbody>';
    foreach (array_reverse($days) as $d) {
        echo '<tr><td>' . h(date('D j M', strtotime($d['date']))) . '</td>';
        foreach ($used as $k) echo '<td class="r">' . number_format((int)($d[$k] ?? 0), 0, ',', '.') . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></details>';

    echo '<div class="grid2 statlists">';
    if ($s['reasons']) {
        echo '<div><h3>Why connections were refused</h3><table class="small"><tbody>';
        foreach ($s['reasons'] as [$r, $n]) echo '<tr><td>' . h($r) . '</td><td class="r">' . number_format((int)$n, 0, ',', '.') . '</td></tr>';
        echo '</tbody></table></div>';
    }
    if ($s['reject_clients']) {
        echo '<div><h3>Most refused senders (IP)</h3><table class="small"><tbody>';
        foreach ($s['reject_clients'] as [$ip, $n]) echo '<tr><td><code>' . h($ip) . '</code></td><td class="r">' . number_format((int)$n, 0, ',', '.') . '</td></tr>';
        echo '</tbody></table></div>';
    }
    if (!empty($s['blocked_countries'])) {
        $names = function_exists('geo_countries') ? geo_countries() : [];
        echo '<div><h3>Blocked countries (hits)</h3><table class="small"><tbody>';
        foreach ($s['blocked_countries'] as [$cc, $n]) echo '<tr><td><code>' . h($cc) . '</code> ' . h($names[$cc] ?? '') . '</td><td class="r">' . number_format((int)$n, 0, ',', '.') . '</td></tr>';
        echo '</tbody></table></div>';
    }
    if (!empty($s['spam_symbols'])) {
        echo '<div><h3>Top spam signs (Rspamd)</h3><table class="small"><tbody>';
        foreach ($s['spam_symbols'] as [$sym, $n]) echo '<tr><td><code>' . h($sym) . '</code></td><td class="r">' . number_format((int)$n, 0, ',', '.') . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</div><p class="hint">From the logs of ' . h($s['host'] ?? '') . ', ' . h($s['generated'] ?? '') . '.'
       . (!empty($s['ignored']) ? ' Not counted: ' . h(implode(', ', $s['ignored'])) . '.' : '') . '</p>';
}

function stats_relay_cfg(): array
{
    [, $out] = mailroomctl('stats-relay-show');
    $c = ['HOST' => '', 'USER' => 'root', 'PUBKEY' => ''];
    foreach (preg_split('/\R/', $out) as $l) if (preg_match('/^([A-Z_]+)=(.*)$/', $l, $m)) $c[$m[1]] = $m[2];
    return $c;
}

function page_stats(): void
{
    head('Statistics');
    $fresh = isset($_GET['fresh']);
    echo '<p><a class="btn small" href="?p=stats&amp;fresh=1">Refresh now</a> <span class="hint">Last 7 days. '
       . 'Mailroom is re-read every 5 minutes, the relay every 10 minutes.</span></p>';

    echo '<section class="card"><h2>Mailroom</h2>';
    stats_block('Mailroom', stats_load('stats-local', $fresh), 'local');
    echo '</section>';

    $cloud = cloud_cfg();
    $rc = stats_relay_cfg();
    echo '<section class="card" id="relaystats"><h2>Cloud relay' . ($cloud['host'] ? ' <span class="hint">' . h($cloud['host']) . '</span>' : '') . '</h2>';
    if ($rc['HOST'] !== '') {
        stats_block('Relay', stats_load('stats-relay', $fresh), 'relay');
        echo '<details><summary>Relay connection settings</summary>';
    }
    stats_relay_setup($rc, $cloud);
    if ($rc['HOST'] !== '') echo '</details>';
    echo '</section>';
    [, $ign] = mailroomctl('stats-ignore-show');
    $ign = trim(preg_replace('/\s+/', ' ', $ign));
    echo '<section class="card" id="ignore"><h2>Leave out of the statistics</h2>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="stats_ignore"><div class="grid2">'
       . '<label>IP addresses (separated by spaces)<input name="ips" value="' . h($ign) . '" placeholder="192.168.1.30"></label>'
       . '<div class="formbtn"><button>Save</button></div></div>'
       . '<p class="hint">Connections and refusals from these addresses are not counted, for example a server on your LAN '
       . 'with a known configuration problem. Their mail is handled exactly as before; only the numbers change.</p></form></section>';

    foot();
}

function stats_relay_setup(array $rc, array $cloud): void
{
    echo '<p class="hint">The relay counts what Mailroom never sees: connections from the internet that the relay refuses '
       . '(blocklists, unknown users, …). Mailroom reads the relay\'s statistics over SSH with its own key, which on the relay '
       . 'can only run the statistics script.</p>';
    if ($rc['PUBKEY'] === '') {
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="stats_relay_key">'
           . '<p><button>1. Create Mailroom\'s key</button></p></form>';
        return;
    }
    $script = (string)@file_get_contents('/usr/local/sbin/mailroom-mailstats');
    if ($script === '') $script = (string)@file_get_contents(__DIR__ . '/../../bin/mailroom-mailstats');
    $install = "cat > /usr/local/sbin/mailroom-mailstats <<'MAILROOM_EOF'\n" . rtrim($script) . "\nMAILROOM_EOF\n"
             . "chmod 755 /usr/local/sbin/mailroom-mailstats\n/usr/local/sbin/mailroom-mailstats | head -c 200; echo";
    $from = $cloud['home_ip'] !== '' ? ',from="' . $cloud['home_ip'] . '"' : '';
    $line = 'command="/usr/local/sbin/mailroom-mailstats"' . $from . ',restrict ' . $rc['PUBKEY'];
    echo '<h3>1. Install the statistics script on the relay</h3><p>As root on the relay, paste this block. It only reads the mail logs and prints counts.</p>'
       . relay_block('stats-install', 'install mailroom-mailstats', 'paste in a root shell on the relay', $install)
       . '<h3>2. Allow Mailroom\'s key</h3><p>Add this line to <code>/root/.ssh/authorized_keys</code> on the relay'
       . ($from ? ' (only from your home IP <code>' . h($cloud['home_ip']) . '</code>)' : '') . ':</p>'
       . relay_block('stats-key', 'authorized_keys line', '/root/.ssh/authorized_keys on the relay', $line)
       . '<h3>3. Relay address</h3>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="stats_relay_save"><div class="grid3">'
       . '<label>Relay address<input name="host" required value="' . h($rc['HOST'] ?: ($cloud['ip'] ?: $cloud['host'])) . '"></label>'
       . '<label>SSH user<input name="user" required value="' . h($rc['USER'] ?: 'root') . '"></label><div></div></div>'
       . '<p><button class="primary">Save and read the statistics</button>'
       . ($rc['HOST'] !== '' ? ' ' : '') . '</p></form>';
    if ($rc['HOST'] !== '') {
        echo confirm_btn('stats_relay_off', [], 'Stop reading the relay', 'Stop showing the relay statistics?', 'small danger');
    }
}

function act_stats_ignore(): void
{
    $ips = preg_split('/[\s,;]+/', trim((string)($_POST['ips'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) { flash("Not an IP address: $ip", 'err'); redirect('?p=stats#ignore'); }
    }
    [$rc, $out] = mailroomctl('stats-ignore-set', ...$ips);
    if ($rc === 0) audit('stats_ignore', implode(' ', $ips));
    flash($rc === 0 ? ($ips ? 'Left out of the statistics: ' . implode(', ', $ips) . '.' : 'All addresses are counted again.') : $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=stats');
}

function act_stats_relay_key(): void
{
    [$rc, $out] = mailroomctl('stats-relay-key');
    flash($rc === 0 ? 'Key created. Follow the steps below on the relay.' : "Failed: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=stats#relaystats');
}

function act_stats_relay_save(): void
{
    [$rc, $out] = mailroomctl('stats-relay-set', strtolower(trim((string)($_POST['host'] ?? ''))), trim((string)($_POST['user'] ?? 'root')));
    if ($rc !== 0) { flash('Not saved: ' . preg_replace('/^ERROR:\s*/', '', $out), 'err'); redirect('?p=stats#relaystats'); }
    [$rc2, $out2] = mailroomctl('stats-relay', 'fresh');
    audit('stats_relay_set', (string)($_POST['host'] ?? ''));
    flash($rc2 === 0 ? 'The relay statistics are read.' : 'Saved, but reading failed: ' . preg_replace('/^ERROR:\s*/', '', $out2), $rc2 === 0 ? 'ok' : 'err');
    redirect('?p=stats#relaystats');
}

function act_stats_relay_off(): void
{
    mailroomctl('stats-relay-off');
    flash('The relay statistics are no longer read.');
    redirect('?p=stats');
}

/** Dashboard: short summary of today and the last 7 days */
function dashboard_mailstats(): void
{
    $s = stats_load('stats-local', false);
    echo '<h2>Mail</h2>';
    if (isset($s['error'])) {
        echo '<p class="hint">No statistics: ' . h($s['error']) . '</p>';
        return;
    }
    $days = $s['days'];
    $t = end($days);
    echo stats_chart($days, !empty($s['rspamd']), 480);
    $rows = [
        ['Accepted', 'received'], ['Delivered to mailboxes', 'delivered'], ['Sent out', 'sent'],
        ['To LAN server', 'to_lan'], ['Spam', 'spam'], ['Refused', 'rejected'], ['Deferred', 'deferred'], ['Bounced', 'bounced'],
    ];
    $f = fn(int $n) => number_format($n, 0, ',', '.');
    echo '<table class="kv dmail"><thead><tr><th></th><th class="r">Today</th><th class="r">7 days</th></tr></thead><tbody>';
    foreach ($rows as [$label, $k]) {
        $week = stats_sum($days, $k);
        if ($week === 0 && in_array($k, ['to_lan', 'deferred', 'bounced'], true)) continue;   // hide empty extras
        if ($k === 'spam' && empty($s['rspamd'])) continue;
        echo '<tr><th>' . h($label) . '</th><td class="r">' . $f((int)($t[$k] ?? 0)) . '</td><td class="r">' . $f($week) . '</td></tr>';
    }
    $scanned = stats_sum($days, 'clean') + stats_sum($days, 'spam') + stats_sum($days, 'spam_rejected');
    echo '</tbody></table><p class="hint">'
       . ($scanned ? round((stats_sum($days, 'spam') + stats_sum($days, 'spam_rejected')) * 100 / $scanned) . '% of the scanned mail was spam this week. ' : '')
       . '<a href="?p=stats">All statistics →</a></p>';
}

/** Dashboard: services on the cloud relay (from the statistics channel; cached, refreshed in the background) */
function dashboard_relay_services(): void
{
    if (stats_relay_cfg()['HOST'] === '') return;
    $name = cloud_cfg()['host'] ?: 'relay';
    [$rc, $out] = mailroomctl('stats-relay', 'cached');
    $d = $rc === 0 ? json_decode($out, true) : null;
    echo '<h3 class="svc-sub">Relay server <span class="hint">' . h($name) . '</span></h3>';
    if (!is_array($d)) {
        echo '<p class="hint">No answer from the relay yet' . ($rc !== 0 ? ': ' . h(preg_replace('/^ERROR:\s*/', '', trim($out))) : '')
           . '. <a href="?p=stats#relaystats">Statistics →</a></p>';
        return;
    }
    if (!isset($d['services'])) {
        echo '<p class="hint">Update the statistics script on the relay to see its services (Statistics page, step 1).</p>';
        return;
    }
    echo '<table class="svc"><tbody>';
    foreach ($d['services'] as [$svc, $st]) {
        $okc = $st === 'active' ? 'ok' : 'bad';
        echo '<tr><td>' . h($svc) . '</td><td><span class="pill ' . $okc . '">' . h($st) . '</span></td><td class="r hint">relay</td></tr>';
    }
    echo '</tbody></table><p class="hint">Checked ' . h($d['generated'] ?? '') . ' (every 10 minutes).</p>';
}
