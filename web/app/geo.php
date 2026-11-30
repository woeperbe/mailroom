<?php
// Blocked countries: Rspamd looks up the country of the sending server's IP address
// (behind the cloud relay it uses the real sender, not the relay) and either moves
// the message to Junk or refuses it.
declare(strict_types=1);

/** [code => name] from the system's ISO 3166 list (tzdata) */
function geo_countries(): array
{
    $list = [];
    foreach (@file('/usr/share/zoneinfo/iso3166.tab', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        if ($l === '' || $l[0] === '#') continue;
        [$cc, $name] = array_pad(explode("\t", $l, 2), 2, '');
        if (preg_match('/^[A-Z]{2}$/', $cc)) $list[$cc] = $name;
    }
    asort($list, SORT_NATURAL | SORT_FLAG_CASE);
    return $list;
}

function geo_state(): array
{
    [, $out] = mailroomctl('geo-show');
    $p = preg_split('/\s+/', trim($out));
    $mode = in_array($p[0] ?? '', ['junk', 'reject'], true) ? $p[0] : 'off';
    return [$mode, $mode === 'off' ? [] : array_values(array_filter(array_slice($p, 1), fn($c) => preg_match('/^[A-Z]{2}$/', $c)))];
}

function geo_card(): void
{
    [$mode, $sel] = geo_state();
    $all = geo_countries();
    $name = fn($c) => $all[$c] ?? $c;
    echo '<section class="card" id="geo"><h2>Blocked countries</h2>'
       . '<p>' . ($mode === 'off' ? '<span class="pill">off</span> Mail from every country is accepted.'
            : '<span class="pill ' . ($mode === 'reject' ? 'bad' : 'warn') . '">' . ($mode === 'reject' ? 'refused' : 'to Junk') . '</span> '
              . 'Mail sent from servers in <b>' . h(implode(', ', array_map($name, $sel))) . '</b> '
              . ($mode === 'reject' ? 'is refused.' : 'goes to the Junk folder.')) . '</p>'
       . '<p class="hint">The country of the <b>sending server</b> (its IP address) counts, not where the sender lives. Mail sent '
       . 'through Gmail, Outlook.com or iCloud comes from their servers (mostly US/EU) and is not affected. Start with '
       . '<b>Junk</b> to see what it catches; the Statistics page shows the hits per country.</p>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="geo_save">'
       . '<div class="grid2"><label>When mail comes from these countries<select name="mode">'
       . '<option value="junk"' . ($mode !== 'reject' ? ' selected' : '') . '>Move it to the Junk folder</option>'
       . '<option value="reject"' . ($mode === 'reject' ? ' selected' : '') . '>Refuse it (only mail sent straight to Mailroom; mail through your relay goes to Junk)</option>'
       . '</select></label>'
       . '<label>Find a country<input type="search" id="geo-find" placeholder="type a name or code…" autocomplete="off"></label></div>'
       . '<div class="geolist" id="geo-list">';
    // selected first, then the rest alphabetically
    $order = array_merge($sel, array_diff(array_keys($all), $sel));
    foreach ($order as $cc) {
        $on = in_array($cc, $sel, true);
        echo '<label class="check" data-n="' . h(strtolower($cc . ' ' . $name($cc))) . '"><input type="checkbox" name="cc[]" value="' . h($cc) . '"'
           . ($on ? ' checked' : '') . '> <code>' . h($cc) . '</code> ' . h($name($cc)) . '</label>';
    }
    if (!$all) echo '<p class="hint">Country list not found; enter ISO codes below.</p>';
    echo '</div><label>Or type ISO codes (separated by spaces)<input name="codes" placeholder="e.g. CN RU KP"></label>'
       . '<p><button class="primary">Save blocked countries</button></p></form>';
    if ($mode !== 'off') echo confirm_btn('geo_off', [], 'Accept mail from all countries again', 'Switch country blocking off?', 'small danger');
    echo '</section>';
}

function act_geo_save(): void
{
    $mode = ($_POST['mode'] ?? '') === 'reject' ? 'reject' : 'junk';
    $codes = array_map('strtoupper', (array)($_POST['cc'] ?? []));
    foreach (preg_split('/[\s,;]+/', strtoupper((string)($_POST['codes'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $c) $codes[] = $c;
    $codes = array_values(array_unique(array_filter($codes, fn($c) => preg_match('/^[A-Z]{2}$/', $c))));
    if (!$codes) { flash('Tick at least one country, or switch blocking off.', 'err'); redirect('?p=settings#geo'); }
    [$rc, $out] = mailroomctl('geo-set', $mode, ...$codes);
    if ($rc === 0) audit('geo_set', "$mode " . implode(' ', $codes));
    flash($rc === 0 ? 'Mail from ' . implode(', ', $codes) . ($mode === 'reject' ? ' is now refused.' : ' now goes to the Junk folder.')
                    : 'Not saved: ' . preg_replace('/^ERROR:\s*/', '', $out), $rc === 0 ? 'ok' : 'err');
    redirect('?p=settings#geo');
}

function act_geo_off(): void
{
    [$rc, $out] = mailroomctl('geo-set', 'off');
    if ($rc === 0) audit('geo_off');
    flash($rc === 0 ? 'Country blocking switched off.' : $out, $rc === 0 ? 'ok' : 'err');
    redirect('?p=settings#geo');
}
