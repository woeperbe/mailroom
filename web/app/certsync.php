<?php
// Use the Let's Encrypt certificate of the Apache front proxy on Mailroom itself.
// Mailroom fetches it every night over SSH with its own key; on the proxy that key
// is limited (authorized_keys "command=") to printing the certificate files.
declare(strict_types=1);

function certsync_cfg(): array
{
    [, $out] = mailroomctl('certsync-show');
    $c = ['HOST' => '', 'USER' => 'root', 'NAME' => '', 'PUBKEY' => '', 'STATUS_state' => '', 'STATUS_time' => '', 'STATUS_message' => ''];
    foreach (preg_split('/\R/', $out) as $l) {
        if (preg_match('/^([A-Za-z_]+)=(.*)$/', $l, $m)) $c[$m[1]] = $m[2];
    }
    return $c;
}

function certsync_card(): void
{
    $c = certsync_cfg();
    $on = $c['HOST'] !== '';
    $name = $c['NAME'] ?: cfg('hostname');
    $pill = match ($c['STATUS_state']) {
        'ok'    => '<span class="pill ok">OK</span>',
        'error' => '<span class="pill bad">failed</span>',
        default => '',
    };
    echo '<section class="card" id="certsync"><h2>Use the certificate of your Apache proxy</h2>'
       . '<p class="hint">Your proxy already has a trusted Let\'s Encrypt certificate for <code>' . h(cfg('hostname')) . '</code>. '
       . 'Mailroom can fetch it every night and use it itself, so the webmail, the admin panel, IMAP and SMTP on the LAN '
       . 'no longer show a self-signed certificate. Renewals on the proxy are picked up automatically.</p>';
    if ($on) {
        echo '<p>' . ($pill ?: '<span class="pill">not fetched yet</span>') . ' '
           . h($c['STATUS_time'] !== '' ? $c['STATUS_time'] . ' — ' . $c['STATUS_message'] : 'Click "Fetch now" to test.') . '</p>';
    }

    // step 1: key
    echo '<h3>1. Allow Mailroom on the proxy</h3>';
    if ($c['PUBKEY'] === '') {
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="certsync_key">'
           . '<p><button>Create Mailroom\'s key</button></p></form>';
    } else {
        $live = '/etc/letsencrypt/live/' . $name;
        // the address the proxy sees: this server's own LAN address (not the public one used for DNS)
        $me = $_SERVER['SERVER_ADDR'] ?? '';
        if (!filter_var($me, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || str_starts_with($me, '127.')) {
            $me = explode(' ', info_cmd('hostname -I'))[0] ?: server_ip();
        }
        $line = 'command="cat ' . $live . '/fullchain.pem ' . $live . '/privkey.pem",from="' . $me . '",restrict ' . $c['PUBKEY'];
        echo '<p>On the proxy, as root, add this line to <code>/root/.ssh/authorized_keys</code>. The key can only read '
           . 'the certificate, from this server\'s address, and nothing else (no shell):</p>'
           . relay_block('certsync-line', 'authorized_keys line', '/root/.ssh/authorized_keys on the proxy', $line)
           . '<pre class="small">mkdir -p /root/.ssh &amp;&amp; chmod 700 /root/.ssh
nano /root/.ssh/authorized_keys        # paste the line, save
chmod 600 /root/.ssh/authorized_keys
certbot certificates                   # shows the certificate name and its folder</pre>'
           . '<p class="hint">If the certificate on the proxy has another name than <code>' . h($name) . '</code>, '
           . 'enter that name below — the line above changes with it.</p>';
    }

    // step 2: settings
    echo '<h3>2. Proxy details</h3>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="certsync_save"><div class="grid3">'
       . '<label>Proxy address (LAN IP or name)<input name="host" required placeholder="192.168.1.x" value="' . h($c['HOST']) . '"></label>'
       . '<label>SSH user on the proxy<input name="user" required value="' . h($c['USER'] ?: 'root') . '"></label>'
       . '<label>Certificate name on the proxy<input name="name" required value="' . h($name) . '"></label>'
       . '</div><p><button class="primary"' . ($c['PUBKEY'] === '' ? ' disabled' : '') . '>Save and fetch now</button></p></form>';
    if ($on) {
        echo '<p>' . confirm_btn('certsync_run', [], 'Fetch now', '', 'small') . ' '
           . confirm_btn('certsync_off', [], 'Stop using the proxy certificate',
                         'Stop fetching the certificate? Mailroom goes back to its own (self-signed) certificate.', 'small danger') . '</p>';
    }
    echo '</section>';
}

function act_certsync_key(): void
{
    [$rc, $out] = mailroomctl('certsync-key');
    flash($rc === 0 ? 'Key created. Add the line shown to the proxy.' : "Failed: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=settings#certsync');
}

function act_certsync_save(): void
{
    $host = strtolower(trim((string)($_POST['host'] ?? '')));
    $user = trim((string)($_POST['user'] ?? 'root'));
    $name = strtolower(trim((string)($_POST['name'] ?? '')));
    [$rc, $out] = mailroomctl('certsync-set', $host, $user, $name);
    if ($rc !== 0) { flash('Not saved: ' . preg_replace('/^ERROR:\s*/', '', $out), 'err'); redirect('?p=settings#certsync'); }
    audit('certsync_set', "$user@$host $name");
    act_certsync_run();
}

function act_certsync_run(): void
{
    [$rc, $out] = mailroomctl('certsync-run');
    if ($rc === 0) audit('certsync_run', $out);
    flash($rc === 0 ? (str_contains($out, 'installed') ? 'The proxy certificate is now used by Mailroom (web, IMAP and SMTP). Reload the page.'
                                                         : 'Certificate fetched: unchanged, nothing to do.')
                    : 'Fetching failed: ' . preg_replace('/^ERROR:\s*/', '', $out), $rc === 0 ? 'ok' : 'err');
    redirect('?p=settings#certsync');
}

function act_certsync_off(): void
{
    [$rc, $out] = mailroomctl('certsync-off');
    if ($rc === 0) audit('certsync_off');
    flash($rc === 0 ? 'Stopped. Mailroom uses its own certificate again.' : $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=settings#certsync');
}
