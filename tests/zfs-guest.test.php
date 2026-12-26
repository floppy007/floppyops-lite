<?php
// Rollback nur bei gestopptem Gast. Aufruf: php tests/zfs-guest.test.php
$STATUS = null;
function pveTry(string $path): ?array { global $STATUS; return $STATUS === null ? null : ['status' => $STATUS]; }
require __DIR__ . '/../api/zfs.php';
$d = sys_get_temp_dir() . '/lite-zg-' . getmypid(); mkdir("$d/lxc", 0700, true); mkdir("$d/qemu-server");
touch("$d/lxc/100.conf"); touch("$d/qemu-server/101.conf");
$ok = 0; $bad = 0;
function check(string $n, bool $c): void { global $ok, $bad; $c ? $ok++ : $bad++; if (!$c) echo "FEHLER: $n\n"; }
$STATUS = 'running';
check('laufender CT abgelehnt', zfsRunningGuest('rpool/data/subvol-100-disk-0', $d) !== null);
check('laufende VM abgelehnt', zfsRunningGuest('rpool/data/vm-101-disk-2', $d) !== null);
check('Dataset ohne Gast erlaubt', zfsRunningGuest('tank/daten', $d) === null);
check('Platte ohne Gast-Config erlaubt', zfsRunningGuest('rpool/data/vm-999-disk-0', $d) === null);
$STATUS = 'stopped';
check('gestoppter CT erlaubt', zfsRunningGuest('rpool/data/subvol-100-disk-0', $d) === null);
$STATUS = null;
check('Status unbekannt: abgelehnt', zfsRunningGuest('rpool/data/subvol-100-disk-0', $d) !== null);
shell_exec('rm -r ' . escapeshellarg($d));
echo "$ok bestanden, $bad fehlgeschlagen\n";
exit($bad ? 1 : 0);
