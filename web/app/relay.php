<?php
// Cloud relay page: an outside Postfix relay server that receives mail for the
// domains (MX) and forwards it to Mailroom, and that Mailroom sends out through.
// Built to run next to an existing setup (e.g. Exchange) during a test phase:
// only the domains ticked here are routed to Mailroom on the relay.
declare(strict_types=1);

const CLOUD_IN_TLS  = ['required' => 'TLS required', 'optional' => 'TLS when available', 'none' => 'No encryption'];
const CLOUD_OUT_TLS = ['starttls' => 'STARTTLS', 'tls' => 'SSL/TLS', 'none' => 'No encryption'];

function cloud_cfg(): array
{
    $routed = array_values(array_filter(explode(',', setting('cloud_routed', ''))));
    return [
        'enabled'      => setting('cloud_enabled', '0') === '1',
        'host'         => setting('cloud_host', ''),
        'ip'           => setting('cloud_ip', ''),
        'home_addr'    => setting('cloud_home_addr', ''),
        'home_ip'      => setting('cloud_home_ip', ''),
        'in_port'      => setting('cloud_in_port', '2526'),
        'in_tls'       => setting('cloud_in_tls', 'required'),
        'out_port'     => setting('cloud_out_port', '2587'),
        'out_tls'      => setting('cloud_out_tls', 'starttls'),
        'out_existing' => setting('cloud_out_existing', '0') === '1',
        'routed'       => $routed,
        // relay server options: 'keep' leaves the relay's current value untouched
        'opt_verify'   => setting('cloud_opt_verify', 'yes'),    // yes | no
        'opt_cert'     => setting('cloud_opt_cert', 'keep'),     // keep | letsencrypt
        'opt_size'     => setting('cloud_opt_size', 'keep'),     // keep | 50mb
        'opt_tlsproto' => setting('cloud_opt_tlsproto', 'keep'), // keep | tls12
    ];
}

function is_private_ip(string $ip): bool
{
    return (bool)preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|127\.)/', $ip);
}

function select_opts(array $opts, string $cur): string
{
    $o = '';
    foreach ($opts as $v => $label) {
        $o .= '<option value="' . h($v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    return $o;
}

// ------------------------------------------------------------------ page ---
function relay_download_if_asked(array $c): void
{
    if (($_GET['download'] ?? '') === 'script' && $c['host'] !== '') {
        header('Content-Type: text/x-shellscript; charset=utf-8');
        header('Content-Disposition: attachment; filename="mailroom-cloud-relay.sh"');
        echo cloud_relay_script($c);
        exit;
    }
}

function relay_tabs(string $active): void
{
    $t = fn($p, $label) => '<a class="tab' . ($active === $p ? ' cur' : '') . '" href="?p=' . $p . '">' . $label . '</a>';
    echo '<div class="tabs">' . $t('relay', 'Mailroom side') . $t('relayserver', 'Relay server setup') . '</div>';
}

function page_relay(): void
{
    $c = cloud_cfg();
    relay_download_if_asked($c);

    head('Cloud relay');
    relay_tabs('relay');
    $pub = is_private_ip(server_ip()) ? '' : server_ip();
    $defHome = $c['home_addr'] !== '' ? $c['home_addr'] : $pub;
    $defHomeIp = $c['home_ip'] !== '' ? $c['home_ip'] : $pub;
    $domains = q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);

    $inLabel = CLOUD_IN_TLS[$c['in_tls']] ?? $c['in_tls'];
    $outLabel = CLOUD_OUT_TLS[$c['out_tls']] ?? $c['out_tls'];
    echo '<section class="card"><h2>How it works</h2>'
       . '<pre class="small">Internet ──25──▶ relay server ──' . h($c['in_port']) . ' (' . h($inLabel) . ')──▶ your router ──▶ Mailroom   incoming
Mailroom ──' . h($c['out_port']) . ' (' . h($outLabel) . ')──▶ relay server ──25──▶ Internet                    outgoing</pre>'
       . '<p class="hint">The relay server is the public face of your mail (the MX). For the domains you route to Mailroom it '
       . 'checks that the recipient exists by asking Mailroom, and forwards the mail. Domains you do not tick keep their '
       . 'current route on the relay (for example to Exchange), so you can test and switch one domain at a time. '
       . 'Mailroom keeps doing the spam filtering, DKIM signing and storage.</p>'
       . '<p>' . ($c['enabled']
            ? '<span class="pill ok">active on Mailroom</span> Accepting mail on port <code>' . h($c['in_port']) . '</code> from <code>'
              . h($c['ip']) . '</code>; sending through <code>' . h($c['host'] . ':' . $c['out_port']) . '</code>. '
              . 'Routed to Mailroom on the relay: <b>' . h($c['routed'] ? implode(', ', $c['routed']) : 'none yet (test phase)') . '</b>'
            : '<span class="pill">not configured</span>') . '</p></section>';

    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="cloud_save">'
       . '<h2>Relay server</h2><div class="grid2">'
       . '<label>Relay server host name (its Postfix <code>myhostname</code>)'
       . '<input name="host" required placeholder="relay.example.com" value="' . h($c['host']) . '"></label>'
       . '<label>Relay server public IPv4 address<input name="ip" required placeholder="203.0.113.25" value="' . h($c['ip']) . '"></label>'
       . '</div>'

       . '<h2>Incoming: relay → Mailroom</h2><div class="grid3">'
       . '<label>Relay delivers to (public IP or DynDNS name)'
       . '<input name="home_addr" required placeholder="home.example.com" value="' . h($defHome) . '"></label>'
       . '<label>Mailroom listens on port<input type="number" name="in_port" min="1024" max="65535" required value="' . h($c['in_port']) . '"></label>'
       . '<label>Security<select name="in_tls">' . select_opts(CLOUD_IN_TLS, $c['in_tls']) . '</select></label>'
       . '</div><p class="hint">During the test phase use a different port than your current server (e.g. Exchange on 2525, '
       . 'Mailroom on 2526) and forward that port on your router to Mailroom.</p>'

       . '<h2>Outgoing: Mailroom → relay</h2><div class="grid3">'
       . '<label>Relay port for Mailroom<input type="number" name="out_port" min="1" max="65535" required value="' . h($c['out_port']) . '"></label>'
       . '<label>Security<select name="out_tls">' . select_opts(CLOUD_OUT_TLS, $c['out_tls']) . '</select></label>'
       . '<label>Your home public IPv4 (allowed to send)<input name="home_ip" required placeholder="203.0.113.10" value="' . h($defHomeIp) . '"></label>'
       . '</div><label class="check"><input type="checkbox" name="out_existing" value="1"' . ($c['out_existing'] ? ' checked' : '') . '> '
       . 'This port already exists on the relay and accepts my home IP (e.g. the port Exchange uses today): do not create a new listener</label>'

       . '<h2>Domains routed to Mailroom on the relay</h2>';
    if ($domains) {
        echo '<div class="names">';
        foreach ($domains as $d) {
            echo '<label class="check"><input type="checkbox" name="routed[]" value="' . h($d) . '"'
               . (in_array($d, $c['routed'], true) ? ' checked' : '') . '> ' . h($d) . '</label>';
        }
        echo '</div><p class="hint">Unticked domains keep their current route on the relay. Tick a domain when you are ready to '
           . 'switch it to Mailroom; untick it to switch back. After a change, run the relay script again.</p>';
    } else {
        echo '<p class="hint">No domains yet.</p>';
    }
    echo '<p><button class="primary">Save and apply on Mailroom</button></p></form>';
    if ($c['enabled']) {
        echo '<p>' . confirm_btn('cloud_off', [], 'Stop using the relay server', 'Stop receiving and sending through the relay server on Mailroom?', 'small danger') . '</p>';
    }

    if ($c['host'] === '') {
        foot();
        return;
    }

    // ---------------------------------------------------- security checks ---
    echo '<section class="card"><h2>Security checklist</h2>'
       . '<p class="hint">Checked live in DNS. Fix anything that is not green, then reload this page.</p>'
       . dns_toggle('?p=relay')
       . '<table><thead><tr><th>Check</th><th>Expected</th><th>Status</th></tr></thead><tbody>';
    foreach (relay_global_checks($c) as $row) {
        echo relay_check_row(...$row);
    }
    echo '</tbody></table>';
    foreach (q('SELECT domain, dkim_selector FROM domain WHERE active=1 ORDER BY domain')->fetchAll() as $d) {
        $live = in_array($d['domain'], $c['routed'], true);
        echo '<h2>' . h($d['domain']) . ' ' . ($live ? '<span class="pill ok">routed to Mailroom</span>' : '<span class="pill">current route kept</span>')
           . '</h2><table><tbody>';
        foreach (relay_domain_checks($c, $d['domain'], $d['dkim_selector']) as $row) {
            echo relay_check_row(...$row);
        }
        echo '</tbody></table>';
    }
    echo '<p class="hint">The full list of DNS records per domain is on each domain\'s page.</p></section>';

    echo '<section class="card"><h2>Next: the relay server</h2><p>The files, settings and step-by-step instructions for the relay '
       . 'server, with options to keep its current settings, are on the <a href="?p=relayserver">Relay server setup</a> tab.</p></section>';
    foot();
}

function relay_check_row(string $label, string $expected, string $status, string $note = ''): string
{
    $cls = ['ok' => 'ok', 'missing' => 'bad', 'different' => 'warn', 'off' => 'bad', 'optional' => 'warn'][$status] ?? '';
    return '<tr><td>' . h($label) . ($note !== '' ? '<div class="hint">' . h($note) . '</div>' : '') . '</td>'
         . '<td><code>' . h($expected) . '</code></td><td><span class="pill ' . $cls . '">' . h($status) . '</span></td></tr>';
}

function relay_dns_off(): bool
{
    return (bool)getenv('MAILROOM_NO_DNS');
}

function relay_global_checks(array $c): array
{
    $rows = [];
    $a = relay_dns_off() ? 'unknown' : (gethostbyname($c['host']) === $c['ip'] ? 'ok' : 'different');
    $rows[] = ['Relay host name → IP (A record)', $c['host'] . ' → ' . $c['ip'], $a];
    $ptr = relay_dns_off() ? 'unknown' : (strtolower(rtrim((string)@gethostbyaddr($c['ip']), '.')) === strtolower($c['host']) ? 'ok' : 'different');
    $rows[] = ['Reverse DNS (PTR) of the relay IP', $c['ip'] . ' → ' . $c['host'], $ptr, 'Set at the relay\'s hosting provider. Without it, many receivers reject or junk your mail.'];
    $inSt = ['required' => 'ok', 'optional' => 'optional', 'none' => 'off'][$c['in_tls']] ?? 'off';
    $outSt = $c['out_tls'] === 'none' ? 'off' : 'ok';
    $rows[] = ['Encryption relay → Mailroom (port ' . $c['in_port'] . ')', CLOUD_IN_TLS[$c['in_tls']] ?? '', $inSt];
    $rows[] = ['Encryption Mailroom → relay (port ' . $c['out_port'] . ')', CLOUD_OUT_TLS[$c['out_tls']] ?? '', $outSt];
    $rows[] = ['Incoming port open only for the relay', $c['ip'], $c['enabled'] ? 'ok' : 'off', 'Firewall and Postfix on Mailroom'];
    return $rows;
}

function relay_domain_checks(array $c, string $domain, string $selector): array
{
    $rows = [];
    [, $dkim] = mailroomctl('dkim-show', $domain, $selector);
    $fake = str_starts_with($dkim, 'fake');
    $hasKey = $dkim !== '' && $dkim !== 'NONE' && !$fake;
    $rows[] = ['DKIM key on Mailroom', "selector $selector", $fake ? 'unknown' : ($hasKey ? 'ok' : 'missing'),
               'Mailroom signs every outgoing message; the relay must not change them'];
    $rows[] = ['DKIM record published', "$selector._domainkey.$domain",
               $fake ? 'unknown' : ($hasKey ? dns_check('TXT', "$selector._domainkey.$domain", $dkim) : 'missing'),
               'While Exchange still sends for this domain, keep its own DKIM record too (different selector)'];
    $rows[] = ['MX points to the relay', "10 {$c['host']}.", dns_check('MX', $domain, "10 {$c['host']}.")];
    $spf = 'unknown';
    if (!relay_dns_off()) {
        $spf = 'missing';
        foreach ((array)@dns_get_record($domain, DNS_TXT) as $r) {
            $t = strtolower((string)($r['txt'] ?? ''));
            if (str_starts_with($t, 'v=spf1')) {
                $spf = (str_contains($t, strtolower($c['host'])) || str_contains($t, $c['ip'])) ? 'ok' : 'different';
            }
        }
    }
    $rows[] = ['SPF allows the relay', "v=spf1 a:{$c['host']} mx -all", $spf];
    $dmarc = 'unknown';
    if (!relay_dns_off()) {
        $dmarc = 'missing';
        foreach ((array)@dns_get_record("_dmarc.$domain", DNS_TXT) as $r) {
            if (stripos((string)($r['txt'] ?? ''), 'v=DMARC1') === 0) $dmarc = 'ok';
        }
    }
    $rows[] = ['DMARC policy', "_dmarc.$domain", $dmarc];
    return $rows;
}

// --------------------------------------------------------------- actions ---
function act_cloud_save(): void
{
    $back = '?p=relay';
    $host = strtolower(trim((string)($_POST['host'] ?? '')));
    $ip = trim((string)($_POST['ip'] ?? ''));
    $homeAddr = strtolower(trim((string)($_POST['home_addr'] ?? '')));
    $homeIp = trim((string)($_POST['home_ip'] ?? ''));
    $in = (int)($_POST['in_port'] ?? 0);
    $out = (int)($_POST['out_port'] ?? 0);
    $inTls = (string)($_POST['in_tls'] ?? 'required');
    $outTls = (string)($_POST['out_tls'] ?? 'starttls');
    $existing = !empty($_POST['out_existing']);
    $v4 = fn($x) => (bool)filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);

    if (!valid_domain($host)) { flash('Invalid relay host name.', 'err'); redirect($back); }
    if (!$v4($ip) || is_private_ip($ip)) { flash('Enter the relay\'s public IPv4 address.', 'err'); redirect($back); }
    if (!valid_domain($homeAddr) && !$v4($homeAddr)) { flash('Invalid home address (public IP or DynDNS name).', 'err'); redirect($back); }
    if (!$v4($homeIp) || is_private_ip($homeIp)) { flash('Enter your home public IPv4 address (not a 192.168.x.x address).', 'err'); redirect($back); }
    if ($in < 1024 || $in > 65535) { flash('Incoming port: use 1024-65535.', 'err'); redirect($back); }
    if ($out < 1 || $out > 65535) { flash('Invalid outgoing port.', 'err'); redirect($back); }
    if (!isset(CLOUD_IN_TLS[$inTls]) || !isset(CLOUD_OUT_TLS[$outTls])) { flash('Invalid security setting.', 'err'); redirect($back); }
    $known = q('SELECT domain FROM domain WHERE active=1')->fetchAll(PDO::FETCH_COLUMN);
    $routed = array_values(array_intersect($known, (array)($_POST['routed'] ?? [])));
    sort($routed);

    [$rc, $o] = mailroomctl('inbound-set', (string)$in, $ip, $host, $inTls === 'required' ? 'encrypt' : 'may');
    if ($rc !== 0) { flash("Incoming setup failed: $o", 'err'); redirect($back); }
    [$rc, $o] = mailroomctl_input('', 'relay-set', $host, (string)$out, $outTls);
    if ($rc !== 0) { flash("Outgoing setup failed: $o", 'err'); redirect($back); }

    foreach (['cloud_enabled' => '1', 'cloud_host' => $host, 'cloud_ip' => $ip, 'cloud_home_addr' => $homeAddr,
              'cloud_home_ip' => $homeIp, 'cloud_in_port' => (string)$in, 'cloud_in_tls' => $inTls,
              'cloud_out_port' => (string)$out, 'cloud_out_tls' => $outTls, 'cloud_out_existing' => $existing ? '1' : '0',
              'cloud_routed' => implode(',', $routed),
              // keep the two connector cards in Settings in sync
              'inbound_enabled' => '1', 'inbound_port' => (string)$in, 'inbound_ips' => $ip, 'inbound_host' => $host,
              'relay_enabled' => '1', 'relay_host' => $host, 'relay_port' => (string)$out, 'relay_tls' => $outTls,
              'relay_user' => ''] as $k => $v) {
        set_setting($k, $v);
    }
    audit('cloud_relay_set', "$host ($ip) in:$in/$inTls out:$out/$outTls" . ($existing ? ' (existing port)' : '')
        . ' routed:' . ($routed ? implode(',', $routed) : 'none'));
    flash("Saved and applied on Mailroom. Next: forward port $in on your router to Mailroom, then download and run the "
        . 'relay script on ' . $host . '. Routed to Mailroom: ' . ($routed ? implode(', ', $routed) : 'no domains yet (test phase)') . '.');
    redirect($back);
}

function act_cloud_off(): void
{
    mailroomctl('inbound-off');
    mailroomctl('relay-off');
    foreach (['cloud_enabled', 'inbound_enabled', 'relay_enabled'] as $k) set_setting($k, '0');
    audit('cloud_relay_off');
    flash('Mailroom no longer uses the relay server. On the relay, run the script with --remove to take Mailroom\'s settings out.');
    redirect('?p=relay');
}

// ------------------------------------------------ relay server script ---
function cloud_relay_script(array $c): string
{
    $all = q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN);
    $vars = [
        '@RELAY_HOST@'   => $c['host'],
        '@HOME_ADDR@'    => $c['home_addr'],
        '@HOME_IP@'      => $c['home_ip'],
        '@IN_PORT@'      => $c['in_port'],
        '@IN_TLS@'       => ['required' => 'encrypt', 'optional' => 'may', 'none' => 'none'][$c['in_tls']] ?? 'may',
        '@OUT_PORT@'     => $c['out_port'],
        '@OUT_TLS@'      => $c['out_tls'],
        '@OUT_EXISTING@' => $c['out_existing'] ? 'yes' : 'no',
        '@ROUTED@'       => implode(' ', $c['routed']),
        '@OPT_VERIFY@'   => $c['opt_verify'] === 'yes' ? 'yes' : 'no',
        '@OPT_CERT@'     => $c['opt_cert'] === 'letsencrypt' ? 'letsencrypt' : 'keep',
        '@OPT_SIZE@'     => $c['opt_size'] === '50mb' ? '50mb' : 'keep',
        '@OPT_TLSPROTO@' => $c['opt_tlsproto'] === 'tls12' ? 'tls12' : 'keep',
        '@ALL@'          => implode(' ', $all),
        '@DATE@'         => date('Y-m-d H:i'),
        '@MAILROOM@'     => (string)cfg('hostname'),
    ];
    return strtr(<<<'SH'
#!/usr/bin/env bash
# =============================================================================
#  Mailroom - configuration for the relay server @RELAY_HOST@
#  Generated by @MAILROOM@ on @DATE@
#
#    bash mailroom-cloud-relay.sh            apply / update (safe to run again)
#    bash mailroom-cloud-relay.sh --remove   take everything Mailroom added out again
#
#  Works next to an existing setup (e.g. Exchange): only the domains listed in
#  ROUTED are sent to Mailroom; all other domains keep their current route.
#  Existing routes, ports and restrictions are not changed or removed.
# =============================================================================
set -euo pipefail

ROUTED="@ROUTED@"            # domains routed to Mailroom
HOME_ADDR="@HOME_ADDR@"      # where the relay delivers Mailroom's mail
IN_PORT="@IN_PORT@"
IN_TLS="@IN_TLS@"            # encrypt | may | none
HOME_IP="@HOME_IP@"          # Mailroom's public IP, allowed to send out
OUT_PORT="@OUT_PORT@"
OUT_TLS="@OUT_TLS@"          # starttls | tls | none
OUT_EXISTING="@OUT_EXISTING@"  # yes = port already exists here, do not create a listener
RELAY_HOST="@RELAY_HOST@"
# Options (chosen on Mailroom's "Relay server setup" page; keep = leave the relay's value as it is)
OPT_VERIFY="@OPT_VERIFY@"      # yes = reject unknown recipients by asking Mailroom
OPT_CERT="@OPT_CERT@"          # keep | letsencrypt
OPT_SIZE="@OPT_SIZE@"          # keep | 50mb
OPT_TLSPROTO="@OPT_TLSPROTO@"  # keep | tls12
DIR=/etc/postfix/mailroom
# all domains on Mailroom (for information): @ALL@

[[ $EUID -eq 0 ]] || { echo "Run as root." >&2; exit 1; }
command -v postconf >/dev/null || { echo "Postfix is not installed." >&2; exit 1; }

list_has() { local cur; cur=$(postconf -h "$1" 2>/dev/null || true); [[ ",${cur// /}," == *",${2// /},"* ]]; }
add_to_list() {   # parameter value [prepend]
  local cur; cur=$(postconf -h "$1" 2>/dev/null || true)
  list_has "$1" "$2" && return 0
  if [[ -z ${cur// /} ]]; then postconf -e "$1 = $2"
  elif [[ ${3:-} == prepend ]]; then postconf -e "$1 = $2, $cur"
  else postconf -e "$1 = $cur, $2"; fi
}
remove_from_list() {   # parameter value
  local cur out="" item; cur=$(postconf -h "$1" 2>/dev/null || true)
  list_has "$1" "$2" || return 0
  IFS=',' read -ra items <<< "$cur"
  for item in "${items[@]}"; do
    item="${item#"${item%%[![:space:]]*}"}"; item="${item%"${item##*[![:space:]]}"}"
    [[ -z $item || ${item// /} == "${2// /}" ]] && continue
    out="${out:+$out, }$item"
  done
  postconf -e "$1 = $out"
}

stamp=$(date +%Y%m%d-%H%M%S)
backup() {
  cp -a /etc/postfix/main.cf "/etc/postfix/main.cf.before-mailroom-$stamp"
  cp -a /etc/postfix/master.cf "/etc/postfix/master.cf.before-mailroom-$stamp"
  echo "==> Backup: /etc/postfix/*.before-mailroom-$stamp"
}
check_and_reload() {
  if ! postfix check; then
    echo "Postfix reports a problem - restoring the backup." >&2
    cp -a "/etc/postfix/main.cf.before-mailroom-$stamp" /etc/postfix/main.cf
    cp -a "/etc/postfix/master.cf.before-mailroom-$stamp" /etc/postfix/master.cf
    exit 1
  fi
  systemctl reload postfix 2>/dev/null || postfix reload
}

remove_listener() {
  if [[ -f $DIR/listener ]]; then
    read -r lport lip < "$DIR/listener"
    postconf -MX "$lport/inet" 2>/dev/null || true
    if command -v ufw >/dev/null; then ufw delete allow from "$lip" to any port "$lport" proto tcp >/dev/null 2>&1 || true; fi
    rm -f "$DIR/listener"
    echo "    removed listener on port $lport"
  fi
}

# Remember the relay's own values of the settings this script may change,
# so --remove can put them back exactly (only recorded on the first run)
SCALARS="message_size_limit unverified_recipient_reject_code unverified_recipient_reject_reason smtpd_tls_cert_file smtpd_tls_key_file smtp_tls_policy_maps smtpd_tls_protocols smtp_tls_protocols smtpd_tls_mandatory_protocols smtp_tls_mandatory_protocols"
save_original() {
  [[ -f $DIR/original ]] && return 0
  local p line
  for p in $SCALARS; do
    line=$(postconf -n "$p" 2>/dev/null || true)
    if [[ -n $line ]]; then echo "$line"; else echo "$p = #ABSENT"; fi
  done > "$DIR/original"
}
restore_original() {
  [[ -f $DIR/original ]] || return 0
  local line p v
  while IFS= read -r line; do
    p=${line%% =*}; v=${line#*= }
    if [[ $v == "#ABSENT" ]]; then postconf -X "$p" 2>/dev/null || true; else postconf -e "$p = $v"; fi
  done < "$DIR/original"
}

# --------------------------------------------------------------- remove ---
if [[ ${1:-} == --remove ]]; then
  backup
  echo "==> Removing Mailroom's settings"
  remove_from_list transport_maps               "hash:$DIR/transport"
  remove_from_list relay_domains                "hash:$DIR/relay_domains"
  remove_from_list smtp_tls_policy_maps         "hash:$DIR/tls_policy"
  remove_from_list smtpd_recipient_restrictions "check_recipient_access hash:$DIR/verify_recipients"
  remove_listener
  postconf -X mailroom_clients mailroom_relay 2>/dev/null || true
  restore_original
  check_and_reload
  rm -rf "$DIR"
  echo "Done. All domains use the relay's own routes again."
  exit 0
fi

# ---------------------------------------------------------------- apply ---
backup
install -d -m 0755 "$DIR"
save_original

echo "==> Domains routed to Mailroom: ${ROUTED:-none (test phase)}"
: > "$DIR/relay_domains"; : > "$DIR/transport"; : > "$DIR/verify_recipients"
for d in $ROUTED; do
  printf '%s OK\n' "$d" >> "$DIR/relay_domains"
  printf '%s smtp:[%s]:%s\n' "$d" "$HOME_ADDR" "$IN_PORT" >> "$DIR/transport"
  # accept mail only for addresses that exist on Mailroom (asked live)
  [[ $OPT_VERIFY == yes ]] && printf '%s reject_unverified_recipient\n' "$d" >> "$DIR/verify_recipients"
done
printf '[%s]:%s %s\n' "$HOME_ADDR" "$IN_PORT" "$IN_TLS" > "$DIR/tls_policy"
for m in relay_domains transport verify_recipients tls_policy; do postmap "hash:$DIR/$m"; done

# Mailroom's routes come FIRST, so they win over older entries for the same
# domain; domains not listed here fall through to the relay's existing routes.
add_to_list transport_maps               "hash:$DIR/transport" prepend
add_to_list relay_domains                "hash:$DIR/relay_domains"
add_to_list smtp_tls_policy_maps         "hash:$DIR/tls_policy" prepend
if [[ $OPT_VERIFY == yes ]]; then
  add_to_list smtpd_recipient_restrictions "check_recipient_access hash:$DIR/verify_recipients" prepend
  postconf -e "unverified_recipient_reject_code = 550" \
              "unverified_recipient_reject_reason = Recipient address unknown"
  echo "    recipient verification: on"
else
  remove_from_list smtpd_recipient_restrictions "check_recipient_access hash:$DIR/verify_recipients"
  echo "    recipient verification: off (the relay accepts every address of the routed domains)"
fi

echo "==> Outgoing mail from Mailroom: port $OUT_PORT ($OUT_TLS)"
if [[ $OUT_EXISTING == yes ]]; then
  remove_listener
  echo "    using the existing port $OUT_PORT - no listener created"
  echo "    (it must already accept relaying from $HOME_IP)"
else
  [[ $OUT_PORT == 25 ]] && { echo "Use another port than 25 for Mailroom, or tick 'existing port'." >&2; exit 1; }
  if [[ -f $DIR/listener ]]; then read -r lport _ < "$DIR/listener"; [[ $lport != "$OUT_PORT" ]] && remove_listener; fi
  if postconf -M "$OUT_PORT/inet" 2>/dev/null | grep -q . && [[ ! -f $DIR/listener ]]; then
    echo "Port $OUT_PORT is already used in master.cf by another service. Choose another port," >&2
    echo "or tick 'This port already exists on the relay' on the Mailroom page." >&2
    exit 1
  fi
  printf '%s OK\n' "$HOME_IP" > "$DIR/mailroom_clients.cidr"
  # (master.cf overrides cannot contain spaces: named restrictions live in main.cf)
  postconf -e "mailroom_clients = check_client_access cidr:$DIR/mailroom_clients.cidr, reject" \
              "mailroom_relay = check_client_access cidr:$DIR/mailroom_clients.cidr, reject"
  postconf -M "$OUT_PORT/inet=$OUT_PORT inet n - y - - smtpd"
  case $OUT_TLS in
    starttls) lvl=encrypt; wrap=no ;;
    tls)      lvl=encrypt; wrap=yes ;;
    *)        lvl=may;     wrap=no ;;
  esac
  postconf -P "$OUT_PORT/inet/syslog_name=postfix/mailroom-out" \
              "$OUT_PORT/inet/smtpd_tls_security_level=$lvl" \
              "$OUT_PORT/inet/smtpd_tls_wrappermode=$wrap" \
              "$OUT_PORT/inet/smtpd_sasl_auth_enable=no" \
              "$OUT_PORT/inet/smtpd_client_restrictions=\$mailroom_clients" \
              "$OUT_PORT/inet/smtpd_helo_restrictions=" \
              "$OUT_PORT/inet/smtpd_sender_restrictions=" \
              "$OUT_PORT/inet/smtpd_relay_restrictions=\$mailroom_relay" \
              "$OUT_PORT/inet/smtpd_recipient_restrictions=\$mailroom_relay" \
              "$OUT_PORT/inet/smtpd_milters=" \
              "$OUT_PORT/inet/smtpd_data_restrictions="
  echo "$OUT_PORT $HOME_IP" > "$DIR/listener"
  if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
    ufw allow from "$HOME_IP" to any port "$OUT_PORT" proto tcp >/dev/null && echo "    ufw: port $OUT_PORT open for $HOME_IP"
  fi
fi

echo "==> Certificate, size and TLS version"
if [[ $OPT_CERT == letsencrypt ]]; then
  if [[ -f /etc/letsencrypt/live/$RELAY_HOST/fullchain.pem ]]; then
    postconf -e "smtpd_tls_cert_file = /etc/letsencrypt/live/$RELAY_HOST/fullchain.pem" \
                "smtpd_tls_key_file = /etc/letsencrypt/live/$RELAY_HOST/privkey.pem"
    echo "    certificate: Let's Encrypt for $RELAY_HOST"
  else
    echo "    certificate: no Let's Encrypt certificate for $RELAY_HOST found - kept the current one"
    echo "                 (get one with: certbot certonly --standalone -d $RELAY_HOST)"
  fi
else
  echo "    certificate: kept ($(postconf -h smtpd_tls_cert_file))"
fi
if [[ $OPT_SIZE == 50mb ]]; then
  if (( $(postconf -h message_size_limit) < 52428800 )); then postconf -e "message_size_limit = 52428800"; fi
  echo "    message size limit: at least 50 MB"
else
  echo "    message size limit: kept ($(postconf -h message_size_limit) bytes; Mailroom accepts up to 50 MB)"
fi
if [[ $OPT_TLSPROTO == tls12 ]]; then
  # this notation works on every Postfix version (">=TLSv1.2" needs Postfix 3.6 or newer)
  tp='!SSLv2, !SSLv3, !TLSv1, !TLSv1.1'
  postconf -e "smtpd_tls_protocols = $tp" "smtp_tls_protocols = $tp" \
              "smtpd_tls_mandatory_protocols = $tp" "smtp_tls_mandatory_protocols = $tp"
  echo "    TLS: version 1.2 or newer required"
else
  echo "    TLS versions: kept"
fi

echo "==> Effective route per domain"
IFS=', ' read -ra tmaps <<< "$(postconf -h transport_maps)"
for d in $ROUTED; do
  for m in "${tmaps[@]}"; do
    [[ -z $m ]] && continue
    r=$(postmap -q "$d" "$m" 2>/dev/null || true)
    if [[ -n $r ]]; then echo "    $d -> $r"; break; fi
  done
done
[[ -z $ROUTED ]] && echo "    (no domains routed to Mailroom yet: all mail follows the existing routes)"

echo "==> Checking and reloading"
check_and_reload

cat <<EOF

Done.
  Routed to Mailroom : ${ROUTED:-none}  ->  [$HOME_ADDR]:$IN_PORT  (TLS: $IN_TLS)
  Outgoing from Mailroom ($HOME_IP) on port $OUT_PORT ($OUT_TLS)
All other domains, routes and ports on this server are unchanged.

To switch a domain: tick it on Mailroom's Cloud relay page, download this script again and run it.
To switch it back:  untick it and run the new script, or run this one with --remove.
EOF
SH, $vars);
}
