<?php
// Shared helpers for the Mailroom setup/admin panel.
declare(strict_types=1);

const RE_DOMAIN = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
const RE_LOCAL  = '/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/';
const MIN_PASSWORD = 10;

function cfg(?string $key = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $file = getenv('MAILROOM_CONFIG') ?: '/etc/mailroom/config.php';
        $cfg = require $file;
    }
    return $key === null ? $cfg : ($cfg[$key] ?? null);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(cfg('db_dsn'), cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ---------------------------------------------------- keep me signed in ---
// Cookie "selector:secret". Only a hash of the secret is stored; every use replaces
// the secret, and a wrong secret for a known selector signs out all browsers of that admin.
const REMEMBER_COOKIE = 'MAILADMIN_KEEP';
const REMEMBER_DAYS   = 30;

function remember_cookie(string $value, int $expires): void
{
    setcookie(REMEMBER_COOKIE, $value, [
        'expires' => $expires, 'path' => '/admin/', 'httponly' => true, 'samesite' => 'Strict',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}

function remember_issue(int $adminId): void
{
    $sel = bin2hex(random_bytes(12));
    $sec = bin2hex(random_bytes(32));
    $exp = time() + REMEMBER_DAYS * 86400;
    q('INSERT INTO admin_remember (selector, token_hash, admin_id, expires, user_agent) VALUES (?,?,?,?,?)',
      [$sel, hash('sha256', $sec), $adminId, date('Y-m-d H:i:s', $exp), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    remember_cookie("$sel:$sec", $exp);
}

/** Signs in from the "keep me signed in" cookie; true when it worked */
function remember_login(): bool
{
    $c = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $c, $m)) return false;
    try {
        $row = q('SELECT r.*, a.username FROM admin_remember r JOIN admin a ON a.id=r.admin_id WHERE r.selector=?', [$m[1]])->fetch();
    } catch (Throwable $e) {
        return false;                       // table not there yet (update.sh not run)
    }
    if (!$row || strtotime($row['expires']) < time()) {
        if ($row) q('DELETE FROM admin_remember WHERE selector=?', [$m[1]]);
        remember_cookie('', time() - 3600);
        return false;
    }
    if (!hash_equals($row['token_hash'], hash('sha256', $m[2]))) {
        // a copied, already used cookie: sign out every remembered browser of this admin
        q('DELETE FROM admin_remember WHERE admin_id=?', [$row['admin_id']]);
        remember_cookie('', time() - 3600);
        error_log('mailadmin: reused keep-signed-in cookie for ' . $row['username'] . ' from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        return false;
    }
    q('DELETE FROM admin_remember WHERE selector=?', [$m[1]]);
    remember_issue((int)$row['admin_id']);
    session_regenerate_id(true);
    $_SESSION['admin'] = $row['username'];
    $_SESSION['seen'] = time();
    return true;
}

/** Sign-out: forget this browser */
function remember_forget(): void
{
    $c = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if (preg_match('/^([a-f0-9]{24}):/', $c, $m)) {
        try { q('DELETE FROM admin_remember WHERE selector=?', [$m[1]]); } catch (Throwable $e) {}
    }
    remember_cookie('', time() - 3600);
}

function start_session(): void
{
    session_name('MAILADMIN');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/admin/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Strict',
    ]);
    session_start();
    if (!empty($_SESSION['admin']) && (time() - ($_SESSION['seen'] ?? 0)) > 3600) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid form token - reload the page and try again.');
    }
}

function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $to): void
{
    // the old Settings sections now have their own pages
    if (preg_match('/^\?p=settings#(relay|lan|inbound|certsync|geo)$/', $to, $m)) {
        $to = ['relay' => '?p=sendconn#relay', 'lan' => '?p=sendconn#lan', 'inbound' => '?p=recvconn#inbound',
               'certsync' => '?p=certificates#certsync', 'geo' => '?p=recvconn#geo'][$m[1]];
    }
    header('Location: ' . $to);
    exit;
}

function audit(string $action, string $details = ''): void
{
    q('INSERT INTO audit_log (admin, action, details) VALUES (?,?,?)',
      [$_SESSION['admin'] ?? 'setup', $action, $details]);
}

function admin_count(): int
{
    return (int)q('SELECT COUNT(*) FROM admin')->fetchColumn();
}

/** {SHA512-CRYPT} hash understood by Dovecot and SOGo */
function mail_hash(string $password): string
{
    $chars = './ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $salt = '';
    for ($i = 0; $i < 16; $i++) {
        $salt .= $chars[random_int(0, 63)];
    }
    return '{SHA512-CRYPT}' . crypt($password, '$6$' . $salt . '$');
}

function password_problem(string $pw, string $pw2): ?string
{
    if ($pw !== $pw2) return 'The two passwords do not match.';
    if (strlen($pw) < MIN_PASSWORD) return 'Password must have at least ' . MIN_PASSWORD . ' characters.';
    return null;
}

function valid_domain(string $d): bool { return (bool)preg_match(RE_DOMAIN, $d); }
function valid_local(string $l): bool { return (bool)preg_match(RE_LOCAL, $l) && strpos($l, '..') === false; }

function split_email(string $email): ?array
{
    $email = strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false) return null;
    $l = substr($email, 0, $at);
    $d = substr($email, $at + 1);
    return [$l, $d];
}

/** Run the privileged helper through sudo. Returns [exitcode, output]. */
function mailroomctl(string ...$args): array
{
    return mailroomctl_input('', ...$args);
}

/** Same as mailroomctl(), sending $input on stdin (used for secrets, so they never appear in ps) */
function mailroomctl_input(string $input, string ...$args): array
{
    if (getenv('MAILROOM_FAKE_CTL')) {
        return [0, "fake mailroomctl " . implode(' ', $args)];
    }
    $cmd = array_merge(['/usr/bin/sudo', '-n', cfg('mailroomctl')], $args);
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [1, 'could not run mailroomctl'];
    fwrite($pipes[0], $input === '' ? "\n" : $input . "\n");
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), trim($out)];
}

function fmt_bytes(int $b): string
{
    if ($b <= 0) return 'unlimited';
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = (int)floor(log($b, 1024));
    return round($b / (1024 ** $i), 1) . ' ' . $u[$i];
}

/** Address published in DNS: set in the panel, else the installer's value */
function server_ip(): string
{
    try {
        $v = setting('server_ip');
    } catch (Throwable $e) {
        $v = null;
    }
    return $v ?: (string)cfg('public_ip');
}

function setting(string $name, ?string $default = null): ?string
{
    $v = q('SELECT value FROM settings WHERE name=?', [$name])->fetchColumn();
    return $v === false ? $default : $v;
}

function set_setting(string $name, string $value): void
{
    q('INSERT INTO settings (name, value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)', [$name, $value]);
}

/** DNS records a domain needs, with a live check of what is published now. */
function dns_records(string $domain, string $selector, string $dmarcPolicy = 'quarantine', string $dmarcAlign = 's'): array
{
    $host = cfg('hostname');
    $ip = server_ip();
    [, $dkim] = mailroomctl('dkim-show', $domain, $selector);
    $dkim = ($dkim === '' || $dkim === 'NONE' || str_starts_with($dkim, 'fake')) ? null : $dkim;

    // With a receive/send relay, MX and SPF point to the relay server
    $mx = $host;
    $mxNote = 'Where mail for the domain is delivered';
    try {
        if (setting('inbound_enabled', '0') === '1' && setting('inbound_host', '') !== '') {
            $mx = setting('inbound_host');
            $mxNote = 'Mail is delivered to your relay server, which forwards it here';
        }
        $spf = "v=spf1 mx a:$host -all";
        if (setting('relay_enabled', '0') === '1' && setting('relay_host', '') !== '') {
            $r = setting('relay_host');
            $spf = 'v=spf1 ' . (filter_var($r, FILTER_VALIDATE_IP) ? "ip4:$r" : "a:$r") . ' mx -all';
        }
    } catch (Throwable $e) {
        $spf = "v=spf1 mx a:$host -all";
    }
    $rows = [
        ['A',   $host, $ip, 'Your mail server (only once, for the host name)'],
        ['MX',  $domain, "10 $mx.", $mxNote],
        ['TXT', $domain, $spf, 'SPF: which servers may send for the domain'],
        ['TXT', "$selector._domainkey.$domain", $dkim ?? '(generate the DKIM key first)', 'DKIM public key'],
        ['TXT', "_dmarc.$domain", dmarc_record($domain, $dmarcPolicy, $dmarcAlign), 'DMARC policy'],
        ['CNAME', "autodiscover.$domain", "$host.", 'ActiveSync / Outlook autodiscover'],
        ['SRV', "_autodiscover._tcp.$domain", "0 1 443 $host.", 'Autodiscover (SRV variant)'],
        ['CNAME', "autoconfig.$domain", "$host.", 'Thunderbird autoconfig'],
        ['SRV', "_imaps._tcp.$domain", "0 1 993 $host.", 'IMAP over TLS'],
        ['SRV', "_submissions._tcp.$domain", "0 1 465 $host.", 'SMTP submission over TLS'],
    ];
    $out = [];
    foreach ($rows as [$type, $name, $value, $note]) {
        $st = dns_check($type, $name, $value);
        $out[] = ['type' => $type, 'name' => $name, 'value' => $value, 'note' => $note, 'status' => $st, 'found' => dns_found()];
    }
    return $out;
}

/** DNS server for the checks: '' = this server's own (local) DNS, otherwise an IP such as 1.1.1.1 */
function dns_server(?string $set = null): string
{
    static $srv = '';
    if ($set !== null) $srv = filter_var($set, FILTER_VALIDATE_IP) ? $set : '';
    return $srv;
}

/** Records as [[value-as-text], ...] from the local resolver or, with dns_server(), from that server (dig) */
function dns_lookup(string $type, string $name): array
{
    $srv = dns_server();
    if ($srv !== '') {
        if (!function_exists('shell_exec')) return [];
        $out = (string)@shell_exec('dig +short +time=3 +tries=1 ' . escapeshellarg('@' . $srv) . ' ' . escapeshellarg($type) . ' '
                                   . escapeshellarg($name) . ' 2>/dev/null');
        $res = [];
        foreach (preg_split('/\R/', trim($out)) as $l) {
            if ($l === '' || $l[0] === ';') continue;
            if ($type === 'TXT') $l = preg_replace('/^"|"$/', '', str_replace('" "', '', $l));
            // dig +short for CNAME/MX/SRV can also list the chain; keep lines that look like this record type
            if ($type === 'MX' && !preg_match('/^\d+ \S+$/', $l)) continue;
            if ($type === 'SRV' && !preg_match('/^\d+ \d+ \d+ \S+$/', $l)) continue;
            if ($type === 'A' && !filter_var($l, FILTER_VALIDATE_IP)) continue;
            $res[] = $l;
        }
        return $res;
    }
    $map = ['A' => DNS_A, 'MX' => DNS_MX, 'TXT' => DNS_TXT, 'CNAME' => DNS_CNAME, 'SRV' => DNS_SRV];
    $res = [];
    foreach (@dns_get_record($name, $map[$type]) ?: [] as $r) {
        switch ($type) {
            case 'A':     $res[] = $r['ip']; break;
            case 'MX':    $res[] = $r['pri'] . ' ' . $r['target']; break;
            case 'TXT':   $res[] = $r['txt']; break;
            case 'CNAME': $res[] = $r['target']; break;
            case 'SRV':   $res[] = "{$r['pri']} {$r['weight']} {$r['port']} {$r['target']}"; break;
        }
    }
    return $res;
}

/** What was found in DNS for the last dns_check() call (shown when it is not "ok") */
function dns_found(?array $set = null): array
{
    static $f = [];
    if ($set !== null) $f = $set;
    return $f;
}

function dns_check(string $type, string $name, string $expected): string
{
    dns_found([]);
    if (getenv('MAILROOM_NO_DNS')) return 'unknown';
    $recs = dns_lookup($type, $name);
    if (!$recs) {
        // a CNAME may also be published as an A record pointing to the server
        if ($type === 'CNAME') {
            $a = dns_lookup('A', $name);
            if ($a) { dns_found(array_map(fn($x) => "A $x", $a)); return in_array(server_ip(), $a, true) ? 'ok' : 'different'; }
        }
        return 'missing';
    }
    $norm = fn($s) => rtrim(strtolower(preg_replace('/\s+/', ' ', trim($s))), '.');
    $seen = [];
    foreach ($recs as $got) {
        if ($type === 'TXT') {
            // compare records of the same kind (v=spf1 / v=DKIM1 / v=DMARC1)
            $kind = strtolower((string)preg_replace('/[\s;].*$/s', '', $expected));
            if (!str_starts_with(strtolower(ltrim($got)), $kind)) continue;
            $seen[] = $got;
            $squash = fn($s) => strtolower((string)preg_replace('/\s+/', '', $s));
            if ($squash($got) === $squash($expected)) return 'ok';
            continue;
        }
        $seen[] = $got;
        if ($type === 'MX' || $type === 'SRV') {
            // only the target matters
            $t = explode(' ', $norm($got));
            $e = explode(' ', $norm($expected));
            if (end($t) === end($e)) return 'ok';
            continue;
        }
        if ($norm($got) === $norm($expected)) return 'ok';
    }
    dns_found($seen ?: $recs);
    return $seen ? 'different' : 'missing';
}

/** "Check with: Local DNS | Internet" buttons; the choice is the ?dns= parameter */
function dns_toggle(string $base): string
{
    $pub = dns_server() !== '';
    return '<p class="dnstoggle">Check with: '
        . '<a class="btn small' . (!$pub ? ' primary' : '') . '" href="' . $base . '">Local DNS</a> '
        . '<a class="btn small' . ($pub ? ' primary' : '') . '" href="' . $base . '&amp;dns=public">Internet DNS (1.1.1.1)</a>'
        . ' <span class="hint">' . ($pub ? 'What the rest of the world sees.' : 'What this server and your network see.') . '</span></p>';
}

/** Suggested DMARC record for a domain (policy and alignment chosen in the domain's settings) */
function dmarc_record(string $domain, string $policy = 'quarantine', string $align = 's'): string
{
    $policy = in_array($policy, ['none', 'quarantine', 'reject'], true) ? $policy : 'quarantine';
    $align = $align === 'r' ? 'r' : 's';
    return "v=DMARC1; p=$policy; rua=mailto:postmaster@$domain; adkim=$align; aspf=$align";
}
