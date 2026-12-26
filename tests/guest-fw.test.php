<?php
// Gast-Firewall (api/firewall.php) gegen ein nachgebildetes pvesh, das sich wie
// PVE verhält: neue Regeln oben, Positionen rücken nach dem Löschen nach,
// falsche Prüfsumme wird abgelehnt. Aufruf: php tests/guest-fw.test.php
$RULES = []; $OPTS = []; $LOG = []; $REFUSE = null; $DOWN = false;
function digest(): string { global $RULES; return sha1(json_encode($RULES)); }
function runRootHelper(string $verb, array $args = [], ?string $stdin = null): array {
    global $RULES, $OPTS, $LOG, $REFUSE, $DOWN;
    $no = fn($m) => ['ok' => false, 'code' => 255, 'out' => '', 'err' => $m];
    $yes = fn($o = '') => ['ok' => true, 'code' => 0, 'out' => $o, 'err' => ''];
    if ($DOWN) return $no('pvesh: Verbindung abgelehnt');
    $path = array_shift($args); $o = [];
    for ($i = 0; $i + 1 < count($args); $i += 2) $o[substr($args[$i], 2)] = $args[$i + 1];
    if ($verb === 'pvesh-get') {
        if (str_ends_with($path, '/options')) return $yes(json_encode($OPTS));
        $l = []; foreach ($RULES as $p => $r) $l[] = $r + ['pos' => $p, 'digest' => digest()];
        return $yes(json_encode($l));
    }
    $LOG[] = $verb;
    if ($verb === 'pvesh-set') { $OPTS = $o + $OPTS; return $yes(); }
    if ($verb === 'pvesh-create') {
        if ($REFUSE !== null && ($o['dport'] ?? '') === $REFUSE) return $no('invalid port');
        array_unshift($RULES, $o); return $yes();
    }
    if (isset($o['digest']) && $o['digest'] !== digest()) return $no('detected modified configuration');
    $pos = (int)basename($path);
    if (!isset($RULES[$pos])) return $no("no rule at position $pos");
    array_splice($RULES, $pos, 1); return $yes();
}
function rootHelperText(array $r): string { return trim($r['out'] . $r['err']); }
function csrf_check(): void {}
$src = file_get_contents(__DIR__ . '/../index.php');
foreach (['pveGet', 'pveTry', 'pveDo', 'pveDeleteRule', 'pveArgs'] as $fn) {
    preg_match("/^function $fn\\(.*?^}/ms", $src, $m) or exit("$fn nicht gefunden\n");
    eval($m[0]);
}
$fw = str_replace('__DIR__', var_export(sys_get_temp_dir() . '/lite-gfw-' . getmypid() . '/api', true), file_get_contents(__DIR__ . '/../api/firewall.php'));
@mkdir(sys_get_temp_dir() . '/lite-gfw-' . getmypid() . '/data', 0700, true);
@mkdir(sys_get_temp_dir() . '/lite-gfw-' . getmypid() . '/api', 0700, true);
eval('?>' . $fw);
require __DIR__ . '/../api/security.php';
$_SERVER['REQUEST_METHOD'] = 'POST';
function call(string $a, array $post): array { $_POST = $post + ['vmid' => '100', 'type' => 'lxc']; ob_start(); handleFirewallAPI($a); return json_decode(ob_get_clean(), true); }
function ports(): string { global $RULES; return implode(' ', array_map(fn($r) => $r['action'][0] . ($r['dport'] ?? '*'), $RULES)); }
$ok = 0; $bad = 0;
function check(string $n, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; if (!$c) echo "FEHLER: $n (" . ports() . ")\n"; }
$R = fn($a, $p, $x = []) => ['action' => $a, 'type' => 'in', 'enable' => '1', 'proto' => 'tcp', 'dport' => $p] + $x;
$_POST = []; ob_start(); $_SERVER['REQUEST_METHOD'] = 'GET'; handleFirewallAPI('fw-templates'); $tpl = json_decode(ob_get_clean(), true)['builtin'][0]['id']; $_SERVER['REQUEST_METHOD'] = 'POST';
$apply = fn($rules, $clear = '') => call('fw-vm-apply-template', ['template_id' => $tpl, 'clear_existing' => $clear, 'rules_override' => json_encode($rules)]);

$r = $apply([$R('ACCEPT', '22'), $R('ACCEPT', '80'), $R('DROP', '81')]);
check('Reihenfolge wie in der Vorlage', $r['ok'] && ports() === 'A22 A80 D81');
check('Firewall an mit DROP, und zwar zuletzt', $OPTS === ['enable' => '1', 'policy_in' => 'DROP'] && end($LOG) === 'pvesh-set');

$RULES = [$R('ACCEPT', '99')]; $OPTS = []; $REFUSE = '80';
$r = $apply([$R('ACCEPT', '22'), $R('ACCEPT', '80'), $R('ACCEPT', '443')], '1');
check('abgelehnte Regel: Fehler, alles wie vorher, Firewall nicht eingeschaltet', !$r['ok'] && ports() === 'A99' && $OPTS === []);
$REFUSE = null;

$RULES = [$R('ACCEPT', '99'), $R('DROP', '98'), $R('ACCEPT', '97')];
$r = $apply([$R('ACCEPT', '22'), $R('ACCEPT', '80')], '1');
check('Ersetzen entfernt genau die alten Regeln', $r['ok'] && ports() === 'A22 A80');

$RULES = [$R('ACCEPT', '22', ['enable' => '0'])]; $RULES[0]['enable'] = 0;
$r = $apply([$R('ACCEPT', '22')]);
check('abgeschaltete Regel zählt nicht als vorhanden', $r['added'] === 1 && ports() === 'A22 A22');
$r = $apply([$R('ACCEPT', '22')]);
check('vorhandene Regel wird nicht doppelt angelegt', $r['added'] === 0);

$RULES = [$R('ACCEPT', '1'), $R('ACCEPT', '2')]; $alt = digest(); array_shift($RULES);
$r = call('fw-vm-delete-rule', ['pos' => '0', 'digest' => $alt]);
check('Löschen aus veralteter Liste trifft keine fremde Regel', !$r['ok'] && ports() === 'A2');
$r = call('fw-vm-delete-rule', ['pos' => '0', 'digest' => digest()]);
check('Löschen aus aktueller Liste geht', $r['ok'] && ports() === '');

$r = call('fw-vm-add-rule', ['rule_action' => 'DROP', 'rule_type' => 'in', 'dport' => ' 80,443 ', 'proto' => 'tcp', 'source' => '10.0.0.0/8 ']);
check('Port und Quelle bleiben erhalten statt still wegzufallen', $r['ok'] && $RULES[0]['dport'] === '80,443' && $RULES[0]['source'] === '10.0.0.0/8');

foreach (['80,443', '0', 'abc'] as $p) {
    $r = call('fw-template-save', ['name' => 'x', 'rules' => json_encode([$R('ACCEPT', $p)])]);
    check("Vorlage mit Port $p abgelehnt statt als offene Regel gespeichert", !$r['ok'] && str_contains($r['error'], 'Port'));
}
$RULES = []; $apply([$R('ACCEPT', '0')]);
check('Port 0 wird nicht zu „alle Ports“', !array_filter($RULES, fn($x) => !isset($x['dport'])));

$P = fn() => $R('ACCEPT', '8006', ['enable' => 1]);
$RULES = [$P(), $R('ACCEPT', '22'), $P(), $R('ACCEPT', '443')];
$sec = function (string $a, array $post) { $_POST = $post; ob_start(); handleSecurityAPI($a); return json_decode(ob_get_clean(), true); };
$r = $sec('sec-pve-public-toggle', ['enable' => '0']);
check('PVE öffentlich aus: nur die 8006-Regeln weg', $r['ok'] && ports() === 'A22 A443');
$REFUSE = '8006'; $r = $sec('sec-pve-public-toggle', ['enable' => '1']); $REFUSE = null;
check('PVE öffentlich an, PVE lehnt ab: Fehler', !$r['ok'] && !$r['enabled']);

$DOWN = true;
check('PVE weg: Schalter meldet Fehler', !call('fw-vm-toggle', ['enable' => '1'])['ok']);
$_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = ['vmid' => '100', 'type' => 'lxc'];
check('PVE weg: keine leere Regelliste', !call('fw-vm-rules', [])['ok']);
shell_exec('rm -r ' . escapeshellarg(sys_get_temp_dir() . '/lite-gfw-' . getmypid()));
echo "$ok bestanden, $bad fehlgeschlagen\n";
exit($bad ? 1 : 0);
