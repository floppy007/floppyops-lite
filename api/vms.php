<?php
/**
 * FloppyOps Lite — API: VMs & Container
 *
 * PVE VMs und Container (Liste, Clone, Control) — Auflisten aller VMs/CTs,
 * Klonen (inkl. aus ZFS-Snapshots), Start/Stop/Restart, Config lesen/setzen,
 * Storages auflisten.
 *
 * Endpoints: pve-vms, pve-nextid, pve-clone, pve-config, pve-setconfig, pve-snap-clone, pve-control, pve-storages
 */

/**
 * PVE VM/CT Verwaltung: Auflisten, Klonen (inkl. aus ZFS-Snapshots),
 * Start/Stop/Restart, Config lesen/setzen, Storages auflisten.
 *
 * Endpoints: pve-vms, pve-nextid, pve-clone, pve-config, pve-setconfig, pve-snap-clone, pve-control, pve-storages
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
// ── Eingabe-Validierung für pve-snap-clone ──────────────────────────
// Diese Werte werden direkt in /etc/pve/{lxc,qemu-server}/<id>.conf
// geschrieben (als root). Ein Newline würde z.B. eine Zeile
// `lxc.hook.start-host: …` einschmuggeln, die beim Start als root läuft.
// Anker `\A…\z` statt `^…$`, damit ein abschließendes "\n" nicht durchrutscht.

function vmsValidIp(string $ip, int $flag, int $maxPrefix, bool $allowPrefix): bool {
    $parts = explode('/', $ip, 2);
    if (filter_var($parts[0], FILTER_VALIDATE_IP, $flag) === false) return false;
    if (isset($parts[1])) {
        if (!$allowPrefix || !preg_match('/\A\d{1,3}\z/', $parts[1]) || (int)$parts[1] > $maxPrefix) return false;
    }
    return true;
}

// Liefert null wenn alles gültig ist, sonst eine Fehlermeldung.
function vmsValidateSnapCloneInput(array $in): ?string {
    foreach ($in as $field => $value) {
        if (preg_match('/[\x00-\x1f\x7f]/', (string)$value)) {
            return "Ungültiges Steuerzeichen in {$field}";
        }
    }
    $name = (string)($in['new_name'] ?? '');
    if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9.-]{0,62}\z/', $name)) {
        return 'Ungültiger Name (erlaubt: Buchstaben, Ziffern, Punkt, Bindestrich; max. 63 Zeichen)';
    }
    $ip = (string)($in['new_ip'] ?? '');
    if ($ip !== '' && !in_array($ip, ['dhcp', 'manual'], true) && !vmsValidIp($ip, FILTER_FLAG_IPV4, 32, true)) {
        return 'Ungültige IPv4-Adresse (erwartet z.B. 10.10.10.200/24 oder dhcp)';
    }
    $gw = (string)($in['new_gw'] ?? '');
    if ($gw !== '' && !vmsValidIp($gw, FILTER_FLAG_IPV4, 32, false)) {
        return 'Ungültiges IPv4-Gateway';
    }
    $ip6 = (string)($in['new_ip6'] ?? '');
    if ($ip6 !== '' && !in_array($ip6, ['dhcp', 'auto', 'manual'], true) && !vmsValidIp($ip6, FILTER_FLAG_IPV6, 128, true)) {
        return 'Ungültige IPv6-Adresse (erwartet z.B. 2a01:4f9::100/64, dhcp oder auto)';
    }
    $gw6 = (string)($in['new_gw6'] ?? '');
    if ($gw6 !== '' && !vmsValidIp($gw6, FILTER_FLAG_IPV6, 128, false)) {
        return 'Ungültiges IPv6-Gateway';
    }
    $bridge = (string)($in['new_bridge'] ?? '');
    if ($bridge !== '' && !preg_match('/\A[a-zA-Z0-9_.-]{1,15}\z/', $bridge)) {
        return 'Ungültiger Bridge-Name';
    }
    $dns = (string)($in['new_dns'] ?? '');
    if ($dns !== '') {
        if (!preg_match('/\A[0-9a-fA-F.:, ]+\z/', $dns)) return 'Ungültige DNS-Server-Angabe';
        foreach (preg_split('/[\s,]+/', trim($dns), -1, PREG_SPLIT_NO_EMPTY) as $srv) {
            if (filter_var($srv, FILTER_VALIDATE_IP) === false) return 'Ungültiger DNS-Server: ' . $srv;
        }
    }
    return null;
}

function handleVmsAPI(string $action): bool {
    // GET: Alle VMs und CTs auf diesem Node via pvesh
    if ($action === 'pve-vms') {
        $started = microtime(true);
        $force = ($_GET['force'] ?? '') === '1';
        if (!$force && ($cached = cacheRead('pve-vms', 15)) !== null) {
            echo $cached;
            return true;
        }

        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        // CTs
        $cts = pveTry("/nodes/$node/lxc");
        // VMs
        $vms = pveTry("/nodes/$node/qemu");
        if ($cts === null || $vms === null) {
            echo json_encode(['ok' => false, 'error' => 'Proxmox antwortet nicht']);
            return true;
        }

        $result = [];
        foreach ($cts as $ct) {
            $result[] = [
                'vmid' => (int)$ct['vmid'], 'name' => $ct['name'] ?? '', 'type' => 'lxc',
                'status' => $ct['status'] ?? 'unknown',
                'cpus' => (int)($ct['cpus'] ?? $ct['maxcpu'] ?? 0),
                'mem' => (int)($ct['maxmem'] ?? 0), 'mem_used' => (int)($ct['mem'] ?? 0),
                'disk' => (int)($ct['maxdisk'] ?? 0), 'disk_used' => (int)($ct['disk'] ?? 0),
                'uptime' => (int)($ct['uptime'] ?? 0),
            ];
        }
        foreach ($vms as $vm) {
            $result[] = [
                'vmid' => (int)$vm['vmid'], 'name' => $vm['name'] ?? '', 'type' => 'qemu',
                'status' => $vm['status'] ?? 'unknown',
                'cpus' => (int)($vm['cpus'] ?? $vm['maxcpu'] ?? 0),
                'mem' => (int)($vm['maxmem'] ?? 0), 'mem_used' => (int)($vm['mem'] ?? 0),
                'disk' => (int)($vm['maxdisk'] ?? 0), 'disk_used' => (int)($vm['disk'] ?? 0),
                'uptime' => (int)($vm['uptime'] ?? 0),
            ];
        }
        usort($result, fn($a, $b) => $a['vmid'] - $b['vmid']);
        $json = json_encode(['ok' => true, 'vms' => $result, 'node' => $node]);
        cacheWrite('pve-vms', $json, $started);
        echo $json;
        return true;
    }

    // GET: Naechste freie VMID vom Cluster
    if ($action === 'pve-nextid') {
        $raw = runRootHelper('pvesh-get', ['/cluster/nextid', 'text'])['out'];
        $id = (int)trim($raw);
        echo json_encode(['ok' => true, 'vmid' => $id > 0 ? $id : null]);
        return true;
    }

    // POST: VM/CT klonen (Full/Linked, mit Temp-Snapshot fuer laufende CTs)
    if ($action === 'pve-clone' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $vmid = (int)($_POST['vmid'] ?? 0);
        $type = $_POST['type'] ?? '';
        $newid = (int)($_POST['newid'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $full = ($_POST['full'] ?? '1') === '1';
        $storage = trim($_POST['storage'] ?? '');
        $description = trim($_POST['description'] ?? '');
        // One line, no leading '-' (the root helper refuses control characters and option-like values).
        $description = trim(ltrim(trim((string)preg_replace('/\s+/', ' ', $description)), '-'));

        if (!$vmid || !$newid || !$name || !in_array($type, ['lxc', 'qemu'])) {
            echo json_encode(['ok' => false, 'error' => 'VMID, Name und Typ erforderlich']);
            return true;
        }

        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $endpoint = $type === 'qemu' ? "qemu/$vmid/clone" : "lxc/$vmid/clone";
        $nameParam = $type === 'qemu' ? 'name' : 'hostname';

        // For running CTs with full clone: create temp snapshot first
        $snapName = '';
        if ($type === 'lxc' && $full) {
            $status = pveGet("/nodes/$node/lxc/$vmid/status/current");
            if (($status['status'] ?? '') === 'running') {
                $snapName = 'clone-temp-' . time();
                $snapOut = pveCreate("/nodes/$node/lxc/$vmid/snapshot", ['snapname' => $snapName]);
                if (str_contains($snapOut, 'error') || str_contains($snapOut, 'ERROR')) {
                    echo json_encode(['ok' => false, 'output' => 'Snapshot fehlgeschlagen: ' . trim($snapOut)]);
                    return true;
                }
                // Wait for snapshot
                sleep(2);
            }
        }

        $opts = ['newid' => $newid, $nameParam => $name, 'full' => $full ? '1' : '0'];
        if ($storage) $opts['storage'] = $storage;
        if ($description) $opts['description'] = $description;
        if ($snapName) $opts['snapname'] = $snapName;
        $r = runRootHelper('pvesh-create', pveArgs("/nodes/$node/$endpoint", $opts));
        $out = rootHelperText($r);
        $ok = $r['ok'] && !str_contains($out, 'ERROR') && !str_contains(strtolower($out), 'error') && !str_contains($out, 'only possible from');

        // Cleanup temp snapshot after clone started (background)
        if ($snapName && $ok) {
            // Delete in the background once the clone no longer needs it:
            // first try after 60 s, then every 60 s (the snapshot can't be
            // deleted while the clone still reads it), at most 30 tries. All
            // output and stdin are redirected so exec() returns at once and
            // the PHP worker is not held for the sleep.
            $later = rootHelperShellCommand('pvesh-delete', ["/nodes/$node/lxc/$vmid/snapshot/$snapName"]);
            if ($later !== null) {
                exec('(i=0; while [ $i -lt 30 ]; do sleep 60; ' . $later . ' && break; i=$((i+1)); done) > /dev/null 2>&1 < /dev/null &');
            }
        } elseif ($snapName && !$ok) {
            // Clone failed — delete snapshot immediately
            pveDelete("/nodes/$node/lxc/$vmid/snapshot/$snapName");
        }

        echo json_encode(['ok' => $ok, 'output' => trim($out), 'message' => $ok ? ($type === 'qemu' ? 'VM' : 'CT') . " $vmid → $newid ($name) Clone gestartet" : trim($out)]);
        return true;
    }

    // GET: VM/CT Konfiguration lesen
    if ($action === 'pve-config') {
        $vmid = (int)($_GET['vmid'] ?? 0);
        $type = $_GET['type'] ?? 'lxc';
        if (!$vmid) { echo json_encode(['ok' => false]); return true; }
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $endpoint = $type === 'qemu' ? "qemu/$vmid/config" : "lxc/$vmid/config";
        $config = pveGet("/nodes/$node/$endpoint");
        echo json_encode(['ok' => true, 'config' => $config]);
        return true;
    }

    // POST: VM/CT Hardware aendern (CPU, RAM, Swap, Onboot, Netzwerk)
    if ($action === 'pve-setconfig' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $vmid = (int)($_POST['vmid'] ?? 0);
        $type = $_POST['type'] ?? 'lxc';
        if (!$vmid) { echo json_encode(['ok' => false, 'error' => 'Keine VMID']); return true; }
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $endpoint = $type === 'qemu' ? "qemu/$vmid/config" : "lxc/$vmid/config";

        $params = [];
        if (isset($_POST['cores']) && $_POST['cores'] !== '') $params['cores'] = (int)$_POST['cores'];
        if (isset($_POST['memory']) && $_POST['memory'] !== '') $params['memory'] = (int)$_POST['memory'];
        if ($type === 'lxc' && isset($_POST['swap']) && $_POST['swap'] !== '') $params['swap'] = (int)$_POST['swap'];
        if (isset($_POST['onboot'])) $params['onboot'] = (int)$_POST['onboot'];

        // Network disconnect: delete all netX interfaces
        if (($_POST['net_disconnect'] ?? '') === '1') {
            $params['delete'] = [];
            for ($i = 0; $i < 10; $i++) {
                $params['delete'][] = "net$i";
            }
        }

        if (empty($params)) { echo json_encode(['ok' => true, 'message' => 'Keine Änderungen']); return true; }

        $r = runRootHelper('pvesh-set', pveArgs("/nodes/$node/$endpoint", $params));
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && !str_contains($out, 'ERROR'), 'output' => $out]);
        return true;
    }

    // POST: Neue VM/CT aus ZFS-Snapshot erstellen (ZFS-Level Clone)
    if ($action === 'pve-snap-clone' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $snapshot = trim($_POST['snapshot'] ?? ''); // e.g. data/subvol-100-disk-0@zfs-auto-snap_...
        $newVmid = (int)($_POST['new_vmid'] ?? 0);
        $newName = trim($_POST['new_name'] ?? '');
        $netDisconnect = ($_POST['net_disconnect'] ?? '') === '1';
        $autoStart = ($_POST['auto_start'] ?? '') === '1';
        $cores = ($_POST['cores'] ?? '');
        $memory = ($_POST['memory'] ?? '');
        $swap = ($_POST['swap'] ?? '');
        $onboot = ($_POST['onboot'] ?? '');
        $newIp = trim($_POST['new_ip'] ?? '');
        $newGw = trim($_POST['new_gw'] ?? '');
        $newIp6 = trim($_POST['new_ip6'] ?? '');
        $newGw6 = trim($_POST['new_gw6'] ?? '');
        $newBridge = trim($_POST['new_bridge'] ?? '');
        $newDns = trim($_POST['new_dns'] ?? '');

        if (!$snapshot || !$newVmid || !$newName || !str_contains($snapshot, '@')) {
            echo json_encode(['ok' => false, 'error' => 'Snapshot, neue VMID und Name erforderlich']);
            return true;
        }

        $inputError = vmsValidateSnapCloneInput([
            'new_name' => $newName, 'new_ip' => $newIp, 'new_gw' => $newGw,
            'new_ip6' => $newIp6, 'new_gw6' => $newGw6, 'new_bridge' => $newBridge,
            'new_dns' => $newDns,
        ]);
        if ($inputError !== null) {
            echo json_encode(['ok' => false, 'error' => $inputError]);
            return true;
        }

        // Parse snapshot: data/subvol-100-disk-0@snapname
        if (!preg_match('#\A([a-zA-Z0-9/_.-]+)/(vm|subvol|base)-(\d+)-(disk-\d+)@([a-zA-Z0-9_.: -]+)\z#', $snapshot, $m)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Snapshot-Format']);
            return true;
        }

        $poolPath = $m[1];
        $diskPrefix = $m[2];
        $sourceVmid = (int)$m[3];
        $snapName = $m[5];
        $isLxc = in_array($diskPrefix, ['subvol', 'base']);
        $configDir = $isLxc ? '/etc/pve/lxc' : '/etc/pve/qemu-server';
        $newDiskPrefix = $isLxc ? 'subvol' : 'vm';

        // Check VMID not taken
        if (file_exists("/etc/pve/lxc/{$newVmid}.conf") || file_exists("/etc/pve/qemu-server/{$newVmid}.conf")) {
            echo json_encode(['ok' => false, 'error' => "VMID {$newVmid} ist bereits vergeben"]);
            return true;
        }

        // Check source config
        if (!file_exists("{$configDir}/{$sourceVmid}.conf")) {
            echo json_encode(['ok' => false, 'error' => "Quell-Config {$configDir}/{$sourceVmid}.conf nicht gefunden"]);
            return true;
        }

        // Find all related snapshots for this VM
        $allSnaps = runRootHelper('zfs-snapshots-of', [$poolPath])['out'];
        $relatedSnaps = [];
        foreach (array_filter(explode("\n", trim($allSnaps))) as $line) {
            if (preg_match('#/(vm|subvol|base)-' . $sourceVmid . '-disk-\d+@' . preg_quote($snapName, '#') . '$#', trim($line))) {
                $relatedSnaps[] = trim($line);
            }
        }
        if (empty($relatedSnaps)) {
            echo json_encode(['ok' => false, 'error' => 'Keine passenden Snapshots gefunden']);
            return true;
        }

        // Clone each ZFS dataset
        $clonedDatasets = [];
        foreach ($relatedSnaps as $snap) {
            $sourceDs = explode('@', $snap)[0];
            $newDs = preg_replace('#(vm|subvol|base)-' . $sourceVmid . '-#', $newDiskPrefix . '-' . $newVmid . '-', $sourceDs);
            $r = runRootHelper('zfs-clone', [$snap, $newDs]);
            $out = rootHelperText($r);
            if (!$r['ok'] || $out !== '') {
                // The helper only destroys datasets that are clones.
                foreach ($clonedDatasets as $ds) runRootHelper('zfs-destroy-clone', [$ds]);
                echo json_encode(['ok' => false, 'error' => 'ZFS Clone fehlgeschlagen: ' . $out]);
                return true;
            }
            $clonedDatasets[] = $newDs;
        }

        // New guest config: the root helper reads the source config, renames the
        // disks, sets name/MAC/network the same way this code did before and
        // writes /etc/pve/{lxc,qemu-server}/<new>.conf (refused if the VMID is
        // taken or the result would contain hookscript/lxc.hook lines).
        $cloneArgs = [$isLxc ? 'lxc' : 'qemu', $sourceVmid, $newVmid, $newName];
        if ($netDisconnect) {
            $cloneArgs[] = '--net-disconnect';
        } else {
            foreach (['ip' => $newIp, 'gw' => $newGw, 'ip6' => $newIp6, 'gw6' => $newGw6, 'bridge' => $newBridge, 'dns' => $newDns] as $k => $v) {
                if ($v !== '') { $cloneArgs[] = '--' . $k; $cloneArgs[] = $v; }
            }
        }
        $confWrite = runRootHelper('guest-conf-clone', $cloneArgs);
        if (!$confWrite['ok']) {
            foreach ($clonedDatasets as $ds) runRootHelper('zfs-destroy-clone', [$ds]);
            echo json_encode(['ok' => false, 'error' => 'Config konnte nicht geschrieben werden: ' . rootHelperText($confWrite)]);
            return true;
        }

        // Apply hardware changes
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $endpoint = $isLxc ? "lxc/{$newVmid}/config" : "qemu/{$newVmid}/config";
        $hwParams = [];
        if ($cores) $hwParams['cores'] = (int)$cores;
        if ($memory) $hwParams['memory'] = (int)$memory;
        if ($isLxc && $swap !== '') $hwParams['swap'] = (int)$swap;
        if ($onboot !== '') $hwParams['onboot'] = (int)$onboot;
        if (!empty($hwParams)) {
            pveSet("/nodes/$node/$endpoint", $hwParams);
        }

        // Auto-start
        if ($autoStart) {
            $startEndpoint = $isLxc ? "lxc/{$newVmid}/status/start" : "qemu/{$newVmid}/status/start";
            pveCreate("/nodes/$node/$startEndpoint");
        }

        $typeLabel = $isLxc ? 'CT' : 'VM';
        echo json_encode(['ok' => true, 'message' => "{$typeLabel} {$newVmid} ({$newName}) aus Snapshot erstellt"]);
        return true;
    }

    // POST: VM/CT starten, stoppen, neustarten oder herunterfahren
    if ($action === 'pve-control' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $vmid = (int)($_POST['vmid'] ?? 0);
        $type = $_POST['type'] ?? 'lxc';
        $act = $_POST['action'] ?? '';
        if (!$vmid || !in_array($act, ['start', 'stop', 'restart', 'shutdown'])) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Parameter']);
            return true;
        }
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $endpoint = $type === 'qemu' ? "qemu/$vmid" : "lxc/$vmid";
        $statusCmd = $act === 'restart' ? 'reboot' : $act;
        $r = runRootHelper('pvesh-create', ["/nodes/$node/$endpoint/status/$statusCmd"]);
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && !str_contains($out, 'ERROR'), 'output' => $out]);
        return true;
    }

    // GET: Verfuegbare PVE-Storages (fuer Clone-Ziel)
    if ($action === 'pve-storages') {
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $storages = pveGet("/nodes/$node/storage");
        $result = [];
        foreach ($storages as $s) {
            if (($s['active'] ?? 0) != 1) continue;
            $content = $s['content'] ?? '';
            if (!str_contains($content, 'rootdir') && !str_contains($content, 'images')) continue;
            $result[] = ['name' => $s['storage'], 'type' => $s['type'] ?? '', 'avail' => (int)($s['avail'] ?? 0), 'total' => (int)($s['total'] ?? 0), 'used' => (int)($s['used'] ?? 0)];
        }
        echo json_encode(['ok' => true, 'storages' => $result]);
        return true;
    }

    return false;
}
