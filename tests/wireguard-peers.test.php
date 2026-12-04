<?php
// Regression tests for the [Peer] block handling in api/wireguard.php.
//
//     php tests/wireguard-peers.test.php
//
// wg-remove-peer used to drop every peer before the removed one (the buffer
// of the previous block was reset at each [Peer] without being written out).

require __DIR__ . '/../api/wireguard.php';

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

$k = fn(string $c): string => str_repeat($c, 43) . '=';
[$a, $b, $c, $d] = [$k('A'), $k('B'), $k('C'), $k('D')];

$conf = "[Interface]\n# server\nPrivateKey = {$k('P')}\nAddress = 10.8.0.1/24\nListenPort = 51820\n\n"
    . "[Peer]\n# alice\nPublicKey = $a\nAllowedIPs = 10.8.0.2/32\n\n"
    . "[Peer]\n# bob\n# FloppyOps-ClientEndpoint: [2001:db8::1]:51820\nPublicKey = $b\nAllowedIPs = 10.8.0.3/32\n\n"
    . "[Peer]\n# carol\nPublicKey = $c\nAllowedIPs = 10.8.0.4/32\n";

echo "wgRemovePeerBlock\n";
foreach (['erster' => [$a, 'alice'], 'mittlerer' => [$b, 'bob'], 'letzter' => [$c, 'carol']] as $label => [$key, $name]) {
    $r = wgRemovePeerBlock($conf, $key);
    $others = array_diff([$a, $b, $c], [$key]);
    $keep = true;
    foreach ($others as $o) $keep = $keep && substr_count($r['content'], "PublicKey = $o") === 1;
    check($r['removed'] === 1 && strpos($r['content'], $key) === false && $keep
        && substr_count($r['content'], '[Peer]') === 2 && strpos($r['content'], "# $name\n") === false
        && strpos($r['content'], "[Interface]\n# server\n") === 0,
        "$label Peer entfernt, alle anderen Peers und [Interface] bleiben", $r['content']);
}

$r = wgRemovePeerBlock($conf, $d);
check($r['removed'] === 0 && $r['content'] === $conf, 'unbekannter Key: Config unverändert');

$r = wgRemovePeerBlock($conf, $b);
check(count($r['blocks']) === 1 && str_contains($r['blocks'][0], 'FloppyOps-ClientEndpoint: [2001:db8::1]:51820'),
    'entfernter Block wird vollständig zurückgegeben ([ im Kommentar)', implode("\n---\n", $r['blocks']));
check(str_contains($r['content'], "# alice\nPublicKey = $a\nAllowedIPs = 10.8.0.2/32\n\n[Peer]\n# carol"),
    'Reihenfolge und Leerzeilen der übrigen Peers bleiben', $r['content']);

$mixed = "[Interface]\nPrivateKey = {$k('P')}\n\n[peer]\npublickey=$a # alice\n\n[Peer]\nPublicKey = $b\n";
$r = wgRemovePeerBlock($mixed, $a);
check($r['removed'] === 1 && !str_contains($r['content'], $a) && str_contains($r['content'], "PublicKey = $b"),
    'Groß-/Kleinschreibung und Kommentar hinter dem Key wie wg-quick', $r['content']);

$crlf = str_replace("\n", "\r\n", $conf);
$r = wgRemovePeerBlock($crlf, $a);
check($r['removed'] === 1 && substr_count($r['content'], 'PublicKey = ') === 2, 'CRLF-Zeilenenden');

$prefix = "[Interface]\nPrivateKey = {$k('P')}\n\n[Peer]\nPublicKey = $a\n# note mentioning $b\nAllowedIPs = 10.8.0.2/32\n\n[Peer]\nPublicKey = $b\n";
$r = wgRemovePeerBlock($prefix, $b);
check($r['removed'] === 1 && str_contains($r['content'], "PublicKey = $a"), 'Key nur im Kommentar eines anderen Peers zählt nicht', $r['content']);

$dup = $conf . "\n[Peer]\nPublicKey = $a\nAllowedIPs = 10.8.0.9/32\n";
$r = wgRemovePeerBlock($dup, $a);
check($r['removed'] === 2 && !str_contains($r['content'], $a) && str_contains($r['content'], $b) && str_contains($r['content'], $c),
    'doppelte Blöcke desselben Keys werden beide entfernt');

echo "wgIfaceParam\n";
foreach (['wg0', 'wg-test0', 'wg_lab.1', 'wg123456789012a'] as $ok) {
    check(wgIfaceParam($ok) === $ok, "Interface erlaubt: $ok");
}
foreach (['', '-wg0', 'wg 0', "wg0\n", 'wg0;id', '../wg0', 'wg1234567890123x', 'wg/0'] as $bad) {
    check(wgIfaceParam($bad) === null, 'Interface abgelehnt: ' . json_encode($bad));
}

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
