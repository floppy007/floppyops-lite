<?php
// Second factor at login: who is asked, who is let in, what is sent to PVE.
//
//     php tests/login-tfa.test.php
//
// PVE and PAM are stubs; the real check runs against a PVE host.

$TICKET = null;   // what PVE answers
$ASKED = 0;       // how often PVE was asked
$PAM = [];        // what the PAM helper answers
$ADMIN = true;    // PVE admin rights
function pveTicket(string $userId, string $pass, ?string $challenge = null): ?array { global $TICKET, $ASKED; $ASKED++; return $TICKET; }
function pveCheckAdmin(string $ticket): bool { global $ADMIN; return $ADMIN; }
function authenticatePamUser(string $user, string $pass): array { global $PAM; return $PAM + ['user' => $user, 'method' => 'pam']; }
function __(string $key): string { return $key; }
function pamCheckAdmin(string $user): bool { return $user === 'root'; }

$src = file_get_contents(__DIR__ . '/../index.php');
foreach (['pveTicketChallenge', 'needSecondFactor', 'authenticateUser', 'tfaResponse', 'panelAddress'] as $fn) {
    preg_match("/^function $fn\\(.*?^}/ms", $src, $m) or exit("$fn nicht gefunden\n");
    eval($m[0]);
}
preg_match("/^const PVE_ADMIN_REQUIRED.*?;$/m", $src, $m) or exit("Konstante nicht gefunden\n");
eval($m[0]);

$pass = 0; $fail = 0;
function ok(bool $c, string $name): void { global $pass, $fail; if ($c) { $pass++; echo "  ok    $name\n"; } else { $fail++; echo "  FAIL  $name\n"; } }

$full = ['ticket' => 'PVE:root@pam:6900::sig', 'username' => 'root@pam'];
$need = ['ticket' => 'PVE:!tfa!' . rawurlencode('{"totp":true,"recovery":[0,1]}') . ':6900::sig', 'username' => 'root@pam', 'NeedTFA' => 1];
$login = function (string $method, array $pam, ?array $ticket, bool $admin = true, string $user = 'root'): array {
    global $PAM, $TICKET, $ADMIN, $ASKED;
    [$PAM, $TICKET, $ADMIN, $ASKED] = [$pam, $ticket, $admin, 0];
    return authenticateUser($user, 'pw', $method);
};
$in = fn(array $r): bool => $r['ok'] === true;
$asks = fn(array $r): bool => $r['ok'] === false && isset($r['pending']);
$out = fn(array $r): bool => $r['ok'] === false && !isset($r['pending']) && !empty($r['error']);

$r = $login('pam', ['ok' => true, 'tfa' => false], null);
ok($in($r) && $ASKED === 0, 'Linux login without a factor works without PVE');
$r = $login('pam', ['ok' => true, 'tfa' => true], $need);
ok($asks($r) && $r['pending']['user'] === 'root@pam' && $r['pending']['method'] === 'pam' && $r['pending']['challenge']['totp'] === true, 'Linux login with a factor asks for it');
$r = $login('pam', ['ok' => true, 'tfa' => true], null);
ok($out($r) && !empty($r['password_ok']), 'Linux login with a factor is refused if PVE does not answer, not counted as wrong password');
ok($in($login('pam', ['ok' => true, 'tfa' => true], $full)), 'helper unsure, PVE says no factor: logged in');
$r = $login('pam', ['ok' => false, 'error' => 'x'], $need);
ok($out($r) && $ASKED === 0, 'wrong Linux password: no second step');
$r = $login('pam', ['ok' => true, 'tfa' => true], $need, true, 'bob');
ok($out($r) && $ASKED === 0, 'no admin rights: no second step');

ok($in($login('pve', [], $full)), 'PVE login without a factor');
ok($asks($login('pve', [], $need, false)), 'PVE login with a factor asks for it (first ticket has no rights yet)');
ok($out($login('pve', [], $full, false)), 'PVE login without admin rights is refused');
ok($asks($login('auto', ['ok' => true, 'tfa' => false], $need)), 'auto: a PVE challenge does not fall through to PAM');
ok($asks($login('pve', [], ['ticket' => $need['ticket'], 'username' => 'root@pam'])), 'challenge ticket without NeedTFA is still no login');
ok(pveTicketChallenge(['ticket' => 'x', 'NeedTFA' => 1]) === [], 'unreadable challenge offers nothing, but is no login');

$c = ['totp' => true, 'recovery' => [0], 'webauthn' => ['publicKey' => []]];
ok(tfaResponse($c, 'totp', ' 123 456 ') === 'totp:123456', 'TOTP code, spaces allowed');
ok(tfaResponse($c, 'totp', '12345a') === null, 'TOTP: digits only');
ok(tfaResponse($c, 'recovery', 'ab12-cd34-ef56-7890') === 'recovery:ab12-cd34-ef56-7890', 'recovery key');
ok(tfaResponse($c, 'webauthn', '{"id":"x"}') === 'webauthn:{"id":"x"}', 'WebAuthn answer');
ok(tfaResponse($c, 'yubico', str_repeat('c', 44)) === null, 'method PVE did not offer is refused');
ok(tfaResponse($c, 'u2f', '{}') === null && tfaResponse($c, '', '1') === null, 'unknown method is refused');

ok(panelAddress('p.example', 'p.example:8443') === 'p.example:8443', 'address: port from the browser if nginx drops it');
ok(panelAddress('p.example:8443', 'p.example') === 'p.example', 'address: browser port wins behind a proxy');
ok(panelAddress('p.example:8443', '') === 'p.example:8443', 'address: nothing sent, Host is used');
ok(panelAddress('p.example', 'evil.example') === 'p.example', 'address: another host is ignored');
ok(panelAddress("p.example\r\nX: 1", 'p.example') === '' && panelAddress('p.example', "p.example\r\nX: 1") === 'p.example', 'address: no header injection');

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
