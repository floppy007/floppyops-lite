<?php
/**
 * FloppyOps Lite — API: WireGuard
 *
 * WireGuard VPN Tunnel-Verwaltung — Tunnel-Status, Config lesen/speichern,
 * Keys generieren, Tunnel erstellen/loeschen/starten/stoppen, Peers
 * hinzufuegen/bearbeiten/entfernen, Config importieren.
 *
 * Endpoints: wg-status, wg-config, wg-save, wg-genkeys, wg-net-ifaces, wg-list-ifaces, wg-create, wg-delete, wg-control, wg-add-peer, wg-update-peer, wg-remove-peer, wg-server-info, wg-import, wg-logs
 */

/**
 * Helper: WireGuard Config-Datei schreiben (direkt oder via sudo).
 *
 * @param string $path Pfad zur Config-Datei
 * @param string $content Neuer Config-Inhalt
 * @return bool true wenn erfolgreich
 */
// Derive a WireGuard public key from a private key without going through a
// shell. The legacy "echo '$priv' | wg pubkey" pattern lets a single quote
// in the input close the shell-quoted string and execute arbitrary code,
// which is reachable via user-controlled imported configs.
function wgPubkeyFromPrivate(string $privateKey): string {
    $privateKey = trim($privateKey);
    if ($privateKey === '' || !preg_match('#^[A-Za-z0-9+/=]+$#', $privateKey)) {
        return '';
    }
    $wg = findExecutable(['/usr/bin/wg', '/usr/local/bin/wg']);
    if ($wg === null) return '';

    $proc = proc_open(
        [$wg, 'pubkey'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($proc)) return '';

    fwrite($pipes[0], $privateKey . "\n");
    fclose($pipes[0]);
    $out = trim(stream_get_contents($pipes[1]) ?: '');
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return $out;
}

function wgWriteConf(string $path, string $content): array {
    $written = @file_put_contents($path, $content);
    if ($written !== false) {
        return ['ok' => true, 'output' => ''];
    }

    $tmp = tempnam('/tmp', 'wgconf_');
    if ($tmp === false || @file_put_contents($tmp, $content) === false) {
        return ['ok' => false, 'error' => 'Temporäre WireGuard-Datei konnte nicht erstellt werden', 'output' => ''];
    }

    $output = '';
    $copyCmd = buildSudoCommand(['/usr/bin/cp', $tmp, $path], '2>&1');
    $chmodCmd = buildSudoCommand(['/bin/chmod', '0640', $path], '2>&1');
    $chownCmd = buildSudoCommand(['/usr/bin/chown', 'root:www-data', $path], '2>&1');

    if ($copyCmd === null || $chmodCmd === null || $chownCmd === null) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'sudo ist für WireGuard-Schreibzugriff nicht verfügbar', 'output' => ''];
    }

    $output .= trim((string)(shell_exec($copyCmd) ?? ''));
    $chmodOut = trim((string)(shell_exec($chmodCmd) ?? ''));
    $chownOut = trim((string)(shell_exec($chownCmd) ?? ''));
    @unlink($tmp);

    $combinedOutput = trim(implode("\n", array_filter([$output, $chmodOut, $chownOut], static fn($v) => $v !== '')));
    $ok = is_file($path) && ((string)@file_get_contents($path) === $content);

    if (!$ok) {
        return [
            'ok' => false,
            'error' => 'WireGuard-Konfiguration konnte nicht gespeichert werden',
            'output' => $combinedOutput,
        ];
    }

    return ['ok' => true, 'output' => $combinedOutput];
}

function wgBuildPeerMetaLines(array $meta): string {
    $lines = '';
    $map = [
        'private_key' => 'ClientPrivateKey',
        'address' => 'ClientAddress',
        'dns' => 'ClientDNS',
        'allowed_ips' => 'ClientAllowedIPs',
        'endpoint' => 'ClientEndpoint',
    ];
    foreach ($map as $key => $label) {
        $value = trim((string)($meta[$key] ?? ''));
        if ($value === '') continue;
        $lines .= "# FloppyOps-$label: $value\n";
    }
    return $lines;
}

function wgRemoveConf(string $path): void {
    if (!is_file($path)) {
        return;
    }

    if (@unlink($path)) {
        return;
    }

    $rmCmd = buildSudoCommand(['/usr/bin/rm', '-f', $path], '2>/dev/null');
    if ($rmCmd !== null) {
        shell_exec($rmCmd);
    }
}

// PostUp/PostDown lines run as ROOT via wg-quick. Without filtering, an authed
// user could smuggle "/bin/bash -c ..." through the config and reach root.
// We allow only the commands the in-UI wizard generates plus a handful of
// well-known migration patterns. Anything else is rejected (create) or
// stripped with a warning (import).
function wgIsAllowedPostHookCommand(string $cmd): bool {
    $cmd = trim($cmd);
    if ($cmd === '') return false;
    if (str_contains($cmd, '..')) return false;
    if (preg_match('/[`$&]|\|\||;|\n|\r/', $cmd)) return false;

    $ifc = '[a-zA-Z0-9._%-]{1,15}';
    $cidr = '[0-9a-fA-F:./]+';

    $patterns = [
        '#^echo [01] > /proc/sys/net/(ipv4|ipv6)/[a-zA-Z0-9._/-]+$#',
        '#^sysctl -w net\.(ipv4|ipv6)\.[a-z0-9_.]+=[01]$#',
        '#^ip6?tables -t nat -[ADI] POSTROUTING( -s ' . $cidr . ')? -o ' . $ifc . ' -j MASQUERADE$#',
        '#^ip6?tables -[ADI] FORWARD -i ' . $ifc . '( -o ' . $ifc . ')? -j (ACCEPT|DROP|REJECT)$#',
        '#^ip6?tables -[ADI] FORWARD -o ' . $ifc . ' -j (ACCEPT|DROP|REJECT)$#',
        '#^ip route (add|del|replace) ' . $cidr . ' dev ' . $ifc . '$#',
        '#^resolvconf -[ad] tun\.' . $ifc . '( -m [0-9]+)?( -x)?$#',
    ];

    foreach ($patterns as $p) {
        if (preg_match($p, $cmd)) return true;
    }
    return false;
}

function wgValidatePostHook(string $line): array {
    $line = trim($line);
    if ($line === '') return ['ok' => true, 'sanitized' => '', 'rejected' => []];

    $commands = preg_split('/\s*;\s*/', $line) ?: [];
    $allowed = [];
    $rejected = [];
    foreach ($commands as $cmd) {
        $cmd = trim($cmd);
        if ($cmd === '') continue;
        if (wgIsAllowedPostHookCommand($cmd)) {
            $allowed[] = $cmd;
        } else {
            $rejected[] = $cmd;
        }
    }

    return [
        'ok' => empty($rejected),
        'sanitized' => implode('; ', $allowed),
        'rejected' => $rejected,
    ];
}

function wgPrepareImportedConfig(string $content, string $peerName = ''): array {
    $prepared = trim($content);
    $warnings = [];

    if ($peerName !== '' && preg_match('/^\[Interface\]\s*$/mi', $prepared)) {
        $prepared = preg_replace('/^\[Interface\]\s*$/mi', "[Interface]\n# " . $peerName, $prepared, 1) ?? $prepared;
        $prepared = preg_replace('/^\[Peer\]\s*$/mi', "[Peer]\n# " . $peerName, $prepared, 1) ?? $prepared;
    }

    $hasDns = preg_match('/^DNS\s*=\s*.+$/mi', $prepared) === 1;
    $hasResolvconf = findExecutable(['/usr/bin/resolvconf', '/bin/resolvconf']) !== null;
    if ($hasDns && !$hasResolvconf) {
        $prepared = preg_replace('/^DNS\s*=.*$/mi', '# DNS entfernt beim Import: resolvconf nicht vorhanden', $prepared) ?? $prepared;
        $warnings[] = 'DNS-Zeile beim Import deaktiviert: resolvconf ist auf diesem Host nicht installiert';
    }

    $hookCheck = wgSanitizePostHooksInConfig($prepared);
    $prepared = $hookCheck['content'];
    $warnings = array_merge($warnings, $hookCheck['warnings']);

    return [
        'content' => rtrim($prepared) . "\n",
        'warnings' => $warnings,
    ];
}

// Rewrite hook lines (PreUp/PreDown/PostUp/PostDown) in a full config blob.
// Lines are parsed the way wg-quick parses them: everything from the first
// '#' is a comment, the key is the text before the first '=', surrounding
// whitespace is trimmed and keys match case-insensitively. A plain
// "^PostUp" regex missed " PostUp", "postup", "PreUp" and "PreDown", all of
// which wg-quick runs as ROOT. Disallowed commands are stripped and returned
// as warnings plus a strict-error list so callers can choose to reject
// (wg-save) or accept-with-warnings (wg-import).
function wgSanitizePostHooksInConfig(string $content): array {
    $warnings = [];
    $errors = [];
    $hooks = ['preup' => 'PreUp', 'predown' => 'PreDown', 'postup' => 'PostUp', 'postdown' => 'PostDown'];
    $lines = explode("\n", $content);
    foreach ($lines as $i => $line) {
        $hashPos = strpos($line, '#');
        $stripped = $hashPos === false ? $line : substr($line, 0, $hashPos);
        $eqPos = strpos($stripped, '=');
        $rawKey = $eqPos === false ? $stripped : substr($stripped, 0, $eqPos);
        $key = strtolower((string)preg_replace('/\A[[:space:]]+|[[:space:]]+\z/', '', $rawKey));
        if (!isset($hooks[$key])) continue;

        $hook = $hooks[$key];
        $value = $eqPos === false ? $stripped : substr($stripped, $eqPos + 1);
        $value = (string)preg_replace('/\A[[:space:]]+|[[:space:]]+\z/', '', $value);
        if (str_contains($value, "\0")) {
            $check = ['ok' => false, 'sanitized' => '', 'rejected' => ['NUL-Byte']];
        } else {
            $check = wgValidatePostHook($value);
        }
        if ($check['ok']) {
            if ($check['sanitized'] !== '') $lines[$i] = $hook . ' = ' . $check['sanitized'];
            continue;
        }
        $rejected = implode(' ; ', $check['rejected']);
        $errors[] = $hook . ': ' . $rejected;
        if ($check['sanitized'] !== '') {
            $warnings[] = $hook . ': unzulaessige Befehle entfernt (' . implode(', ', $check['rejected']) . ')';
            $lines[$i] = $hook . ' = ' . $check['sanitized'];
            continue;
        }
        $warnings[] = $hook . ': Zeile entfernt - Befehle nicht auf der Allowlist (' . implode(', ', $check['rejected']) . ')';
        $lines[$i] = '# ' . $hook . ' entfernt: ' . preg_replace('/[\x00-\x1f\x7f]/', '', $rejected);
    }
    return ['content' => implode("\n", $lines), 'warnings' => $warnings, 'errors' => $errors];
}

function wgParseRouteNetworks(string $raw): array
{
    $items = preg_split('/[\s,;]+/', trim($raw)) ?: [];
    $routes = [];
    foreach ($items as $item) {
        $item = trim($item);
        if ($item === '') continue;
        if (!preg_match('#^\d{1,3}(?:\.\d{1,3}){3}/\d{1,2}$#', $item)) continue;
        $routes[$item] = true;
    }
    return array_keys($routes);
}

// ── Strenge Eingabe-Validierung für WireGuard-Felder ─────────────────
// Diese Prüfungen schließen zwei Lücken: (1) Command-Injection in den
// `wg set`-Aufrufen, die direkt mit shell_exec liefen, und (2) Config-
// Injection — ein in einem Feld eingeschmuggeltes Newline schreibt sonst
// eine zusätzliche Zeile (z.B. `PostUp = /bin/bash …`) in die .conf, die
// wg-quick beim Start als ROOT ausführt. Anchor `\A…\z` statt `^…$`, damit
// ein abschließendes "\n" nicht durchrutscht.

// WireGuard-Schlüssel: base64-kodierter 32-Byte-Wert = 43 Zeichen + '='.
function wgValidKey(string $k): bool {
    return (bool)preg_match('#\A[A-Za-z0-9+/]{43}=\z#', trim($k));
}

// Einzelnes IPv4/IPv6-CIDR; Host-Teil muss eine gültige IP sein.
function wgValidCidr(string $item): bool {
    $item = trim($item);
    if ($item === '' || preg_match('/\s/', $item)) return false;
    $parts = explode('/', $item, 2);
    if (filter_var($parts[0], FILTER_VALIDATE_IP) === false) return false;
    if (isset($parts[1]) && !preg_match('/\A\d{1,3}\z/', $parts[1])) return false;
    return true;
}

// Komma-getrennte CIDR-Liste (AllowedIPs / Address).
function wgValidCidrList(string $s): bool {
    $s = trim($s);
    if ($s === '') return false;
    foreach (preg_split('/\s*,\s*/', $s) as $item) {
        if (!wgValidCidr($item)) return false;
    }
    return true;
}

// Endpoint host:port — host = IPv4, [IPv6] oder DNS-Name.
function wgValidEndpoint(string $s): bool {
    $s = trim($s);
    if (preg_match('#\A\[[0-9a-fA-F:]+\]:\d{1,5}\z#', $s)) return true;
    return (bool)preg_match('#\A[A-Za-z0-9.\-_]+:\d{1,5}\z#', $s);
}

// Verbietet Steuerzeichen (CR/LF), die Config-Zeilen einschmuggeln könnten.
function wgHasCtrl(string $s): bool {
    return preg_match('/[\r\n]/', $s) === 1;
}

// `wg set …` ohne Shell ausführen (argv-basiert via sudo). Schließt die
// Command-Injection in wg-add-peer / wg-remove-peer endgültig: selbst wenn
// eine Validierung künftig gelockert wird, gibt es keinen Shell-Parser mehr.
function wgRunWgSet(array $args): string {
    $wg = findExecutable(['/usr/bin/wg', '/usr/local/bin/wg']);
    $sudo = findExecutable(['/usr/bin/sudo', '/bin/sudo']);
    if ($wg === null || $sudo === null) return '';
    $proc = proc_open(
        array_merge([$sudo, '-n', $wg, 'set'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($proc)) return '';
    fclose($pipes[0]);
    $out = trim((string)stream_get_contents($pipes[1]));
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return trim($out . "\n" . $err);
}

function wgIsPrivateIpv4Cidr(string $cidr): bool
{
    $ip = explode('/', $cidr, 2)[0] ?? '';
    return (bool)preg_match('#^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[0-1])\.)#', $ip);
}

function wgGetBridgeIpv4(string $bridge): ?string
{
    if ($bridge === '') return null;
    $raw = shell_exec("ip -4 -o addr show dev " . escapeshellarg($bridge) . " 2>/dev/null") ?? '';
    if (preg_match('/inet\s+(\d+\.\d+\.\d+\.\d+)\//', $raw, $m)) {
        return $m[1];
    }
    return null;
}

function wgParsePctNetworks(string $configRaw): array
{
    $nets = [];
    foreach (explode("\n", trim($configRaw)) as $line) {
        if (!preg_match('/^(net\d+):\s+(.+)$/', trim($line), $m)) continue;
        $attrs = ['slot' => $m[1]];
        foreach (explode(',', $m[2]) as $part) {
            $part = trim($part);
            if ($part === '') continue;
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $attrs[$key] = $value;
        }
        $nets[] = [
            'slot' => $attrs['slot'],
            'name' => $attrs['name'] ?? '',
            'bridge' => $attrs['bridge'] ?? '',
            'ip' => $attrs['ip'] ?? '',
            'gateway' => $attrs['gw'] ?? '',
        ];
    }
    return $nets;
}

function wgChooseLxcRouteTarget(array $nets): ?array
{
    foreach ($nets as $net) {
        if (!wgIsPrivateIpv4Cidr($net['ip'] ?? '')) continue;
        $gateway = trim($net['gateway'] ?? '');
        if ($gateway === '') {
            $gateway = wgGetBridgeIpv4($net['bridge'] ?? '') ?? '';
        }
        if ($gateway === '') continue;
        return [
            'iface' => $net['name'] ?? '',
            'bridge' => $net['bridge'] ?? '',
            'ip' => $net['ip'] ?? '',
            'gateway' => $gateway,
        ];
    }
    return null;
}

function wgInspectLxcReachability(int $vmid, array $routes): array
{
    $configRaw = shell_exec('sudo pct config ' . escapeshellarg((string)$vmid) . ' 2>/dev/null') ?? '';
    $nets = wgParsePctNetworks($configRaw);
    $target = wgChooseLxcRouteTarget($nets);
    $routeRaw = shell_exec('sudo pct exec ' . escapeshellarg((string)$vmid) . ' -- ip -4 route show table main 2>/dev/null') ?? '';
    $addrRaw = shell_exec('sudo pct exec ' . escapeshellarg((string)$vmid) . ' -- ip -4 -o addr show scope global 2>/dev/null') ?? '';
    $hasInterfacesFile = trim(shell_exec('sudo pct exec ' . escapeshellarg((string)$vmid) . " -- sh -lc 'test -f /etc/network/interfaces && echo yes || echo no' 2>/dev/null") ?? '') === 'yes';

    $defaultIface = '';
    if (preg_match('/^default\s+via\s+\S+\s+dev\s+(\S+)/m', $routeRaw, $m)) {
        $defaultIface = $m[1];
    }

    $missingRoutes = [];
    foreach ($routes as $route) {
        if (!preg_match('/^' . preg_quote($route, '/') . '(?:\s|$)/m', $routeRaw)) {
            $missingRoutes[] = $route;
        }
    }

    $addrLines = array_values(array_filter(array_map('trim', explode("\n", trim($addrRaw)))));
    $addrCount = count($addrLines);
    $defaultViaPrivate = $defaultIface !== '' && $target && $defaultIface === $target['iface'];

    return [
        'vmid' => $vmid,
        'networks' => $nets,
        'route_target' => $target,
        'default_iface' => $defaultIface,
        'route_table' => trim($routeRaw),
        'global_addrs' => $addrLines,
        'addr_count' => $addrCount,
        'dual_homed' => $addrCount > 1 || ($target && $defaultIface !== '' && $defaultIface !== $target['iface']),
        'default_via_private' => $defaultViaPrivate,
        'missing_routes' => $missingRoutes,
        'fixable' => !empty($missingRoutes) && $target !== null,
        'persistent_supported' => $hasInterfacesFile,
        'recommended_lines' => $target ? array_map(
            fn($route) => "post-up ip route replace $route via {$target['gateway']} dev {$target['iface']}",
            $missingRoutes
        ) : [],
    ];
}

/**
 * WireGuard VPN Verwaltung: Tunnel-Status, Config lesen/speichern,
 * Keys generieren, Tunnel erstellen/loeschen/starten/stoppen.
 *
 * Endpoints: wg-status, wg-config, wg-save, wg-genkeys, wg-net-ifaces, wg-list-ifaces, wg-create, wg-delete, wg-control, wg-add-peer, wg-update-peer, wg-remove-peer, wg-server-info, wg-import
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function handleWireguardAPI(string $action): bool {
    // GET: WireGuard Status aller Interfaces + Peers
    if ($action === 'wg-status') {
        $raw = shell_exec('sudo /usr/bin/wg show all dump 2>/dev/null') ?? '';
        $lines = array_filter(explode("\n", trim($raw)));
        $interfaces = [];
        $currentIf = null;

        foreach ($lines as $line) {
            $cols = explode("\t", $line);
            $colCount = count($cols);
            if ($colCount === 5) {
                // Interface line: name, private_key, public_key, listen_port, fwmark
                $currentIf = $cols[0];
                $interfaces[$currentIf] = [
                    'name' => $cols[0],
                    'public_key' => $cols[2],
                    'listen_port' => (int)$cols[3],
                    'peers' => [],
                ];
            } elseif ($colCount === 9) {
                // Peer line: interface, public_key, preshared_key, endpoint, allowed_ips, latest_handshake, rx, tx, keepalive
                $ifName = $cols[0];
                if (!isset($interfaces[$ifName])) continue;
                $handshake = (int)$cols[5];
                $interfaces[$ifName]['peers'][] = [
                    'public_key' => $cols[1],
                    'psk' => ($cols[2] !== '(none)') ? $cols[2] : null,
                    'endpoint' => $cols[3] !== '(none)' ? $cols[3] : null,
                    'allowed_ips' => $cols[4],
                    'latest_handshake' => $handshake > 0 ? date('Y-m-d H:i:s', $handshake) : null,
                    'handshake_ago' => $handshake > 0 ? time() - $handshake : null,
                    'rx_bytes' => (int)$cols[6],
                    'tx_bytes' => (int)$cols[7],
                    'keepalive' => (int)$cols[8],
                ];
            }
        }

        // Get status — interface exists in dump = running, regardless of systemd
        foreach ($interfaces as $name => &$iface) {
            $sysActive = trim(shell_exec("systemctl is-active wg-quick@$name 2>/dev/null") ?? '');
            $sysEnabled = trim(shell_exec("systemctl is-enabled wg-quick@$name 2>/dev/null") ?? '');
            // If we got data from wg show, the interface IS running
            $iface['active'] = true;
            $iface['status'] = $sysActive === 'active' ? 'active (systemd)' : 'active (manual)';
            $iface['enabled'] = $sysEnabled === 'enabled';
            $iface['boot_status'] = $sysEnabled ?: 'unknown';
        }
        unset($iface);

        // Merge config-based peers with live data for ALL interfaces
        $configs = glob('/etc/wireguard/wg*.conf');
        foreach ($configs as $confPath) {
            $name = basename($confPath, '.conf');

            if (!isset($interfaces[$name])) {
                $active = trim(shell_exec("systemctl is-active wg-quick@$name 2>/dev/null") ?? '');
                $enabled = trim(shell_exec("systemctl is-enabled wg-quick@$name 2>/dev/null") ?? '');
                $interfaces[$name] = [
                    'name' => $name,
                    'public_key' => null,
                    'listen_port' => null,
                    'peers' => [],
                    'active' => $active === 'active',
                    'status' => $active,
                    'enabled' => $enabled === 'enabled',
                    'boot_status' => $enabled ?: 'unknown',
                ];
            }

            $conf = file_get_contents($confPath);

            // Check if config was modified after service started → restart needed
            $confMtime = filemtime($confPath);
            $svcStart = 0;
            $startRaw = trim(shell_exec("systemctl show wg-quick@$name --property=ActiveEnterTimestamp --value 2>/dev/null") ?? '');
            if ($startRaw) $svcStart = strtotime($startRaw) ?: 0;
            $interfaces[$name]['needs_restart'] = $interfaces[$name]['active'] && $confMtime > $svcStart;

            // Extract interface info from config
            if (!$interfaces[$name]['listen_port'] && preg_match('/ListenPort\s*=\s*(\d+)/', $conf, $pm)) {
                $interfaces[$name]['listen_port'] = (int)$pm[1];
            }
            if (!$interfaces[$name]['public_key'] && preg_match('/PrivateKey\s*=\s*(\S+)/', $conf, $pm)) {
                $pub = wgPubkeyFromPrivate($pm[1]);
                if ($pub) $interfaces[$name]['public_key'] = $pub;
            }
            if (empty($interfaces[$name]['address']) && preg_match('/Address\s*=\s*(\S+)/', $conf, $pm)) {
                $interfaces[$name]['address'] = $pm[1];
            }

            // Build map of existing live peers by public key
            $livePeerKeys = [];
            foreach ($interfaces[$name]['peers'] as &$lp) {
                $livePeerKeys[$lp['public_key']] = true;
                // Enrich live peers with PSK + name from config
                if (preg_match('/\[Peer\][^[]*PublicKey\s*=\s*' . preg_quote($lp['public_key'], '/') . '[^[]*/s', $conf, $pBlock)) {
                    if (empty($lp['psk']) && preg_match('/PresharedKey\s*=\s*(\S+)/', $pBlock[0], $pskM)) {
                        $lp['psk'] = $pskM[1];
                    }
                    if (empty($lp['name']) && preg_match('/^#\s*(.+)/m', $pBlock[0], $cm)) {
                        $lp['name'] = trim($cm[1]);
                    }
                }
            }
            unset($lp);

            // Parse config [Peer] sections and add missing peers (not yet live)
            $peerBlocks = preg_split('/(?=\[Peer\])/i', $conf);
            array_shift($peerBlocks); // remove [Interface] part
            foreach ($peerBlocks as $block) {
                $pubKey = '';
                if (preg_match('/PublicKey\s*=\s*(\S+)/', $block, $m)) $pubKey = $m[1];
                if (!$pubKey || isset($livePeerKeys[$pubKey])) continue; // already live

                // Extract comment/name (# line before PublicKey)
                $peerName = '';
                if (preg_match('/^#\s*(.+)/m', $block, $cm)) $peerName = trim($cm[1]);

                $peer = [
                    'public_key' => $pubKey,
                    'name' => $peerName,
                    'psk' => null,
                    'endpoint' => null,
                    'allowed_ips' => '',
                    'latest_handshake' => null,
                    'handshake_ago' => null,
                    'rx_bytes' => 0,
                    'tx_bytes' => 0,
                    'keepalive' => 0,
                    'from_config' => true,
                ];
                if (preg_match('/PresharedKey\s*=\s*(\S+)/', $block, $m)) $peer['psk'] = $m[1];
                if (preg_match('/Endpoint\s*=\s*(\S+)/', $block, $m)) $peer['endpoint'] = $m[1];
                if (preg_match('/AllowedIPs\s*=\s*(.+)/', $block, $m)) $peer['allowed_ips'] = trim($m[1]);
                if (preg_match('/PersistentKeepalive\s*=\s*(\d+)/', $block, $m)) $peer['keepalive'] = (int)$m[1];
                $interfaces[$name]['peers'][] = $peer;
            }
        }

        echo json_encode(array_values($interfaces));
        return true;
    }

    // GET: WireGuard Interface-Config lesen
    if ($action === 'wg-config') {
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_GET['iface'] ?? 'wg0');
        $path = "/etc/wireguard/$iface.conf";
        if (!file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => 'Config nicht gefunden']);
            return true;
        }
        $content = file_get_contents($path);
        echo json_encode(['ok' => true, 'config' => $content]);
        return true;
    }

    // POST: WireGuard Config speichern
    if ($action === 'wg-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $content = $_POST['content'] ?? '';
        if (!$iface) {
            echo json_encode(['ok' => false, 'error' => 'Kein Interface angegeben']);
            return true;
        }
        $hookCheck = wgSanitizePostHooksInConfig($content);
        if (!empty($hookCheck['errors'])) {
            echo json_encode(['ok' => false, 'error' => 'PreUp/PreDown/PostUp/PostDown enthaelt nicht erlaubte Befehle: ' . implode(' | ', $hookCheck['errors'])]);
            return true;
        }
        $content = $hookCheck['content'];
        $path = "/etc/wireguard/$iface.conf";
        $write = wgWriteConf($path, $content);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
            return true;
        }
        echo json_encode(['ok' => true, 'output' => $write['output'] ?? '']);
        return true;
    }

    // GET: Neues WireGuard Keypair + PSK generieren
    if ($action === 'wg-genkeys') {
        $privkey = trim(shell_exec('wg genkey 2>/dev/null') ?? '');
        $pubkey = $privkey ? wgPubkeyFromPrivate($privkey) : '';
        $psk = trim(shell_exec('wg genpsk 2>/dev/null') ?? '');
        echo json_encode(['ok' => (bool)$privkey, 'private_key' => $privkey, 'public_key' => $pubkey, 'preshared_key' => $psk]);
        return true;
    }

    // GET: Netzwerk-Interfaces auflisten (fuer PostUp Wizard)
    if ($action === 'wg-net-ifaces') {
        $raw = shell_exec("ip -o link show 2>/dev/null") ?? '';
        $ifaces = [];
        foreach (explode("\n", trim($raw)) as $line) {
            if (preg_match('/^\d+:\s+(\S+):/', $line, $m)) {
                $name = rtrim($m[1], ':');
                if (in_array($name, ['lo'])) continue;
                // Get IP
                $ip = trim(shell_exec("ip -4 addr show $name 2>/dev/null | grep -oP 'inet \\K[\\d./]+'") ?? '');
                $ifaces[] = ['name' => $name, 'ip' => $ip];
            }
        }
        echo json_encode(['ok' => true, 'interfaces' => $ifaces]);
        return true;
    }

    // GET: Vorhandene WireGuard-Interfaces auflisten
    if ($action === 'wg-list-ifaces') {
        $existing = [];
        foreach (glob('/etc/wireguard/wg*.conf') as $f) {
            $existing[] = basename($f, '.conf');
        }
        echo json_encode(['ok' => true, 'interfaces' => $existing]);
        return true;
    }

    // POST: Neuen WireGuard Tunnel erstellen und optional starten
    if ($action === 'wg-create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $listenPort = (int)($_POST['listen_port'] ?? 0);
        $address = trim($_POST['address'] ?? '');
        $privateKey = trim($_POST['private_key'] ?? '');
        $peerPublicKey = trim($_POST['peer_public_key'] ?? '');
        $peerEndpoint = trim($_POST['peer_endpoint'] ?? '');
        $peerAllowedIps = trim($_POST['peer_allowed_ips'] ?? '');
        $peerPsk = trim($_POST['peer_psk'] ?? '');
        $keepalive = (int)($_POST['keepalive'] ?? 25);
        $postUp = trim($_POST['post_up'] ?? '');
        $postDown = trim($_POST['post_down'] ?? '');
        $autoStart = ($_POST['auto_start'] ?? '') === '1';

        if (!$iface || !$address || !$privateKey || !$peerPublicKey) {
            echo json_encode(['ok' => false, 'error' => 'Interface, Adresse, Private Key und Peer Public Key erforderlich']);
            return true;
        }

        // Felder validieren, bevor sie in die .conf geschrieben werden — sonst
        // kann ein Newline eine PostUp-Zeile einschmuggeln, die als root läuft.
        if (!wgValidKey($privateKey) || !wgValidKey($peerPublicKey)
            || ($peerPsk !== '' && !wgValidKey($peerPsk))) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger WireGuard-Schlüssel']);
            return true;
        }
        if (!wgValidCidrList($address)
            || ($peerAllowedIps !== '' && !wgValidCidrList($peerAllowedIps))) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige IP-/CIDR-Angabe']);
            return true;
        }
        if ($peerEndpoint !== '' && !wgValidEndpoint($peerEndpoint)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Endpoint (erwartet host:port)']);
            return true;
        }

        $postUpCheck = wgValidatePostHook($postUp);
        $postDownCheck = wgValidatePostHook($postDown);
        if (!$postUpCheck['ok'] || !$postDownCheck['ok']) {
            $rej = array_merge($postUpCheck['rejected'], $postDownCheck['rejected']);
            echo json_encode(['ok' => false, 'error' => 'PostUp/PostDown enthaelt nicht erlaubte Befehle: ' . implode(' ; ', $rej)]);
            return true;
        }
        $postUp = $postUpCheck['sanitized'];
        $postDown = $postDownCheck['sanitized'];

        $path = "/etc/wireguard/$iface.conf";
        if (file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Interface $iface existiert bereits"]);
            return true;
        }

        // Build config
        $conf = "[Interface]\n";
        $conf .= "PrivateKey = $privateKey\n";
        $conf .= "Address = $address\n";
        if ($listenPort > 0) $conf .= "ListenPort = $listenPort\n";
        if ($postUp) $conf .= "PostUp = $postUp\n";
        if ($postDown) $conf .= "PostDown = $postDown\n";
        $conf .= "\n[Peer]\n";
        $conf .= "PublicKey = $peerPublicKey\n";
        if ($peerPsk) $conf .= "PresharedKey = $peerPsk\n";
        if ($peerEndpoint) $conf .= "Endpoint = $peerEndpoint\n";
        if ($peerAllowedIps) $conf .= "AllowedIPs = $peerAllowedIps\n";
        if ($keepalive > 0) $conf .= "PersistentKeepalive = $keepalive\n";

        $write = wgWriteConf($path, $conf);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
            return true;
        }

        $started = false;
        $startOutput = '';
        if ($autoStart) {
            $startOutput = trim((string)(shell_exec("sudo systemctl enable wg-quick@$iface 2>&1") ?? ''));
            $startOut2 = trim((string)(shell_exec("sudo systemctl start wg-quick@$iface 2>&1") ?? ''));
            $startOutput = trim(implode("\n", array_filter([$startOutput, $startOut2], static fn($v) => $v !== '')));
            $started = trim(shell_exec("systemctl is-active wg-quick@$iface 2>/dev/null") ?? '') === 'active';
            if (!$started) {
                echo json_encode([
                    'ok' => false,
                    'error' => "Interface $iface wurde gespeichert, konnte aber nicht gestartet werden",
                    'output' => $startOutput,
                ]);
                return true;
            }
        }

        // Firewall: Port in PVE Firewall eintragen wenn gewuenscht
        $fwAdded = false;
        $addFw = ($_POST['add_firewall'] ?? '') === '1';
        if ($addFw && $listenPort > 0) {
            $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
            if ($node) {
                $comment = "WireGuard $iface (auto-added by FloppyOps)";
                shell_exec("sudo pvesh create /nodes/" . escapeshellarg($node) . "/firewall/rules"
                    . " --action ACCEPT --type in --proto udp --dport " . escapeshellarg((string)$listenPort)
                    . " --enable 1 --comment " . escapeshellarg($comment)
                    . " 2>&1");
                $fwAdded = true;
            }
        }

        echo json_encode([
            'ok' => true,
            'interface' => $iface,
            'started' => $started,
            'fw_added' => $fwAdded,
            'output' => trim(implode("\n", array_filter([$write['output'] ?? '', $startOutput], static fn($v) => $v !== ''))),
        ]);
        return true;
    }

    // POST: WireGuard Tunnel stoppen und Config loeschen
    if ($action === 'wg-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        if (!$iface) { echo json_encode(['ok' => false, 'error' => 'Kein Interface']); return true; }

        shell_exec("sudo systemctl stop wg-quick@$iface 2>&1");
        shell_exec("sudo systemctl disable wg-quick@$iface 2>&1");
        $path = "/etc/wireguard/$iface.conf";
        wgRemoveConf($path);
        if (file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Config $iface.conf konnte nicht gelöscht werden"]);
            return true;
        }
        echo json_encode(['ok' => true]);
        return true;
    }

    // POST: WireGuard Interface starten/stoppen/neustarten
    if ($action === 'wg-control' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $cmd = $_POST['cmd'] ?? '';
        if (!$iface || !in_array($cmd, ['start', 'stop', 'restart'])) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Parameter']);
            return true;
        }
        $out = shell_exec("sudo systemctl $cmd wg-quick@$iface 2>&1") ?? '';
        $active = trim(shell_exec("systemctl is-active wg-quick@$iface 2>/dev/null") ?? '');
        echo json_encode(['ok' => true, 'status' => $active, 'output' => trim($out)]);
        return true;
    }

    // POST: WireGuard Autostart ein-/ausschalten
    if ($action === 'wg-autostart' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $enabled = ($_POST['enabled'] ?? '') === '1';
        if (!$iface) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Interface']);
            return true;
        }
        $cmd = $enabled ? 'enable' : 'disable';
        $out = shell_exec("sudo systemctl $cmd wg-quick@$iface 2>&1") ?? '';
        $bootStatus = trim(shell_exec("systemctl is-enabled wg-quick@$iface 2>/dev/null") ?? '');
        echo json_encode([
            'ok' => true,
            'enabled' => $bootStatus === 'enabled',
            'boot_status' => $bootStatus ?: 'unknown',
            'output' => trim($out),
        ]);
        return true;
    }

    // POST: WireGuard Config importieren (von anderem VPN-Server)
    if ($action === 'wg-import' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $content = trim($_POST['content'] ?? '');
        // \s in der Klasse [^\w\s…] würde Newlines durchlassen → explizit entfernen.
        $peerName = trim(preg_replace('/[\r\n]+/', ' ', preg_replace('/[^\w\s\-\.\(\)]/', '', $_POST['peer_name'] ?? '')));
        $autoStart = ($_POST['auto_start'] ?? '') === '1';
        $addFw = ($_POST['add_firewall'] ?? '') === '1';

        if (!$iface || !$content) {
            echo json_encode(['ok' => false, 'error' => 'Interface-Name und Config-Inhalt erforderlich']);
            return true;
        }

        // Validate: must contain [Interface] section
        if (stripos($content, '[Interface]') === false) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Config — [Interface] Sektion fehlt']);
            return true;
        }

        $path = "/etc/wireguard/$iface.conf";
        if (file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Interface $iface existiert bereits"]);
            return true;
        }

        $prepared = wgPrepareImportedConfig($content, $peerName);
        $write = wgWriteConf($path, $prepared['content']);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
            return true;
        }

        $started = false;
        $startOutput = '';
        if ($autoStart) {
            $startOutput = trim((string)(shell_exec("sudo systemctl enable wg-quick@$iface 2>&1") ?? ''));
            $startOut2 = trim((string)(shell_exec("sudo systemctl start wg-quick@$iface 2>&1") ?? ''));
            $startOutput = trim(implode("\n", array_filter([$startOutput, $startOut2], static fn($v) => $v !== '')));
            $started = trim(shell_exec("systemctl is-active wg-quick@$iface 2>/dev/null") ?? '') === 'active';
            if (!$started) {
                echo json_encode([
                    'ok' => false,
                    'error' => "Interface $iface wurde importiert, konnte aber nicht gestartet werden",
                    'output' => $startOutput,
                ]);
                return true;
            }
        }

        // Firewall: extract ListenPort from config
        $fwAdded = false;
        if ($addFw && preg_match('/ListenPort\s*=\s*(\d+)/', $prepared['content'], $pm)) {
            $port = (int)$pm[1];
            if ($port > 0) {
                $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
                if ($node) {
                    $comment = "WireGuard $iface (imported by FloppyOps)";
                    shell_exec("sudo pvesh create /nodes/" . escapeshellarg($node) . "/firewall/rules"
                        . " --action ACCEPT --type in --proto udp --dport " . escapeshellarg((string)$port)
                        . " --enable 1 --comment " . escapeshellarg($comment)
                        . " 2>&1");
                    $fwAdded = true;
                }
            }
        }

        echo json_encode([
            'ok' => true,
            'interface' => $iface,
            'started' => $started,
            'fw_added' => $fwAdded,
            'warnings' => $prepared['warnings'],
            'output' => trim(implode("\n", array_filter([$write['output'] ?? '', $startOutput], static fn($v) => $v !== ''))),
        ]);
        return true;
    }

    // GET: WireGuard Logs (journalctl)
    if ($action === 'wg-logs') {
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_GET['iface'] ?? '');
        $lines = (int)($_GET['lines'] ?? 50);
        if ($lines < 10) $lines = 10;
        if ($lines > 500) $lines = 500;
        if (!$iface) { echo json_encode(['ok' => false, 'error' => 'Kein Interface']); return true; }
        $log = shell_exec("sudo journalctl -u wg-quick@$iface --no-pager -n $lines 2>&1") ?? '';
        $dmesg = trim(shell_exec("dmesg | grep -i wireguard 2>/dev/null") ?? '');
        echo json_encode(['ok' => true, 'log' => trim($log), 'dmesg' => $dmesg]);
        return true;
    }

    // GET: Server-Info fuer ein Interface (Public Key, Listen Port, Public IP)
    if ($action === 'wg-server-info') {
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_GET['iface'] ?? '');
        if (!$iface) { echo json_encode(['ok' => false, 'error' => 'Kein Interface']); return true; }

        $path = "/etc/wireguard/$iface.conf";
        if (!file_exists($path)) { echo json_encode(['ok' => false, 'error' => 'Config nicht gefunden']); return true; }

        $conf = file_get_contents($path);
        $serverPub = '';
        $listenPort = 0;
        $address = '';

        // Extract PrivateKey → derive PublicKey
        if (preg_match('/PrivateKey\s*=\s*(\S+)/', $conf, $m)) {
            $serverPub = wgPubkeyFromPrivate($m[1]);
        }
        if (preg_match('/ListenPort\s*=\s*(\d+)/', $conf, $m)) $listenPort = (int)$m[1];
        if (preg_match('/Address\s*=\s*(\S+)/', $conf, $m)) $address = $m[1];

        // Detect public IP (cached 5min)
        $pubIpCache = '/tmp/floppyops-lite-pubip.cache';
        if (file_exists($pubIpCache) && (time() - filemtime($pubIpCache)) < 300) {
            $publicIp = trim(file_get_contents($pubIpCache));
        } else {
            $publicIp = trim(shell_exec("curl -4 -s --max-time 3 ifconfig.me 2>/dev/null") ?? '');
            if ($publicIp) @file_put_contents($pubIpCache, $publicIp);
        }

        // Count existing peers to suggest next IP
        $peerCount = preg_match_all('/\[Peer\]/', $conf);
        $nextPeerNum = $peerCount + 1;

        // Suggest next peer IP from address subnet
        $suggestedIp = '';
        if (preg_match('/^(\d+\.\d+\.\d+)\.(\d+)\/(\d+)$/', $address, $am)) {
            $suggestedIp = $am[1] . '.' . ($am[2] + $nextPeerNum) . '/' . $am[3];
        }

        echo json_encode([
            'ok' => true,
            'public_key' => $serverPub,
            'listen_port' => $listenPort,
            'address' => $address,
            'public_ip' => $publicIp,
            'suggested_ip' => $suggestedIp,
            'peer_count' => $peerCount,
        ]);
        return true;
    }

    if ($action === 'wg-lxc-route-audit') {
        $routes = wgParseRouteNetworks($_GET['routes'] ?? '');
        if ($routes === []) {
            echo json_encode(['ok' => false, 'error' => 'Mindestens ein Zielnetz erforderlich']);
            return true;
        }

        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $raw = shell_exec("sudo pvesh get /nodes/$node/lxc --output-format json 2>/dev/null") ?? '[]';
        $cts = json_decode($raw, true) ?: [];
        $result = [];

        foreach ($cts as $ct) {
            if (($ct['status'] ?? '') !== 'running') continue;
            $vmid = (int)($ct['vmid'] ?? 0);
            if ($vmid <= 0) continue;

            $inspect = wgInspectLxcReachability($vmid, $routes);
            $result[] = array_merge([
                'name' => $ct['name'] ?? '',
                'status' => $ct['status'] ?? 'unknown',
            ], $inspect);
        }

        usort($result, fn($a, $b) => $a['vmid'] <=> $b['vmid']);
        echo json_encode(['ok' => true, 'routes' => $routes, 'containers' => $result]);
        return true;
    }

    if ($action === 'wg-lxc-route-fix' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $vmid = (int)($_POST['vmid'] ?? 0);
        $routes = wgParseRouteNetworks($_POST['routes'] ?? '');
        $persist = ($_POST['persist'] ?? '1') === '1';

        if ($vmid <= 0 || $routes === []) {
            echo json_encode(['ok' => false, 'error' => 'VMID und Zielnetze erforderlich']);
            return true;
        }

        $inspect = wgInspectLxcReachability($vmid, $routes);
        $target = $inspect['route_target'] ?? null;
        $missingRoutes = $inspect['missing_routes'] ?? [];
        if ($target === null) {
            echo json_encode(['ok' => false, 'error' => 'Kein internes LXC-Interface mit passendem Gateway erkannt']);
            return true;
        }
        if ($missingRoutes === []) {
            echo json_encode(['ok' => true, 'message' => 'Keine fehlenden Routen erkannt', 'inspect' => $inspect]);
            return true;
        }
        if ($persist && empty($inspect['persistent_supported'])) {
            echo json_encode(['ok' => false, 'error' => '/etc/network/interfaces nicht gefunden — Persistenz aktuell nur fuer ifupdown']);
            return true;
        }

        $script = "set -e\n";
        foreach ($missingRoutes as $route) {
            $script .= 'ip route replace ' . escapeshellarg($route)
                . ' via ' . escapeshellarg($target['gateway'])
                . ' dev ' . escapeshellarg($target['iface']) . "\n";
        }
        if ($persist) {
            $script .= "test -f /etc/network/interfaces\n";
            $script .= "cp /etc/network/interfaces /etc/network/interfaces.floppyops-lite.bak\n";
            foreach ($missingRoutes as $route) {
                $line = "post-up ip route replace $route via {$target['gateway']} dev {$target['iface']}";
                $script .= "grep -qF " . escapeshellarg($line) . " /etc/network/interfaces || printf '\\n%s\\n' "
                    . escapeshellarg($line) . " >> /etc/network/interfaces\n";
            }
        }
        $script .= "ip -4 route show table main\n";

        $cmd = 'sudo pct exec ' . escapeshellarg((string)$vmid) . ' -- sh -lc ' . escapeshellarg($script) . ' 2>&1';
        $output = shell_exec($cmd) ?? '';
        $refreshed = wgInspectLxcReachability($vmid, $routes);

        echo json_encode([
            'ok' => true,
            'output' => trim($output),
            'message' => 'Routen angewendet',
            'inspect' => $refreshed,
        ]);
        return true;
    }

    // POST: Peer zu bestehendem Interface hinzufuegen
    if ($action === 'wg-add-peer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $peerPubKey = trim($_POST['peer_public_key'] ?? '');
        $peerAllowedIps = trim($_POST['allowed_ips'] ?? '');
        $peerPsk = trim($_POST['psk'] ?? '');
        $keepalive = (int)($_POST['keepalive'] ?? 25);
        $peerEndpoint = trim($_POST['endpoint'] ?? '');
        // \s in der Klasse [^\w\s…] würde Newlines durchlassen → explizit entfernen.
        $peerName = trim(preg_replace('/[\r\n]+/', ' ', preg_replace('/[^\w\s\-\.\(\)]/', '', $_POST['peer_name'] ?? '')));
        $clientPrivateKey = trim($_POST['client_private_key'] ?? '');
        $clientAddress = trim($_POST['client_address'] ?? '');
        $clientDns = trim($_POST['client_dns'] ?? '');
        $clientAllowedIps = trim($_POST['client_allowed_ips'] ?? '');
        $clientEndpoint = trim($_POST['client_endpoint'] ?? '');

        if (!$iface || !$peerPubKey || !$peerAllowedIps) {
            echo json_encode(['ok' => false, 'error' => 'Interface, Public Key und Allowed IPs erforderlich']);
            return true;
        }

        // Server-seitige Felder, die in [Peer] geschrieben und an `wg set`
        // übergeben werden, streng validieren (Config- + Command-Injection).
        if (!wgValidKey($peerPubKey) || ($peerPsk !== '' && !wgValidKey($peerPsk))) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger WireGuard-Schlüssel']);
            return true;
        }
        if (!wgValidCidrList($peerAllowedIps)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Allowed IPs']);
            return true;
        }
        // Die Client-Meta-Felder landen als Kommentarzeilen in der .conf;
        // ein eingeschmuggeltes Newline würde daraus echte Direktiven machen.
        foreach ([$clientPrivateKey, $clientAddress, $clientDns, $clientAllowedIps, $clientEndpoint] as $clientField) {
            if (wgHasCtrl($clientField)) {
                echo json_encode(['ok' => false, 'error' => 'Ungültiges Zeichen in Client-Daten']);
                return true;
            }
        }

        $path = "/etc/wireguard/$iface.conf";
        if (!file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Config $iface.conf nicht gefunden"]);
            return true;
        }

        // Check if peer already exists
        $conf = file_get_contents($path);
        if (strpos($conf, $peerPubKey) !== false) {
            echo json_encode(['ok' => false, 'error' => 'Peer mit diesem Public Key existiert bereits']);
            return true;
        }

        // Append peer section to config
        $peerSection = "\n[Peer]\n";
        if ($peerName) $peerSection .= "# $peerName\n";
        $peerSection .= wgBuildPeerMetaLines([
            'private_key' => $clientPrivateKey,
            'address' => $clientAddress,
            'dns' => $clientDns,
            'allowed_ips' => $clientAllowedIps,
            'endpoint' => $clientEndpoint,
        ]);
        $peerSection .= "PublicKey = $peerPubKey\n";
        if ($peerPsk) $peerSection .= "PresharedKey = $peerPsk\n";
        $peerSection .= "AllowedIPs = $peerAllowedIps\n";
        if ($keepalive > 0) $peerSection .= "PersistentKeepalive = $keepalive\n";

        $write = wgWriteConf($path, $conf . $peerSection);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'] ?? 'Config konnte nicht geschrieben werden — Berechtigung prüfen', 'output' => $write['output'] ?? '']);
            return true;
        }

        // If interface is running, add peer live via wg set (shell-free argv).
        $isActive = trim(shell_exec("systemctl is-active wg-quick@$iface 2>/dev/null") ?? '') === 'active';
        if ($isActive) {
            $args = [$iface, 'peer', $peerPubKey, 'allowed-ips', $peerAllowedIps];
            $tmpPsk = null;
            if ($peerPsk) {
                // PSK must be passed via file
                $tmpPsk = tempnam('/tmp', 'wgpsk_');
                file_put_contents($tmpPsk, $peerPsk);
                $args[] = 'preshared-key';
                $args[] = $tmpPsk;
            }
            if ($keepalive > 0) {
                $args[] = 'persistent-keepalive';
                $args[] = (string)$keepalive;
            }
            wgRunWgSet($args);
            if ($tmpPsk !== null) unlink($tmpPsk);
        }

        echo json_encode(['ok' => true, 'live' => $isActive]);
        return true;
    }

    // POST: Peer in Config aktualisieren
    if ($action === 'wg-update-peer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $pubKey = trim($_POST['public_key'] ?? '');
        $name = trim(preg_replace('/[\r\n]+/', ' ', preg_replace('/[^\w\s\-\.\(\)]/', '', $_POST['name'] ?? '')));
        $endpoint = trim($_POST['endpoint'] ?? '');
        $keepalive = (int)($_POST['keepalive'] ?? 25);
        $allowedIps = trim($_POST['allowed_ips'] ?? '');
        $psk = trim($_POST['psk'] ?? '');

        if (!$iface || !$pubKey || !$allowedIps) {
            echo json_encode(['ok' => false, 'error' => 'Interface, Public Key und AllowedIPs erforderlich']);
            return true;
        }

        // Felder validieren, bevor sie in die .conf geschrieben werden.
        if (!wgValidKey($pubKey) || ($psk !== '' && !wgValidKey($psk))) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger WireGuard-Schlüssel']);
            return true;
        }
        if (!wgValidCidrList($allowedIps)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige AllowedIPs']);
            return true;
        }
        if ($endpoint !== '' && !wgValidEndpoint($endpoint)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Endpoint (erwartet host:port)']);
            return true;
        }

        $path = "/etc/wireguard/$iface.conf";
        if (!file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Config nicht gefunden"]);
            return true;
        }

        $conf = file_get_contents($path);
        $oldBlock = '';
        if (preg_match('/\[Peer\][^[]*PublicKey\s*=\s*' . preg_quote($pubKey, '/') . '[^[]*/s', $conf, $m)) {
            $oldBlock = $m[0];
        }

        // Remove old [Peer] block for this public key
        $parts = preg_split('/(?=\[Peer\])/i', $conf);
        $newConf = '';
        foreach ($parts as $part) {
            if (strpos($part, $pubKey) !== false && preg_match('/\[Peer\]/i', $part)) {
                continue; // skip old peer block
            }
            $newConf .= $part;
        }

        // Append updated peer
        $newConf = rtrim($newConf) . "\n\n[Peer]\n";
        if ($name) $newConf .= "# $name\n";
        if ($oldBlock !== '') {
            if (preg_match_all('/^#\s*FloppyOps-(?:ClientPrivateKey|ClientAddress|ClientDNS|ClientAllowedIPs|ClientEndpoint):.*$/m', $oldBlock, $metaLines)) {
                foreach ($metaLines[0] as $line) {
                    $newConf .= trim($line) . "\n";
                }
            }
        }
        $newConf .= "PublicKey = $pubKey\n";
        if ($psk) $newConf .= "PresharedKey = $psk\n";
        if ($endpoint) $newConf .= "Endpoint = $endpoint\n";
        $newConf .= "AllowedIPs = $allowedIps\n";
        if ($keepalive > 0) $newConf .= "PersistentKeepalive = $keepalive\n";

        $write = wgWriteConf($path, $newConf);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'] ?? 'Config konnte nicht geschrieben werden', 'output' => $write['output'] ?? '']);
            return true;
        }

        echo json_encode(['ok' => true]);
        return true;
    }

    // POST: Peer von Interface entfernen
    if ($action === 'wg-remove-peer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $iface = preg_replace('/[^a-zA-Z0-9]/', '', $_POST['iface'] ?? '');
        $peerPubKey = trim($_POST['public_key'] ?? '');

        if (!$iface || !$peerPubKey) {
            echo json_encode(['ok' => false, 'error' => 'Interface und Public Key erforderlich']);
            return true;
        }
        if (!wgValidKey($peerPubKey)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger WireGuard-Schlüssel']);
            return true;
        }

        $path = "/etc/wireguard/$iface.conf";
        if (!file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => "Config nicht gefunden"]);
            return true;
        }

        // Parse config and remove the matching [Peer] block
        $conf = file_get_contents($path);
        $lines = explode("\n", $conf);
        $newLines = [];
        $inPeer = false;
        $skipPeer = false;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '[Peer]') {
                $inPeer = true;
                $skipPeer = false;
                $peerBuffer = [$line];
                continue;
            }
            if ($inPeer) {
                if ($trimmed === '[Interface]' || $trimmed === '[Peer]') {
                    // New section — flush buffered peer if not skipped
                    if (!$skipPeer) {
                        $newLines = array_merge($newLines, $peerBuffer);
                    }
                    if ($trimmed === '[Peer]') {
                        $peerBuffer = [$line];
                        $skipPeer = false;
                        continue;
                    } else {
                        $inPeer = false;
                        $newLines[] = $line;
                        continue;
                    }
                }
                $peerBuffer[] = $line;
                if (preg_match('/PublicKey\s*=\s*(\S+)/', $trimmed, $m) && $m[1] === $peerPubKey) {
                    $skipPeer = true;
                }
                continue;
            }
            $newLines[] = $line;
        }

        // Flush last peer buffer
        if ($inPeer && !$skipPeer) {
            $newLines = array_merge($newLines, $peerBuffer);
        }

        wgWriteConf($path, implode("\n", $newLines));

        // Remove peer live if interface is running
        $isActive = trim(shell_exec("systemctl is-active wg-quick@$iface 2>/dev/null") ?? '') === 'active';
        if ($isActive) {
            wgRunWgSet([$iface, 'peer', $peerPubKey, 'remove']);
        }

        echo json_encode(['ok' => true, 'live' => $isActive]);
        return true;
    }

    return false;
}
