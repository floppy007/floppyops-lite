<?php
/**
 * FloppyOps Lite — API: Nginx Reverse Proxy
 *
 * Nginx Reverse Proxy, Sites, SSL, System-Checks — Sites auflisten,
 * erstellen, bearbeiten, loeschen, SSL erneuern, Config testen,
 * System-Checks (IP-Forwarding, NAT, Bridges) und Fixes.
 *
 * Endpoints: nginx-checks, nginx-fix, nginx-sites, nginx-add, nginx-update, nginx-save, nginx-delete, nginx-renew, ssl-health, ssl-fix-ipv6only, nginx-reload
 */

/**
 * Nginx Reverse Proxy Verwaltung: Sites auflisten, erstellen, bearbeiten,
 * loeschen, SSL erneuern, Config testen, System-Checks und Fixes.
 *
 * Endpoints: nginx-checks, nginx-fix, nginx-sites, nginx-add, nginx-save, nginx-delete, nginx-renew, ssl-health, ssl-fix-ipv6only, nginx-reload
 *
 * @param string $action Der API-Action-Name
 * @return bool true wenn behandelt
 */
function nginxSystemReadFile(string $path): array {
    $content = @file_get_contents($path);
    if ($content !== false) {
        return ['ok' => true, 'content' => $content];
    }

    $content = shell_exec('sudo cat ' . escapeshellarg($path) . ' 2>/dev/null');
    if ($content !== null && $content !== '') {
        return ['ok' => true, 'content' => $content];
    }

    return ['ok' => false, 'error' => "Konnte Datei nicht lesen: {$path}"];
}

function nginxSystemDiff(string $oldContent, string $newContent, string $label = 'change'): string {
    $oldFile = tempnam(sys_get_temp_dir(), 'ngx_old_');
    $newFile = tempnam(sys_get_temp_dir(), 'ngx_new_');
    if (!$oldFile || !$newFile) return '';

    file_put_contents($oldFile, $oldContent);
    file_put_contents($newFile, $newContent);
    $diff = shell_exec(
        'diff -u --label ' . escapeshellarg($label . ':before') .
        ' --label ' . escapeshellarg($label . ':after') . ' ' .
        escapeshellarg($oldFile) . ' ' . escapeshellarg($newFile) . ' 2>/dev/null'
    ) ?? '';
    @unlink($oldFile);
    @unlink($newFile);
    return trim($diff);
}

function nginxSystemWriteFile(string $path, string $newContent, bool $dryRun = false): array {
    $read = nginxSystemReadFile($path);
    if (!$read['ok']) return $read;

    $oldContent = $read['content'];
    $diff = nginxSystemDiff($oldContent, $newContent, $path);
    $changed = $oldContent !== $newContent;

    if (!$changed) {
        return ['ok' => true, 'changed' => false, 'dry_run' => $dryRun, 'backup' => null, 'diff' => $diff];
    }

    if ($dryRun) {
        return ['ok' => true, 'changed' => true, 'dry_run' => true, 'backup' => null, 'diff' => $diff];
    }

    $tmpFile = tempnam(sys_get_temp_dir(), 'ngx_write_');
    if (!$tmpFile) {
        return ['ok' => false, 'error' => "Konnte Temp-Datei fuer {$path} nicht anlegen"];
    }

    file_put_contents($tmpFile, $newContent);
    $backupPath = $path . '.bak-' . date('Ymd-His');
    $cmd = 'sudo cp ' . escapeshellarg($path) . ' ' . escapeshellarg($backupPath) .
        ' && sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($path);
    $output = shell_exec($cmd . ' 2>&1') ?? '';
    @unlink($tmpFile);

    if (!file_exists($backupPath)) {
        return ['ok' => false, 'error' => "Backup fuer {$path} konnte nicht erstellt werden", 'details' => trim($output)];
    }

    $verify = nginxSystemReadFile($path);
    if (!$verify['ok']) return $verify;
    if ($verify['content'] !== $newContent) {
        return ['ok' => false, 'error' => "Datei {$path} wurde nicht korrekt geschrieben", 'details' => trim($output), 'backup' => $backupPath, 'diff' => $diff];
    }

    return ['ok' => true, 'changed' => true, 'dry_run' => false, 'backup' => $backupPath, 'diff' => $diff, 'details' => trim($output)];
}

function nginxSystemRun(?string $cmd, string $label): array {
    if ($cmd === null || $cmd === '') {
        return [
            'ok' => false,
            'label' => $label,
            'command' => '',
            'output' => 'Befehl nicht verfuegbar',
        ];
    }

    $output = shell_exec($cmd . ' 2>&1');
    return [
        'ok' => is_string($output),
        'label' => $label,
        'command' => $cmd,
        'output' => trim((string)$output),
    ];
}

function nginxUpsertSetting(string $content, string $key, string $value): string {
    $line = $key . '=' . $value;
    if (preg_match('/^\s*#?\s*' . preg_quote($key, '/') . '\s*=.*$/m', $content)) {
        return preg_replace('/^\s*#?\s*' . preg_quote($key, '/') . '\s*=.*$/m', $line, $content, 1);
    }

    $trimmed = rtrim($content);
    return ($trimmed === '' ? '' : $trimmed . "\n") . $line . "\n";
}

// Interface-/Bridge-Namen landen in /etc/network/interfaces; ein Newline
// würde dort eine `post-up`-Zeile einschmuggeln, die ifupdown als root
// ausführt. Anker \A…\z, damit ein abschließendes "\n" nicht durchrutscht.
function nginxValidIfaceName(string $name): bool {
    return preg_match('/\A[a-zA-Z0-9_.-]{1,15}\z/', $name) === 1;
}

function nginxEnsureNatBridgeRules(string $content, string $bridge, string $subnet, string $iface): array {
    if (!nginxValidIfaceName($bridge) || !nginxValidIfaceName($iface)
        || !preg_match('#\A\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}\z#', $subnet)) {
        return ['ok' => false, 'error' => 'Subnet/Interface/Bridge ungueltig'];
    }
    $postUp = "\tpost-up iptables -t nat -A POSTROUTING -s {$subnet} -o {$iface} -j MASQUERADE";
    $postDown = "\tpost-down iptables -t nat -D POSTROUTING -s {$subnet} -o {$iface} -j MASQUERADE";

    if (str_contains($content, $postUp) && str_contains($content, $postDown)) {
        return ['ok' => true, 'content' => $content];
    }

    $pattern = "/(iface " . preg_quote($bridge, '/') . " inet static.*?)(\\n\\n|\\niface |\\nauto |\\z)/s";
    if (!preg_match($pattern, $content)) {
        return ['ok' => false, 'error' => "Bridge {$bridge} wurde in /etc/network/interfaces nicht gefunden"];
    }

    $updated = preg_replace($pattern, "$1\n{$postUp}\n{$postDown}$2", $content, 1);
    return ['ok' => true, 'content' => $updated];
}

// ── nginx-save: Prüfung roher Site-Configs ──────────────────────────
// nginx-save schreibt frei editierbare Configs, die der nginx-Master als
// ROOT lädt. Direktiven, mit denen sich daraus Root-Rechte oder Datei-
// Lesezugriff machen lassen (Logs als root an beliebige Pfade schreiben,
// beliebige Dateien includen, Module/Skript-Engines laden, Temp-/Cache-
// Verzeichnisse per chown an www-data übergeben), werden abgelehnt.
// Erlaubt bleibt alles, was nginxBuildSiteConfig(), certbot und setup.sh
// selbst erzeugen.

// Zerlegt eine nginx-Config wie ngx_conf_read_token in Direktiven
// (Liste von Token-Listen). Liefert null bei unbalancierten Quotes.
function nginxTokenizeDirectives(string $content): ?array {
    $directives = [];
    $args = [];
    $len = strlen($content);
    $i = 0;
    $unescape = static function (string $tok): string {
        return preg_replace_callback('/\\\\(.)/s', static function ($m) {
            switch ($m[1]) {
                case '"': case "'": case '\\': return $m[1];
                case 't': return "\t";
                case 'r': return "\r";
                case 'n': return "\n";
                default: return $m[0];
            }
        }, $tok) ?? $tok;
    };
    while ($i < $len) {
        $ch = $content[$i];
        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") { $i++; continue; }
        if ($ch === '#') {
            $nl = strpos($content, "\n", $i);
            $i = $nl === false ? $len : $nl + 1;
            continue;
        }
        if ($ch === ';' || $ch === '{' || $ch === '}') {
            if ($args) { $directives[] = $args; $args = []; }
            $i++;
            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $quote = $ch;
            $tok = '';
            $i++;
            $closed = false;
            while ($i < $len) {
                $c = $content[$i];
                if ($c === '\\' && $i + 1 < $len) { $tok .= $c . $content[$i + 1]; $i += 2; continue; }
                if ($c === $quote) { $closed = true; $i++; break; }
                $tok .= $c;
                $i++;
            }
            if (!$closed) return null;
            $args[] = $unescape($tok);
            continue;
        }
        $tok = '';
        while ($i < $len) {
            $c = $content[$i];
            if ($c === '\\' && $i + 1 < $len) { $tok .= $c . $content[$i + 1]; $i += 2; continue; }
            if ($c === '$' && $i + 1 < $len && $content[$i + 1] === '{') {
                $end = strpos($content, '}', $i);
                if ($end === false) return null;
                $tok .= substr($content, $i, $end - $i + 1);
                $i = $end + 1;
                continue;
            }
            if (strpbrk($c, " \t\r\n;{}") !== false) break;
            $tok .= $c;
            $i++;
        }
        $args[] = $unescape($tok);
    }
    if ($args) $directives[] = $args;
    return $directives;
}

function nginxIsAllowedInclude(string $target): bool {
    $allowed = [
        '/etc/letsencrypt/options-ssl-nginx.conf',
        'fastcgi_params', '/etc/nginx/fastcgi_params',
        'proxy_params', '/etc/nginx/proxy_params',
        'uwsgi_params', '/etc/nginx/uwsgi_params',
        'scgi_params', '/etc/nginx/scgi_params',
        'mime.types', '/etc/nginx/mime.types',
    ];
    if (in_array($target, $allowed, true)) return true;
    // Snippets (z.B. snippets/fastcgi-php.conf, floppyops-lite-deny.conf):
    // nur einzelne .conf-Dateien direkt in /etc/nginx/snippets, keine Globs.
    return preg_match('#\A(?:/etc/nginx/)?snippets/[A-Za-z0-9_-][A-Za-z0-9._-]*\.conf\z#', $target) === 1
        && !str_contains($target, '..');
}

function nginxIsAllowedLogPath(string $path): bool {
    return preg_match('#\A/var/log/nginx/[A-Za-z0-9_-][A-Za-z0-9._-]*\z#', $path) === 1
        && !str_contains($path, '..');
}

// Liefert null wenn die Config gespeichert werden darf, sonst den Grund.
function nginxValidateSiteConfig(string $content): ?string {
    if (str_contains($content, "\0")) return 'Config enthaelt NUL-Bytes';
    $directives = nginxTokenizeDirectives($content);
    if ($directives === null) return 'Config enthaelt unbalancierte Anfuehrungszeichen';

    $denyExact = ['load_module', 'log_format', 'ssl_engine', 'ssl_conf_command', 'env', 'user',
        'pid', 'lock_file', 'working_directory', 'google_perftools_profiles', 'perl', 'perl_modules',
        'perl_require', 'perl_set'];
    foreach ($directives as $d) {
        $name = strtolower($d[0]);
        $args = array_slice($d, 1);

        if (in_array($name, $denyExact, true)
            || str_contains($name, '_by_lua')
            || str_starts_with($name, 'lua_')
            || str_starts_with($name, 'perl_')
            || str_starts_with($name, 'js_')
            || preg_match('/_(?:temp|cache)_path\z/', $name)) {
            return "Direktive '{$d[0]}' ist im Editor nicht erlaubt";
        }
        if ($name === 'include') {
            if (count($args) !== 1 || !nginxIsAllowedInclude($args[0])) {
                return "include '" . implode(' ', $args) . "' ist nicht erlaubt (nur letsencrypt options-ssl-nginx.conf, *_params und /etc/nginx/snippets/*.conf)";
            }
            continue;
        }
        if ($name === 'access_log' || $name === 'error_log') {
            if (!$args) return "{$d[0]} ohne Ziel ist nicht erlaubt";
            if ($args[0] === 'off' && count($args) === 1) continue;
            if (!nginxIsAllowedLogPath($args[0])) {
                return "{$d[0]} darf nur nach /var/log/nginx/ schreiben (oder off)";
            }
            foreach (array_slice($args, 1) as $k => $extra) {
                if ($name === 'error_log') {
                    if ($k === 0 && in_array($extra, ['debug', 'info', 'notice', 'warn', 'error', 'crit', 'alert', 'emerg'], true)) continue;
                } else {
                    if ($k === 0 && $extra === 'combined') continue;
                    if (preg_match('/\A(?:buffer=\d+[kKmM]?|flush=\d+[smhd]?|gzip(?:=\d)?)\z/', $extra)) continue;
                }
                return "{$d[0]}: Parameter '{$extra}' ist nicht erlaubt";
            }
            continue;
        }
        if (in_array($name, ['ssl_certificate', 'ssl_certificate_key'], true)) {
            foreach ($args as $a) {
                if (stripos($a, 'engine:') === 0 || str_contains($a, '$')) {
                    return "{$d[0]}: nur Dateipfade erlaubt";
                }
            }
        }
    }
    return null;
}

// Gibt nur nginx' eigene Diagnosezeilen aus `nginx -t` zurück, damit über
// die Fehlermeldung kein Inhalt fremder Dateien zurückgespiegelt wird.
function nginxFilterTestOutput(string $out): string {
    $keep = [];
    foreach (preg_split('/\r?\n/', trim($out)) as $line) {
        if (preg_match('/\Anginx: (?:\[(?:emerg|alert|crit|error|warn|notice)\] |configuration file \S+ (?:syntax is ok|test is successful|test failed))/', $line)) {
            $keep[] = strlen($line) > 400 ? substr($line, 0, 400) . '...' : $line;
        }
    }
    return implode("\n", $keep);
}

// Panel-eigener vHost (setup.sh): server-admin / server-admin-ssl bzw. die
// Datei mit `root <Installationsverzeichnis>;` — darf nicht über den Editor
// überschrieben werden, sonst sperrt man sich aus oder hebelt den Schutz aus.
function nginxIsPanelVhost(string $file, string $existingContent): bool {
    if (in_array($file, ['default', 'server-admin', 'server-admin-ssl'], true)) return true;
    if (str_contains($existingContent, 'floppyops-lite-deny.conf')) return true;
    $roots = array_unique(['/var/www/server-admin', rtrim(dirname(__DIR__), '/')]);
    foreach ($roots as $root) {
        if (preg_match('#^\s*root\s+' . preg_quote($root, '#') . '/?\s*;#m', $existingContent)) return true;
    }
    return false;
}

/**
 * Baut die nginx-Site-Config für einen Reverse-Proxy.
 *
 * Unterstützt Haupt-Domains (proxyen aufs Backend) und Alias-Domains
 * (301-Redirect auf die Hauptdomain). Aliase werden ins Zertifikat
 * aufgenommen, damit auch https://alias ohne Warnung umleitet.
 *
 * @param array $o domains[], aliases[], target, ws, forceSsl, maxUpload (int|-1),
 *                 timeout, ssl (Zert vorhanden → 443-Blöcke), stage (Acquisition:
 *                 alle Namen auf :80 proxyen, damit HTTP-01 validieren kann),
 *                 mainDomain (Lineage-/Live-Pfad-Name)
 */
function nginxBuildSiteConfig(array $o): string {
    // Duplikate raus + Aliase, die schon Haupt-Domains sind, entfernen — sonst
    // doppelte/kollidierende server_name-Einträge in der generierten Config.
    $domains   = array_values(array_unique($o['domains']));
    $aliases   = array_values(array_diff(array_unique($o['aliases'] ?? []), $domains));
    $target    = $o['target'];
    $ws        = !empty($o['ws']);
    $forceSsl  = !empty($o['forceSsl']);
    $maxUpload = array_key_exists('maxUpload', $o) ? $o['maxUpload'] : -1;
    $timeout   = (int)($o['timeout'] ?? 0);
    $ssl       = !empty($o['ssl']);
    $stage     = !empty($o['stage']);
    $main      = $o['mainDomain'] ?? $domains[0];

    $serverNames = implode(' ', $domains);
    $aliasNames  = implode(' ', $aliases);

    // options-ssl-nginx.conf existiert nur, wenn certbot-nginx je lief; bei reinen
    // DNS-01-Hosts fehlt sie → dann sichere Inline-Defaults statt include.
    $sslOpts = is_file('/etc/letsencrypt/options-ssl-nginx.conf')
        ? "    include /etc/letsencrypt/options-ssl-nginx.conf;\n"
        : "    ssl_protocols TLSv1.2 TLSv1.3;\n    ssl_prefer_server_ciphers off;\n";
    $sslLines = "    ssl_certificate /etc/letsencrypt/live/$main/fullchain.pem;\n"
              . "    ssl_certificate_key /etc/letsencrypt/live/$main/privkey.pem;\n"
              . $sslOpts;

    $bodySize = '';
    if (is_int($maxUpload) && $maxUpload > 0) $bodySize = "    client_max_body_size {$maxUpload}m;\n";
    elseif ($maxUpload === 0)                 $bodySize = "    client_max_body_size 0;\n";

    $proxy  = "    location / {\n";
    $proxy .= "        proxy_pass $target;\n";
    $proxy .= "        proxy_set_header Host \$host;\n";
    $proxy .= "        proxy_set_header X-Real-IP \$remote_addr;\n";
    $proxy .= "        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;\n";
    $proxy .= "        proxy_set_header X-Forwarded-Proto \$scheme;\n";
    if ($ws) {
        $proxy .= "        proxy_http_version 1.1;\n";
        $proxy .= "        proxy_set_header Upgrade \$http_upgrade;\n";
        $proxy .= "        proxy_set_header Connection \"upgrade\";\n";
    }
    if ($timeout > 0) {
        $proxy .= "        proxy_connect_timeout {$timeout}s;\n";
        $proxy .= "        proxy_send_timeout {$timeout}s;\n";
        $proxy .= "        proxy_read_timeout {$timeout}s;\n";
    }
    $proxy .= "    }\n";

    // Acquisition-Staging: alle Namen (Haupt + Alias) auf :80 proxyen, damit certbot
    // die HTTP-01-Challenge für jeden Namen ausliefern kann. Nur temporär.
    if ($stage) {
        $allNames = trim($serverNames . ' ' . $aliasNames);
        return "server {\n    listen 80;\n    listen [::]:80;\n    server_name $allNames;\n\n$bodySize$proxy}\n";
    }

    if ($ssl) {
        $conf = '';
        if ($forceSsl) {
            $conf .= "server {\n    listen 80;\n    listen [::]:80;\n    server_name $serverNames;\n    return 301 https://\$host\$request_uri;\n}\n\n";
        } else {
            $conf .= "server {\n    listen 80;\n    listen [::]:80;\n    server_name $serverNames;\n\n$bodySize$proxy}\n\n";
        }
        $conf .= "server {\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    server_name $serverNames;\n\n$sslLines\n$bodySize$proxy}\n";
        if (!empty($aliases)) {
            // Alias → 301 auf Hauptdomain, http UND https (Zert deckt Aliase ab).
            $conf .= "\nserver {\n    listen 80;\n    listen [::]:80;\n    listen 443 ssl;\n    listen [::]:443 ssl;\n    http2 on;\n    server_name $aliasNames;\n\n$sslLines\n    return 301 https://$main\$request_uri;\n}\n";
        }
        return $conf;
    }

    // Reines HTTP (kein Zert): Haupt proxyen, Aliase per 301 auf http://Haupt.
    $conf = "server {\n    listen 80;\n    listen [::]:80;\n    server_name $serverNames;\n\n$bodySize$proxy}\n";
    if (!empty($aliases)) {
        $conf .= "\nserver {\n    listen 80;\n    listen [::]:80;\n    server_name $aliasNames;\n    return 301 http://$main\$request_uri;\n}\n";
    }
    return $conf;
}

/**
 * Holt ein Zertifikat via certbot certonly (HTTP-01 über nginx-Plugin ODER
 * DNS-01 über Cloudflare). Liefert [ok, output].
 *
 * @param string   $mainDomain  Lineage-Name (--cert-name) und Live-Pfad
 * @param string[] $certDomains alle abzudeckenden Domains (Haupt + Alias)
 * @param string   $method      'dns' | 'nginx'
 * @param string   $credFile    Pfad zur CF-Credentials-Datei (nur bei dns)
 */
/** Liest die SAN-Liste einer Lineage via `certbot certificates` (www-data-tauglich). */
function nginxCertSans(string $mainDomain): array {
    $cl = []; exec('LC_ALL=C sudo /usr/bin/certbot certificates --cert-name ' . escapeshellarg($mainDomain) . ' 2>/dev/null', $cl);
    foreach ($cl as $line) {
        if (preg_match('/^\s*Domains:\s*(.+)$/', $line, $m)) return preg_split('/\s+/', trim($m[1]));
    }
    return [];
}

/**
 * Deckt die SAN-Liste alle benötigten Domains ab? Wildcard-SANs (*.example.com)
 * decken genau eine Subdomain-Ebene ab (a.example.com, nicht a.b.example.com).
 */
function nginxCertCovers(array $sans, array $need): bool {
    foreach ($need as $d) {
        $hit = false;
        foreach ($sans as $s) {
            if ($s === $d) { $hit = true; break; }
            if (str_starts_with($s, '*.')) {
                $suffix = substr($s, 1); // ".example.com"
                if (str_ends_with($d, $suffix)) {
                    $head = substr($d, 0, -strlen($suffix));
                    if ($head !== '' && strpos($head, '.') === false) { $hit = true; break; }
                }
            }
        }
        if (!$hit) return false;
    }
    return true;
}

function nginxAcquireCert(string $mainDomain, array $certDomains, string $method, string $credFile = '', bool $force = false): array {
    $dArgs = implode(' ', array_map(fn($d) => '-d ' . escapeshellarg($d), $certDomains));
    $name  = escapeshellarg($mainDomain);
    // --force-renewal erzwingt Neuausstellung (und schreibt dabei den aktuellen
    // Credentials-Pfad in die Renewal-Config — wichtig beim Token-Wechsel). Sonst
    // --keep-until-expiring: kein unnötiges Reissue, wenn das Zert schon passt.
    $renewFlag = $force ? ' --force-renewal' : ' --keep-until-expiring';
    if ($method === 'dns') {
        // DNS-Plugin sicherstellen (auf frischen Hosts nicht vorinstalliert).
        $pl = shell_exec('LC_ALL=C sudo /usr/bin/certbot plugins 2>&1') ?? '';
        if (strpos($pl, 'dns-cloudflare') === false) {
            shell_exec('sudo /usr/bin/apt-get install -y python3-certbot-dns-cloudflare 2>&1');
            $pl = shell_exec('LC_ALL=C sudo /usr/bin/certbot plugins 2>&1') ?? '';
            if (strpos($pl, 'dns-cloudflare') === false) {
                return ['ok' => false, 'output' => "Cloudflare-DNS-Plugin (python3-certbot-dns-cloudflare) ist nicht installiert und konnte nicht installiert werden.\n" . trim($pl)];
            }
        }
        $cmd = "timeout 180 sudo /usr/bin/certbot certonly --dns-cloudflare"
             . " --dns-cloudflare-credentials " . escapeshellarg($credFile)
             . " --dns-cloudflare-propagation-seconds 30"
             . " --cert-name $name $dArgs --non-interactive --agree-tos"
             . " --register-unsafely-without-email" . $renewFlag;
    } else {
        $cmd = "timeout 180 sudo /usr/bin/certbot certonly --nginx"
             . " --cert-name $name $dArgs --non-interactive --agree-tos"
             . " --register-unsafely-without-email" . $renewFlag;
    }
    // LC_ALL=C → stabile, locale-unabhängige certbot-Ausgabe (sonst greift die
    // Phrasen-Erkennung auf nicht-englischen Hosts nicht).
    $lines = []; $rc = 1;
    exec("LC_ALL=C " . $cmd . " 2>&1", $lines, $rc);
    $out = implode("\n", $lines);

    // Erfolg primär über Exit-Code UND tatsächliche Abdeckung des Zerts (Wahrheit),
    // nicht über (locale-/versionsabhängige) Ausgabe-Phrasen. Fängt auch den
    // --keep-until-expiring-No-Op ab (rc=0, aber Zert deckt neue Aliase nicht).
    $evalOk = function (int $rc, string $main, array $need): bool {
        if ($rc !== 0) return false;
        $sans = nginxCertSans($main);
        if (!empty($sans)) return nginxCertCovers($sans, $need);
        return true; // SAN-Liste nicht lesbar → rc=0 als bestes Signal akzeptieren
    };
    $ok = $evalOk($rc, $mainDomain, $certDomains);

    // rc=0 aber Abdeckung unvollständig (z.B. neuer Alias auf bestehende Lineage,
    // certbot machte nur einen No-Op) → einmalig per Force neu ausstellen.
    if (!$ok && $rc === 0 && !$force) {
        $cmd2 = str_replace(' --keep-until-expiring', ' --force-renewal', $cmd);
        $lines = []; $rc = 1;
        exec("LC_ALL=C " . $cmd2 . " 2>&1", $lines, $rc);
        $out = implode("\n", $lines);
        $ok = $evalOk($rc, $mainDomain, $certDomains);
    }
    return ['ok' => $ok, 'output' => $out];
}

function handleNginxAPI(string $action): bool {
    // Concurrency-Guard: mutierende nginx/SSL-Aktionen serialisieren. Zwei parallele
    // (oder doppelt abgeschickte) Requests würden sonst Config-Writes, nginx -t/Reload
    // und certbot gegeneinander laufen lassen (kaputte Config, Rollback-Clobber,
    // Rate-Limit-Burn). $lockFp bleibt bis Funktionsende offen → Lock so lange gehalten.
    $lockFp = null;
    $mutating = ['nginx-add', 'nginx-update', 'nginx-save', 'nginx-delete', 'nginx-renew', 'ssl-fix-ipv6only', 'nginx-fix'];
    if (in_array($action, $mutating, true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $lockFp = @fopen('/tmp/floppyops-nginx.lock', 'c');
        if ($lockFp && !flock($lockFp, LOCK_EX | LOCK_NB)) {
            echo json_encode(['ok' => false, 'error' => 'Eine andere nginx/SSL-Operation läuft gerade — bitte einen Moment warten und erneut versuchen.']);
            return true;
        }
    }

    $iptables = findExecutable(['/usr/sbin/iptables', '/sbin/iptables']);

    // GET: System-Checks (IP-Forwarding, NAT, Bridges, Nginx, Certbot)
    if ($action === 'nginx-checks') {
        $checks = [];

        // IP Forwarding
        $ipv4Fwd = trim(file_get_contents('/proc/sys/net/ipv4/ip_forward') ?? '0');
        $ipv6Fwd = trim(@file_get_contents('/proc/sys/net/ipv6/conf/all/forwarding') ?? '0');
        $checks[] = ['id' => 'ipv4_fwd', 'label' => 'IPv4 Forwarding', 'ok' => $ipv4Fwd === '1', 'value' => $ipv4Fwd === '1' ? 'Aktiv' : 'Inaktiv', 'fix' => 'echo 1 > /proc/sys/net/ipv4/ip_forward'];
        $checks[] = ['id' => 'ipv6_fwd', 'label' => 'IPv6 Forwarding', 'ok' => $ipv6Fwd === '1', 'value' => $ipv6Fwd === '1' ? 'Aktiv' : 'Inaktiv', 'fix' => 'echo 1 > /proc/sys/net/ipv6/conf/all/forwarding'];

        // NDP Proxy (needed for IPv6 between bridges, e.g. vmbr1 CTs reaching vmbr0 CTs)
        $ndpProxy = trim(@file_get_contents('/proc/sys/net/ipv6/conf/all/proxy_ndp') ?? '0');
        $hasNdpEntries = !empty(trim(shell_exec('ip -6 neigh show proxy 2>/dev/null') ?? ''));
        // Only flag as problem if IPv6 forwarding is on AND NDP proxy entries exist but proxy_ndp is off
        $ndpRelevant = $ipv6Fwd === '1' && $hasNdpEntries;
        $ndpOk = !$ndpRelevant || $ndpProxy === '1';
        $checks[] = ['id' => 'ndp_proxy', 'label' => 'IPv6 NDP Proxy', 'ok' => $ndpOk, 'value' => $ndpProxy === '1' ? 'Aktiv' : ($ndpRelevant ? 'Inaktiv (NDP Einträge vorhanden!)' : 'Inaktiv'), 'fix' => $ndpOk ? '' : 'ndp_proxy'];

        // Bridges (needed for NAT check below)
        $bridges = [];
        $ifRaw = shell_exec('ip -o link show type bridge 2>/dev/null') ?? '';
        foreach (explode("\n", trim($ifRaw)) as $line) {
            if (preg_match('/\d+:\s+(\S+):/', $line, $m)) $bridges[] = $m[1];
        }

        // NAT/Masquerading
        $natRules = '';
        if ($iptables !== null) {
            $natListCmd = buildSudoCommand([$iptables, '-t', 'nat', '-L', 'POSTROUTING', '-n'], '2>/dev/null');
            $natRules = $natListCmd !== null ? (shell_exec($natListCmd) ?? '') : '';
        }
        $hasMasq = str_contains($natRules, 'MASQUERADE');
        $pubIface = trim(shell_exec("ip -4 route show default 2>/dev/null | grep -oP 'dev \\K\\S+'") ?? 'vmbr0');
        $intBridge = '';
        foreach ($bridges as $b) { if ($b !== $pubIface && $b !== 'vmbr0') { $intBridge = $b; break; } }
        if (!$intBridge && count($bridges) > 1) $intBridge = $bridges[1];
        $intSubnet = $intBridge ? trim(shell_exec("ip -4 addr show $intBridge 2>/dev/null | grep -oP 'inet \\K[\\d.]+/\\d+'") ?? '') : '';
        // Convert IP/mask to network (e.g. 10.10.10.1/24 → 10.10.10.0/24)
        $natSubnet = '';
        if ($intSubnet && preg_match('#^(\d+\.\d+\.\d+)\.\d+(/\d+)$#', $intSubnet, $sm)) $natSubnet = $sm[1] . '.0' . $sm[2];

        $checks[] = ['id' => 'nat', 'label' => 'NAT/Masquerading', 'ok' => $hasMasq, 'value' => $hasMasq ? 'Aktiv' : 'Nicht konfiguriert', 'fix' => ($hasMasq || !$natSubnet) ? '' : 'nat', 'nat_subnet' => $natSubnet, 'nat_iface' => $pubIface];

        // Internal bridge (already loaded above)
        $hasIntBridge = count($bridges) > 1;
        $checks[] = ['id' => 'bridge', 'label' => 'Interne Bridge (vmbr1+)', 'ok' => $hasIntBridge, 'value' => $hasIntBridge ? implode(', ', $bridges) : 'Nur ' . ($bridges[0] ?? 'keine'), 'fix' => ''];

        // Nginx running
        $nginxActive = trim(shell_exec('systemctl is-active nginx 2>/dev/null') ?? '') === 'active';
        $checks[] = ['id' => 'nginx', 'label' => 'Nginx', 'ok' => $nginxActive, 'value' => $nginxActive ? 'Running' : 'Stopped', 'fix' => 'systemctl start nginx'];

        // Certbot
        $certbotOk = file_exists('/usr/bin/certbot');
        $checks[] = ['id' => 'certbot', 'label' => 'Certbot (SSL)', 'ok' => $certbotOk, 'value' => $certbotOk ? 'Installiert' : 'Fehlt', 'fix' => 'apt-get install -y certbot python3-certbot-nginx'];

        echo json_encode(['ok' => true, 'checks' => $checks]);
        return true;
    }

    // POST: System-Problem beheben (Forwarding, NAT, Certbot installieren)
    if ($action === 'nginx-fix' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $fixId = $_POST['fix_id'] ?? '';
        $dryRun = ($_POST['dry_run'] ?? '') === '1';
        $out = '';
        switch ($fixId) {
            case 'ipv4_fwd':
                $sysctl = nginxSystemReadFile('/etc/sysctl.conf');
                if (!$sysctl['ok']) {
                    echo json_encode(['ok' => false, 'error' => $sysctl['error']]);
                    return true;
                }
                $newContent = nginxUpsertSetting($sysctl['content'], 'net.ipv4.ip_forward', '1');
                $write = nginxSystemWriteFile('/etc/sysctl.conf', $newContent, $dryRun);
                if (!$write['ok']) {
                    echo json_encode(['ok' => false, 'error' => $write['error'], 'details' => $write['details'] ?? '']);
                    return true;
                }
                $runtime = $dryRun ? null : nginxSystemRun('sudo sysctl -w net.ipv4.ip_forward=1', 'runtime');
                if ($runtime && !$runtime['ok']) {
                    echo json_encode(['ok' => false, 'error' => 'IPv4 Forwarding konnte nicht aktiviert werden', 'details' => $runtime['output'], 'backup' => $write['backup'] ?? null, 'diff' => $write['diff'] ?? '']);
                    return true;
                }
                echo json_encode([
                    'ok' => true,
                    'output' => $dryRun ? 'Dry-Run: IPv4 Forwarding wuerde aktiviert werden' : 'IPv4 Forwarding aktiviert (permanent)',
                    'backup' => $write['backup'] ?? null,
                    'diff' => $write['diff'] ?? '',
                    'dry_run' => $dryRun,
                    'runtime_output' => $runtime['output'] ?? '',
                ]);
                return true;
            case 'ipv6_fwd':
                $sysctl = nginxSystemReadFile('/etc/sysctl.conf');
                if (!$sysctl['ok']) {
                    echo json_encode(['ok' => false, 'error' => $sysctl['error']]);
                    return true;
                }
                $newContent = nginxUpsertSetting($sysctl['content'], 'net.ipv6.conf.all.forwarding', '1');
                $write = nginxSystemWriteFile('/etc/sysctl.conf', $newContent, $dryRun);
                if (!$write['ok']) {
                    echo json_encode(['ok' => false, 'error' => $write['error'], 'details' => $write['details'] ?? '']);
                    return true;
                }
                $runtime = $dryRun ? null : nginxSystemRun('sudo sysctl -w net.ipv6.conf.all.forwarding=1', 'runtime');
                if ($runtime && !$runtime['ok']) {
                    echo json_encode(['ok' => false, 'error' => 'IPv6 Forwarding konnte nicht aktiviert werden', 'details' => $runtime['output'], 'backup' => $write['backup'] ?? null, 'diff' => $write['diff'] ?? '']);
                    return true;
                }
                echo json_encode([
                    'ok' => true,
                    'output' => $dryRun ? 'Dry-Run: IPv6 Forwarding wuerde aktiviert werden' : 'IPv6 Forwarding aktiviert (permanent)',
                    'backup' => $write['backup'] ?? null,
                    'diff' => $write['diff'] ?? '',
                    'dry_run' => $dryRun,
                    'runtime_output' => $runtime['output'] ?? '',
                ]);
                return true;
            case 'ndp_proxy':
                $sysctl = nginxSystemReadFile('/etc/sysctl.conf');
                if (!$sysctl['ok']) {
                    echo json_encode(['ok' => false, 'error' => $sysctl['error']]);
                    return true;
                }
                $newContent = nginxUpsertSetting($sysctl['content'], 'net.ipv6.conf.all.proxy_ndp', '1');
                $write = nginxSystemWriteFile('/etc/sysctl.conf', $newContent, $dryRun);
                if (!$write['ok']) {
                    echo json_encode(['ok' => false, 'error' => $write['error'], 'details' => $write['details'] ?? '']);
                    return true;
                }
                $runtime = $dryRun ? null : nginxSystemRun('sudo sysctl -w net.ipv6.conf.all.proxy_ndp=1', 'runtime');
                if ($runtime && !$runtime['ok']) {
                    echo json_encode(['ok' => false, 'error' => 'IPv6 NDP Proxy konnte nicht aktiviert werden', 'details' => $runtime['output'], 'backup' => $write['backup'] ?? null, 'diff' => $write['diff'] ?? '']);
                    return true;
                }
                echo json_encode([
                    'ok' => true,
                    'output' => $dryRun ? 'Dry-Run: IPv6 NDP Proxy wuerde aktiviert werden' : 'IPv6 NDP Proxy aktiviert (permanent)',
                    'backup' => $write['backup'] ?? null,
                    'diff' => $write['diff'] ?? '',
                    'dry_run' => $dryRun,
                    'runtime_output' => $runtime['output'] ?? '',
                ]);
                return true;
            case 'nginx':
                $out = shell_exec('sudo systemctl start nginx 2>&1') ?? '';
                break;
            case 'certbot':
                $out = shell_exec('sudo apt-get install -y certbot python3-certbot-nginx 2>&1') ?? '';
                break;
            case 'nat':
                $subnet = trim($_POST['subnet'] ?? '');
                $iface = trim($_POST['iface'] ?? '');
                if (!$subnet || !$iface || !preg_match('#\A\d+\.\d+\.\d+\.\d+/\d+\z#', $subnet) || !nginxValidIfaceName($iface)) {
                    echo json_encode(['ok' => false, 'error' => 'Subnet/Interface ungueltig']);
                    return true;
                }
                $intBridge = trim($_POST['bridge'] ?? 'vmbr1');
                if (!nginxValidIfaceName($intBridge)) {
                    echo json_encode(['ok' => false, 'error' => 'Bridge ungueltig']);
                    return true;
                }
                $ifacesFile = '/etc/network/interfaces';
                $read = nginxSystemReadFile($ifacesFile);
                if (!$read['ok']) {
                    echo json_encode(['ok' => false, 'error' => $read['error']]);
                    return true;
                }
                $prepared = nginxEnsureNatBridgeRules($read['content'], $intBridge, $subnet, $iface);
                if (!$prepared['ok']) {
                    echo json_encode(['ok' => false, 'error' => $prepared['error']]);
                    return true;
                }
                $write = nginxSystemWriteFile($ifacesFile, $prepared['content'], $dryRun);
                if (!$write['ok']) {
                    echo json_encode(['ok' => false, 'error' => $write['error'], 'details' => $write['details'] ?? '']);
                    return true;
                }
                $runtime = $dryRun ? null : nginxSystemRun(
                    $iptables === null
                        ? null
                        : buildSudoCommand([$iptables, '-t', 'nat', '-C', 'POSTROUTING', '-s', $subnet, '-o', $iface, '-j', 'MASQUERADE'], '2>/dev/null')
                            . ' || ' .
                            buildSudoCommand([$iptables, '-t', 'nat', '-A', 'POSTROUTING', '-s', $subnet, '-o', $iface, '-j', 'MASQUERADE'], '2>&1'),
                    'iptables-masquerade'
                );
                if ($runtime && !$runtime['ok']) {
                    echo json_encode(['ok' => false, 'error' => 'NAT-Regel konnte nicht gesetzt werden', 'details' => $runtime['output'], 'backup' => $write['backup'] ?? null, 'diff' => $write['diff'] ?? '']);
                    return true;
                }
                echo json_encode([
                    'ok' => true,
                    'output' => $dryRun ? "Dry-Run: NAT/Masquerading fuer {$subnet} via {$iface} wuerde aktiviert werden" : "NAT/Masquerading fuer {$subnet} via {$iface} aktiviert (permanent)",
                    'backup' => $write['backup'] ?? null,
                    'diff' => $write['diff'] ?? '',
                    'dry_run' => $dryRun,
                    'runtime_output' => $runtime['output'] ?? '',
                ]);
                return true;
            default:
                echo json_encode(['ok' => false, 'error' => 'Unbekannter Fix']);
                return true;
        }
        echo json_encode(['ok' => true, 'output' => trim($out)]);
        return true;
    }

    // GET: Alle Nginx-Sites mit Domains, Proxy-Target, SSL-Status
    if ($action === 'nginx-sites') {
        $dir = NGINX_SITES_DIR;
        $sites = [];
        if (is_dir($dir)) {
            foreach (array_diff(scandir($dir), ['.', '..', 'default', 'server-admin']) as $file) {
                $path = "$dir/$file";
                $content = file_get_contents($path) ?: '';

                // Pro server{}-Block klassifizieren: Proxy-Block → Haupt-Domain(s);
                // Alias-Redirect-Block (return 301 auf eine feste Domain, nicht $host)
                // → Alias-Domains; der http→https-Redirect des Hauptblocks ($host)
                // zählt weiter zu den Haupt-Domains.
                $mainDomains = []; $aliasDomains = [];
                if (preg_match_all('/server\s*\{(.*?)\n\}/s', $content, $blocks)) {
                    foreach ($blocks[1] as $body) {
                        preg_match_all('/server_name\s+([^;]+);/', $body, $bn);
                        $names = [];
                        foreach ($bn[1] ?? [] as $d) {
                            foreach (preg_split('/\s+/', trim($d)) as $dd) { if ($dd && $dd !== '_') $names[] = $dd; }
                        }
                        if (!$names) continue;
                        $isAliasRedirect = preg_match('/return\s+301\s+https?:\/\/[a-zA-Z0-9.-]+\$request_uri/', $body) && strpos($body, '$host') === false;
                        if (strpos($body, 'proxy_pass') !== false) { $mainDomains = array_merge($mainDomains, $names); }
                        elseif ($isAliasRedirect)                   { $aliasDomains = array_merge($aliasDomains, $names); }
                        else                                        { $mainDomains = array_merge($mainDomains, $names); }
                    }
                }
                if (!$mainDomains) { // Fallback: altes Schema ohne erkennbare Blöcke
                    preg_match_all('/server_name\s+([^;]+);/', $content, $sn);
                    foreach ($sn[1] ?? [] as $d) foreach (preg_split('/\s+/', trim($d)) as $dd) if ($dd && $dd !== '_') $mainDomains[] = $dd;
                }
                $mainDomains  = array_values(array_unique($mainDomains));
                $aliasDomains = array_values(array_diff(array_unique($aliasDomains), $mainDomains));

                preg_match('/proxy_pass\s+(https?:\/\/[^;]+);/', $content, $pp);
                $target = $pp[1] ?? '';
                $ssl = (bool)preg_match('/listen\s+443\s+ssl/', $content);

                // Aktuelle Validierungsmethode aus der Renewal-Config der Hauptdomain.
                $sslMethod = 'nginx';
                if ($ssl && !empty($mainDomains)) {
                    $confR = '/etc/letsencrypt/renewal/' . $mainDomains[0] . '.conf';
                    $confTxt = is_readable($confR) ? (string)@file_get_contents($confR) : '';
                    if ($confTxt && preg_match('/authenticator\s*=\s*(\S+)/i', $confTxt, $am)) {
                        $sslMethod = (stripos($am[1], 'cloudflare') !== false || stripos($am[1], 'dns') !== false) ? 'dns' : 'nginx';
                    }
                }

                $sites[] = [
                    'file' => $file,
                    'domains' => $mainDomains,
                    'aliases' => $aliasDomains,
                    'target' => $target,
                    'ssl' => $ssl,
                    'ssl_method' => $sslMethod,
                    'ssl_expiry' => null,
                    'ssl_days_left' => null,
                    'content' => $content,
                ];
            }
        }
        echo json_encode($sites);
        return true;
    }

    // GET: SSL-Expiry fuer alle Sites (lazy batch)
    if ($action === 'nginx-ssl-batch') {
        $dir = NGINX_SITES_DIR;
        $results = [];
        if (is_dir($dir)) {
            foreach (array_diff(scandir($dir), ['.', '..', 'default', 'server-admin']) as $file) {
                $content = file_get_contents("$dir/$file") ?: '';
                if (!preg_match('/listen\s+443\s+ssl/', $content)) continue;
                preg_match_all('/server_name\s+([^;]+);/', $content, $sn);
                $domain = '';
                foreach ($sn[1] ?? [] as $d) {
                    foreach (preg_split('/\s+/', trim($d)) as $dd) {
                        if ($dd && $dd !== '_') { $domain = $dd; break 2; }
                    }
                }
                if (!$domain) continue;
                $raw = shell_exec("echo | openssl s_client -servername " . escapeshellarg($domain) . " -connect 127.0.0.1:443 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null") ?? '';
                $expiry = null;
                $daysLeft = null;
                if (preg_match('/notAfter=(.+)$/', trim($raw), $em)) {
                    $ts = strtotime($em[1]);
                    if ($ts) {
                        $expiry = date('Y-m-d', $ts);
                        $daysLeft = (int)round(($ts - time()) / 86400);
                    }
                }
                $results[$file] = ['ssl_expiry' => $expiry, 'ssl_days_left' => $daysLeft];
            }
        }
        echo json_encode(['ok' => true, 'ssl' => $results]);
        return true;
    }

    // POST: Neue Reverse-Proxy Site erstellen (optional mit SSL/Certbot)
    if ($action === 'nginx-add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $domainRaw = trim($_POST['domain'] ?? '');
        $target = trim($_POST['target'] ?? '');
        $withSsl = ($_POST['ssl'] ?? '') === '1';

        // Parse multiple domains (comma or space separated)
        $domains = array_filter(array_map('trim', preg_split('/[\s,]+/', $domainRaw)));
        if (empty($domains)) {
            echo json_encode(['ok' => false, 'error' => 'Mindestens eine Domain erforderlich']);
            return true;
        }
        foreach ($domains as $d) {
            if (!preg_match('/\A(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}\z/', $d)) {
                echo json_encode(['ok' => false, 'error' => "Ungültiger Domain-Name: $d"]);
                return true;
            }
        }
        // Ziel: IP oder Hostname mit optionalem Port, http/https (konsistent mit nginx-update).
        if (!preg_match('/\Ahttps?:\/\/[a-zA-Z0-9.\-]+(:\d{1,5})?\z/', $target)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiges Ziel (z.B. http://10.10.10.100:80)']);
            return true;
        }

        // Alias-Domains (301-Redirect auf Hauptdomain). Validieren, Überschneidung
        // mit den Haupt-Domains ausschließen.
        $aliasRaw = trim($_POST['alias_domains'] ?? '');
        $aliases = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $aliasRaw))));
        foreach ($aliases as $a) {
            if (!preg_match('/\A(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}\z/', $a)) {
                echo json_encode(['ok' => false, 'error' => "Ungültige Alias-Domain: $a"]);
                return true;
            }
        }
        $aliases = array_values(array_diff($aliases, $domains));

        $withWs = ($_POST['ws'] ?? '') === '1';
        $forceSsl = ($_POST['force_ssl'] ?? '') === '1';
        $maxUploadSet = isset($_POST['max_upload']) && $_POST['max_upload'] !== '';
        $maxUpload = $maxUploadSet ? (int)$_POST['max_upload'] : -1;
        $timeout = (int)($_POST['timeout'] ?? 0);

        // SSL-Validierungsmethode: 'dns' (Cloudflare DNS-01) oder 'nginx' (HTTP-01).
        $sslMethod = ($_POST['ssl_method'] ?? 'nginx') === 'dns' ? 'dns' : 'nginx';
        $cfToken   = trim($_POST['cf_token'] ?? '');

        $mainDomain = $domains[0];
        // Hauptdomain bestimmt Zert-Lineage + Live-Pfad → darf kein Wildcard sein.
        if (str_starts_with($mainDomain, '*.')) {
            echo json_encode(['ok' => false, 'error' => 'Die erste Domain darf kein Wildcard sein (sie bestimmt den Zertifikatspfad). Wildcard als zusätzliche Domain/Alias eintragen.']);
            return true;
        }
        $safeFile = preg_replace('/[^a-zA-Z0-9.-]/', '_', $mainDomain);
        $credFile = '/etc/letsencrypt/cloudflare-' . $safeFile . '.ini';
        $certDomains = array_values(array_unique(array_merge($domains, $aliases)));

        // HTTP-01 (nginx) kann Wildcards nicht validieren → DNS-01 erzwingen.
        $hasWildcard = false;
        foreach ($certDomains as $d) { if (str_starts_with($d, '*.')) { $hasWildcard = true; break; } }
        if ($withSsl && $hasWildcard && $sslMethod !== 'dns') {
            echo json_encode(['ok' => false, 'error' => 'Wildcard-Domains brauchen die SSL-Validierung „Cloudflare DNS" (HTTP-01 kann *.… nicht prüfen).']);
            return true;
        }

        $confOpts = [
            'domains' => $domains, 'aliases' => $aliases, 'target' => $target,
            'ws' => $withWs, 'forceSsl' => $forceSsl, 'maxUpload' => $maxUpload,
            'timeout' => $timeout, 'mainDomain' => $mainDomain,
        ];

        $availPath  = NGINX_SITES_AVAILABLE . "/$safeFile";
        $enablePath = NGINX_SITES_DIR . "/$safeFile";

        $writeConf = function (string $conf) use ($availPath, $enablePath): bool {
            if (!@file_put_contents($availPath, $conf)) {
                $tmpFile = tempnam('/tmp', 'nginx_');
                file_put_contents($tmpFile, $conf);
                shell_exec('sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($availPath) . ' && sudo chmod 644 ' . escapeshellarg($availPath) . ' 2>&1');
                @unlink($tmpFile);
                if (!file_exists($availPath)) return false;
            }
            if (!file_exists($enablePath)) {
                if (!@symlink($availPath, $enablePath)) {
                    shell_exec('sudo ln -sf ' . escapeshellarg($availPath) . ' ' . escapeshellarg($enablePath) . ' 2>&1');
                }
            }
            return true;
        };
        $testReload = function (): array {
            $test = shell_exec('sudo nginx -t 2>&1') ?? '';
            $ok = strpos($test, 'successful') !== false;
            if ($ok) shell_exec('sudo systemctl reload nginx 2>&1');
            return ['ok' => $ok, 'out' => trim($test)];
        };

        $steps = [];

        // DNS-01 braucht den CF-Token (pro Domain eine Credentials-Datei). Bei einer
        // neuen Site muss er mitgegeben werden.
        if ($withSsl && $sslMethod === 'dns') {
            if ($cfToken === '' && !is_file($credFile)) {
                echo json_encode(['ok' => false, 'error' => 'Cloudflare-API-Token erforderlich für DNS-Validierung']);
                return true;
            }
            if ($cfToken !== '') {
                if (!preg_match('/\A[A-Za-z0-9_-]{20,200}\z/', $cfToken)) {
                    echo json_encode(['ok' => false, 'error' => 'Ungültiges Token-Format']);
                    return true;
                }
                $tmp = tempnam('/tmp', 'cf_cred_');
                file_put_contents($tmp, "dns_cloudflare_api_token = " . $cfToken . "\n");
                shell_exec('sudo cp ' . escapeshellarg($tmp) . ' ' . escapeshellarg($credFile)
                    . ' && sudo chmod 600 ' . escapeshellarg($credFile)
                    . ' && sudo chown root:root ' . escapeshellarg($credFile) . ' 2>&1');
                @unlink($tmp);
                $steps[] = ['id' => 'cf-token', 'label' => 'Cloudflare-Token gespeichert', 'ok' => is_file($credFile), 'output' => $credFile . ' (root:root, 0600)'];
            }
        }

        // Phase 1 (nur bei SSL): Staging-HTTP-Config schreiben, damit der Server läuft
        // und HTTP-01 validieren kann. Ohne SSL: direkt finale HTTP-Config.
        $stageConf = $withSsl
            ? nginxBuildSiteConfig($confOpts + ['stage' => true])
            : nginxBuildSiteConfig($confOpts + ['ssl' => false]);
        if (!$writeConf($stageConf)) {
            echo json_encode(['ok' => false, 'error' => 'Konnte Config nicht schreiben (Berechtigungen)']);
            return true;
        }
        $tr = $testReload();
        $steps[] = ['id' => 'nginx-test', 'label' => 'nginx -t (Syntax-Check)', 'ok' => $tr['ok'], 'output' => $tr['out']];
        if (!$tr['ok']) {
            @unlink($enablePath); @unlink($availPath);
            shell_exec('sudo rm -f ' . escapeshellarg($enablePath) . ' ' . escapeshellarg($availPath) . ' 2>&1');
            echo json_encode(['ok' => false, 'error' => 'Nginx-Config ungültig', 'steps' => $steps]);
            return true;
        }
        $steps[] = ['id' => 'config', 'label' => 'Nginx-Config geschrieben', 'ok' => true, 'output' => "$availPath\n(symlink: $enablePath)"];

        // DNS-Pre-Flight nur für HTTP-01 sinnvoll (Domain muss auf Server zeigen).
        // DNS-01 funktioniert unabhängig davon (z.B. hinter Cloudflare-Proxy).
        if ($withSsl && $sslMethod === 'nginx') {
            $serverIps = [];
            foreach (preg_split('/\s+/', trim(shell_exec('hostname -I 2>/dev/null') ?? '')) as $ip) { if ($ip) $serverIps[] = $ip; }
            foreach (preg_split('/\s+/', trim(shell_exec("ip -6 addr show scope global 2>/dev/null | grep -oP 'inet6 \\K[^/]+'") ?? '')) as $ip) { if ($ip) $serverIps[] = $ip; }
            $dnsLines = []; $dnsAllMatch = true; $dnsAnyResolves = false;
            foreach ($certDomains as $d) {
                if (str_starts_with($d, '*.')) { $dnsLines[] = "$d → Wildcard (skip)"; continue; }
                $a   = array_filter(array_map('trim', explode("\n", shell_exec('dig +short +time=3 +tries=1 A '   . escapeshellarg($d) . ' 2>/dev/null') ?? '')));
                $aaa = array_filter(array_map('trim', explode("\n", shell_exec('dig +short +time=3 +tries=1 AAAA ' . escapeshellarg($d) . ' 2>/dev/null') ?? '')));
                $hasAny = !empty($a) || !empty($aaa);
                if ($hasAny) $dnsAnyResolves = true;
                $matchA = false; foreach ($a   as $ip) if (in_array($ip, $serverIps, true)) { $matchA = true; break; }
                $matchV = false; foreach ($aaa as $ip) if (in_array($ip, $serverIps, true)) { $matchV = true; break; }
                $matches = $matchA || $matchV;
                if ($hasAny && !$matches) $dnsAllMatch = false;
                $dnsLines[] = "$d → A: " . (empty($a) ? '—' : implode(',', $a)) . '  AAAA: ' . (empty($aaa) ? '—' : implode(',', $aaa)) . '  ' . ($matches ? '✓ Match' : ($hasAny ? '✗ Zeigt nicht auf diesen Server' : '✗ Keine DNS-Antwort'));
            }
            $steps[] = [
                'id' => 'dns-precheck', 'label' => 'DNS Pre-Flight Check',
                'ok' => $dnsAllMatch && $dnsAnyResolves, 'warn' => !$dnsAllMatch,
                'output' => "Server-IPs: " . implode(', ', $serverIps) . "\n\n" . implode("\n", $dnsLines)
                    . (!$dnsAllMatch ? "\n\nTipp: Bei Cloudflare-Proxy (orange Wolke) auf SSL-Methode 'Cloudflare DNS' umstellen — dann ist kein direkter A-Record auf den Server nötig." : ''),
            ];
        }

        // Zertifikat holen + finale SSL-Config ausrollen.
        if ($withSsl) {
            $acq = nginxAcquireCert($mainDomain, $certDomains, $sslMethod, $credFile);
            $steps[] = ['id' => 'cert-acquire', 'label' => "Let's Encrypt Zertifikat (" . ($sslMethod === 'dns' ? 'DNS-01/Cloudflare' : 'HTTP-01/nginx') . ")", 'ok' => $acq['ok'], 'output' => trim($acq['output'])];

            if ($acq['ok']) {
                // Phase 3: finale Config mit 443-Blöcken + Alias-301.
                $finalConf = nginxBuildSiteConfig($confOpts + ['ssl' => true]);
                $writeConf($finalConf);
                $tr2 = $testReload();
                $steps[] = ['id' => 'ssl-config', 'label' => 'SSL-Config aktiviert', 'ok' => $tr2['ok'], 'output' => $tr2['out']];
                if (!$tr2['ok']) {
                    // SSL-Config kaputt → auf saubere HTTP-Config (mit Alias-301) zurück,
                    // NICHT die Staging-Config (alle Namen proxied, kein Redirect) lassen.
                    $writeConf(nginxBuildSiteConfig($confOpts + ['ssl' => false]));
                    $testReload();
                }
            } else {
                // Zert fehlgeschlagen: Staging-Config (alle Namen auf :80 ohne 301/SSL)
                // NICHT live lassen — auf reine HTTP-Config mit Alias-301 zurückfallen.
                $writeConf(nginxBuildSiteConfig($confOpts + ['ssl' => false]));
                $fr = $testReload();
                if (!$fr['ok']) {
                    @unlink($enablePath); @unlink($availPath);
                    shell_exec('sudo rm -f ' . escapeshellarg($enablePath) . ' ' . escapeshellarg($availPath) . ' 2>&1');
                }
                // Wenn die Site auf HTTP läuft, ist das eine Warnung (Site online, nur kein
                // Zert) — kein harter Gesamtfehler. Nur wenn auch HTTP scheitert: Fehler.
                $steps[count($steps) - 1]['warn'] = $fr['ok'];   // cert-acquire-Step
                $steps[] = ['id' => 'ssl-config', 'label' => $fr['ok'] ? 'Kein Zertifikat — Site läuft auf HTTP' : 'Fehlgeschlagen — Site entfernt', 'ok' => false, 'warn' => $fr['ok'], 'output' => $fr['out']];
            }
        }

        $overall = true;
        foreach ($steps as $s) { if (!($s['ok'] ?? false) && empty($s['warn']) && empty($s['skipped'])) { $overall = false; break; } }
        echo json_encode(['ok' => $overall, 'message' => "Site " . $mainDomain . " erstellt", 'steps' => $steps]);
        return true;
    }

    // POST: Nginx Site compact update (domains, ip, port, ws)
    if ($action === 'nginx-update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $file = basename($_POST['file'] ?? '');
        $domainsRaw = trim($_POST['domains'] ?? '');
        $aliasRaw = trim($_POST['alias_domains'] ?? '');
        $ip = trim($_POST['ip'] ?? '');
        $port = trim($_POST['port'] ?? '80');
        $withWs = ($_POST['ws'] ?? '') === '1';
        $forceSsl = ($_POST['force_ssl'] ?? '') === '1';
        $withSsl = ($_POST['ssl'] ?? '') === '1';
        $maxUploadRaw = $_POST['max_upload'] ?? '';
        $timeout = (int)($_POST['timeout'] ?? 0);
        $sslMethod = ($_POST['ssl_method'] ?? 'nginx') === 'dns' ? 'dns' : 'nginx';
        $cfToken = trim($_POST['cf_token'] ?? '');

        if (!$file || !$domainsRaw || !$ip) {
            echo json_encode(['ok' => false, 'error' => 'Fehlende Felder']);
            return true;
        }

        $domains = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $domainsRaw)))));
        $aliases = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $aliasRaw)))));
        if (empty($domains)) {
            echo json_encode(['ok' => false, 'error' => 'Mindestens eine Domain erforderlich']);
            return true;
        }

        // Werte validieren, bevor sie in die nginx-Config interpoliert werden.
        // \A…\z statt ^…$ gegen Trailing-Newline-Injection.
        foreach (array_merge($domains, $aliases) as $d) {
            if (!preg_match('/\A(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}\z/', $d)) {
                echo json_encode(['ok' => false, 'error' => 'Ungültiger Domainname: ' . $d]);
                return true;
            }
        }
        $aliases = array_values(array_diff($aliases, $domains));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false && !preg_match('/\A[a-zA-Z0-9.\-]+\z/', $ip)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Ziel-IP/Host']);
            return true;
        }
        if (!preg_match('/\A\d{1,5}\z/', $port) || (int)$port < 1 || (int)$port > 65535) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Port']);
            return true;
        }
        if ($maxUploadRaw !== '' && !preg_match('/\A\d{1,6}\z/', (string)$maxUploadRaw)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültige Upload-Größe']);
            return true;
        }

        $maxUpload   = $maxUploadRaw === '' ? -1 : (int)$maxUploadRaw;
        $target      = "http://$ip:$port";
        $mainDomain  = $domains[0];
        if (str_starts_with($mainDomain, '*.')) {
            echo json_encode(['ok' => false, 'error' => 'Die erste Domain darf kein Wildcard sein (sie bestimmt den Zertifikatspfad).']);
            return true;
        }
        $safeMain    = preg_replace('/[^a-zA-Z0-9.-]/', '_', $mainDomain);
        $credFile    = '/etc/letsencrypt/cloudflare-' . $safeMain . '.ini';
        $certDomains = array_values(array_unique(array_merge($domains, $aliases)));
        $hasWildcard = false;
        foreach ($certDomains as $d) { if (str_starts_with($d, '*.')) { $hasWildcard = true; break; } }
        if ($withSsl && $hasWildcard && $sslMethod !== 'dns') {
            echo json_encode(['ok' => false, 'error' => 'Wildcard-Domains brauchen die SSL-Validierung „Cloudflare DNS".']);
            return true;
        }
        $confOpts = [
            'domains' => $domains, 'aliases' => $aliases, 'target' => $target,
            'ws' => $withWs, 'forceSsl' => $forceSsl, 'maxUpload' => $maxUpload,
            'timeout' => $timeout, 'mainDomain' => $mainDomain,
        ];

        $availPath = NGINX_SITES_AVAILABLE . "/$file";
        $enablePath = NGINX_SITES_DIR . "/$file";
        $targetPath = file_exists($availPath) ? $availPath : (file_exists($enablePath) ? $enablePath : $availPath);

        $prevConf = @file_get_contents($targetPath);
        if ($prevConf === false || $prevConf === '') $prevConf = @shell_exec('sudo cat ' . escapeshellarg($targetPath) . ' 2>/dev/null') ?: '';

        $writeConf = function (string $conf) use ($targetPath): void {
            if (!@file_put_contents($targetPath, $conf)) {
                $tmpFile = tempnam('/tmp', 'nginx_');
                file_put_contents($tmpFile, $conf);
                shell_exec('sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($targetPath) . ' && sudo chmod 644 ' . escapeshellarg($targetPath) . ' 2>&1');
                @unlink($tmpFile);
            }
        };
        $testReload = function (): array {
            $test = shell_exec('sudo nginx -t 2>&1') ?? '';
            $ok = strpos($test, 'successful') !== false;
            if ($ok) shell_exec('sudo systemctl reload nginx 2>&1');
            return ['ok' => $ok, 'out' => trim($test)];
        };

        if ($withSsl) {
            // CF-Token (DNS-01) sicherstellen.
            if ($sslMethod === 'dns') {
                if ($cfToken === '' && !is_file($credFile)) {
                    echo json_encode(['ok' => false, 'error' => 'Cloudflare-API-Token erforderlich für DNS-Validierung']);
                    return true;
                }
                if ($cfToken !== '') {
                    if (!preg_match('/\A[A-Za-z0-9_-]{20,200}\z/', $cfToken)) {
                        echo json_encode(['ok' => false, 'error' => 'Ungültiges Token-Format']);
                        return true;
                    }
                    $tmp = tempnam('/tmp', 'cf_cred_');
                    file_put_contents($tmp, "dns_cloudflare_api_token = " . $cfToken . "\n");
                    shell_exec('sudo cp ' . escapeshellarg($tmp) . ' ' . escapeshellarg($credFile)
                        . ' && sudo chmod 600 ' . escapeshellarg($credFile)
                        . ' && sudo chown root:root ' . escapeshellarg($credFile) . ' 2>&1');
                    @unlink($tmp);
                }
            }

            // Neu beziehen nur wenn nötig: Zert fehlt, deckt nicht alle Domains ab,
            // Validierungsmethode umgestellt — oder es wurde ein neuer Token gesetzt
            // (dann Reissue erzwingen, damit der korrekte Credentials-Pfad in die
            // Renewal-Config geschrieben wird, z.B. weg vom toten /tmp-Pfad).
            // Zert-Status via `certbot certificates` lesen — www-data kann
            // /etc/letsencrypt/live/ (0700 root) NICHT direkt einsehen.
            $cl = []; exec('LC_ALL=C sudo /usr/bin/certbot certificates --cert-name ' . escapeshellarg($mainDomain) . ' 2>/dev/null', $cl);
            $certExists = false; $sans = []; $certExpired = false;
            foreach ($cl as $line) {
                if (preg_match('/Certificate Name:\s*(\S+)/', $line, $cm) && $cm[1] === $mainDomain) $certExists = true;
                if (preg_match('/^\s*Domains:\s*(.+)$/', $line, $m)) $sans = preg_split('/\s+/', trim($m[1]));
                // Bereits abgelaufen/ungültig → neu beziehen, sonst würde eine 443-Config
                // auf ein totes Zert zeigen.
                if (preg_match('/INVALID/i', $line) && stripos($line, 'Expiry') !== false) $certExpired = true;
                elseif (preg_match('/VALID:\s*(-?\d+)\s*day/i', $line, $vm) && (int)$vm[1] <= 0) $certExpired = true;
            }
            // Renewal-Config einmal lesen (für Authenticator + Credentials-Pfad).
            $confR = '/etc/letsencrypt/renewal/' . $mainDomain . '.conf';
            $confTxt = is_readable($confR) ? (string)@file_get_contents($confR) : '';

            // CF-Token gesetzt → Reissue NUR erzwingen, wenn die Renewal-Config noch
            // nicht auf die korrekte Credentials-Datei zeigt (erstmaliger Fix weg vom
            // toten /tmp-Pfad). Reine Token-Rotation bei korrektem Pfad braucht KEIN
            // Reissue (neue Token-Datei wird ohnehin geschrieben) → kein Rate-Limit-Burn.
            $credPathOk = false;
            if ($confTxt && preg_match('/dns_cloudflare_credentials\s*=\s*(\S+)/', $confTxt, $pm)) {
                $credPathOk = (trim($pm[1]) === $credFile);
            }
            $forceReissue = ($sslMethod === 'dns' && $cfToken !== '' && !$credPathOk);
            $needAcquire = $forceReissue || !$certExists || $certExpired;
            if (!$needAcquire) {
                // Wildcard-fähige Abdeckungsprüfung (vermeidet unnötiges Reissue, wenn
                // ein *.domain-Zert die Subdomain bereits abdeckt → kein Rate-Limit-Burn).
                if (!nginxCertCovers($sans, $certDomains)) $needAcquire = true;
                $curAuth = '';
                if ($confTxt && preg_match('/^\s*authenticator\s*=\s*(\S+)/mi', $confTxt, $am)) $curAuth = strtolower($am[1]);
                $wantAuth = $sslMethod === 'dns' ? 'dns-cloudflare' : 'nginx';
                if ($curAuth && $curAuth !== $wantAuth) $needAcquire = true;
            }

            if ($needAcquire) {
                // HTTP-01 braucht die Domains auf :80 ausgeliefert → Staging-Config NUR,
                // wenn die Site aktuell KEIN SSL hat. Hat sie bereits ein 443-Zert, würde
                // die Staging-Config (kein 443-Block) HTTPS kurzzeitig wegnehmen — dann
                // lieber gegen die bestehende Config validieren (certbot --nginx hängt die
                // Challenge an die vorhandenen Server-Blöcke). DNS-01 braucht kein Staging.
                if ($sslMethod === 'nginx' && strpos($prevConf, 'listen 443 ssl') === false) {
                    $writeConf(nginxBuildSiteConfig($confOpts + ['stage' => true]));
                    $st = $testReload();
                    if (!$st['ok']) { $writeConf($prevConf); $testReload();
                        echo json_encode(['ok' => false, 'error' => 'Staging-Config ungültig: ' . $st['out']]); return true; }
                }
                $acq = nginxAcquireCert($mainDomain, $certDomains, $sslMethod, $credFile, $forceReissue);
                if (!$acq['ok']) {
                    $writeConf($prevConf); $testReload();
                    echo json_encode(['ok' => false, 'error' => 'Zertifikat konnte nicht bezogen werden', 'output' => trim($acq['output'])]);
                    return true;
                }
            }
            $writeConf(nginxBuildSiteConfig($confOpts + ['ssl' => true]));
        } else {
            $writeConf(nginxBuildSiteConfig($confOpts + ['ssl' => false]));
        }

        $tr = $testReload();
        if (!$tr['ok']) {
            $writeConf($prevConf); $testReload();
            echo json_encode(['ok' => false, 'error' => 'Nginx-Config ungueltig: ' . $tr['out']]);
            return true;
        }

        // Hauptdomain umbenannt? Dann zeigt die alte Lineage (aus $prevConf) ins Leere
        // und würde weiter sinnlos auto-erneuert → verwaiste Lineage entfernen.
        // Erst NACH erfolgreichem Reload, damit nichts mehr den alten Pfad referenziert.
        if ($withSsl && preg_match('#ssl_certificate\s+/etc/letsencrypt/live/([^/]+)/fullchain\.pem#', $prevConf, $om)) {
            $oldMain = $om[1];
            if ($oldMain !== '' && $oldMain !== $mainDomain) {
                shell_exec('sudo /usr/bin/certbot delete --cert-name ' . escapeshellarg($oldMain) . ' --non-interactive 2>&1');
            }
        }
        echo json_encode(['ok' => true]);
        return true;
    }

    // POST: Nginx Site-Config bearbeiten und Syntax pruefen
    if ($action === 'nginx-save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $file = basename($_POST['file'] ?? '');
        $content = $_POST['content'] ?? '';
        if (!$file) {
            echo json_encode(['ok' => false, 'error' => 'Keine Datei angegeben']);
            return true;
        }
        if (!preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9._-]*\z/', $file)) {
            echo json_encode(['ok' => false, 'error' => 'Ungueltiger Dateiname']);
            return true;
        }
        $availPath = NGINX_SITES_AVAILABLE . "/$file";
        $enablePath = NGINX_SITES_DIR . "/$file";
        $targetPath = file_exists($availPath) ? $availPath : $enablePath;
        // Nur bestehende Sites bearbeiten; der Panel-vHost ist tabu.
        if (!file_exists($targetPath)) {
            echo json_encode(['ok' => false, 'error' => 'Site nicht gefunden']);
            return true;
        }
        if (nginxIsPanelVhost($file, (string)@file_get_contents($targetPath))) {
            echo json_encode(['ok' => false, 'error' => 'Der Panel-vHost kann hier nicht bearbeitet werden']);
            return true;
        }
        $configError = nginxValidateSiteConfig($content);
        if ($configError !== null) {
            echo json_encode(['ok' => false, 'error' => 'Config abgelehnt: ' . $configError]);
            return true;
        }

        if (!@file_put_contents($targetPath, $content)) {
            $tmpFile = tempnam('/tmp', 'nginx_');
            file_put_contents($tmpFile, $content);
            shell_exec('sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($targetPath) . ' && sudo chmod 644 ' . escapeshellarg($targetPath) . ' 2>&1');
            @unlink($tmpFile);
        }
        $test = (string)(shell_exec('sudo nginx -t 2>&1') ?? '');
        if (strpos($test, 'successful') === false) {
            echo json_encode(['ok' => false, 'error' => 'Nginx-Config ungueltig: ' . nginxFilterTestOutput($test)]);
            return true;
        }
        shell_exec('sudo systemctl reload nginx 2>&1');
        echo json_encode(['ok' => true]);
        return true;
    }

    // POST: Nginx Site entfernen (sites-enabled + sites-available)
    if ($action === 'nginx-delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $file = basename($_POST['file'] ?? '');
        if (!$file) {
            echo json_encode(['ok' => false, 'error' => 'Keine Datei angegeben']);
            return true;
        }
        $enablePath = NGINX_SITES_DIR . "/$file";
        $availPath = NGINX_SITES_AVAILABLE . "/$file";
        $errors = [];
        if (file_exists($enablePath)) {
            if (!@unlink($enablePath)) {
                shell_exec('sudo rm -f ' . escapeshellarg($enablePath) . ' 2>&1');
                if (file_exists($enablePath)) $errors[] = "sites-enabled/$file";
            }
        }
        if (file_exists($availPath)) {
            if (!@unlink($availPath)) {
                shell_exec('sudo rm -f ' . escapeshellarg($availPath) . ' 2>&1');
                if (file_exists($availPath)) $errors[] = "sites-available/$file";
            }
        }
        // Verwaiste Cloudflare-Token-Datei dieser Site mit aufräumen (Dateiname =
        // sanitisierte Hauptdomain = Config-Dateiname).
        $credFile = '/etc/letsencrypt/cloudflare-' . $file . '.ini';
        if (is_file($credFile)) {
            shell_exec('sudo rm -f ' . escapeshellarg($credFile) . ' 2>&1');
        }
        shell_exec('sudo systemctl reload nginx 2>&1');
        if ($errors) {
            echo json_encode(['ok' => false, 'error' => 'Konnte nicht löschen: ' . implode(', ', $errors)]);
        } else {
            echo json_encode(['ok' => true]);
        }
        return true;
    }

    // POST: SSL-Zertifikat erneuern via Certbot
    if ($action === 'nginx-renew' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $domain = trim($_POST['domain'] ?? '');
        if (!preg_match('/\A(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}\z/', $domain)) {
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Domain-Name']);
            return true;
        }
        // --force-renewal nur auf ausdrücklichen Wunsch (force=1). Standard ist ein
        // fälligkeitsbasiertes Renew, damit wiederholte Klicks nicht das Let's-Encrypt-
        // Limit (5 identische Zertifikate/Woche) verbrennen.
        $force      = ($_POST['force'] ?? '') === '1';
        $forceArg   = $force ? ' --force-renewal' : '';
        $isWildcard = str_starts_with($domain, '*.');

        // Externe Aufrufe zeitlich begrenzen, sonst hängt der PHP-FPM-Worker bei
        // ACME-/Netzwerkproblemen unbegrenzt. exit 124 = Timeout.
        $run = function (string $cmd): array {
            $lines = []; $rc = 1;
            exec("timeout 180 " . $cmd . " 2>&1", $lines, $rc);
            return [implode("\n", $lines), $rc];
        };
        // certbot liefert bei echtem Fehler einen Exit-Code != 0. "not yet due"
        // beendet sich mit 0 ohne Neuausstellung. Reines String-Matching auf
        // 'renewed' ist falsch ("could not be renewed" enthält den Substring).
        $evalSuccess = function (int $rc, string $out): bool {
            if ($rc !== 0) return false;
            if (str_contains($out, 'could not be renewed') || str_contains($out, 'renewals failed')) return false;
            return true;
        };

        // Primär: bestehende Lineage erneuern — nutzt den gespeicherten Authenticator
        // (z.B. dns-cloudflare) korrekt weiter.
        [$out, $rc] = $run("sudo /usr/bin/certbot renew --cert-name " . escapeshellarg($domain) . $forceArg . " --no-random-sleep-on-renew");
        $notDue  = str_contains($out, 'not yet due') || str_contains($out, 'No renewals were attempted');
        $success = $notDue || $evalSuccess($rc, $out);

        // Fallback auf --nginx NUR für nginx-authentifizierte, nicht-Wildcard-Zertifikate.
        // Sonst würde ein dns-cloudflare-/anderer Authenticator dauerhaft auf HTTP-01
        // umgeschrieben und damit alle künftigen Auto-Renewals zerstört.
        if (!$success && !$isWildcard) {
            $confPath = '/etc/letsencrypt/renewal/' . $domain . '.conf';
            $isNginxAuth = is_readable($confPath)
                && preg_match('/^\s*authenticator\s*=\s*nginx\s*$/mi', (string)@file_get_contents($confPath));
            if ($isNginxAuth) {
                // --cert-name bindet an die bestehende Lineage, sonst kann certbot eine
                // neue/parallele Lineage (domain-0001) anlegen statt die vorhandene zu erneuern.
                [$out, $rc] = $run("sudo /usr/bin/certbot --nginx --cert-name " . escapeshellarg($domain) . " -d " . escapeshellarg($domain) . " --non-interactive --agree-tos --register-unsafely-without-email" . $forceArg);
                $success = $evalSuccess($rc, $out);
            }
        }

        // Frisch erneuertes Zertifikat auch ausliefern: certbot lädt nginx nur bei
        // installer=nginx neu, nicht bei dns-cloudflare-Zertifikaten.
        if ($success && !$notDue) {
            shell_exec("sudo /usr/bin/systemctl reload nginx 2>&1");
        }

        // Kurzer, lesbarer Hinweis für häufige Fehler (volle Ausgabe bleibt in 'output').
        $hint = '';
        if (!$success) {
            if (str_contains($out, 'too many') || stripos($out, 'rate limit') !== false) {
                $hint = "Let's-Encrypt-Limit erreicht — später erneut versuchen.";
            } elseif (str_contains($out, 'No certificate found with name')) {
                $hint = 'Kein Zertifikat mit diesem Namen gefunden.';
            } elseif (str_contains($out, 'DNS problem') || str_contains($out, 'NXDOMAIN')) {
                $hint = 'DNS-Problem: Domain zeigt nicht auf diesen Server.';
            } elseif (str_contains($out, 'File not found')) {
                $hint = 'Credentials-Datei fehlt (z.B. Cloudflare-DNS-Token) — Pfad in /etc/letsencrypt/renewal/<domain>.conf prüfen.';
            } elseif ($rc === 124) {
                $hint = 'Zeitüberschreitung (Timeout) bei certbot.';
            } else {
                $hint = 'Erneuerung fehlgeschlagen.';
            }
        }
        $msg = $notDue ? 'Zertifikat noch gültig (nicht fällig).' : trim($out);
        echo json_encode(['ok' => $success, 'error' => $hint, 'output' => $msg]);
        return true;
    }

    // GET: SSL Health Check — DNS, Zertifikat-Match, Ablauf, IPv4/IPv6
    if ($action === 'ssl-health') {
        $dir = defined('NGINX_SITES_DIR') ? NGINX_SITES_DIR : '/etc/nginx/sites-enabled';
        $serverIps = [];
        // Collect all IPs of this server
        $ipRaw = shell_exec("hostname -I 2>/dev/null") ?? '';
        foreach (preg_split('/\s+/', trim($ipRaw)) as $ip) { if ($ip) $serverIps[] = $ip; }
        $ip6Raw = shell_exec("ip -6 addr show scope global 2>/dev/null | grep -oP 'inet6 \\K[^/]+'") ?? '';
        foreach (preg_split('/\s+/', trim($ip6Raw)) as $ip) { if ($ip) $serverIps[] = $ip; }

        // Known CDN/Proxy IP ranges (CIDR). Source: cloudflare.com/ips
        $cdnRanges = [
            'cloudflare' => [
                // IPv4 (cloudflare.com/ips-v4)
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                // IPv6 (cloudflare.com/ips-v6)
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32', '2c0f:f098::/32',
            ],
        ];
        $detectCdn = function(string $ip) use ($cdnRanges): ?string {
            if (!$ip) return null;
            $ipBin = @inet_pton($ip);
            if ($ipBin === false) return null;
            foreach ($cdnRanges as $name => $ranges) {
                foreach ($ranges as $cidr) {
                    [$net, $bits] = explode('/', $cidr);
                    $netBin = @inet_pton($net);
                    if ($netBin === false || strlen($netBin) !== strlen($ipBin)) continue;
                    $bytes = intdiv((int)$bits, 8);
                    $rem = (int)$bits % 8;
                    if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) continue;
                    if ($rem === 0) return $name;
                    $mask = chr(0xFF << (8 - $rem) & 0xFF);
                    if ((ord($ipBin[$bytes]) & ord($mask)) === (ord($netBin[$bytes]) & ord($mask))) return $name;
                }
            }
            return null;
        };

        $results = [];
        if (is_dir($dir)) {
            foreach (array_diff(scandir($dir), ['.', '..', 'default', 'server-admin']) as $file) {
                $content = file_get_contents("$dir/$file") ?: '';
                preg_match_all('/server_name\s+([^;]+);/', $content, $sn);
                $domains = [];
                foreach ($sn[1] ?? [] as $d) {
                    foreach (preg_split('/\s+/', trim($d)) as $dd) {
                        if ($dd && $dd !== '_') $domains[] = $dd;
                    }
                }
                $domains = array_unique($domains);
                $ssl = (bool)preg_match('/listen\s+443\s+ssl/', $content);
                if (!$ssl || empty($domains)) continue;

                // Detect config issues
                $issues = [];
                $hasIpv6only = (bool)preg_match('/ipv6only=on/', $content);
                if ($hasIpv6only) $issues[] = 'ipv6only_on';

                // Check cert SANs
                $mainDomain = reset($domains);
                $certSans = [];
                $certExpiry = null;
                $certDaysLeft = null;
                $certRaw = shell_exec("echo | timeout 5 openssl s_client -servername " . escapeshellarg($mainDomain) . " -connect 127.0.0.1:443 2>/dev/null | openssl x509 -noout -enddate -ext subjectAltName 2>/dev/null") ?? '';
                if (preg_match('/notAfter=(.+)/', $certRaw, $em)) {
                    $ts = strtotime(trim($em[1]));
                    if ($ts) { $certExpiry = date('Y-m-d', $ts); $certDaysLeft = (int)round(($ts - time()) / 86400); }
                }
                if (preg_match_all('/DNS:([^\s,]+)/', $certRaw, $sm)) $certSans = $sm[1];

                // Check each domain
                foreach ($domains as $domain) {
                    // Skip wildcards for DNS check (can't resolve *.domain)
                    $isWildcard = str_starts_with($domain, '*.');
                    $checkDomain = $isWildcard ? substr($domain, 2) : $domain;

                    // DNS A record
                    $dnsA = trim(shell_exec("dig +short +time=3 +tries=1 A " . escapeshellarg($checkDomain) . " 2>/dev/null") ?? '');
                    $dnsAIps = array_map('trim', array_filter(explode("\n", $dnsA)));
                    $dnsAMatch = false;
                    foreach ($dnsAIps as $ip) { if (in_array($ip, $serverIps, true)) { $dnsAMatch = true; break; } }
                    $dnsACdn = null;
                    if (!$dnsAMatch) {
                        foreach ($dnsAIps as $ip) { $cdn = $detectCdn($ip); if ($cdn) { $dnsACdn = $cdn; break; } }
                    }

                    // DNS AAAA record
                    $dnsAAAA = trim(shell_exec("dig +short +time=3 +tries=1 AAAA " . escapeshellarg($checkDomain) . " 2>/dev/null") ?? '');
                    $dnsAAAAIps = array_map('trim', array_filter(explode("\n", $dnsAAAA)));
                    $dnsAAAAMatch = false;
                    $hasAAAA = !empty($dnsAAAAIps);
                    foreach ($dnsAAAAIps as $ip) { if (in_array($ip, $serverIps, true)) { $dnsAAAAMatch = true; break; } }
                    $dnsAAAACdn = null;
                    if ($hasAAAA && !$dnsAAAAMatch) {
                        foreach ($dnsAAAAIps as $ip) { $cdn = $detectCdn($ip); if ($cdn) { $dnsAAAACdn = $cdn; break; } }
                    }

                    // Cert match — zentrale, wildcard-korrekte Prüfung (*.x deckt genau
                    // EINE Subdomain-Ebene ab, nicht a.b.x).
                    $certMatch = nginxCertCovers($certSans, [$domain]);

                    // IPv4 vs IPv6 cert consistency
                    $v4v6Match = true;
                    if ($hasAAAA && !$isWildcard) {
                        $v4Cert = trim(shell_exec("echo | timeout 7 openssl s_client -servername " . escapeshellarg($domain) . " -connect " . escapeshellarg($dnsAIps[0] ?? '127.0.0.1') . ":443 2>/dev/null | openssl x509 -noout -subject 2>/dev/null") ?? '');
                        foreach ($dnsAAAAIps as $v6) {
                            $v6 = trim($v6);
                            $v6Cert = trim(shell_exec("echo | timeout 7 openssl s_client -servername " . escapeshellarg($domain) . " -connect " . escapeshellarg("[$v6]") . ":443 2>/dev/null | openssl x509 -noout -subject 2>/dev/null") ?? '');
                            if ($v6Cert && $v4Cert && $v6Cert !== $v4Cert) { $v4v6Match = false; break; }
                        }
                    }

                    $results[] = [
                        'domain' => $domain,
                        'file' => $file,
                        'dns_a' => $dnsAMatch,
                        'dns_a_ip' => $dnsAIps[0] ?? '',
                        'dns_a_cdn' => $dnsACdn,
                        'dns_aaaa' => $dnsAAAAMatch,
                        'dns_aaaa_ip' => $dnsAAAAIps[0] ?? '',
                        'dns_aaaa_cdn' => $dnsAAAACdn,
                        'has_aaaa' => $hasAAAA,
                        'ssl_valid' => $certDaysLeft !== null && $certDaysLeft > 0,
                        'ssl_expiry' => $certExpiry,
                        'ssl_days' => $certDaysLeft,
                        'cert_match' => $certMatch,
                        'v4v6_match' => $v4v6Match,
                        'issues' => $issues,
                    ];
                }
            }
        }
        echo json_encode(['ok' => true, 'results' => $results, 'server_ips' => $serverIps]);
        return true;
    }

    // POST: ipv6only=on aus Nginx-Config entfernen
    if ($action === 'ssl-fix-ipv6only' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $file = $_POST['file'] ?? '';
        if (!preg_match('/^[\w.\-]+$/', $file)) { echo json_encode(['error' => 'Invalid file']); return true; }
        $availDir = defined('NGINX_SITES_AVAILABLE') ? NGINX_SITES_AVAILABLE : '/etc/nginx/sites-available';
        $path = "$availDir/$file";
        if (!file_exists($path)) { echo json_encode(['error' => 'File not found']); return true; }
        $prev = @file_get_contents($path);
        if ($prev === false || $prev === '') $prev = @shell_exec('sudo cat ' . escapeshellarg($path) . ' 2>/dev/null') ?: '';
        $content = str_replace('ipv6only=on', '', $prev);
        // Whitespace auf ALLEN listen-Zeilen säubern (auch 'ssl http2', IPv4 + IPv6),
        // nicht nur die enge IPv6-ssl-Variante.
        $content = preg_replace_callback('/^[ \t]*listen\b[^;\n]*;/m', function ($m) {
            $l = preg_replace('/[ \t]{2,}/', ' ', $m[0]); // Mehrfach-Leerzeichen
            return preg_replace('/\s+;/', ';', $l);        // Leerzeichen vor ;
        }, $content);

        // Schreiben: bei root-eigener Datei via sudo cp; Erfolg prüfen statt blind reloaden.
        $written = @file_put_contents($path, $content) !== false;
        if (!$written) {
            $tmpFile = tempnam('/tmp', 'nginx_');
            file_put_contents($tmpFile, $content);
            shell_exec('sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($path) . ' && sudo chmod 644 ' . escapeshellarg($path) . ' 2>&1');
            @unlink($tmpFile);
            $check = @shell_exec('sudo cat ' . escapeshellarg($path) . ' 2>/dev/null') ?: '';
            $written = ($check === $content);
        }
        if (!$written) { echo json_encode(['error' => 'Konnte Config nicht schreiben (Berechtigungen)']); return true; }

        $test = shell_exec('sudo nginx -t 2>&1');
        if (str_contains($test, 'successful')) {
            shell_exec('sudo systemctl reload nginx 2>&1');
            echo json_encode(['ok' => true]);
        } else {
            // Rollback auf den vorherigen Stand, damit nginx lauffähig bleibt.
            if (@file_put_contents($path, $prev) === false) {
                $tmpFile = tempnam('/tmp', 'nginx_');
                file_put_contents($tmpFile, $prev);
                shell_exec('sudo cp ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($path) . ' && sudo chmod 644 ' . escapeshellarg($path) . ' 2>&1');
                @unlink($tmpFile);
            }
            echo json_encode(['error' => 'Nginx config test failed: ' . $test]);
        }
        return true;
    }

    // POST: Nginx Config testen und neu laden
    if ($action === 'nginx-reload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $test = shell_exec('sudo nginx -t 2>&1');
        if (strpos($test, 'successful') === false) {
            echo json_encode(['ok' => false, 'error' => $test]);
            return true;
        }
        shell_exec('sudo systemctl reload nginx 2>&1');
        echo json_encode(['ok' => true]);
        return true;
    }

    return false;
}
