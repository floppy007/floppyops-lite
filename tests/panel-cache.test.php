<?php
// Zwischenspeicher der Listen und das Lesen der Gast-Firewall aus /etc/pve.
// Aufruf: php tests/panel-cache.test.php
$dir = sys_get_temp_dir() . '/lite-cache-' . getmypid();
mkdir("$dir/data", 0700, true);
$src = file_get_contents(__DIR__ . '/../index.php');
foreach (['cacheRead', 'cacheWrite', 'cacheDropAll'] as $fn) {
    preg_match("/^function $fn\\(.*?^}/ms", $src, $m) or exit("$fn nicht gefunden\n");
    eval(str_replace('__DIR__', var_export($dir, true), $m[0]));
}
require __DIR__ . '/../api/firewall.php';
$ok = 0; $bad = 0;
function check(string $n, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; if (!$c) echo "FEHLER: $n\n"; }

cacheWrite('zfs', '{"a":1}', microtime(true));
check('geschriebener Stand wird gelesen', cacheRead('zfs', 5) === '{"a":1}');
check('abgelaufener Stand gilt nicht', cacheRead('zfs', 0) === null);
$started = microtime(true);
cacheDropAll();
check('Änderung verwirft den Stand', cacheRead('zfs', 5) === null);
cacheWrite('zfs', '{"alt":1}', $started);
check('vor der Änderung begonnene Abfrage wird nicht gespeichert', cacheRead('zfs', 5) === null);
cacheWrite('zfs', '{"neu":1}', $started + 2);
check('danach begonnene Abfrage wird gespeichert', cacheRead('zfs', 5) === '{"neu":1}');

mkdir("$dir/pve/lxc", 0700, true); mkdir("$dir/pve/firewall");
file_put_contents("$dir/pve/lxc/100.conf", "hostname: a\nnet0: name=eth0,bridge=vmbr0,ip=10.0.0.5/24\n\n[alt]\nnet1: name=eth1,ip=8.8.8.8/24\n");
$g = fwGuestFromFiles('lxc', 100, "$dir/pve");
check('ohne .fw-Datei: keine Optionen, keine Regeln', $g['options'] === [] && $g['rule_count'] === 0);
check('Netz nur aus dem aktuellen Teil, nicht aus Snapshots', array_keys($g['config']) === ['net0']);
file_put_contents("$dir/pve/firewall/100.fw", "[OPTIONS]\n\nenable: 1\npolicy_in: DROP\n\n[ALIASES]\n\nx 10.0.0.1\n\n[RULES]\n\n# Notiz\nIN ACCEPT -p tcp -dport 22 # SSH\n|IN ACCEPT -p tcp -dport 80\nGROUP web\n");
$g = fwGuestFromFiles('lxc', 100, "$dir/pve");
check('Optionen gelesen', $g['options'] === ['enable' => '1', 'policy_in' => 'DROP']);
check('Regeln gezählt, auch abgeschaltete und Gruppen', $g['rule_count'] === 3);
check('unlesbarer Gast geht über pvesh', fwGuestFromFiles('qemu', 100, "$dir/pve") === null);
shell_exec('rm -r ' . escapeshellarg($dir));
echo "$ok bestanden, $bad fehlgeschlagen\n";
exit($bad ? 1 : 0);
