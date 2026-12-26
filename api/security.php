<?php
/**
 * FloppyOps Lite — API: Security
 *
 * Security-Scanner, Port-Scan, Host-Firewall — Port-Scan via ss,
 * PVE Firewall-Regeln lesen/erstellen/loeschen, Firewall aktivieren
 * mit Safety-Checks, Standard-Regelsatz anwenden.
 *
 * Endpoints: sec-scan, sec-fw-rules, sec-fw-enable-plan, sec-fw-enable, sec-fw-block, sec-fw-add-rule, sec-fw-defaults, sec-fw-delete-rule
 */

/**
 * Security-Scanner und PVE Host-Firewall: Port-Scan, Firewall-Regeln
 * lesen/erstellen/loeschen, Firewall aktivieren, Standard-Regeln.
 *
 * Endpoints: sec-scan, sec-fw-rules, sec-fw-enable-plan, sec-fw-enable, sec-fw-block, sec-fw-add-rule, sec-fw-defaults, sec-fw-delete-rule
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function secIsPublicPveRule(array $rule): bool {
    if (($rule['action'] ?? '') !== 'ACCEPT' || ($rule['type'] ?? '') !== 'in') {
        return false;
    }
    if (($rule['dport'] ?? '') != '8006') {
        return false;
    }

    $source = trim((string)($rule['source'] ?? ''));
    return $source === '';
}

// Create a PVE firewall rule and report the real result (exit code of
// pvesh via the root helper). PVE refuses a dport without proto.
function secCreateRule(string $path, array $opts): array {
    if (isset($opts['dport']) && empty($opts['proto']) && empty($opts['macro'])) {
        $opts['proto'] = 'tcp';
    }
    $r = runRootHelper('pvesh-create', pveArgs($path, $opts));
    return ['ok' => $r['ok'], 'output' => rootHelperText($r)];
}

// The TCP/UDP macros of PVE 9 ("proto ports"), from PVE::Firewall::get_macros().
// Left out: SMB udp 1024:65535, it only means answers from source port 137.
const SEC_MACROS = [
    'amanda' => ['udp 10080', 'tcp 10080'], 'auth' => ['tcp 113'], 'bgp' => ['tcp 179'], 'bittorrent' => ['tcp 6881:6889', 'udp 6881'],
    'bittorrent32' => ['tcp 6881:6999', 'udp 6881'], 'ceph' => ['tcp 6789', 'tcp 3300', 'tcp 6800:7300'],
    'citrix' => ['tcp 1494', 'udp 1604', 'tcp 2598'], 'cvs' => ['tcp 2401'], 'daap' => ['tcp 3689', 'udp 3689'], 'dcc' => ['tcp 6277'],
    'dhcpfwd' => ['udp 67:68'], 'dhcpv6' => ['udp 546:547'], 'ipsec' => ['udp 500'], 'ipsecah' => ['udp 500'],
    'distcc' => ['tcp 3632'], 'dns' => ['udp 53', 'tcp 53'], 'finger' => ['tcp 79'], 'ftp' => ['tcp 21'], 'git' => ['tcp 9418'],
    'gnunet' => ['tcp 2086', 'udp 2086', 'tcp 1080', 'udp 1080'], 'hkp' => ['tcp 11371'], 'http' => ['tcp 80'], 'https' => ['tcp 443'],
    'icpv2' => ['udp 3130'], 'icq' => ['tcp 5190'], 'imap' => ['tcp 143'], 'imaps' => ['tcp 993'], 'ipsecnat' => ['udp 500', 'udp 4500'],
    'irc' => ['tcp 6667'], 'jetdirect' => ['tcp 9100'], 'l2tp' => ['udp 1701'], 'ldap' => ['tcp 389'], 'ldaps' => ['tcp 636'],
    'mail' => ['tcp 25', 'tcp 465', 'tcp 587'], 'mdns' => ['udp 5353'], 'msnp' => ['tcp 1863'], 'mssql' => ['tcp 1433'], 'munin' => ['tcp 4949'],
    'mysql' => ['tcp 3306'], 'nntp' => ['tcp 119'], 'nntps' => ['tcp 563'], 'ntp' => ['udp 123'], 'openvpn' => ['udp 1194'],
    'pca' => ['udp 5632', 'tcp 5631'], 'pmg' => ['tcp 8006'], 'pop3' => ['tcp 110'], 'pop3s' => ['tcp 995'], 'postgresql' => ['tcp 5432'],
    'pptp' => ['tcp 1723'], 'printer' => ['tcp 515'], 'razor' => ['tcp 2703'], 'rdate' => ['tcp 37'], 'rdp' => ['tcp 3389'], 'rip' => ['udp 520'],
    'rndc' => ['tcp 953'], 'rsync' => ['tcp 873'], 'sane' => ['tcp 6566'], 'sixxs' => ['tcp 3874', 'udp 3740', 'udp 5072,8374'],
    'smb' => ['udp 135,445', 'udp 137:139', 'tcp 135,139,445'], 'smbswat' => ['tcp 901'], 'smtp' => ['tcp 25'], 'smtps' => ['tcp 465'],
    'snmp' => ['udp 161:162', 'tcp 161'], 'spamd' => ['tcp 783'], 'spiceproxy' => ['tcp 3128'], 'squid' => ['tcp 3128'], 'ssh' => ['tcp 22'],
    'submission' => ['tcp 587'], 'svn' => ['tcp 3690'], 'syslog' => ['udp 514', 'tcp 514'], 'telnet' => ['tcp 23'], 'telnets' => ['tcp 992'],
    'tftp' => ['udp 69'], 'time' => ['tcp 37'], 'trcrt' => ['udp 33434:33524'], 'vnc' => ['tcp 5900:5999'], 'vncl' => ['tcp 5500'],
    'web' => ['tcp 80', 'tcp 443'], 'webcache' => ['tcp 8080'], 'webmin' => ['tcp 10000'], 'whois' => ['tcp 43'],
];

// Is this an enabled rule for incoming traffic that names $port: as port, list
// (80,443), range (8000:8100), service name or macro?
function secRuleCovers(array $r, string $proto, int $port): bool {
    if (($r['type'] ?? '') !== 'in' || empty($r['enable'])) return false;
    $dport = (string)($r['dport'] ?? '');
    if ($dport === '') {
        foreach (SEC_MACROS[strtolower((string)($r['macro'] ?? ''))] ?? [] as $entry) {
            [$macroProto, $ports] = explode(' ', $entry);
            if ($macroProto === $proto && secPortsInclude($ports, $proto, $port)) return true;
        }
        return false;
    }
    return in_array(strtolower((string)($r['proto'] ?? '')), [$proto, ''], true) && secPortsInclude($dport, $proto, $port);
}

function secPortsInclude(string $ports, string $proto, int $port): bool {
    foreach (explode(',', $ports) as $part) {
        $ends = array_map(fn($p) => ctype_digit($p) ? (int)$p : (int)getservbyname($p, $proto), preg_split('/[:]/', trim($part)));
        if ($ends[0] > 0 && $port >= $ends[0] && $port <= end($ends)) return true;
    }
    return false;
}

function secHasAcceptRule(array $rules, int $port, string $proto = 'tcp'): bool {
    foreach ($rules as $r) {
        if (($r['action'] ?? '') === 'ACCEPT' && secRuleCovers($r, $proto, $port)) return true;
    }
    return false;
}

// Is the host firewall filtering? The datacenter switch is the main one. With
// it on, a node filters unless its own switch is explicitly 0 (PVE default 1).
function secNodeFirewallOn(array $dcOptions, array $nodeOptions): bool {
    return !empty($dcOptions['enable']) && (int)($nodeOptions['enable'] ?? 1) !== 0;
}

// Ports that answer from outside today and would be cut off by switching the
// firewall on (PVE drops everything without an ACCEPT rule).
//   open:    get an ACCEPT rule
//   blocked: risky services, stay closed
// Ports that already have a rule of any kind are left as the admin set them.
function secFwEnablePlan(string $tcp, string $udp, array $wgPorts, array $rules, int $panelPort): array {
    $risky = [111, 2049, 3306, 5432, 5900, 6379, 9200, 11211, 27017];
    $found = ['tcp:22' => true, 'tcp:8006' => true, "tcp:$panelPort" => true];
    foreach (['tcp' => $tcp, 'udp' => $udp] as $proto => $raw) {
        foreach (explode("\n", $raw) as $line) {
            if (!preg_match('/\s(\S+):(\d+)\s+\S+:\*/', $line, $m)) continue;
            $addr = trim(explode('%', $m[1])[0], '[]');
            if (str_starts_with($addr, '127.') || $addr === '::1' || str_starts_with($addr, '::ffff:127.')) continue;
            // UDP above this are short-lived client sockets, not services
            if ($proto === 'udp' && (int)$m[2] >= 32768) continue;
            $found["$proto:{$m[2]}"] = true;
        }
    }
    foreach ($wgPorts as $port) $found["udp:$port"] = true;
    $plan = ['open' => [], 'blocked' => []];
    foreach (array_keys($found) as $key) {
        [$proto, $port] = explode(':', $key);
        $port = (int)$port;
        // SSH and the web UI must be reachable, a DROP rule is not enough there
        $has = in_array($key, ['tcp:22', 'tcp:8006'], true) ? secHasAcceptRule($rules, $port)
            : (bool)array_filter($rules, fn($r) => secRuleCovers($r, $proto, $port));
        if ($has) continue;
        $plan[in_array($port, $risky, true) ? 'blocked' : 'open'][] = ['proto' => $proto, 'port' => $port];
    }
    foreach ($plan as &$list) usort($list, fn($a, $b) => $a['port'] <=> $b['port'] ?: strcmp($a['proto'], $b['proto']));
    return $plan;
}

defined('SEC_WG_DIR') || define('SEC_WG_DIR', '/etc/wireguard'); // tests set their own

// Plan for this host, null if the listening ports cannot be read.
function secFwEnablePlanHost(array $rules): ?array {
    $tcp = (string)shell_exec('ss -tlnH 2>/dev/null');
    if (trim($tcp) === '') return null;
    $wg = [];
    foreach (glob(SEC_WG_DIR . '/*.conf') ?: [] as $conf) {
        if (preg_match('/^\s*ListenPort\s*=\s*(\d+)/mi', (string)@file_get_contents($conf), $m)) $wg[] = (int)$m[1];
    }
    return secFwEnablePlan($tcp, (string)shell_exec('ss -ulnH 2>/dev/null'), $wg, $rules, (int)($_SERVER['SERVER_PORT'] ?? 443));
}

// Guests whose own firewall is on but had no effect while the datacenter
// firewall was off.
function secGuestsWithFirewall(string $pve = '/etc/pve'): array {
    $ids = [];
    foreach (glob("$pve/firewall/*.fw") ?: [] as $file) {
        $id = basename($file, '.fw');
        if (ctype_digit($id) && preg_match('/^\s*enable:\s*1\s*$/m', (string)@file_get_contents($file))) $ids[] = (int)$id;
    }
    sort($ids);
    return $ids;
}

function secFindLitePublicSitePath(): ?string {
    foreach (glob('/etc/nginx/sites-enabled/*') as $path) {
        if (!is_file($path)) continue;
        $content = @file_get_contents($path);
        if ($content === false) continue;
        if (!str_contains($content, 'root /var/www/server-admin;')) continue;
        if (!preg_match('/^\s*server_name\s+(.+);/m', $content, $m)) continue;
        if (trim($m[1]) === '_') continue;

        $basename = basename($path);
        $available = '/etc/nginx/sites-available/' . $basename;
        return is_file($available) ? $available : $path;
    }
    return null;
}

function secReadRootFile(string $path): array {
    $content = @file_get_contents($path);
    if ($content !== false) {
        return ['ok' => true, 'content' => $content];
    }

    $r = runRootHelper('nginx-site-read', [basename($path)]);
    $content = $r['ok'] ? $r['out'] : '';
    if ($content !== '') {
        return ['ok' => true, 'content' => $content];
    }

    return ['ok' => false, 'error' => "Konnte Datei nicht lesen: {$path}"];
}

function secHasLiteAppWhitelist(string $content): bool {
    // Per server block and only before its first location: a protected path is
    // not a protected panel (same rule as server_whitelist in the root helper).
    foreach (preg_split('/^(?=server[ \t]*\{)/m', $content) as $block) {
        $head = preg_split('/^\s*location\b/m', $block)[0];
        if (preg_match('/^\s*allow\s+.+;\s*$/m', $head) && preg_match('/^\s*deny\s+all;\s*$/m', $head)) return true;
    }
    return false;
}

function handleSecurityAPI(string $action): bool {
    // GET: Port-Scan + PVE Firewall-Status (Risikobewertung)
    if ($action === 'sec-scan') {
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');

        // Port-Scan via ss
        $raw = shell_exec('ss -tlnpH 2>/dev/null') ?? '';
        $riskyPorts = [
            111  => ['service' => 'rpcbind',       'risk' => 'high'],
            2049 => ['service' => 'NFS',            'risk' => 'medium'],
            3306 => ['service' => 'MySQL/MariaDB',  'risk' => 'high'],
            5432 => ['service' => 'PostgreSQL',     'risk' => 'high'],
            5900 => ['service' => 'VNC',            'risk' => 'high'],
            6379 => ['service' => 'Redis',          'risk' => 'critical'],
            9200 => ['service' => 'Elasticsearch',  'risk' => 'high'],
            11211 => ['service' => 'Memcached',     'risk' => 'critical'],
            27017 => ['service' => 'MongoDB',       'risk' => 'critical'],
        ];
        $ports = [];
        foreach (explode("\n", trim($raw)) as $line) {
            if (!$line) continue;
            if (!preg_match('/\s+([\[\]:0-9.*]+):(\d+)\s+/', $line, $m)) continue;
            $addr = trim($m[1], '[]');
            $port = (int)$m[2];
            $external = !in_array($addr, ['127.0.0.1', '::1', '0:0:0:0:0:0:0:1']);
            $process = '';
            if (preg_match('/users:\(\("([^"]+)"/', $line, $pm)) $process = $pm[1];
            $risk = null;
            $service = $process ?: "port-$port";
            if ($external && isset($riskyPorts[$port])) {
                $risk = $riskyPorts[$port]['risk'];
                $service = $riskyPorts[$port]['service'];
            }
            // Known PVE services
            $knownServices = [22 => 'SSH', 8006 => 'PVE WebUI', 3128 => 'SPICE', 111 => 'rpcbind',
                85 => 'pvedaemon', 25 => 'SMTP', 80 => 'HTTP', 443 => 'HTTPS', 53 => 'DNS'];
            if (isset($knownServices[$port]) && $service === $process) $service = $knownServices[$port];

            $ports[] = ['port' => $port, 'addr' => $addr, 'process' => $process,
                        'external' => $external, 'risk' => $risk, 'service' => $service];
        }
        // Deduplicate (same port may appear for v4+v6)
        $seen = [];
        $unique = [];
        foreach ($ports as $p) {
            $key = $p['port'];
            if (isset($seen[$key])) {
                // If any binding is external, mark as external
                if ($p['external'] && !$unique[$seen[$key]]['external']) {
                    $unique[$seen[$key]]['external'] = true;
                    $unique[$seen[$key]]['addr'] = $p['addr'];
                    if ($p['risk']) $unique[$seen[$key]]['risk'] = $p['risk'];
                }
                continue;
            }
            $seen[$key] = count($unique);
            $unique[] = $p;
        }
        usort($unique, fn($a, $b) => ($b['risk'] ? 1 : 0) - ($a['risk'] ? 1 : 0) ?: $a['port'] - $b['port']);

        // PVE Firewall status
        $dcFw = pveTry('/cluster/firewall/options');
        $nodeFw = pveTry("/nodes/$node/firewall/options");
        $dcRules = pveTry('/cluster/firewall/rules');
        $nodeRules = pveTry("/nodes/$node/firewall/rules");
        $fwUnknown = in_array(null, [$dcFw, $nodeFw, $dcRules, $nodeRules], true);
        $dcRules ??= [];
        $nodeRules ??= [];
        $publicDc = array_values(array_filter($dcRules, 'secIsPublicPveRule'));
        $publicNode = array_values(array_filter($nodeRules, 'secIsPublicPveRule'));
        $liteSitePath = secFindLitePublicSitePath();
        $liteAppPublic = true;
        $liteAppHost = '';
        if ($liteSitePath !== null) {
            $site = secReadRootFile($liteSitePath);
            if ($site['ok']) {
                $liteAppPublic = !secHasLiteAppWhitelist($site['content']);
                if (preg_match('/^\s*server_name\s+(.+);/m', $site['content'], $m)) {
                    $liteAppHost = trim($m[1]);
                }
            }
        }

        $riskyCount = count(array_filter($unique, fn($p) => $p['risk']));
        $dcOn = !empty($dcFw['enable']);
        $nodeOn = secNodeFirewallOn($dcFw ?? [], $nodeFw ?? []);
        // PVE: DC firewall is the main switch — if DC is on, firewall is active
        $fwActive = $dcOn;
        echo json_encode(['ok' => true, 'ports' => $unique, 'firewall_unknown' => $fwUnknown, 'firewall' => [
            'dc_enabled' => $dcOn,
            'node_enabled' => $nodeOn,
            'dc_policy_in' => $dcFw['policy_in'] ?? 'ACCEPT',
            'node' => $node,
            'pve_public_8006' => [
                'enabled' => !empty($publicDc) || !empty($publicNode),
                'dc_rules' => count($publicDc),
                'node_rules' => count($publicNode),
            ],
            'lite_app_public' => [
                'enabled' => $liteAppPublic,
                'host' => $liteAppHost,
                'path' => $liteSitePath,
            ],
        ], 'summary' => [
            'total_ports' => count($unique),
            'external_ports' => count(array_filter($unique, fn($p) => $p['external'])),
            'risky_ports' => $riskyCount,
            'fw_active' => $fwActive
        ]]);
        return true;
    }

    // GET: PVE Firewall-Regeln lesen (Node + Datacenter)
    if ($action === 'sec-fw-rules') {
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $nodeRules = pveTry("/nodes/$node/firewall/rules");
        $dcRules = pveTry('/cluster/firewall/rules');
        if ($nodeRules === null || $dcRules === null) {
            echo json_encode(['ok' => false, 'error' => 'Proxmox antwortet nicht']);
            return true;
        }
        echo json_encode(['ok' => true, 'node_rules' => $nodeRules, 'cluster_rules' => $dcRules, 'node' => $node]);
        return true;
    }

    // POST: Oeffentlichen Zugriff auf Lite-App umschalten
    if ($action === 'sec-app-public-toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $enable = ($_POST['enable'] ?? '') === '1';
        $sitePath = secFindLitePublicSitePath();
        if ($sitePath === null) {
            echo json_encode(['ok' => false, 'error' => 'Lite-Nginx-Site nicht gefunden']);
            return true;
        }

        // The helper finds the panel vhost itself, adds/removes the allow/deny
        // block, runs nginx -t (restoring the file on failure) and reloads.
        // It refuses to close the panel for the address of this request.
        $allow = array_slice(preg_split('/[\s,]+/', trim((string)($_POST['allow'] ?? '')), -1, PREG_SPLIT_NO_EMPTY), 0, 50);
        $r = runRootHelper('panel-public', $enable ? ['on'] : ['off', $_SERVER['REMOTE_ADDR'] ?? '', ...$allow]);
        $res = rootHelperJson($r);
        if (!$r['ok'] || !$res || empty($res['ok'])) {
            echo json_encode(['ok' => false, 'error' => $res['error'] ?? rootHelperText($r) ?: 'nginx-Site konnte nicht geändert werden',
                'details' => $res['details'] ?? '', 'need_list' => $res['need_list'] ?? false, 'suggest' => $res['suggest'] ?? []]);
            return true;
        }

        echo json_encode(['ok' => true, 'enabled' => $enable]);
        return true;
    }

    // POST: Oeffentlichen Zugriff auf PVE WebUI (8006) umschalten
    if ($action === 'sec-pve-public-toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $enable = ($_POST['enable'] ?? '') === '1';

        $rule = ['action' => 'ACCEPT', 'type' => 'in', 'proto' => 'tcp', 'dport' => '8006', 'enable' => 1,
            'comment' => 'PVE WebUI public access (FloppyOps Lite)'];
        $errors = [];
        $effective = false;
        foreach (['/cluster/firewall/rules', "/nodes/$node/firewall/rules"] as $path) {
            $rules = pveTry($path);
            if ($rules === null) { $errors[] = "$path: nicht lesbar"; continue; }
            $public = array_filter($rules, 'secIsPublicPveRule');
            if ($enable && !$public) {
                $res = secCreateRule($path, $rule);
                if (!$res['ok']) $errors[] = $res['output'];
            } elseif (!$enable) {
                // Highest position first: PVE renumbers after every delete
                $positions = array_column($public, 'pos');
                rsort($positions);
                foreach ($positions as $pos) {
                    $res = pveDeleteRule($path, (int)$pos);
                    if (!$res['ok']) { $errors[] = $res['output']; break; }
                }
            }
            $after = pveTry($path);
            if ($after === null) { $errors[] = "$path: Ergebnis nicht lesbar"; continue; }
            $effective = $effective || array_filter($after, 'secIsPublicPveRule');
        }
        if ($errors || $effective !== $enable) {
            echo json_encode(['ok' => false, 'enabled' => $effective, 'error' => 'Freigabe konnte nicht vollständig geändert werden',
                'output' => implode("\n", $errors)]);
            return true;
        }
        echo json_encode(['ok' => true, 'enabled' => $effective]);
        return true;
    }

    // GET: Was beim Einschalten der Firewall freigegeben und gesperrt wird
    if ($action === 'sec-fw-enable-plan') {
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $dc = pveTry('/cluster/firewall/rules');
        $own = pveTry("/nodes/$node/firewall/rules");
        $plan = $dc === null || $own === null ? null : secFwEnablePlanHost(array_merge($dc, $own));
        echo json_encode($plan === null ? ['ok' => false, 'error' => 'Regeln oder offene Ports nicht lesbar']
            : ['ok' => true, 'guests' => secGuestsWithFirewall()] + $plan);
        return true;
    }

    // POST: PVE Firewall aktivieren (mit SSH/WebUI Safety)
    // The firewall is only switched on after ACCEPT rules for SSH (22), the PVE
    // web UI (8006), the panel and every other service in use (secFwEnablePlan)
    // exist and were read back from PVE.
    if ($action === 'sec-fw-enable' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $level = ($_POST['level'] ?? 'node') === 'dc' ? 'dc' : 'node';
        if ($level === 'node' && $node === '') {
            echo json_encode(['ok' => false, 'error' => 'Node-Name nicht ermittelbar']);
            return true;
        }
        // Already filtering: opening "ports in use" now would open ports the
        // firewall keeps closed.
        $dcOptions = pveTry('/cluster/firewall/options');
        $nodeOptions = $level === 'node' ? pveTry("/nodes/$node/firewall/options") : [];
        if ($dcOptions === null || $nodeOptions === null) {
            echo json_encode(['ok' => false, 'error' => 'Firewall-Status nicht lesbar — nichts geändert']);
            return true;
        }
        if ($level === 'dc' ? !empty($dcOptions['enable']) : secNodeFirewallOn($dcOptions, $nodeOptions)) {
            echo json_encode(['ok' => true, 'created' => [], 'already' => true]);
            return true;
        }
        $rulesPath = $level === 'node' ? "/nodes/$node/firewall/rules" : '/cluster/firewall/rules';
        $optionsPath = $level === 'node' ? "/nodes/$node/firewall/options" : '/cluster/firewall/options';

        $listing = runRootHelper('pvesh-get', [$rulesPath]);
        $rules = json_decode($listing['out'] ?: 'null', true);
        if (!$listing['ok'] || !is_array($rules)) {
            echo json_encode(['ok' => false, 'error' => 'Firewall-Regeln konnten nicht gelesen werden — Firewall NICHT aktiviert', 'output' => rootHelperText($listing)]);
            return true;
        }
        // Rules on the other level count too, except for SSH and the web UI:
        // those two are kept on the level that is switched on.
        $other = pveTry($level === 'node' ? '/cluster/firewall/rules' : "/nodes/$node/firewall/rules");
        $plan = $other === null ? null : secFwEnablePlanHost(array_merge($rules, $other));
        if ($plan === null) {
            echo json_encode(['ok' => false, 'error' => 'Regeln oder offene Ports nicht lesbar — Firewall NICHT aktiviert']);
            return true;
        }
        $needed = array_filter($plan['open'], fn($p) => $p['proto'] !== 'tcp' || !in_array($p['port'], [22, 8006], true));
        foreach ([22 => 'SSH (auto-added)', 8006 => 'PVE WebUI (auto-added)'] as $port => $comment) {
            if (!secHasAcceptRule($rules, $port)) $needed[] = ['proto' => 'tcp', 'port' => $port, 'comment' => $comment];
        }
        $created = [];
        foreach ($needed as $p) {
            $res = secCreateRule($rulesPath, ['action' => 'ACCEPT', 'type' => 'in', 'proto' => $p['proto'],
                'dport' => (string)$p['port'], 'enable' => 1, 'comment' => $p['comment'] ?? 'In use when firewall was enabled (auto-added)']);
            if (!$res['ok']) {
                echo json_encode(['ok' => false, 'error' => "ACCEPT-Regel für Port {$p['port']} konnte nicht angelegt werden — Firewall NICHT aktiviert", 'output' => $res['output'], 'created' => $created]);
                return true;
            }
            $created[] = $p['port'];
        }
        // Read back: the rules must really be there before switching on.
        $after = pveGet($rulesPath, []);
        foreach (array_merge([['proto' => 'tcp', 'port' => 22], ['proto' => 'tcp', 'port' => 8006]], $needed) as $p) {
            if (!secHasAcceptRule($after, $p['port'], $p['proto'])) {
                echo json_encode(['ok' => false, 'error' => "ACCEPT-Regel für Port {$p['port']} nicht vorhanden — Firewall NICHT aktiviert", 'created' => $created]);
                return true;
            }
        }
        $r = runRootHelper('pvesh-set', pveArgs($optionsPath, ['enable' => 1]));
        if (!$r['ok']) {
            echo json_encode(['ok' => false, 'error' => 'Firewall konnte nicht aktiviert werden', 'output' => rootHelperText($r), 'created' => $created]);
            return true;
        }
        echo json_encode(['ok' => true, 'created' => $created]);
        return true;
    }

    // POST: Port blockieren (DROP Regel)
    if ($action === 'sec-fw-block' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $port = (int)($_POST['port'] ?? 0);
        if ($port < 1 || $port > 65535) { echo json_encode(['error' => 'Invalid port']); return true; }
        // The scan lists TCP listeners (ss -tln), so the rule is TCP.
        $res = secCreateRule("/nodes/$node/firewall/rules", ['action' => 'DROP', 'type' => 'in', 'proto' => 'tcp',
            'dport' => (string)$port, 'enable' => 1, 'comment' => "Blocked by FloppyOps (port $port)"]);
        echo json_encode($res['ok'] ? ['ok' => true, 'output' => $res['output']]
            : ['ok' => false, 'error' => 'Regel konnte nicht angelegt werden', 'output' => $res['output']]);
        return true;
    }

    // POST: Neue Firewall-Regel hinzufuegen
    if ($action === 'sec-fw-add-rule' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $ruleAction = $_POST['rule_action'] ?? 'DROP';
        $type = $_POST['type'] ?? 'in';
        $dport = $_POST['dport'] ?? '';
        $source = $_POST['source'] ?? '';
        $comment = substr(preg_replace('/[^\w\s\-\.\/():,]/', '', $_POST['comment'] ?? ''), 0, 256);
        // One line, no leading '-' (the root helper refuses option-like values).
        $comment = trim(ltrim(trim((string)preg_replace('/\s+/', ' ', $comment)), '-'));
        $level = $_POST['level'] ?? 'node';
        $proto = strtolower(trim((string)($_POST['proto'] ?? '')));

        if (!in_array($ruleAction, ['ACCEPT', 'DROP', 'REJECT'])) { echo json_encode(['error' => 'Invalid action']); return true; }
        if (!in_array($proto, ['', 'tcp', 'udp'], true)) { echo json_encode(['ok' => false, 'error' => 'Ungültiges Protokoll (tcp oder udp)']); return true; }
        if (!in_array($type, ['in', 'out'])) { echo json_encode(['error' => 'Invalid type']); return true; }
        if ($dport !== '' && !preg_match('/^\d+([:\-]\d+)?$/', $dport)) { echo json_encode(['error' => 'Invalid port']); return true; }
        if ($source !== '' && !preg_match('/^[\d\.\/]+$/', $source)) { echo json_encode(['error' => 'Invalid source']); return true; }

        $path = $level === 'dc' ? "/cluster/firewall/rules" : "/nodes/$node/firewall/rules";
        $opts = ['action' => $ruleAction, 'type' => $type, 'enable' => 1];
        // A port needs a protocol in PVE (default TCP); without a port the
        // rule covers all protocols as before.
        if ($dport !== '') $opts['proto'] = $proto !== '' ? $proto : 'tcp';
        if ($dport !== '') $opts['dport'] = $dport;
        if ($source !== '') $opts['source'] = $source;
        if ($comment !== '') $opts['comment'] = $comment;
        $res = secCreateRule($path, $opts);
        echo json_encode($res['ok'] ? ['ok' => true, 'output' => $res['output']]
            : ['ok' => false, 'error' => 'Regel konnte nicht angelegt werden: ' . $res['output'], 'output' => $res['output']]);
        return true;
    }

    // POST: Standard-Regelsatz anwenden
    if ($action === 'sec-fw-defaults' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $basePath = "/nodes/$node/firewall/rules";

        // Existing rules — avoid duplicates
        $existing = pveGet($basePath);
        $existingPorts = [];
        foreach ($existing as $r) {
            $dp = $r['dport'] ?? '';
            $act = $r['action'] ?? '';
            $existingPorts["$act:$dp"] = true;
        }

        $defaults = [
            ['action' => 'ACCEPT', 'dport' => '22',   'comment' => 'SSH'],
            ['action' => 'ACCEPT', 'dport' => '8006', 'comment' => 'PVE WebUI'],
            ['action' => 'ACCEPT', 'dport' => '3128', 'comment' => 'SPICE Proxy'],
            ['action' => 'DROP',   'dport' => '111',  'comment' => 'rpcbind (blocked)'],
            ['action' => 'DROP',   'dport' => '3306', 'comment' => 'MySQL (blocked)'],
            ['action' => 'DROP',   'dport' => '5432', 'comment' => 'PostgreSQL (blocked)'],
            ['action' => 'DROP',   'dport' => '5900', 'comment' => 'VNC (blocked)'],
            ['action' => 'DROP',   'dport' => '6379', 'comment' => 'Redis (blocked)'],
            ['action' => 'DROP',   'dport' => '11211','comment' => 'Memcached (blocked)'],
            ['action' => 'DROP',   'dport' => '27017','comment' => 'MongoDB (blocked)'],
        ];

        // Filter by selected indices
        $selected = json_decode($_POST['selected'] ?? '[]', true) ?: [];
        if (!empty($selected)) {
            $filtered = [];
            foreach ($selected as $idx) {
                if (isset($defaults[$idx])) $filtered[] = $defaults[$idx];
            }
            $defaults = $filtered;
        }

        $added = 0;
        $failed = [];
        foreach ($defaults as $rule) {
            $key = $rule['action'] . ':' . $rule['dport'];
            if (isset($existingPorts[$key])) continue;
            $res = secCreateRule($basePath, ['action' => $rule['action'], 'type' => 'in', 'proto' => 'tcp', 'enable' => 1,
                'dport' => $rule['dport'], 'comment' => $rule['comment']]);
            if ($res['ok']) {
                $added++;
            } else {
                $failed[] = $rule['dport'] . ': ' . $res['output'];
            }
        }
        if ($failed) {
            echo json_encode(['ok' => false, 'added' => $added, 'error' => count($failed) . ' Regel(n) konnten nicht angelegt werden',
                'output' => implode("\n", $failed)]);
            return true;
        }
        echo json_encode(['ok' => true, 'added' => $added]);
        return true;
    }

    // POST: Firewall-Regel loeschen
    if ($action === 'sec-fw-delete-rule' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $node = trim(shell_exec('hostname -s 2>/dev/null') ?? '');
        $pos = (int)($_POST['pos'] ?? -1);
        $level = $_POST['level'] ?? 'node';
        if ($pos < 0) { echo json_encode(['error' => 'Invalid position']); return true; }
        $path = $level === 'dc' ? '/cluster/firewall/rules' : "/nodes/$node/firewall/rules";
        $res = pveDeleteRule($path, $pos, (string)($_POST['digest'] ?? ''));
        echo json_encode($res['ok'] ? ['ok' => true, 'output' => $res['output']]
            : ['ok' => false, 'error' => 'Regel konnte nicht gelöscht werden', 'output' => $res['output']]);
        return true;
    }

    return false;
}
