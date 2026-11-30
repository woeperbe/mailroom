<?php
// Outlook .pst import from the admin panel.
// The browser uploads the file in small pieces (so no PHP/Apache upload limits are hit)
// into /var/lib/mailroom/pst-upload/<id>/, then mailroomctl moves it to a root-owned
// job folder and imports it in the background (one import at a time).
declare(strict_types=1);

const PST_UP    = '/var/lib/mailroom/pst-upload';
const PST_JOBS  = '/var/lib/mailroom/pst-jobs';
const PST_CHUNK = 6291456;            // 6 MB per request: below PHP's default post_max_size (8 MB)
const PST_MAX   = 50 * 1073741824;    // 50 GB

function pst_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

function pst_id_ok(string $id): bool
{
    return (bool)preg_match('/^[a-f0-9]{16}$/', $id);
}

/** step 1: reserve an upload */
function act_pst_begin(): never
{
    $mb = q('SELECT username FROM mailbox WHERE username=? AND active=1', [strtolower((string)($_POST['username'] ?? ''))])->fetchColumn();
    if (!$mb) pst_json(['error' => 'Unknown or disabled mailbox.'], 400);
    $name = basename((string)($_POST['name'] ?? ''));
    $size = (int)($_POST['size'] ?? 0);
    if (!preg_match('/\.pst$/i', $name)) pst_json(['error' => 'Choose an Outlook .pst file.'], 400);
    if ($size < 1024 || $size > PST_MAX) pst_json(['error' => 'The file is empty or too large.'], 400);
    if (!is_dir(PST_UP) || !is_writable(PST_UP)) pst_json(['error' => 'The upload folder is missing - run update.sh on the server.'], 500);
    $free = (float)@disk_free_space(PST_UP);
    if ($free < $size * 4) {
        pst_json(['error' => sprintf('Not enough free disk space: the import needs about %s, the server has %s free.',
                                     fmt_bytes($size * 4), fmt_bytes((int)$free))], 400);
    }
    $id = bin2hex(random_bytes(8));
    $dir = PST_UP . "/$id";
    if (!@mkdir($dir, 0700)) pst_json(['error' => 'Could not create the upload folder.'], 500);
    file_put_contents("$dir/meta.json", json_encode(['mailbox' => $mb, 'name' => $name, 'size' => $size,
                                                     'created' => date('Y-m-d H:i'), 'admin' => $_SESSION['admin'] ?? '']));
    touch("$dir/upload.pst");
    pst_json(['id' => $id, 'chunk' => PST_CHUNK]);
}

/** step 2: one piece of the file (raw request body) */
function pst_chunk(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') pst_json(['error' => 'POST only'], 405);
    $tok = $_SESSION['csrf'] ?? '';
    session_write_close();                 // do not block other pages during the upload
    if (!hash_equals($tok, (string)($_SERVER['HTTP_X_CSRF'] ?? ''))) pst_json(['error' => 'Invalid form token - reload the page.'], 400);
    $id = (string)($_GET['id'] ?? '');
    if (!pst_id_ok($id)) pst_json(['error' => 'Invalid upload.'], 400);
    $dir = PST_UP . "/$id";
    $meta = @json_decode((string)@file_get_contents("$dir/meta.json"), true);
    if (!is_array($meta) || is_link("$dir/upload.pst")) pst_json(['error' => 'Upload not found - start again.'], 404);
    $file = "$dir/upload.pst";
    clearstatcache(true, $file);
    $have = (int)@filesize($file);
    $off = (int)($_GET['offset'] ?? -1);
    if ($off !== $have) pst_json(['size' => $have, 'error' => 'offset'], 409);   // the browser resumes from $have

    $in = fopen('php://input', 'rb');
    $out = fopen($file, 'ab');
    if (!$in || !$out) pst_json(['error' => 'Could not write the file.'], 500);
    $n = stream_copy_to_stream($in, $out, PST_CHUNK + 1);
    fclose($out);
    clearstatcache(true, $file);
    $now = (int)filesize($file);
    if ($n === false || $n > PST_CHUNK || $now > (int)$meta['size']) {
        @unlink($file); @unlink("$dir/meta.json"); @rmdir($dir);
        pst_json(['error' => 'The upload was not valid - start again.'], 400);
    }
    pst_json(['size' => $now]);
}

/** step 3: the file is complete - start the import */
function act_pst_start(): never
{
    $id = (string)($_POST['id'] ?? '');
    if (!pst_id_ok($id)) pst_json(['error' => 'Invalid upload.'], 400);
    $dir = PST_UP . "/$id";
    $meta = @json_decode((string)@file_get_contents("$dir/meta.json"), true);
    if (!is_array($meta)) pst_json(['error' => 'Upload not found.'], 404);
    clearstatcache();
    if ((int)@filesize("$dir/upload.pst") !== (int)$meta['size']) pst_json(['error' => 'The upload is not complete.'], 400);
    $mode = ($_POST['mode'] ?? '') === 'folder' ? 'folder' : 'merge';
    $read = !empty($_POST['unread']) ? 'unread' : 'read';
    $disp = preg_replace('/\.pst$/i', '', (string)$meta['name']);
    [$rc, $out] = mailroomctl('pst-job-start', $id, (string)$meta['mailbox'], $mode, $read, $disp);
    if ($rc !== 0) pst_json(['error' => 'Could not start the import: ' . preg_replace('/^ERROR:\s*/', '', $out)], 500);
    audit('pst_import', "{$meta['mailbox']} {$meta['name']} (" . fmt_bytes((int)$meta['size']) . ", $mode)");
    flash("Upload complete. The import of {$meta['name']} into {$meta['mailbox']} has started in the background.");
    pst_json(['ok' => true]);
}

function act_pst_delete(): void
{
    $id = (string)($_POST['id'] ?? '');
    $u = (string)($_POST['username'] ?? '');
    if (pst_id_ok($id)) {
        [$rc, $out] = mailroomctl('pst-job-delete', $id);
        flash($rc === 0 ? 'Import removed from the list.' : $out, $rc === 0 ? 'ok' : 'err');
    }
    redirect('?p=mailbox&u=' . urlencode($u) . '#pst');
}

/** download the contacts / calendar file that an import produced */
function pst_file(): never
{
    $id = (string)($_GET['id'] ?? '');
    $f = ($_GET['f'] ?? '') === 'calendar' ? 'calendar.ics' : 'contacts.vcf';
    if (!pst_id_ok($id)) { http_response_code(404); exit; }
    $path = PST_JOBS . "/$id/upload-contacts-calendar/$f";
    if (!is_file($path) || is_link($path)) { http_response_code(404); exit('Not found'); }
    header('Content-Type: ' . ($f === 'calendar.ics' ? 'text/calendar' : 'text/vcard') . '; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $id . '-' . $f . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/** imports of one mailbox, newest first */
function pst_jobs(string $mailbox): array
{
    $jobs = [];
    foreach (glob(PST_JOBS . '/*/job.conf') ?: [] as $conf) {
        $id = basename(dirname($conf));
        if (!pst_id_ok($id)) continue;
        $c = [];
        foreach (file($conf, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (str_contains($l, '=')) { [$k, $v] = explode('=', $l, 2); $c[$k] = $v; }
        }
        if (($c['mailbox'] ?? '') !== $mailbox) continue;
        $dir = dirname($conf);
        $c['id'] = $id;
        $c['state'] = trim((string)@file_get_contents("$dir/state")) ?: 'queued';
        $c['finished'] = trim((string)@file_get_contents("$dir/finished"));
        $c['log'] = (string)@file_get_contents("$dir/log", false, null, 0, 200000);
        $c['contacts'] = is_file("$dir/upload-contacts-calendar/contacts.vcf");
        $c['calendar'] = is_file("$dir/upload-contacts-calendar/calendar.ics");
        $jobs[] = $c;
    }
    usort($jobs, fn($a, $b) => strcmp($b['started'] ?? '', $a['started'] ?? ''));
    return $jobs;
}

function pst_card(array $r): void
{
    echo '<section class="card" id="pst"><h2>Import an Outlook .pst file</h2>';
    if (!$r['active']) {
        echo '<p class="hint">Activate the mailbox first.</p></section>';
        return;
    }
    echo '<p class="hint">The file is uploaded from this browser and imported on the server in the background — you can '
       . 'close this page once the upload is done. Contacts and calendar items are offered as files to import in the webmail. '
       . 'Importing the same file twice creates duplicates.</p>'
       . '<form id="pstform" data-username="' . h($r['username']) . '">' . csrf_field()
       . '<div class="grid3">'
       . '<label>.pst file<input type="file" id="pst-file" accept=".pst" required></label>'
       . '<label>Put the mail<select id="pst-mode">'
       . '<option value="merge">In the existing folders (Inbox, Sent, Deleted, …)</option>'
       . '<option value="folder">In a separate folder "PST import - file name"</option></select></label>'
       . '<label class="check"><input type="checkbox" id="pst-unread"> Keep imported mail unread</label>'
       . '</div>'
       . '<p><button class="primary" id="pst-go">Upload and import</button> <span id="pst-msg" class="hint"></span></p>'
       . '<progress id="pst-bar" max="100" value="0" hidden></progress>'
       . '</form>';

    $jobs = pst_jobs($r['username']);
    if ($jobs) {
        $busy = false;
        echo '<table class="small pstjobs"><thead><tr><th>File</th><th>Size</th><th>Started</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($jobs as $j) {
            $st = $j['state'];
            $busy = $busy || in_array($st, ['queued', 'running'], true);
            $pill = match ($st) {
                'done'    => '<span class="pill ok">done</span>',
                'failed'  => '<span class="pill bad">failed</span>',
                'running' => '<span class="pill warn">importing…</span>',
                default   => '<span class="pill">waiting</span>',
            };
            $sum = '';
            if ($st === 'done' && preg_match('/Importing (\d+) messages/', $j['log'], $m)) $sum = number_format((int)$m[1], 0, ',', '.') . ' messages';
            if ($st === 'failed' && preg_match('/ERROR: (.*)/', $j['log'], $m)) $sum = $m[1];
            $dl = '';
            if ($j['contacts']) $dl .= ' <a href="?p=pst_file&amp;id=' . $j['id'] . '&amp;f=contacts">contacts.vcf</a>';
            if ($j['calendar']) $dl .= ' <a href="?p=pst_file&amp;id=' . $j['id'] . '&amp;f=calendar">calendar.ics</a>';
            echo '<tr><td><b>' . h(($j['name'] ?? '') !== '' ? $j['name'] . '.pst' : 'PST') . '</b>'
               . '<div class="hint">' . ($j['mode'] === 'merge' ? 'into the existing folders' : 'into a separate folder') . '</div></td>'
               . '<td>' . h(fmt_bytes((int)($j['size'] ?? 0))) . '</td>'
               . '<td>' . h($j['started'] ?? '') . ($j['finished'] ? '<div class="hint">finished ' . h(substr($j['finished'], 11)) . '</div>' : '') . '</td>'
               . '<td>' . $pill . ($sum !== '' ? '<div class="hint">' . h($sum) . '</div>' : '') . ($dl ? '<div class="hint">' . $dl . '</div>' : '')
               . ($j['log'] !== '' ? '<details><summary>log</summary><pre class="small">' . h($j['log']) . '</pre></details>' : '') . '</td>'
               . '<td class="r">' . (in_array($st, ['done', 'failed'], true)
                    ? '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="pst_delete">'
                      . '<input type="hidden" name="id" value="' . $j['id'] . '"><input type="hidden" name="username" value="' . h($r['username']) . '">'
                      . '<button class="small">Remove</button></form>' : '') . '</td></tr>';
        }
        echo '</tbody></table>';
        if ($busy) echo '<p class="hint" id="pst-busy" data-reload="15">This page refreshes every 15 seconds while an import is running.</p>';
        if (array_filter($jobs, fn($j) => $j['contacts'] || $j['calendar'])) {
            echo '<p class="hint">To import contacts or calendar: download the file, then in the webmail open Contacts '
               . '(or Calendar), click the ⋮ menu of the address book (calendar) and choose <b>Import</b>.</p>';
        }
    }
    echo '</section>';
}
