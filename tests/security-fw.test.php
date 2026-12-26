<?php
// Tests for the host firewall endpoints in api/security.php with a stubbed
// root helper (no PVE needed).
//
//     php tests/security-fw.test.php
//
// Checks that rules with a port always carry a protocol, that a failing
// pvesh call is reported as ok:false, and that sec-fw-enable never switches
// the firewall on unless the SSH (22) and 8006 ACCEPT rules exist.

define('SEC_WG_DIR', '/nonexistent'); // not the tunnels of the machine the test runs on
$CALLS = [];
$RULES = [];        // what "pvesh get .../rules" returns
$FAIL = [];         // verb => true: helper call fails
$CREATE_ADDS = true; // a successful create appears in the rule list

function runRootHelper(string $verb, array $args = [], ?string $stdin = null): array {
    global $CALLS, $RULES, $FAIL, $CREATE_ADDS;
    $CALLS[] = array_merge([$verb], array_map('strval', $args));
    if (!empty($FAIL[$verb])) return ['ok' => false, 'code' => 255, 'out' => '', 'err' => "$verb failed: proto: missing property"];
    if ($verb === 'pvesh-get') return ['ok' => true, 'code' => 0, 'out' => json_encode($RULES), 'err' => ''];
    if ($verb === 'pvesh-create' && $CREATE_ADDS) {
        $rule = ['pos' => count($RULES), 'enable' => 1];
        for ($i = 1; $i + 1 < count($args); $i += 2) $rule[substr($args[$i], 2)] = $args[$i + 1];
        $rule['enable'] = (int)$rule['enable'];
        $RULES[] = $rule;
    }
    return ['ok' => true, 'code' => 0, 'out' => '', 'err' => ''];
}
function rootHelperText(array $r): string { return trim($r['out'] . $r['err']); }
function rootHelperJson(array $r): ?array { $d = json_decode(trim($r['out']), true); return is_array($d) ? $d : null; }
$src = file_get_contents(__DIR__ . '/../index.php');
foreach (['pveGet', 'pveTry', 'pveDo', 'pveDeleteRule', 'pveArgs'] as $fn) {
    preg_match("/^function $fn\\(.*?^}/ms", $src, $m) or exit("$fn nicht gefunden\n");
    eval($m[0]);
}
function csrf_check(): void {}

require __DIR__ . '/../api/security.php';
// Listening ports from a stub, not from the machine running the test
$bin = sys_get_temp_dir() . '/lite-ss-' . getmypid();
mkdir($bin);
file_put_contents("$bin/ss", "#!/bin/sh\n[ \"\$1\" = -tlnH ] && echo 'LISTEN 0 1 0.0.0.0:22 0.0.0.0:*'\nexit 0\n");
chmod("$bin/ss", 0755);
putenv("PATH=$bin:" . getenv('PATH'));
$_SERVER['SERVER_PORT'] = '8006';
register_shutdown_function(static function () use ($bin) { unlink("$bin/ss"); rmdir($bin); });

$pass = 0;
$fail = 0;
function check(bool $cond, string $name, $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $name\n"; return; }
    $fail++;
    echo "  FAIL  $name\n";
    if ($detail !== '') echo '        ' . str_replace("\n", "\n        ", is_string($detail) ? $detail : json_encode($detail)) . "\n";
}

function call(string $action, array $post): array {
    global $CALLS;
    $CALLS = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $post;
    ob_start();
    handleSecurityAPI($action);
    return json_decode(ob_get_clean(), true) ?? [];
}
function verbs(string $verb): array {
    global $CALLS;
    return array_values(array_filter($CALLS, fn($c) => $c[0] === $verb));
}
function enabledFirewall(): bool {
    foreach (verbs('pvesh-set') as $c) if (in_array('--enable', $c, true)) return true;
    return false;
}
function argOf(array $call, string $opt): ?string {
    $i = array_search('--' . $opt, $call, true);
    return $i === false ? null : $call[$i + 1];
}
function reset_state(array $rules = [], array $fail = [], bool $adds = true): void {
    global $RULES, $FAIL, $CREATE_ADDS;
    [$RULES, $FAIL, $CREATE_ADDS] = [$rules, $fail, $adds];
}

echo "sec-fw-enable\n";
foreach (['node', 'dc'] as $level) {
    reset_state([], ['pvesh-create' => true]);
    $r = call('sec-fw-enable', ['level' => $level]);
    check(empty($r['ok']) && !enabledFirewall() && count(verbs('pvesh-create')) === 1,
        "$level: Regel für 22 scheitert -> Firewall bleibt aus, ok:false", $r);

    reset_state();
    $r = call('sec-fw-enable', ['level' => $level]);
    $creates = verbs('pvesh-create');
    $ports = array_map(fn($c) => argOf($c, 'dport'), $creates);
    $protos = array_unique(array_map(fn($c) => argOf($c, 'proto'), $creates));
    check(!empty($r['ok']) && enabledFirewall() && $ports === ['22', '8006'] && $protos === ['tcp'],
        "$level: legt 22 und 8006 mit proto tcp an, dann enable", $GLOBALS['CALLS']);
    $set = verbs('pvesh-set')[0] ?? [];
    $expect = $level === 'dc' ? '/cluster/firewall/options' : '/firewall/options';
    check(str_ends_with($set[1] ?? '', $expect) && str_starts_with($creates[0][1], $level === 'dc' ? '/cluster/' : '/nodes/'),
        "$level: Regeln und enable auf der richtigen Ebene", $GLOBALS['CALLS']);

    reset_state([], [], false);
    $r = call('sec-fw-enable', ['level' => $level]);
    check(empty($r['ok']) && !enabledFirewall(), "$level: Regel nach dem Anlegen nicht lesbar -> Firewall bleibt aus", $r);

    reset_state([], ['pvesh-get' => true]);
    $r = call('sec-fw-enable', ['level' => $level]);
    check(empty($r['ok']) && !enabledFirewall() && !verbs('pvesh-create'), "$level: Regeln nicht lesbar -> nichts geändert", $r);
}

reset_state([
    ['pos' => 0, 'action' => 'ACCEPT', 'type' => 'in', 'macro' => 'SSH', 'enable' => 1],
    ['pos' => 1, 'action' => 'ACCEPT', 'type' => 'in', 'proto' => 'tcp', 'dport' => '8006', 'enable' => 1],
]);
$r = call('sec-fw-enable', ['level' => 'node']);
check(!empty($r['ok']) && enabledFirewall() && !verbs('pvesh-create'), 'vorhandene SSH-Makro- und 8006-Regel: nichts neu angelegt');

reset_state([
    ['pos' => 0, 'action' => 'ACCEPT', 'type' => 'in', 'proto' => 'tcp', 'dport' => '22', 'enable' => 0],
    ['pos' => 1, 'action' => 'ACCEPT', 'type' => 'in', 'proto' => 'udp', 'dport' => '8006', 'enable' => 1],
]);
$r = call('sec-fw-enable', ['level' => 'node']);
check(!empty($r['ok']) && count(verbs('pvesh-create')) === 2, 'deaktivierte 22-Regel und UDP-8006 zählen nicht');

reset_state([], ['pvesh-set' => true]);
$r = call('sec-fw-enable', ['level' => 'node']);
check(empty($r['ok']), 'enable scheitert -> ok:false');

echo "Regeln mit Port\n";
reset_state();
$r = call('sec-fw-add-rule', ['rule_action' => 'DROP', 'type' => 'in', 'dport' => '3306', 'level' => 'node']);
check(!empty($r['ok']) && argOf(verbs('pvesh-create')[0], 'proto') === 'tcp', 'add-rule ohne proto -> tcp');
reset_state();
$r = call('sec-fw-add-rule', ['rule_action' => 'ACCEPT', 'type' => 'in', 'dport' => '51820', 'proto' => 'udp', 'level' => 'dc']);
check(!empty($r['ok']) && argOf(verbs('pvesh-create')[0], 'proto') === 'udp', 'add-rule mit proto udp');
reset_state();
$r = call('sec-fw-add-rule', ['rule_action' => 'ACCEPT', 'type' => 'in', 'source' => '10.0.0.0/8', 'proto' => 'tcp', 'level' => 'node']);
check(!empty($r['ok']) && argOf(verbs('pvesh-create')[0], 'proto') === null, 'add-rule ohne Port: kein proto (alle Protokolle)');
reset_state();
$r = call('sec-fw-add-rule', ['rule_action' => 'ACCEPT', 'type' => 'in', 'dport' => '80', 'proto' => 'icmp; x', 'level' => 'node']);
check(empty($r['ok']) && !verbs('pvesh-create'), 'add-rule mit ungültigem proto abgelehnt');
reset_state([], ['pvesh-create' => true]);
$r = call('sec-fw-add-rule', ['rule_action' => 'DROP', 'type' => 'in', 'dport' => '3306', 'level' => 'node']);
check(empty($r['ok']) && str_contains($r['error'] ?? '', 'nicht angelegt'), 'add-rule: pvesh-Fehler -> ok:false', $r);
reset_state();
$r = call('sec-fw-block', ['port' => '6379']);
check(!empty($r['ok']) && argOf(verbs('pvesh-create')[0], 'proto') === 'tcp', 'block mit proto tcp');
reset_state([], ['pvesh-create' => true]);
$r = call('sec-fw-block', ['port' => '6379']);
check(empty($r['ok']), 'block: pvesh-Fehler -> ok:false');
reset_state();
$r = call('sec-fw-defaults', ['selected' => '[0,3]']);
$c = verbs('pvesh-create');
check(!empty($r['ok']) && ($r['added'] ?? 0) === 2 && count($c) === 2 && argOf($c[0], 'proto') === 'tcp' && argOf($c[1], 'proto') === 'tcp',
    'defaults mit proto tcp');
reset_state([], ['pvesh-create' => true]);
$r = call('sec-fw-defaults', ['selected' => '[0]']);
check(empty($r['ok']) && ($r['added'] ?? -1) === 0, 'defaults: pvesh-Fehler -> ok:false');
reset_state([], ['pvesh-delete' => true]);
$r = call('sec-fw-delete-rule', ['pos' => '3', 'level' => 'node']);
check(empty($r['ok']), 'delete-rule: pvesh-Fehler -> ok:false');

// ── Plan vor dem Einschalten ──
$tcp = "LISTEN 0 4096 0.0.0.0:111 0.0.0.0:*\nLISTEN 0 511 0.0.0.0:80 0.0.0.0:*\nLISTEN 0 1 *:8006 *:*\nLISTEN 0 1 127.0.0.1:85 0.0.0.0:*\n"
    . "LISTEN 0 1 [::1]:9000 [::]:*\nLISTEN 0 1 [::]:443 [::]:*\nLISTEN 0 1 0.0.0.0:3306 0.0.0.0:*\nLISTEN 0 1 0.0.0.0:7700 0.0.0.0:*\n";
$udp = "UNCONN 0 0 0.0.0.0%vmbr1:67 0.0.0.0:*\nUNCONN 0 0 127.0.0.1:323 0.0.0.0:*\nUNCONN 0 0 0.0.0.0:45123 0.0.0.0:*\n";
$rule = fn($a, $p, $e = 1) => ['action' => $a, 'type' => 'in', 'proto' => 'tcp', 'dport' => $p, 'enable' => $e];
$names = fn(array $l) => implode(' ', array_map(fn($p) => $p['port'] . '/' . $p['proto'], $l));
$plan = secFwEnablePlan($tcp, $udp, [51820], [], 8443);
check($names($plan['open']) === '22/tcp 67/udp 80/tcp 443/tcp 7700/tcp 8006/tcp 8443/tcp 51820/udp', 'Plan: genutzte Ports, Panel und WireGuard frei', $names($plan['open']));
check($names($plan['blocked']) === '111/tcp 3306/tcp', 'Plan: riskante Dienste bleiben zu', $names($plan['blocked']));
$plan = secFwEnablePlan($tcp, '', [], [$rule('DROP', '7700'), $rule('ACCEPT', '80'), $rule('ACCEPT', '22'), $rule('ACCEPT', '443', 0), $rule('DROP', '8006')], 443);
check($names($plan['open']) === '443/tcp 8006/tcp', 'Plan: eigene Regeln bleiben, abgeschaltete zählt nicht', $names($plan['open']));

$own = [['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'macro' => 'Web', 'source' => '10.0.0.0/8'],
    ['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'proto' => 'tcp', 'dport' => '7000:7800,8443', 'source' => '10.0.0.0/8'],
    ['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'proto' => 'tcp', 'dport' => '22,8006', 'source' => '10.0.0.0/8']];
$plan = secFwEnablePlan($tcp, '', [], $own, 8443);
check($plan['open'] === [], 'Plan: Makro, Liste und Bereich zählen als eigene Regel', $names($plan['open']));
$macro = fn(string $m) => ['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'macro' => $m, 'source' => '10.0.0.0/8'];
$plan = secFwEnablePlan("LISTEN 0 1 *:3128 *:*\nLISTEN 0 1 *:6801 *:*\n", "UNCONN 0 0 0.0.0.0:500 0.0.0.0:*\n", [51820],
    [$macro('SSH'), $macro('PMG'), $macro('SPICEproxy'), $macro('Ceph'), $macro('IPsec'), $macro('SMB')], 8006);
check($names($plan['open']) === '51820/udp', 'Plan: alle PVE-Makros zählen, auch mit Bereich; SMB gibt WireGuard nicht als geregelt aus', $names($plan['open']));
check(!secHasAcceptRule([$own[1]], 9000) && !secHasAcceptRule([$own[0]], 443, 'udp'), 'Port außerhalb des Bereichs und anderes Protokoll zählen nicht');
check(secNodeFirewallOn(['enable' => 1], []) && !secNodeFirewallOn(['enable' => 1], ['enable' => 0]) && !secNodeFirewallOn([], ['enable' => 1]),
    'Node filtert, sobald das Datacenter an ist, außer sie ist ausdrücklich aus');

// ── Login-Bremse: ein Zähler je Konto (Funktionen aus index.php) ──
$src = file_get_contents(__DIR__ . '/../index.php');
preg_match('/^function loginThrottleUser.*?^}/ms', $src, $m); eval($m[0]);
check(loginThrottleUser('ROOT') === 'root' && loginThrottleUser('root@pam') === 'root' && loginThrottleUser('root@pve') === 'root@pve', 'root und root@pam teilen einen Zähler');
preg_match('/^function authenticatePamUser.*?^}/ms', $src, $m); eval($m[0]);
check(authenticatePamUser('root@a1', 'x')['error'] === 'Linux-Authentifizierung fehlgeschlagen', 'PAM: fremder Realm wird abgelehnt');

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
