<?php
// Mailroom setup & admin panel
declare(strict_types=1);
require __DIR__ . '/../app/lib.php';
require __DIR__ . '/../app/relay.php';
require __DIR__ . '/../app/relay_server.php';
require __DIR__ . '/../app/backup.php';
require __DIR__ . '/../app/lan.php';
require __DIR__ . '/../app/forward.php';
require __DIR__ . '/../app/blocklist.php';
require __DIR__ . '/../app/pst.php';
require __DIR__ . '/../app/info.php';
require __DIR__ . '/../app/certsync.php';
require __DIR__ . '/../app/stats.php';
require __DIR__ . '/../app/geo.php';

start_session();
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

$p = (string)($_GET['p'] ?? 'dashboard');
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
if ($action !== '') {
    csrf_check();
}

// ------------------------------------------------------------ first run ---
if (admin_count() === 0) {
    if ($action === 'setup') {
        do_setup();
    }
    page_setup();
    exit;
}

// ------------------------------------------------------------- login ------
if ($p === 'logout') {
    remember_forget();
    $_SESSION = [];
    session_destroy();
    redirect('./');
}
if (empty($_SESSION['admin']) && $action !== 'login') {
    remember_login();
}
if (empty($_SESSION['admin'])) {
    if ($action === 'login') {
        do_login();
    }
    page_login();
    exit;
}

// DNS checks against a public DNS server instead of the local one
if (($_GET['dns'] ?? '') === 'public') dns_server('1.1.1.1');

// PST upload pieces and contacts/calendar downloads (logged-in admins only)
if ($p === 'pst_chunk') pst_chunk();
if ($p === 'pst_file') pst_file();
if ($p === 'archive_file') archive_file();

// ------------------------------------------------------------- actions ----
try {
    switch ($action) {
        case 'domain_add':      act_domain_add(); break;
        case 'domain_update':   act_domain_update(); break;
        case 'domain_toggle':   act_domain_toggle(); break;
        case 'domain_delete':   act_domain_delete(); break;
        case 'dkim_generate':   act_dkim_generate(); break;
        case 'mailbox_add':     act_mailbox_add(); break;
        case 'mailbox_update':  act_mailbox_update(); break;
        case 'mailbox_delete':  act_mailbox_delete(); break;
        case 'mailbox_forward': act_mailbox_forward(); break;
        case 'mailbox_sendas':  act_mailbox_sendas(); break;
        case 'mailbox_blocked': act_mailbox_blocked(); break;
        case 'pst_begin':       act_pst_begin();
        case 'pst_start':       act_pst_start();
        case 'pst_delete':      act_pst_delete(); break;
        case 'alias_add':       act_alias_add(); break;
        case 'alias_update':    act_alias_update(); break;
        case 'alias_delete':    act_alias_delete(); break;
        case 'service_restart': act_service_restart(); break;
        case 'queue_flush':     act_queue_flush(); break;
        case 'cert_request':    act_cert_request(); break;
        case 'admin_forget':    act_admin_forget(); break;
        case 'stats_relay_key': act_stats_relay_key(); break;
        case 'stats_ignore':    act_stats_ignore(); break;
        case 'geo_save':        act_geo_save(); break;
        case 'geo_off':         act_geo_off(); break;
        case 'stats_relay_save': act_stats_relay_save(); break;
        case 'stats_relay_off': act_stats_relay_off(); break;
        case 'certsync_key':    act_certsync_key(); break;
        case 'certsync_save':   act_certsync_save(); break;
        case 'certsync_run':    act_certsync_run(); break;
        case 'certsync_off':    act_certsync_off(); break;
        case 'server_ip':       act_server_ip(); break;
        case 'relay_save':      act_relay_save(); break;
        case 'relay_off':       act_relay_off(); break;
        case 'relay_test':      act_relay_test(); break;
        case 'inbound_save':    act_inbound_save(); break;
        case 'cloud_save':      act_cloud_save(); break;
        case 'cloud_off':       act_cloud_off(); break;
        case 'relay_opts_save': act_relay_opts_save(); break;
        case 'inbound_off':     act_inbound_off(); break;
        case 'lan_save':        act_lan_save(); break;
        case 'lan_off':         act_lan_off(); break;
        case 'retention_save':  act_retention_save(); break;
        case 'backup_save':     act_backup_save(); break;
        case 'backup_test':     act_backup_test(); break;
        case 'backup_run':      act_backup_run(); break;
        case 'backup_off':      act_backup_off(); break;
        case 'folders_save':    act_folders_save(); break;
        case 'archive_on':      act_archive_on(); break;
        case 'archive_off':     act_archive_off(); break;
        case 'archive_delete':  act_archive_delete(); break;
        case 'admin_add':       act_admin_add(); break;
        case 'admin_password':  act_admin_password(); break;
        case 'admin_delete':    act_admin_delete(); break;
    }
} catch (PDOException $e) {
    flash('Database error: ' . $e->getMessage(), 'err');
    redirect('?p=' . urlencode($p));
}

// --------------------------------------------------------------- pages ----
switch ($p) {
    case 'domains':   page_domains(); break;
    case 'domain':    page_domain(); break;
    case 'mailboxes': page_mailboxes(); break;
    case 'mailbox':   page_mailbox(); break;
    case 'aliases':   page_aliases(); break;
    case 'alias':     page_alias(); break;
    case 'settings':  page_settings(); break;
    case 'relay':     page_relay(); break;
    case 'relayserver': page_relay_server(); break;
    case 'backup':    page_backup(); break;
    case 'archive':   page_archive(); break;
    case 'info':      page_info(); break;
    case 'logging':   page_logging(); break;
    case 'certificates': page_certificates(); break;
    case 'sendconn':  page_send_connectors(); break;
    case 'recvconn':  page_receive_connectors(); break;
    case 'stats':     page_stats(); break;
    default:          page_dashboard();
}
exit;

// =========================================================================
//  Layout
// =========================================================================
function head(string $title, bool $nav = true): void
{
    $p = $_GET['p'] ?? 'dashboard';
    $cur = fn($k) => in_array($p, (array)$k, true) ? ' class="cur"' : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . h($title) . ' · Mailroom</title>'
       . '<link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">'
       . '<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png">'
       . '<meta name="apple-mobile-web-app-title" content="Mailroom">'
       . '<script src="' . asset('theme.js') . '"></script>'
       . '<link rel="stylesheet" href="' . asset('style.css') . '"><script src="' . asset('app.js') . '" defer></script></head>'
       . '<body' . ($nav ? ' class="side"' : '') . '>';
    echo '<header><div class="brand">✉ Mailroom <span>' . h(cfg('hostname')) . '</span></div>';
    if ($nav) {
        echo '<nav>'
           . '<a href="./"' . $cur('dashboard') . '>Dashboard</a>'
           . '<a href="?p=settings"' . $cur('settings') . '>General</a>'
           . '<a href="?p=domains"' . $cur(['domains', 'domain']) . '>Domains</a>'
           . '<a href="?p=mailboxes"' . $cur(['mailboxes', 'mailbox']) . '>Mailboxes</a>'
           . '<a href="?p=aliases"' . $cur(['aliases', 'alias']) . '>Aliases</a>'
           . '<a href="?p=relay"' . $cur(['relay', 'relayserver']) . '>Relay</a>'
           . '<a href="?p=sendconn"' . $cur('sendconn') . '>Send connectors</a>'
           . '<a href="?p=recvconn"' . $cur('recvconn') . '>Receive connectors</a>'
           . '<a href="?p=certificates"' . $cur('certificates') . '>Certificates</a>'
           . '<a href="?p=stats"' . $cur('stats') . '>Statistics</a>'
           . '<a href="?p=backup"' . $cur(['backup', 'archive']) . '>Backup</a>'
           . '<a href="?p=info"' . $cur('info') . '>Info</a>'
           . '<a href="?p=logging"' . $cur('logging') . '>Logging</a>'
           . '<a href="?p=logout" class="logout" title="Logged in as ' . h($_SESSION['admin'] ?? '') . '">Log out</a>'
           . '</nav>';
    }
    echo '<button type="button" class="theme-toggle" id="theme-toggle" title="Switch light/dark mode">◐ Theme</button>';
    echo '</header><main>';
    foreach (take_flashes() as [$type, $msg]) {
        echo '<div class="flash ' . h($type) . '">' . h($msg) . '</div>';
    }
    echo '<h1>' . h($title) . '</h1>';
}

/** Static file URL with a version stamp, so browsers fetch updated files */
function asset(string $file): string
{
    $mtime = @filemtime(__DIR__ . '/' . $file);
    return $file . '?v=' . ($mtime ?: '1');
}

function foot(): void
{
    echo '</main></body></html>';
}

function domain_options(?string $selected = null): string
{
    $o = '';
    foreach (q('SELECT domain FROM domain ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN) as $d) {
        $o .= '<option' . ($d === $selected ? ' selected' : '') . '>' . h($d) . '</option>';
    }
    return $o;
}

function confirm_btn(string $action, array $fields, string $label, string $question, string $cls = 'danger'): string
{
    $s = '<form method="post" class="inline" data-confirm="' . h($question) . '">' . csrf_field()
       . '<input type="hidden" name="action" value="' . h($action) . '">';
    foreach ($fields as $k => $v) {
        $s .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $s . '<button class="' . h($cls) . '">' . h($label) . '</button></form>';
}

// =========================================================================
//  Setup wizard + login
// =========================================================================
function page_setup(array $err = []): void
{
    $v = fn($k, $d = '') => h($_POST[$k] ?? $d);
    head('Mailroom setup', false);
    echo '<p class="lead">Welcome! This one-time setup creates your administrator account, '
       . 'your first mail domain and its first mailbox. Afterwards this page becomes the admin panel.</p>';
    foreach ($err as $e) echo '<div class="flash err">' . h($e) . '</div>';
    echo '<form method="post" class="card wide">' . csrf_field() . '<input type="hidden" name="action" value="setup">'
       . '<h2>1 · Setup token</h2><p class="hint">Printed at the end of <code>install.sh</code> '
       . '(also in <code>/etc/mailroom/mailroom.env</code> as SETUP_TOKEN).</p>'
       . '<label>Token<input name="token" required autocomplete="off" value="' . $v('token') . '"></label>'
       . '<h2>2 · Administrator</h2>'
       . '<div class="grid3"><label>Username<input name="admin_user" required pattern="[A-Za-z0-9._-]{3,64}" value="' . $v('admin_user', 'admin') . '"></label>'
       . '<label>Password<input type="password" name="admin_pw" required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label>'
       . '<label>Repeat password<input type="password" name="admin_pw2" required autocomplete="new-password"></label></div>'
       . '<h2>3 · First mail domain</h2>'
       . '<label>Domain<input name="domain" required value="' . $v('domain', cfg('primary_domain')) . '"></label>'
       . '<h2>4 · First mailbox</h2>'
       . '<div class="grid3"><label>Address (before @)<input name="local" required value="' . $v('local') . '" placeholder="you"></label>'
       . '<label>Full name<input name="name" value="' . $v('name') . '"></label><span></span>'
       . '<label>Password<input type="password" name="mb_pw" required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label>'
       . '<label>Repeat password<input type="password" name="mb_pw2" required autocomplete="new-password"></label></div>'
       . '<label class="check"><input type="checkbox" name="role_aliases" value="1" checked> '
       . 'Also create postmaster@, abuse@ and hostmaster@ aliases pointing to this mailbox (recommended)</label>'
       . '<p><button class="primary">Finish setup</button></p></form>';
    foot();
}

function do_setup(): void
{
    $err = [];
    $hash = (string)cfg('setup_token_hash');
    if ($hash === '' || !password_verify(trim((string)($_POST['token'] ?? '')), $hash)) {
        $err[] = 'Wrong setup token.';
    }
    $user = trim((string)($_POST['admin_user'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $user)) $err[] = 'Admin username: 3-64 letters, digits, . _ -';
    if ($e = password_problem((string)($_POST['admin_pw'] ?? ''), (string)($_POST['admin_pw2'] ?? ''))) $err[] = "Admin: $e";
    $domain = strtolower(trim((string)($_POST['domain'] ?? '')));
    if (!valid_domain($domain)) $err[] = 'Invalid domain name.';
    $local = strtolower(trim((string)($_POST['local'] ?? '')));
    if (!valid_local($local)) $err[] = 'Invalid mailbox address.';
    if ($e = password_problem((string)($_POST['mb_pw'] ?? ''), (string)($_POST['mb_pw2'] ?? ''))) $err[] = "Mailbox: $e";
    if ($err) {
        page_setup($err);
        exit;
    }
    $email = "$local@$domain";
    $pdo = db();
    $pdo->beginTransaction();
    q('INSERT INTO admin (username, password, last_login) VALUES (?,?,NOW())', [$user, password_hash($_POST['admin_pw'], PASSWORD_DEFAULT)]);
    q('INSERT IGNORE INTO domain (domain, description) VALUES (?,?)', [$domain, 'Primary domain']);
    q('INSERT INTO mailbox (username, password, name, local_part, domain) VALUES (?,?,?,?,?)',
      [$email, mail_hash($_POST['mb_pw']), trim((string)($_POST['name'] ?? '')), $local, $domain]);
    if (!empty($_POST['role_aliases'])) {
        foreach (['postmaster', 'abuse', 'hostmaster'] as $r) {
            if ($r !== $local) {
                q('INSERT IGNORE INTO alias (address, goto, domain) VALUES (?,?,?)', ["$r@$domain", $email, $domain]);
            }
        }
    }
    $pdo->commit();
    session_regenerate_id(true);
    $_SESSION['admin'] = $user;
    audit('setup', "admin=$user domain=$domain mailbox=$email");
    [$rc, $out] = mailroomctl('dkim-gen', $domain, 'mail');
    flash($rc === 0 ? 'Setup complete. Publish the DNS records below, then you are ready to go.'
                    : "Setup complete, but DKIM key generation failed: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=domain&d=' . urlencode($domain));
}

function page_login(string $err = ''): void
{
    head('Sign in', false);
    if ($err) echo '<div class="flash err">' . h($err) . '</div>';
    echo '<form method="post" class="card narrow">' . csrf_field() . '<input type="hidden" name="action" value="login">'
       . '<label>Username<input name="user" required autofocus autocomplete="username"></label>'
       . '<label>Password<input type="password" name="pw" required autocomplete="current-password"></label>'
       . '<label class="check"><input type="checkbox" name="remember" value="1" checked> Keep me signed in on this device for ' . REMEMBER_DAYS . ' days</label>'
       . '<p><button class="primary">Sign in</button></p></form>';
    foot();
}

function do_login(): void
{
    usleep(random_int(200000, 400000)); // slow down guessing
    $row = q('SELECT * FROM admin WHERE username=?', [trim((string)($_POST['user'] ?? ''))])->fetch();
    if (!$row || !password_verify((string)($_POST['pw'] ?? ''), $row['password'])) {
        error_log('mailadmin: failed login for ' . ($_POST['user'] ?? '') . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        page_login('Wrong username or password.');
        exit;
    }
    if (password_needs_rehash($row['password'], PASSWORD_DEFAULT)) {
        q('UPDATE admin SET password=? WHERE id=?', [password_hash($_POST['pw'], PASSWORD_DEFAULT), $row['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['admin'] = $row['username'];
    q('UPDATE admin SET last_login=NOW() WHERE id=?', [$row['id']]);
    if (!empty($_POST['remember'])) {
        try { remember_issue((int)$row['id']); } catch (Throwable $e) { /* table missing until update.sh */ }
    }
    redirect('./');
}

// =========================================================================
//  Dashboard
// =========================================================================
function page_dashboard(): void
{
    head('Dashboard');
    $c = q('SELECT (SELECT COUNT(*) FROM domain) d, (SELECT COUNT(*) FROM mailbox) m, (SELECT COUNT(*) FROM alias) a')->fetch();
    [, $queue] = mailroomctl('queue');
    echo '<div class="stats">'
       . '<a class="stat" href="?p=domains"><b>' . (int)$c['d'] . '</b>domains</a>'
       . '<a class="stat" href="?p=mailboxes"><b>' . (int)$c['m'] . '</b>mailboxes</a>'
       . '<a class="stat" href="?p=aliases"><b>' . (int)$c['a'] . '</b>aliases</a>'
       . '<div class="stat"><b>' . h(is_numeric($queue) ? $queue : '?') . '</b>queued messages</div></div>';

    // left column: services (compact) + certificate; right column: system + mail chart + mail summary
    echo '<div class="cols dash"><div class="dcol"><section class="card grow"><h2>Services</h2><table class="svc"><tbody>';
    [, $status] = mailroomctl('status');
    foreach (preg_split('/\R/', $status) as $line) {
        if (!preg_match('/^(\S+)\s+(\S+)/', $line, $m)) continue;
        $okc = $m[2] === 'active' ? 'ok' : 'bad';
        echo '<tr><td>' . h($m[1]) . '</td><td><span class="pill ' . $okc . '">' . h($m[2]) . '</span></td><td class="r">'
           . confirm_btn('service_restart', ['service' => $m[1]], 'Restart', "Restart {$m[1]}?", 'small') . '</td></tr>';
    }
    echo '</tbody></table>';
    dashboard_relay_services();
    if (is_numeric($queue) && (int)$queue > 0) {
        echo '<p>' . confirm_btn('queue_flush', [], 'Retry queued mail now', 'Flush the mail queue?', 'small') . '</p>';
    }
    echo '</section>';

    [, $cert] = mailroomctl('cert-info');
    $ci = [];
    foreach (preg_split('/\R/', $cert) as $l) {
        if (strpos($l, '=') !== false) { [$k, $v] = explode('=', $l, 2); $ci[$k] = $v; }
    }
    echo '<section class="card"><h2>TLS certificate</h2>';
    if (!empty($ci['notAfter'])) {
        $days = (int)floor((strtotime($ci['notAfter']) - time()) / 86400);
        $self = trim($ci['issuer'] ?? '') === trim($ci['subject'] ?? '');
        $iss = preg_match('/O\s*=\s*([^,\/]+)/', $ci['issuer'] ?? '', $mm) ? trim($mm[1]) : '';
        echo '<p>' . ($self ? '<span class="pill bad">self-signed</span> ' : '<span class="pill ok">trusted</span> ')
           . 'valid for <b>' . $days . '</b> more days' . ($iss && !$self ? ' <span class="hint">· ' . h($iss) . '</span>' : '')
           . '. <a href="?p=certificates">Manage →</a></p>';
    } else {
        echo '<p class="hint">No certificate information. <a href="?p=certificates">Manage →</a></p>';
    }
    echo '</section></div>';

    echo '<section class="card"><h2>System</h2><table class="kv sys"><tbody>';
    foreach (system_facts() as [$k, $v]) echo '<tr><th>' . h($k) . "</th><td>$v</td></tr>";
    echo '</tbody></table>';
    dashboard_mailstats();
    echo '</section></div>';
    foot();
}

// =========================================================================
//  Domains
// =========================================================================
function page_domains(): void
{
    head('Domains');
    $rows = q('SELECT d.*, (SELECT COUNT(*) FROM mailbox m WHERE m.domain=d.domain) mb,
                      (SELECT COUNT(*) FROM alias a WHERE a.domain=d.domain) al
                 FROM domain d ORDER BY d.domain')->fetchAll();
    echo '<section class="card"><table><thead><tr><th>Domain</th><th>Description</th><th>Mailboxes</th><th>Aliases</th>'
       . '<th>Default quota</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $d = $r['domain'];
        echo '<tr><td><a href="?p=domain&amp;d=' . urlencode($d) . '"><b>' . h($d) . '</b></a></td><td>' . h($r['description']) . '</td>'
           . '<td>' . (int)$r['mb'] . ($r['max_mailboxes'] ? ' / ' . (int)$r['max_mailboxes'] : '') . '</td><td>' . (int)$r['al'] . '</td>'
           . '<td>' . h(fmt_bytes((int)$r['default_quota'])) . '</td>'
           . '<td>' . ($r['active'] ? '<span class="pill ok">active</span>' : '<span class="pill bad">disabled</span>') . '</td>'
           . '<td class="r"><a class="btn small" href="?p=domain&amp;d=' . urlencode($d) . '">DNS &amp; settings</a> '
           . confirm_btn('domain_toggle', ['domain' => $d], $r['active'] ? 'Disable' : 'Enable', ($r['active'] ? 'Disable' : 'Enable') . " $d?", 'small')
           . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="empty">No domains yet.</td></tr>';
    echo '</tbody></table></section>';

    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="domain_add"><h2>Add domain</h2>'
       . '<div class="grid3"><label>Domain<input name="domain" required placeholder="example.org"></label>'
       . '<label>Description<input name="description"></label>'
       . '<label>Default mailbox quota (MB, 0 = unlimited)<input type="number" name="default_quota" min="0" value="0"></label></div>'
       . '<label class="check"><input type="checkbox" name="dkim" value="1" checked> Generate DKIM key</label>'
       . '<p><button class="primary">Add domain</button></p></form>';
    foot();
}

function get_domain(string $d): array
{
    $row = q('SELECT * FROM domain WHERE domain=?', [$d])->fetch();
    if (!$row) {
        flash('Unknown domain.', 'err');
        redirect('?p=domains');
    }
    return $row;
}

function page_domain(): void
{
    $r = get_domain(strtolower((string)($_GET['d'] ?? '')));
    $d = $r['domain'];
    head($d);
    echo '<section class="card"><h2>DNS records</h2>'
       . '<p class="hint">Create these at your DNS provider. Status is checked live; changes can take a while to propagate. '
       . (preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', server_ip())
          ? 'The server uses an internal address for now: these records work inside your network. A record with a private IP '
            . 'can be published in public DNS, or set in your router\'s local DNS.</p>'
          : 'Also ask your provider to set the reverse DNS (PTR) of <code>' . h(server_ip()) . '</code> to <code>'
            . h(cfg('hostname')) . '</code>.</p>')
       . (setting('cloud_enabled', '0') === '1'
          ? '<p class="hint">Mail goes through your relay server <code>' . h(setting('cloud_host', '')) . '</code>: its reverse DNS matters for '
            . 'sending, and the MX and SPF records below already point to it. See the <a href="?p=relay">Cloud relay</a> page for the security checklist.</p>'
          : '')
       . dns_toggle('?p=domain&amp;d=' . urlencode($d))
       . '<table class="dns"><thead><tr><th>Type</th><th>Name</th><th>Value</th><th>Status</th></tr></thead><tbody>';
    foreach (dns_records($d, $r['dkim_selector'], (string)($r['dmarc_policy'] ?? 'quarantine'), (string)($r['dmarc_align'] ?? 's')) as $x) {
        $cls = ['ok' => 'ok', 'missing' => 'bad', 'different' => 'warn'][$x['status']] ?? '';
        $found = $x['status'] !== 'ok' && $x['found']
            ? '<div class="found">found: ' . implode('<br>', array_map(fn($f) => '<code>' . h(strlen($f) > 140 ? substr($f, 0, 140) . '…' : $f) . '</code>', $x['found'])) . '</div>' : '';
        echo '<tr><td>' . h($x['type']) . '</td><td><code>' . h($x['name']) . '</code><div class="hint">' . h($x['note']) . '</div></td>'
           . '<td><code class="copy">' . h($x['value']) . '</code>' . $found . '</td><td><span class="pill ' . $cls . '">' . h($x['status']) . '</span></td></tr>';
    }
    echo '</tbody></table>'
       . '<p>' . confirm_btn('dkim_generate', ['domain' => $d], 'Generate new DKIM key',
            'Generate a new DKIM key? Mail will be signed with it immediately, so update the DNS record right away.', 'small') . '</p></section>';

    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="domain_update">'
       . '<input type="hidden" name="domain" value="' . h($d) . '"><h2>Settings</h2><div class="grid3">'
       . '<label>Description<input name="description" value="' . h($r['description']) . '"></label>'
       . '<label>Max mailboxes (0 = unlimited)<input type="number" min="0" name="max_mailboxes" value="' . (int)$r['max_mailboxes'] . '"></label>'
       . '<label>Default quota (MB)<input type="number" min="0" name="default_quota" value="' . (int)($r['default_quota'] / 1048576) . '"></label>'
       . '<label>DMARC policy<select name="dmarc_policy">' . select_opts([
             'none' => 'none (only reports)', 'quarantine' => 'quarantine (to spam)', 'reject' => 'reject (refuse)'],
             (string)($r['dmarc_policy'] ?? 'quarantine')) . '</select></label>'
       . '<label>DMARC alignment<select name="dmarc_align">' . select_opts([
             's' => 'strict (adkim=s; aspf=s)', 'r' => 'relaxed (adkim=r; aspf=r)'], (string)($r['dmarc_align'] ?? 's')) . '</select></label>'
       . '<div></div>'
       . '</div><p class="hint">The DMARC choices only change the record suggested above — publish it at your DNS provider. '
       . 'Relaxed lets subdomains such as mailroom.' . h($d) . ' count as ' . h($d) . ' (needed for bounce messages to pass).</p>'
       . '<p><button class="primary">Save</button> <a class="btn" href="?p=mailboxes&amp;d=' . urlencode($d) . '">Mailboxes</a> '
       . '<a class="btn" href="?p=aliases&amp;d=' . urlencode($d) . '">Aliases</a></p></form>';

    echo '<section class="card dangerzone"><h2>Delete domain</h2><p>Deletes all mailboxes and aliases of <b>' . h($d) . '</b>. '
       . 'Mail folders are moved to <code>/var/vmail/.deleted/</code>, not destroyed.</p>'
       . confirm_btn('domain_delete', ['domain' => $d], 'Delete ' . $d, "Really delete $d with ALL its mailboxes and aliases?")
       . '</section>';
    foot();
}

function act_domain_add(): void
{
    $d = strtolower(trim((string)$_POST['domain']));
    if (!valid_domain($d)) { flash('Invalid domain name.', 'err'); redirect('?p=domains'); }
    if ($d === strtolower((string)cfg('hostname'))) { flash('Use a domain, not the server host name.', 'err'); redirect('?p=domains'); }
    q('INSERT INTO domain (domain, description, default_quota) VALUES (?,?,?)',
      [$d, trim((string)($_POST['description'] ?? '')), max(0, (int)($_POST['default_quota'] ?? 0)) * 1048576]);
    audit('domain_add', $d);
    if (!empty($_POST['dkim'])) {
        [$rc, $out] = mailroomctl('dkim-gen', $d, 'mail');
        if ($rc !== 0) flash("DKIM key generation failed: $out", 'err');
    }
    flash("Domain $d added. Publish its DNS records."
        . (setting('cloud_enabled', '0') === '1' ? ' Then download and run the relay script again (Cloud relay page), so the relay accepts mail for it.' : ''));
    redirect('?p=domain&d=' . urlencode($d));
}

function act_domain_update(): void
{
    $r = get_domain((string)$_POST['domain']);
    $pol = in_array($_POST['dmarc_policy'] ?? '', ['none', 'quarantine', 'reject'], true) ? $_POST['dmarc_policy'] : 'quarantine';
    $al = ($_POST['dmarc_align'] ?? '') === 'r' ? 'r' : 's';
    q('UPDATE domain SET description=?, max_mailboxes=?, default_quota=?, dmarc_policy=?, dmarc_align=? WHERE domain=?',
      [trim((string)$_POST['description']), max(0, (int)$_POST['max_mailboxes']), max(0, (int)$_POST['default_quota']) * 1048576, $pol, $al, $r['domain']]);
    audit('domain_update', $r['domain']);
    flash('Saved.');
    redirect('?p=domain&d=' . urlencode($r['domain']));
}

function act_domain_toggle(): void
{
    $r = get_domain((string)$_POST['domain']);
    q('UPDATE domain SET active=1-active WHERE domain=?', [$r['domain']]);
    audit('domain_toggle', $r['domain']);
    flash($r['domain'] . ($r['active'] ? ' disabled.' : ' enabled.'));
    redirect('?p=domains');
}

function act_domain_delete(): void
{
    if (setting('cloud_enabled', '0') === '1') {
        flash('After deleting a domain, run the relay script again (Cloud relay page) so the relay stops accepting mail for it.');
    }
    $r = get_domain((string)$_POST['domain']);
    q('DELETE FROM domain WHERE domain=?', [$r['domain']]);
    [$rc, $out] = mailroomctl('domain-delete', $r['domain']);
    audit('domain_delete', $r['domain']);
    flash($rc === 0 ? "Domain {$r['domain']} deleted." : "Domain deleted from database, but: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=domains');
}

function act_dkim_generate(): void
{
    $r = get_domain((string)$_POST['domain']);
    [$rc, $out] = mailroomctl('dkim-gen', $r['domain'], $r['dkim_selector']);
    audit('dkim_generate', $r['domain']);
    flash($rc === 0 ? 'New DKIM key generated - update the DKIM DNS record now.' : "DKIM failed: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=domain&d=' . urlencode($r['domain']));
}

// =========================================================================
//  Mailboxes
// =========================================================================
function page_mailboxes(): void
{
    $fd = strtolower((string)($_GET['d'] ?? ''));
    head('Mailboxes');
    $sql = 'SELECT * FROM mailbox' . ($fd ? ' WHERE domain=?' : '') . ' ORDER BY domain, local_part';
    $rows = q($sql, $fd ? [$fd] : [])->fetchAll();
    echo '<form method="get" class="filter"><input type="hidden" name="p" value="mailboxes">'
       . '<select name="d" data-autosubmit="1"><option value="">All domains</option>' . domain_options($fd) . '</select></form>';
    // storage per mailbox, one call for all of them
    $use = [];
    [$urc, $uout] = mailroomctl('mailbox-usage-all');
    if ($urc === 0) {
        foreach (preg_split('/\R/', trim($uout)) as $line) {
            $p = explode("\t", $line);
            if (count($p) === 3) $use[strtolower($p[0])] = [(int)$p[1], (int)$p[2]];
        }
    }
    $sort = ($_GET['sort'] ?? '') === 'size' ? 'size' : 'name';
    if ($sort === 'size') usort($rows, fn($a, $b) => ($use[$b['username']][0] ?? 0) <=> ($use[$a['username']][0] ?? 0));
    $link = fn(string $s, string $label) => '<a href="?p=mailboxes&amp;sort=' . $s . ($fd ? '&amp;d=' . urlencode($fd) : '') . '"'
        . ($sort === $s ? ' class="sorted"' : '') . '>' . $label . '</a>';
    $total = 0; $totalMsg = 0;
    echo '<section class="card"><table class="mbx"><thead><tr><th>' . $link('name', 'Address') . '</th><th>Name</th><th>'
       . $link('size', 'Size ↓') . '</th><th class="r">Messages</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $u = urlencode($r['username']);
        [$bytes, $msgs] = $use[strtolower($r['username'])] ?? [null, null];
        $q = (int)$r['quota'];
        if ($bytes !== null) { $total += $bytes; $totalMsg += $msgs; }
        $pct = ($bytes !== null && $q > 0) ? min(100, (int)round($bytes * 100 / $q)) : null;
        $size = $bytes === null ? '<span class="hint">?</span>'
              : '<b>' . h(fmt_bytes($bytes) === 'unlimited' ? '0 B' : fmt_bytes($bytes)) . '</b> <span class="hint">of '
                . h(fmt_bytes($q)) . ($pct !== null ? " · $pct%" : '') . '</span>'
                . ($pct !== null ? '<meter min="0" max="100" low="75" high="90" optimum="0" value="' . $pct . '"></meter>' : '');
        echo '<tr><td><a href="?p=mailbox&amp;u=' . $u . '"><b>' . h($r['username']) . '</b></a>'
           . '</td><td>' . h($r['name']) . '</td>'
           . '<td>' . $size . '</td>'
           . '<td class="r">' . ($msgs === null ? '' : number_format($msgs, 0, ',', '.')) . '</td>'
           . '<td>' . ($r['active'] ? '<span class="pill ok">active</span>' : '<span class="pill bad">disabled</span>')
           . '</td>'
           . '<td>' . h(substr($r['created_at'], 0, 10)) . '</td>'
           . '<td class="r"><a class="btn small" href="?p=mailbox&amp;u=' . $u . '">Edit</a></td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="empty">No mailboxes.</td></tr>';
    else echo '<tr class="total"><td colspan="2">Total (' . count($rows) . ' mailboxes)</td><td><b>' . h(fmt_bytes($total) === 'unlimited' ? '0 B' : fmt_bytes($total))
            . '</b></td><td class="r">' . number_format($totalMsg, 0, ',', '.') . '</td><td colspan="3"></td></tr>';
    echo '</tbody></table></section>';

    if (!q('SELECT COUNT(*) FROM domain')->fetchColumn()) {
        echo '<p><a class="btn primary" href="?p=domains">Add a domain first</a></p>';
        foot();
        return;
    }
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="mailbox_add"><h2>Add mailbox</h2>'
       . '<div class="grid3"><label>Address<span class="addr"><input name="local" required placeholder="name">'
       . '<span>@</span><select name="domain">' . domain_options($fd ?: null) . '</select></span></label>'
       . '<label>Full name<input name="name"></label>'
       . '<label>Quota (MB, empty = domain default)<input type="number" min="0" name="quota"></label>'
       . '<label>Password<input type="password" name="pw" required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label>'
       . '<label>Repeat password<input type="password" name="pw2" required autocomplete="new-password"></label></div>'
       . forward_fields('local', '')
       . '<p><button class="primary">Create mailbox</button></p></form>';
    foot();
}

function get_mailbox(string $u): array
{
    $row = q('SELECT * FROM mailbox WHERE username=?', [strtolower($u)])->fetch();
    if (!$row) {
        flash('Unknown mailbox.', 'err');
        redirect('?p=mailboxes');
    }
    return $row;
}

function page_mailbox(): void
{
    $r = get_mailbox((string)($_GET['u'] ?? ''));
    head($r['username']);
    [$rc, $used] = mailroomctl('mailbox-usage', $r['local_part'], $r['domain']);
    $usedTxt = ($rc === 0 && is_numeric($used)) ? fmt_bytes((int)$used) : '?';
    if ($usedTxt === 'unlimited') $usedTxt = '0 B';
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="mailbox_update">'
       . '<input type="hidden" name="username" value="' . h($r['username']) . '">'
       . '<p>Storage used: <b>' . h($usedTxt) . '</b> of ' . h(fmt_bytes((int)$r['quota'])) . '</p><div class="grid3">'
       . '<label>Full name<input name="name" value="' . h($r['name']) . '"></label>'
       . '<label>Quota (MB, 0 = unlimited)<input type="number" min="0" name="quota" value="' . (int)($r['quota'] / 1048576) . '"></label>'
       . '<label class="check"><input type="checkbox" name="active" value="1"' . ($r['active'] ? ' checked' : '') . '> Active</label>'
       . '<label>New password (leave empty to keep)<input type="password" name="pw" minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label>'
       . '<label>Repeat new password<input type="password" name="pw2" autocomplete="new-password"></label></div>'
       . '<p><button class="primary">Save</button> <a class="btn" href="?p=mailboxes&amp;d=' . urlencode($r['domain']) . '">Back</a></p></form>';

    sendas_card($r);
    forward_card($r);
    blocked_card($r);
    pst_card($r);

    $al = q("SELECT address FROM alias WHERE FIND_IN_SET(?, REPLACE(goto, ' ', '')) ORDER BY address", [$r['username']])->fetchAll(PDO::FETCH_COLUMN);
    echo '<section class="card"><h2>Aliases delivering here</h2><p>' . ($al ? h(implode(', ', $al)) : 'None.')
       . ' <a href="?p=aliases&amp;d=' . urlencode($r['domain']) . '">Manage aliases →</a></p></section>';

    echo '<section class="card dangerzone"><h2>Delete mailbox</h2><p>The mail folder is moved to <code>/var/vmail/.deleted/</code>.</p>'
       . confirm_btn('mailbox_delete', ['username' => $r['username']], 'Delete ' . $r['username'], "Really delete {$r['username']}?")
       . '</section>';
    foot();
}

function act_mailbox_add(): void
{
    $local = strtolower(trim((string)$_POST['local']));
    $dom = get_domain(strtolower((string)$_POST['domain']));
    $back = '?p=mailboxes&d=' . urlencode($dom['domain']);
    if (!valid_local($local)) { flash('Invalid address (letters, digits, . _ + -).', 'err'); redirect($back); }
    if ($e = password_problem((string)$_POST['pw'], (string)$_POST['pw2'])) { flash($e, 'err'); redirect($back); }
    $email = "$local@{$dom['domain']}";
    if (q('SELECT 1 FROM alias WHERE address=?', [$email])->fetchColumn()) { flash("$email already exists as an alias.", 'err'); redirect($back); }
    if ($dom['max_mailboxes'] > 0 && q('SELECT COUNT(*) FROM mailbox WHERE domain=?', [$dom['domain']])->fetchColumn() >= $dom['max_mailboxes']) {
        flash('Mailbox limit for this domain reached.', 'err'); redirect($back);
    }
    $quota = ($_POST['quota'] ?? '') === '' ? (int)$dom['default_quota'] : max(0, (int)$_POST['quota']) * 1048576;
    $fmode = (string)($_POST['mode'] ?? 'local');
    $fto = strtolower(trim((string)($_POST['to'] ?? '')));
    if (!isset(FORWARD_MODES[$fmode])) $fmode = 'local';
    if ($fmode !== 'local') {
        if ($fto === '') { flash('Enter the address to forward to, or choose "Deliver to this mailbox only".', 'err'); redirect($back); }
        if ($e = forward_problem($email, $fto)) { flash($e, 'err'); redirect($back); }
    } else {
        $fto = '';
    }
    try {
        q('INSERT INTO mailbox (username, password, name, local_part, domain, quota, forward_mode, forward_to) VALUES (?,?,?,?,?,?,?,?)',
          [$email, mail_hash((string)$_POST['pw']), trim((string)($_POST['name'] ?? '')), $local, $dom['domain'], $quota, $fmode, $fto]);
    } catch (PDOException $e) {
        flash("$email already exists.", 'err'); redirect($back);
    }
    audit('mailbox_add', $email);
    flash("Mailbox $email created.");
    redirect($back);
}

function act_mailbox_update(): void
{
    $r = get_mailbox((string)$_POST['username']);
    $back = '?p=mailbox&u=' . urlencode($r['username']);
    q('UPDATE mailbox SET name=?, quota=?, active=? WHERE username=?',
      [trim((string)$_POST['name']), max(0, (int)$_POST['quota']) * 1048576, empty($_POST['active']) ? 0 : 1, $r['username']]);
    if (($_POST['pw'] ?? '') !== '') {
        if ($e = password_problem((string)$_POST['pw'], (string)$_POST['pw2'])) { flash($e, 'err'); redirect($back); }
        q('UPDATE mailbox SET password=? WHERE username=?', [mail_hash((string)$_POST['pw']), $r['username']]);
        audit('mailbox_password', $r['username']);
    }
    audit('mailbox_update', $r['username']);
    flash('Saved.');
    redirect($back);
}

function act_mailbox_delete(): void
{
    $r = get_mailbox((string)$_POST['username']);
    q('DELETE FROM mailbox WHERE username=?', [$r['username']]);
    forward_cleanup($r['username']);
    if (blocked_list($r) && ($e = blocked_sync())) flash('Blocked senders list: ' . $e, 'warn');
    [$rc, $out] = mailroomctl('mailbox-delete', $r['local_part'], $r['domain']);
    audit('mailbox_delete', $r['username']);
    flash($rc === 0 ? "Mailbox {$r['username']} deleted." : "Deleted from database, but: $out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=mailboxes&d=' . urlencode($r['domain']));
}

// =========================================================================
//  Aliases
// =========================================================================
function parse_goto(string $raw): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($raw), -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid destination: $a");
        }
        $out[$a] = true;
    }
    if (!$out) throw new InvalidArgumentException('At least one destination is required.');
    return array_keys($out);
}

function page_aliases(): void
{
    $fd = strtolower((string)($_GET['d'] ?? ''));
    head('Aliases & forwarding');
    $rows = q('SELECT * FROM alias' . ($fd ? ' WHERE domain=?' : '') . ' ORDER BY domain, address', $fd ? [$fd] : [])->fetchAll();
    echo '<form method="get" class="filter"><input type="hidden" name="p" value="aliases">'
       . '<select name="d" data-autosubmit="1"><option value="">All domains</option>' . domain_options($fd) . '</select></form>';
    echo '<section class="card"><table><thead><tr><th>Address</th><th>Delivers to</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $addr = $r['address'][0] === '@' ? '<i>catch-all</i> ' . h($r['address']) : h($r['address']);
        echo '<tr><td><b>' . $addr . '</b></td><td>' . h(str_replace(',', ', ', $r['goto'])) . '</td>'
           . '<td>' . ($r['active'] ? '<span class="pill ok">active</span>' : '<span class="pill bad">disabled</span>') . '</td>'
           . '<td class="r"><a class="btn small" href="?p=alias&amp;id=' . (int)$r['id'] . '">Edit</a> '
           . confirm_btn('alias_delete', ['id' => $r['id']], 'Delete', "Delete alias {$r['address']}?", 'small danger') . '</td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="4" class="empty">No aliases.</td></tr>';
    echo '</tbody></table></section>';
    if (!q('SELECT COUNT(*) FROM domain')->fetchColumn()) { foot(); return; }
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="alias_add"><h2>Add alias</h2>'
       . '<div class="grid2"><label>Address (leave the name empty for a catch-all)<span class="addr"><input name="local" placeholder="info">'
       . '<span>@</span><select name="domain">' . domain_options($fd ?: null) . '</select></span></label>'
       . '<label>Deliver to (one or more addresses, also external)<textarea name="goto" rows="2" required placeholder="you@example.com"></textarea></label></div>'
       . '<p><button class="primary">Add alias</button></p></form>';
    foot();
}

function page_alias(): void
{
    $r = q('SELECT * FROM alias WHERE id=?', [(int)($_GET['id'] ?? 0)])->fetch();
    if (!$r) { flash('Unknown alias.', 'err'); redirect('?p=aliases'); }
    head('Alias ' . $r['address']);
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="alias_update">'
       . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
       . '<label>Deliver to<textarea name="goto" rows="3" required>' . h(str_replace(',', "\n", $r['goto'])) . '</textarea></label>'
       . '<label class="check"><input type="checkbox" name="active" value="1"' . ($r['active'] ? ' checked' : '') . '> Active</label>'
       . '<p><button class="primary">Save</button> <a class="btn" href="?p=aliases&amp;d=' . urlencode($r['domain']) . '">Back</a></p></form>';
    foot();
}

function act_alias_add(): void
{
    $dom = get_domain(strtolower((string)$_POST['domain']));
    $back = '?p=aliases&d=' . urlencode($dom['domain']);
    $local = strtolower(trim((string)($_POST['local'] ?? '')));
    if ($local !== '' && !valid_local($local)) { flash('Invalid alias name.', 'err'); redirect($back); }
    $addr = $local === '' ? '@' . $dom['domain'] : "$local@{$dom['domain']}";
    if (q('SELECT 1 FROM mailbox WHERE username=?', [$addr])->fetchColumn()) { flash("$addr is a mailbox.", 'err'); redirect($back); }
    try {
        $goto = parse_goto((string)$_POST['goto']);
        q('INSERT INTO alias (address, goto, domain) VALUES (?,?,?)', [$addr, implode(',', $goto), $dom['domain']]);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err'); redirect($back);
    } catch (PDOException $e) {
        flash("$addr already exists.", 'err'); redirect($back);
    }
    audit('alias_add', $addr);
    flash("Alias $addr added.");
    redirect($back);
}

function act_alias_update(): void
{
    $r = q('SELECT * FROM alias WHERE id=?', [(int)$_POST['id']])->fetch();
    if (!$r) redirect('?p=aliases');
    try {
        $goto = parse_goto((string)$_POST['goto']);
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'err'); redirect('?p=alias&id=' . (int)$r['id']);
    }
    q('UPDATE alias SET goto=?, active=? WHERE id=?', [implode(',', $goto), empty($_POST['active']) ? 0 : 1, $r['id']]);
    audit('alias_update', $r['address']);
    flash('Saved.');
    redirect('?p=aliases&d=' . urlencode($r['domain']));
}

function act_alias_delete(): void
{
    $r = q('SELECT * FROM alias WHERE id=?', [(int)$_POST['id']])->fetch();
    if ($r) {
        q('DELETE FROM alias WHERE id=?', [$r['id']]);
        forward_cleanup($r['address']);
        audit('alias_delete', $r['address']);
        flash("Alias {$r['address']} deleted.");
    }
    redirect('?p=aliases' . ($r ? '&d=' . urlencode($r['domain']) : ''));
}

// =========================================================================
//  Settings, services, certificates, admins
// =========================================================================
function act_service_restart(): void
{
    [$rc, $out] = mailroomctl('restart', (string)$_POST['service']);
    audit('service_restart', (string)$_POST['service']);
    flash($rc === 0 ? 'Restarted ' . $_POST['service'] . '.' : "Restart failed: $out", $rc === 0 ? 'ok' : 'err');
    redirect('./');
}

function act_queue_flush(): void
{
    mailroomctl('queue-flush');
    flash('Queue flush requested.');
    redirect('./');
}

function cert_candidates(): array
{
    $names = [];
    foreach (q('SELECT domain FROM domain WHERE active=1 ORDER BY domain')->fetchAll(PDO::FETCH_COLUMN) as $d) {
        foreach (["autodiscover.$d", "autoconfig.$d"] as $n) {
            $ip = getenv('MAILROOM_NO_DNS') ? '' : gethostbyname($n);
            $names[$n] = $ip === server_ip();
        }
    }
    return $names;
}

function page_certificates(): void
{
    head('Certificates');
    [, $cert] = mailroomctl('cert-info');
    echo '<section class="card"><h2>Let\'s Encrypt on this server</h2><pre class="small">' . h($cert) . '</pre>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="cert_request">'
       . '<p class="hint">Requests a free Let\'s Encrypt certificate for <code>' . h(cfg('hostname')) . '</code> '
       . '(must point to ' . h(server_ip()) . '). Renewal is automatic. Optionally include the autodiscover/autoconfig '
       . 'names of your domains - only names that already resolve to this server can be selected.</p>'
       . '<label>Contact e-mail<input type="email" name="email" required value="' . h(cfg('le_email') ?: setting('le_email', '')) . '"></label>'
       . '<div class="names">';
    foreach (cert_candidates() as $n => $ok) {
        echo '<label class="check' . ($ok ? '' : ' muted') . '"><input type="checkbox" name="names[]" value="' . h($n) . '"'
           . ($ok ? ' checked' : ' disabled') . '> ' . h($n) . ($ok ? '' : ' (DNS not pointing here)') . '</label>';
    }
    echo '</div><p><button class="primary">Request / renew certificate</button></p></form></section>';

    certsync_card();
    foot();
}

function page_send_connectors(): void
{
    head('Send connectors');
    echo '<p class="hint">Like the send connectors of Exchange: connector 2 handles the domains you list, connector 1 everything else.</p>';
    page_relay_card();
    page_lan_card();
    foot();
}

function page_receive_connectors(): void
{
    head('Receive connectors');
    $relayOn = setting('inbound_enabled', '0') === '1';
    $rows = [
        ['Default (port 25)', 'Mail from other mail servers' . ($relayOn ? ' — on your setup only the cloud relay reaches Mailroom from outside' : ''), 'spam check, unknown recipients refused'],
        ['Client submission (587, STARTTLS)', 'Mail programs and phones sending mail', 'login required, may only send as own addresses'],
        ['Client submission (465, TLS)', 'Same, with TLS from the start', 'login required'],
    ];
    if ($relayOn) $rows[] = ['Cloud relay (' . h(setting('inbound_port', '2526')) . ')', 'Mail forwarded by your relay server', 'only from ' . h(setting('inbound_ips', ''))];
    echo '<section class="card"><h2>Receive connectors on Mailroom</h2><table><thead><tr><th>Connector</th><th>Accepts</th><th>Rules</th></tr></thead><tbody>';
    foreach ($rows as [$a, $b, $c]) echo '<tr><td><b>' . $a . '</b></td><td>' . $b . '</td><td class="hint">' . $c . '</td></tr>';
    echo '</tbody></table></section>';
    page_inbound_card();
    geo_card();
    foot();
}

function page_settings(): void
{
    head('General');

    $lan = preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', server_ip());
    echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="server_ip">'
       . '<h2>Server address</h2><p class="hint">The IP address used in the DNS records on the domain pages. '
       . ($lan ? '<span class="pill warn">internal address</span> Mail from the internet cannot reach this yet. '
               . 'When you forward the ports on your router, enter your public IP here and request a certificate above.'
               : 'This is your public address.')
       . '</p><div class="grid2"><label>IPv4 address<input name="ip" required value="' . h(server_ip()) . '"></label></div>'
       . '<p><button>Save address</button></p></form>';

    echo '<div class="cols"><form method="post" class="card">' . csrf_field() . '<input type="hidden" name="action" value="admin_password">'
       . '<h2>Change my password</h2>'
       . '<label>Current password<input type="password" name="old" required autocomplete="current-password"></label>'
       . '<label>New password<input type="password" name="pw" required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label>'
       . '<label>Repeat<input type="password" name="pw2" required autocomplete="new-password"></label>'
       . '<p><button class="primary">Change password</button></p></form>';

    echo '<section class="card"><h2>Administrators</h2><table><tbody>';
    foreach (q('SELECT * FROM admin ORDER BY username')->fetchAll() as $a) {
        try { $nk = (int)q('SELECT COUNT(*) FROM admin_remember WHERE admin_id=?', [$a['id']])->fetchColumn(); } catch (Throwable $e) { $nk = 0; }
        echo '<tr><td><b>' . h($a['username']) . '</b><div class="hint">last login ' . h($a['last_login'] ?? 'never')
           . ($nk ? " · kept signed in on $nk device" . ($nk > 1 ? 's' : '') . ' '
                  . confirm_btn('admin_forget', ['id' => $a['id']], 'sign out everywhere', "Sign {$a['username']} out on all remembered devices?", 'small') : '')
           . '</div></td><td class="r">'
           . ($a['username'] === $_SESSION['admin'] ? '<i>you</i>'
              : confirm_btn('admin_delete', ['id' => $a['id']], 'Remove', "Remove administrator {$a['username']}?", 'small danger'))
           . '</td></tr>';
    }
    echo '</tbody></table><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="admin_add">'
       . '<div class="grid2"><label>Username<input name="user" required pattern="[A-Za-z0-9._-]{3,64}"></label>'
       . '<label>Password<input type="password" name="pw" required minlength="' . MIN_PASSWORD . '" autocomplete="new-password"></label></div>'
       . '<p><button>Add administrator</button></p></form></section></div>';

    foot();
}

/** Logging: changes made in the admin panel + the server's mail log */
function page_logging(): void
{
    head('Logging');
    $relayOk = stats_relay_cfg()['HOST'] !== '';
    $tab = in_array($_GET['t'] ?? '', ['mail', 'relay'], true) ? $_GET['t'] : 'changes';
    echo '<div class="tabs"><a class="tab' . ($tab === 'changes' ? ' cur' : '') . '" href="?p=logging">Admin changes</a>'
       . '<a class="tab' . ($tab === 'mail' ? ' cur' : '') . '" href="?p=logging&amp;t=mail">Mail log</a>'
       . '<a class="tab' . ($tab === 'relay' ? ' cur' : '') . '" href="?p=logging&amp;t=relay">Relay mail log</a></div>';
    $isLog = $tab !== 'changes';
    $find = trim((string)($_GET['q'] ?? ''));
    echo '<form method="get" class="card logfind"><input type="hidden" name="p" value="logging">'
       . ($isLog ? '<input type="hidden" name="t" value="' . $tab . '">' : '')
       . '<div class="' . ($isLog ? 'grid4' : 'grid3') . '"><label>Search<input type="search" name="q" value="' . h($find) . '" placeholder="'
       . ($isLog ? 'address, queue ID, IP, status=deferred…' : 'action, administrator, mailbox…') . '"></label>'
       . ($isLog ? '<label>Lines<select name="n">' . select_opts(['200' => 'last 200', '500' => 'last 500', '1000' => 'last 1000', '3000' => 'last 3000'], (string)($_GET['n'] ?? '500')) . '</select></label>'
          . '<label>Show<select name="s">' . select_opts(['postfix' => 'Mail delivery only (no IMAP / logins)', 'all' => 'Everything (also IMAP, POP3, logins)'],
              (string)($_GET['s'] ?? 'postfix')) . '</select></label>' : '<div></div>')
       . '<div class="formbtn"><button>Show</button></div></div></form>';

    if ($tab === 'changes') {
        $rows = $find === ''
            ? q('SELECT * FROM audit_log ORDER BY id DESC LIMIT 300')->fetchAll()
            : q('SELECT * FROM audit_log WHERE action LIKE ? OR details LIKE ? OR admin LIKE ? ORDER BY id DESC LIMIT 300',
                ["%$find%", "%$find%", "%$find%"])->fetchAll();
        echo '<section class="card"><h2>Changes made in the admin panel</h2><table class="small changes"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead><tbody>';
        foreach ($rows as $l) {
            echo '<tr><td class="nowrap">' . h($l['ts']) . '</td><td class="nowrap">' . h($l['admin']) . '</td>'
               . '<td class="nowrap"><code>' . h($l['action']) . '</code></td><td>' . h($l['details']) . '</td></tr>';
        }
        if (!$rows) echo '<tr><td colspan="4" class="empty">Nothing found.</td></tr>';
        echo '</tbody></table><p class="hint">The newest 300' . ($find !== '' ? ' matching' : '') . ' entries.</p></section>';
    } else {
        $n = (int)($_GET['n'] ?? 500);
        if (!in_array($n, [200, 500, 1000, 3000], true)) $n = 500;
        $s_all = ($_GET['s'] ?? 'postfix') === 'all';
        if ($tab === 'relay' && !$relayOk) {
            echo '<section class="card"><p>The relay is not connected yet. Set it up on the <a href="?p=stats#relaystats">Statistics</a> page '
               . '(steps 1–3); the same restricted key is used to read the relay\'s mail log.</p></section>';
            foot();
            return;
        }
        [$rc, $out] = mailroomctl($tab === 'relay' ? 'relay-log' : 'mail-log', (string)min(3000, $s_all ? $n : $n * 4));   // read more when IMAP lines are filtered out
        if ($tab === 'relay' && $rc === 0 && str_starts_with(ltrim($out), '{')) {
            $rc = 1; $out = 'The relay still has the old statistics script: paste the block from step 1 on the Statistics page again on the relay.';
        }
        $lines = $rc === 0 ? preg_split('/\R/', rtrim($out)) : [];
        $all = ($_GET['s'] ?? 'postfix') === 'all';
        // default: hide Dovecot's IMAP/POP3 sessions and logins, keep everything about delivering mail
        if (!$all) $lines = array_values(array_filter($lines, fn($l) => !preg_match('/\bdovecot(\[\d+\])?: (imap|pop3|imap-login|pop3-login|auth|auth-worker|managesieve|managesieve-login|doveadm)\b/', $l)));
        if ($find !== '') $lines = array_values(array_filter($lines, fn($l) => stripos($l, $find) !== false));
        if (!$all) $lines = array_slice($lines, -$n);
        $lines = array_reverse($lines);
        echo '<section class="card"><h2>' . ($tab === 'relay' ? 'Relay mail log <span class="hint">' . h(cloud_cfg()['host'] ?: 'relay')
           . ':/var/log/mail.log, newest first</span>' : 'Mail log <span class="hint">/var/log/mail.log, newest first</span>') . '</h2>';
        if ($rc !== 0) echo '<p class="hint">' . h($out) . '</p>';
        echo '<pre class="maillog">';
        foreach ($lines as $l) {
            $cls = preg_match('/status=sent|: delivered|saved mail to/', $l) ? 'ok'
                 : (preg_match('/status=bounced|reject:|error|fatal|panic/i', $l) ? 'bad'
                 : (preg_match('/status=deferred|warning/i', $l) ? 'warn' : ''));
            echo '<span' . ($cls ? ' class="' . $cls . '"' : '') . '>' . h($l) . "</span>\n";
        }
        if (!$lines) echo 'Nothing found.';
        echo '</pre><p class="hint">' . count($lines) . ' lines' . ($find !== '' ? ' containing "' . h($find) . '"' : '')
           . '. Green: delivered · orange: retried later or a warning · red: refused, bounced or an error.</p></section>';
    }
    foot();
}

function act_cert_request(): void
{
    $email = trim((string)$_POST['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('Invalid e-mail.', 'err'); redirect('?p=certificates'); }
    set_setting('le_email', $email);
    $allowed = array_keys(array_filter(cert_candidates()));
    $names = array_values(array_intersect((array)($_POST['names'] ?? []), $allowed));
    [$rc, $out] = mailroomctl('cert-request', $email, ...$names);
    audit('cert_request', implode(' ', $names));
    flash($rc === 0 ? 'Certificate installed.' : "Certificate request failed:\n$out", $rc === 0 ? 'ok' : 'err');
    redirect('?p=certificates');
}

function page_relay_card(): void
{
    $on   = setting('relay_enabled', '0') === '1';
    $host = setting('relay_host', '');
    $port = setting('relay_port', '587');
    $sec  = setting('relay_tls', 'starttls');
    $user = setting('relay_user', '');
    $opt = function (string $v, string $label) use ($sec): string {
        return '<option value="' . h($v) . '"' . ($sec === $v ? ' selected' : '') . '>' . h($label) . '</option>';
    };
    echo '<section class="card" id="relay"><h2>Send connector 1: all outgoing mail</h2>'
       . '<p>' . ($on ? '<span class="pill ok">smarthost</span> All outgoing mail is sent through <code>' . h("$host:$port") . '</code>.'
                      : '<span class="pill">direct</span> Outgoing mail is delivered directly to the recipients\' servers.')
       . (setting('lan_enabled', '0') === '1' ? ' Except mail for <b>' . h(str_replace(' ', ', ', setting('lan_domains', ''))) . '</b>, which uses send connector 2 below.' : '') . '</p>'
       . '<p class="hint">This connector has no domain list: like an Exchange connector with address space <code>*</code>, it '
       . 'handles every destination that send connector 2 does not. Choose the domains for your LAN server in send connector 2.</p>'
       . '<p class="hint">Use a smarthost when your internet connection blocks port 25 or your IP has no good reputation '
       . '(e.g. your provider\'s mail relay or a relay service). Also add the smarthost to the SPF record of your domains, '
       . 'as your provider describes (often <code>include:…</code>).</p>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="relay_save"><div class="grid3">'
       . '<label>Smarthost address<input name="host" required placeholder="relay.example.net" value="' . h($host) . '"></label>'
       . '<label>Port<input type="number" name="port" min="1" max="65535" required value="' . h($port) . '"></label>'
       . '<label>Security<select name="tls">' . $opt('starttls', 'STARTTLS (usually port 587)') . $opt('tls', 'SSL/TLS (usually port 465)')
       . $opt('none', 'None (port 25, only if required)') . '</select></label>'
       . '<label>User name (empty = no login)<input name="user" autocomplete="off" value="' . h($user) . '"></label>'
       . '<label>Password' . ($user !== '' ? ' (empty = keep current)' : '') . '<input type="password" name="pw" autocomplete="new-password"></label>'
       . '</div><p><button class="primary">Save smarthost</button></p></form>';
    if ($on) {
        echo confirm_btn('relay_off', [], 'Stop using the smarthost', 'Deliver outgoing mail directly again?', 'small danger');
    }
    echo '<form method="post" class="test-mail">' . csrf_field() . '<input type="hidden" name="action" value="relay_test">'
       . '<div class="grid2"><label>Send a test e-mail to<input type="email" name="to" required placeholder="you@gmail.com"></label></div>'
       . '<p><button>Send test e-mail</button></p></form></section>';
}

function page_inbound_card(): void
{
    $on    = setting('inbound_enabled', '0') === '1';
    $port  = setting('inbound_port', '2525');
    $ips   = setting('inbound_ips', '');
    $rhost = setting('inbound_host', '');
    echo '<section class="card" id="inbound"><h2>Incoming mail via a relay server (receive connector)</h2>'
       . '<p>' . ($on ? '<span class="pill ok">relay</span> Accepting mail on port <code>' . h($port) . '</code> from <code>' . h(str_replace(',', ', ', $ips)) . '</code> only.'
                      : '<span class="pill">direct</span> Mail is received on port 25.') . '</p>'
       . '<p class="hint">For when port 25 cannot reach this server: your own relay server receives the mail for your domains '
       . '(its host name is your MX record) and forwards it to this port. Only the relay\'s IP address is allowed in, both in the '
       . 'firewall and in Postfix. Forward this port on your router to this server.</p>'
       . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="inbound_save"><div class="grid3">'
       . '<label>Listen on port<input type="number" name="port" min="1024" max="65535" required value="' . h($port) . '"></label>'
       . '<label>Relay server public IP (several: comma separated)<input name="ips" required placeholder="203.0.113.25" value="' . h($ips) . '"></label>'
       . '<label>Relay server host name (as in its Received: header)<input name="host" placeholder="relay.example.net" value="' . h($rhost) . '"></label>'
       . '</div><p class="hint">The host name lets the spam filter check the original sender instead of your relay. '
       . 'It is the relay\'s own name (Postfix <code>myhostname</code>) and also the host name for your MX record.</p>'
       . '<p><button class="primary">Save receive connector</button></p></form>';
    if ($on) {
        echo confirm_btn('inbound_off', [], 'Stop receiving through the relay', 'Close port ' . $port . ' for the relay server?', 'small danger');
    }
    echo '</section>';
}

function act_inbound_save(): void
{
    $back = '?p=settings#inbound';
    $port = (int)($_POST['port'] ?? 0);
    $host = strtolower(trim((string)($_POST['host'] ?? '')));
    $ips = [];
    foreach (preg_split('/[\s,;]+/', (string)($_POST['ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $ip) {
        $addr = explode('/', $ip)[0];
        if (!filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || (strpos($ip, '/') !== false && !preg_match('#/(\d|[12]\d|3[0-2])$#', $ip))) {
            flash("Invalid IP address: $ip", 'err'); redirect($back);
        }
        $ips[$ip] = true;
    }
    $ips = array_keys($ips);
    if ($port < 1024 || $port > 65535) { flash('Use a port between 1024 and 65535.', 'err'); redirect($back); }
    if (!$ips || count($ips) > 10) { flash('Enter 1 to 10 relay IP addresses.', 'err'); redirect($back); }
    if ($host !== '' && !valid_domain($host)) { flash('Invalid relay host name.', 'err'); redirect($back); }
    $args = ['inbound-set', (string)$port, implode(',', $ips)];
    if ($host !== '') $args[] = $host;
    [$rc, $out] = mailroomctl(...$args);
    if ($rc !== 0) { flash("Saving the receive connector failed: $out", 'err'); redirect($back); }
    set_setting('inbound_enabled', '1');
    set_setting('inbound_port', (string)$port);
    set_setting('inbound_ips', implode(',', $ips));
    set_setting('inbound_host', $host);
    audit('inbound_set', "port $port from " . implode(',', $ips) . ($host !== '' ? " host=$host" : ''));
    flash("Receiving mail on port $port from " . implode(', ', $ips) . '. Forward this port on your router to this server.');
    redirect($back);
}

function act_inbound_off(): void
{
    [$rc, $out] = mailroomctl('inbound-off');
    if ($rc !== 0) { flash("Failed: $out", 'err'); redirect('?p=settings#inbound'); }
    set_setting('inbound_enabled', '0');
    audit('inbound_off');
    flash('The relay port is closed.');
    redirect('?p=settings#inbound');
}

function act_relay_save(): void
{
    $host = strtolower(trim((string)($_POST['host'] ?? '')));
    $port = (int)($_POST['port'] ?? 0);
    $tls  = (string)($_POST['tls'] ?? 'starttls');
    $user = trim((string)($_POST['user'] ?? ''));
    $pw   = (string)($_POST['pw'] ?? '');
    $back = '?p=settings#relay';
    if (!valid_domain($host) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { flash('Invalid smarthost address.', 'err'); redirect($back); }
    if ($port < 1 || $port > 65535) { flash('Invalid port.', 'err'); redirect($back); }
    if (!in_array($tls, ['starttls', 'tls', 'none'], true)) { flash('Invalid security setting.', 'err'); redirect($back); }
    if ($user !== '' && !preg_match('/^[^\s:]{1,255}$/', $user)) { flash('The user name cannot contain spaces or ":".', 'err'); redirect($back); }
    if (preg_match('/[\r\n]/', $pw)) { flash('Invalid password.', 'err'); redirect($back); }
    if ($user !== '' && $pw === '' && $user !== setting('relay_user', '')) { flash('Enter the password for this user.', 'err'); redirect($back); }
    $args = ['relay-set', $host, (string)$port, $tls];
    if ($user !== '') $args[] = $user;
    [$rc, $out] = mailroomctl_input($pw, ...$args);
    if ($rc !== 0) { flash("Saving the smarthost failed: $out", 'err'); redirect($back); }
    set_setting('relay_enabled', '1');
    set_setting('relay_host', $host);
    set_setting('relay_port', (string)$port);
    set_setting('relay_tls', $tls);
    set_setting('relay_user', $user);
    audit('relay_set', "$host:$port $tls" . ($user !== '' ? " user=$user" : ''));
    flash("Outgoing mail now goes through $host:$port. Send a test e-mail to check it.");
    redirect($back);
}

function act_relay_off(): void
{
    [$rc, $out] = mailroomctl('relay-off');
    if ($rc !== 0) { flash("Failed: $out", 'err'); redirect('?p=settings#relay'); }
    set_setting('relay_enabled', '0');
    audit('relay_off');
    flash('Outgoing mail is delivered directly again.');
    redirect('?p=settings#relay');
}

function act_relay_test(): void
{
    $to = trim((string)($_POST['to'] ?? ''));
    $back = '?p=settings#' . (($_POST['back'] ?? '') === 'lan' ? 'lan' : 'relay');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { flash('Invalid e-mail address.', 'err'); redirect($back); }
    [$rc, $out] = mailroomctl('test-mail', $to);
    audit('test_mail', $to);
    flash(($rc === 0 ? "Test e-mail to $to was accepted.\n" : "Test e-mail to $to was NOT delivered:\n") . $out, $rc === 0 ? 'ok' : 'err');
    redirect($back);
}

function act_server_ip(): void
{
    $ip = trim((string)$_POST['ip']);
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { flash('Invalid IPv4 address.', 'err'); redirect('?p=settings'); }
    set_setting('server_ip', $ip);
    audit('server_ip', $ip);
    flash("Server address set to $ip. Update the A record of " . cfg('hostname') . ' to match.');
    redirect('?p=settings');
}

function act_admin_add(): void
{
    $u = trim((string)$_POST['user']);
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $u)) { flash('Invalid username.', 'err'); redirect('?p=settings'); }
    if (strlen((string)$_POST['pw']) < MIN_PASSWORD) { flash('Password too short.', 'err'); redirect('?p=settings'); }
    try {
        q('INSERT INTO admin (username, password) VALUES (?,?)', [$u, password_hash((string)$_POST['pw'], PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        flash('That username exists.', 'err'); redirect('?p=settings');
    }
    audit('admin_add', $u);
    flash("Administrator $u added.");
    redirect('?p=settings');
}

function act_admin_password(): void
{
    $a = q('SELECT * FROM admin WHERE username=?', [$_SESSION['admin']])->fetch();
    if (!$a || !password_verify((string)$_POST['old'], $a['password'])) { flash('Current password is wrong.', 'err'); redirect('?p=settings'); }
    if ($e = password_problem((string)$_POST['pw'], (string)$_POST['pw2'])) { flash($e, 'err'); redirect('?p=settings'); }
    q('UPDATE admin SET password=? WHERE id=?', [password_hash((string)$_POST['pw'], PASSWORD_DEFAULT), $a['id']]);
    try { q('DELETE FROM admin_remember WHERE admin_id=?', [$a['id']]); } catch (Throwable $e) {}   // new password: sign out remembered browsers
    audit('admin_password', $a['username']);
    flash('Password changed.');
    redirect('?p=settings');
}

function act_admin_forget(): void
{
    $id = (int)($_POST['id'] ?? 0);
    q('DELETE FROM admin_remember WHERE admin_id=?', [$id]);
    audit('admin_forget', (string)$id);
    flash('Signed out on all remembered devices.');
    redirect('?p=settings');
}

function act_admin_delete(): void
{
    $a = q('SELECT * FROM admin WHERE id=?', [(int)$_POST['id']])->fetch();
    if ($a && $a['username'] !== $_SESSION['admin']) {
        q('DELETE FROM admin WHERE id=?', [$a['id']]);
        audit('admin_delete', $a['username']);
        flash("Administrator {$a['username']} removed.");
    }
    redirect('?p=settings');
}
