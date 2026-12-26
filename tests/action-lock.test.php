<?php
// Sperre für schreibende Aktionen: Funktion aus index.php, ohne Panel zu starten.
// Aufruf: php tests/action-lock.test.php
$src = file_get_contents(__DIR__ . '/../index.php');
preg_match('/^function apiWriteLock\(.*?^}/ms', $src, $m) or exit("apiWriteLock nicht gefunden\n");
eval($m[0]);
$ok = 0; $bad = 0;
function check(string $n, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; if (!$c) echo "FEHLER: $n\n"; }
$f = tempnam(sys_get_temp_dir(), 'lite-lock.');
$free = function () use ($f) { $h = fopen($f, 'c'); $r = flock($h, LOCK_EX | LOCK_NB); fclose($h); return $r; };

// Kind hält die Sperre 1 s, startet einen Hintergrundjob, der den Deskriptor erbt
$code = $m[0] . '$h = apiWriteLock(' . var_export($f, true) . '); echo "da\n"; proc_open("sleep 4", [], $p); sleep(1);';
$p = popen(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), 'r');
fgets($p);
check('zweite Aktion läuft in die Wartezeit', apiWriteLock($f, 0.2) === false);
$t = microtime(true);
$h = apiWriteLock($f, 3.0);
check('wartet und bekommt die Sperre nach dem Ende der ersten', is_resource($h));
check('Hintergrundjob hält die Sperre nicht fest', microtime(true) - $t < 2.5);
check('Sperre ist exklusiv', !$free());
flock($h, LOCK_UN);
check('nach Freigabe wieder frei', $free());
check('nicht anlegbare Sperrdatei blockiert das Panel nicht', apiWriteLock('/nicht/da/action.lock', 0.1) === null);
unlink($f);
echo "$ok bestanden, $bad fehlgeschlagen\n";
exit($bad ? 1 : 0);
