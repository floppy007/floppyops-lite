<?php
// ╔══════════════════════════════════════════════════════════════════╗
// ║                    FloppyOps Lite  -  index.php                   ║
// ║  Server Management Panel für Proxmox VE                       ║
// ║                                                                ║
// ║  Aufbau:                                                       ║
// ║    1. PHP Konfiguration & Authentifizierung  (hier)            ║
// ║    2. API Handler Module                     (api/*.php)       ║
// ║    3. API Router (Dispatch)                  (hier)            ║
// ║    4. HTML Struktur + CSS Styling            (hier)            ║
// ║    5. JavaScript Module                      (js/*.js)         ║
// ╚══════════════════════════════════════════════════════════════════╝

define('APP_VERSION', '1.6.1');
require_once __DIR__ . '/config.php';
// Harden session cookie before the session is started: HttpOnly blocks JS access,
// Secure pins the cookie to TLS connections (the panel is reachable on :8443 with
// the PVE cert even when the admin didn't set up Let's Encrypt), SameSite=Strict
// blocks cross-site cookie attachment as defense in depth alongside CSRF tokens.
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();
require_once __DIR__ . '/lang.php';

// ╔══════════════════════════════════════════════════════════════════╗
// ║              AUTHENTIFIZIERUNG (PVE / PAM / Auto)               ║
// ╚══════════════════════════════════════════════════════════════════╝
$authMethod = defined('AUTH_METHOD') ? AUTH_METHOD : 'auto'; // auto, pve, pam, local
$loginError = '';

function authenticatePamUser(string $user, string $pass): array {
    // Another realm is another user, not the Linux user of the same name
    if (str_ends_with($user, '@pam')) $user = substr($user, 0, -4);
    if (str_contains($user, '@')) {
        return ['ok' => false, 'error' => 'Linux-Authentifizierung fehlgeschlagen'];
    }

    if (!preg_match('/^[a-zA-Z0-9_.@-]{1,64}$/', $user)) {
        return ['ok' => false, 'error' => 'Linux-Authentifizierung fehlgeschlagen'];
    }

    $helper = '/usr/local/libexec/floppyops-lite/pam_auth.py';
    if (!is_file($helper) || !is_executable($helper)) {
        return ['ok' => false, 'error' => 'PAM-Authentifizierung ist nicht eingerichtet'];
    }

    $sudo = null;
    foreach (['/usr/bin/sudo', '/bin/sudo'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            $sudo = $candidate;
            break;
        }
    }
    if ($sudo === null) {
        return ['ok' => false, 'error' => 'PAM-Authentifizierung ist nicht freigeschaltet (sudo fehlt)'];
    }

    $cmd = [$sudo, '-n', $helper, '--user', $user];
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'PAM-Authentifizierung konnte nicht gestartet werden'];
    }

    fwrite($pipes[0], $pass . "\n");
    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    $data = json_decode($stdout ?: '', true);
    if ($exitCode === 0 && is_array($data) && !empty($data['ok'])) {
        // An older helper does not report this: ask PVE then.
        return ['ok' => true, 'user' => $user, 'method' => 'pam', 'tfa' => (bool)($data['tfa'] ?? true)];
    }

    if (is_array($data) && !empty($data['error'])) {
        // Don't echo PAM's reason text: "User not known" vs. "Authentication
        // failure" would let a visitor enumerate local accounts.
        error_log('FloppyOps Lite PAM auth failed: ' . (string)$data['error']);
        return ['ok' => false, 'error' => 'Linux-Authentifizierung fehlgeschlagen'];
    }

    if (str_contains(strtolower($stderr), 'sudo')) {
        return ['ok' => false, 'error' => 'PAM-Authentifizierung ist nicht freigeschaltet'];
    }

    return ['ok' => false, 'error' => 'Linux-Authentifizierung fehlgeschlagen'];
}

function findExecutable(array $candidates): ?string {
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function buildShellCommand(array $argv, string $suffix = ''): string {
    $command = implode(' ', array_map('escapeshellarg', $argv));
    if ($suffix !== '') {
        $command .= ' ' . ltrim($suffix);
    }

    return $command;
}

function buildSudoCommand(array $argv, string $suffix = ''): ?string {
    $sudo = findExecutable(['/usr/bin/sudo', '/bin/sudo']);
    if ($sudo === null) {
        return null;
    }

    return buildShellCommand(array_merge([$sudo, '-n'], $argv), $suffix);
}

// Everything the panel does as root goes through this one root-owned helper
// (helpers/root-helper.py, installed by update.sh/setup.sh). It checks every
// argument itself and builds all paths; sudo allows nothing else.
const ROOT_HELPER = '/usr/local/libexec/floppyops-lite/root-helper';

function rootHelperArgv(string $verb, array $args = []): ?array {
    $sudo = findExecutable(['/usr/bin/sudo', '/bin/sudo']);
    if ($sudo === null) return null;
    return array_merge([$sudo, '-n', ROOT_HELPER, $verb], array_map('strval', array_values($args)));
}

/**
 * Run a root-helper verb without a shell. Content goes via stdin.
 * Returns ['ok' => exit code 0, 'code' => int, 'out' => stdout, 'err' => stderr].
 */
function runRootHelper(string $verb, array $args = [], ?string $stdin = null): array {
    $cmd = rootHelperArgv($verb, $args);
    if ($cmd === null) {
        return ['ok' => false, 'code' => 127, 'out' => '', 'err' => 'sudo fehlt'];
    }
    if (!is_file(ROOT_HELPER)) {
        // Update from v1.5.x through the panel button: the old updater ran as
        // www-data and could not install the helper. One root run finishes it.
        return ['ok' => false, 'code' => 127, 'out' => '',
            'err' => 'Root-Helper fehlt (' . ROOT_HELPER . '). Update bitte einmal als root abschließen: bash ' . __DIR__ . '/update.sh'];
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/');
    if (!is_resource($proc)) {
        return ['ok' => false, 'code' => 127, 'out' => '', 'err' => 'root-helper konnte nicht gestartet werden'];
    }
    $in = (string)$stdin;
    if ($in === '') {
        fclose($pipes[0]);
        $pipes[0] = null;
    } else {
        stream_set_blocking($pipes[0], false);
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $open = [1 => true, 2 => true];
    while ($open || $pipes[0] !== null) {
        $read = [];
        foreach ($open as $i => $_) $read[] = $pipes[$i];
        $write = $pipes[0] !== null ? [$pipes[0]] : [];
        $except = null;
        if (@stream_select($read, $write, $except, 5) === false) break;
        if ($write) {
            $n = @fwrite($pipes[0], $in);
            if ($n === false) $n = strlen($in);
            $in = (string)substr($in, $n);
            if ($in === '') {
                fclose($pipes[0]);
                $pipes[0] = null;
            }
        }
        foreach ($read as $r) {
            $i = $r === $pipes[1] ? 1 : 2;
            $chunk = fread($r, 65536);
            if ($chunk !== false && $chunk !== '') {
                if ($i === 1) $out .= $chunk; else $err .= $chunk;
            } elseif (feof($r)) {
                fclose($r);
                unset($open[$i]);
            }
        }
    }
    if ($pipes[0] !== null) fclose($pipes[0]);
    foreach ($open as $i => $_) fclose($pipes[$i]);
    $code = proc_close($proc);
    return ['ok' => $code === 0, 'code' => $code, 'out' => $out, 'err' => $err];
}

// Output like "2>&1": stdout and stderr together, trimmed.
function rootHelperText(array $r): string {
    return trim($r['out'] . ($r['err'] !== '' ? ($r['out'] !== '' ? "\n" : '') . $r['err'] : ''));
}

// JSON answer of a helper verb (writes print one JSON line), or null.
function rootHelperJson(array $r): ?array {
    $data = json_decode(trim($r['out']), true);
    return is_array($data) ? $data : null;
}

// pvesh through the root helper. It allows only the API paths and options
// the panel uses (firewall rules/options, guest list/config/status, nextid,
// subscription).
function pveGet(string $path, array $default = []): array {
    return pveTry($path) ?? $default;
}

// Like pveGet, but null if PVE could not be asked. For everything where "no
// answer" must not look like "nothing there".
function pveTry(string $path): ?array {
    $r = runRootHelper('pvesh-get', [$path]);
    $data = $r['ok'] ? json_decode($r['out'] ?: 'null', true) : null;
    return is_array($data) ? $data : null;
}

// PVE subscription, null if it cannot be read. The pvesubscription tool only
// works as root, so this goes through the helper. Kept for up to 10 minutes, a
// failed read for one, because the dashboard polls every few seconds.
function pveSubscription(): ?array {
    $cached = json_decode(cacheRead('subscription', 600) ?? 'null', true);
    if (is_array($cached)) return $cached;
    if (cacheRead('subscription-failed', 60) !== null) return null;
    $started = microtime(true);
    $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
    $d = pveTry("/nodes/$node/subscription");
    if (!isset($d['status'])) { cacheWrite('subscription-failed', '1', $started); return null; }
    $sub = ['active' => strtolower((string)$d['status']) === 'active', 'level' => (string)($d['level'] ?? '')];
    cacheWrite('subscription', json_encode($sub), $started);
    return $sub;
}

// pvesh create/set/delete with its real result.
function pveDo(string $verb, string $path, array $opts = []): array {
    $args = pveArgs($path, $opts);
    $r = match ($verb) {
        'create' => runRootHelper('pvesh-create', $args),
        'set' => runRootHelper('pvesh-set', $args),
        'delete' => runRootHelper('pvesh-delete', $args),
    };
    return ['ok' => $r['ok'], 'output' => rootHelperText($r)];
}

// Delete a firewall rule by position. $digest is the checksum the list was
// shown with: PVE refuses if the rules changed since, so no other rule is hit.
function pveDeleteRule(string $rulesPath, int $pos, string $digest = ''): array {
    return pveDo('delete', "$rulesPath/$pos", preg_match('/^[0-9a-f]{40,64}$/', $digest) ? ['digest' => $digest] : []);
}

function pveArgs(string $path, array $opts): array {
    $args = [$path];
    foreach ($opts as $k => $v) {
        foreach ((array)$v as $one) { $args[] = '--' . $k; $args[] = (string)$one; }
    }
    return $args;
}

// Build an HTTP stream context for talking to the local PVE API.
// We verify the PVE server certificate against PVE's own root CA so that a
// future change of the API hostname (or a process listening on 8006 that
// isn't PVE) doesn't silently bypass the channel's integrity. If the CA
// file is missing (e.g. a non-standard PVE setup) we fall back to the
// previous unverified behavior, since the panel still needs to function.
function pveStreamContext(array $http): array {
    $ssl = ['verify_peer' => false, 'verify_peer_name' => false];
    $caFile = '/etc/pve/pve-root-ca.pem';
    if (is_readable($caFile)) {
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'cafile' => $caFile,
            'peer_name' => trim(@file_get_contents('/etc/hostname') ?: gethostname() ?: 'localhost'),
        ];
    }
    return ['http' => $http, 'ssl' => $ssl];
}

function pveApiUrl(string $path): string {
    $host = trim(@file_get_contents('/etc/hostname') ?: gethostname() ?: '127.0.0.1');
    // PVE cert is issued for the node hostname, but DNS for that hostname
    // points to 127.0.0.1 on a local host; use the hostname so the TLS SNI
    // and cert CN line up.
    return "https://{$host}:8006{$path}";
}

// Mirrors PVE's own authorization model: a successful login (a valid ticket
// or PAM auth) only proves identity, not privilege. We additionally require
// admin-level rights on the host before granting panel access.
//
// PVE realm: query /access/permissions and require Sys.Modify + Sys.PowerMgmt
// on path "/" (the rights the "Administrator" role grants).
// PAM realm: user must be root or member of the sudo/wheel group.
function pveCheckAdmin(string $ticket): bool {
    $ctx = stream_context_create(pveStreamContext([
        'method' => 'GET',
        'header' => "Cookie: PVEAuthCookie=" . urlencode($ticket) . "\r\n",
        'timeout' => 5,
    ]));
    $result = @file_get_contents(pveApiUrl('/api2/json/access/permissions?path=/'), false, $ctx);
    if (!$result) return false;
    $data = json_decode($result, true);
    $perms = $data['data']['/'] ?? null;
    if (!is_array($perms)) return false;
    return !empty($perms['Sys.Modify']) && !empty($perms['Sys.PowerMgmt']);
}

function pamCheckAdmin(string $user): bool {
    if ($user === 'root') return true;
    if (!function_exists('posix_getgrnam')) return false;
    foreach (['sudo', 'wheel'] as $group) {
        $info = @posix_getgrnam($group);
        if (is_array($info) && in_array($user, $info['members'] ?? [], true)) {
            return true;
        }
    }
    return false;
}

// Host and port of the panel as the browser sees them, '' if unclear. nginx may
// pass HTTP_HOST without the port and the panel sends no-referrer (so there is
// no Origin header), so the login forms send location.host as _addr.
function panelAddress(string $host, $sent): string {
    $format = '/\A([A-Za-z0-9.-]+)(:\d{1,5})?\z/';
    if (!preg_match($format, $host, $h)) return '';
    return is_string($sent) && preg_match($format, $sent, $a) && strcasecmp($a[1], $h[1]) === 0 ? $sent : $host;
}

// Ask PVE for a ticket. With $challenge (the ticket of the first step) $pass is
// the answer to the second factor. Returns PVE's data or null (refused or PVE
// not reachable); $refused tells them apart. PVE counts failures, locks and burns recovery keys itself.
// The Host header is the panel's address in the browser: PVE derives the WebAuthn origin
// from it.
function pveTicket(string $userId, string $pass, ?string $challenge = null, ?bool &$refused = null): ?array {
    $header = "Content-Type: application/x-www-form-urlencoded\r\n";
    $host = panelAddress((string)($_SERVER['HTTP_HOST'] ?? ''), $_POST['_addr'] ?? null);
    if ($host !== '') $header .= "Host: $host\r\n";
    $fields = ['username' => $userId, 'password' => $pass];
    if ($challenge !== null) $fields['tfa-challenge'] = $challenge;
    $ctx = stream_context_create(pveStreamContext([
        'method' => 'POST',
        'header' => $header,
        'content' => http_build_query($fields),
        'timeout' => 5,
    ]));
    $result = @file_get_contents(pveApiUrl('/api2/json/access/ticket'), false, $ctx);
    $refused = str_contains($http_response_header[0] ?? '', ' 401');
    $data = $result ? (json_decode($result, true)['data'] ?? null) : null;
    return is_array($data) && !empty($data['ticket']) ? $data : null;
}

// Second factors PVE offers for a first-step ticket ("PVE:!tfa!<json>:…"),
// or null if this is a full ticket.
function pveTicketChallenge(array $data): ?array {
    $body = explode(':', (string)$data['ticket'])[1] ?? '';
    if (empty($data['NeedTFA']) && !str_starts_with($body, '!tfa!')) return null;
    $challenge = json_decode(rawurldecode(substr($body, 5)), true);
    return is_array($challenge) ? $challenge : [];
}

const PVE_ADMIN_REQUIRED = 'Zugriff verweigert: PVE-Administrator-Rechte erforderlich (Sys.Modify + Sys.PowerMgmt auf /)';

// Password was right, but PVE wants a second factor: not logged in yet.
function needSecondFactor(string $userId, string $method, array $data, array $challenge): array {
    return ['ok' => false, 'pending' => [
        'user' => $userId, 'method' => $method, 'ticket' => $data['ticket'],
        'challenge' => $challenge, 'tries' => 0, 'time' => time(),
    ]];
}

function authenticateUser(string $user, string $pass, string $method): array {
    // PVE API Auth
    if ($method === 'pve' || $method === 'auto') {
        $realm = str_contains($user, '@') ? '' : '@pam';
        $data = pveTicket($user . $realm, $pass);
        if ($data !== null) {
            $pveUser = $data['username'] ?? $user;
            $challenge = pveTicketChallenge($data);
            if ($challenge !== null) return needSecondFactor($pveUser, 'pve', $data, $challenge);
            if (!pveCheckAdmin($data['ticket'])) return ['ok' => false, 'error' => PVE_ADMIN_REQUIRED];
            return ['ok' => true, 'user' => $pveUser, 'method' => 'pve'];
        }
        if ($method === 'pve') return ['ok' => false, 'error' => 'PVE-Authentifizierung fehlgeschlagen'];
    }

    // Linux PAM Auth (via root helper)
    if ($method === 'pam' || $method === 'auto') {
        $pamResult = authenticatePamUser($user, $pass);
        if ($pamResult['ok']) {
            if (!pamCheckAdmin($pamResult['user'])) {
                return ['ok' => false, 'error' => 'Zugriff verweigert: root oder Mitglied der sudo/wheel-Gruppe erforderlich'];
            }
            if (!$pamResult['tfa']) return $pamResult;
            // A second factor set up in PVE counts here too, and only PVE can
            // check it. No answer from PVE means no login.
            $userId = $pamResult['user'] . '@pam';
            $data = pveTicket($userId, $pass);
            if ($data === null) {
                return ['ok' => false, 'password_ok' => true, 'error' => __('tfa_unavailable')];
            }
            $challenge = pveTicketChallenge($data);
            return $challenge === null ? $pamResult : needSecondFactor($userId, 'pam', $data, $challenge);
        }
        if ($method === 'pam') return $pamResult;
    }

    return ['ok' => false, 'error' => 'Benutzername oder Passwort falsch'];
}

// Path of the current page without query string, for redirects after login and
// logout. REQUEST_URI is raw client input: "//evil.com" would be read by the
// browser as a protocol-relative URL, so anything unusual falls back to "/".
function selfPath(): string {
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';
    if (!preg_match('#\A/(?![/\\\\])[A-Za-z0-9._~/%-]*\z#', $path)) return '/';
    return $path;
}

// Double-submit cookie for the login form. A pre-session CSRF token can't live
// in the session, so we issue a cookie + matching hidden field and compare on
// submit. Without this, an attacker on another origin can silently log the
// victim into an attacker-controlled account (login CSRF).
$loginCsrfCookie = $_COOKIE['_login_csrf'] ?? '';
if ($loginCsrfCookie === '' || !preg_match('/^[a-f0-9]{32,64}$/', $loginCsrfCookie)) {
    $loginCsrfCookie = bin2hex(random_bytes(32));
    setcookie('_login_csrf', $loginCsrfCookie, [
        'expires' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => false, // intentionally readable: this isn't a session secret
        'samesite' => 'Strict',
    ]);
}

// ── Login throttling ─────────────────────────────────────
// Failed logins are counted per client IP and per username in a small JSON
// file outside the web root (PHP's session directory is not served by nginx).
// Per IP: 5 free attempts in 15 minutes, then a growing lock (30 s doubling,
// max 15 min). Per username across all IPs: 30 failures in 15 minutes lock that
// name for 5 minutes, which slows distributed guessing without letting a single
// attacker lock root out for long.
// Client IP for throttling. Behind Cloudflare without nginx real_ip, every
// request would come from a handful of Cloudflare addresses and attackers
// would share a counter with the admin. CF-Connecting-IP is only trusted when
// the connection itself comes from a Cloudflare range.
function ipInCidr(string $ip, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr) + [1 => null];
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($net);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;
    $bits = $bits === null ? strlen($ipBin) * 8 : (int)$bits;
    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) return false;
    $rest = $bits % 8;
    if ($rest === 0) return true;
    $mask = chr((0xff << (8 - $rest)) & 0xff);
    return (($ipBin[$bytes] & $mask) === ($netBin[$bytes] & $mask));
}

function throttleClientIp(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf === '' || filter_var($cf, FILTER_VALIDATE_IP) === false) return $remote;
    $ranges = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32',
        '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32'];
    foreach ($ranges as $r) {
        if (ipInCidr($remote, $r)) return $cf;
    }
    return $remote;
}

// One counter per account: "root", "ROOT" and "root@pam" are the same login.
function loginThrottleUser(string $user): string {
    $user = strtolower($user);
    return str_ends_with($user, '@pam') ? substr($user, 0, -4) : $user;
}

function loginThrottleFile(): string {
    $dir = session_save_path() ?: '';
    if (str_contains($dir, ';')) $dir = substr($dir, strrpos($dir, ';') + 1);
    if ($dir === '' || !is_dir($dir) || !is_writable($dir)) $dir = sys_get_temp_dir();
    return rtrim($dir, '/') . '/floppyops-lite-login-throttle.json';
}

function loginThrottle(string $op, string $ip, string $user): int {
    $fh = @fopen(loginThrottleFile(), 'c+');
    if (!$fh) return 0;
    flock($fh, LOCK_EX);
    $raw = stream_get_contents($fh);
    $db = json_decode($raw ?: '[]', true);
    if (!is_array($db)) $db = [];
    $now = time();
    $window = 900;
    foreach ($db as $k => $e) {
        if (!is_array($e) || ($e['last'] ?? 0) < $now - $window && ($e['until'] ?? 0) < $now) unset($db[$k]);
    }
    $ipKey = 'ip:' . $ip;
    $userKey = 'user:' . loginThrottleUser($user);
    $wait = 0;
    if ($op === 'check') {
        foreach ([$ipKey, $userKey] as $k) {
            $wait = max($wait, ($db[$k]['until'] ?? 0) - $now);
        }
    } elseif ($op === 'fail') {
        foreach ([$ipKey => [5, 30, 900], $userKey => [30, 300, 300]] as $k => [$free, $base, $max]) {
            $n = ($db[$k]['n'] ?? 0) + 1;
            $until = $db[$k]['until'] ?? 0;
            if ($n > $free) {
                $until = $now + min($max, $base * (2 ** min(10, $n - $free - 1)));
            }
            $db[$k] = ['n' => $n, 'last' => $now, 'until' => $until];
        }
    } elseif ($op === 'ok') {
        unset($db[$ipKey]);
    }
    if ($op !== 'check') {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($db));
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return max(0, $wait);
}

function finishLogin(array $auth, string $clientIp): never {
    loginThrottle('ok', $clientIp, $auth['user']);
    // Regenerate the session id on privilege change to prevent fixation:
    // an attacker who pre-set the visitor's PHPSESSID (e.g. via a sibling
    // service on the same host) would otherwise inherit the authed session.
    session_regenerate_id(true);
    unset($_SESSION['tfa_pending']);
    $_SESSION['authed'] = true;
    $_SESSION['auth_user'] = $auth['user'];
    $_SESSION['auth_method'] = $auth['method'];
    $_SESSION['login_time'] = time();
    $_SESSION['last_seen'] = time();
    header('Location: ' . selfPath());
    exit;
}

// ── Second factor ────────────────────────────────────────
// After a correct password $_SESSION['tfa_pending'] holds PVE's challenge for
// up to 5 minutes. Such a session is not logged in ('authed' is not set).
const TFA_MAX_AGE = 300;
const TFA_MAX_TRIES = 3;

// The answer in PVE's format ("totp:123456"), or null if it cannot be one.
function tfaResponse(array $challenge, string $type, string $value): ?string {
    if (empty($challenge[$type])) return null;
    $value = trim($value);
    if ($type === 'totp') $value = str_replace(' ', '', $value);
    $format = [
        'totp' => '/\A\d{2,16}\z/',
        'recovery' => '/\A[0-9a-fA-F-]{4,64}\z/',
        'yubico' => '/\A[a-zA-Z]{32,64}\z/',
        'webauthn' => '/\A\{.{1,16000}\}\z/s',
    ][$type] ?? null;
    return $format !== null && preg_match($format, $value) ? "$type:$value" : null;
}

if (isset($_SESSION['tfa_pending']) && time() - $_SESSION['tfa_pending']['time'] > TFA_MAX_AGE) {
    unset($_SESSION['tfa_pending']);
    if (isset($_POST['_tfa'])) $loginError = __('tfa_expired');
}
if (isset($_POST['_tfa'], $_SESSION['tfa_pending'])) {
    $postCsrf = $_POST['_login_csrf'] ?? '';
    $pending = $_SESSION['tfa_pending'];
    $clientIp = throttleClientIp();
    if (!is_string($postCsrf) || $postCsrf === '' || !hash_equals($loginCsrfCookie, $postCsrf)) {
        $loginError = 'Login-Sicherheitstoken ungueltig - bitte Seite neu laden';
    } elseif (isset($_POST['tfa_cancel'])) {
        unset($_SESSION['tfa_pending']);
        header('Location: ' . selfPath());
        exit;
    } elseif (($lockWait = loginThrottle('check', $clientIp, $pending['user'])) > 0) {
        $loginError = 'Zu viele Fehlversuche. Bitte in ' . (int)ceil($lockWait / 60) . ' Minute(n) erneut versuchen.';
    } else {
        $type = is_string($_POST['tfa_type'] ?? null) ? $_POST['tfa_type'] : '';
        $value = is_string($_POST['tfa_value'] ?? null) ? $_POST['tfa_value'] : '';
        $response = tfaResponse($pending['challenge'], $type, $value);
        // Not even the right format: nothing to ask PVE, so its counter (which
        // locks the factor) stays untouched.
        if ($response === null) {
            $loginError = __('tfa_format');
        } else {
            $data = pveTicket($pending['user'], $response, $pending['ticket'], $refused);
            $passed = $data !== null && pveTicketChallenge($data) === null && ($data['username'] ?? '') === $pending['user'];
            if ($passed && $pending['method'] === 'pve' && !pveCheckAdmin($data['ticket'])) {
                unset($_SESSION['tfa_pending']);
                $loginError = PVE_ADMIN_REQUIRED;
            } elseif ($passed) {
                $user = $pending['method'] === 'pam' ? substr($pending['user'], 0, -4) : $pending['user'];
                finishLogin(['user' => $user, 'method' => $pending['method']], $clientIp);
            } elseif ($data === null && !$refused) {
                // PVE is down: not the user's mistake, so nothing is counted
                $loginError = __('tfa_unavailable');
            } else {
                loginThrottle('fail', $clientIp, $pending['user']);
                error_log("FloppyOps Lite second factor failed user={$pending['user']} type={$type} ip={$clientIp}");
                usleep(random_int(300000, 700000));
                $loginError = __('tfa_failed');
                // PVE accepts a WebAuthn challenge once; a new one needs the password.
                if ($type === 'webauthn' || ++$pending['tries'] >= TFA_MAX_TRIES) {
                    unset($_SESSION['tfa_pending']);
                    $loginError = __('tfa_restart');
                } else {
                    $_SESSION['tfa_pending'] = $pending;
                }
            }
        }
    }
} elseif (isset($_POST['_tfa']) && $loginError === '') {
    $loginError = __('tfa_expired');
}

if (isset($_POST['_login'])) {
    $postCsrf = $_POST['_login_csrf'] ?? '';
    if (!is_string($postCsrf) || $postCsrf === '' || !hash_equals($loginCsrfCookie, $postCsrf)) {
        $loginError = 'Login-Sicherheitstoken ungueltig - bitte Seite neu laden';
        showLoginPage($loginError, $loginCsrfCookie);
        exit;
    }
    // The realm dropdown only matters in 'auto' mode. If the admin pinned
    // AUTH_METHOD to 'pve' or 'pam', the client must not be able to switch it.
    $postRealm = $_POST['realm'] ?? '';
    $realm = ($authMethod === 'auto' && in_array($postRealm, ['pve', 'pam'], true)) ? $postRealm : $authMethod;
    $loginUser = is_string($_POST['user'] ?? null) ? trim($_POST['user']) : '';
    // No user name has these; keeps the counter file and the log clean
    if (strlen($loginUser) > 100 || preg_match('/[\s:\/\x00-\x1f]/', $loginUser)) $loginUser = 'invalid';
    $loginPass = is_string($_POST['pass'] ?? null) ? $_POST['pass'] : '';
    $clientIp = throttleClientIp();
    $lockWait = loginThrottle('check', $clientIp, $loginUser);
    if ($lockWait > 0) {
        error_log("FloppyOps Lite login blocked (throttled) user={$loginUser} ip={$clientIp}");
        showLoginPage('Zu viele Fehlversuche. Bitte in ' . (int)ceil($lockWait / 60) . ' Minute(n) erneut versuchen.', $loginCsrfCookie);
        exit;
    }
    $authResult = authenticateUser($loginUser, $loginPass, $realm);
    unset($_SESSION['tfa_pending']);
    if (!$authResult['ok'] && !isset($authResult['pending']) && empty($authResult['password_ok'])) {
        loginThrottle('fail', $clientIp, $loginUser);
        error_log("FloppyOps Lite login failed user={$loginUser} ip={$clientIp}");
        usleep(random_int(300000, 700000));
    }
    if ($authResult['ok']) finishLogin($authResult, $clientIp);
    if (isset($authResult['pending'])) {
        session_regenerate_id(true);
        $_SESSION['tfa_pending'] = $authResult['pending'];
        header('Location: ' . selfPath());
        exit;
    }
    $loginError = $authResult['error'] ?? 'Benutzername oder Passwort falsch';
}
// Logout needs the session's CSRF token so a foreign page can't log the admin out.
if (isset($_GET['logout'])) {
    $t = $_GET['t'] ?? '';
    if (is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t)) {
        session_destroy();
    }
    header('Location: ' . selfPath());
    exit;
}

// Session lifetime: 12 h after login, or 2 h without any request.
if (isset($_SESSION['authed'])) {
    $now = time();
    if ($now - ($_SESSION['login_time'] ?? $now) > 43200 || $now - ($_SESSION['last_seen'] ?? $now) > 7200) {
        session_unset();
        session_destroy();
        session_start();
    } else {
        $_SESSION['last_seen'] = $now;
        $_SESSION['login_time'] = $_SESSION['login_time'] ?? $now;
    }
}

if (!isset($_SESSION['authed'])) {
    // API-Calls: 401 JSON statt Login-HTML
    if (isset($_GET['api'])) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Session expired']);
        exit;
    }
    showLoginPage($loginError, $loginCsrfCookie, $_SESSION['tfa_pending'] ?? null);
    exit;
}

// Form for the second factor. PVE offers security keys only if the panel's
// address belongs to the WebAuthn domain set in PVE, so there may be no method.
function tfaFormHtml(array $pending, string $csrfAttr): string {
    $e = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES);
    $c = $pending['challenge'];
    $types = array_values(array_filter(['totp', 'yubico', 'recovery'], fn($k) => !empty($c[$k])));
    $html = '<p class="login-lead">' . $e(__('tfa_intro')) . ' <strong>' . $e($pending['user']) . '</strong></p>'
        . '<form method="POST" id="tfa-form" autocomplete="off">'
        . '<input type="hidden" name="_tfa" value="1"><input type="hidden" name="_login_csrf" value="' . $csrfAttr . '">';
    if ($types) {
        if (count($types) > 1) {
            $html .= '<div class="login-field"><label class="login-label" for="tfa-type">' . $e(__('tfa_method')) . '</label><select class="login-input" id="tfa-type" name="tfa_type">';
            foreach ($types as $k) $html .= '<option value="' . $k . '">' . $e(__('tfa_' . $k)) . '</option>';
            $html .= '</select></div>';
        } else {
            $html .= '<input type="hidden" name="tfa_type" value="' . $types[0] . '">';
        }
        $label = count($types) > 1 ? __('tfa_code') : __('tfa_' . $types[0]);
        $html .= '<div class="login-field"><label class="login-label" for="tfa-value">' . $e($label) . '</label>'
            . '<input class="login-input" id="tfa-value" name="tfa_value" type="text" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required autofocus></div>'
            . '<button class="login-btn" type="submit">' . $e(__('tfa_btn')) . '</button>';
    }
    if (!empty($c['webauthn']['publicKey'])) {
        $html .= '<button class="login-btn' . ($types ? ' login-btn-2' : '') . '" type="button" id="tfa-key">' . $e(__('tfa_webauthn')) . '</button>'
            . '<div class="login-hint" id="tfa-key-msg" role="status"></div>';
    } elseif (!$types) {
        $html .= '<div class="login-hint">' . $e(__('tfa_none')) . '</div>';
    }
    $html .= '<button class="login-btn login-btn-2" type="submit" name="tfa_cancel" value="1" formnovalidate>' . $e(__('tfa_cancel')) . '</button></form>';
    if (empty($c['webauthn']['publicKey'])) return $html;
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $pk = json_encode($c['webauthn']['publicKey'], $flags);
    $msg = json_encode(['wait' => __('tfa_key_wait'), 'fail' => __('tfa_key_fail')], $flags);
    return $html . <<<HTML
<script>
(function () {
    const pk = {$pk}, msg = {$msg};
    const btn = document.getElementById('tfa-key'), out = document.getElementById('tfa-key-msg');
    const toBytes = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
    const toText = b => btoa(String.fromCharCode(...new Uint8Array(b))).replace(/\\+/g, '-').replace(/\\//g, '_').replace(/=+$/, '');
    btn.addEventListener('click', async () => {
        btn.disabled = true;
        out.textContent = msg.wait;
        try {
            const r = await navigator.credentials.get({ publicKey: { ...pk, challenge: toBytes(pk.challenge),
                allowCredentials: (pk.allowCredentials || []).map(c => ({ ...c, id: toBytes(c.id) })) } });
            const answer = { id: r.id, type: r.type, challenge: pk.challenge, rawId: toText(r.rawId), response: {
                authenticatorData: toText(r.response.authenticatorData),
                clientDataJSON: toText(r.response.clientDataJSON),
                signature: toText(r.response.signature) } };
            const f = document.createElement('form');
            f.method = 'POST';
            for (const [k, v] of Object.entries({ _tfa: '1', _login_csrf: document.querySelector('[name=_login_csrf]').value,
                _addr: location.host, tfa_type: 'webauthn', tfa_value: JSON.stringify(answer) })) {
                const i = document.createElement('input');
                i.type = 'hidden'; i.name = k; i.value = v; f.append(i);
            }
            document.body.append(f);
            f.submit();
        } catch (e) {
            btn.disabled = false;
            out.textContent = msg.fail + ' (' + (e.name || e) + ')';
        }
    });
})();
</script>
HTML;
}

function showLoginPage(string $error = '', string $csrf = '', ?array $pending = null): void {
    $appName = APP_NAME;
    $errHtml = $error ? '<div class="login-error" role="alert"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg><span>' . htmlspecialchars($error) . '</span></div>' : '';
    $csrfAttr = htmlspecialchars($csrf, ENT_QUOTES);
    $lblUser = __('login_user');
    $lblPass = __('login_pass');
    $lblBtn = __('login_btn');
    $lblHint = __('login_hint');
    $appVersion = APP_VERSION;
    $year = date('Y');
    $formHtml = $pending !== null ? tfaFormHtml($pending, $csrfAttr) : <<<HTML
        <form method="POST" onsubmit="this._addr.value=location.host;var b=this.querySelector('.login-btn');b.disabled=true;b.textContent='…'">
            <input type="hidden" name="_login" value="1">
            <input type="hidden" name="_addr" value="">
            <input type="hidden" name="_login_csrf" value="{$csrfAttr}">
            <div class="login-field">
                <label class="login-label" for="login-user">{$lblUser}</label>
                <input class="login-input" id="login-user" name="user" type="text" placeholder="root" autocomplete="username" autofocus>
            </div>
            <div class="login-field">
                <label class="login-label" for="login-pass">{$lblPass}</label>
                <input class="login-input" id="login-pass" name="pass" type="password" autocomplete="current-password">
            </div>
            <div class="login-field">
                <label class="login-label" for="login-realm">Realm</label>
                <select class="login-input" id="login-realm" name="realm">
                    <option value="pve">Proxmox VE (PVE)</option>
                    <option value="pam">Linux (PAM)</option>
                </select>
                <div class="login-hint">{$lblHint}</div>
            </div>
            <button class="login-btn" type="submit">{$lblBtn}</button>
        </form>
HTML;
    echo <<<HTML
<!-- ╔══════════════════════════════════════════════════════════════╗ -->
<!-- ║                    HTML + CSS + LAYOUT                        ║ -->
<!-- ╚══════════════════════════════════════════════════════════════╝ -->
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/png" href="/favicon.png">
<title>{$appName}  -  Login</title>
<style>
*{margin:0;padding:0;box-sizing:border-box}
:root{--bg:#0f1012;--surface:#16171a;--field:#131417;--border:rgba(255,255,255,.08);--border-strong:rgba(255,255,255,.12);--accent:#ff5900;--accent-ink:#1a0a00;--text:#ededef;--text2:#a8abb2;--text3:#8d9199;--red:#f06b74;--mono:ui-monospace,"SFMono-Regular","Cascadia Mono","DejaVu Sans Mono",Menlo,Consolas,monospace;--sans:system-ui,-apple-system,"Segoe UI",Roboto,Ubuntu,"Helvetica Neue",Arial,sans-serif}
html,body{min-height:100%}
body{font-family:var(--sans);font-size:15px;line-height:1.45;background:var(--bg);color:var(--text);display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px 16px;-webkit-font-smoothing:antialiased}
.login-wrap{width:100%;max-width:400px}
.login-card{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:32px}
.login-brand{display:flex;align-items:center;gap:12px;margin-bottom:28px}
.login-dot{width:36px;height:36px;border-radius:8px;background:var(--accent);color:var(--accent-ink);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.login-dot svg{width:20px;height:20px}
.login-title{font-size:1.2rem;font-weight:600;line-height:1.2}
.login-sub{font-size:.875rem;color:var(--text3);margin-top:2px}
.login-field{margin-bottom:16px}
.login-label{display:block;font-size:.875rem;font-weight:500;color:var(--text2);margin-bottom:6px}
.login-input{width:100%;height:42px;padding:0 12px;background:var(--field);border:1px solid var(--border-strong);border-radius:8px;color:var(--text);font-family:var(--sans);font-size:.95rem;outline:none;transition:border-color .15s}
.login-input:focus{border-color:var(--accent);box-shadow:0 0 0 3px rgba(255,89,0,.18)}
.login-input::placeholder{color:var(--text3)}
select.login-input{-webkit-appearance:none;appearance:none;cursor:pointer;padding-right:36px;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%238d9199' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 12px center}
select.login-input option{background:#1c1d21;color:var(--text)}
.login-hint{font-size:.8rem;color:var(--text3);margin-top:6px}
.login-hint:empty{display:none}
.login-btn{width:100%;height:44px;margin-top:8px;background:var(--accent);color:var(--accent-ink);border:none;border-radius:8px;font-family:var(--sans);font-size:.95rem;font-weight:600;cursor:pointer;transition:background-color .15s}
.login-btn:hover{background:#ff6d1f}
.login-btn:focus-visible{outline:2px solid var(--text);outline-offset:2px}
.login-btn:disabled{opacity:.6;cursor:progress}
.login-btn-2{background:transparent;color:var(--text);border:1px solid var(--border-strong)}
.login-btn-2:hover{background:rgba(255,255,255,.05)}
.login-lead{color:var(--text2);margin-bottom:20px;overflow-wrap:anywhere}
.login-lead strong{color:var(--text);font-weight:600}
.login-error{display:flex;gap:8px;align-items:flex-start;border:1px solid rgba(240,107,116,.4);background:rgba(240,107,116,.08);border-radius:8px;padding:10px 12px;font-size:.875rem;color:var(--text);margin-bottom:20px}
.login-error svg{flex-shrink:0;margin-top:2px;color:var(--red)}
.login-footer{margin-top:24px;font-size:.8rem;color:var(--text3);text-align:center}
.login-footer a{color:var(--text3);text-decoration:none}
.login-footer a:hover{color:var(--text)}
</style>
</head>
<body>
<main class="login-wrap">
    <div class="login-card">
        <div class="login-brand">
            <div class="login-dot" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            </div>
            <div>
                <h1 class="login-title">{$appName}</h1>
                <div class="login-sub">Server Management Panel</div>
            </div>
        </div>
        {$errHtml}
        {$formHtml}
    </div>
    <div class="login-footer">
        <a href="https://comnic-it.de" target="_blank" rel="noopener">Comnic-IT</a> · v{$appVersion}
    </div>
</main>
</body>
</html>
HTML;
}

// ── CSRF-Token Verwaltung ────────────────────────────────
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];

// Lock for changing requests. Waits up to 20 s (below the FastCGI timeout),
// then returns false. Returns null if the lock file cannot be opened: the
// action then runs unserialised instead of the panel being unusable.
function apiWriteLock(?string $file = null, float $wait = 20.0) {
    $file ??= __DIR__ . '/data/action.lock';
    $fh = @fopen($file, 'c');
    if (!$fh) {
        error_log("FloppyOps Lite: $file cannot be opened, action runs without lock");
        return null;
    }
    $end = microtime(true) + $wait;
    while (!flock($fh, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $end) return false;
        usleep(100000);
    }
    // Unlock explicitly: background jobs started by an action inherit the
    // descriptor and would keep the lock for as long as they run.
    register_shutdown_function(static function () use ($fh) { flock($fh, LOCK_UN); });
    return $fh;
}

// Short-lived results of slow list calls, in data/ (not /tmp, which every local
// user can write to). Every changing request drops them, so a list never shows
// the state from before the change.
function cacheRead(string $name, int $ttl): ?string {
    $file = __DIR__ . '/data/cache-' . $name . '.json';
    clearstatcache(true, $file);
    if (!is_file($file) || time() - filemtime($file) >= $ttl) return null;
    $json = @file_get_contents($file);
    return is_string($json) && $json !== '' ? $json : null;
}

// $started: when reading began. Skipped if something was changed since then.
function cacheWrite(string $name, string $json, float $started): void {
    $epoch = __DIR__ . '/data/cache-epoch';
    clearstatcache(true, $epoch);
    if (is_file($epoch) && filemtime($epoch) >= (int)$started) return;
    @file_put_contents(__DIR__ . '/data/cache-' . $name . '.json', $json, LOCK_EX);
}

function cacheDropAll(): void {
    @touch(__DIR__ . '/data/cache-epoch');
    foreach (glob(__DIR__ . '/data/cache-*.json') ?: [] as $f) @unlink($f);
}

function csrf_check(): void {
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        http_response_code(403);
        exit(json_encode(['ok' => false, 'error' => 'CSRF-Token ungueltig']));
    }
}

// ╔══════════════════════════════════════════════════════════════════╗
// ║                     API HANDLER (Module)                          ║
// ║  Jedes Modul stellt eine handleXxxAPI($action)-Funktion bereit.   ║
// ║  Dateien liegen in api/  -  ein Modul pro Feature.                  ║
// ╚══════════════════════════════════════════════════════════════════╝
require_once __DIR__ . '/api/dashboard.php';   // System-Stats (CPU, RAM, Disk)
require_once __DIR__ . '/api/fail2ban.php';    // Jails, Logs, Config
require_once __DIR__ . '/api/nginx.php';       // Reverse Proxy, Sites, SSL
require_once __DIR__ . '/api/vms.php';         // PVE VMs & Container
require_once __DIR__ . '/api/zfs.php';         // Pools, Datasets, Snapshots
require_once __DIR__ . '/api/wireguard.php';   // VPN Tunnel-Verwaltung
require_once __DIR__ . '/api/updates.php';     // App + System Updates, Repos
require_once __DIR__ . '/api/security.php';    // Port-Scan, Host-Firewall
require_once __DIR__ . '/api/firewall.php';    // VM/CT Firewall Templates

// ── API Router ──────────────────────────────────────────────────────
// Dispatch: Jede Handler-Funktion wird der Reihe nach aufgerufen.
// Die erste die true zurueckgibt hat den Request behandelt.
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    $action = is_string($_GET['api']) ? $_GET['api'] : '';

    // Release the session lock: without this every request of a login waits
    // for the slowest one (pvesh, zfs, apt) and the panel stalls. The session
    // stays readable, no API handler writes to it.
    session_write_close();
    // The session lock used to serialise changes as a side effect. Keep that
    // for POST, now across all logins: configs are read, changed and written.
    // Registered before the lock, so the cache is gone before the next one starts.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') register_shutdown_function('cacheDropAll');
    $apiLock = $_SERVER['REQUEST_METHOD'] === 'POST' ? apiWriteLock() : null;
    if ($apiLock === false) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => $lang === 'en'
            ? 'Another action is still running. Please try again in a moment.'
            : 'Eine andere Aktion läuft noch. Bitte gleich noch einmal versuchen.']);
        exit;
    }

    if (handleDashboardAPI($action)) exit;
    if (handleFail2banAPI($action)) exit;
    if (handleNginxAPI($action)) exit;
    if (handleVmsAPI($action)) exit;
    if (handleZfsAPI($action)) exit;
    if (handleWireguardAPI($action)) exit;
    if (handleUpdatesAPI($action)) exit;
    if (handleSecurityAPI($action)) exit;
    if (handleFirewallAPI($action)) exit;

    // Kein Handler hat den Request behandelt
    http_response_code(404);
    echo json_encode(['error' => 'Unknown API']);
    exit;
}
?>
<!-- ╔══════════════════════════════════════════════════════════════╗ -->
<!-- ║                    HTML + CSS + LAYOUT                        ║ -->
<!-- ╚══════════════════════════════════════════════════════════════╝ -->
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= APP_NAME ?></title>
<link rel="icon" type="image/png" href="/favicon.png">
<script src="js/chart.umd.min.js?v=4.6.2"></script>
<style>
/* System font stacks only: the CSP allows no external fonts. */

:root {
    /* Graphite neutrals, one accent */
    --bg: #0f1012;
    --bg2: #131417;
    --surface: #16171a;
    --surface-solid: #1c1d21;
    --surface-2: #232428;
    --border: rgba(255,255,255,.12);
    --border-subtle: rgba(255,255,255,.08);
    --accent: #ff5900;
    --accent-ink: #1a0a00;
    --accent-dim: rgba(255,89,0,.14);
    --accent-glow: rgba(255,89,0,.14);
    --green: #5fca8e;
    --green-dim: rgba(95,202,142,.12);
    --red: #f06b74;
    --red-dim: rgba(240,107,116,.12);
    --yellow: #e3b64f;
    --yellow-dim: rgba(227,182,79,.12);
    --blue: #7ab4f0;
    --blue-dim: rgba(122,180,240,.12);
    --text: #ededef;
    --text2: #a8abb2;
    --text3: #8d9199;
    --mono: ui-monospace, "SFMono-Regular", "Cascadia Mono", "DejaVu Sans Mono", Menlo, Consolas, monospace;
    --sans: system-ui, -apple-system, "Segoe UI", Roboto, Ubuntu, "Helvetica Neue", Arial, sans-serif;
    --radius: 12px;
    --radius-sm: 8px;
    --ease: cubic-bezier(.2,.8,.2,1);
}

* { margin: 0; padding: 0; box-sizing: border-box; }
html { font-size: 15px; scrollbar-gutter: stable; }
body {
    font-family: var(--sans);
    background: var(--bg);
    color: var(--text);
    min-height: 100vh;
    overflow-x: hidden;
    line-height: 1.45;
    -webkit-font-smoothing: antialiased;
}
:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
a { color: inherit; }
code { font-family: var(--mono); }

/* ── Layout ─────────────────────────────────────────── */
.app { position: relative; }

.topbar {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 0 32px;
    height: 56px;
    background: var(--bg);
    border-bottom: 1px solid var(--border-subtle);
    position: sticky; top: 0; z-index: 100;
}

.topbar-brand {
    display: flex;
    align-items: center;
    gap: 10px;
    font-weight: 600;
    font-size: 1rem;
    flex-shrink: 0;
}
.brand-mark {
    width: 24px; height: 24px;
    border-radius: 6px;
    background: var(--accent);
    color: var(--accent-ink);
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
}

.topbar-host {
    font-family: var(--mono);
    font-size: .8rem;
    color: var(--text2);
    padding: 4px 8px;
    border-radius: 6px;
    border: 1px solid var(--border-subtle);
    white-space: nowrap;
}

.topbar-nav {
    display: flex;
    align-items: center;
    gap: 4px;
    flex: 1;
    min-width: 0;
    overflow-x: auto;
    scrollbar-width: none;
}
.topbar-nav::-webkit-scrollbar { display: none; }

.topbar-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.topbar-user { font-size: .8rem; color: var(--text3); font-family: var(--mono); }

.icon-link {
    color: var(--text3);
    display: flex;
    align-items: center;
    justify-content: center;
    width: 32px; height: 32px;
    border-radius: 8px;
    text-decoration: none;
    transition: color .15s var(--ease), background-color .15s var(--ease);
}
.icon-link:hover { color: var(--text); background: var(--surface-2); }

.lang-switch { display: flex; border: 1px solid var(--border-subtle); border-radius: 8px; overflow: hidden; }
.lang-switch a {
    padding: 4px 8px;
    font-size: .8rem;
    font-weight: 500;
    text-decoration: none;
    color: var(--text3);
}
.lang-switch a:hover { color: var(--text); }
.lang-switch a.active { background: var(--surface-2); color: var(--text); }

.cmdk-trigger {
    display: flex; align-items: center; gap: 8px;
    height: 32px;
    padding: 0 8px 0 10px;
    border-radius: 8px;
    border: 1px solid var(--border-subtle);
    background: var(--surface);
    color: var(--text3);
    font: inherit;
    font-size: .8rem;
    cursor: pointer;
    transition: color .15s var(--ease), border-color .15s var(--ease);
}
.cmdk-trigger:hover { color: var(--text); border-color: var(--border); }
.kbd {
    font-family: var(--sans);
    font-size: .8rem;
    line-height: 1;
    padding: 3px 6px;
    border-radius: 4px;
    border: 1px solid var(--border);
    border-bottom-width: 2px;
    color: var(--text2);
    background: var(--bg2);
}

/* ── Navigation Tabs (in topbar) ─────────────────────── */
.nav-tab {
    padding: 0 12px;
    height: 32px;
    font-size: .875rem;
    font-weight: 500;
    color: var(--text2);
    cursor: pointer;
    border: none;
    background: none;
    font-family: var(--sans);
    position: relative;
    transition: color .15s var(--ease), background-color .15s var(--ease);
    display: flex;
    align-items: center;
    gap: 8px;
    border-radius: 8px;
    white-space: nowrap;
    flex-shrink: 0;
}

.nav-tab:hover { color: var(--text); background: var(--surface); }
.nav-tab.active { color: var(--text); background: var(--surface-2); box-shadow: inset 0 -2px 0 var(--accent); }

.nav-tab .tab-icon { width: 16px; height: 16px; stroke-width: 1.75; }

.nav-tab .badge {
    font-size: .8rem;
    font-family: var(--mono);
    font-weight: 500;
    padding: 0 6px;
    border-radius: 6px;
    background: var(--accent-dim);
    color: var(--accent);
    min-width: 20px;
    text-align: center;
    font-variant-numeric: tabular-nums;
}

/* ── Content Area ───────────────────────────────────── */
.content {
    max-width: 1320px;
    margin: 0 auto;
    padding: 24px 32px 48px;
}

.tab-panel { display: none; }
.tab-panel.active { display: block; }

/* ── Dashboard ──────────────────────────────────────── */
.page-head {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 4px 16px;
    margin-bottom: 20px;
}
.page-title { font-size: 1.4rem; font-weight: 600; line-height: 1.2; }
.page-meta { font-size: .875rem; color: var(--text3); font-family: var(--mono); display: flex; flex-wrap: wrap; gap: 4px 16px; }
.status-pill {
    display: inline-flex; align-items: center; gap: 6px;
    font-size: .8rem; font-weight: 500; color: var(--green);
    font-family: var(--sans);
}
.status-pill::before { content: ''; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }

.stat-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    gap: 12px;
    margin-bottom: 24px;
}
.stat-grid-main { grid-template-columns: repeat(3, 1fr); margin-bottom: 12px; }
.stat-grid-minor { grid-template-columns: repeat(5, 1fr); }

.stat-card {
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    padding: 20px;
    position: relative;
    transition: border-color .15s var(--ease);
}
.stat-card.clickable { cursor: pointer; }
.stat-card.clickable:hover { border-color: var(--border); }
.stat-grid-minor .stat-card { padding: 16px; }

.stat-label {
    font-size: .875rem;
    font-weight: 500;
    color: var(--text2);
    margin-bottom: 8px;
    display: flex;
    align-items: center;
    gap: 8px;
}

.stat-label .indicator, .indicator {
    display: inline-block;
    width: 8px; height: 8px;
    border-radius: 50%;
    background: var(--green);
    flex-shrink: 0;
}

.stat-value {
    font-size: 1.75rem;
    font-weight: 600;
    line-height: 1.1;
    margin-bottom: 4px;
    font-variant-numeric: tabular-nums;
}
.stat-grid-minor .stat-value { font-size: 1.4rem; }

.stat-sub {
    font-size: .8rem;
    color: var(--text3);
    font-family: var(--mono);
}

.chart-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px; }
.chart-card {
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    padding: 16px;
}
.chart-head { display: flex; align-items: baseline; gap: 8px; margin-bottom: 8px; font-size: .875rem; font-weight: 500; color: var(--text2); }
.chart-val { margin-left: auto; font-family: var(--mono); font-size: .875rem; color: var(--text); font-variant-numeric: tabular-nums; }
.chart-box { height: 88px; }

/* ── Panels (generic card with header) ──────────────── */
.panel {
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    overflow: hidden;
    margin-bottom: 16px;
}
.panel-head {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 12px 16px;
    min-height: 52px;
    border-bottom: 1px solid var(--border-subtle);
    font-size: .934rem;
    font-weight: 600;
}
.panel-head .spacer { flex: 1; }
.panel-head svg { color: var(--text3); flex-shrink: 0; }
.panel-body { padding: 16px; }

.note {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    padding: 12px 16px;
    margin-bottom: 16px;
    font-size: .875rem;
    color: var(--text2);
    line-height: 1.5;
}
.note svg { flex-shrink: 0; margin-top: 2px; color: var(--text3); }

.toggle-head { cursor: pointer; border-bottom: none; }
.toggle-head + div:not([style*="display:none"]) { border-top: 1px solid var(--border-subtle); }
.chev { color: var(--text3); transition: transform .2s var(--ease); flex-shrink: 0; }

.flow-line {
    margin: 12px 0;
    padding: 8px 12px;
    background: var(--bg2);
    border-radius: 8px;
    font-family: var(--mono);
    font-size: .8rem;
    color: var(--text2);
}
.check-list { display: flex; flex-direction: column; gap: 4px; margin-top: 8px; }
.check-list > div { display: flex; align-items: flex-start; gap: 8px; }
.check-list > div::before {
    content: '';
    width: 14px; height: 14px; flex-shrink: 0; margin-top: 4px;
    background: var(--green);
    -webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='20 6 9 17 4 12'/%3E%3C/svg%3E") center/contain no-repeat;
            mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='black' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='20 6 9 17 4 12'/%3E%3C/svg%3E") center/contain no-repeat;
}
.tip {
    margin-top: 12px;
    padding: 8px 12px;
    background: var(--bg2);
    border: 1px solid var(--border-subtle);
    border-radius: 8px;
    font-size: .8rem;
}
.tip strong { color: var(--text); }

/* ── Progress Bars ──────────────────────────────────── */
.progress-wrap {
    margin-top: 12px;
    background: rgba(255,255,255,.06);
    border-radius: 4px;
    height: 6px;
    overflow: hidden;
}
.progress-bar {
    height: 100%;
    border-radius: 4px;
    background: var(--text2);
}
.progress-bar.green { background: var(--text2); }
.progress-bar.red { background: var(--red); }
.progress-bar.blue { background: var(--text2); }

/* ── Section Headers ────────────────────────────────── */
.section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
}
.section-head > div:last-child { display: flex; gap: 8px; flex-wrap: wrap; }

.section-title {
    font-size: 1.067rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 8px;
}
.section-title svg { color: var(--text3); }

.count, .section-title .count {
    font-family: var(--mono);
    font-size: .8rem;
    font-weight: 500;
    color: var(--text2);
    background: var(--surface-2);
    padding: 1px 8px;
    border-radius: 6px;
    font-variant-numeric: tabular-nums;
}

/* ── Tables / Lists ─────────────────────────────────── */
.data-table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    overflow: hidden;
}

.data-table th {
    text-align: left;
    padding: 10px 16px;
    font-size: .8rem;
    font-weight: 500;
    color: var(--text3);
    background: var(--bg2);
    border-bottom: 1px solid var(--border-subtle);
}

.data-table td {
    padding: 12px 16px;
    font-size: .875rem;
    border-bottom: 1px solid var(--border-subtle);
    vertical-align: middle;
    font-variant-numeric: tabular-nums;
}

.data-table tr:last-child td { border-bottom: none; }
.data-table tbody tr:hover td { background: rgba(255,255,255,.02); }

/* ── Tags / Badges ──────────────────────────────────── */
.tag {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: .8rem;
    font-weight: 500;
    font-family: var(--mono);
    padding: 2px 8px;
    border-radius: 6px;
    white-space: nowrap;
}
.tag-green { background: var(--green-dim); color: var(--green); }
.tag-red { background: var(--red-dim); color: var(--red); }
.tag-yellow { background: var(--yellow-dim); color: var(--yellow); }
.tag-blue { background: var(--blue-dim); color: var(--blue); }
.tag-accent { background: var(--accent-dim); color: var(--accent); }
.tag-muted { background: var(--surface-2); color: var(--text2); }

.ip-tag {
    font-family: var(--mono);
    font-size: .875rem;
    color: var(--text);
}

/* ── Buttons ────────────────────────────────────────── */
.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    min-height: 36px;
    padding: 0 14px;
    border-radius: var(--radius-sm);
    font-size: .875rem;
    font-weight: 500;
    font-family: var(--sans);
    border: 1px solid var(--border);
    background: var(--surface-2);
    color: var(--text);
    cursor: pointer;
    transition: background-color .15s var(--ease), border-color .15s var(--ease), color .15s var(--ease);
    white-space: nowrap;
    touch-action: manipulation;
}
.btn:hover { background: #2b2c31; border-color: rgba(255,255,255,.18); }
.btn:active { transform: translateY(1px); }
.btn:disabled, .btn[disabled] { opacity: .5; cursor: not-allowed; }

.btn-accent {
    background: var(--accent);
    color: var(--accent-ink);
    border-color: var(--accent);
    font-weight: 600;
}
.btn-accent:hover { background: #ff6d1f; border-color: #ff6d1f; }

.btn-sm { min-height: 32px; padding: 0 10px; font-size: .8rem; }

/* Secondary actions: neutral button, meaning carried by the label */
.btn-green { color: var(--text); }
.btn-red { color: var(--red); border-color: rgba(240,107,116,.35); background: transparent; }
.btn-red:hover { background: var(--red-dim); border-color: var(--red); }
.btn-yellow { color: var(--yellow); border-color: rgba(227,182,79,.35); background: transparent; }

/* ── Forms / Inputs ─────────────────────────────────── */
.form-group { margin-bottom: 16px; }
.form-label {
    display: block;
    font-size: .875rem;
    font-weight: 500;
    color: var(--text2);
    margin-bottom: 6px;
}

.form-input, .form-select, .form-textarea {
    width: 100%;
    min-height: 38px;
    padding: 8px 12px;
    background: var(--bg2);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    color: var(--text);
    font-family: var(--mono);
    font-size: .875rem;
    transition: border-color .15s var(--ease);
    outline: none;
}
.form-input:focus, .form-textarea:focus, .form-select:focus {
    border-color: var(--accent);
    box-shadow: 0 0 0 3px var(--accent-dim);
}
.form-input::placeholder, .form-textarea::placeholder { color: var(--text3); }

.form-textarea {
    min-height: 300px;
    resize: vertical;
    line-height: 1.5;
}

.form-hint {
    font-size: .8rem;
    color: var(--text3);
    margin-top: 4px;
}

.form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
}

.form-check {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: .875rem;
    color: var(--text2);
    cursor: pointer;
}
.form-check input[type="checkbox"], input[type="checkbox"] {
    width: 16px; height: 16px;
    accent-color: var(--accent);
}
select { color-scheme: dark; }

/* ── Modal ──────────────────────────────────────────── */
.modal-overlay {
    display: none;
    position: fixed; inset: 0;
    background: rgba(0,0,0,.6);
    z-index: 200;
    align-items: center;
    justify-content: center;
    padding: 24px;
}
.modal-overlay.active { display: flex; }

.modal {
    background: var(--surface-solid);
    border: 1px solid var(--border-subtle);
    border-radius: 14px;
    width: 100%;
    max-width: 700px;
    max-height: 85vh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow: 0 16px 48px rgba(0,0,0,.45);
    animation: modalIn .18s var(--ease);
}

@keyframes modalIn {
    from { opacity: 0; transform: translateY(6px); }
}

.modal-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border-subtle);
    flex-shrink: 0;
}

.modal-title { font-size: 1rem; font-weight: 600; }

.modal-close {
    width: 32px; height: 32px;
    border-radius: 8px;
    border: none;
    background: transparent;
    color: var(--text3);
    cursor: pointer;
    font-size: 1.25rem;
    line-height: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition: color .15s var(--ease), background-color .15s var(--ease);
}
.modal-close:hover { color: var(--text); background: var(--surface-2); }

.modal-body {
    padding: 20px;
    overflow-y: auto;
    min-height: 0;
    font-size: .875rem;
}
.modal-foot {
    padding: 12px 20px;
    border-top: 1px solid var(--border-subtle);
    display: flex;
    gap: 8px;
    justify-content: flex-end;
    flex-shrink: 0;
    background: var(--surface-solid);
}

/* ── Log Viewer ─────────────────────────────────────── */
.log-viewer {
    background: var(--bg2);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    padding: 16px;
    max-height: 400px;
    overflow-y: auto;
    font-family: var(--mono);
    font-size: .8rem;
    line-height: 1.7;
    color: var(--text2);
}

.log-line { padding: 1px 0; }
.log-line:hover { color: var(--text); }
.log-line .log-ban { color: var(--red); font-weight: 600; }
.log-line .log-unban { color: var(--green); font-weight: 600; }
.log-line .log-found { color: var(--yellow); }
.log-line .log-ts { color: var(--text3); }

/* ── Jail Cards ─────────────────────────────────────── */
.jail-grid { display: flex; flex-direction: column; gap: 12px; }

.jail-card {
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    overflow: hidden;
}

.jail-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px 16px;
    padding: 16px 20px;
    border-bottom: 1px solid var(--border-subtle);
}

.jail-name {
    font-family: var(--mono);
    font-size: .934rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 10px;
}

.jail-stats {
    display: flex;
    gap: 16px;
    font-size: .8rem;
    color: var(--text3);
    font-family: var(--mono);
}

.jail-stats span { display: flex; align-items: center; gap: 4px; }

.jail-body { padding: 16px 20px; }
.jail-body:empty { display: none; }

.banned-list { display: flex; flex-wrap: wrap; gap: 8px; }

.banned-ip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: var(--red-dim);
    border: 1px solid rgba(240,107,116,.2);
    border-radius: var(--radius-sm);
    padding: 4px 4px 4px 12px;
    font-family: var(--mono);
    font-size: .875rem;
    color: var(--text);
}

.banned-ip .unban-btn {
    width: 28px; height: 28px;
    border-radius: 6px;
    border: 1px solid var(--border);
    background: var(--surface-2);
    color: var(--text2);
    cursor: pointer;
    font-size: .8rem;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: color .15s var(--ease), border-color .15s var(--ease);
}
.banned-ip .unban-btn:hover { border-color: var(--green); color: var(--green); }

/* ── Nginx Site Cards ───────────────────────────────── */
.site-grid { display: flex; flex-direction: column; gap: 8px; }
.updates-card {
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
}
.updates-card-body { padding: 16px; }
.updates-banner {
    display: none;
    border-radius: var(--radius);
    padding: 12px 16px;
    margin-bottom: 12px;
    font-size: .875rem;
}
.updates-banner-danger { background: var(--surface); border: 1px solid rgba(240,107,116,.35); }
.updates-banner-warn { background: var(--surface); border: 1px solid rgba(227,182,79,.35); }
.updates-banner-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}
.updates-banner-icon {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.updates-banner-icon-danger { background: var(--red-dim); }
.updates-banner-icon-warn { background: var(--yellow-dim); }
.updates-status { padding: 16px; margin-bottom: 12px; }
.updates-status-row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}
.updates-status-icon {
    width: 40px;
    height: 40px;
    border-radius: 10px;
    background: var(--surface-2);
    display: flex;
    align-items: center;
    justify-content: center;
}
.updates-status-text { font-size: .934rem; font-weight: 600; }
.updates-status-sub { font-size: .8rem; color: var(--text3); }
.updates-output {
    display: none;
    margin-top: 12px;
    background: var(--bg2);
    border-radius: var(--radius-sm);
    padding: 12px;
    font-family: var(--mono);
    font-size: .8rem;
    max-height: 220px;
    overflow-y: auto;
    white-space: pre-wrap;
    color: var(--text2);
}
.updates-loader {
    color: var(--text3);
    display: flex;
    align-items: center;
    gap: 8px;
}
.updates-section-title {
    padding: 12px 16px;
    min-height: 52px;
    border-bottom: 1px solid var(--border-subtle);
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.updates-section-title svg, .updates-grid-col > div:first-child svg { color: var(--text3); }
.updates-section-title, .updates-grid-col > div:first-child { font-size: .934rem; font-weight: 600; }
.updates-inline-note { font-size: .8rem; font-weight: 400; color: var(--text3); margin-left: auto; }
.updates-grid {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}
.updates-grid-col {
    flex: 1;
    min-width: 280px;
    padding: 16px;
}
.updates-schedule, .updates-schedule-wide {
    margin-top: 8px;
    display: flex;
    gap: 8px;
    align-items: center;
    font-size: .8rem;
    flex-wrap: wrap;
    opacity: .45;
    pointer-events: none;
}
.updates-select {
    background: var(--bg2);
    border: 1px solid var(--border);
    border-radius: 6px;
    padding: 4px 8px;
    font-size: .8rem;
    color: var(--text);
}
.updates-select-compact { padding: 4px 6px; }

.site-row {
    display: flex;
    align-items: center;
    gap: 16px;
    background: var(--surface);
    border: 1px solid var(--border-subtle);
    border-radius: var(--radius);
    padding: 16px 20px;
    transition: border-color .15s var(--ease);
}
.site-row:hover { border-color: var(--border); }

.site-domain {
    flex: 1;
    font-weight: 600;
    font-size: .934rem;
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.site-domain .domains { display: flex; flex-wrap: wrap; gap: 4px; }

.site-target {
    font-family: var(--mono);
    font-size: .875rem;
    color: var(--text2);
    min-width: 180px;
}

.site-actions { display: flex; gap: 8px; flex-shrink: 0; flex-wrap: wrap; }

/* ── Toasts (bottom right stack) ────────────────────── */
.toast-container {
    position: fixed;
    right: 24px; bottom: 24px;
    z-index: 400;
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 8px;
    pointer-events: none;
}

.toast {
    pointer-events: auto;
    background: var(--surface-solid);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 12px 14px;
    font-size: .875rem;
    line-height: 1.4;
    color: var(--text);
    box-shadow: 0 8px 24px rgba(0,0,0,.35);
    display: flex;
    align-items: flex-start;
    gap: 10px;
    width: 356px;
    max-width: calc(100vw - 32px);
    animation: toastIn .2s var(--ease);
}
.toast svg { flex-shrink: 0; margin-top: 1px; }
.toast span { overflow-wrap: anywhere; }
.toast.leaving { animation: toastOut .15s ease-in forwards; }

@keyframes toastIn { from { opacity: 0; transform: translateY(8px); } }
@keyframes toastOut { to { opacity: 0; transform: translateY(4px); } }

/* ── Command palette ────────────────────────────────── */
.cmdk-overlay {
    display: none;
    position: fixed; inset: 0;
    z-index: 500;
    background: rgba(0,0,0,.55);
    padding: 12vh 16px 16px;
    justify-content: center;
    align-items: flex-start;
}
.cmdk-overlay.active { display: flex; }
.cmdk {
    width: 100%;
    max-width: 560px;
    background: var(--surface-solid);
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: 0 16px 48px rgba(0,0,0,.5);
    overflow: hidden;
    animation: modalIn .15s var(--ease);
}
.cmdk-input-row { display: flex; align-items: center; gap: 10px; padding: 0 16px; border-bottom: 1px solid var(--border-subtle); color: var(--text3); }
.cmdk-input {
    flex: 1;
    height: 52px;
    background: transparent;
    border: none;
    outline: none;
    color: var(--text);
    font: inherit;
    font-size: 1rem;
}
.cmdk-input::placeholder { color: var(--text3); }
.cmdk-list { max-height: min(360px, 55vh); overflow-y: auto; padding: 8px; }
.cmdk-group { font-size: .8rem; color: var(--text3); padding: 8px 8px 4px; }
.cmdk-item {
    display: flex; align-items: center; gap: 10px;
    width: 100%;
    min-height: 40px;
    padding: 0 10px;
    border-radius: 8px;
    border: none;
    background: none;
    color: var(--text);
    font: inherit;
    font-size: .934rem;
    text-align: left;
    cursor: pointer;
}
.cmdk-item svg { color: var(--text3); flex-shrink: 0; }
.cmdk-item .cmdk-hint { margin-left: auto; font-size: .8rem; color: var(--text3); }
.cmdk-item[aria-selected="true"] { background: var(--surface-2); }
.cmdk-item[aria-selected="true"] svg { color: var(--text); }
.cmdk-empty { padding: 24px; text-align: center; color: var(--text3); font-size: .875rem; }
.cmdk-foot { display: flex; gap: 16px; padding: 8px 16px; border-top: 1px solid var(--border-subtle); font-size: .8rem; color: var(--text3); }
.cmdk-foot span { display: flex; align-items: center; gap: 6px; }

/* ── Empty State ────────────────────────────────────── */
.empty {
    text-align: center;
    padding: 48px 24px;
    color: var(--text3);
    font-size: .875rem;
}

/* ── Loading ────────────────────────────────────────── */
.skeleton { background: var(--surface-2); border-radius: var(--radius-sm); }
.spinner-small, .loading-spinner {
    display: inline-block;
    width: 14px; height: 14px;
    border: 2px solid var(--border);
    border-top-color: var(--text2);
    border-radius: 50%;
    animation: spin .8s linear infinite;
    vertical-align: middle;
    flex-shrink: 0;
}
@keyframes spin { to { transform: rotate(360deg); } }

.sub-tabs { display:flex; gap:4px; margin-bottom:20px; border-bottom:1px solid var(--border-subtle); overflow-x:auto; scrollbar-width:none; }
.sub-tabs::-webkit-scrollbar { display:none; }
.sub-tab { padding:10px 12px; font-size:.875rem; font-weight:500; color:var(--text2); background:none; border:none; border-bottom:2px solid transparent; margin-bottom:-1px; cursor:pointer; white-space:nowrap; font-family:var(--sans); transition:color .15s var(--ease), border-color .15s var(--ease) }
.sub-tab:hover { color:var(--text) }
.sub-tab.active { color:var(--text); border-bottom-color:var(--accent) }
.sub-panel { display:none }
.sub-panel.active { display:block }

.seg { display:flex; gap:2px; background:var(--surface); border:1px solid var(--border-subtle); border-radius:10px; padding:3px; overflow-x:auto; scrollbar-width:none; }
.seg .btn { border:none; background:transparent; color:var(--text2); min-height:30px; }
.seg .btn:hover { color:var(--text); background:var(--surface-2); }
.seg .btn.active { background:var(--surface-2) !important; color:var(--text) !important; }

.form-input option, select.form-input option { background:var(--surface-solid); color:var(--text) }
.help-section.open .help-arrow { transform:rotate(180deg) }
.help-head { padding:12px 16px; display:flex; align-items:center; gap:12px; cursor:pointer; min-height:52px; }
.help-head:hover { background: rgba(255,255,255,.02); }
.help-head .help-icon { width:32px; height:32px; border-radius:8px; background:var(--surface-2); color:var(--text2); display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.help-body { font-size:.875rem; color:var(--text2); line-height:1.6; }
.help-body h4 { font-size:.934rem; font-weight:600; color:var(--text); margin:16px 0 6px }
.help-body ul, .help-body ol { margin:6px 0; padding-left:20px }
.help-body li { margin:4px 0 }
.help-body p { margin:6px 0 }
.help-body code { font-size:.8rem; background:var(--surface-2); padding:1px 4px; border-radius:4px; }
.help-body mark { background:var(--accent-dim); color:var(--text); padding:0 2px; border-radius:2px }

.site-footer {
    max-width: 1320px;
    margin: 0 auto;
    padding: 20px 32px 32px;
    border-top: 1px solid var(--border-subtle);
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    font-size: .8rem;
    color: var(--text3);
}
.site-footer a { color: var(--text3); text-decoration: none; }
.site-footer a:hover { color: var(--text); }

/* ── Responsive ─────────────────────────────────────── */
@media (max-width: 1440px) {
    .topbar-host, .topbar-user { display: none; }
}
@media (max-width: 1100px) {
    .stat-grid-minor { grid-template-columns: repeat(3, 1fr); }
}
@media (max-width: 1280px) {
    .cmdk-trigger .cmdk-label, .cmdk-trigger .kbd { display: none; }
    .cmdk-trigger { width: 32px; padding: 0; justify-content: center; }
}
/* Two-row top bar: actions on top, the tab bar scrolls sideways below */
@media (max-width: 1080px) {
    .topbar {
        flex-wrap: wrap;
        height: auto;
        padding: 8px 16px 0;
        row-gap: 4px;
    }
    .topbar-brand { flex: 1; min-height: 40px; }
    .topbar-nav {
        order: 3;
        flex: 1 0 100%;
        overflow-x: auto;
        scroll-snap-type: x proximity;
        scrollbar-width: thin;
        scrollbar-color: rgba(255,255,255,.22) transparent;
        margin: 0 -16px;
        padding: 0 16px 8px;
    }
    .topbar-nav::-webkit-scrollbar { display: block; height: 3px; }
    .topbar-nav::-webkit-scrollbar-thumb { background: rgba(255,255,255,.22); border-radius: 2px; }
    .nav-tab { scroll-snap-align: start; height: 40px; padding: 0 12px; }
    .topbar-nav { scroll-padding-inline: 16px; }
}
@media (max-width: 768px) {
    .nav-tab .tab-icon { display: none; }
    .topbar-actions .icon-link.desktop-only { display: none; }
    .content { padding: 16px 16px 32px; }
    .site-footer { padding: 16px; }
    .stat-grid, .stat-grid-main { grid-template-columns: 1fr 1fr; }
    .stat-grid-main .stat-card:first-child { grid-column: 1 / -1; }
    .stat-grid-minor { grid-template-columns: 1fr 1fr; }
    .chart-grid { grid-template-columns: 1fr; }
    .chart-box { height: 64px; }
    .stat-grid-minor .stat-card:last-child:nth-child(odd) { grid-column: 1 / -1; }
    .page-title { font-size: 1.2rem; }
    .form-row { grid-template-columns: 1fr; }
    .site-row { flex-direction: column; align-items: flex-start; }
    .site-target { min-width: 0; }
    .toast-container { right: 16px; left: 16px; bottom: 16px; align-items: stretch; }
    .toast { width: auto; max-width: none; }
    .section-head > div:last-child { width: 100%; }
    .seg { width: 100%; }
    .seg .btn { flex: 1 0 auto; }
}

/* Bottom sheet on phones */
@media (max-width: 640px) {
    .modal-overlay { align-items: flex-end; padding: 0; }
    .modal {
        max-width: 100% !important;
        width: 100% !important;
        max-height: 90vh;
        max-height: 90dvh;
        border-radius: 16px 16px 0 0;
        border-bottom: none;
        animation: sheetIn .28s cubic-bezier(.32,.72,0,1);
        padding-bottom: env(safe-area-inset-bottom);
    }
    .modal::before {
        content: '';
        display: block;
        flex-shrink: 0;
        width: 40px; height: 4px;
        border-radius: 2px;
        background: rgba(255,255,255,.22);
        margin: 8px auto 0;
    }
    .modal-head { padding: 12px 16px; touch-action: none; }
    .modal-body { padding: 16px; }
    .modal-foot { padding: 12px 16px; flex-wrap: wrap; }
    .modal-foot .btn { flex: 1 1 auto; }
    .cmdk-overlay { padding-top: 16px; }
}
@keyframes sheetIn { from { transform: translateY(100%); } }

@media (prefers-reduced-motion: reduce) {
    *, *::before, *::after { animation-duration: .01ms !important; transition-duration: .01ms !important; }
}

/* ── Scrollbar ──────────────────────────────────────── */
::-webkit-scrollbar { width: 8px; height: 8px; }
::-webkit-scrollbar-track { background: transparent; }
::-webkit-scrollbar-thumb { background: rgba(255,255,255,.12); border-radius: 4px; }
::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,.2); }
</style>
</head>
<body>

<div class="app">
    <!-- ─ Topbar ──────────────────────────────────────── -->
    <header class="topbar">
        <div class="topbar-brand">
            <div class="brand-mark" aria-hidden="true">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            </div>
            <span><?= APP_NAME ?></span>
        </div>
        <nav class="topbar-nav" id="topNavTabs" aria-label="<?= $lang === 'de' ? 'Bereiche' : 'Sections' ?>">
            <button class="nav-tab active" data-tab="dashboard">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                <span class="tab-text"><?= __('tab_dashboard') ?></span>
            </button>
            <button class="nav-tab" data-tab="security">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                <span class="tab-text"><?= __('tab_security') ?></span>
                <span class="badge" id="secBadge" style="display:none" title="<?= $lang === 'de' ? 'Offene Risiken' : 'Open risks' ?>">0</span>
                <span class="badge" id="f2bBadge" style="display:none" title="<?= $lang === 'de' ? 'Gesperrte IPs' : 'Banned IPs' ?>">0</span>
            </button>
            <button class="nav-tab" data-tab="network">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                <span class="tab-text"><?= $lang === 'de' ? 'Netzwerk' : 'Network' ?></span>
            </button>
            <button class="nav-tab" data-tab="zfs">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                <span class="tab-text">ZFS</span>
            </button>
            <button class="nav-tab" data-tab="system">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span class="tab-text">Updates</span>
            </button>
            <button class="nav-tab" data-tab="help">
                <svg class="tab-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span class="tab-text"><?= __('tab_help') ?></span>
            </button>
        </nav>
        <div class="topbar-actions">
            <button type="button" class="cmdk-trigger" onclick="cmdkOpen()" aria-label="<?= $lang === 'de' ? 'Befehle öffnen' : 'Open commands' ?>" title="<?= $lang === 'de' ? 'Springen zu …' : 'Jump to …' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="20" y1="20" x2="16.65" y2="16.65"/></svg>
                <span class="cmdk-label"><?= $lang === 'de' ? 'Springen zu' : 'Jump to' ?></span>
                <span class="kbd" id="cmdkKbd">Ctrl K</span>
            </button>
            <div class="topbar-host" id="hostLabel" title="Host">---</div>
            <div class="lang-switch" role="group" aria-label="<?= $lang === 'de' ? 'Sprache' : 'Language' ?>">
                <a href="?lang=de"<?= $lang === 'de' ? ' class="active" aria-current="true"' : '' ?>>DE</a>
                <a href="?lang=en"<?= $lang === 'en' ? ' class="active" aria-current="true"' : '' ?>>EN</a>
            </div>
            <span class="topbar-user"><?= htmlspecialchars($_SESSION['auth_user'] ?? 'admin') ?></span>
            <a class="icon-link desktop-only" href="https://github.com/floppy007/floppyops-lite/issues/new?template=bug_report.md" target="_blank" rel="noopener" title="<?= $lang === 'de' ? 'Fehler melden' : 'Report a bug' ?>" aria-label="<?= $lang === 'de' ? 'Fehler melden' : 'Report a bug' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2l1.88 1.88M14.12 3.88L16 2M9 7.13v-1a3.003 3.003 0 116 0v1"/><path d="M12 20c-3.3 0-6-2.7-6-6v-3a6 6 0 0112 0v3c0 3.3-2.7 6-6 6z"/><path d="M12 20v2M8.5 15h.01M15.5 15h.01"/></svg>
            </a>
            <a class="icon-link desktop-only" href="https://github.com/floppy007/floppyops-lite/issues/new?template=feature_request.md" target="_blank" rel="noopener" title="<?= $lang === 'de' ? 'Funktion vorschlagen' : 'Suggest a feature' ?>" aria-label="<?= $lang === 'de' ? 'Funktion vorschlagen' : 'Suggest a feature' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2L2 7l10 5 10-5-10-5z"/><path d="M2 17l10 5 10-5"/><path d="M2 12l10 5 10-5"/></svg>
            </a>
            <a class="icon-link" id="logoutLink" href="?logout=1&amp;t=<?= htmlspecialchars($_SESSION['csrf'] ?? '') ?>" title="<?= $lang === 'de' ? 'Abmelden' : 'Log out' ?>" aria-label="<?= $lang === 'de' ? 'Abmelden' : 'Log out' ?>">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            </a>
        </div>
    </header>
    <!-- ─ Content ─────────────────────────────────────── -->
    <div class="content">
<?php if (!is_file(ROOT_HELPER)): ?>
        <div class="updates-banner updates-banner-danger" role="alert" style="display:block">
            <strong><?= __('root_helper_missing_title') ?></strong>
            <?= __('root_helper_missing_text') ?>
            <code>bash <?= htmlspecialchars(__DIR__ . '/update.sh') ?></code>
        </div>
<?php endif; ?>

        <!-- Dashboard -->
        <div class="tab-panel active" id="panel-dashboard">
            <div class="page-head">
                <h1 class="page-title" id="sHostname">---</h1>
                <div class="page-meta">
                    <span title="Kernel" id="sKernel">---</span>
                    <span><?= __('uptime') ?> <span id="sUptime">---</span></span>
                    <span id="sUptimeSince">---</span>
                </div>
            </div>
            <div class="stat-grid stat-grid-main" id="statsGrid">
                <div class="stat-card">
                    <div class="stat-label"><?= __('cpu_load') ?></div>
                    <div class="stat-value" id="sLoad">---</div>
                    <div class="stat-sub" id="sLoadSub">---</div>
                    <div class="progress-wrap"><div class="progress-bar blue" id="sLoadBar" style="width:0"></div></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label"><?= __('memory') ?></div>
                    <div class="stat-value" id="sMem">---</div>
                    <div class="stat-sub" id="sMemSub">---</div>
                    <div class="progress-wrap"><div class="progress-bar" id="sMemBar" style="width:0"></div></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label"><?= __('disk') ?> /</div>
                    <div class="stat-value" id="sDisk">---</div>
                    <div class="stat-sub" id="sDiskSub">---</div>
                    <div class="progress-wrap"><div class="progress-bar green" id="sDiskBar" style="width:0"></div></div>
                </div>
            </div>
            <div class="stat-grid stat-grid-minor">
                <div class="stat-card">
                    <div class="stat-label">Fail2ban <?= __('jails') ?></div>
                    <div class="stat-value" id="sF2bJails">---</div>
                    <div class="stat-sub"><?= __('active') ?> <?= __('jails') ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label"><?= __('banned_ips') ?></div>
                    <div class="stat-value" id="sF2bBanned">---</div>
                    <div class="stat-sub"><?= __('blocked') ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label"><?= __('nginx_sites') ?></div>
                    <div class="stat-value" id="sNginxSites">---</div>
                    <div class="stat-sub"><?= __('active_sites') ?></div>
                </div>
                <div class="stat-card clickable" role="button" tabindex="0" onclick="switchTab('system')" onkeydown="if(event.key==='Enter')switchTab('system')">
                    <div class="stat-label"><?= __('updates_title') ?></div>
                    <div class="stat-value" id="sUpdates">---</div>
                    <div class="stat-sub"><?= __('updates_available_short') ?></div>
                </div>
                <div class="stat-card">
                    <div class="stat-label">Subscription</div>
                    <div class="stat-value" id="sSub">---</div>
                    <div class="stat-sub" id="sSubLevel">---</div>
                </div>
            </div>
            <!-- Live Charts -->
            <div class="chart-grid">
                <div class="chart-card">
                    <div class="chart-head">CPU <span class="chart-val" id="chartCpuVal">0%</span></div>
                    <div class="chart-box"><canvas id="chartCpu" aria-label="CPU"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-head">RAM <span class="chart-val" id="chartMemVal">0%</span></div>
                    <div class="chart-box"><canvas id="chartMem" aria-label="RAM"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-head"><?= $lang === 'de' ? 'Netzwerk' : 'Network' ?> <span class="chart-val" id="chartNetVal">0 B/s</span></div>
                    <div class="chart-box"><canvas id="chartNet" aria-label="Network"></canvas></div>
                </div>
                <div class="chart-card">
                    <div class="chart-head">Disk I/O <span class="chart-val" id="chartDiskVal">0 B/s</span></div>
                    <div class="chart-box"><canvas id="chartDisk" aria-label="Disk I/O"></canvas></div>
                </div>
            </div>
            <!-- VM/CT Status Widget -->
            <div class="panel">
                <div class="panel-head">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/></svg>
                    <?= $lang === 'de' ? 'VMs und Container' : 'VMs and containers' ?>
                    <span class="count" id="pveVmCount">0</span>
                    <span class="spacer"></span>
                    <button class="btn btn-sm" onclick="loadDashboardVms()" title="<?= __('refresh') ?>" aria-label="<?= __('refresh') ?>">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        <?= __('refresh') ?>
                    </button>
                </div>
                <div class="panel-body" id="dashVmList" style="font-size:.875rem;color:var(--text3)"><?= __('loading') ?></div>
            </div>
        </div>
        <!-- Security (grouped: Firewall Templates, Port-Scan/Rules, Fail2ban) -->
        <div class="tab-panel" id="panel-security">
            <div class="sub-tabs" id="secSubTabs">
                <button class="sub-tab active" onclick="switchSubTab('security','firewall')"><?= __('fw_templates') ?></button>
                <button class="sub-tab" onclick="switchSubTab('security','portscan')"><?= __('sec_title') ?></button>
                <button class="sub-tab" onclick="switchSubTab('security','fail2ban')">Fail2ban</button>
            </div>

            <!-- Sub: Firewall Templates -->
            <div class="sub-panel active" id="sub-security-firewall">
                <div class="note">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="2" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><?= __('fw_templates_desc') ?></span>
                </div>
                <div style="display:flex;justify-content:flex-end;margin-bottom:10px"><button class="btn btn-sm btn-green" onclick="fwOpenBuilder()">+ <?= __('fw_create_custom') ?></button></div>
                <div id="fwTemplateGrid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;margin-bottom:16px"></div>

                <!-- VM/CT Firewall -->
                <div class="panel">
                    <div class="panel-head" style="justify-content:space-between">
                        <div style="display:flex;align-items:center;gap:8px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                            <span><?= __('fw_vm_firewall') ?></span>
                        </div>
                        <button class="btn btn-sm" onclick="loadFwVmList()"><?= __('refresh') ?></button>
                    </div>
                    <div id="fwVmList" style="font-size:.875rem;padding:16px;text-align:center;color:var(--text3)"><?= __('loading') ?></div>
                </div>
            </div>

            <!-- Sub: Fail2ban -->
            <div class="sub-panel" id="sub-security-fail2ban">
                <div class="section-head">
                    <div class="section-title">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        Jails <span class="count" id="jailCount">0</span>
                    </div>
                    <div style="display:flex;gap:6px">
                        <button class="btn btn-sm" onclick="showF2bConfig('jail.local')" title="jail.local bearbeiten">Config</button>
                        <button class="btn btn-sm" onclick="loadF2b()">Aktualisieren</button>
                    </div>
                </div>
                <div class="jail-grid" id="jailGrid"></div>
                <div style="margin-top:32px">
                    <div class="section-head">
                        <div class="section-title">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                            Ban-Log
                        </div>
                    </div>
                    <div class="log-viewer" id="f2bLog">Laden...</div>
                </div>
            </div>

            <!-- Sub: Port-Scan / Host Firewall -->
            <div class="sub-panel" id="sub-security-portscan">
            <div class="section-head">
                <div class="section-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    <?= __('sec_title') ?> <span class="count" id="secRiskCount">0</span>
                </div>
                <button class="btn btn-sm" onclick="loadSecScan()"><?= __('refresh') ?></button>
            </div>

            <!-- Info -->
            <div class="note">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="2" style="flex-shrink:0;margin-top:1px"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <span><?= __('sec_info') ?></span>
            </div>

            <!-- Summary Cards -->
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:14px" id="secSummary"></div>

            <!-- Port Scan -->
            <div class="panel">
                <div class="panel-head">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <span><?= __('sec_open_ports') ?></span>
                </div>
                <div id="secPortList" style="font-size:.875rem"><?= __('sec_scanning') ?></div>
            </div>

            <!-- PVE Firewall -->
            <div class="panel">
                <div class="panel-head">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    <span><?= __('sec_pve_firewall') ?></span>
                </div>
                <div id="secFwStatus" style="padding:16px"><?= __('loading') ?></div>
            </div>

            <div class="panel">
                <div class="panel-head">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 5v14"/><path d="M5 12h14"/></svg>
                    <span><?= __('sec_public_access') ?></span>
                </div>
                <div id="secAccessToggles" style="padding:16px"><?= __('loading') ?></div>
            </div>

            <!-- Firewall Rules -->
            <div class="panel">
                <div class="panel-head" style="justify-content:space-between">
                    <div style="display:flex;align-items:center;gap:8px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                        <span><?= __('sec_fw_rules') ?></span>
                    </div>
                    <div style="display:flex;gap:6px">
                        <button class="btn btn-sm" onclick="secApplyDefaults()"><?= __('sec_default_rules') ?></button>
                        <button class="btn btn-sm btn-green" onclick="secAddRuleModal()">+ <?= __('sec_add_rule') ?></button>
                    </div>
                </div>
                <div id="secRuleList" style="font-size:.875rem"><?= __('loading') ?></div>
            </div>

            </div><!-- /sub-security-portscan -->
        </div><!-- /panel-security -->

        <!-- Network (grouped: Nginx, WireGuard) -->
        <div class="tab-panel" id="panel-network">
            <div class="sub-tabs" id="netSubTabs">
                <button class="sub-tab active" onclick="switchSubTab('network','nginx')"><?= __('tab_nginx') ?></button>
                <button class="sub-tab" onclick="switchSubTab('network','wireguard')"><?= __('tab_vpn') ?></button>
            </div>
            <div class="sub-panel active" id="sub-network-nginx">
            <div class="section-head">
                <div class="section-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                    <?= __('proxy_sites') ?>
                    <span class="count" id="siteCount">0</span>
                </div>
                <div style="display:flex;gap:8px">
                    <button class="btn btn-sm btn-accent" onclick="showAddSite()">+ <?= __('new_site') ?></button>
                    <button class="btn btn-sm" onclick="reloadNginx()"><?= __('reload_nginx') ?></button>
                </div>
            </div>
            <!-- Setup Guide -->
            <div class="panel">
                <div class="panel-head toggle-head" role="button" tabindex="0" onkeydown="if(event.key==='Enter')this.click()" onclick="var g=document.getElementById('nginxGuide');g.style.display=g.style.display==='none'?'':'none';if(g.style.display!=='none')loadNginxChecks()">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span style="flex:1"><?= $lang === 'de' ? 'Wie funktioniert der Reverse Proxy?' : 'How does the reverse proxy work?' ?></span>
                    <svg class="chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                </div>
                <div id="nginxGuide" style="display:none;padding:16px">
                    <div style="font-size:.875rem;color:var(--text2);line-height:1.6;margin-bottom:16px">
                        <?php if ($lang === 'de'): ?>
                        Nginx auf diesem Server empfängt alle HTTP/HTTPS-Anfragen und leitet sie an interne Container oder VMs weiter.
                        So können mehrere Webseiten/Apps auf einem Server laufen, jede mit eigener Domain und SSL-Zertifikat.
                        <div class="flow-line">
                            Browser -> <span style="color:var(--accent)">nginx (:443 SSL)</span> -> <span style="color:var(--green)">CT/VM (10.10.10.x:80)</span>
                        </div>
                        <?php else: ?>
                        Nginx on this server receives all HTTP/HTTPS requests and forwards them to internal containers or VMs.
                        Multiple websites/apps can run on one server, each with its own domain and SSL certificate.
                        <div class="flow-line">
                            Browser -> <span style="color:var(--accent)">nginx (:443 SSL)</span> -> <span style="color:var(--green)">CT/VM (10.10.10.x:80)</span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Status Checks -->
                    <div style="font-size:.8rem;font-weight:600;color:var(--text3);margin-bottom:8px"><?= $lang === 'de' ? 'System-Status' : 'System Status' ?></div>
                    <div id="nginxChecks" style="display:flex;flex-direction:column;gap:4px">
                        <div style="color:var(--text3);font-size:.8rem;padding:6px"><span class="loading-spinner" style="width:10px;height:10px;border-width:1.5px;margin-right:6px"></span> <?= $lang === 'de' ? 'Prüfe...' : 'Checking...' ?></div>
                    </div>
                </div>
            </div>
            <!-- SSL Health Check -->
            <div class="panel">
                <div class="panel-head" style="justify-content:space-between">
                    <div style="display:flex;align-items:center;gap:8px"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 12 15 16 10"/></svg>
                        <span><?= __('ssl_health') ?></span>
                        <span class="count" id="sslIssueCount" style="display:none">0</span>
                    </div>
                    <button class="btn btn-sm" onclick="loadSslHealth()"><?= __('refresh') ?></button>
                </div>
                <div id="sslHealthResult" style="font-size:.875rem;padding:16px;color:var(--text3)"><?= __('ssl_click_scan') ?></div>
            </div>

            <div class="site-grid" id="siteGrid"></div>
        </div>

            <div class="sub-panel" id="sub-network-wireguard">
            <div class="section-head">
                <div class="section-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 22c5.523 0 10-4.477 10-10S17.523 2 12 2 2 6.477 2 12s4.477 10 10 10z"/><path d="M16.24 7.76a6 6 0 0 1 0 8.49m-8.48-.01a6 6 0 0 1 0-8.49"/></svg>
                    VPN Tunnels
                    <span class="count" id="wgCount">0</span>
                </div>
                <div style="display:flex;gap:6px">
                    <button class="btn btn-sm btn-accent" onclick="wgWizardOpen()">+ <?= $lang === 'de' ? 'Neuer Tunnel' : 'New tunnel' ?></button>
                    <button class="btn btn-sm" onclick="wgOpenLxcRouteModal()">LXC Reachability</button>
                    <button class="btn btn-sm" onclick="wgImportOpen()"><?= $lang === 'de' ? 'Config importieren' : 'Import Config' ?></button>
                    <button class="btn btn-sm" onclick="loadWg()"><?= $lang === 'de' ? 'Aktualisieren' : 'Refresh' ?></button>
                </div>
            </div>
            <!-- Info Box -->
            <div class="panel">
                <div class="panel-head toggle-head" role="button" tabindex="0" onkeydown="if(event.key==='Enter')this.click()" onclick="var g=document.getElementById('wgGuide');g.style.display=g.style.display==='none'?'':'none'">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span style="flex:1"><?= $lang === 'de' ? 'Warum WireGuard VPN?' : 'Why WireGuard VPN?' ?></span>
                    <svg class="chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                </div>
                <div id="wgGuide" style="display:none;padding:16px;font-size:.875rem;color:var(--text2);line-height:1.6">
                    <?php if ($lang === 'de'): ?>
                    <strong style="color:var(--text)">Sichere Verbindung zu deinem Server</strong><br>
                    WireGuard erstellt einen verschlüsselten Tunnel zwischen deinem lokalen Netzwerk und dem Dedicated Server.
                    So erreichst du alle internen Dienste (CTs, VMs, PVE WebUI) sicher über das Internet, ohne Ports öffentlich freizugeben.

                    <div class="flow-line">
                        Büro/Zuhause (10.10.20.2) -> <span style="color:var(--accent)">WireGuard Tunnel</span> -> Dedicated Server (10.10.20.1) -> <span style="color:var(--green)">CTs (10.10.10.x)</span>
                    </div>

                    <strong style="color:var(--text)">Typische Einsatzszenarien:</strong>
                    <div class="check-list">
                        <div>PVE WebUI sicher erreichbar ohne öffentlichen Port 8006</div>
                        <div>Zugriff auf interne CTs/VMs von überall (Homeoffice, Mobil)</div>
                        <div>Site-to-Site VPN zwischen Standorten (z.B. Büro ↔ Rechenzentrum)</div>
                        <div>Backup-Traffic über verschlüsselte Verbindung (PBS, ZFS Replikation)</div>
                        <div>Monitoring & Management ohne öffentliche Angriffsfläche</div>
                    </div>

                    <div class="tip">
                        <strong>Tipp:</strong> Auf der Gegenstelle (Router/Gateway) muss ebenfalls WireGuard installiert und der Peer konfiguriert sein.
                        Der Wizard oben generiert die passende Remote-Config zum Kopieren.
                    </div>
                    <?php else: ?>
                    <strong style="color:var(--text)">Secure connection to your server</strong><br>
                    WireGuard creates an encrypted tunnel between your local network and the dedicated server.
                    Access all internal services (CTs, VMs, PVE WebUI) securely over the internet without exposing ports publicly.

                    <div class="flow-line">
                        Office/Home (10.10.20.2) -> <span style="color:var(--accent)">WireGuard Tunnel</span> -> Dedicated Server (10.10.20.1) -> <span style="color:var(--green)">CTs (10.10.10.x)</span>
                    </div>

                    <strong style="color:var(--text)">Typical use cases:</strong>
                    <div class="check-list">
                        <div>Secure PVE WebUI access without public port 8006</div>
                        <div>Access internal CTs/VMs from anywhere (home office, mobile)</div>
                        <div>Site-to-site VPN between locations (office <-> datacenter)</div>
                        <div>Backup traffic over encrypted connection (PBS, ZFS replication)</div>
                        <div>Monitoring & management without public attack surface</div>
                    </div>

                    <div class="tip">
                        <strong>Tip:</strong> The remote side (router/gateway) also needs WireGuard installed and the peer configured.
                        The wizard above generates the matching remote config for copying.
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Traffic Graph -->
            <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:14px 16px 8px;margin-bottom:16px">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
                    <div style="display:flex;align-items:center;gap:6px;font-size:.8rem;font-weight:600;color:var(--text3);">
                        <span class="indicator"></span> Live Traffic
                    </div>
                    <div style="display:flex;gap:16px;font-family:var(--mono);font-size:.8rem">
                        <span style="color:var(--text)" title="Empfangen / received">↓ RX <span id="wgGraphRx">---</span></span>
                        <span style="color:var(--text2)" title="Gesendet / sent">↑ TX <span id="wgGraphTx">---</span></span>
                    </div>
                </div>
                <div style="height:100px"><canvas id="wgCanvas"></canvas></div>
            </div>

            <div id="wgRestartBanner" style="display:none;background:rgba(227,182,79,.06);border:1px solid rgba(227,182,79,.2);border-radius:var(--radius);padding:10px 14px;margin-bottom:12px;display:none">
                <div style="display:flex;align-items:center;gap:10px">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--yellow)" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span style="flex:1;font-size:.8rem" id="wgRestartMsg"></span>
                    <button class="btn btn-sm" id="wgRestartBtn" style="font-size:.8rem">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                        Restart
                    </button>
                    <button class="btn btn-sm" onclick="document.getElementById('wgRestartBanner').style.display='none'" style="padding:2px 6px;font-size:.8rem">&times;</button>
                </div>
            </div>
            <div id="wgGrid" class="jail-grid"></div>
            </div><!-- /sub-network-wireguard -->
        </div><!-- /panel-network -->

        <!-- ZFS (eigener Tab) -->
        <div class="tab-panel" id="panel-zfs">
            <div class="section-head">
                <div class="seg" role="tablist">
                    <button class="btn btn-sm zfs-sub active" data-zfstab="pools" onclick="zfsSwitchTab('pools',this)">Pools & Datasets</button>
                    <button class="btn btn-sm zfs-sub" data-zfstab="snaps" onclick="zfsSwitchTab('snaps',this)">Snapshots <span class="count" id="zfsSnapCount" style="margin-left:4px">0</span></button>
                    <button class="btn btn-sm zfs-sub" data-zfstab="auto" onclick="zfsSwitchTab('auto',this)">Auto-Snapshots <span id="zfsAutoStatus" style="margin-left:4px"></span></button>
                </div>
                <div style="display:flex;gap:6px">
                    <button class="btn btn-sm btn-accent" onclick="zfsCreateSnapModal()">+ Snapshot</button>
                    <button class="btn btn-sm" onclick="loadZfs()">Aktualisieren</button>
                </div>
            </div>

            <!-- Info Box -->
            <div class="panel">
                <div class="panel-head toggle-head" role="button" tabindex="0" onkeydown="if(event.key==='Enter')this.click()" onclick="var g=document.getElementById('zfsGuide');g.style.display=g.style.display==='none'?'':'none'">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span style="flex:1"><?= $lang === 'de' ? 'ZFS Snapshots & Auto-Backup' : 'ZFS Snapshots & Auto-Backup' ?></span>
                    <svg class="chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                </div>
                <div id="zfsGuide" style="display:none;padding:16px;font-size:.875rem;color:var(--text2);line-height:1.6">
                    <?php if ($lang === 'de'): ?>
                    <strong style="color:var(--text)">Datensicherung direkt auf dem Server</strong><br>
                    ZFS Snapshots sind sofortige, platzsparende Sicherungspunkte deiner Container und VMs. Sie ermöglichen sekundenschnelles Zurückrollen bei Problemen.

                    <div class="check-list">
                        <div><strong>Auto-Snapshots</strong>: Automatisch alle 15 Min, stündlich, täglich, wöchentlich, monatlich</div>
                        <div><strong>Rollback</strong>: Container auf einen früheren Zustand zurücksetzen</div>
                        <div><strong>Clone</strong>: Neuen CT/VM aus einem Snapshot erstellen (Test, Migration)</div>
                        <div><strong>Platzsparend</strong>: Nur geänderte Blöcke werden gespeichert (Copy-on-Write)</div>
                        <div><strong>Keine Downtime</strong>: Snapshots sind sofort, ohne den CT/VM zu stoppen</div>
                    </div>

                    <div class="tip">
                        <strong>Empfehlung:</strong> Installiere <code style="padding:1px 4px;background:var(--surface-2);border-radius:4px">zfs-auto-snapshot</code> im Auto-Snapshots Tab für automatische Sicherungen. Standard-Retention: 4 frequent, 24 hourly, 31 daily, 8 weekly, 12 monthly = ca. 1 Jahr Historie.
                    </div>
                    <?php else: ?>
                    <strong style="color:var(--text)">Data protection directly on the server</strong><br>
                    ZFS snapshots are instant, space-efficient backup points of your containers and VMs. Roll back in seconds when problems occur.

                    <div class="check-list">
                        <div><strong>Auto-Snapshots</strong>: Automatically every 15 min, hourly, daily, weekly, monthly</div>
                        <div><strong>Rollback</strong>: Restore container to a previous state</div>
                        <div><strong>Clone</strong>: Create new CT/VM from a snapshot (testing, migration)</div>
                        <div><strong>Space-efficient</strong>: Only changed blocks are stored (copy-on-write)</div>
                        <div><strong>No downtime</strong>: Snapshots are instant, no CT/VM stop required</div>
                    </div>

                    <div class="tip">
                        <strong>Recommendation:</strong> Install <code style="padding:1px 4px;background:var(--surface-2);border-radius:4px">zfs-auto-snapshot</code> in the Auto-Snapshots tab for automatic backups. Default retention: 4 frequent, 24 hourly, 31 daily, 8 weekly, 12 monthly = ~1 year history.
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Sub: Pools & Datasets -->
            <div id="zfsTabPools" style="overflow-x:auto">
                <div id="zfsPools" style="margin-bottom:14px"></div>
                <table class="data-table">
                    <thead><tr><th>Dataset</th><th>Belegt</th><th>Verfügbar</th><th>Mountpoint</th><th style="width:150px">Auslastung</th></tr></thead>
                    <tbody id="zfsDsBody"></tbody>
                </table>
            </div>

            <!-- Sub: Snapshots -->
            <div id="zfsTabSnaps" style="display:none">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
                    <div style="font-size:.8rem;font-weight:600">Snapshots</div>
                    <div style="display:flex;gap:6px;align-items:center">
                        <select id="zfsSnapSort" onchange="zfsRenderSnaps()" style="background:var(--surface-solid);border:1px solid var(--border-subtle);border-radius:4px;padding:3px 8px;font-size:.8rem;color:var(--text)">
                            <option value="date-desc">Neueste zuerst</option>
                            <option value="date-asc">Älteste zuerst</option>
                            <option value="size-desc">Größte zuerst</option>
                            <option value="name-asc">Name A-Z</option>
                        </select>
                        <select id="zfsSnapFilter" onchange="zfsRenderSnaps()" style="background:var(--surface-solid);border:1px solid var(--border-subtle);border-radius:4px;padding:3px 8px;font-size:.8rem;color:var(--text)">
                            <option value="">Alle Datasets</option>
                        </select>
                    </div>
                </div>
                <div id="zfsSnapBody"></div>
            </div>

            <!-- Sub: Auto-Snapshots -->
            <div id="zfsTabAuto" style="display:none">
                <div id="zfsAutoBody"></div>
            </div>
        </div>

        <!-- System (Updates) -->
        <div class="tab-panel" id="panel-system">
            <div class="section-head">
                <div class="section-title">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                    <?= __('updates_title') ?>
                    <span id="updCount" class="count" style="font-size:.8rem"> - </span>
                </div>
                <div style="display:flex;gap:6px">
                    <button class="btn btn-sm" onclick="aptRefresh()" id="btnAptRefresh"><?= __('updates_check') ?></button>
                </div>
            </div>

            <!-- Banners -->
            <div id="updRepoBanner" class="updates-banner updates-banner-danger">
                <div class="updates-banner-row">
                    <div class="updates-banner-icon updates-banner-icon-danger">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--red)" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    </div>
                    <div style="flex:1">
                        <div style="font-weight:600;color:var(--red)"><?= $lang === 'en' ? 'Enterprise repository active without subscription' : 'Enterprise-Repository aktiv ohne Subscription' ?></div>
                        <div style="font-size:.8rem;color:var(--text3);margin-top:2px"><?= $lang === 'en' ? 'Updates will fail. We can switch to the free community repository.' : 'Updates werden fehlschlagen. Wir können auf das kostenlose Community-Repository wechseln.' ?></div>
                    </div>
                    <button class="btn btn-sm" onclick="repoFix()" id="btnRepoFix"><?= $lang === 'en' ? 'Switch to community repository' : 'Auf Community-Repository wechseln' ?></button>
                </div>
            </div>

            <div id="updRebootBanner" class="updates-banner updates-banner-warn">
                <div class="updates-banner-row">
                    <div class="updates-banner-icon updates-banner-icon-warn">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--yellow)" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </div>
                    <div>
                        <div style="font-weight:600;color:var(--yellow)"><?= $lang === 'en' ? 'Reboot required' : 'Neustart erforderlich' ?></div>
                        <div style="font-size:.8rem;color:var(--text3);margin-top:2px"><?= $lang === 'en' ? 'A system update requires a server reboot to take effect.' : 'Ein System-Update erfordert einen Neustart des Servers.' ?></div>
                        <div id="updRebootPkgs" style="display:none;font-size:.8rem;color:var(--text3);margin-top:4px;font-family:var(--mono)"></div>
                    </div>
                </div>
            </div>

            <!-- Update Status -->
            <div class="updates-card updates-status">
                <div class="updates-status-row">
                    <div id="updStatusIcon" class="updates-status-icon">
                        <div class="spinner-small"></div>
                    </div>
                    <div style="flex:1">
                        <div id="updStatusText" class="updates-status-text"><?= __('updates_checking') ?></div>
                        <div id="updStatusSub" class="updates-status-sub"></div>
                    </div>
                    <button class="btn btn-sm btn-accent" onclick="aptUpgrade()" id="btnAptUpgrade" style="display:none"><?= __('updates_install') ?></button>
                </div>
                <div id="updOutput" class="updates-output"></div>
            </div>

            <!-- Repositories -->
            <div class="updates-card" style="overflow:hidden;margin-bottom:12px">
                <div class="updates-section-title">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                    <span><?= __('updates_repositories') ?></span>
                    <span id="repoSubBadge" style="display:none;font-size:.8rem;padding:2px 6px;border-radius:8px;margin-left:4px"></span>
                    <button class="btn btn-sm btn-green" onclick="repoAddNoSub()" id="btnRepoAddNoSub" style="display:none;margin-left:auto"><?= $lang === 'en' ? '+ Add No-Subscription' : '+ No-Subscription hinzufügen' ?></button>
                </div>
                <div id="repoWarning" style="display:none;padding:10px 16px;background:rgba(227,182,79,.05);border-bottom:1px solid var(--border-subtle);font-size:.8rem;display:flex;align-items:center;gap:8px">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="var(--yellow)" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span id="repoWarningText"></span>
                </div>
                <div id="repoList" style="padding:0;font-size:.8rem">
                    <div class="updates-loader" style="padding:12px 16px"><span class="spinner-small"></span> <?= __('loading') ?></div>
                </div>
            </div>

            <!-- App + Auto-Updates -->
            <div class="updates-grid">
                <!-- FloppyOps Lite -->
                <div class="updates-card updates-grid-col">
                    <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        <span>FloppyOps Lite</span>
                    </div>
                    <div id="appUpdateInfo" style="font-size:.8rem">
                        <div class="updates-loader"><div class="spinner-small"></div> <?= __('updates_checking') ?></div>
                    </div>
                    <div style="margin-top:10px;padding-top:10px;border-top:1px solid var(--border-subtle)">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:.8rem">
                            <input type="checkbox" id="appAutoUpdateToggle" onchange="appAutoUpdateChanged()" style="width:14px;height:14px;accent-color:var(--accent);cursor:pointer">
                            <span style="color:var(--text2)"><?= __('updates_app_auto') ?></span>
                        </label>
                        <div id="appAutoSchedule" class="updates-schedule">
                            <select id="appAutoDay" onchange="appAutoUpdateChanged()" class="updates-select updates-select-compact">
                                <option value="0"><?= __('updates_daily') ?></option>
                                <?php foreach (['Mo','Di','Mi','Do','Fr','Sa','So'] as $i => $d): ?><option value="<?= $i+1 ?>"><?= $d ?></option><?php endforeach; ?>
                            </select>
                            <select id="appAutoHour" onchange="appAutoUpdateChanged()" class="updates-select updates-select-compact">
                                <?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>"<?= $h === 4 ? ' selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- System Auto-Update -->
                <div class="updates-card updates-grid-col">
                    <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75"><path d="M12 2v4m0 12v4M4.93 4.93l2.83 2.83m8.48 8.48l2.83 2.83M2 12h4m12 0h4M4.93 19.07l2.83-2.83m8.48-8.48l2.83-2.83"/></svg>
                        <span><?= $lang === 'en' ? 'System Auto-Update' : 'System Auto-Update' ?></span>
                        <span id="autoUpdateStatus" class="updates-inline-note"></span>
                    </div>
                    <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:.8rem;padding:4px 0">
                        <input type="checkbox" id="autoUpdateToggle" onchange="autoUpdateChanged()" style="width:16px;height:16px;accent-color:var(--accent);cursor:pointer">
                        <span style="color:var(--text2)"><?= __('updates_system_auto') ?></span>
                    </label>
                    <div id="autoUpdateSchedule" class="updates-schedule-wide">
                        <select id="autoUpdateDay" onchange="autoUpdateChanged()" class="updates-select">
                            <option value="0"><?= __('updates_daily') ?></option>
                            <?php foreach (['Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag','Sonntag'] as $i => $d): ?><option value="<?= $i+1 ?>"><?= $d ?></option><?php endforeach; ?>
                        </select>
                        <span style="color:var(--text3)"><?= __('updates_at') ?></span>
                        <select id="autoUpdateHour" onchange="autoUpdateChanged()" class="updates-select">
                            <?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>"<?= $h === 3 ? ' selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?>
                        </select>
                        <span id="autoUpdateTz" style="font-size:.8rem;color:var(--text3)"></span>
                    </div>
                </div>
            </div>
        </div><!-- /panel-system -->

        <!-- Help -->
        <div class="tab-panel" id="panel-help">
            <div style="max-width:800px;margin:0 auto">
            <div class="page-head">
                <h1 class="page-title"><?= __('help_title') ?></h1>
                <div class="page-meta">FloppyOps Lite v<?= APP_VERSION ?></div>
            </div>

            <!-- Search -->
            <div style="margin-bottom:20px;position:relative">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75" stroke-linecap="round" style="position:absolute;left:12px;top:50%;transform:translateY(-50%)" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="20" y1="20" x2="16.65" y2="16.65"/></svg>
                <input class="form-input" id="helpSearch" type="search" aria-label="<?= __('help_search') ?>" placeholder="<?= __('help_search') ?>" oninput="filterHelp(this.value)" style="padding-left:36px;font-family:var(--sans)">
            </div>
            <div id="helpNoResults" style="display:none;text-align:center;color:var(--text3);padding:24px;font-size:.82rem"><?= __('help_no_results') ?></div>

            <div id="helpSections">
            <?php
            $helpSections = $lang === 'de' ? [
                ['id' => 'h-dashboard', 'title' => 'Dashboard', 'content' => '
                    <p>Das Dashboard zeigt eine Echtzeit-Übersicht deines Servers:</p>
                    <ul>
                        <li><strong>CPU-Auslastung</strong>: Aktuelle Prozessorlast in Prozent mit Live-Graph</li>
                        <li><strong>RAM-Verbrauch</strong>: Genutzter/Gesamter Arbeitsspeicher</li>
                        <li><strong>Disk-Auslastung</strong>: Speicherplatz pro Partition</li>
                        <li><strong>Netzwerk-Traffic</strong>: Ein-/Ausgehender Traffic pro Sekunde</li>
                        <li><strong>Uptime</strong>: Wie lange der Server läuft</li>
                        <li><strong>Load Average</strong>: Systemlast (1/5/15 Minuten)</li>
                    </ul>
                    <p>Die Statistiken werden automatisch alle paar Sekunden aktualisiert. Die Stat-Cards oben zeigen Zusammenfassungen für VMs/CTs, Fail2ban Jails, Nginx Sites und offene Ports.</p>
                '],
                ['id' => 'h-vms', 'title' => 'VMs & Container', 'content' => '
                    <p>Verwaltung aller virtuellen Maschinen und LXC-Container auf diesem PVE-Host.</p>
                    <h4>Funktionen:</h4>
                    <ul>
                        <li><strong>Start/Stop/Restart</strong>: VMs und Container auf dem Dashboard steuern. „Stop“ schaltet sofort aus, ohne herunterzufahren.</li>
                        <li><strong>Clone</strong>: Neue VM/CT aus einem ZFS-Snapshot (Reiter ZFS, Snapshots), mit eigener CPU-, RAM- und Netzwerk-Einstellung</li>
                    </ul>
                    <h4>Hinweise:</h4>
                    <ul>
                        <li>Beim Klonen wird die nächste freie VMID vorgeschlagen</li>
                        <li>Der Klon hängt am Snapshot: Solange es ihn gibt, lässt sich der Snapshot nicht löschen</li>
                        <li>Gäste mit durchgereichten Platten oder Bind-Mounts lassen sich so nicht klonen</li>
                    </ul>
                '],
                ['id' => 'h-firewall', 'title' => 'Firewall Templates', 'content' => '
                    <p>Vordefinierte Regelsätze für typische Server-Rollen, die per Klick auf VMs/CTs angewendet werden. 18 eingebaute Templates (Mailcow, Webserver, Database, Proxmox, Docker, DNS, WireGuard, Virtualmin Web, Virtualmin Web+Mail, Nginx Proxy, PostgreSQL, Redis, Elasticsearch, Minecraft, TeamSpeak, Nextcloud, Gitea/GitLab, Monitoring) + eigene Custom Templates.</p>
                    <h4>Zwei Firewall-Ebenen:</h4>
                    <ul>
                        <li><strong>PVE Host-Firewall</strong> (Security Check): schützt den Proxmox-Host selbst. Regelt welche Ports von außen erreichbar sind (SSH, WebUI, etc.).</li>
                        <li><strong>VM/CT Firewall</strong> (Templates): schützt einzelne VMs und Container. Jede Maschine bekommt eigene Regeln passend zu ihrer Rolle.</li>
                    </ul>
                    <h4>Wann welche Firewall?</h4>
                    <ul>
                        <li><strong>CTs mit öffentlicher IP</strong> (gelber Punkt in der IP-Spalte): erhalten direkten Traffic aus dem Internet. Die CT-Firewall filtert eingehende Verbindungen direkt am Container.</li>
                        <li><strong>CTs mit interner IP</strong> (grauer Punkt): sind typischerweise hinter Nginx. Die CT-Firewall schützt gegen laterale Angriffe (CT-zu-CT Bewegung im internen Netz).</li>
                        <li><strong>Nginx-proxied CTs</strong>: Brauchen keine zusätzlichen PVE-Host-Regeln für Port 80/443, da diese bereits auf dem Host offen sind. Die CT-Firewall sollte trotzdem die erlaubten Ports auf das Minimum beschränken.</li>
                    </ul>
                    <h4>Templates anwenden:</h4>
                    <ol>
                        <li>Template-Card anklicken (z.B. "Mailserver", "Webserver")</li>
                        <li>Im Modal die Regeln prüfen. Ports und Quellen lassen sich dort ändern.</li>
                        <li>Einzelne Regeln per Checkbox an-/abwählen</li>
                        <li>Ziel-VM/CT aus dem Dropdown wählen</li>
                        <li>"Anwenden" klicken: die Firewall wird aktiviert und die Policy auf DROP gesetzt</li>
                    </ol>
                    <h4>Duplikat-Schutz:</h4>
                    <p>Bereits vorhandene Regeln werden automatisch erkannt und nicht doppelt angelegt. Wenn ein Template erneut auf eine VM/CT angewendet wird, werden nur fehlende Regeln ergänzt.</p>
                    <h4>Custom Templates:</h4>
                    <p>Über "Eigenes Template" können eigene Regelsätze erstellt, gespeichert und wiederverwendet werden.</p>
                    <h4>VM/CT Firewall-Tabelle:</h4>
                    <p>Zeigt den Firewall-Status aller VMs/CTs: Aktiv/Inaktiv, Policy, Anzahl Regeln, zugewiesenes Template. Per "ON/OFF" Button kann die Firewall pro Maschine ein-/ausgeschaltet werden.</p>
                    <h4>IP-Spalte:</h4>
                    <p>Die VM/CT-Tabelle zeigt die IP-Adresse jeder Maschine mit farbigem Punkt: <strong>Gelb</strong> = öffentliche IP (direkt aus dem Internet erreichbar), <strong>Grau</strong> = interne IP (nur im lokalen Netz). So siehst du sofort welche Maschinen besonders geschützt werden müssen.</p>
                    <h4>Wichtig:</h4>
                    <ul>
                        <li>Policy DROP bedeutet: Alles ist blockiert, nur explizit erlaubte Ports sind erreichbar</li>
                        <li>SSH (Port 22) ist in allen Templates enthalten, der Zugang bleibt also erhalten</li>
                        <li>Templates gelten nur für VMs/CTs, nicht für den PVE-Host selbst (dafür: Security Check)</li>
                    </ul>
                '],
                ['id' => 'h-security', 'title' => 'Security Check', 'content' => '
                    <p>Scannt offene Ports auf dem Host und zeigt Sicherheitsrisiken.</p>
                    <h4>Port-Scan:</h4>
                    <ul>
                        <li>Zeigt alle offenen TCP-Ports mit Prozess, Adresse und Risikobewertung</li>
                        <li>Riskante Ports (Redis, MongoDB, MySQL von außen) werden rot markiert</li>
                        <li>Per "Blockieren" Button kann ein Port sofort per Firewall-Regel gesperrt werden</li>
                    </ul>
                    <h4>PVE Host-Firewall:</h4>
                    <ul>
                        <li><strong>Datacenter-Level</strong>: Hauptschalter für die PVE Firewall (muss aktiv sein)</li>
                        <li><strong>Node-Level</strong>: Firewall auf diesem spezifischen Host</li>
                        <li>Beim Aktivieren werden automatisch SSH (22) und PVE WebUI (8006) erlaubt</li>
                    </ul>
                    <h4>Firewall-Regeln:</h4>
                    <p>Node- und Cluster-Regeln werden gemeinsam angezeigt. Neue Regeln können mit Action (ACCEPT/DROP/REJECT), Richtung, Port, Source und Kommentar erstellt werden.</p>
                    <h4>Standard-Regeln:</h4>
                    <p>Ein vordefinierter Satz empfohlener Regeln: SSH, PVE WebUI und SPICE erlauben, riskante Dienste blockieren.</p>
                '],
                ['id' => 'h-fail2ban', 'title' => 'Fail2ban', 'content' => '
                    <p>Überwacht und verwaltet Fail2ban-Jails, die automatisch vor Brute-Force-Angriffen schützen.</p>
                    <h4>Jail-Übersicht:</h4>
                    <ul>
                        <li>Zeigt alle aktiven Jails mit Anzahl gebannter IPs und fehlgeschlagener Versuche</li>
                        <li>Gebannte IPs werden aufgelistet und können per Klick entbannt werden</li>
                    </ul>
                    <h4>Config-Editor:</h4>
                    <p>Die jail.local kann direkt im Browser bearbeitet werden, Filter-Dateien sind nur lesbar. Beim Speichern wird die Konfiguration geprüft und Fail2ban neu geladen; schlägt das fehl, wird die vorherige jail.local wiederhergestellt.</p>
                    <h4>Ban-Log:</h4>
                    <p>Zeigt die letzten Einträge aus dem Fail2ban-Log mit Zeitstempel, Jail und IP-Adresse.</p>
                '],
                ['id' => 'h-nginx', 'title' => 'Nginx Reverse Proxy', 'content' => '
                    <p>Verwaltet Nginx als Reverse Proxy für interne Container und VMs.</p>
                    <h4>Neue Site anlegen:</h4>
                    <ol>
                        <li>Domain eingeben (z.B. app.example.com)</li>
                        <li>Ziel-Adresse angeben (z.B. http://10.10.10.100:80)</li>
                        <li>"Erstellen" klicken: die Nginx-Config wird automatisch erzeugt</li>
                        <li>SSL per Let\'s Encrypt wird automatisch eingerichtet (Certbot)</li>
                    </ol>
                    <h4>SSL Health Check:</h4>
                    <p>Der SSL Health Check prüft alle konfigurierten Nginx-Sites automatisch auf häufige Probleme:</p>
                    <ul>
                        <li><strong>DNS A-Record</strong>: Prüft ob ein IPv4-DNS-Eintrag auf die IP dieses Servers zeigt. Ohne korrekten A-Record kann kein SSL-Zertifikat ausgestellt werden.</li>
                        <li><strong>DNS AAAA-Record</strong>: Prüft ob ein IPv6-DNS-Eintrag existiert und auf diesen Server zeigt. Optional, aber wichtig für IPv6-Erreichbarkeit.</li>
                        <li><strong>SSL-Zertifikat</strong>: Ist ein gültiges Zertifikat vorhanden? Wann läuft es ab? Abgelaufene oder fehlende Zertifikate werden rot markiert.</li>
                        <li><strong>Cert-Match</strong>: Stimmt das ausgelieferte Zertifikat mit der Domain überein? Ein Mismatch tritt auf wenn z.B. ein anderes Zertifikat geladen wird.</li>
                        <li><strong>IPv4/IPv6 Konsistenz</strong>: Werden über IPv4 und IPv6 die gleichen Zertifikate ausgeliefert? Unterschiedliche Zertifikate deuten auf eine Fehlkonfiguration hin.</li>
                    </ul>
                    <h4>ipv6only=on Problem:</h4>
                    <p>Wenn mehrere Nginx-Sites auf Port 443 lauschen, kann es zu einem Konflikt kommen: Nur ein <code>server</code>-Block darf <code>ipv6only=on</code> in der <code>listen [::]:443</code> Direktive haben. Fehlt diese Einstellung oder ist sie bei mehreren Sites gesetzt, liefert Nginx über IPv6 möglicherweise das falsche Zertifikat aus. Der SSL Health Check erkennt dieses Problem und bietet einen <strong>1-Klick Fix</strong> an, der die Nginx-Konfiguration automatisch korrigiert.</p>
                    <h4>System-Checks:</h4>
                    <p>Prüft Voraussetzungen: IP-Forwarding, NAT/Masquerading, interne Bridge, Nginx-Status, Certbot.</p>
                    <h4>Cloudflare Proxy Support:</h4>
                    <p>Wenn du Cloudflare als DNS-Proxy (orange Wolke) nutzt, sieht Nginx nur Cloudflare\'s IP statt der echten Client-IP. Das führt zu Problemen mit IP-Whitelists und Logs.</p>
                    <p><strong>Lösung:</strong> Bei der Installation fragt das Setup-Script ob du Cloudflare nutzt. Wenn ja, wird automatisch eine Config erstellt (<code>/etc/nginx/conf.d/cloudflare-realip.conf</code>) die Nginx anweist, die echte IP aus dem <code>CF-Connecting-IP</code> Header zu lesen.</p>
                    <h4>Was das bedeutet:</h4>
                    <ul>
                        <li><strong>IP-Whitelists</strong> in Nginx funktionieren korrekt (deine echte IP wird erkannt)</li>
                        <li><strong>Logs</strong> zeigen die echte Client-IP statt Cloudflare\'s IP</li>
                        <li><strong>Fail2ban</strong> bannt die richtige IP, nicht Cloudflare</li>
                    </ul>
                    <h4>Welche Domains proxied (orange)?</h4>
                    <ul>
                        <li><strong>Ja:</strong> Webseiten (HTTP/HTTPS), mit DDoS-Schutz und versteckter IP</li>
                        <li><strong>Nein:</strong> Mail (SMTP/IMAP), WireGuard (UDP), PVE WebUI (Port 8006). Diese Protokolle laufen nicht über den CF-Proxy</li>
                    </ul>
                    <p><strong>Tipp:</strong> Die Cloudflare IP-Ranges ändern sich selten, sollten aber ~1x jährlich aktualisiert werden. Aktuelle Listen: <code>cloudflare.com/ips-v4</code> und <code>cloudflare.com/ips-v6</code></p>
                '],
                ['id' => 'h-zfs', 'title' => 'ZFS Storage', 'content' => '
                    <p>Verwaltung von ZFS-Pools, Datasets und Snapshots.</p>
                    <h4>Pools & Datasets:</h4>
                    <ul>
                        <li>Zeigt alle ZFS-Pools mit Größe, Belegung und Health-Status</li>
                        <li>Datasets mit Quota, Kompression und Mountpoint</li>
                    </ul>
                    <h4>Snapshots:</h4>
                    <ul>
                        <li><strong>Erstellen</strong>: Manueller Snapshot eines Datasets</li>
                        <li><strong>Rollback</strong>: Dataset auf einen früheren Snapshot zurücksetzen</li>
                        <li><strong>Clone</strong>: Neues Dataset aus einem Snapshot erstellen</li>
                        <li><strong>Löschen</strong>: Alte Snapshots entfernen</li>
                    </ul>
                    <h4>Auto-Snapshots:</h4>
                    <p>Automatische Snapshots mit konfigurierbarer Retention (stündlich, täglich, wöchentlich). Wird über Cron-Jobs gesteuert.</p>
                    <h4>Hinweise:</h4>
                    <ul>
                        <li>Achtung: Ein Rollback löscht alle neueren Snapshots.</li>
                        <li>ZFS Kompression (lz4) spart Speicherplatz ohne Performance-Einbußen</li>
                    </ul>
                '],
                ['id' => 'h-wireguard', 'title' => 'WireGuard VPN', 'content' => '
                    <p>Einrichtung und Verwaltung von WireGuard VPN-Tunneln.</p>
                    <h4>Tunnel-Wizard:</h4>
                    <ol>
                        <li>Interface-Name und Port wählen</li>
                        <li>Subnetz konfigurieren (z.B. 10.10.20.0/24)</li>
                        <li>Peer hinzufügen (Remote-Seite)</li>
                        <li>Die Config wird automatisch erzeugt, die Remote-Config steht zum Kopieren bereit</li>
                    </ol>
                    <h4>Live-Traffic:</h4>
                    <p>Echtzeit-Graph zeigt ein-/ausgehenden Traffic pro Tunnel mit RX/TX Werten.</p>
                    <h4>Config-Editor:</h4>
                    <p>WireGuard-Konfigurationen können direkt bearbeitet werden. Firewall-Regeln für den WireGuard-Port werden automatisch vorgeschlagen.</p>
                    <h4>Typische Einsatzszenarien:</h4>
                    <ul>
                        <li>Sichere Verbindung zwischen Büro/Homeoffice und Dedicated Server</li>
                        <li>PVE WebUI ohne öffentlichen Port 8006 erreichbar machen</li>
                        <li>Site-to-Site VPN zwischen Standorten</li>
                        <li>Backup-Traffic (PBS, ZFS Replikation) verschlüsseln</li>
                    </ul>
                '],
                ['id' => 'h-updates', 'title' => 'System-Updates', 'content' => '
                    <p>Verwaltung von Paket-Updates und der FloppyOps Lite App selbst.</p>
                    <h4>System-Updates:</h4>
                    <ul>
                        <li>Zeigt verfügbare Paket-Updates mit Version und Repository</li>
                        <li>"Alle installieren" führt apt update + upgrade durch</li>
                        <li>Einzelne Pakete können ausgewählt werden</li>
                    </ul>
                    <h4>Repositories:</h4>
                    <p>Zeigt konfigurierte APT-Repositories (PVE Enterprise, No-Subscription, Ceph etc.).</p>
                    <h4>App-Update:</h4>
                    <p>FloppyOps Lite kann sich selbst aktualisieren. Zeigt aktuelle und verfügbare Version.</p>
                    <h4>Auto-Update:</h4>
                    <p>Optionales automatisches Update zu einem konfigurierbaren Zeitpunkt (Tag + Uhrzeit).</p>
                '],
                ['id' => 'h-navigation', 'title' => 'Navigation & Aufbau', 'content' => '
                    <p>Die Navigation ist in 6 Gruppen-Tabs organisiert, um zusammengehörige Funktionen übersichtlich zu bündeln:</p>
                    <h4>Tab-Gruppen:</h4>
                    <ul>
                        <li><strong>Dashboard</strong>: Server-Übersicht mit Live-Charts und Stat-Cards</li>
                        <li><strong>VMs/CTs</strong>: Alle virtuellen Maschinen und Container mit IP-Anzeige und Template-Zuweisung</li>
                        <li><strong>Security</strong>: Enthält: Firewall Templates, Security Check (Port-Scanner + PVE Host-Firewall) und Fail2ban</li>
                        <li><strong>Network</strong>: Enthält: Nginx Reverse Proxy (mit SSL Health Check) und WireGuard VPN</li>
                        <li><strong>System</strong>: Enthält: ZFS Storage und System-Updates/Repositories</li>
                        <li><strong>Help</strong>: Diese Hilfe-Seite mit Suchfunktion</li>
                    </ul>
                    <h4>Allgemein:</h4>
                    <ul>
                        <li>Der aktive Tab bleibt nach einem Seitenreload erhalten (URL-Hash)</li>
                        <li>Ladeanimationen (Spinner) zeigen an wenn Daten geladen werden</li>
                        <li>Sprache (DE/EN) kann jederzeit über den Button in der Topbar gewechselt werden</li>
                        <li>Die Template-Zuweisung einer VM/CT ist sowohl auf den Firewall-Template-Cards als auch in der VM/CT-Tabelle sichtbar</li>
                    </ul>
                '],
            ] : [
                ['id' => 'h-dashboard', 'title' => 'Dashboard', 'content' => '
                    <p>The dashboard shows a real-time overview of your server:</p>
                    <ul>
                        <li><strong>CPU Usage</strong>: Current processor load in percent with live graph</li>
                        <li><strong>RAM Usage</strong>: Used/Total memory</li>
                        <li><strong>Disk Usage</strong>: Storage per partition</li>
                        <li><strong>Network Traffic</strong>: In/outbound traffic per second</li>
                        <li><strong>Uptime</strong>: How long the server has been running</li>
                        <li><strong>Load Average</strong>: System load (1/5/15 minutes)</li>
                    </ul>
                    <p>Statistics refresh automatically every few seconds. The stat cards at the top show summaries for VMs/CTs, Fail2ban jails, Nginx sites and open ports.</p>
                '],
                ['id' => 'h-vms', 'title' => 'VMs & Containers', 'content' => '
                    <p>Management of all virtual machines and LXC containers on this PVE host.</p>
                    <h4>Features:</h4>
                    <ul>
                        <li><strong>Start/Stop/Restart</strong>: Control VMs and containers on the dashboard. "Stop" switches off at once, without a shutdown.</li>
                        <li><strong>Clone</strong>: New VM/CT from a ZFS snapshot (tab ZFS, Snapshots) with its own CPU, RAM and network settings</li>
                    </ul>
                    <h4>Notes:</h4>
                    <ul>
                        <li>When cloning, the next free VMID is suggested</li>
                        <li>The clone depends on the snapshot: as long as it exists, the snapshot cannot be deleted</li>
                        <li>Guests with passed-through disks or bind mounts cannot be cloned this way</li>
                    </ul>
                '],
                ['id' => 'h-firewall', 'title' => 'Firewall Templates', 'content' => '
                    <p>Predefined rule sets for common server roles that can be applied to VMs/CTs with one click. 18 built-in templates (Mailcow, Webserver, Database, Proxmox, Docker, DNS, WireGuard, Virtualmin Web, Virtualmin Web+Mail, Nginx Proxy, PostgreSQL, Redis, Elasticsearch, Minecraft, TeamSpeak, Nextcloud, Gitea/GitLab, Monitoring) plus custom templates.</p>
                    <h4>Two Firewall Levels:</h4>
                    <ul>
                        <li><strong>PVE Host Firewall</strong> (Security Check): protects the Proxmox host itself. Controls which ports are reachable from the internet (SSH, WebUI, etc.).</li>
                        <li><strong>VM/CT Firewall</strong> (Templates): protects individual VMs and containers. Each machine gets its own rules matching its role.</li>
                    </ul>
                    <h4>When to Use Which Firewall?</h4>
                    <ul>
                        <li><strong>CTs with public IP</strong> (yellow dot in the IP column): receive direct traffic from the internet. The CT firewall filters incoming connections directly at the container.</li>
                        <li><strong>CTs with internal IP</strong> (gray dot): typically sit behind Nginx. The CT firewall protects against lateral movement (CT-to-CT traffic within the internal network).</li>
                        <li><strong>Nginx-proxied CTs</strong>: Do not need additional PVE host rules for ports 80/443, as those are already open on the host. However, the CT firewall should still restrict allowed ports to a minimum.</li>
                    </ul>
                    <h4>Applying Templates:</h4>
                    <ol>
                        <li>Click a template card (e.g. "Mailserver", "Webserver")</li>
                        <li>Review the rules in the modal. Ports and sources can be edited there.</li>
                        <li>Enable/disable individual rules via checkboxes</li>
                        <li>Select target VM/CT from dropdown</li>
                        <li>Click "Apply": the firewall is enabled and the policy set to DROP</li>
                    </ol>
                    <h4>Duplicate Protection:</h4>
                    <p>Existing rules are automatically detected and not created twice. When re-applying a template to a VM/CT, only missing rules are added.</p>
                    <h4>Custom Templates:</h4>
                    <p>Create your own rule sets via "Custom Template", save and reuse them.</p>
                    <h4>VM/CT Firewall Table:</h4>
                    <p>Shows firewall status of all VMs/CTs: Active/Inactive, policy, rule count, assigned template. Toggle firewall per machine with ON/OFF button.</p>
                    <h4>IP Column:</h4>
                    <p>The VM/CT table shows each machine\'s IP address with a colored dot: <strong>Yellow</strong> = public IP (directly reachable from the internet), <strong>Gray</strong> = internal IP (local network only). This helps you immediately see which machines need the most protection.</p>
                    <h4>Important:</h4>
                    <ul>
                        <li>Policy DROP means: Everything is blocked, only explicitly allowed ports are reachable</li>
                        <li>SSH (port 22) is included in all templates, so access is kept</li>
                        <li>Templates only apply to VMs/CTs, not the PVE host itself (for that: Security Check)</li>
                    </ul>
                '],
                ['id' => 'h-security', 'title' => 'Security Check', 'content' => '
                    <p>Scans open ports on the host and highlights security risks.</p>
                    <h4>Port Scan:</h4>
                    <ul>
                        <li>Shows all open TCP ports with process, address and risk assessment</li>
                        <li>Risky ports (Redis, MongoDB, external MySQL) are highlighted in red</li>
                        <li>The "Block" button instantly creates a firewall DROP rule</li>
                    </ul>
                    <h4>PVE Host Firewall:</h4>
                    <ul>
                        <li><strong>Datacenter Level</strong>: Main switch for the PVE Firewall (must be active)</li>
                        <li><strong>Node Level</strong>: Firewall on this specific host</li>
                        <li>When enabling, SSH (22) and PVE WebUI (8006) are automatically allowed</li>
                    </ul>
                    <h4>Firewall Rules:</h4>
                    <p>Node and cluster rules are shown together. New rules can be created with action (ACCEPT/DROP/REJECT), direction, port, source and comment.</p>
                    <h4>Default Rules:</h4>
                    <p>A predefined set of recommended rules: Allow SSH, PVE WebUI and SPICE, block risky services.</p>
                '],
                ['id' => 'h-fail2ban', 'title' => 'Fail2ban', 'content' => '
                    <p>Monitors and manages Fail2ban jails, which block brute-force attacks automatically.</p>
                    <h4>Jail Overview:</h4>
                    <ul>
                        <li>Shows all active jails with banned IP count and failed attempts</li>
                        <li>Banned IPs are listed and can be unbanned with one click</li>
                    </ul>
                    <h4>Config Editor:</h4>
                    <p>Edit jail.local directly in the browser; filter files are read-only. Saving checks the configuration and reloads Fail2ban; if that fails, the previous jail.local is restored.</p>
                    <h4>Ban Log:</h4>
                    <p>Shows recent entries from the Fail2ban log with timestamp, jail and IP address.</p>
                '],
                ['id' => 'h-nginx', 'title' => 'Nginx Reverse Proxy', 'content' => '
                    <p>Manages Nginx as a reverse proxy for internal containers and VMs.</p>
                    <h4>Create New Site:</h4>
                    <ol>
                        <li>Enter domain (e.g. app.example.com)</li>
                        <li>Set target address (e.g. http://10.10.10.100:80)</li>
                        <li>Click "Create": the Nginx config is generated automatically</li>
                        <li>SSL via Let\'s Encrypt is set up automatically (Certbot)</li>
                    </ol>
                    <h4>SSL Health Check:</h4>
                    <p>The SSL Health Check automatically inspects all configured Nginx sites for common issues:</p>
                    <ul>
                        <li><strong>DNS A Record</strong>: Checks if an IPv4 DNS entry points to this server\'s IP. Without a correct A record, no SSL certificate can be issued.</li>
                        <li><strong>DNS AAAA Record</strong>: Checks if an IPv6 DNS entry exists and points to this server. Optional but important for IPv6 reachability.</li>
                        <li><strong>SSL Certificate</strong>: Is a valid certificate present? When does it expire? Expired or missing certificates are highlighted in red.</li>
                        <li><strong>Cert Match</strong>: Does the served certificate match the domain? A mismatch occurs when e.g. a different certificate is loaded.</li>
                        <li><strong>IPv4/IPv6 Consistency</strong>: Are the same certificates served over IPv4 and IPv6? Different certificates indicate a misconfiguration.</li>
                    </ul>
                    <h4>ipv6only=on Issue:</h4>
                    <p>When multiple Nginx sites listen on port 443, a conflict can occur: only one <code>server</code> block may have <code>ipv6only=on</code> in its <code>listen [::]:443</code> directive. If this setting is missing or set on multiple sites, Nginx may serve the wrong certificate over IPv6. The SSL Health Check detects this issue and offers a <strong>1-click fix</strong> that automatically corrects the Nginx configuration.</p>
                    <h4>System Checks:</h4>
                    <p>Verifies prerequisites: IP forwarding, NAT/masquerading, internal bridge, Nginx status, Certbot.</p>
                    <h4>Cloudflare Proxy Support:</h4>
                    <p>When using Cloudflare as DNS proxy (orange cloud), Nginx only sees Cloudflare\'s IP instead of the real client IP. This breaks IP whitelists and logs.</p>
                    <p><strong>Solution:</strong> During installation, the setup script asks if you use Cloudflare. If yes, it automatically creates a config (<code>/etc/nginx/conf.d/cloudflare-realip.conf</code>) that tells Nginx to read the real IP from the <code>CF-Connecting-IP</code> header.</p>
                    <h4>What this means:</h4>
                    <ul>
                        <li><strong>IP whitelists</strong> in Nginx work correctly (your real IP is recognized)</li>
                        <li><strong>Logs</strong> show the real client IP instead of Cloudflare\'s IP</li>
                        <li><strong>Fail2ban</strong> bans the correct IP, not Cloudflare</li>
                    </ul>
                    <h4>Which domains to proxy (orange)?</h4>
                    <ul>
                        <li><strong>Yes:</strong> Websites (HTTP/HTTPS), with DDoS protection and a hidden IP</li>
                        <li><strong>No:</strong> Mail (SMTP/IMAP), WireGuard (UDP), PVE WebUI (port 8006). These protocols don\'t work through the CF proxy</li>
                    </ul>
                    <p><strong>Tip:</strong> Cloudflare IP ranges rarely change but should be updated ~once a year. Current lists: <code>cloudflare.com/ips-v4</code> and <code>cloudflare.com/ips-v6</code></p>
                '],
                ['id' => 'h-zfs', 'title' => 'ZFS Storage', 'content' => '
                    <p>Management of ZFS pools, datasets and snapshots.</p>
                    <h4>Pools & Datasets:</h4>
                    <ul>
                        <li>Shows all ZFS pools with size, usage and health status</li>
                        <li>Datasets with quota, compression and mountpoint</li>
                    </ul>
                    <h4>Snapshots:</h4>
                    <ul>
                        <li><strong>Create</strong>: Manual snapshot of a dataset</li>
                        <li><strong>Rollback</strong>: Revert dataset to a previous snapshot</li>
                        <li><strong>Clone</strong>: Create new dataset from a snapshot</li>
                        <li><strong>Delete</strong>: Remove old snapshots</li>
                    </ul>
                    <h4>Auto-Snapshots:</h4>
                    <p>Automatic snapshots with configurable retention (hourly, daily, weekly). Managed via cron jobs.</p>
                    <h4>Notes:</h4>
                    <ul>
                        <li>Note: a rollback deletes all newer snapshots.</li>
                        <li>ZFS compression (lz4) saves storage without performance penalty</li>
                    </ul>
                '],
                ['id' => 'h-wireguard', 'title' => 'WireGuard VPN', 'content' => '
                    <p>Setup and management of WireGuard VPN tunnels.</p>
                    <h4>Tunnel Wizard:</h4>
                    <ol>
                        <li>Choose interface name and port</li>
                        <li>Configure subnet (e.g. 10.10.20.0/24)</li>
                        <li>Add peer (remote side)</li>
                        <li>The config is generated automatically, the remote config is ready to copy</li>
                    </ol>
                    <h4>Live Traffic:</h4>
                    <p>Real-time graph shows in/outbound traffic per tunnel with RX/TX values.</p>
                    <h4>Config Editor:</h4>
                    <p>WireGuard configurations can be edited directly. Firewall rules for the WireGuard port are automatically suggested.</p>
                    <h4>Common Use Cases:</h4>
                    <ul>
                        <li>Secure connection between office/home and dedicated server</li>
                        <li>Access PVE WebUI without public port 8006</li>
                        <li>Site-to-site VPN between locations</li>
                        <li>Encrypt backup traffic (PBS, ZFS replication)</li>
                    </ul>
                '],
                ['id' => 'h-updates', 'title' => 'System Updates', 'content' => '
                    <p>Management of package updates and the FloppyOps Lite app itself.</p>
                    <h4>System Updates:</h4>
                    <ul>
                        <li>Shows available package updates with version and repository</li>
                        <li>"Install all" runs apt update + upgrade</li>
                        <li>Individual packages can be selected</li>
                    </ul>
                    <h4>Repositories:</h4>
                    <p>Shows configured APT repositories (PVE Enterprise, No-Subscription, Ceph etc.).</p>
                    <h4>App Update:</h4>
                    <p>FloppyOps Lite can update itself. Shows current and available version.</p>
                    <h4>Auto-Update:</h4>
                    <p>Optional automatic update at a configurable time (day + hour).</p>
                '],
                ['id' => 'h-navigation', 'title' => 'Navigation & Layout', 'content' => '
                    <p>The navigation is organized into 6 grouped tabs to keep related features together:</p>
                    <h4>Tab Groups:</h4>
                    <ul>
                        <li><strong>Dashboard</strong>: Server overview with live charts and stat cards</li>
                        <li><strong>VMs/CTs</strong>: All virtual machines and containers with IP display and template assignment</li>
                        <li><strong>Security</strong>: Contains: Firewall Templates, Security Check (port scanner + PVE host firewall) and Fail2ban</li>
                        <li><strong>Network</strong>: Contains: Nginx Reverse Proxy (with SSL Health Check) and WireGuard VPN</li>
                        <li><strong>System</strong>: Contains: ZFS Storage and System Updates/Repositories</li>
                        <li><strong>Help</strong>: This help page with search</li>
                    </ul>
                    <h4>General:</h4>
                    <ul>
                        <li>The active tab persists after page reload (URL hash)</li>
                        <li>Loading spinners indicate when data is being fetched</li>
                        <li>Language (DE/EN) can be switched anytime via the topbar button</li>
                        <li>Template assignments for VMs/CTs are visible both on firewall template cards and in the VM/CT table</li>
                    </ul>
                '],
            ];
            $helpIcons = [
                'h-dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
                'h-vms' => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>',
                'h-firewall' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
                'h-security' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
                'h-fail2ban' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
                'h-nginx' => '<circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
                'h-zfs' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
                'h-wireguard' => '<path d="M16.24 7.76a6 6 0 0 1 0 8.49m-8.48-.01a6 6 0 0 1 0-8.49"/><circle cx="12" cy="12" r="2"/>',
                'h-updates' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/>',
                'h-navigation' => '<path d="M4 6h16M4 12h16M4 18h10"/>',
            ];
            foreach ($helpSections as $s): ?>
            <div class="help-section panel" id="<?= $s['id'] ?>" style="margin-bottom:8px">
                <div class="help-head" role="button" tabindex="0" onclick="toggleHelp('<?= $s['id'] ?>')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();toggleHelp('<?= $s['id'] ?>')}">
                    <span class="help-icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><?= $helpIcons[$s['id']] ?? '' ?></svg></span>
                    <span style="font-size:.934rem;font-weight:600;flex:1"><?= $s['title'] ?></span>
                    <svg class="help-arrow chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                </div>
                <div class="help-body" style="display:none;padding:0 16px 16px 60px">
                    <?= $s['content'] ?>
                </div>
            </div>
            <?php endforeach; ?>
            </div>
            </div><!-- /max-width -->
        </div>

    </div>
</div>

<!-- ─ Fail2ban Config Modal ─────────────────────────────── -->
<div class="modal-overlay" id="f2bConfigModal">
    <div class="modal">
        <div class="modal-head">
            <div class="modal-title" id="f2bConfigTitle">jail.local</div>
            <button class="modal-close" onclick="closeModal('f2bConfigModal')">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="f2bConfigFile">
            <div class="form-group">
                <textarea class="form-textarea" id="f2bConfigContent" style="min-height:300px"></textarea>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('f2bConfigModal')">Abbrechen</button>
            <button class="btn btn-accent" onclick="saveF2bConfig()">Speichern & Restart</button>
        </div>
    </div>
</div>

<!-- ─ WireGuard Config Modal ──────────────────────────── -->
<!-- ─ Security: Default Rules Preview ───────────────── -->
<div class="modal-overlay" id="secDefaultsModal">
    <div class="modal" style="max-width:520px">
        <div class="modal-head">
            <div class="modal-title"><?= __('sec_default_rules') ?></div>
            <button class="modal-close" onclick="closeModal('secDefaultsModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="background:var(--surface);border:1px solid var(--border-subtle);border-radius:var(--radius);padding:10px 14px;margin-bottom:14px;font-size:.8rem;color:var(--text2)">
                <?= __('sec_default_rules_desc') ?>
            </div>
            <table style="width:100%;border-collapse:collapse;font-size:.8rem">
                <thead><tr style="border-bottom:1px solid var(--border-subtle)">
                    <th style="padding:6px 6px;width:28px"></th>
                    <th style="padding:6px 10px;text-align:left;color:var(--text3);font-weight:600;font-size:.8rem"><?= __('sec_action') ?></th>
                    <th style="padding:6px 10px;text-align:left;color:var(--text3);font-weight:600;font-size:.8rem"><?= __('sec_rule_type') ?></th>
                    <th style="padding:6px 10px;text-align:left;color:var(--text3);font-weight:600;font-size:.8rem"><?= __('sec_port') ?></th>
                    <th style="padding:6px 10px;text-align:left;color:var(--text3);font-weight:600;font-size:.8rem"><?= __('sec_service') ?></th>
                </tr></thead>
                <tbody>
<?php
$defaultRules = [
    ['ACCEPT', '22',    'SSH'],
    ['ACCEPT', '8006',  'PVE WebUI'],
    ['ACCEPT', '3128',  'SPICE Proxy'],
    ['DROP',   '111',   'rpcbind'],
    ['DROP',   '3306',  'MySQL'],
    ['DROP',   '5432',  'PostgreSQL'],
    ['DROP',   '5900',  'VNC'],
    ['DROP',   '6379',  'Redis'],
    ['DROP',   '11211', 'Memcached'],
    ['DROP',   '27017', 'MongoDB'],
];
foreach ($defaultRules as $i => $r):
    $isDrop = $r[0] === 'DROP';
    $color = $isDrop ? 'var(--red)' : 'var(--green)';
    $bg = $isDrop ? 'background:rgba(240,107,116,.03)' : '';
?>
                    <tr style="border-bottom:1px solid var(--border-subtle);<?= $bg ?>">
                        <td style="padding:5px 6px;text-align:center"><input type="checkbox" class="sec-def-cb" data-idx="<?= $i ?>" checked style="accent-color:var(--accent);cursor:pointer"></td>
                        <td style="padding:5px 10px;color:<?= $color ?>;font-weight:600"><?= $r[0] ?></td>
                        <td style="padding:5px 10px">IN</td>
                        <td style="padding:5px 10px;font-family:var(--mono)"><?= $r[1] ?></td>
                        <td style="padding:5px 10px"><?= $r[2] ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('secDefaultsModal')"><?= __('cancel') ?></button>
            <button class="btn btn-accent" onclick="secApplyDefaultsConfirm()"><?= __('sec_default_rules') ?></button>
        </div>
    </div>
</div>

<!-- ─ Security: Add Rule Modal ──────────────────────── -->
<div class="modal-overlay" id="secRuleModal">
    <div class="modal" style="max-width:460px">
        <div class="modal-head">
            <div class="modal-title"><?= __('sec_add_rule') ?></div>
            <button class="modal-close" onclick="closeModal('secRuleModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('sec_action') ?></label>
                    <select class="form-input" id="sarAction"><option value="DROP">DROP</option><option value="ACCEPT">ACCEPT</option><option value="REJECT">REJECT</option></select>
                </div>
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('sec_rule_type') ?></label>
                    <select class="form-input" id="sarType"><option value="in">IN</option><option value="out">OUT</option></select>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('sec_rule_dport') ?></label>
                    <input class="form-input" id="sarDport" placeholder="3306">
                </div>
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('sec_rule_source') ?></label>
                    <input class="form-input" id="sarSource" placeholder="10.0.0.0/8">
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 2fr;gap:10px;margin-bottom:10px">
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('fw_proto') ?></label>
                    <select class="form-input" id="sarProto"><option value="tcp">TCP</option><option value="udp">UDP</option></select>
                </div>
                <div class="form-group" style="margin:0">
                    <label class="form-label"><?= __('sec_rule_comment') ?></label>
                    <input class="form-input" id="sarComment" placeholder="Optional">
                </div>
            </div>
            <div class="form-group" style="margin:0">
                <label class="form-label">Level</label>
                <select class="form-input" id="sarLevel"><option value="node"><?= __('sec_node_level') ?></option><option value="dc"><?= __('sec_dc_level') ?></option></select>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('secRuleModal')"><?= __('cancel') ?></button>
            <button class="btn btn-accent" onclick="secSaveRule()"><?= __('save') ?></button>
        </div>
    </div>
</div>

<!-- FW Template Detail/Apply Modal -->
<div class="modal-overlay" id="fwTemplateModal">
    <div class="modal" style="max-width:580px">
        <div class="modal-head">
            <div class="modal-title" id="fwTplTitle">Template</div>
            <button class="modal-close" onclick="closeModal('fwTemplateModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div id="fwTplDesc" style="font-size:.8rem;color:var(--text3);margin-bottom:10px"></div>
            <div id="fwTplRules" style="max-height:250px;overflow-y:auto;margin-bottom:14px"></div>
            <div style="border-top:1px solid var(--border-subtle);padding-top:12px">
                <div class="form-group">
                    <label class="form-label"><?= __('fw_apply_to') ?></label>
                    <select class="form-input" id="fwTplTarget"><option value=""><?= __('fw_select_vm') ?></option></select>
                </div>
                <label style="display:flex;align-items:center;gap:8px;font-size:.8rem;margin-top:8px;cursor:pointer">
                    <input type="checkbox" id="fwTplClear">
                    <span><?= __('fw_clear_existing') ?></span>
                </label>
                <div id="fwTplClearWarn" style="display:none;font-size:.8rem;color:var(--red);margin-top:4px"><?= __('fw_clear_warn') ?></div>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('fwTemplateModal')"><?= __('cancel') ?></button>
            <span id="fwTplDeleteBtn"></span>
            <button class="btn btn-accent" onclick="fwApplyTemplate()"><?= __('fw_apply') ?></button>
        </div>
    </div>
</div>

<!-- FW Custom Template Builder Modal -->
<div class="modal-overlay" id="fwBuilderModal">
    <div class="modal" style="max-width:620px">
        <div class="modal-head">
            <div class="modal-title"><?= __('fw_create_custom') ?></div>
            <button class="modal-close" onclick="closeModal('fwBuilderModal')">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="fwbEditId" value="">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
                <div class="form-group"><label class="form-label"><?= __('fw_template_name') ?></label><input class="form-input" id="fwbName" maxlength="100"></div>
                <div class="form-group"><label class="form-label"><?= __('fw_template_desc') ?></label><input class="form-input" id="fwbDesc" maxlength="255"></div>
            </div>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                <span><?= __('sec_fw_rules') ?></span>
                <button class="btn btn-sm btn-green" onclick="fwbAddRow()" style="font-size:.8rem">+ <?= __('fw_add_rule') ?></button>
            </div>
            <div id="fwbRules" style="max-height:280px;overflow-y:auto"></div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('fwBuilderModal')"><?= __('cancel') ?></button>
            <button class="btn btn-accent" onclick="fwSaveCustom()"><?= __('fw_save_template') ?></button>
        </div>
    </div>
</div>

<!-- FW VM/CT Rule Viewer Modal -->
<div class="modal-overlay" id="fwVmRulesModal">
    <div class="modal" style="max-width:620px">
        <div class="modal-head">
            <div class="modal-title" id="fwVmRulesTitle">Firewall Rules</div>
            <button class="modal-close" onclick="closeModal('fwVmRulesModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div id="fwVmRulesContent" style="max-height:300px;overflow-y:auto"></div>
            <div style="border-top:1px solid var(--border-subtle);padding-top:12px;margin-top:12px">
                <div style="font-size:.8rem;font-weight:600;margin-bottom:8px"><?= __('fw_add_rule') ?></div>
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:6px;font-size:.8rem">
                    <select class="form-input" id="fwVmrAction" style="font-size:.8rem"><option>ACCEPT</option><option>DROP</option><option>REJECT</option></select>
                    <input class="form-input" id="fwVmrPort" placeholder="Port" style="font-size:.8rem">
                    <select class="form-input" id="fwVmrProto" style="font-size:.8rem"><option value="tcp">TCP</option><option value="udp">UDP</option></select>
                    <input class="form-input" id="fwVmrComment" placeholder="<?= __('sec_rule_comment') ?>" style="font-size:.8rem">
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-top:6px">
                    <input class="form-input" id="fwVmrSource" placeholder="<?= __('sec_rule_source') ?> (optional)" style="font-size:.8rem">
                    <button class="btn btn-sm btn-accent" onclick="fwVmAddRule()" style="font-size:.8rem"><?= __('fw_add_rule') ?></button>
                </div>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('fwVmRulesModal')"><?= __('close') ?></button>
        </div>
    </div>
</div>

<!-- ─ WireGuard Wizard Modal ───────────────────────────── -->
<div class="modal-overlay" id="wgWizardModal">
    <div class="modal" style="max-width:600px">
        <div class="modal-head">
            <div class="modal-title" id="wgWizardTitle">Neuer VPN-Tunnel</div>
            <button class="modal-close" onclick="closeModal('wgWizardModal')">&times;</button>
        </div>
        <div class="modal-body" id="wgWizardBody"></div>
        <div class="modal-foot" id="wgWizardFoot"></div>
    </div>
</div>

<!-- ─ WireGuard Add Peer Modal ────────────────────────── -->
<div class="modal-overlay" id="wgAddPeerModal">
    <div class="modal" style="max-width:640px">
        <div class="modal-head">
            <div class="modal-title" id="wgAddPeerTitle"><?= $lang === 'de' ? 'Peer hinzufügen' : 'Add Peer' ?></div>
            <button class="modal-close" onclick="closeModal('wgAddPeerModal')">&times;</button>
        </div>
        <div class="modal-body" id="wgAddPeerBody"></div>
        <div class="modal-foot" id="wgAddPeerFoot"></div>
    </div>
</div>

<!-- ─ WireGuard Edit Interface Modal ──────────────────── -->
<div class="modal-overlay" id="wgEditIfaceModal">
    <div class="modal" style="max-width:520px">
        <div class="modal-head">
            <div class="modal-title" id="wgEditIfaceTitle">Interface</div>
            <button class="modal-close" onclick="closeModal('wgEditIfaceModal')">&times;</button>
        </div>
        <div class="modal-body" id="wgEditIfaceBody"></div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('wgEditIfaceModal')"><?= $lang === 'de' ? 'Abbrechen' : 'Cancel' ?></button>
            <button class="btn btn-accent" id="wgEditIfaceSaveBtn" onclick="wgEditIfaceSave()"><?= $lang === 'de' ? 'Speichern' : 'Save' ?></button>
        </div>
    </div>
</div>

<!-- ─ WireGuard Logs Modal ────────────────────────────── -->
<div class="modal-overlay" id="wgLogsModal">
    <div class="modal" style="max-width:720px">
        <div class="modal-head">
            <div class="modal-title" id="wgLogsTitle">WireGuard Logs</div>
            <button class="modal-close" onclick="closeModal('wgLogsModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="display:flex;gap:6px;margin-bottom:10px">
                <button class="btn btn-sm" id="wgLogsRefreshBtn" onclick="wgRefreshLogs()" style="font-size:.8rem">Aktualisieren</button>
                <select id="wgLogsLines" onchange="wgRefreshLogs()" style="background:var(--surface-solid);border:1px solid var(--border-subtle);border-radius:4px;padding:3px 8px;font-size:.8rem;color:var(--text)">
                    <option value="30">30 Zeilen</option>
                    <option value="50" selected>50 Zeilen</option>
                    <option value="100">100 Zeilen</option>
                    <option value="200">200 Zeilen</option>
                </select>
            </div>
            <pre id="wgLogsContent" style="background:rgba(0,0,0,.3);border:1px solid var(--border-subtle);border-radius:8px;padding:12px;font-family:var(--mono);font-size:.8rem;line-height:1.6;overflow:auto;max-height:400px;color:var(--text2);margin:0;white-space:pre-wrap"></pre>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('wgLogsModal')"><?= $lang === 'de' ? 'Schließen' : 'Close' ?></button>
        </div>
    </div>
</div>

<!-- ─ WireGuard Edit Peer Modal ───────────────────────── -->
<div class="modal-overlay" id="wgEditPeerModal">
    <div class="modal" style="max-width:520px">
        <div class="modal-head">
            <div class="modal-title" id="wgEditPeerTitle">Peer bearbeiten</div>
            <button class="modal-close" onclick="closeModal('wgEditPeerModal')">&times;</button>
        </div>
        <div class="modal-body" id="wgEditPeerBody"></div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('wgEditPeerModal')"><?= $lang === 'de' ? 'Abbrechen' : 'Cancel' ?></button>
            <button class="btn btn-accent" id="wgEditPeerSaveBtn" onclick="wgEditPeerSave()"><?= $lang === 'de' ? 'Speichern' : 'Save' ?></button>
        </div>
    </div>
</div>

<!-- ─ WireGuard Import Config Modal ──────────────────── -->
<div class="modal-overlay" id="wgImportModal">
    <div class="modal" style="max-width:560px">
        <div class="modal-head">
            <div class="modal-title"><?= $lang === 'de' ? 'WireGuard Config importieren' : 'Import WireGuard Config' ?></div>
            <button class="modal-close" onclick="closeModal('wgImportModal')">&times;</button>
        </div>
        <div class="modal-body">
            <div style="background:rgba(122,180,240,.04);border:1px solid rgba(122,180,240,.1);border-radius:6px;padding:8px 12px;margin-bottom:14px;font-size:.8rem;color:var(--text2);line-height:1.5">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75" style="margin-right:4px;vertical-align:middle"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <?= $lang === 'de'
                    ? 'Config-Datei (.conf) eines anderen WireGuard-Servers einfügen oder hochladen. Die Datei wird unter /etc/wireguard/ gespeichert.'
                    : 'Paste or upload a config file (.conf) from another WireGuard server. It will be saved to /etc/wireguard/.' ?>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label class="form-label"><?= $lang === 'de' ? 'Interface-Name' : 'Interface name' ?></label>
                    <input class="form-input" id="wgImportIface" placeholder="wg0">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= $lang === 'de' ? 'Peer-Name' : 'Peer name' ?></label>
                    <input class="form-input" id="wgImportPeerName" placeholder="<?= $lang === 'de' ? 'z.B. Laptop, Handy, Evidia' : 'e.g. Laptop, Phone, Evidia' ?>">
                </div>
                <div class="form-group" style="display:flex;align-items:flex-end">
                    <label class="btn btn-sm" style="cursor:pointer;margin-bottom:0">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                        <?= $lang === 'de' ? '.conf hochladen' : 'Upload .conf' ?>
                        <input type="file" accept=".conf,.txt" id="wgImportFile" onchange="wgImportFileLoad(this)" style="display:none">
                    </label>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label"><?= $lang === 'de' ? 'Config-Inhalt' : 'Config content' ?></label>
                <textarea class="form-textarea" id="wgImportContent" style="min-height:200px;font-family:var(--mono);font-size:.8rem" placeholder="[Interface]
PrivateKey = ...
Address = 10.10.30.2/24

[Peer]
PublicKey = ...
Endpoint = ...
AllowedIPs = ..."></textarea>
            </div>
            <div class="form-row">
                <label class="form-check">
                    <input type="checkbox" id="wgImportAutoStart" checked>
                    <?= $lang === 'de' ? 'Tunnel starten + Autostart' : 'Start tunnel + enable at boot' ?>
                </label>
                <label class="form-check">
                    <input type="checkbox" id="wgImportAddFw">
                    <?= $lang === 'de' ? 'ListenPort in Firewall freigeben' : 'Open ListenPort in firewall' ?>
                </label>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('wgImportModal')"><?= $lang === 'de' ? 'Abbrechen' : 'Cancel' ?></button>
            <button class="btn btn-accent" onclick="wgImportSave()" id="wgImportBtn">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                <?= $lang === 'de' ? 'Importieren' : 'Import' ?>
            </button>
        </div>
    </div>
</div>

<div class="modal-overlay" id="wgLxcRouteModal">
    <div class="modal" style="max-width:760px">
        <div class="modal-head">
            <div class="modal-title">LXC Reachability Fix</div>
            <button class="modal-close" onclick="closeModal('wgLxcRouteModal')">&times;</button>
        </div>
        <div class="modal-body" id="wgLxcRouteBody"></div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('wgLxcRouteModal')"><?= $lang === 'de' ? 'Schließen' : 'Close' ?></button>
        </div>
    </div>
</div>

<!-- ─ Add Site Modal ──────────────────────────────────── -->
<div class="modal-overlay" id="addSiteModal">
    <div class="modal">
        <div class="modal-head">
            <div class="modal-title"><?= __('new_site') ?></div>
            <button class="modal-close" onclick="closeModal('addSiteModal')">&times;</button>
        </div>
        <div class="modal-body">
            <!-- Info -->
            <div style="background:rgba(122,180,240,.04);border:1px solid rgba(122,180,240,.1);border-radius:6px;padding:8px 12px;margin-bottom:14px;font-size:.8rem;color:var(--text2);line-height:1.5">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="1.75" style="margin-right:4px;vertical-align:middle"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                <?= $lang === 'de' ? 'Erstellt einen Nginx Reverse Proxy. Der DNS A-Record der Domain muss auf die IP dieses Servers zeigen.' : 'Creates an Nginx reverse proxy. The domain DNS A record must point to this server\'s IP.' ?>
            </div>
            <div class="form-group">
                <label class="form-label"><?= __('domains') ?></label>
                <input class="form-input" id="newDomain" placeholder="example.com, www.example.com">
                <div class="form-hint"><?= __('multi_domain_hint') ?></div>
            </div>
            <div class="form-group">
                <label class="form-label"><?= $lang === 'de' ? 'Alias-Domains (301-Weiterleitung)' : 'Alias domains (301 redirect)' ?></label>
                <input class="form-input" id="newAlias" placeholder="www.example.com, example.net">
                <div class="form-hint"><?= $lang === 'de' ? 'Leiten dauerhaft (301) auf die erste Domain oben um. Werden ins Zertifikat aufgenommen, damit auch https://alias sauber umleitet.' : 'Permanently (301) redirect to the first domain above. Included in the certificate so https://alias also redirects cleanly.' ?></div>
            </div>
            <div class="form-row" style="display:grid;grid-template-columns:1fr 100px;gap:8px">
                <div class="form-group">
                    <label class="form-label"><?= __('target_ip') ?></label>
                    <input class="form-input" id="newTargetIp" placeholder="10.10.10.100">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= __('target_port') ?></label>
                    <input class="form-input" id="newTargetPort" placeholder="80" value="80">
                </div>
            </div>
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
                <label class="form-check"><input type="checkbox" id="newSsl" checked> <?= __('enable_ssl') ?></label>
                <label class="form-check"><input type="checkbox" id="newForceSsl" checked> <?= __('force_ssl') ?></label>
                <label class="form-check"><input type="checkbox" id="newWs"> <?= __('enable_ws') ?></label>
            </div>
            <div style="display:flex;gap:8px;margin-top:8px;align-items:center" id="newSslMethodRow">
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap"><?= $lang === 'de' ? 'SSL-Validierung' : 'SSL validation' ?></label>
                <select class="form-input" id="newSslMethod" style="width:210px;padding:4px 6px;font-size:.8rem" onchange="toggleCfToken('new')">
                    <option value="nginx">nginx (HTTP-01)</option>
                    <option value="dns">Cloudflare DNS (DNS-01)</option>
                </select>
            </div>
            <div class="form-group" id="newCfTokenRow" style="display:none;margin-top:8px">
                <label class="form-label"><?= $lang === 'de' ? 'Cloudflare API-Token' : 'Cloudflare API token' ?></label>
                <input class="form-input" id="newCfToken" type="password" autocomplete="off" placeholder="<?= $lang === 'de' ? 'Token mit DNS-Edit-Recht für die Zone' : 'Token with DNS edit permission for the zone' ?>">
                <div class="form-hint"><?= $lang === 'de' ? 'Nötig für Domains hinter Cloudflare-Proxy (orange Wolke). Wird pro Domain root-only (0600) gespeichert.' : 'Needed for domains behind the Cloudflare proxy (orange cloud). Stored per-domain, root-only (0600).' ?></div>
            </div>
            <div style="display:flex;gap:8px;margin-top:8px;align-items:center">
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap"><?= __('max_upload') ?></label>
                <select class="form-input" id="newMaxUpload" style="width:90px;padding:4px 6px;font-size:.8rem">
                    <option value="">Default</option>
                    <option value="10">10 MB</option>
                    <option value="50">50 MB</option>
                    <option value="100" selected>100 MB</option>
                    <option value="500">500 MB</option>
                    <option value="1024">1 GB</option>
                    <option value="0">Unlimited</option>
                </select>
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap;margin-left:8px"><?= __('proxy_timeout') ?></label>
                <select class="form-input" id="newTimeout" style="width:80px;padding:4px 6px;font-size:.8rem">
                    <option value="">Default</option>
                    <option value="60" selected>60s</option>
                    <option value="120">120s</option>
                    <option value="300">300s</option>
                    <option value="600">600s</option>
                </select>
            </div>
            <div class="form-hint" style="margin-top:6px"><?= __('dns_hint') ?></div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('addSiteModal')"><?= __('cancel') ?></button>
            <button class="btn btn-accent" onclick="addSite()"><?= __('create_site') ?></button>
        </div>
    </div>
</div>

<!-- ─ Add Site Progress Modal ─────────────────────────── -->
<div class="modal-overlay" id="addSiteProgressModal">
    <div class="modal" style="max-width:640px">
        <div class="modal-head">
            <div class="modal-title" id="addSiteProgressTitle"><?= $lang === 'de' ? 'Site wird erstellt' : 'Creating Site' ?></div>
            <button class="modal-close" id="addSiteProgressClose" onclick="closeModal('addSiteProgressModal');loadNginx();loadStats();" style="display:none">&times;</button>
        </div>
        <div class="modal-body">
            <div id="addSiteProgressSteps" style="display:flex;flex-direction:column;gap:6px"></div>
        </div>
        <div class="modal-foot">
            <button class="btn" id="addSiteProgressDone" onclick="closeModal('addSiteProgressModal');loadNginx();loadStats();" style="display:none"><?= $lang === 'de' ? 'Fertig' : 'Done' ?></button>
        </div>
    </div>
</div>

<!-- ─ Edit Site Modal ─────────────────────────────────── -->
<div class="modal-overlay" id="editSiteModal">
    <div class="modal">
        <div class="modal-head">
            <div class="modal-title" id="editSiteTitle"><?= __('edit') ?></div>
            <button class="modal-close" onclick="closeModal('editSiteModal')">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="editSiteFile">
            <!-- Compact Settings -->
            <div class="form-group">
                <label class="form-label"><?= __('domains') ?></label>
                <input class="form-input" id="editDomains" placeholder="example.com, www.example.com">
            </div>
            <div class="form-group">
                <label class="form-label"><?= $lang === 'de' ? 'Alias-Domains (301-Weiterleitung)' : 'Alias domains (301 redirect)' ?></label>
                <input class="form-input" id="editAlias" placeholder="www.example.com, example.net">
                <div class="form-hint"><?= $lang === 'de' ? 'Leiten dauerhaft (301) auf die erste Domain oben um. Werden ins Zertifikat aufgenommen.' : 'Permanently (301) redirect to the first domain above. Included in the certificate.' ?></div>
            </div>
            <div class="form-row" style="display:grid;grid-template-columns:1fr 100px;gap:8px">
                <div class="form-group">
                    <label class="form-label"><?= __('target_ip') ?></label>
                    <input class="form-input" id="editTargetIp" placeholder="10.10.10.100">
                </div>
                <div class="form-group">
                    <label class="form-label"><?= __('target_port') ?></label>
                    <input class="form-input" id="editTargetPort" placeholder="80">
                </div>
            </div>
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center">
                <label class="form-check"><input type="checkbox" id="editSsl"> <?= __('enable_ssl') ?></label>
                <label class="form-check"><input type="checkbox" id="editForceSsl"> <?= __('force_ssl') ?></label>
                <label class="form-check"><input type="checkbox" id="editWs"> <?= __('enable_ws') ?></label>
            </div>
            <div style="display:flex;gap:8px;margin-top:8px;align-items:center" id="editSslMethodRow">
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap"><?= $lang === 'de' ? 'SSL-Validierung' : 'SSL validation' ?></label>
                <select class="form-input" id="editSslMethod" style="width:210px;padding:4px 6px;font-size:.8rem" onchange="toggleCfToken('edit')">
                    <option value="nginx">nginx (HTTP-01)</option>
                    <option value="dns">Cloudflare DNS (DNS-01)</option>
                </select>
            </div>
            <div class="form-group" id="editCfTokenRow" style="display:none;margin-top:8px">
                <label class="form-label"><?= $lang === 'de' ? 'Cloudflare API-Token' : 'Cloudflare API token' ?></label>
                <input class="form-input" id="editCfToken" type="password" autocomplete="off" placeholder="<?= $lang === 'de' ? 'Leer lassen = gespeicherten Token behalten' : 'Leave empty = keep stored token' ?>">
                <div class="form-hint"><?= $lang === 'de' ? 'Nötig für Domains hinter Cloudflare-Proxy. Wird root-only (0600) gespeichert. Methode jederzeit umstellbar.' : 'Needed for domains behind the Cloudflare proxy. Stored root-only (0600). Method switchable anytime.' ?></div>
            </div>
            <div style="display:flex;gap:8px;margin-top:8px;margin-bottom:12px;align-items:center">
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap"><?= __('max_upload') ?></label>
                <select class="form-input" id="editMaxUpload" style="width:90px;padding:4px 6px;font-size:.8rem">
                    <option value="">Default</option>
                    <option value="10">10 MB</option>
                    <option value="50">50 MB</option>
                    <option value="100">100 MB</option>
                    <option value="500">500 MB</option>
                    <option value="1024">1 GB</option>
                    <option value="0">Unlimited</option>
                </select>
                <label style="font-size:.8rem;color:var(--text2);white-space:nowrap;margin-left:8px"><?= __('proxy_timeout') ?></label>
                <select class="form-input" id="editTimeout" style="width:80px;padding:4px 6px;font-size:.8rem">
                    <option value="">Default</option>
                    <option value="60">60s</option>
                    <option value="120">120s</option>
                    <option value="300">300s</option>
                    <option value="600">600s</option>
                </select>
            </div>
            <!-- Custom Config (collapsible) -->
            <div style="border-top:1px solid var(--border-subtle);padding-top:10px;margin-top:4px">
                <div style="display:flex;align-items:center;gap:6px;cursor:pointer;user-select:none" onclick="var el=document.getElementById('editConfigWrap');el.style.display=el.style.display==='none'?'':'none'">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="var(--text3)" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
                    <span style="font-size:.8rem;color:var(--text3);font-weight:600"><?= __('custom_config') ?></span>
                </div>
                <div id="editConfigWrap" style="display:none;margin-top:8px">
                    <textarea class="form-textarea" id="editSiteContent" style="min-height:200px;font-family:var(--mono);font-size:.8rem"></textarea>
                </div>
            </div>
        </div>
        <div class="modal-foot">
            <button class="btn" onclick="closeModal('editSiteModal')"><?= __('cancel') ?></button>
            <button class="btn btn-accent" onclick="saveSite()"><?= __('save_reload') ?></button>
        </div>
    </div>
</div>

<!-- ─ Toast Container ─────────────────────────────────── -->
<div class="toast-container" id="toasts" aria-live="polite"></div>


<script>
const CSRF = '<?= $csrf ?>';
const LANG = '<?= $lang ?>';
const T = <?= json_encode($t, JSON_UNESCAPED_UNICODE) ?>;
</script>

<!-- JS-Module, aufgeteilt nach Feature -->
<?php $jsv = fn($f) => APP_VERSION . '-' . (@filemtime(__DIR__ . '/' . $f) ?: time()); ?>
<script src="js/core.js?v=<?= $jsv('js/core.js') ?>"></script>
<script src="js/dashboard.js?v=<?= $jsv('js/dashboard.js') ?>"></script>
<script src="js/fail2ban.js?v=<?= $jsv('js/fail2ban.js') ?>"></script>
<script src="js/nginx.js?v=<?= $jsv('js/nginx.js') ?>"></script>
<script src="js/vms.js?v=<?= $jsv('js/vms.js') ?>"></script>
<script src="js/zfs.js?v=<?= $jsv('js/zfs.js') ?>"></script>
<script src="js/wireguard.js?v=<?= $jsv('js/wireguard.js') ?>"></script>
<script src="js/security.js?v=<?= $jsv('js/security.js') ?>"></script>
<script src="js/firewall.js?v=<?= $jsv('js/firewall.js') ?>"></script>
<script src="js/updates.js?v=<?= $jsv('js/updates.js') ?>"></script>

<footer class="site-footer">
    <div>FloppyOps Lite <span style="font-family:var(--mono)">v<?= APP_VERSION ?></span> · &copy; <?= date('Y') ?> Florian Hesse</div>
    <div style="display:flex;align-items:center;gap:16px">
        <a href="https://comnic-it.de" target="_blank" rel="noopener">comnic-it.de</a>
        <a href="https://github.com/floppy007/floppyops-lite" target="_blank" rel="noopener" style="display:flex;align-items:center;gap:6px">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/></svg>
            GitHub
        </a>
    </div>
</footer>

</body>
</html>
