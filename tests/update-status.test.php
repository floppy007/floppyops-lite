<?php
// Status of the background updater as the panel shows it (api/updates.php).
//
//     php tests/update-status.test.php
//
// update.sh --panel starts the real run through systemd-run and writes
// result "running"; the panel polls update-pull-status until a result is there.

require __DIR__ . '/../api/updates.php';

$pass = 0;
$fail = 0;
function check(bool $cond, string $name, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok    $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name\n";
        if ($detail !== '') echo '        ' . str_replace("\n", "\n        ", $detail) . "\n";
    }
}

echo "updaterStatusView\n";
$now = 1800000000;
$run = ['time' => $now - 30, 'result' => 'running', 'installed' => '1.6.0', 'latest' => '', 'message' => 'Update läuft'];
check(updaterStatusView($run, false, $now)['result'] === 'running', 'running, frisch, noch ohne Lock: bleibt running');
check(updaterStatusView(['time' => $now - 600] + $run, true, $now)['result'] === 'running', 'running mit gehaltenem Lock: bleibt running, auch nach 10 min');
$stale = updaterStatusView(['time' => $now - 120] + $run, false, $now);
check($stale['result'] === 'error' && strpos($stale['message'], 'journalctl') !== false && $stale['time'] === $now - 120,
    'running ohne Lock nach 2 min: error mit Hinweis, Zeit bleibt', json_encode($stale));
$ok = ['time' => $now - 5000, 'result' => 'ok', 'installed' => '1.6.0', 'latest' => '1.6.0', 'message' => 'v1.6.0 installiert'];
check(updaterStatusView($ok, false, $now) === $ok, 'fertiges Ergebnis bleibt unverändert');
check(updaterStatusView([], false, $now)['result'] === '', 'leere Datei ergibt leeres Ergebnis');

echo "liteUpdaterRunning\n";
$lock = tempnam(sys_get_temp_dir(), 'fol-lock');
check(liteUpdaterRunning($lock) === false, 'freies Lock: läuft nicht');
// hold the lock in another process, like update.sh does with flock 9
$proc = proc_open(['flock', $lock, 'sleep', '1'], [], $pipes);
usleep(300000);
check(liteUpdaterRunning($lock) === true, 'Lock von anderem Prozess gehalten: läuft');
proc_close($proc); // waits until flock and sleep are done
check(liteUpdaterRunning($lock) === false, 'nach Ende des Prozesses: läuft nicht mehr');
check(liteUpdaterRunning('/nonexistent/update.lock') === false, 'fehlende Lock-Datei: läuft nicht');
unlink($lock);

echo "aptUpgradeView\n";
$run = ['running' => true, 'ok' => null, 'output' => '', 'started_at' => $now - 600];
check(aptUpgradeView($run, true, $now)['running'] === true, 'Unit läuft: bleibt running');
$cut = aptUpgradeView($run, false, $now);
check($cut['running'] === false && $cut['ok'] === false && $cut['output'] !== '', 'running ohne Unit: abgebrochen, neuer Lauf möglich');
check(aptUpgradeView(['started_at' => $now - 3] + $run, false, $now)['running'] === true, 'gerade gestartet: noch nicht abgebrochen');
check(aptUpgradeView([], false, $now)['running'] === false, 'noch nie gelaufen');

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail === 0 ? 0 : 1);
