<?php
// Tests for the host firewall endpoints in api/security.php with a stubbed
// root helper (no PVE needed).
//
//     php tests/security-fw.test.php
//
// Checks that rules with a port always carry a protocol, that a failing
// pvesh call is reported as ok:false, and that sec-fw-enable never switches
// the firewall on unless the SSH (22) and 8006 ACCEPT rules exist.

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
function pveGet(string $path, array $default = []): array {
    $d = json_decode(runRootHelper('pvesh-get', [$path])['out'] ?: 'null', true);
    return is_array($d) ? $d : $default;
}
function pveArgs(string $path, array $opts): array {
    $args = [$path];
    foreach ($opts as $k => $v) foreach ((array)$v as $one) { $args[] = '--' . $k; $args[] = (string)$one; }
    return $args;
}
function pveCreate(string $path, array $opts = []): string { return rootHelperText(runRootHelper('pvesh-create', pveArgs($path, $opts))); }
function pveSet(string $path, array $opts): string { return rootHelperText(runRootHelper('pvesh-set', pveArgs($path, $opts))); }
function pveDelete(string $path): string { return rootHelperText(runRootHelper('pvesh-delete', [$path])); }
function csrf_check(): void {}

require __DIR__ . '/../api/security.php';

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

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
