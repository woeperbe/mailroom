<?php
// "Relay server setup" tab: the Postfix files, settings and step-by-step
// instructions for the outside relay server, with options to keep the relay's
// current settings. The downloadable script applies exactly the same.
declare(strict_types=1);

const RELAY_DIR = '/etc/postfix/mailroom';

function relay_opt_radio(string $name, string $cur, array $choices): string
{
    $o = '';
    foreach ($choices as $v => $label) {
        $o .= '<label class="check"><input type="radio" name="' . h($name) . '" value="' . h($v) . '"'
            . ($cur === $v ? ' checked' : '') . '> ' . $label . '</label>';
    }
    return $o;
}

/** One copyable block: title, file path / where it goes, contents */
function relay_block(string $id, string $title, string $where, string $content, string $note = ''): string
{
    return '<div class="fileblock"><div class="filehead"><b>' . h($title) . '</b>'
        . ($where !== '' ? ' <code>' . h($where) . '</code>' : '')
        . '<button type="button" class="small copybtn" data-copy="' . h($id) . '">Copy</button></div>'
        . ($note !== '' ? '<div class="hint">' . $note . '</div>' : '')
        . '<pre class="small" id="' . h($id) . '">' . h($content) . '</pre></div>';
}

/** The map files the relay needs, path => [contents, purpose] */
function relay_files(array $c): array
{
    $D = RELAY_DIR;
    $relay = $transport = $verify = '';
    foreach ($c['routed'] as $d) {
        $relay .= "$d OK\n";
        $transport .= "$d smtp:[{$c['home_addr']}]:{$c['in_port']}\n";
        if ($c['opt_verify'] === 'yes') $verify .= "$d reject_unverified_recipient\n";
    }
    $tlsLevel = ['required' => 'encrypt', 'optional' => 'may', 'none' => 'none'][$c['in_tls']] ?? 'may';
    $empty = "# (empty: no domain is routed to Mailroom yet)\n";
    $files = [
        "$D/relay_domains" => [$relay ?: $empty, 'Domains the relay accepts mail for, on behalf of Mailroom'],
        "$D/transport"     => [$transport ?: $empty, 'Where mail for these domains is delivered: Mailroom, through your router'],
        "$D/tls_policy"    => ["[{$c['home_addr']}]:{$c['in_port']} $tlsLevel\n", 'Encryption for the connection to Mailroom'],
    ];
    if ($c['opt_verify'] === 'yes') {
        $files["$D/verify_recipients"] = [$verify ?: $empty, 'Accept mail only for addresses that exist on Mailroom (the relay asks Mailroom)'];
    }
    if (!$c['out_existing']) {
        $files["$D/mailroom_clients.cidr"] = ["{$c['home_ip']} OK\n", 'The only address allowed to send out through the new port'];
    }
    return $files;
}

/** main.cf changes: [parameter, value, how, explanation] */
function relay_main_changes(array $c): array
{
    $D = RELAY_DIR;
    $rows = [
        ['transport_maps', "hash:$D/transport", 'add at the BEGINNING of the existing value', 'Mailroom\'s routes win; other domains fall through to your existing routes'],
        ['relay_domains', "hash:$D/relay_domains", 'add to the existing value', ''],
        ['smtp_tls_policy_maps', "hash:$D/tls_policy", 'add at the BEGINNING of the existing value', ''],
    ];
    if ($c['opt_verify'] === 'yes') {
        $rows[] = ['smtpd_recipient_restrictions', "check_recipient_access hash:$D/verify_recipients", 'add at the BEGINNING of the existing value', 'Recipient check for the routed domains only'];
        $rows[] = ['unverified_recipient_reject_code', '550', 'set', ''];
        $rows[] = ['unverified_recipient_reject_reason', 'Recipient address unknown', 'set', ''];
    }
    if (!$c['out_existing']) {
        $rows[] = ['mailroom_clients', "check_client_access cidr:$D/mailroom_clients.cidr, reject", 'new parameter', 'Used by the new port in master.cf'];
        $rows[] = ['mailroom_relay', "check_client_access cidr:$D/mailroom_clients.cidr, reject", 'new parameter', ''];
    }
    if ($c['opt_cert'] === 'letsencrypt') {
        $rows[] = ['smtpd_tls_cert_file', "/etc/letsencrypt/live/{$c['host']}/fullchain.pem", 'set', 'Only if that certificate exists'];
        $rows[] = ['smtpd_tls_key_file', "/etc/letsencrypt/live/{$c['host']}/privkey.pem", 'set', ''];
    }
    if ($c['opt_size'] === '50mb') {
        $rows[] = ['message_size_limit', '52428800', 'set (if currently smaller)', ''];
    }
    if ($c['opt_tlsproto'] === 'tls12') {
        $tp = '!SSLv2, !SSLv3, !TLSv1, !TLSv1.1';
        $rows[] = ['smtpd_tls_protocols', $tp, 'set', 'This notation works on every Postfix version (">=TLSv1.2" only from 3.6)'];
        $rows[] = ['smtp_tls_protocols', $tp, 'set', ''];
        $rows[] = ['smtpd_tls_mandatory_protocols', $tp, 'set', ''];
        $rows[] = ['smtp_tls_mandatory_protocols', $tp, 'set', ''];
    }
    return $rows;
}

function relay_postconf_commands(array $c): string
{
    $out = "# Helpers: add a value in front of / after a list, keeping what is already there\n"
         . "prepend() { v=\$(postconf -h \"\$1\"); postconf -e \"\$1 = \$2\${v:+, \$v}\"; }\n"
         . "append()  { v=\$(postconf -h \"\$1\"); postconf -e \"\$1 = \${v:+\$v, }\$2\"; }\n\n";
    foreach (relay_main_changes($c) as [$p, $v, $how]) {
        if (str_starts_with($how, 'add at the BEGINNING')) {
            $out .= "prepend $p \"$v\"\n";
        } elseif (str_starts_with($how, 'add to')) {
            $out .= "append $p \"$v\"\n";
        }
    }
    $out .= "\n# Single values\n";
    foreach (relay_main_changes($c) as [$p, $v, $how]) {
        if (!str_starts_with($how, 'add')) {
            $out .= "postconf -e \"$p = $v\"\n";
        }
    }
    return rtrim($out);
}

function relay_master_block(array $c): string
{
    [$lvl, $wrap] = ['starttls' => ['encrypt', 'no'], 'tls' => ['encrypt', 'yes']][$c['out_tls']] ?? ['may', 'no'];
    $p = $c['out_port'];
    return "# Mailroom: outgoing mail from Mailroom ({$c['home_ip']} only)\n"
        . str_pad($p, 10) . "inet  n       -       y       -       -       smtpd\n"
        . "  -o syslog_name=postfix/mailroom-out\n"
        . "  -o smtpd_tls_security_level=$lvl\n"
        . "  -o smtpd_tls_wrappermode=$wrap\n"
        . "  -o smtpd_sasl_auth_enable=no\n"
        . "  -o smtpd_client_restrictions=\$mailroom_clients\n"
        . "  -o smtpd_helo_restrictions=\n"
        . "  -o smtpd_sender_restrictions=\n"
        . "  -o smtpd_relay_restrictions=\$mailroom_relay\n"
        . "  -o smtpd_recipient_restrictions=\$mailroom_relay\n"
        . "  -o smtpd_milters=\n"
        . "  -o smtpd_data_restrictions=\n";
}

// ------------------------------------------------------------------ page ---
function page_relay_server(): void
{
    $c = cloud_cfg();
    relay_download_if_asked($c);
    head('Cloud relay');
    relay_tabs('relayserver');

    if ($c['host'] === '') {
        echo '<section class="card"><p>First fill in the relay server on the <a href="?p=relay">Mailroom side</a> tab.</p></section>';
        foot();
        return;
    }
    $D = RELAY_DIR;
    $h = $c['host'];

    // ------------------------------------------------------------ options ---
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="relay_opts_save">'
       . '<h2>Options for the relay server</h2>'
       . '<p class="hint">Mailroom only adds its own settings to the relay. For the settings below that would change '
       . 'how the relay works for <i>all</i> mail, you choose: keep the relay\'s current setting, or change it.</p>'
       . '<div class="optgrid">'
       . '<div><b>Unknown recipients</b><div class="hint">For the domains routed to Mailroom only.</div>'
       . relay_opt_radio('opt_verify', $c['opt_verify'], [
            'yes' => 'Reject them at the relay by asking Mailroom <span class="hint">(recommended: no backscatter)</span>',
            'no'  => 'Accept everything, as now <span class="hint">(Mailroom bounces unknown addresses later)</span>']) . '</div>'
       . '<div><b>TLS certificate</b><div class="hint">The certificate the relay shows to other mail servers.</div>'
       . relay_opt_radio('opt_cert', $c['opt_cert'], [
            'keep'        => 'Keep the current certificate',
            'letsencrypt' => 'Use the Let\'s Encrypt certificate of <code>' . h($h) . '</code>']) . '</div>'
       . '<div><b>Maximum message size</b><div class="hint">Mailroom accepts up to 50 MB.</div>'
       . relay_opt_radio('opt_size', $c['opt_size'], [
            'keep' => 'Keep the current limit',
            '50mb' => 'Raise to 50 MB if it is smaller']) . '</div>'
       . '<div><b>TLS version</b><div class="hint">For all connections of the relay.</div>'
       . relay_opt_radio('opt_tlsproto', $c['opt_tlsproto'], [
            'keep'  => 'Keep the current setting',
            'tls12' => 'Require TLS 1.2 or newer']) . '</div>'
       . '</div><p><button class="primary">Save options</button></p></form>';

    // --------------------------------------------------- what stays as is ---
    $kept = ['Your existing routes, ports and restrictions (Mailroom\'s entries are only added)',
             'Every domain not ticked on the Mailroom side: ' . h(implode(', ', array_diff(
                 q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN), $c['routed'])) ?: '—')];
    if ($c['out_existing']) $kept[] = 'The existing port ' . h($c['out_port']) . ' (no new listener is created)';
    if ($c['opt_cert'] === 'keep') $kept[] = 'The TLS certificate';
    if ($c['opt_size'] === 'keep') $kept[] = 'The maximum message size';
    if ($c['opt_tlsproto'] === 'keep') $kept[] = 'The TLS versions';
    if ($c['opt_verify'] === 'no') $kept[] = 'Accepting every recipient address';
    echo '<section class="card"><h2>Summary</h2><div class="cols"><div><b>Changed on the relay</b><ul>'
       . '<li>Domains routed to Mailroom: <b>' . h($c['routed'] ? implode(', ', $c['routed']) : 'none yet (test phase)') . '</b> → <code>'
       . h("[{$c['home_addr']}]:{$c['in_port']}") . '</code> (' . h(CLOUD_IN_TLS[$c['in_tls']] ?? '') . ')</li>'
       . ($c['out_existing'] ? '' : '<li>New port <code>' . h($c['out_port']) . '</code> for outgoing mail, only from <code>' . h($c['home_ip']) . '</code> (' . h(CLOUD_OUT_TLS[$c['out_tls']] ?? '') . ')</li>')
       . ($c['opt_verify'] === 'yes' ? '<li>Unknown recipients of the routed domains are rejected</li>' : '')
       . ($c['opt_cert'] === 'letsencrypt' ? '<li>Let\'s Encrypt certificate of ' . h($h) . '</li>' : '')
       . ($c['opt_size'] === '50mb' ? '<li>Maximum message size at least 50 MB</li>' : '')
       . ($c['opt_tlsproto'] === 'tls12' ? '<li>TLS 1.2 or newer</li>' : '')
       . '</ul></div><div><b>Kept as it is</b><ul><li>' . implode('</li><li>', $kept) . '</li></ul></div></div></section>';

    // ---------------------------------------------------------- automatic ---
    echo '<section class="card"><h2>A. Automatic: run the script</h2>'
       . '<p>The script makes exactly the changes listed in the summary. It backs up <code>main.cf</code> and <code>master.cf</code> '
       . 'first, checks the result with <code>postfix check</code>, and puts the backup back if Postfix reports a problem.</p>'
       . '<p><a class="btn primary" href="?p=relayserver&amp;download=script">Download mailroom-cloud-relay.sh</a></p>'
       . relay_block('cmd-auto', 'On your PC, then on the relay', '',
            "scp mailroom-cloud-relay.sh root@$h:\nssh root@$h bash mailroom-cloud-relay.sh            # apply / update\nssh root@$h bash mailroom-cloud-relay.sh --remove   # undo: back to the relay's original settings")
       . '</section>';

    // ------------------------------------------------------------- manual ---
    echo '<section class="card"><h2>B. Manual: step by step</h2>'
       . '<p class="hint">The same changes by hand, as root on the relay server. Use either A or B.</p>';

    echo '<h3>1. Back up the current configuration</h3>'
       . relay_block('m1', 'Commands', '', "cd /etc/postfix\ncp -a main.cf main.cf.before-mailroom\ncp -a master.cf master.cf.before-mailroom\nmkdir -p $D");

    echo '<h3>2. Create the map files</h3>';
    $i = 0;
    foreach (relay_files($c) as $path => [$content, $purpose]) {
        echo relay_block('f' . $i++, basename($path), $path, $content, h($purpose));
    }
    $maps = array_filter(array_keys(relay_files($c)), fn($p) => !str_ends_with($p, '.cidr'));
    echo relay_block('m2', 'Then build the lookup tables', '', implode("\n", array_map(fn($p) => "postmap hash:$p", $maps)),
            'Run this again after every change to these files (cidr files need no postmap).');

    echo '<h3>3. Settings in main.cf</h3><table class="small"><thead><tr><th>Parameter</th><th>Value</th><th>How</th></tr></thead><tbody>';
    foreach (relay_main_changes($c) as [$p, $v, $how, $why]) {
        echo '<tr><td><code>' . h($p) . '</code></td><td><code>' . h($v) . '</code>' . ($why ? '<div class="hint">' . h($why) . '</div>' : '')
           . '</td><td>' . h($how) . '</td></tr>';
    }
    echo '</tbody></table>'
       . relay_block('m3', 'The same with postconf commands', '', relay_postconf_commands($c),
            'The list commands keep your existing value and add Mailroom\'s entry. Run them only once.');

    echo '<h3>4. master.cf</h3>';
    if ($c['out_existing']) {
        echo '<p>Nothing to add: Mailroom uses your existing port <code>' . h($c['out_port']) . '</code>. Make sure that port '
           . 'accepts relaying from <code>' . h($c['home_ip']) . '</code>' . ($c['out_tls'] === 'none' ? '' : ' and offers ' . h(CLOUD_OUT_TLS[$c['out_tls']] ?? '')) . '.</p>';
    } else {
        echo relay_block('m4', 'Add at the end of master.cf', '/etc/postfix/master.cf', relay_master_block($c),
                'Check first that port ' . h($c['out_port']) . ' is not used yet: <code>postconf -M | grep -w ' . h($c['out_port']) . '</code> must show nothing.');
        echo relay_block('m4b', 'Firewall (if ufw is active)', '', "ufw allow from {$c['home_ip']} to any port {$c['out_port']} proto tcp");
    }

    echo '<h3>5. Check and reload</h3>'
       . relay_block('m5', 'Commands', '', "postfix check && systemctl reload postfix\n"
            . "# if postfix check reports an error, restore:\n# cp -a main.cf.before-mailroom main.cf; cp -a master.cf.before-mailroom master.cf");

    echo '<h3>6. Test</h3>'
       . relay_block('m6', 'Commands', '',
            ($c['routed'] ? implode("\n", array_map(fn($d) => "postmap -q $d \$(postconf -h transport_maps | cut -d, -f1)   # must show smtp:[{$c['home_addr']}]:{$c['in_port']}", $c['routed'])) . "\n" : '')
            . "tail -f /var/log/mail.log | grep -E 'mailroom|{$c['in_port']}'",
            'Then send a mail from outside to an existing and to a non-existing address of a routed domain'
            . ($c['opt_verify'] === 'yes' ? '; the second must be rejected with <code>550 Recipient address unknown</code>.' : '.')
            . ' From Mailroom, use Send connectors → Send test e-mail.');

    echo '<h3>7. Undo</h3>'
       . relay_block('m7', 'Back to the relay\'s original configuration', '',
            "cd /etc/postfix\ncp -a main.cf.before-mailroom main.cf\ncp -a master.cf.before-mailroom master.cf\n"
            . "rm -rf $D\npostfix check && systemctl reload postfix",
            'Or, if you used the script: <code>bash mailroom-cloud-relay.sh --remove</code>');
    echo '</section>';

    echo '<section class="card"><h2>Also recommended on the relay</h2><ul>'
       . '<li>Reverse DNS (PTR) of the relay\'s IP set to <code>' . h($h) . '</code>, at its hosting provider.</li>'
       . '<li>No DKIM signing, header rewriting or disclaimers for the routed domains: Mailroom signs the messages.</li>'
       . '<li>On port 25: postscreen with a DNS blocklist, and fail2ban for Postfix. Spam filtering itself is done by Mailroom.</li>'
       . '</ul></section>';

    echo '<details class="card"><summary>Show the complete script</summary><pre class="small">' . h(cloud_relay_script($c)) . '</pre></details>';
    foot();
}

function act_relay_opts_save(): void
{
    $allowed = ['opt_verify' => ['yes', 'no'], 'opt_cert' => ['keep', 'letsencrypt'],
                'opt_size' => ['keep', '50mb'], 'opt_tlsproto' => ['keep', 'tls12']];
    foreach ($allowed as $k => $vals) {
        $v = (string)($_POST[$k] ?? '');
        if (!in_array($v, $vals, true)) { flash('Invalid option.', 'err'); redirect('?p=relayserver'); }
        set_setting("cloud_$k", $v);
    }
    audit('relay_options', http_build_query(array_intersect_key($_POST, $allowed), '', ' '));
    flash('Options saved. The files, instructions and script below are updated: apply them on the relay server.');
    redirect('?p=relayserver');
}
