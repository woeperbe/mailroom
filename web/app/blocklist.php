<?php
declare(strict_types=1);
// =========================================================================
//  Blocked senders per mailbox.
//  Dovecot runs /etc/dovecot/sieve/blocked-senders.sieve before every delivery
//  (sieve_before); mailroomctl blocked-apply writes it from the lists below.
//  Mail is not refused at SMTP on purpose: it arrives through the cloud relay,
//  which would then send a bounce to the (often forged) sender.
// =========================================================================

const BLOCK_MODES = ['junk' => 'Move to Junk', 'discard' => 'Delete it (the sender is not told)'];
const BLOCK_MAX = 500;

/** Parse the textarea: returns [list of "user@domain" / "@domain", list of rejected lines] */
function blocked_parse(string $raw): array
{
    $ok = [];
    $bad = [];
    $dom = '[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+';
    foreach (preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) as $e) {
        $e = trim($e, "<>\"'");
        if (str_starts_with($e, '*@')) $e = substr($e, 1);
        if (str_starts_with($e, '*.')) $e = '@' . substr($e, 2);
        if (preg_match('/^' . $dom . '$/', $e)) $e = '@' . $e;           // "example.com" = the whole domain
        // before the @: * = any characters, ? = exactly one (e.g. *j@privaterelay.appleid.com)
        if (preg_match('/^@' . $dom . '$/', $e) || preg_match('/^[a-z0-9._%+=*?-]+@' . $dom . '$/', $e)) {
            $ok[$e] = true;
        } elseif ($e !== '') {
            $bad[] = $e;
        }
    }
    $ok = array_keys($ok);
    sort($ok);
    return [$ok, $bad];
}

function blocked_list(array $r): array
{
    return preg_split('/\n/', trim((string)($r['blocked_senders'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
}

/** Rewrite the Sieve script from all mailboxes. Returns '' or an error */
function blocked_sync(): string
{
    $lines = '';
    foreach (q("SELECT username, block_mode, blocked_senders FROM mailbox
                WHERE blocked_senders IS NOT NULL AND blocked_senders <> '' ORDER BY username")->fetchAll() as $r) {
        $mode = isset(BLOCK_MODES[$r['block_mode']]) ? $r['block_mode'] : 'junk';
        foreach (blocked_list($r) as $s) $lines .= strtolower($r['username']) . "\t$mode\t$s\n";
    }
    [$rc, $out] = mailroomctl_input($lines, 'blocked-apply');
    return $rc === 0 ? '' : preg_replace('/^ERROR:\s*/', '', $out);
}

function blocked_card(array $r): void
{
    $list = blocked_list($r);
    $mode = isset(BLOCK_MODES[$r['block_mode'] ?? '']) ? $r['block_mode'] : 'junk';
    echo '<form method="post" class="card" id="blocked">' . csrf_field()
       . '<input type="hidden" name="action" value="mailbox_blocked">'
       . '<input type="hidden" name="username" value="' . h($r['username']) . '">'
       . '<h2>Blocked senders</h2>'
       . '<p>' . ($list ? '<span class="pill warn">' . count($list) . ' blocked</span> Mail from these senders is '
                          . ($mode === 'discard' ? '<b>deleted</b>' : 'moved to <b>Junk</b>') . '.'
                        : '<span class="pill">none</span> No senders are blocked for this mailbox.') . '</p>'
       . '<div class="grid2"><label>One per line: an address (<code>name@example.com</code>) or a whole domain '
       . '(<code>@example.com</code> — includes its subdomains). '
       . 'Wildcards before the @: <code>*</code> = any characters, <code>?</code> = one character, e.g. <code>*j@privaterelay.appleid.com</code>'
       . '<textarea name="senders" rows="' . max(4, min(14, count($list) + 2)) . '" spellcheck="false" '
       . 'placeholder="spam@example.com&#10;@annoying-shop.com">' . h(implode("\n", $list)) . '</textarea></label>'
       . '<label>What happens to their mail<select name="mode">' . select_opts(BLOCK_MODES, $mode) . '</select>'
       . '<span class="hint">Checked against the sender shown in the mail (From) and the technical sender. '
       . 'Also works for mail to this mailbox\'s aliases. Not applied to the copy that goes out when '
       . 'forwarding is on, and not at all with "forward only".</span></label></div>'
       . '<p><button class="primary">Save blocked senders</button></p></form>';
}

function act_mailbox_blocked(): void
{
    $r = get_mailbox((string)($_POST['username'] ?? ''));
    $back = '?p=mailbox&u=' . urlencode($r['username']) . '#blocked';
    $mode = (string)($_POST['mode'] ?? 'junk');
    if (!isset(BLOCK_MODES[$mode])) { flash('Invalid choice.', 'err'); redirect($back); }
    [$list, $bad] = blocked_parse((string)($_POST['senders'] ?? ''));
    if ($bad) {
        flash('Not a valid address or domain: ' . implode(', ', array_slice($bad, 0, 5))
              . (count($bad) > 5 ? ' …' : '') . '. Nothing was saved.', 'err');
        redirect($back);
    }
    if (count($list) > BLOCK_MAX) { flash('At most ' . BLOCK_MAX . ' entries per mailbox.', 'err'); redirect($back); }
    $old = $r['blocked_senders'];
    $oldMode = $r['block_mode'];
    q('UPDATE mailbox SET blocked_senders=?, block_mode=? WHERE username=?', [$list ? implode("\n", $list) : null, $mode, $r['username']]);
    if ($e = blocked_sync()) {
        q('UPDATE mailbox SET blocked_senders=?, block_mode=? WHERE username=?', [$old, $oldMode, $r['username']]);
        flash('Could not apply the list: ' . $e, 'err');
        redirect($back);
    }
    $was = blocked_list($r);
    $added = array_diff($list, $was);
    $removed = array_diff($was, $list);
    audit('mailbox_blocked', $r['username'] . ' ' . $mode
        . ($added ? ' +' . implode(' +', $added) : '') . ($removed ? ' -' . implode(' -', $removed) : ''));
    flash($list ? count($list) . ' sender(s) blocked for ' . $r['username'] . ': their mail is '
                  . ($mode === 'discard' ? 'deleted.' : 'moved to Junk.')
                : 'No senders are blocked for ' . $r['username'] . ' any more.');
    redirect($back);
}

