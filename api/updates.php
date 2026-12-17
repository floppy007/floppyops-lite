<?php
/**
 * FloppyOps Lite — API: Updates
 *
 * App-Updates, Repositories, System-Updates (apt) — Prueft GitHub auf
 * neue Versionen, verwaltet PVE-Repos (Enterprise/No-Sub), apt upgrade,
 * Auto-Update Crons fuer App und System.
 *
 * Endpoints: update-check, update-pull, update-pull-status, repo-check, repo-toggle, repo-add-nosub, apt-check, apt-refresh, apt-upgrade, app-auto-update-save, app-auto-update-status, auto-update-save, auto-update-status
 */

/**
 * Self-Update, Repositories, System-Updates (apt) und Auto-Update Crons.
 * Prueft GitHub auf neue Versionen, verwaltet PVE-Repos, apt upgrade.
 *
 * Endpoints: update-check, update-pull, update-pull-status, repo-check, repo-toggle, repo-add-nosub, apt-check, apt-refresh, apt-upgrade, app-auto-update-save, app-auto-update-status, auto-update-save, auto-update-status
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function runLiteUpdateCommand(string $cmd): array {
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        return [
            'ok' => false,
            'output' => 'Updater konnte nicht gestartet werden',
        ];
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $output = trim($stdout . ($stderr !== '' ? ($stdout !== '' ? "\n" : '') . $stderr : ''));

    return [
        'ok' => ($exitCode === 0),
        'output' => $output,
    ];
}

// Root-owned updater that installs only signed releases (see update.sh).
const LITE_UPDATER = '/usr/local/sbin/floppyops-lite-update';
const LITE_UPDATER_STATUS = '/var/lib/floppyops-lite/update-status.json';

function liteUpdaterMissingHint(): string {
    return 'Signierte Updates sind noch nicht eingerichtet. Einmal als root ausführen: '
        . dirname(__DIR__) . '/update.sh';
}

// True while an updater run holds its lock (update.sh: flock on update.lock).
function liteUpdaterRunning(?string $lockFile = null): bool {
    $fh = @fopen($lockFile ?? dirname(LITE_UPDATER_STATUS) . '/update.lock', 'r');
    if ($fh === false) return false;
    $free = flock($fh, LOCK_SH | LOCK_NB);
    if ($free) flock($fh, LOCK_UN);
    fclose($fh);
    return !$free;
}

// Status for the panel from the decoded update-status.json. "running" without
// a run holding the lock for over a minute means the background run ended
// without writing a result (killed, crashed early).
function updaterStatusView(array $data, bool $running, int $now): array {
    $result = (string)($data['result'] ?? '');
    $time = (int)($data['time'] ?? 0);
    $view = [
        'time' => $time,
        'result' => $result,
        'installed' => (string)($data['installed'] ?? ''),
        'latest' => (string)($data['latest'] ?? ''),
        'message' => (string)($data['message'] ?? ''),
    ];
    if ($result === 'running' && !$running && $now - $time > 60) {
        $view['result'] = 'error';
        $view['latest'] = '';
        $view['message'] = "Update abgebrochen, Details: journalctl -u 'floppyops-lite-update-*'";
    }
    return $view;
}

function readUpdaterStatus(): ?array {
    $raw = @file_get_contents(LITE_UPDATER_STATUS);
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data)) return null;
    return updaterStatusView($data, ($data['result'] ?? '') === 'running' && liteUpdaterRunning(), time());
}

// vX.Y.Z tags sorted by version, highest first (like `sort -V -r`), so
// v1.10.0 > v1.9.0 and v1.2.20 > v1.2.9 regardless of the API order.
function sortReleaseTags(array $names): array {
    $versions = [];
    foreach ($names as $name) {
        if (preg_match('/\Av(\d{1,4}\.\d{1,4}\.\d{1,4})\z/', (string)$name, $m)) $versions[$m[1]] = true;
    }
    $versions = array_keys($versions);
    usort($versions, static fn($a, $b) => version_compare($b, $a));
    return $versions;
}

// Highest vX.Y.Z tag on GitHub, cached for 10 minutes in data/. Whether that
// tag is properly signed is decided by the updater, not here. A cache entry
// older than 10 minutes (or dated in the future) is fetched again; a failed
// or invalid answer (rate limit, error object) is never cached.
function latestReleaseTag(): ?string {
    $cache = dirname(__DIR__) . '/data/release-tags.json';
    $now = time();
    $cached = @json_decode((string)@file_get_contents($cache), true);
    $cachedTime = is_array($cached) ? (int)($cached['time'] ?? 0) : 0;
    $cachedTags = is_array($cached) && is_array($cached['tags'] ?? null) ? sortReleaseTags(array_map(static fn($v) => 'v' . $v, $cached['tags'])) : [];
    if ($cachedTags && $cachedTime > $now - 600 && $cachedTime <= $now + 60) {
        return $cachedTags[0];
    }
    $ctx = stream_context_create(['http' => [
        'timeout' => 5,
        'header' => "User-Agent: FloppyOps-Lite\r\nAccept: application/vnd.github+json\r\n",
    ]]);
    $raw = @file_get_contents('https://api.github.com/repos/floppy007/floppyops-lite/tags?per_page=100', false, $ctx);
    $list = $raw ? json_decode($raw, true) : null;
    $names = [];
    if (is_array($list) && array_is_list($list)) {
        foreach ($list as $tag) {
            if (is_array($tag) && isset($tag['name'])) $names[] = (string)$tag['name'];
        }
    }
    $tags = sortReleaseTags($names);
    if (!$tags) {
        // Network error or API error object: keep the old cache, don't refresh its time.
        return $cachedTags[0] ?? null;
    }
    $tmp = $cache . '.tmp';
    if (@file_put_contents($tmp, json_encode(['time' => $now, 'latest' => $tags[0], 'tags' => array_slice($tags, 0, 20)])) !== false) {
        @rename($tmp, $cache);
    }
    return $tags[0];
}

function getAptCodename(): string {
    $codename = trim(shell_exec('lsb_release -cs 2>/dev/null') ?? '');
    if ($codename !== '') {
        return $codename;
    }

    $osRelease = @file_get_contents('/etc/os-release') ?: '';
    if (preg_match('/^VERSION_CODENAME=(.+)$/m', $osRelease, $m)) {
        return trim($m[1], "\"' \t");
    }

    return 'bookworm';
}

// Repository files are written by the root helper; it builds the content
// itself from the component/codename (or toggles an existing file).
function aptRepoHelper(string $verb, array $args): array {
    $r = runRootHelper($verb, $args);
    if (!$r['ok']) {
        return ['ok' => false, 'error' => 'Repository-Datei konnte nicht geschrieben werden', 'output' => rootHelperText($r)];
    }
    return ['ok' => true, 'output' => ''];
}

function aptUpdateResult(): array {
    $r = runRootHelper('apt-update', ['quiet']);
    return ['ok' => $r['ok'], 'output' => rootHelperText($r)];
}

function getAptUpgradePaths(): array {
    // Private directory under data/ (0700, www-data) instead of fixed names in
    // the shared /tmp, where another local user could pre-create or symlink the
    // script that gets executed.
    $dir = dirname(__DIR__) . '/data/apt-upgrade';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (!is_dir($dir) || !is_writable($dir)) $dir = '/tmp';
    $prefix = $dir === '/tmp' ? '/tmp/floppyops-lite-apt-upgrade' : $dir . '/apt-upgrade';
    return [
        'state' => $prefix . '-state.json',
        'log' => $prefix . '.log',
        'script' => $prefix . '.sh',
    ];
}

function readAptUpgradeState(): array {
    $paths = getAptUpgradePaths();
    $state = ['running' => false, 'ok' => null, 'finished' => false, 'output' => '', 'autoremove' => ''];
    if (is_file($paths['state'])) {
        $data = json_decode((string)file_get_contents($paths['state']), true);
        if (is_array($data)) {
            $state = array_merge($state, $data);
        }
    }
    if (is_file($paths['log'])) {
        $state['log'] = trim((string)shell_exec('tail -n 120 ' . escapeshellarg($paths['log']) . ' 2>/dev/null'));
    } else {
        $state['log'] = '';
    }
    return $state;
}

function handleUpdatesAPI(string $action): bool {
    // GET: Versionsvergleich lokal vs. GitHub
    if ($action === 'update-check') {
        $localVersion = APP_VERSION;
        $remoteVersion = latestReleaseTag() ?? $localVersion;
        echo json_encode([
            'ok' => true,
            'local_version' => $localVersion,
            'remote_version' => $remoteVersion,
            'update_available' => version_compare($remoteVersion, $localVersion, '>'),
            'signed_updates' => is_file(LITE_UPDATER),
            'install_dir' => dirname(__DIR__),
            'last' => readUpdaterStatus(),
        ]);
        return true;
    }

    // POST: Update auf den neuesten signierten Release (root-Updater über sudo)
    if ($action === 'update-pull' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if (!is_file(LITE_UPDATER)) {
            echo json_encode(['ok' => false, 'output' => liteUpdaterMissingHint()]);
            return true;
        }
        $cmd = buildSudoCommand([LITE_UPDATER, '--panel']);
        if ($cmd === null) {
            echo json_encode(['ok' => false, 'output' => 'sudo fehlt']);
            return true;
        }
        $res = runLiteUpdateCommand($cmd);
        echo json_encode(['ok' => $res['ok'], 'output' => $res['output'], 'last' => readUpdaterStatus()]);
        return true;
    }

    // GET: state of the updater run started by update-pull (runs in the background)
    if ($action === 'update-pull-status') {
        echo json_encode(['ok' => true, 'last' => readUpdaterStatus(), 'running' => liteUpdaterRunning()]);
        return true;
    }

    // GET: PVE Repository-Status (Enterprise/No-Sub, Subscription)
    if ($action === 'repo-check') {
        $codename = getAptCodename();
        $isTrixie = ($codename === 'trixie');
        $hasEnterprise = false;
        $hasNoSub = false;

        // Scan ALL repo files for PVE enterprise/no-subscription
        // DEB822 .sources: "Enabled: no" = disabled, no Enabled field = active
        foreach (glob('/etc/apt/sources.list.d/*.sources') as $f) {
            $c = file_get_contents($f);
            $enabled = !preg_match('/^Enabled:\s*no/mi', $c);
            if ($enabled && str_contains($c, 'pve-enterprise')) $hasEnterprise = true;
            if ($enabled && str_contains($c, 'pve-no-subscription')) $hasNoSub = true;
        }
        // .list files (PVE 8 style, but can exist on PVE 9 too)
        foreach (glob('/etc/apt/sources.list.d/*.list') as $f) {
            $c = file_get_contents($f);
            if (preg_match('/^[^#]*pve-enterprise/m', $c)) $hasEnterprise = true;
            if (preg_match('/^[^#]*pve-no-subscription/m', $c)) $hasNoSub = true;
        }

        $subStatus = trim(shell_exec('pvesubscription get 2>/dev/null | grep -i status') ?? '');
        $hasSubscription = str_contains(strtolower($subStatus), 'active');

        // List all repos in sources.list.d
        $repos = [];
        foreach (glob('/etc/apt/sources.list.d/*.list') as $f) {
            $lines = file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $active = !str_starts_with(trim($line), '#');
                $clean = ltrim($line, '# ');
                if (preg_match('/^deb\s+(\S+)\s+(\S+)\s+(.+)/', $clean, $m)) {
                    $repos[] = ['file' => basename($f), 'url' => $m[1], 'suite' => $m[2], 'components' => trim($m[3]), 'active' => $active, 'format' => 'list'];
                }
            }
        }
        foreach (glob('/etc/apt/sources.list.d/*.sources') as $f) {
            $c = file_get_contents($f);
            $enabled = !preg_match('/^Enabled:\s*no/mi', $c);
            $uri = ''; $suite = ''; $comp = '';
            if (preg_match('/^URIs?:\s*(.+)/mi', $c, $m)) $uri = trim($m[1]);
            if (preg_match('/^Suites?:\s*(.+)/mi', $c, $m)) $suite = trim($m[1]);
            if (preg_match('/^Components?:\s*(.+)/mi', $c, $m)) $comp = trim($m[1]);
            if ($uri) $repos[] = ['file' => basename($f), 'url' => $uri, 'suite' => $suite, 'components' => $comp, 'active' => $enabled, 'format' => 'deb822'];
        }

        // Standard PVE repos — always show, even if file doesn't exist
        $standardRepos = [
            ['id' => 'pve-enterprise', 'label' => 'Enterprise', 'components' => 'pve-enterprise', 'desc' => 'Stabile Updates (Subscription nötig)'],
            ['id' => 'pve-no-subscription', 'label' => 'No-Subscription', 'components' => 'pve-no-subscription', 'desc' => 'Community-Updates (kostenlos)'],
        ];
        $pveRepos = [];
        foreach ($standardRepos as $sr) {
            // Find all matching repos, prefer active one
            $matches = [];
            foreach ($repos as &$r) {
                if (str_contains($r['components'], $sr['components'])) {
                    $r['_standard'] = $sr['id'];
                    $r['_label'] = $sr['label'];
                    $r['_desc'] = $sr['desc'];
                    $matches[] = $r;
                }
            }
            unset($r);
            $found = !empty($matches);
            if ($found) {
                // Prefer active repo, then official URL
                usort($matches, function($a, $b) {
                    if ($a['active'] !== $b['active']) return $b['active'] ? 1 : -1;
                    $aOfficial = str_contains($a['url'], 'download.proxmox.com');
                    $bOfficial = str_contains($b['url'], 'download.proxmox.com');
                    return $bOfficial - $aOfficial;
                });
                $pveRepos[] = $matches[0];
            }
            if (!$found) {
                $pveRepos[] = [
                    'file' => null, 'url' => 'http://download.proxmox.com/debian/pve',
                    'suite' => $codename, 'components' => $sr['components'],
                    'active' => false, 'format' => $isTrixie ? 'deb822' : 'list',
                    '_standard' => $sr['id'], '_label' => $sr['label'], '_desc' => $sr['desc'],
                    '_missing' => true,
                ];
            }
        }
        // Other repos (non-PVE)
        $otherRepos = array_filter($repos, fn($r) => !isset($r['_standard']));

        echo json_encode([
            'ok' => true,
            'enterprise_active' => $hasEnterprise,
            'no_sub_active' => $hasNoSub,
            'has_subscription' => $hasSubscription,
            'warning' => $hasEnterprise && !$hasSubscription,
            'codename' => $codename,
            'format' => $isTrixie ? 'deb822' : 'list',
            'pve_repos' => array_values($pveRepos),
            'other_repos' => array_values($otherRepos),
        ]);
        return true;
    }

    // POST: Repository aktivieren/deaktivieren
    if ($action === 'repo-toggle' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $file = trim($_POST['file'] ?? '');
        $component = trim($_POST['component'] ?? ''); // for creating new repos
        $enable = ($_POST['enable'] ?? '') === '1';
        $codename = getAptCodename();
        $isTrixie = ($codename === 'trixie');
        $output = [];

        // Create new repo if file doesn't exist
        if (!$file && $component && $enable) {
            $file = 'pve-' . str_replace('pve-', '', $component) . ($isTrixie ? '.sources' : '.list');
            $write = aptRepoHelper('apt-repo-create', [$component, $codename]);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
                return true;
            }
            $output[] = 'Erstellt: ' . $file;
        } elseif ($file && preg_match('/^[a-zA-Z0-9._-]+$/', $file)) {
            $path = '/etc/apt/sources.list.d/' . $file;
            if (file_exists($path)) {
                $write = aptRepoHelper('apt-repo-toggle', [$file, $enable ? 'on' : 'off']);
                if (!$write['ok']) {
                    echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
                    return true;
                }
                $output[] = ($enable ? 'Aktiviert' : 'Deaktiviert') . ': ' . $file;
            }
        }

        $update = aptUpdateResult();
        if (!$update['ok']) {
            echo json_encode(['ok' => false, 'error' => 'apt update fehlgeschlagen', 'output' => $update['output']]);
            return true;
        }
        $output[] = 'apt update ausgeführt';
        echo json_encode(['ok' => true, 'output' => implode("\n", $output)]);
        return true;
    }

    // POST: No-Subscription Repository hinzufuegen
    if ($action === 'repo-add-nosub' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $codename = getAptCodename();
        $isTrixie = ($codename === 'trixie');
        $output = [];

        foreach (glob('/etc/apt/sources.list.d/*.sources') as $path) {
            $content = @file_get_contents($path) ?: '';
            if (!str_contains($content, 'pve-enterprise')) {
                continue;
            }
            $write = aptRepoHelper('apt-repo-toggle', [basename($path), 'off']);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
                return true;
            }
            $output[] = 'Deaktiviert: ' . basename($path);
        }
        foreach (glob('/etc/apt/sources.list.d/*.list') as $path) {
            $content = @file_get_contents($path) ?: '';
            if (!preg_match('/^[^#]*pve-enterprise/m', $content)) {
                continue;
            }
            $write = aptRepoHelper('apt-repo-toggle', [basename($path), 'off']);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
                return true;
            }
            $output[] = 'Deaktiviert: ' . basename($path);
        }

        foreach (glob('/etc/apt/sources.list.d/*.sources') as $path) {
            $content = @file_get_contents($path) ?: '';
            if (!str_contains($content, 'enterprise.proxmox.com/debian/ceph-')) {
                continue;
            }
            $write = aptRepoHelper('apt-repo-ceph-nosub', [basename($path), $codename]);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
                return true;
            }
            $output[] = 'Aktiviert: ' . basename($path) . ' (Ceph Community)';
        }

        $target = $isTrixie ? 'proxmox.sources' : 'pve-no-subscription.list';
        $write = aptRepoHelper('apt-repo-nosub', [$codename]);
        if (!$write['ok']) {
            echo json_encode(['ok' => false, 'error' => $write['error'], 'output' => $write['output'] ?? '']);
            return true;
        }
        $output[] = 'Aktiviert: ' . $target;

        $update = aptUpdateResult();
        if (!$update['ok']) {
            echo json_encode(['ok' => false, 'error' => 'apt update fehlgeschlagen', 'output' => $update['output']]);
            return true;
        }
        $output[] = 'apt update ausgeführt';
        echo json_encode(['ok' => true, 'output' => implode("\n", $output)]);
        return true;
    }

    // GET: Verfuegbare apt-Updates auflisten
    if ($action === 'apt-check') {
        $updates = [];
        $raw = shell_exec('apt list --upgradable 2>/dev/null') ?? '';
        foreach (explode("\n", trim($raw)) as $line) {
            if (str_contains($line, 'Listing') || empty(trim($line))) continue;
            if (preg_match('/^(\S+)\/\S+\s+(\S+)\s+\S+\s+\[upgradable from: (\S+)\]/', $line, $m)) {
                $updates[] = ['name' => $m[1], 'new' => $m[2], 'old' => $m[3]];
            }
        }
        $lastCheck = trim(shell_exec('stat -c %Y /var/cache/apt/pkgcache.bin 2>/dev/null') ?? '0');
        $rebootRequired = file_exists('/var/run/reboot-required');
        $rebootPackages = [];
        if ($rebootRequired && is_readable('/var/run/reboot-required.pkgs')) {
            $rebootPackages = array_values(array_filter(array_map('trim', file('/var/run/reboot-required.pkgs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])));
        }
        echo json_encode([
            'ok' => true,
            'updates' => $updates,
            'count' => count($updates),
            'last_check' => (int)$lastCheck,
            'reboot_required' => $rebootRequired,
            'reboot_packages' => $rebootPackages,
        ]);
        return true;
    }

    // POST: apt-get update ausfuehren
    if ($action === 'apt-refresh' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $out = rootHelperText(runRootHelper('apt-update'));
        $ok = str_contains($out, 'Reading package lists') || str_contains($out, 'Paketlisten werden gelesen');
        echo json_encode(['ok' => $ok, 'output' => trim(substr($out, -500))]);
        return true;
    }

    // POST: apt dist-upgrade + autoremove ausfuehren
    if ($action === 'apt-upgrade' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $paths = getAptUpgradePaths();
        $current = readAptUpgradeState();
        if (!empty($current['running'])) {
            echo json_encode(['ok' => true, 'started' => false, 'running' => true, 'output' => 'Update laeuft bereits']);
            return true;
        }

        $upgradeCmd = rootHelperShellCommand('apt-dist-upgrade');
        $autoremoveCmd = rootHelperShellCommand('apt-autoremove');
        if ($upgradeCmd === null || $autoremoveCmd === null) {
            echo json_encode(['ok' => false, 'error' => 'apt-get konnte nicht gestartet werden']);
            return true;
        }
        $upgradeCmd .= ' >> ' . escapeshellarg($paths['log']) . ' 2>&1';
        $autoremoveCmd .= ' >> ' . escapeshellarg($paths['log']) . ' 2>&1';

        @unlink($paths['log']);
        file_put_contents($paths['state'], json_encode([
            'running' => true,
            'finished' => false,
            'ok' => null,
            'output' => 'Update gestartet',
            'autoremove' => '',
            'started_at' => time(),
        ], JSON_UNESCAPED_SLASHES));

        $script = <<<SH
#!/bin/sh
STATE_FILE={$paths['state']}
LOG_FILE={$paths['log']}
{
  echo "== apt-get dist-upgrade =="
  {$upgradeCmd}
  UPGRADE_RC=\$?
  echo
  echo "== apt-get autoremove =="
  {$autoremoveCmd}
  AUTOREMOVE_RC=\$?
  php -r '
\$upgradeRc = (int)(\$argv[1] ?? 1);
\$autoremoveRc = (int)(\$argv[2] ?? 1);
\$logFile = \$argv[3] ?? "";
\$stateFile = \$argv[4] ?? "";
\$output = trim((string)@shell_exec("tail -n 80 " . escapeshellarg(\$logFile) . " 2>/dev/null"));
\$state = [
  "running" => false,
  "finished" => true,
  "ok" => (\$upgradeRc === 0),
  "output" => \$output,
  "autoremove" => (\$autoremoveRc === 0 ? "done" : "failed"),
  "finished_at" => time(),
];
file_put_contents(\$stateFile, json_encode(\$state, JSON_UNESCAPED_SLASHES));
' "\$UPGRADE_RC" "\$AUTOREMOVE_RC" "\$LOG_FILE" "\$STATE_FILE"
} >/dev/null 2>&1
SH;
        @unlink($paths['script']);
        file_put_contents($paths['script'], $script . "\n");
        @chmod($paths['script'], 0700);
        shell_exec('nohup /bin/sh ' . escapeshellarg($paths['script']) . ' >/dev/null 2>&1 &');

        echo json_encode(['ok' => true, 'started' => true, 'running' => true, 'output' => 'Update gestartet']);
        return true;
    }

    if ($action === 'apt-upgrade-status') {
        $state = readAptUpgradeState();
        echo json_encode(array_merge(['ok' => true], $state));
        return true;
    }

    // POST: App Auto-Update Cron konfigurieren
    if ($action === 'app-auto-update-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $enabled = ($_POST['enabled'] ?? '') === '1';
        $day = (int)($_POST['day'] ?? 0);
        $hour = max(0, min(23, (int)($_POST['hour'] ?? 4)));
        // The helper writes /etc/cron.d/floppyops-lite-app-update with a fixed
        // line ("0 H * * D root /usr/local/sbin/floppyops-lite-update --cron")
        // and removes the old cron.daily file.
        if ($enabled) {
            if (!is_file(LITE_UPDATER)) {
                echo json_encode(['ok' => false, 'error' => liteUpdaterMissingHint()]);
                return true;
            }
            $write = runRootHelper('cron-set', ['app', $hour, $day]);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => 'Datei konnte nicht geschrieben werden: /etc/cron.d/floppyops-lite-app-update', 'output' => rootHelperText($write)]);
                return true;
            }
        } else {
            runRootHelper('cron-remove', ['app']);
        }
        echo json_encode(['ok' => true, 'enabled' => $enabled, 'day' => $day, 'hour' => $hour]);
        return true;
    }

    // GET: App Auto-Update Cron-Status lesen
    if ($action === 'app-auto-update-status') {
        $cronFile = '/etc/cron.d/floppyops-lite-app-update';
        $oldCron = '/etc/cron.daily/floppyops-lite-app-update';
        $enabled = file_exists($cronFile) || file_exists($oldCron);
        $day = 0; $hour = 4;
        if (file_exists($cronFile)) {
            $c = file_get_contents($cronFile);
            if (preg_match('/^0\s+(\d+)\s+\*\s+\*\s+(\S+)/m', $c, $m)) {
                $hour = (int)$m[1]; $day = $m[2] === '*' ? 0 : (int)$m[2];
            }
        }
        echo json_encode(['ok' => true, 'enabled' => $enabled, 'day' => $day, 'hour' => $hour]);
        return true;
    }

    // POST: System Auto-Update Cron konfigurieren
    if ($action === 'auto-update-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $enabled = ($_POST['enabled'] ?? '') === '1';
        $day = (int)($_POST['day'] ?? 0); // 0=daily, 1-7=Mon-Sun
        $hour = max(0, min(23, (int)($_POST['hour'] ?? 3)));
        // Fixed apt line in the helper; it also removes the old cron.daily file.
        if ($enabled) {
            $write = runRootHelper('cron-set', ['system', $hour, $day]);
            if (!$write['ok']) {
                echo json_encode(['ok' => false, 'error' => 'Datei konnte nicht geschrieben werden: /etc/cron.d/floppyops-lite-update', 'output' => rootHelperText($write)]);
                return true;
            }
        } else {
            runRootHelper('cron-remove', ['system']);
        }
        echo json_encode(['ok' => true, 'enabled' => $enabled, 'day' => $day, 'hour' => $hour]);
        return true;
    }

    // GET: System Auto-Update Cron-Status lesen
    if ($action === 'auto-update-status') {
        $cronFile = '/etc/cron.d/floppyops-lite-update';
        $oldCron = '/etc/cron.daily/floppyops-lite-update';
        $enabled = file_exists($cronFile) || file_exists($oldCron);
        $day = 0; $hour = 3;
        if (file_exists($cronFile)) {
            $c = file_get_contents($cronFile);
            if (preg_match('/^0\s+(\d+)\s+\*\s+\*\s+(\S+)/m', $c, $m)) {
                $hour = (int)$m[1];
                $day = $m[2] === '*' ? 0 : (int)$m[2];
            }
        }
        $tz = trim(shell_exec('timedatectl show --property=Timezone --value 2>/dev/null') ?? '') ?: (trim(file_get_contents('/etc/timezone') ?? '') ?: 'UTC');
        echo json_encode(['ok' => true, 'enabled' => $enabled, 'day' => $day, 'hour' => $hour, 'timezone' => $tz]);
        return true;
    }

    return false;
}
