<?php
// Mailbox forwarding: deliver here, forward + deliver here, or forward only.
// Applied by Postfix through the mailbox self-map (mysql-virtual-mailbox-self.cf).
// Forwarding addresses are restricted to local domains: Mailroom's own domains
// (an existing mailbox or alias) and the domains of send connector 2 (LAN server).
declare(strict_types=1);

const FORWARD_MODES = [
    'local'   => 'Deliver to this mailbox only (no forwarding)',
    'both'    => 'Deliver to this mailbox and forward a copy',
    'forward' => 'Forward only (do not keep a copy here)',
];

/** Domains a mailbox may forward to: [domain => 'mailroom'|'lan'] */
function forward_domains(): array
{
    $d = [];
    foreach (q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN) as $x) $d[strtolower($x)] = 'mailroom';
    if (setting('lan_enabled', '0') === '1') {
        foreach (array_filter(explode(' ', setting('lan_domains', ''))) as $x) $d[$x] = 'lan';   // shared domains: any address (the rest lives on the LAN server)
    }
    return $d;
}

/** null when $target is an acceptable forwarding address for mailbox $src, otherwise the reason */
function forward_problem(string $src, string $target): ?string
{
    if (!filter_var($target, FILTER_VALIDATE_EMAIL) || strlen($target) > 255) return 'Enter a valid e-mail address.';
    if ($target === $src) return 'A mailbox cannot forward to itself.';
    $dom = substr($target, strpos($target, '@') + 1);
    $doms = forward_domains();
    if (!isset($doms[$dom])) {
        return "Forwarding is only possible to local domains (" . implode(', ', array_keys($doms)) . "). $dom is not one of them.";
    }
    if ($doms[$dom] === 'mailroom') {
        $exists = q('SELECT 1 FROM mailbox WHERE username=? AND active=1', [$target])->fetchColumn()
               || q('SELECT 1 FROM alias WHERE address=? AND active=1', [$target])->fetchColumn()
               || q('SELECT 1 FROM alias WHERE address=? AND active=1', ['@' . $dom])->fetchColumn();
        if (!$exists) return "$target does not exist on Mailroom. Create it as a mailbox or an alias first.";
    }
    // follow aliases and other forwarding mailboxes to catch loops (a -> b -> a)
    $todo = [$target]; $seen = [];
    while ($todo && count($seen) < 100) {
        $cur = array_shift($todo);
        if ($cur === $src) return "That would create a forwarding loop: mail to $target comes back to $src.";
        if (isset($seen[$cur])) continue;
        $seen[$cur] = true;
        $m = q('SELECT forward_to, forward_mode FROM mailbox WHERE username=? AND active=1', [$cur])->fetch();
        if ($m) {
            if ($m['forward_mode'] !== 'local' && $m['forward_to'] !== '') $todo[] = strtolower($m['forward_to']);
            continue;   // a mailbox maps to itself first, its aliases are not used
        }
        $goto = q('SELECT goto FROM alias WHERE address=? AND active=1', [$cur])->fetchColumn();
        if ($goto !== false) {
            foreach (preg_split('/[\s,;]+/', strtolower((string)$goto), -1, PREG_SPLIT_NO_EMPTY) as $g) $todo[] = $g;
        }
    }
    return null;
}

/** Short description for lists */
function forward_label(array $r): string
{
    if (($r['forward_mode'] ?? 'local') === 'local' || ($r['forward_to'] ?? '') === '') return '';
    return ($r['forward_mode'] === 'forward' ? 'forward only → ' : 'copy → ') . $r['forward_to'];
}

/** The delivery / forward-to fields, used on the mailbox page and in the "Add mailbox" form */
function forward_fields(string $mode, string $to, string $self = ''): string
{
    $doms = forward_domains();
    $opts = '';
    foreach (FORWARD_MODES as $v => $l) {
        $opts .= '<option value="' . h($v) . '"' . ($v === $mode ? ' selected' : '') . '>' . h($l) . '</option>';
    }
    // suggestions: Mailroom mailboxes and aliases
    $list = q("SELECT username AS a FROM mailbox WHERE active=1 AND username<>? UNION SELECT address FROM alias WHERE active=1 AND address NOT LIKE '@%' ORDER BY a",
              [$self])->fetchAll(PDO::FETCH_COLUMN);
    $dl = '';
    foreach ($list as $a) $dl .= '<option value="' . h($a) . '">';

    return '<div class="grid2">'
       . '<label>Delivery<select name="mode" id="fwd-mode">' . $opts . '</select></label>'
       . '<label class="fwd-to">Forward to<input name="to" type="email" list="fwd-list" autocomplete="off" '
       .   'placeholder="someone@' . h(array_key_first($doms) ?? 'example.com') . '" value="' . h($to) . '"></label>'
       . '</div><datalist id="fwd-list">' . $dl . '</datalist>'
       . '<p class="hint">Only addresses on local domains: Mailroom\'s own domains (an existing mailbox or alias), '
       . (in_array('lan', $doms, true) ? 'or the domains of send connector 2 (' . h(implode(', ', array_keys(array_filter($doms, fn($t) => $t === 'lan')))) . '), ' : '')
       . 'so forwarded mail never leaves through the internet. Mail sent to this mailbox\'s aliases is forwarded too.</p>';
}

function forward_card(array $r): void
{
    $mode = $r['forward_mode'] ?: 'local';
    $state = forward_label($r);
    echo '<form method="post" class="card" id="forwarding">' . csrf_field()
       . '<input type="hidden" name="action" value="mailbox_forward">'
       . '<input type="hidden" name="username" value="' . h($r['username']) . '">'
       . '<h2>Forwarding</h2>'
       . '<p>' . ($state !== '' ? '<span class="pill ok">' . ($mode === 'forward' ? 'forward only' : 'forward + keep') . '</span> '
                                  . 'Mail for this mailbox ' . ($mode === 'forward' ? 'is forwarded to' : 'is kept here and a copy goes to')
                                  . ' <code>' . h($r['forward_to']) . '</code>.'
                                : '<span class="pill">no forwarding</span> Mail is delivered to this mailbox.') . '</p>'
       . forward_fields($mode, $r['forward_to'], $r['username'])
       . '<p><button class="primary">Save forwarding</button></p></form>';
}

function act_mailbox_forward(): void
{
    $r = get_mailbox((string)($_POST['username'] ?? ''));
    $back = '?p=mailbox&u=' . urlencode($r['username']) . '#forwarding';
    $mode = (string)($_POST['mode'] ?? 'local');
    if (!isset(FORWARD_MODES[$mode])) { flash('Invalid choice.', 'err'); redirect($back); }
    $to = strtolower(trim((string)($_POST['to'] ?? '')));
    if ($mode === 'local') {
        // keep the address so it can be switched on again later
        q('UPDATE mailbox SET forward_mode=? WHERE username=?', ['local', $r['username']]);
        audit('mailbox_forward', "{$r['username']} off");
        flash('Forwarding switched off. Mail is delivered to this mailbox.');
        redirect($back);
    }
    if ($to === '') { flash('Enter the address to forward to.', 'err'); redirect($back); }
    if ($e = forward_problem($r['username'], $to)) { flash($e, 'err'); redirect($back); }
    q('UPDATE mailbox SET forward_mode=?, forward_to=? WHERE username=?', [$mode, $to, $r['username']]);
    audit('mailbox_forward', "{$r['username']} $mode $to");
    flash($mode === 'forward' ? "Mail for {$r['username']} is now forwarded to $to (no copy kept here)."
                              : "Mail for {$r['username']} is kept here and a copy goes to $to.");
    redirect($back);
}

/** After deleting a mailbox or alias: switch off forwarding that pointed to it */
function forward_cleanup(string $address): void
{
    $n = q("UPDATE mailbox SET forward_mode='local', forward_to='' WHERE forward_to=?", [$address])->rowCount();
    if ($n) flash("$n mailbox(es) forwarded to $address; their forwarding was switched off.", 'warn');
    q("UPDATE mailbox SET send_as='' WHERE send_as=?", [$address]);   // sending address gone: back to the mailbox address
}

// ------------------------------------------------------------ send as ---
// Default From address of a mailbox: the mailbox address itself or one of its aliases.
// Used by the webmail (SOGo reads it from the sogo_users view); Postfix lets the
// mailbox send as any alias that points to it.

/** Addresses this mailbox may send as: its own address + aliases that deliver to it */
function sendas_choices(string $username): array
{
    $list = [$username];
    foreach (q("SELECT address, goto FROM alias WHERE active=1 AND address NOT LIKE '@%' ORDER BY address")->fetchAll() as $a) {
        $targets = preg_split('/[\s,;]+/', strtolower((string)$a['goto']), -1, PREG_SPLIT_NO_EMPTY);
        if (in_array(strtolower($username), $targets, true)) $list[] = strtolower($a['address']);
    }
    return array_values(array_unique($list));
}

function sendas_card(array $r): void
{
    $cur = $r['send_as'] !== '' ? $r['send_as'] : $r['username'];
    $choices = sendas_choices($r['username']);
    $opts = '';
    foreach ($choices as $a) {
        $opts .= '<option value="' . h($a) . '"' . ($a === $cur ? ' selected' : '') . '>' . h($a)
               . ($a === $r['username'] ? ' (mailbox address)' : ' (alias)') . '</option>';
    }
    echo '<form method="post" class="card" id="sendas">' . csrf_field()
       . '<input type="hidden" name="action" value="mailbox_sendas">'
       . '<input type="hidden" name="username" value="' . h($r['username']) . '">'
       . '<h2>Sending address</h2>'
       . '<p>Mail from this mailbox is sent as <code>' . h($cur) . '</code>. The user still signs in with <code>'
       . h($r['username']) . '</code>.</p>'
       . '<div class="grid2">'
       . '<label>Send as<select name="send_as">' . $opts . '</select></label>'
       . '<label>…or a new address for this mailbox<input name="new" type="email" autocomplete="off" placeholder="firstname.lastname@'
       .   h($r['domain']) . '"></label>'
       . '</div>'
       . '<p class="hint">A new address is created as an alias that delivers to this mailbox, so replies arrive here too. '
       . '<b>Webmail</b>: used automatically after the next sign-in. <b>iPhone (ActiveSync)</b>: Settings → Mail → Accounts → this account → '
       . 'Account → <b>Email</b>: enter the same address. <b>Outlook / IMAP</b>: set it as the e-mail address of the account.</p>'
       . '<p><button class="primary">Save sending address</button></p></form>';
}

function act_mailbox_sendas(): void
{
    $r = get_mailbox((string)($_POST['username'] ?? ''));
    $back = '?p=mailbox&u=' . urlencode($r['username']) . '#sendas';
    $new = strtolower(trim((string)($_POST['new'] ?? '')));
    if ($new !== '') {
        if (!filter_var($new, FILTER_VALIDATE_EMAIL) || strlen($new) > 255) { flash('Invalid e-mail address.', 'err'); redirect($back); }
        $dom = substr($new, strpos($new, '@') + 1);
        if (!q('SELECT 1 FROM domain WHERE domain=? AND active=1', [$dom])->fetchColumn()) {
            flash("$dom is not a domain on Mailroom.", 'err'); redirect($back);
        }
        if (q('SELECT 1 FROM mailbox WHERE username=?', [$new])->fetchColumn()) {
            flash("$new is another mailbox.", 'err'); redirect($back);
        }
        $a = q('SELECT goto FROM alias WHERE address=?', [$new])->fetch();
        if ($a) {
            $targets = preg_split('/[\s,;]+/', strtolower((string)$a['goto']), -1, PREG_SPLIT_NO_EMPTY);
            if (!in_array($r['username'], $targets, true)) { flash("$new is already an alias for someone else.", 'err'); redirect($back); }
        } else {
            q('INSERT INTO alias (address, goto, domain) VALUES (?,?,?)', [$new, $r['username'], $dom]);
            audit('alias_add', "$new -> {$r['username']}");
        }
        $send = $new;
    } else {
        $send = strtolower((string)($_POST['send_as'] ?? ''));
        if (!in_array($send, sendas_choices($r['username']), true)) { flash('Choose one of the addresses of this mailbox.', 'err'); redirect($back); }
    }
    q('UPDATE mailbox SET send_as=? WHERE username=?', [$send === $r['username'] ? '' : $send, $r['username']]);
    audit('mailbox_sendas', "{$r['username']} -> $send");
    flash("Mail from {$r['username']} is now sent as $send. Sign out and in again in the webmail; on the iPhone, set this address as the account's e-mail address.");
    redirect($back);
}
