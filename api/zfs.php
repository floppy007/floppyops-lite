<?php
/**
 * FloppyOps Lite — API: ZFS
 *
 * ZFS Pools, Datasets, Snapshots, Auto-Snapshot — Pools/Datasets anzeigen,
 * Snapshots erstellen/loeschen/rollback/klonen, Auto-Snapshot installieren
 * und konfigurieren (Retention pro Intervall).
 *
 * Endpoints: zfs-status, zfs-install-auto, zfs-snapshot, zfs-destroy-snap, zfs-rollback, zfs-clone, zfs-auto-toggle, zfs-set-retention
 */

// Why a rollback of this dataset is refused because of its guest, or null.
function zfsRunningGuest(string $dataset, string $pve = '/etc/pve'): ?string {
    if (!preg_match('#(?:^|/)(?:vm|subvol|base|basevol)-(\d+)-#', $dataset, $m)) return null;
    foreach (['lxc' => 'lxc', 'qemu' => 'qemu-server'] as $type => $dir) {
        if (!is_file("$pve/$dir/{$m[1]}.conf")) continue;
        $node = trim(shell_exec('hostname 2>/dev/null') ?? '');
        $status = pveTry("/nodes/$node/$type/{$m[1]}/status/current")['status'] ?? null;
        if ($status === null) return "Status von Gast {$m[1]} nicht lesbar, kein Rollback";
        if ($status !== 'stopped') return "Gast {$m[1]} läuft. Bitte zuerst herunterfahren, sonst wird seine Platte beschädigt.";
    }
    return null;
}

/**
 * ZFS Verwaltung: Pools/Datasets/Snapshots anzeigen, Snapshots erstellen/
 * loeschen/rollback/klonen, Auto-Snapshot installieren und konfigurieren.
 *
 * Endpoints: zfs-status, zfs-install-auto, zfs-snapshot, zfs-destroy-snap, zfs-rollback, zfs-clone, zfs-auto-toggle, zfs-set-retention
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function handleZfsAPI(string $action): bool {
    // GET: ZFS Pools, Datasets, Snapshots und Auto-Snapshot Status
    if ($action === 'zfs-status') {
        // Cache for 5 seconds to avoid repeated slow calls
        $started = microtime(true);
        if (($cached = cacheRead('zfs', 5)) !== null) {
            echo $cached;
            return true;
        }

        // Pools
        $poolRaw = runRootHelper('zpool-list')['out'];
        $pools = [];
        foreach (array_filter(explode("\n", trim($poolRaw))) as $line) {
            $c = explode("\t", $line);
            if (count($c) >= 5) {
                $pools[] = ['name' => $c[0], 'size' => (int)$c[1], 'alloc' => (int)$c[2], 'free' => (int)$c[3], 'health' => $c[4], 'frag' => rtrim($c[5] ?? '0', '%'), 'cap' => rtrim($c[6] ?? '0', '%')];
            }
        }

        // Datasets
        $dsRaw = runRootHelper('zfs-list', ['status'])['out'];
        $datasets = [];
        foreach (array_filter(explode("\n", trim($dsRaw))) as $line) {
            $c = explode("\t", $line);
            if (count($c) >= 5) {
                $used = (int)$c[1]; $avail = (int)$c[2];
                $datasets[] = ['name' => $c[0], 'used' => $used, 'avail' => $avail, 'total' => $used + $avail, 'refer' => (int)$c[3], 'mount' => $c[4] ?? '-', 'compression' => $c[5] ?? '-', 'ratio' => $c[6] ?? '-',
                    // like zfs-auto-snapshot: everything but "false" takes part
                    'auto' => ($c[7] ?? '-') !== 'false'];
            }
        }

        // Snapshots (grouped by dataset)
        $snapRaw = runRootHelper('zfs-list', ['snapshots'])['out'];
        $snapshots = [];
        foreach (array_filter(explode("\n", trim($snapRaw))) as $line) {
            $c = explode("\t", $line);
            if (count($c) >= 3) {
                $parts = explode('@', $c[0], 2);
                $snapshots[] = [
                    'name' => $c[0],
                    'dataset' => $parts[0],
                    'snap' => $parts[1] ?? '',
                    'used' => (int)$c[1],
                    'created' => date('Y-m-d H:i', (int)$c[2]),
                    'created_ts' => (int)$c[2],
                    'refer' => (int)($c[3] ?? 0),
                ];
            }
        }

        // Auto-snapshot installed?
        $autoInstalled = file_exists('/usr/sbin/zfs-auto-snapshot') || !empty(shell_exec('which zfs-auto-snapshot 2>/dev/null'));
        $autoCrons = [];
        $defaultRetention = ['frequent' => 4, 'hourly' => 24, 'daily' => 31, 'weekly' => 8, 'monthly' => 12];
        if ($autoInstalled) {
            foreach (['frequent' => '/etc/cron.d/zfs-auto-snapshot', 'hourly' => '/etc/cron.hourly/zfs-auto-snapshot', 'daily' => '/etc/cron.daily/zfs-auto-snapshot', 'weekly' => '/etc/cron.weekly/zfs-auto-snapshot', 'monthly' => '/etc/cron.monthly/zfs-auto-snapshot'] as $label => $path) {
                $keep = $defaultRetention[$label];
                if (file_exists($path)) {
                    $content = file_get_contents($path);
                    if (preg_match('/--keep=(\d+)/', $content, $km)) $keep = (int)$km[1];
                }
                $autoCrons[] = ['label' => $label, 'path' => $path, 'exists' => file_exists($path), 'keep' => $keep];
            }
        }

        $json = json_encode(['ok' => true, 'pools' => $pools, 'datasets' => $datasets, 'snapshots' => array_reverse($snapshots), 'auto_installed' => $autoInstalled, 'auto_crons' => $autoCrons]);
        cacheWrite('zfs', $json, $started);
        echo $json;
        return true;
    }

    // POST: zfs-auto-snapshot Paket installieren
    if ($action === 'zfs-install-auto' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $r = runRootHelper('apt-install', ['zfs-auto-snapshot']);
        echo json_encode(['ok' => $r['ok'], 'output' => rootHelperText($r)]);
        return true;
    }

    // POST: Manuellen ZFS Snapshot erstellen
    if ($action === 'zfs-snapshot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $dataset = trim($_POST['dataset'] ?? '');
        $snapName = trim($_POST['name'] ?? '');
        if (!$dataset || !preg_match('/^[a-zA-Z0-9\/_-]+$/', $dataset)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Dataset']);
            return true;
        }
        if (!$snapName) $snapName = 'manual-' . date('Y-m-d_His');
        $r = runRootHelper('zfs-snapshot', [$dataset, $snapName]);
        $out = rootHelperText($r);
        $ok = $r['ok'] && $out === '';
        echo json_encode(['ok' => $ok, 'output' => trim($out), 'snapshot' => $dataset . '@' . $snapName]);
        return true;
    }

    // POST: ZFS Snapshot loeschen
    if ($action === 'zfs-destroy-snap' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $snap = trim($_POST['snapshot'] ?? '');
        if (!$snap || !str_contains($snap, '@') || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9\/_:.-]*@[a-zA-Z0-9_:.-]+\z/', $snap)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Snapshot-Name']);
            return true;
        }
        $r = runRootHelper('zfs-destroy-snapshot', [$snap]);
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && $out === '', 'output' => $out]);
        return true;
    }

    // POST: ZFS Rollback auf Snapshot (loescht neuere Snapshots)
    if ($action === 'zfs-rollback' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $snap = trim($_POST['snapshot'] ?? '');
        if (!$snap || !str_contains($snap, '@') || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9\/_:.-]*@[a-zA-Z0-9_:.-]+\z/', $snap)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Snapshot-Name']);
            return true;
        }
        // ZFS rolls back under a running guest without complaint; the guest then
        // writes its old state over the restored disk.
        $running = zfsRunningGuest(explode('@', $snap)[0]);
        if ($running !== null) {
            echo json_encode(['ok' => false, 'output' => $running]);
            return true;
        }
        // -r flag to destroy newer snapshots
        $r = runRootHelper('zfs-rollback', [$snap]);
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && $out === '', 'output' => $out]);
        return true;
    }

    // POST: ZFS Snapshot in neues Dataset klonen
    if ($action === 'zfs-clone' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $snap = trim($_POST['snapshot'] ?? '');
        $target = trim($_POST['target'] ?? '');
        if (!$snap || !$target || !str_contains($snap, '@')) {
            echo json_encode(['ok' => false, 'error' => 'Snapshot und Ziel-Dataset erforderlich']);
            return true;
        }
        // Gleiche Prüfung wie zfs-destroy; kein führendes '-' (sonst Option für zfs).
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9\/_:.-]*@[a-zA-Z0-9_:.-]+\z/', $snap)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Snapshot-Name']);
            return true;
        }
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9\/_-]*\z/', $target)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Dataset-Name']);
            return true;
        }
        $r = runRootHelper('zfs-clone', [$snap, $target]);
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && $out === '', 'output' => $out]);
        return true;
    }

    // POST: Auto-Snapshot fuer ein Dataset aktivieren/deaktivieren
    if ($action === 'zfs-auto-toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $dataset = trim($_POST['dataset'] ?? '');
        $enabled = ($_POST['enabled'] ?? '') === '1';
        if (!$dataset || !preg_match('/^[a-zA-Z0-9\/_-]+$/', $dataset)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Dataset']);
            return true;
        }
        $r = runRootHelper('zfs-set-autosnap', [$dataset, $enabled ? 'on' : 'off']);
        $out = rootHelperText($r);
        echo json_encode(['ok' => $r['ok'] && $out === '', 'output' => $out]);
        return true;
    }

    // POST: Retention (--keep=N) in Cron-Datei aendern
    if ($action === 'zfs-set-retention' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $label = trim($_POST['label'] ?? '');
        $keep = (int)($_POST['keep'] ?? 0);
        $cronPaths = ['frequent' => '/etc/cron.d/zfs-auto-snapshot', 'hourly' => '/etc/cron.hourly/zfs-auto-snapshot', 'daily' => '/etc/cron.daily/zfs-auto-snapshot', 'weekly' => '/etc/cron.weekly/zfs-auto-snapshot', 'monthly' => '/etc/cron.monthly/zfs-auto-snapshot'];
        if (!isset($cronPaths[$label]) || $keep < 1 || $keep > 999) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Intervall oder Wert']);
            return true;
        }
        $path = $cronPaths[$label];
        if (!file_exists($path)) {
            echo json_encode(['ok' => false, 'error' => 'Cron-Datei nicht gefunden: ' . $path]);
            return true;
        }
        $content = file_get_contents($path);
        if (!str_contains((string)$content, '--keep=')) {
            echo json_encode(['ok' => false, 'error' => 'Kein --keep Parameter in Cron-Datei gefunden']);
            return true;
        }
        // The cron files belong to root; the helper rewrites --keep=N in place.
        $r = runRootHelper('zfs-retention', [$label, $keep]);
        if (!$r['ok']) {
            echo json_encode(['ok' => false, 'error' => rootHelperText($r) ?: 'Cron-Datei konnte nicht geschrieben werden']);
            return true;
        }
        echo json_encode(['ok' => true, 'label' => $label, 'keep' => $keep]);
        return true;
    }

    return false;
}
