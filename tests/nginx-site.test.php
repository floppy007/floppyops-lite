<?php
// Eigene Zeilen, geteilte Zertifikate. Aufruf: php tests/nginx-site.test.php
require __DIR__ . '/../api/nginx.php';
$ok = 0; $bad = 0;
function check(string $n, bool $c, $i = ''): void { global $ok, $bad; $c ? $ok++ : $bad++; if (!$c) echo "FEHLER: $n " . json_encode($i) . "\n"; }
$base = ['domains' => ['a.example.com'], 'aliases' => ['b.example.com'], 'target' => 'https://10.0.0.5:8443', 'mainDomain' => 'a.example.com'];
foreach ([['ssl' => false], ['ssl' => true, 'forceSsl' => true, 'ws' => true, 'timeout' => 60, 'maxUpload' => 0], ['stage' => true, 'maxUpload' => 10]] as $o) {
    $l = nginxCustomLines(nginxBuildSiteConfig($base + $o));
    check('vom Panel erzeugte Config hat keine eigenen Zeilen', $l === [], $l);
}
$certbot = "server {\n    listen [::]:443 ssl ipv6only=on; # managed by Certbot\n    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem; # managed by Certbot\n    if (\$host = a.example.com) {\n        return 301 https://\$host\$request_uri;\n    } # managed by Certbot\n    return 404; # managed by Certbot\n}\n";
check('von certbot ergänzte Zeilen zählen nicht', nginxCustomLines($certbot) === [], nginxCustomLines($certbot));
$own = "server {\n    listen 10.0.0.1:443 ssl;\n    location /api/ {\n        proxy_set_header X-Mein wert;\n        auth_basic \"x\";\n    }\n    # nur Notiz\n}\n";
check('eigene Zeilen werden gefunden', count(nginxCustomLines($own)) === 4, nginxCustomLines($own));
$values = "ssl_certificate /etc/ssl/eigen.pem;\nproxy_pass http://10.0.0.5:80/app/;\nproxy_set_header Host fest.example.com;\nreturn 301 https://shop.example.com/neu;\n";
check('eigene Werte bekannter Direktiven werden gefunden', count(nginxCustomLines($values)) === 4, nginxCustomLines($values));

$d = sys_get_temp_dir() . '/lite-ng-' . getmypid(); mkdir($d);
file_put_contents("$d/a", 'ssl_certificate /etc/letsencrypt/live/alt.example.com/fullchain.pem;');
check('nur die eigene Site nutzt das Zertifikat', !nginxCertInUse('alt.example.com', 'a', [$d, "$d/fehlt"]));
file_put_contents("$d/b", 'ssl_certificate /etc/letsencrypt/live/alt.example.com/fullchain.pem;');
check('zweite Site nutzt es noch', nginxCertInUse('alt.example.com', 'a', [$d]));
check('ähnlicher Name zählt nicht', !nginxCertInUse('lt.example.com', 'a', [$d]));
shell_exec('rm -r ' . escapeshellarg($d));
echo "$ok bestanden, $bad fehlgeschlagen\n";
exit($bad ? 1 : 0);
