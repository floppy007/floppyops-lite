<?php
/**
 * FloppyOps Lite — API: Fail2ban
 *
 * Fail2ban Jails, Logs, Config — Jails anzeigen, Ban-Log lesen,
 * Konfiguration bearbeiten, Filter auflisten, IPs entbannen.
 *
 * Endpoints: f2b-jails, f2b-log, f2b-config, f2b-save, f2b-filters, f2b-unban
 */

/**
 * Verwaltet alle Fail2ban-Operationen: Jails anzeigen, Logs lesen,
 * Config bearbeiten, Filter auflisten, IPs entbannen.
 *
 * Endpoints: f2b-jails, f2b-log, f2b-config, f2b-save, f2b-filters, f2b-unban
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function handleFail2banAPI(string $action): bool {
    $fail2banClient = findExecutable(['/usr/bin/fail2ban-client', '/bin/fail2ban-client']);
    $systemctl = findExecutable(['/usr/bin/systemctl', '/bin/systemctl']);

    // GET: Alle Fail2ban Jails mit Ban-Statistiken
    if ($action === 'f2b-jails') {
        if ($fail2banClient === null) {
            echo json_encode([]);
            return true;
        }

        $status = runRootHelper('f2b-status');
        if (!$status['ok']) { // stopped or not readable is not the same as "no jails"
            echo json_encode(['ok' => false, 'error' => 'Fail2ban antwortet nicht', 'output' => rootHelperText($status)]);
            return true;
        }
        $raw = $status['out'];
        preg_match('/Jail list:\s*(.*)$/m', $raw, $m);
        $names = array_filter(array_map('trim', explode(',', $m[1] ?? '')));
        $jails = [];
        foreach ($names as $name) {
            $st = preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $name) ? runRootHelper('f2b-status', [$name])['out'] : '';
            preg_match('/Currently failed:\s*(\d+)/', $st, $cf);
            preg_match('/Total failed:\s*(\d+)/', $st, $tf);
            preg_match('/Currently banned:\s*(\d+)/', $st, $cb);
            preg_match('/Total banned:\s*(\d+)/', $st, $tb);
            preg_match('/Banned IP list:\s*(.*)$/m', $st, $bl);
            $bannedIPs = array_filter(array_map('trim', explode(' ', $bl[1] ?? '')));
            $jails[] = [
                'name' => $name,
                'failed_current' => (int)($cf[1] ?? 0),
                'failed_total' => (int)($tf[1] ?? 0),
                'banned_current' => (int)($cb[1] ?? 0),
                'banned_total' => (int)($tb[1] ?? 0),
                'banned_ips' => array_values($bannedIPs),
            ];
        }
        echo json_encode($jails);
        return true;
    }

    // GET: Letzte 80 Zeilen aus dem Fail2ban Ban-Log
    if ($action === 'f2b-log') {
        $log = F2B_LOG;
        $lines = [];
        if (file_exists($log) && is_readable($log)) {
            $lines = array_slice(file($log, FILE_IGNORE_NEW_LINES), -80);
            $lines = array_reverse($lines);
        } else {
            // The helper reads only /var/log/fail2ban.log (last 80 lines).
            $raw = runRootHelper('f2b-log')['out'];
            $lines = array_reverse(array_filter(explode("\n", $raw)));
        }
        echo json_encode($lines);
        return true;
    }

    // GET: Fail2ban-Konfigurationsdatei lesen (jail.local oder Filter)
    if ($action === 'f2b-config') {
        $file = $_GET['file'] ?? 'jail.local';
        $allowed = ['jail.local', 'jail.conf'];
        // Also allow filter files
        if (preg_match('/^filter\.d\/[\w-]+\.conf$/', $file)) {
            $allowed[] = $file;
        }
        if (!in_array($file, $allowed)) {
            echo json_encode(['ok' => false, 'error' => 'Datei nicht erlaubt']);
            return true;
        }
        $path = "/etc/fail2ban/$file";
        if (!file_exists($path)) {
            // jail.local does not exist on a fresh install; open an empty editor.
            if ($file === 'jail.local' && is_dir('/etc/fail2ban')) {
                echo json_encode(['ok' => true, 'content' => '', 'file' => $file, 'exists' => false]);
                return true;
            }
            echo json_encode(['ok' => false, 'error' => 'Datei nicht gefunden']);
            return true;
        }
        echo json_encode(['ok' => true, 'content' => file_get_contents($path), 'file' => $file]);
        return true;
    }

    // POST: jail.local speichern und Fail2ban neu laden
    // The root helper (f2b-write) checks every line against an allowlist of
    // jail settings, keeps a backup, runs `fail2ban-client -t` and `reload`
    // and restores the old file if either fails. Filter files are not
    // written from the panel (the UI only edits jail.local).
    if ($action === 'f2b-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if ($fail2banClient === null) {
            echo json_encode(['ok' => false, 'error' => 'Fail2ban ist nicht installiert']);
            return true;
        }

        $file = $_POST['file'] ?? '';
        $content = (string)($_POST['content'] ?? '');
        if ($file !== 'jail.local') {
            echo json_encode(['ok' => false, 'error' => 'Nur jail.local kann im Panel gespeichert werden']);
            return true;
        }
        $r = runRootHelper('f2b-write', [], $content === '' ? "\n" : $content);
        $res = rootHelperJson($r);
        if (!$r['ok'] || !$res || empty($res['ok'])) {
            $error = $res['error'] ?? (preg_replace('/^root-helper:\s*/', '', trim($r['err'])) ?: 'jail.local konnte nicht gespeichert werden');
            echo json_encode(['ok' => false, 'error' => $error, 'output' => (string)($res['output'] ?? rootHelperText($r))]);
            return true;
        }
        $active = $systemctl !== null
            ? trim(shell_exec(buildShellCommand([$systemctl, 'is-active', 'fail2ban'], '2>/dev/null')) ?? '')
            : '';
        echo json_encode([
            'ok' => true,
            'status' => $active,
            'reloaded' => !empty($res['reloaded']),
            'backup' => $res['backup'] ?? null,
            'output' => (string)($res['output'] ?? ''),
        ]);
        return true;
    }

    // GET: Verfuegbare Filter-Dateien auflisten
    if ($action === 'f2b-filters') {
        $files = glob('/etc/fail2ban/filter.d/*.conf');
        $filters = array_map(fn($f) => 'filter.d/' . basename($f), $files ?: []);
        sort($filters);
        echo json_encode($filters);
        return true;
    }

    // POST: IP aus einem Jail entbannen
    if ($action === 'f2b-unban' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if ($fail2banClient === null) {
            echo json_encode(['ok' => false, 'error' => 'Fail2ban ist nicht installiert']);
            return true;
        }

        $jail = $_POST['jail'] ?? '';
        $ip = $_POST['ip'] ?? '';
        if (!preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}\z/', $jail) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Parameter']);
            return true;
        }
        $r = runRootHelper('f2b-unban', [$jail, $ip]);
        $out = rootHelperText($r);
        echo json_encode($r['ok'] ? ['ok' => true, 'output' => $out] : ['ok' => false, 'error' => $out !== '' ? $out : 'Entsperren fehlgeschlagen']);
        return true;
    }

    return false;
}
