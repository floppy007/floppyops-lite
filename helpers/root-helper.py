#!/usr/bin/python3 -I
"""FloppyOps Lite root helper.

Installed as /usr/local/libexec/floppyops-lite/root-helper (root:root 0755).
The panel (www-data) may run it through sudo with any arguments; this file is
the only place that decides what that allows.

    root-helper VERB [ARGS...]      file content, if any, comes on stdin

Rules for every verb:
  * arguments are checked against fixed patterns, number ranges or lists;
    anything else is rejected with exit code 2 and a message on stderr
  * target paths are built here from checked names, never taken from the caller
  * tools run with a fixed absolute path, an argument list (no shell) and a
    clean environment
  * files are written atomically (temp file in the same directory + rename)
    with a fixed owner and mode
  * content that ends up in root-executed configuration (nginx sites,
    WireGuard hooks, PVE guest configs) is checked here as well, even if the
    PHP side checked it already

Tests: tests/root-helper.test.py. FLOPPYOPS_ROOT_HELPER_TEST_ROOT redirects
all paths and binaries into a fake root; it is ignored when the helper runs
through sudo.
"""

import grp
import ipaddress
import json
import os
import random
import re
import shlex
import stat
import subprocess
import sys
import tempfile
import time
import uuid

MAX_STDIN = 1024 * 1024
MAX_ARG = 4096
CERTBOT_TIMEOUT = 180
EXIT_REJECT = 2


# ── Test mode ─────────────────────────────────────────────
def _test_root():
    root = os.environ.get('FLOPPYOPS_ROOT_HELPER_TEST_ROOT', '')
    if not root:
        return None
    # Started through sudo: never honour the override (sudoers env_reset
    # drops it as well; this is the second lock).
    for var in ('SUDO_USER', 'SUDO_UID', 'SUDO_GID', 'SUDO_COMMAND'):
        if os.environ.get(var):
            return None
    if not os.path.isabs(root) or not os.path.isdir(root):
        return None
    return os.path.realpath(root)


TEST_ROOT = _test_root()


def P(path):
    """Filesystem path (inside the fake root in test mode)."""
    return TEST_ROOT + path if TEST_ROOT else path


BIN_CANDIDATES = {
    'apt-get': ['/usr/bin/apt-get'],
    'certbot': ['/usr/bin/certbot'],
    'fail2ban-client': ['/usr/bin/fail2ban-client'],
    'iptables': ['/usr/sbin/iptables', '/sbin/iptables'],
    'journalctl': ['/usr/bin/journalctl', '/bin/journalctl'],
    'nginx': ['/usr/sbin/nginx', '/sbin/nginx'],
    'pct': ['/usr/sbin/pct'],
    'pvesh': ['/usr/bin/pvesh'],
    'sysctl': ['/usr/sbin/sysctl', '/sbin/sysctl'],
    'systemd-run': ['/usr/bin/systemd-run'],
    'systemctl': ['/usr/bin/systemctl', '/bin/systemctl'],
    'wg': ['/usr/bin/wg'],
    'zfs': ['/usr/sbin/zfs', '/sbin/zfs'],
    'zpool': ['/usr/sbin/zpool', '/sbin/zpool'],
}


def binary(name):
    if TEST_ROOT:
        return os.path.join(TEST_ROOT, 'bin', name)
    for cand in BIN_CANDIDATES[name]:
        if os.path.isfile(cand) and os.access(cand, os.X_OK):
            return cand
    return BIN_CANDIDATES[name][0]


def clean_env(extra=None):
    env = {
        'PATH': '/usr/sbin:/usr/bin:/sbin:/bin',
        'HOME': '/root',
        'LC_ALL': 'C',
        'LANG': 'C',
    }
    if extra:
        env.update(extra)
    if TEST_ROOT:
        env['FLOPPYOPS_ROOT_HELPER_TEST_ROOT'] = TEST_ROOT
    return env


# ── Output and errors ─────────────────────────────────────
class Reject(Exception):
    pass


def reject(msg):
    raise Reject(msg)


def emit_json(data, code=0):
    sys.stdout.write(json.dumps(data, ensure_ascii=False) + '\n')
    sys.stdout.flush()
    sys.exit(code)


# ── Running tools ─────────────────────────────────────────
def run(argv, merge=True, timeout=None, data=None, env=None):
    """Run a tool, return (rc, stdout, stderr). rc 124 on timeout."""
    try:
        proc = subprocess.run(
            argv,
            input=data,
            stdin=None if data is not None else subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT if merge else subprocess.PIPE,
            env=env or clean_env(),
            cwd='/',
            timeout=timeout,
            close_fds=True,
            shell=False,
        )
    except subprocess.TimeoutExpired as exc:
        out = exc.stdout or b''
        return 124, out.decode('utf-8', 'replace') + '\nTimeout nach %ds\n' % timeout, ''
    except OSError as exc:
        return 127, '', '%s: %s\n' % (argv[0], exc.strerror)
    out = proc.stdout.decode('utf-8', 'replace')
    err = '' if merge else proc.stderr.decode('utf-8', 'replace')
    return proc.returncode, out, err


def run_passthrough(argv, env=None, timeout=None):
    """Run a tool with the helper's stdout/stderr (streams into logs), exit with its code."""
    sys.stdout.flush()
    sys.stderr.flush()
    try:
        proc = subprocess.run(argv, stdin=subprocess.DEVNULL, env=env or clean_env(),
                              cwd='/', close_fds=True, shell=False, timeout=timeout)
    except subprocess.TimeoutExpired:
        sys.stderr.write('Timeout nach %ds\n' % timeout)
        sys.exit(124)
    except OSError as exc:
        sys.stderr.write('%s: %s\n' % (argv[0], exc.strerror))
        sys.exit(127)
    sys.exit(proc.returncode)


def finish(rc, out, err=''):
    sys.stdout.write(out)
    if err:
        sys.stderr.write(err)
    sys.stdout.flush()
    sys.exit(rc)


# ── Files ─────────────────────────────────────────────────
def www_gid():
    try:
        return grp.getgrnam('www-data').gr_gid
    except KeyError:
        return 33


def atomic_write(path, data, mode=0o644, uid=0, gid=0, set_owner=True):
    if isinstance(data, str):
        data = data.encode('utf-8', 'surrogateescape')
    if os.path.islink(path):
        reject('Ziel ist ein Symlink: %s' % path)
    if os.path.isdir(path):
        reject('Ziel ist ein Verzeichnis: %s' % path)
    directory = os.path.dirname(path)
    fd, tmp = tempfile.mkstemp(prefix='.floppyops-', dir=directory)
    try:
        view = memoryview(data)
        while view:
            n = os.write(fd, view)
            view = view[n:]
        if set_owner:
            try:
                os.fchown(fd, uid, gid)
            except PermissionError:
                if not TEST_ROOT:
                    raise
            os.fchmod(fd, mode)
        os.fsync(fd)
        os.close(fd)
        fd = -1
        os.rename(tmp, path)
    except BaseException:
        if fd >= 0:
            os.close(fd)
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise


def read_text(path):
    with open(path, 'rb') as fh:
        return fh.read().decode('utf-8', 'surrogateescape')


def read_stdin(limit=MAX_STDIN):
    data = sys.stdin.buffer.read(limit + 1)
    if len(data) > limit:
        reject('Eingabe zu groß (max. %d Bytes)' % limit)
    return data.decode('utf-8', 'surrogateescape')


def backup_and_write(path, new_content):
    """Write a system file with a timestamped copy next to it (like cp + cp before)."""
    try:
        st = os.stat(path)
        old = read_text(path)
    except FileNotFoundError:
        reject('Datei fehlt: %s' % path)
    if old == new_content:
        return None
    backup = path + '.bak-' + time.strftime('%Y%m%d-%H%M%S')
    n = 1
    while os.path.lexists(backup):  # never overwrite a backup from the same second
        backup = '%s.bak-%s-%d' % (path, time.strftime('%Y%m%d-%H%M%S'), n)
        n += 1
    atomic_write(backup, old, mode=stat.S_IMODE(st.st_mode))
    atomic_write(path, new_content, mode=stat.S_IMODE(st.st_mode))
    return backup


def strip_root(path):
    """Path as the caller sees it (without the fake root in test mode)."""
    if TEST_ROOT and path and path.startswith(TEST_ROOT):
        return path[len(TEST_ROOT):]
    return path


# ── Validation ────────────────────────────────────────────
CTRL_RE = re.compile(r'[\x00-\x1f\x7f]')


def check(value, pattern, what):
    if not isinstance(value, str) or not re.fullmatch(pattern, value):
        reject('Ungültig: %s' % what)
    return value


def choice(value, options, what):
    if value not in options:
        reject('Ungültig: %s (erlaubt: %s)' % (what, ', '.join(options)))
    return value


def int_range(value, lo, hi, what):
    if not isinstance(value, str) or not re.fullmatch(r'0|[1-9][0-9]{0,9}', value):
        reject('Ungültig: %s' % what)
    n = int(value)
    if n < lo or n > hi:
        reject('Ungültig: %s (%d-%d)' % (what, lo, hi))
    return n


def nargs(args, lo, hi=None):
    hi = lo if hi is None else hi
    if len(args) < lo or len(args) > hi:
        reject('Falsche Anzahl Argumente')


def valid_ip(value, version=None, allow_prefix=False, max_prefix=None):
    if '%' in value:
        return False
    parts = value.split('/', 1)
    try:
        addr = ipaddress.ip_address(parts[0])
    except ValueError:
        return False
    if version and addr.version != version:
        return False
    if len(parts) == 2:
        if not allow_prefix or not re.fullmatch(r'[0-9]{1,3}', parts[1]):
            return False
        limit = max_prefix if max_prefix is not None else (32 if addr.version == 4 else 128)
        if int(parts[1]) > limit:
            return False
    return True


def valid_cidr(item):
    """wgValidCidr: IP with optional /digits."""
    item = item.strip()
    if item == '' or re.search(r'\s', item):
        return False
    parts = item.split('/', 1)
    if not valid_ip(parts[0]):
        return False
    if len(parts) == 2 and not re.fullmatch(r'[0-9]{1,3}', parts[1]):
        return False
    return True


def valid_cidr_list(value):
    value = value.strip()
    if value == '':
        return False
    return all(valid_cidr(i) for i in re.split(r'\s*,\s*', value))


DOMAIN_RE = r'(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}'
CERTNAME_RE = r'(\*\.)?[A-Za-z0-9][A-Za-z0-9._-]{0,252}'
SITE_RE = r'[A-Za-z0-9_][A-Za-z0-9._-]{0,199}'
IFNAME_RE = r'[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,14}'
WG_IFACE_RE = r'[A-Za-z0-9][A-Za-z0-9_.-]{0,14}'
WG_KEY_RE = r'[A-Za-z0-9+/]{43}='
NODE_RE = r'[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*'
VMID_RE = r'[1-9][0-9]{2,8}'
ZFS_COMP = r'[A-Za-z0-9_.:-]+'
DATASET_RE = r'[A-Za-z0-9][A-Za-z0-9_.:-]*(?:/[A-Za-z0-9_:-][A-Za-z0-9_.:-]*)*'
SNAPPART_RE = r'[A-Za-z0-9_.:-](?:[A-Za-z0-9_.: -]*[A-Za-z0-9_.:-])?'
SNAPSHOT_RE = DATASET_RE + '@' + SNAPPART_RE
IPV4_CIDR_RE = r'[0-9]{1,3}(?:\.[0-9]{1,3}){3}/[0-9]{1,2}'


def dataset(value, what='Dataset'):
    check(value, DATASET_RE, what)
    if len(value) > 255:
        reject('Ungültig: %s (zu lang)' % what)
    return value


def snapshot(value):
    check(value, SNAPSHOT_RE, 'Snapshot')
    if len(value) > 255:
        reject('Ungültig: Snapshot (zu lang)')
    return value


def ipv4_cidr(value, what):
    check(value, IPV4_CIDR_RE, what)
    try:
        ipaddress.ip_network(value, strict=False)
    except ValueError:
        reject('Ungültig: %s' % what)
    return value


# ══════════════════════════════════════════════════════════
# Cron (auto updates)
# ══════════════════════════════════════════════════════════
CRON_FILES = {
    'app': '/etc/cron.d/floppyops-lite-app-update',
    'system': '/etc/cron.d/floppyops-lite-update',
}
OLD_DAILY = {
    'app': '/etc/cron.daily/floppyops-lite-app-update',
    'system': '/etc/cron.daily/floppyops-lite-update',
}
LITE_UPDATER = '/usr/local/sbin/floppyops-lite-update'


def remove_file(path):
    if os.path.islink(path) or os.path.isfile(path):
        os.unlink(path)


def v_cron_set(args):
    nargs(args, 3)
    kind = choice(args[0], ['app', 'system'], 'Cron-Art')
    hour = int_range(args[1], 0, 23, 'Stunde')
    day = int_range(args[2], 0, 7, 'Wochentag')
    day_field = '*' if day == 0 else str(day)
    if kind == 'app':
        if not os.path.isfile(P(LITE_UPDATER)):
            reject('Signierter Updater fehlt: %s' % LITE_UPDATER)
        content = ('# FloppyOps Lite App Auto-Update (signed releases only)\n'
                   '0 %d * * %s root %s --cron > /var/log/floppyops-lite-app-update.log 2>&1\n'
                   % (hour, day_field, LITE_UPDATER))
    else:
        content = ('# FloppyOps Lite Auto-Update\n'
                   '0 %d * * %s root ( apt-get update -qq && DEBIAN_FRONTEND=noninteractive '
                   'apt-get dist-upgrade -y -qq %s && apt-get autoremove -y -qq ) > '
                   '/var/log/floppyops-lite-update.log 2>&1\n' % (hour, day_field, ' '.join(DPKG_KEEP_CONF)))
    atomic_write(P(CRON_FILES[kind]), content, 0o644)
    remove_file(P(OLD_DAILY[kind]))
    emit_json({'ok': True, 'path': CRON_FILES[kind]})


def v_cron_remove(args):
    nargs(args, 1)
    kind = choice(args[0], ['app', 'system'], 'Cron-Art')
    remove_file(P(CRON_FILES[kind]))
    remove_file(P(OLD_DAILY[kind]))
    emit_json({'ok': True})


# ══════════════════════════════════════════════════════════
# apt
# ══════════════════════════════════════════════════════════
APT_SOURCES = '/etc/apt/sources.list.d'
APT_PACKAGES = {
    'certbot-nginx': ['certbot', 'python3-certbot-nginx'],
    'certbot-dns-cloudflare': ['python3-certbot-dns-cloudflare'],
    'zfs-auto-snapshot': ['zfs-auto-snapshot'],
}
PVE_URL = 'http://download.proxmox.com/debian/pve'
PVE_KEYRING = '/usr/share/keyrings/proxmox-archive-keyring.gpg'
REPO_FILE_RE = r'[A-Za-z0-9][A-Za-z0-9._-]{0,100}\.(?:list|sources)'
CODENAME_RE = r'[a-z]{2,20}'


def apt_env():
    return clean_env({'DEBIAN_FRONTEND': 'noninteractive'})


def v_apt_update(args):
    nargs(args, 0, 1)
    argv = [binary('apt-get'), 'update']
    if args:
        choice(args[0], ['quiet'], 'Option')
        argv.append('-qq')
    run_passthrough(argv, env=apt_env())


# Keep locally changed config files (new version is put next to them as
# .dpkg-dist). Without this dpkg asks, and with no terminal it aborts.
DPKG_KEEP_CONF = ['-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold']
APT_UPGRADE_UNIT = 'floppyops-lite-apt-upgrade'
APT_UPGRADE_STATE = '/var/lib/floppyops-lite/apt-upgrade.json'
APT_UPGRADE_LOG = '/var/log/floppyops-lite-apt-upgrade.log'


def apt_upgrade_state(**state):
    os.makedirs(P(os.path.dirname(APT_UPGRADE_STATE)), mode=0o755, exist_ok=True)
    atomic_write(P(APT_UPGRADE_STATE), json.dumps(state), 0o644)


def v_apt_upgrade_start(args):
    """Start the upgrade as its own systemd unit. As a child of php-fpm it would
    be killed as soon as the upgrade restarts php-fpm, in the middle of dpkg."""
    nargs(args, 0)
    rc, out, _ = run([binary('systemctl'), 'is-active', APT_UPGRADE_UNIT + '.service'])
    if out.strip() in ('active', 'activating', 'deactivating', 'reloading'):
        emit_json({'ok': True, 'started': False})
        return
    started = int(time.time())
    apt_upgrade_state(running=True, ok=None, output='', started_at=started)
    rc, out, err = run([binary('systemd-run'), '--unit', APT_UPGRADE_UNIT, '--collect', '--quiet', '--no-block',
                        os.path.realpath(__file__), 'apt-upgrade-run'])
    if rc != 0:
        msg = 'Update konnte nicht gestartet werden: ' + (err or out).strip()[:300]
        apt_upgrade_state(running=False, ok=False, output=msg, started_at=started, finished_at=int(time.time()))
        reject(msg)
    emit_json({'ok': True, 'started': True})


def v_apt_upgrade_run(args):
    """The upgrade itself, called by the unit from apt-upgrade-start."""
    nargs(args, 0)
    started = int(time.time())
    apt_upgrade_state(running=True, ok=None, output='', started_at=started)
    rc, failed = 0, ''
    path = P(APT_UPGRADE_LOG)
    if os.path.islink(path):
        reject('Log ist ein Symlink')
    with open(path, 'w') as log:
        os.fchmod(log.fileno(), 0o644)
        for argv in (['dist-upgrade', '-y'] + DPKG_KEEP_CONF, ['autoremove', '-y']):
            log.write('== apt-get %s ==\n' % argv[0])
            log.flush()
            rc = subprocess.run([binary('apt-get')] + argv, stdin=subprocess.DEVNULL, stdout=log,
                                stderr=subprocess.STDOUT, env=apt_env(), cwd='/').returncode
            if rc != 0:
                failed = 'apt-get %s endete mit Fehler %d' % (argv[0], rc)
                break
    apt_upgrade_state(running=False, ok=rc == 0, output=failed, started_at=started, finished_at=int(time.time()))
    sys.exit(rc)


def v_apt_install(args):
    nargs(args, 1)
    key = choice(args[0], sorted(APT_PACKAGES), 'Paket')
    run_passthrough([binary('apt-get'), 'install', '-y'] + APT_PACKAGES[key], env=apt_env())


def repo_path(name):
    check(name, REPO_FILE_RE, 'Repository-Datei')
    return P(APT_SOURCES + '/' + name)


def v_apt_repo_toggle(args):
    nargs(args, 2)
    path = repo_path(args[0])
    enable = choice(args[1], ['on', 'off'], 'Zustand') == 'on'
    if os.path.islink(path) or not os.path.isfile(path):
        reject('Datei nicht gefunden: %s' % strip_root(path))
    content = read_text(path)
    if path.endswith('.sources'):
        content = re.sub(r'^Enabled:\s*(yes|no)\s*\n?', '', content, flags=re.M | re.I)
        content = 'Enabled: ' + ('yes' if enable else 'no') + '\n' + content.strip(' \t\n\r\0\x0b') + '\n'
    elif enable:
        # Mirror of "off": only lines that are commented-out deb/deb-src
        # entries come back, other comments stay comments. (.sources files
        # are switched with the Enabled: field above.)
        content = re.sub(r'^#\s*(?=(?:deb|deb-src)\s)', '', content, flags=re.M)
    else:
        content = re.sub(r'^(?!#)(.+)', lambda m: '# ' + m.group(1), content, flags=re.M)
    atomic_write(path, content, 0o644)
    emit_json({'ok': True, 'path': strip_root(path)})


def pve_repo_content(codename, component, deb822):
    if deb822:
        return ('Enabled: yes\nTypes: deb\nURIs: %s\nSuites: %s\nComponents: %s\nSigned-By: %s\n'
                % (PVE_URL, codename, component, PVE_KEYRING))
    return 'deb %s %s %s\n' % (PVE_URL, codename, component)


def v_apt_repo_create(args):
    nargs(args, 2)
    component = choice(args[0], ['pve-enterprise', 'pve-no-subscription'], 'Komponente')
    codename = check(args[1], CODENAME_RE, 'Codename')
    deb822 = codename == 'trixie'
    name = 'pve-' + component.replace('pve-', '') + ('.sources' if deb822 else '.list')
    path = P(APT_SOURCES + '/' + name)
    atomic_write(path, pve_repo_content(codename, component, deb822), 0o644)
    emit_json({'ok': True, 'file': name})


def v_apt_repo_nosub(args):
    nargs(args, 1)
    codename = check(args[0], CODENAME_RE, 'Codename')
    deb822 = codename == 'trixie'
    name = 'proxmox.sources' if deb822 else 'pve-no-subscription.list'
    atomic_write(P(APT_SOURCES + '/' + name), pve_repo_content(codename, 'pve-no-subscription', deb822), 0o644)
    emit_json({'ok': True, 'file': name})


def v_apt_repo_ceph_nosub(args):
    nargs(args, 2)
    path = repo_path(args[0])
    codename = check(args[1], CODENAME_RE, 'Codename')
    if not path.endswith('.sources') or os.path.islink(path) or not os.path.isfile(path):
        reject('Keine .sources-Datei: %s' % args[0])
    content = read_text(path)
    if 'enterprise.proxmox.com/debian/ceph-' not in content:
        reject('Kein Ceph-Enterprise-Repository in %s' % args[0])
    ceph = ''
    m = re.search(r'^URIs:\s*\S*/debian/(ceph-[^\s]+)\s*$', content, flags=re.M | re.I)
    if m:
        ceph = m.group(1).strip()
    if not ceph:
        reject('Ceph-Repository-Name in %s nicht erkennbar, Datei bleibt unverändert' % args[0])
    if not re.fullmatch(r'ceph-[A-Za-z0-9.-]{1,40}', ceph):
        reject('Unerwarteter Ceph-Repository-Name')
    new = ('Enabled: yes\nTypes: deb\nURIs: http://download.proxmox.com/debian/%s\nSuites: %s\n'
           'Components: no-subscription\nSigned-By: %s\n' % (ceph, codename, PVE_KEYRING))
    atomic_write(path, new, 0o644)
    emit_json({'ok': True, 'file': args[0]})


# ══════════════════════════════════════════════════════════
# nginx sites
# ══════════════════════════════════════════════════════════
SITES_AVAIL = '/etc/nginx/sites-available'
SITES_EN = '/etc/nginx/sites-enabled'
PANEL_ROOT_DEFAULT = '/var/www/server-admin'


def tokenize_nginx(content):
    """Port of nginxTokenizeDirectives (api/nginx.php). None on unbalanced quotes."""
    directives = []
    args = []
    n = len(content)
    i = 0

    def unescape(tok):
        def repl(m):
            c = m.group(1)
            return {'"': '"', "'": "'", '\\': '\\', 't': '\t', 'r': '\r', 'n': '\n'}.get(c, m.group(0))
        return re.sub(r'\\(.)', repl, tok, flags=re.S)

    while i < n:
        ch = content[i]
        if ch in ' \t\r\n':
            i += 1
            continue
        if ch == '#':
            nl = content.find('\n', i)
            i = n if nl < 0 else nl + 1
            continue
        if ch in ';{}':
            if args:
                directives.append(args)
                args = []
            i += 1
            continue
        if ch in '"\'':
            quote = ch
            tok = ''
            i += 1
            closed = False
            while i < n:
                c = content[i]
                if c == '\\' and i + 1 < n:
                    tok += c + content[i + 1]
                    i += 2
                    continue
                if c == quote:
                    closed = True
                    i += 1
                    break
                tok += c
                i += 1
            if not closed:
                return None
            args.append(unescape(tok))
            continue
        tok = ''
        while i < n:
            c = content[i]
            if c == '\\' and i + 1 < n:
                tok += c + content[i + 1]
                i += 2
                continue
            if c == '$' and i + 1 < n and content[i + 1] == '{':
                end = content.find('}', i)
                if end < 0:
                    return None
                tok += content[i:end + 1]
                i = end + 1
                continue
            if c in ' \t\r\n;{}':
                break
            tok += c
            i += 1
        args.append(unescape(tok))
    if args:
        directives.append(args)
    return directives


NGINX_INCLUDE_ALLOWED = {
    '/etc/letsencrypt/options-ssl-nginx.conf',
    'fastcgi_params', '/etc/nginx/fastcgi_params',
    'proxy_params', '/etc/nginx/proxy_params',
    'uwsgi_params', '/etc/nginx/uwsgi_params',
    'scgi_params', '/etc/nginx/scgi_params',
    'mime.types', '/etc/nginx/mime.types',
}
# The site files are loaded by the nginx master, which runs as root. The
# validator is a denylist for directive names (sites are hand-edited and may
# use any reverse-proxy/static directive) plus strict checks for every
# directive that makes the master open, create or load a file or socket:
# listen, include, logs, TLS key material. Directives the panel never
# generates and that load code or files in the master are refused outright.
NGINX_DENY_EXACT = {
    'load_module', 'log_format', 'ssl_engine', 'ssl_conf_command', 'env', 'user',
    'pid', 'lock_file', 'working_directory', 'google_perftools_profiles', 'perl',
    'perl_modules', 'perl_require', 'perl_set',
    # main-context process settings
    'daemon', 'master_process', 'worker_processes', 'worker_rlimit_core',
    'worker_rlimit_nofile', 'debug_points', 'thread_pool',
    # modules that read files when the configuration is loaded
    'xslt_stylesheet', 'xml_entities', 'geoip_country', 'geoip_city', 'geoip_org',
    'geoip2', 'modsecurity', 'modsecurity_rules', 'modsecurity_rules_file',
    'modsecurity_rules_remote', 'pagespeed', 'vhost_traffic_status_dump',
    'auth_jwt_key_file', 'state', 'keyval_zone', 'acme_issuer', 'acme_certificate',
    'acme_shared_zone', 'account_key', 'state_path',
}
NGINX_DENY_PREFIX = ('lua_', 'perl_', 'js_', 'mruby_', 'wasm_', 'passenger_', 'ip2location',
                     'ip2proxy', 'geoip2_', 'acme_', 'modsecurity_', 'otel_exporter')

# Directives whose file arguments the master reads as root.
NGINX_FILE_DIRECTIVE_RE = re.compile(
    r'(?:proxy_|grpc_|uwsgi_)?ssl_(?:certificate|certificate_key|password_file|dhparam|'
    r'trusted_certificate|client_certificate|crl|stapling_file|session_ticket_key)')
NGINX_FILE_PREFIXES = ('/etc/letsencrypt/', '/etc/ssl/', '/etc/nginx/ssl/')
NGINX_PVE_CERT_RE = re.compile(
    r'/etc/pve/(?:local|nodes/[A-Za-z0-9.-]+)/(?:pve-ssl|pveproxy-ssl)\.(?:pem|key)|/etc/pve/pve-root-ca\.pem')

NGINX_LISTEN_FLAG_RE = re.compile(
    r'ssl|http2|quic|default_server|default|reuseport|proxy_protocol|deferred|bind|'
    r'ipv6only=(?:on|off)|backlog=-?[0-9]{1,9}|fastopen=[0-9]{1,9}|'
    r'(?:rcvbuf|sndbuf)=[0-9]{1,9}[kKmM]?|so_keepalive=(?:on|off|[0-9]*[smh]?:[0-9]*[smh]?:[0-9]*)')

SYSTEM_LOG_DIR = '/var/log/nginx'


def nginx_include_ok(target):
    if target in NGINX_INCLUDE_ALLOWED:
        return True
    return bool(re.fullmatch(r'(?:/etc/nginx/)?snippets/[A-Za-z0-9_-][A-Za-z0-9._-]*\.conf', target)) \
        and '..' not in target


def nginx_log_ok(path):
    return bool(re.fullmatch(r'/var/log/nginx/[A-Za-z0-9_-][A-Za-z0-9._-]*', path)) and '..' not in path


def nginx_log_dir_safe():
    """The master opens log files as root: the directory must not be
    replaceable or writable by anyone but root."""
    try:
        st = os.lstat(P(SYSTEM_LOG_DIR))
    except OSError:
        return False
    if not stat.S_ISDIR(st.st_mode) or st.st_mode & 0o022:
        return False
    return st.st_uid == 0 or bool(TEST_ROOT and st.st_uid == os.geteuid())


def nginx_port_ok(value):
    return bool(re.fullmatch(r'[1-9][0-9]{0,4}', value)) and int(value) <= 65535


def nginx_listen_addr_ok(addr):
    """[addr:]port with IPv4, [IPv6] or *, or a bare port / address."""
    if nginx_port_ok(addr):
        return True
    m = re.fullmatch(r'(\*|[0-9.]+|\[[0-9A-Fa-f:.]+\])(?::([0-9]+))?', addr)
    if not m:
        return False
    host, port = m.group(1), m.group(2)
    if port is not None and not nginx_port_ok(port):
        return False
    if host == '*':
        return port is not None
    if host.startswith('['):
        return valid_ip(host[1:-1], 6)
    return valid_ip(host, 4)


def nginx_file_ok(value):
    """Path argument of a TLS file directive: a real file path under the
    known certificate directories (after resolving symlinks and ..)."""
    if not value or '$' in value or ':' in value.split('/', 1)[0]:
        return False
    path = value if value.startswith('/') else '/etc/nginx/' + value
    real = os.path.realpath(P(path))
    if TEST_ROOT:
        if not real.startswith(TEST_ROOT + '/'):
            return False
        real = real[len(TEST_ROOT):]
    if any(real.startswith(prefix) for prefix in NGINX_FILE_PREFIXES):
        return True
    return bool(NGINX_PVE_CERT_RE.fullmatch(real))


def panel_roots():
    roots = {PANEL_ROOT_DEFAULT}
    try:
        with open(P('/etc/floppyops-lite/install-dir')) as fh:
            line = fh.readline().strip()
        if re.fullmatch(r'/[A-Za-z0-9._/-]+', line):
            roots.add(line.rstrip('/'))
    except OSError:
        pass
    return roots


def _under(path, root):
    return path == root or path.startswith(root + '/')


def nginx_points_into_panel(value):
    """True if a root/alias argument may serve files from a panel install root."""
    roots = set()
    for r in panel_roots():
        roots.add(os.path.normpath(r))
        real = os.path.realpath(P(r))
        roots.add(strip_root(real) if TEST_ROOT else real)
    if '$' in value:
        # Unknown at runtime: refuse if the fixed part could still lead into a panel root.
        fixed = value.split('$', 1)[0]
        return any(r.startswith(fixed) or _under(fixed.rstrip('/'), r) for r in roots)
    path = value if value.startswith('/') else '/etc/nginx/' + value
    candidates = {os.path.normpath(path)}
    real = os.path.realpath(P(path))
    candidates.add(strip_root(real) if TEST_ROOT else real)
    return any(_under(c, r) for c in candidates for r in roots)


def validate_nginx_site(content):
    """Port of nginxValidateSiteConfig, plus checks the PHP side does not
    have (listen, TLS file paths, root/alias into the panel, log directory).
    None if fine, else the reason."""
    if '\0' in content:
        return 'Config enthaelt NUL-Bytes'
    directives = tokenize_nginx(content)
    if directives is None:
        return 'Config enthaelt unbalancierte Anfuehrungszeichen'
    for d in directives:
        name = d[0].lower()
        args = d[1:]
        if (name in NGINX_DENY_EXACT or '_by_lua' in name or name.startswith(NGINX_DENY_PREFIX)
                or re.search(r'_(?:temp|cache)_path\Z', name)):
            return "Direktive '%s' ist im Editor nicht erlaubt" % d[0]
        if name == 'include':
            if len(args) != 1 or not nginx_include_ok(args[0]):
                return "include '%s' ist nicht erlaubt" % ' '.join(args)
            continue
        if name == 'listen':
            if not args or not nginx_listen_addr_ok(args[0]):
                return "listen '%s': nur [Adresse:]Port erlaubt (IPv4, [IPv6], *), keine unix:-Sockets" \
                    % ' '.join(args)
            for extra in args[1:]:
                if not NGINX_LISTEN_FLAG_RE.fullmatch(extra):
                    return "listen: Parameter '%s' ist nicht erlaubt" % extra
            continue
        if name in ('access_log', 'error_log'):
            if not args:
                return '%s ohne Ziel ist nicht erlaubt' % d[0]
            if args[0] == 'off' and len(args) == 1:
                continue
            if not nginx_log_ok(args[0]):
                return '%s darf nur nach /var/log/nginx/ schreiben (oder off)' % d[0]
            if not nginx_log_dir_safe():
                return ('%s: /var/log/nginx muss root gehören und darf nicht für Gruppe/andere '
                        'beschreibbar sein' % d[0])
            for k, extra in enumerate(args[1:]):
                if name == 'error_log':
                    if k == 0 and extra in ('debug', 'info', 'notice', 'warn', 'error', 'crit', 'alert', 'emerg'):
                        continue
                else:
                    if k == 0 and extra == 'combined':
                        continue
                    if re.fullmatch(r'(?:buffer=\d+[kKmM]?|flush=\d+[smhd]?|gzip(?:=\d)?)', extra):
                        continue
                return "%s: Parameter '%s' ist nicht erlaubt" % (d[0], extra)
            continue
        if NGINX_FILE_DIRECTIVE_RE.fullmatch(name):
            if not args:
                return '%s ohne Datei ist nicht erlaubt' % d[0]
            for a in args:
                if not nginx_file_ok(a):
                    return ('%s: nur Dateien unter /etc/letsencrypt/, /etc/ssl/, /etc/nginx/ssl/ '
                            'oder die PVE-Zertifikate erlaubt' % d[0])
            continue
        if name in ('root', 'alias'):
            if len(args) != 1:
                return '%s braucht genau einen Pfad' % d[0]
            if nginx_points_into_panel(args[0]):
                return '%s darf nicht auf das Panel-Verzeichnis zeigen' % d[0]
    return None


def is_panel_vhost(name, existing):
    """Port of nginxIsPanelVhost."""
    if name in ('default', 'server-admin', 'server-admin-ssl'):
        return True
    if 'floppyops-lite-deny.conf' in existing:
        return True
    for root in panel_roots():
        if re.search(r'^\s*root\s+' + re.escape(root) + r'/?\s*;', existing, flags=re.M):
            return True
    return False


def site_name(value):
    check(value, SITE_RE, 'Site-Name')
    return value


def site_target(name):
    """Same choice as the PHP side: sites-available if it exists, else a plain
    file in sites-enabled, else a new file in sites-available."""
    avail = P(SITES_AVAIL + '/' + name)
    enabled = P(SITES_EN + '/' + name)
    if os.path.lexists(avail):
        if os.path.islink(avail) or not os.path.isfile(avail):
            reject('sites-available/%s ist keine normale Datei' % name)
        return avail
    if os.path.islink(enabled):
        # A dangling link to sites-available/NAME: writing that file repairs it.
        target = os.readlink(enabled)
        if not os.path.isabs(target):
            target = os.path.join(os.path.dirname(enabled), target)
        target = os.path.normpath(target)
        if target in (os.path.normpath(avail), SITES_AVAIL + '/' + name):
            return avail
        # Any other target: writing a new sites-available file would leave
        # nginx on the old target while the panel reports success.
        reject('sites-enabled/%s ist ein Symlink, der nicht auf sites-available/%s zeigt, bitte direkt auf dem Host bearbeiten' % (name, name))
    if os.path.lexists(enabled) and os.path.isfile(enabled):
        return enabled
    return avail


def read_site_existing(name):
    for path in (P(SITES_AVAIL + '/' + name), P(SITES_EN + '/' + name)):
        content = safe_site_read(path)
        if content is not None:
            return content
    return ''


def safe_site_read(path):
    """Read a site file; a symlink in sites-enabled must point into sites-available."""
    if not os.path.lexists(path):
        return None
    if os.path.islink(path):
        real = os.path.realpath(path)
        if os.path.dirname(real) != os.path.realpath(P(SITES_AVAIL)):
            return None
        path = real
    if not os.path.isfile(path):
        return None
    return read_text(path)


def v_nginx_site_write(args):
    nargs(args, 1)
    name = site_name(args[0])
    content = read_stdin()
    target = site_target(name)
    existing = read_site_existing(name)
    if is_panel_vhost(name, existing):
        reject('Der Panel-vHost kann hier nicht bearbeitet werden')
    err = validate_nginx_site(content)
    if err is not None:
        reject('Config abgelehnt: ' + err)
    atomic_write(target, content, 0o644)
    emit_json({'ok': True, 'path': strip_root(target)})


def v_nginx_site_enable(args):
    nargs(args, 1)
    name = site_name(args[0])
    avail = P(SITES_AVAIL + '/' + name)
    enabled = P(SITES_EN + '/' + name)
    if os.path.islink(avail) or not os.path.isfile(avail):
        reject('sites-available/%s fehlt' % name)
    if not os.path.lexists(enabled):
        os.symlink(avail if TEST_ROOT else SITES_AVAIL + '/' + name, enabled)
    emit_json({'ok': True})


def v_nginx_site_delete(args):
    nargs(args, 1)
    name = site_name(args[0])
    if is_panel_vhost(name, read_site_existing(name)):
        reject('Der Panel-vHost kann nicht gelöscht werden')
    remaining = []
    for label, base in (('sites-enabled', SITES_EN), ('sites-available', SITES_AVAIL)):
        path = P(base + '/' + name)
        if os.path.lexists(path):
            if os.path.isdir(path) and not os.path.islink(path):
                remaining.append(label + '/' + name)
                continue
            try:
                os.unlink(path)
            except OSError:
                remaining.append(label + '/' + name)
    emit_json({'ok': not remaining, 'remaining': remaining}, 0 if not remaining else 1)


def v_nginx_site_read(args):
    nargs(args, 1)
    name = site_name(args[0])
    for path in (P(SITES_AVAIL + '/' + name), P(SITES_EN + '/' + name)):
        content = safe_site_read(path)
        if content is not None:
            sys.stdout.write(content)
            sys.exit(0)
    sys.stderr.write('Site nicht gefunden\n')
    sys.exit(1)


def v_nginx_test(args):
    nargs(args, 0)
    rc, out, _ = run([binary('nginx'), '-t'])
    finish(rc, out)


def v_nginx_reload(args):
    nargs(args, 0)
    rc, out, _ = run([binary('systemctl'), 'reload', 'nginx'])
    finish(rc, out)


def v_nginx_start(args):
    nargs(args, 0)
    rc, out, _ = run([binary('systemctl'), 'start', 'nginx'])
    finish(rc, out)


def find_panel_public_site():
    """Port of secFindLitePublicSitePath."""
    base = P(SITES_EN)
    try:
        names = sorted(os.listdir(base))
    except OSError:
        return None
    for name in names:
        path = base + '/' + name
        content = safe_site_read(path)
        if content is None:
            continue
        if 'root /var/www/server-admin;' not in content:
            continue
        m = re.search(r'^\s*server_name\s+(.+);', content, flags=re.M)
        if not m or m.group(1).strip() == '_':
            continue
        avail = P(SITES_AVAIL + '/' + name)
        if os.path.isfile(avail) and not os.path.islink(avail):
            return avail
        if os.path.islink(path):
            return os.path.realpath(path)
        return path
    return None


PANEL_WHITELIST = '/etc/floppyops-lite/panel-whitelist'
WHITELIST_RE = re.compile(r'(?:^[ \t]*\n)?^[ \t]*allow[ \t]+[^;\n]+;[ \t]*\n(?:[ \t]*allow[ \t]+[^;\n]+;[ \t]*\n)*[ \t]*deny[ \t]+all;[ \t]*\n\n?', re.M)
PANEL_INDEX_RE = re.compile(r'^[ \t]*index[ \t]+index\.php;[ \t]*\n', re.M)


def server_whitelist(block):
    """The IP whitelist of a server block. Only before the first location:
    a location with its own allow/deny is not the panel's whitelist."""
    m = WHITELIST_RE.search(block)
    location = re.search(r'^[ \t]*location\b', block, re.M)
    return m if m and (not location or m.start() < location.start()) else None


def panel_networks(values):
    nets = []
    for value in values:
        try:
            net = ipaddress.ip_network(value, strict=False)
        except ValueError:
            reject('Ungültige Adresse: %s' % value[:60])
        if net.prefixlen == 0:
            reject('%s erlaubt alle Adressen, dafür „Öffnen“ benutzen' % value)
        if net not in nets:
            nets.append(net)
    return nets


def v_panel_public(args):
    """on: remove the IP whitelist of the panel vhost and remember it.
    off CLIENT [NET ...]: put it back (or the given one). Refused if CLIENT, the
    address of the logged-in admin, would be locked out."""
    enable = choice(args[0] if args else '', ['on', 'off'], 'Zustand') == 'on'
    nargs(args, 1, 1 if enable else 60)
    path = find_panel_public_site()
    if path is None:
        emit_json({'ok': False, 'error': 'Lite-Nginx-Site nicht gefunden'}, 1)
    content = read_text(path)
    # Per server block: a file often has one for port 80 and one for 443
    blocks = re.split(r'^(?=server[ \t]*\{)', content, flags=re.M)
    if enable:
        lists = [server_whitelist(b) for b in blocks]
        found = re.findall(r'^[ \t]*allow[ \t]+([0-9A-Fa-f.:/]+);', ''.join(m.group(0) for m in lists if m), flags=re.M)
        if found:
            os.makedirs(P(os.path.dirname(PANEL_WHITELIST)), mode=0o755, exist_ok=True)
            atomic_write(P(PANEL_WHITELIST), '\n'.join(dict.fromkeys(found)) + '\n', 0o600)
        updated = ''.join(b[:m.start()] + b[m.end():] if m else b for b, m in zip(blocks, lists))
        if updated == content and re.search(r'^[ \t]*deny[ \t]+all;', content, flags=re.M):
            emit_json({'ok': False, 'error': 'IP-Sperre im vHost hat eine unbekannte Form, bitte von Hand entfernen: ' + strip_root(path)}, 1)
    else:
        if len(args) < 2:
            reject('Adresse des Aufrufers fehlt')
        try:
            client = ipaddress.ip_address(args[1])
        except ValueError:
            reject('Ungültige Adresse des Aufrufers')
        saved = args[2:]
        if not saved and os.path.isfile(P(PANEL_WHITELIST)):
            saved = read_text(P(PANEL_WHITELIST)).split()
        nets = panel_networks(saved)
        if not any(client in net for net in nets):
            emit_json({'ok': False, 'need_list': True, 'client': str(client), 'suggest': [str(n) for n in nets] + [str(client)],
                       'error': 'Deine Adresse %s ist nicht in der Liste der erlaubten Adressen, das würde dich aussperren' % client}, 1)
        local = ipaddress.ip_network('127.0.0.1')
        block = ''.join('    allow %s;\n' % (n.network_address if n.num_addresses == 1 else n)
                        for n in ([] if local in nets else [local]) + nets) + '    deny all;\n\n'
        updated = ''.join(b if server_whitelist(b) else PANEL_INDEX_RE.sub(lambda m: m.group(0) + '\n' + block, b, count=1)
                          for b in blocks)
        if updated == content and not any(server_whitelist(b) for b in blocks):
            emit_json({'ok': False, 'error': 'Stelle für die IP-Sperre im vHost nicht gefunden: ' + strip_root(path)}, 1)
    if updated == content:
        emit_json({'ok': True, 'changed': False})
    mode = stat.S_IMODE(os.stat(path).st_mode)
    atomic_write(path, updated, mode)
    rc, out, _ = run([binary('nginx'), '-t'])
    if 'syntax is ok' not in out or 'test is successful' not in out:
        atomic_write(path, content, mode)
        emit_json({'ok': False, 'error': 'nginx -t fehlgeschlagen', 'details': out.strip()}, 1)
    rc, rout, _ = run([binary('systemctl'), 'reload', 'nginx'])
    if rc != 0:
        emit_json({'ok': False, 'error': 'Gespeichert, aber nginx konnte nicht neu laden', 'details': rout.strip()}, 1)
    emit_json({'ok': True, 'changed': True, 'details': rout.strip()})


# ══════════════════════════════════════════════════════════
# certbot / Cloudflare credentials
# ══════════════════════════════════════════════════════════
LE_DIR = '/etc/letsencrypt'


def main_domain(value):
    check(value, DOMAIN_RE, 'Domain')
    if value.startswith('*.') or len(value) > 253:
        reject('Ungültig: Hauptdomain')
    return value


def cf_cred_path(main):
    return LE_DIR + '/cloudflare-' + re.sub(r'[^a-zA-Z0-9.-]', '_', main) + '.ini'


def certbot_run(argv):
    rc, out, _ = run([binary('certbot')] + argv, timeout=CERTBOT_TIMEOUT)
    finish(rc, out)


def v_certbot_certificates(args):
    nargs(args, 1)
    name = check(args[0], CERTNAME_RE, 'Zertifikatsname')
    rc, out, err = run([binary('certbot'), 'certificates', '--cert-name', name], merge=False, timeout=60)
    finish(rc, out, err)


def v_certbot_plugins(args):
    nargs(args, 0)
    rc, out, _ = run([binary('certbot'), 'plugins'], timeout=60)
    finish(rc, out)


def v_certbot_certonly(args):
    if len(args) < 4 or len(args) > 103:
        reject('Falsche Anzahl Argumente')
    method = choice(args[0], ['nginx', 'dns'], 'Methode')
    name = main_domain(args[1])
    mode = choice(args[2], ['keep', 'force'], 'Modus')
    domains = []
    for d in args[3:]:
        check(d, DOMAIN_RE, 'Domain')
        if len(d) > 253:
            reject('Ungültig: Domain')
        if d.startswith('*.') and method != 'dns':
            reject('Wildcard-Domains gehen nur mit der DNS-Methode')
        domains.append(d)
    argv = ['certonly']
    if method == 'dns':
        argv += ['--dns-cloudflare', '--dns-cloudflare-credentials', P(cf_cred_path(name)),
                 '--dns-cloudflare-propagation-seconds', '30']
    else:
        argv += ['--nginx']
    argv += ['--cert-name', name]
    for d in domains:
        argv += ['-d', d]
    argv += ['--non-interactive', '--agree-tos', '--register-unsafely-without-email',
             '--force-renewal' if mode == 'force' else '--keep-until-expiring']
    certbot_run(argv)


def v_certbot_renew(args):
    nargs(args, 1, 2)
    name = check(args[0], CERTNAME_RE, 'Zertifikatsname')
    argv = ['renew', '--cert-name', name]
    if len(args) == 2:
        choice(args[1], ['force'], 'Option')
        argv.append('--force-renewal')
    argv.append('--no-random-sleep-on-renew')
    certbot_run(argv)


def v_certbot_nginx(args):
    nargs(args, 1, 2)
    name = main_domain(args[0])
    argv = ['--nginx', '--cert-name', name, '-d', name, '--non-interactive', '--agree-tos',
            '--register-unsafely-without-email']
    if len(args) == 2:
        choice(args[1], ['force'], 'Option')
        argv.append('--force-renewal')
    certbot_run(argv)


def v_certbot_delete(args):
    nargs(args, 1)
    name = check(args[0], CERTNAME_RE, 'Zertifikatsname')
    rc, out, _ = run([binary('certbot'), 'delete', '--cert-name', name, '--non-interactive'], timeout=60)
    finish(rc, out)


def v_cf_cred_write(args):
    nargs(args, 1)
    name = main_domain(args[0])
    token = read_stdin(4096).strip()
    check(token, r'[A-Za-z0-9_-]{20,200}', 'Cloudflare-Token')
    os.makedirs(P(LE_DIR), mode=0o755, exist_ok=True)
    path = cf_cred_path(name)
    atomic_write(P(path), 'dns_cloudflare_api_token = %s\n' % token, 0o600)
    emit_json({'ok': True, 'path': path})


def v_cf_cred_delete(args):
    nargs(args, 1)
    name = site_name(args[0])
    path = P(LE_DIR + '/cloudflare-' + name + '.ini')
    remove_file(path)
    emit_json({'ok': True})


# ══════════════════════════════════════════════════════════
# sysctl.conf, /etc/network/interfaces, NAT
# ══════════════════════════════════════════════════════════
SYSCTL_KEYS = {
    'ipv4_fwd': 'net.ipv4.ip_forward',
    'ipv6_fwd': 'net.ipv6.conf.all.forwarding',
    'ndp_proxy': 'net.ipv6.conf.all.proxy_ndp',
}
# Debian 13 (PVE 9) has no /etc/sysctl.conf any more; the panel keeps its
# settings in its own drop-in, which systemd-sysctl and `sysctl --system` read.
SYSCTL_DROPIN = '/etc/sysctl.d/99-floppyops-lite.conf'
SYSCTL_LEGACY = '/etc/sysctl.conf'
SYSCONF_FILES = {'sysctl': SYSCTL_DROPIN, 'interfaces': '/etc/network/interfaces'}


def upsert_setting(content, key, value):
    """Port of nginxUpsertSetting."""
    line = key + '=' + value
    pattern = r'^\s*#?\s*' + re.escape(key) + r'\s*=.*$'
    if re.search(pattern, content, flags=re.M):
        return re.sub(pattern, lambda m: line, content, count=1, flags=re.M)
    trimmed = content.rstrip(' \t\n\r\0\x0b')
    return ('' if trimmed == '' else trimmed + '\n') + line + '\n'


def ensure_nat_rules(content, bridge, subnet, iface):
    """Port of nginxEnsureNatBridgeRules."""
    post_up = '\tpost-up iptables -t nat -A POSTROUTING -s %s -o %s -j MASQUERADE' % (subnet, iface)
    post_down = '\tpost-down iptables -t nat -D POSTROUTING -s %s -o %s -j MASQUERADE' % (subnet, iface)
    if post_up in content and post_down in content:
        return content
    pattern = r'(iface ' + re.escape(bridge) + r' inet static.*?)(\n\n|\niface |\nauto |\Z)'
    if not re.search(pattern, content, flags=re.S):
        reject('Bridge %s wurde in /etc/network/interfaces nicht gefunden' % bridge)
    return re.sub(pattern, lambda m: m.group(1) + '\n' + post_up + '\n' + post_down + m.group(2),
                  content, count=1, flags=re.S)


def v_sysconf_read(args):
    nargs(args, 1)
    key = choice(args[0], sorted(SYSCONF_FILES), 'Datei')
    path = P(SYSCONF_FILES[key])
    if key == 'sysctl' and not os.path.lexists(path):
        sys.exit(0)  # drop-in not written yet: empty
    if os.path.islink(path):
        sys.stderr.write('Datei ist ein Symlink\n')
        sys.exit(1)
    try:
        sys.stdout.write(read_text(path))
    except OSError:
        sys.stderr.write('Datei nicht lesbar\n')
        sys.exit(1)
    sys.exit(0)


def sysctl_legacy_value(key):
    """Active value of KEY in /etc/sysctl.conf, or None (file missing or key unset)."""
    try:
        content = read_text(P(SYSCTL_LEGACY))
    except OSError:
        return None
    value = None
    for line in content.splitlines():
        m = re.fullmatch(r'\s*' + re.escape(key) + r'\s*=\s*(\S*)\s*', line)
        if m:
            value = m.group(1)
    return value


def v_sysctl_conf(args):
    nargs(args, 1)
    key = choice(args[0], sorted(SYSCTL_KEYS), 'Einstellung')
    name = SYSCTL_KEYS[key]
    path = P(SYSCTL_DROPIN)
    if os.path.islink(path):
        reject('Ziel ist ein Symlink: %s' % SYSCTL_DROPIN)
    directory = os.path.dirname(path)
    if not os.path.isdir(directory):
        os.makedirs(directory, mode=0o755, exist_ok=True)
    if os.path.exists(path):
        try:
            old = read_text(path)
        except OSError:
            reject('Konnte %s nicht lesen' % SYSCTL_DROPIN)
        backup = backup_and_write(path, upsert_setting(old, name, '1'))
        changed = backup is not None
    else:
        header = '# Managed by FloppyOps Lite (System-Checks). Loaded by systemd-sysctl.\n'
        atomic_write(path, upsert_setting(header, name, '1'), 0o644)
        backup = None
        changed = True
    # Load the drop-in now (the runtime step sets the single key as well).
    rc, out, _ = run([binary('sysctl'), '-p', path], timeout=30)
    res = {'ok': True, 'changed': changed, 'backup': strip_root(backup), 'path': SYSCTL_DROPIN,
           'applied': rc == 0, 'apply_output': out.strip()}
    legacy = sysctl_legacy_value(name)
    if legacy is not None and legacy != '1':
        res['warning'] = '%s setzt %s=%s und wird nach dem Drop-in geladen' % (SYSCTL_LEGACY, name, legacy)
    emit_json(res)


def v_sysctl_runtime(args):
    nargs(args, 1)
    key = choice(args[0], sorted(SYSCTL_KEYS), 'Einstellung')
    rc, out, _ = run([binary('sysctl'), '-w', SYSCTL_KEYS[key] + '=1'])
    finish(rc, out)


def v_interfaces_nat(args):
    nargs(args, 3)
    bridge = check(args[0], IFNAME_RE, 'Bridge')
    subnet = ipv4_cidr(args[1], 'Subnetz')
    iface = check(args[2], IFNAME_RE, 'Interface')
    path = P(SYSCONF_FILES['interfaces'])
    try:
        old = read_text(path)
    except OSError:
        reject('Konnte /etc/network/interfaces nicht lesen')
    backup = backup_and_write(path, ensure_nat_rules(old, bridge, subnet, iface))
    emit_json({'ok': True, 'changed': backup is not None, 'backup': strip_root(backup)})


def v_nat_masq(args):
    nargs(args, 2)
    subnet = ipv4_cidr(args[0], 'Subnetz')
    iface = check(args[1], IFNAME_RE, 'Interface')
    rule = ['POSTROUTING', '-s', subnet, '-o', iface, '-j', 'MASQUERADE']
    rc, out, _ = run([binary('iptables'), '-t', 'nat', '-C'] + rule)
    if rc == 0:
        finish(0, '')
    rc, out, _ = run([binary('iptables'), '-t', 'nat', '-A'] + rule)
    finish(rc, out)


def v_nat_list(args):
    nargs(args, 0)
    rc, out, err = run([binary('iptables'), '-t', 'nat', '-L', 'POSTROUTING', '-n'], merge=False)
    finish(rc, out, err)


# ══════════════════════════════════════════════════════════
# WireGuard
# ══════════════════════════════════════════════════════════
WG_DIR = '/etc/wireguard'
WG_HOOKS = {'preup': 'PreUp', 'predown': 'PreDown', 'postup': 'PostUp', 'postdown': 'PostDown'}
WS = ' \t\n\r\x0b\x0c'


def wg_hook_command_ok(cmd):
    """Port of wgIsAllowedPostHookCommand (api/wireguard.php), same allowlist."""
    cmd = cmd.strip(' \t\n\r\0\x0b')
    if cmd == '' or '..' in cmd:
        return False
    if re.search(r'[`$&]|\|\||;|\n|\r', cmd):
        return False
    ifc = r'[a-zA-Z0-9._%-]{1,15}'
    cidr = r'[0-9a-fA-F:./]+'
    patterns = [
        r'echo [01] > /proc/sys/net/(ipv4|ipv6)/[a-zA-Z0-9._/-]+',
        r'sysctl -w net\.(ipv4|ipv6)\.[a-z0-9_.]+=[01]',
        r'ip6?tables -t nat -[ADI] POSTROUTING( -s ' + cidr + r')? -o ' + ifc + r' -j MASQUERADE',
        r'ip6?tables -[ADI] FORWARD -i ' + ifc + r'( -o ' + ifc + r')? -j (ACCEPT|DROP|REJECT)',
        r'ip6?tables -[ADI] FORWARD -o ' + ifc + r' -j (ACCEPT|DROP|REJECT)',
        r'ip route (add|del|replace) ' + cidr + r' dev ' + ifc,
        r'resolvconf -[ad] tun\.' + ifc + r'( -m [0-9]+)?( -x)?',
    ]
    return any(re.fullmatch(p, cmd) for p in patterns)


def wg_hook_value_ok(value):
    """Port of wgValidatePostHook: every ';'-separated command must be allowed."""
    value = value.strip(' \t\n\r\0\x0b')
    if value == '':
        return True
    for cmd in re.split(r'\s*;\s*', value):
        cmd = cmd.strip(' \t\n\r\0\x0b')
        if cmd and not wg_hook_command_ok(cmd):
            return False
    return True


def wg_hook_lines(content):
    """(hook, value) for every hook line, parsed the way wg-quick reads them."""
    found = []
    for line in content.split('\n'):
        hash_pos = line.find('#')
        stripped = line if hash_pos < 0 else line[:hash_pos]
        eq = stripped.find('=')
        raw_key = stripped if eq < 0 else stripped[:eq]
        key = raw_key.strip(WS).lower()
        if key not in WG_HOOKS:
            continue
        value = stripped if eq < 0 else stripped[eq + 1:]
        found.append((WG_HOOKS[key], value.strip(WS)))
    return found


WG_CODE_BAD_RE = re.compile(r'[^\t\r\x20-\x7e]')
WG_COMMENT_BAD_RE = re.compile(r'[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]')


def wg_chars_ok(content):
    """wg-quick trims keys and values with bash [[:space:]], which in a UTF-8
    locale matches more than ASCII whitespace. So outside comments only
    printable ASCII (plus tab/CR) is accepted; control characters are refused
    everywhere. Comments (from the first '#', which wg-quick cuts off before
    it parses the line) may hold non-ASCII text such as peer names."""
    for line in content.split('\n'):
        hash_pos = line.find('#')
        code = line if hash_pos < 0 else line[:hash_pos]
        comment = '' if hash_pos < 0 else line[hash_pos:]
        if WG_CODE_BAD_RE.search(code) or WG_COMMENT_BAD_RE.search(comment):
            return False
    return True


def validate_wg_config(content, existing):
    """None if every hook line is on the allowlist (or unchanged from the file
    on disk, i.e. written by root before), else the reason."""
    if '\0' in content:
        return 'NUL-Byte in der Config'
    if not wg_chars_ok(content):
        return ('Config enthaelt Steuerzeichen oder Nicht-ASCII-Zeichen ausserhalb von Kommentaren')
    known = set(wg_hook_lines(existing)) if existing else set()
    bad = []
    for hook, value in wg_hook_lines(content):
        if (hook, value) in known:
            continue
        if '\0' in value or not wg_hook_value_ok(value):
            bad.append('%s: %s' % (hook, value))
    if bad:
        return 'PreUp/PreDown/PostUp/PostDown enthaelt nicht erlaubte Befehle: ' + ' | '.join(bad)
    return None


def wg_iface(value):
    return check(value, WG_IFACE_RE, 'WireGuard-Interface')


def v_wg_write(args):
    nargs(args, 1, 2)
    iface = wg_iface(args[0])
    new_only = False
    if len(args) == 2:
        new_only = choice(args[1], ['new'], 'Option') == 'new'
    content = read_stdin()
    path = P(WG_DIR + '/' + iface + '.conf')
    existing = ''
    if os.path.lexists(path):
        if new_only:
            reject('Interface %s existiert bereits' % iface)
        if os.path.islink(path) or not os.path.isfile(path):
            reject('%s.conf ist keine normale Datei' % iface)
        existing = read_text(path)
    err = validate_wg_config(content, existing)
    if err is not None:
        reject(err)
    if not os.path.isdir(P(WG_DIR)):
        os.makedirs(P(WG_DIR), mode=0o750, exist_ok=True)
        try:
            os.chown(P(WG_DIR), 0, www_gid())
        except PermissionError:
            if not TEST_ROOT:
                raise
    atomic_write(path, content, 0o640, 0, www_gid())
    emit_json({'ok': True, 'path': WG_DIR + '/' + iface + '.conf'})


def v_wg_delete(args):
    nargs(args, 1)
    iface = wg_iface(args[0])
    path = P(WG_DIR + '/' + iface + '.conf')
    remove_file(path)
    emit_json({'ok': not os.path.lexists(path)}, 0 if not os.path.lexists(path) else 1)


def v_wg_service(args):
    nargs(args, 2)
    action = choice(args[0], ['start', 'stop', 'restart', 'enable', 'disable'], 'Aktion')
    iface = wg_iface(args[1])
    rc, out, _ = run([binary('systemctl'), action, 'wg-quick@' + iface], timeout=120)
    finish(rc, out)


def v_wg_peer_add(args):
    nargs(args, 4)
    iface = wg_iface(args[0])
    pub = check(args[1], WG_KEY_RE, 'Public Key')
    allowed = args[2]
    if not valid_cidr_list(allowed):
        reject('Ungültig: Allowed IPs')
    keepalive = int_range(args[3], 0, 65535, 'Keepalive')
    psk = read_stdin(4096).strip()
    argv = [binary('wg'), 'set', iface, 'peer', pub, 'allowed-ips', allowed]
    tmp = None
    try:
        if psk:
            check(psk, WG_KEY_RE, 'Preshared Key')
            fd, tmp = tempfile.mkstemp(prefix='floppyops-wgpsk-')
            os.write(fd, (psk + '\n').encode())
            os.close(fd)
            argv += ['preshared-key', tmp]
        if keepalive > 0:
            argv += ['persistent-keepalive', str(keepalive)]
        rc, out, _ = run(argv)
    finally:
        if tmp:
            os.unlink(tmp)
    finish(rc, out)


def v_wg_peer_remove(args):
    nargs(args, 2)
    iface = wg_iface(args[0])
    pub = check(args[1], WG_KEY_RE, 'Public Key')
    rc, out, _ = run([binary('wg'), 'set', iface, 'peer', pub, 'remove'])
    finish(rc, out)


def v_wg_dump(args):
    nargs(args, 0)
    rc, out, err = run([binary('wg'), 'show', 'all', 'dump'], merge=False)
    finish(rc, out, err)


def v_wg_log(args):
    nargs(args, 2)
    iface = wg_iface(args[0])
    lines = int_range(args[1], 10, 500, 'Zeilen')
    rc, out, _ = run([binary('journalctl'), '-u', 'wg-quick@' + iface, '--no-pager', '-n', str(lines)])
    finish(rc, out)


# ══════════════════════════════════════════════════════════
# Proxmox VE: pvesh, guest configs, pct exec
# ══════════════════════════════════════════════════════════
N = '(?:' + NODE_RE + ')'
G = '(?:lxc|qemu)/' + VMID_RE
RULES = r'(?:/cluster/firewall/rules|/nodes/' + N + r'/firewall/rules|/nodes/' + N + '/' + G + r'/firewall/rules)'
OPTIONS = r'(?:/cluster/firewall/options|/nodes/' + N + r'/firewall/options|/nodes/' + N + '/' + G + r'/firewall/options)'


PVE_OPTS = {
    'action': lambda v: v in ('ACCEPT', 'DROP', 'REJECT'),
    'type': lambda v: v in ('in', 'out'),
    'enable': lambda v: v in ('0', '1'),
    'proto': lambda v: bool(re.fullmatch(r'[a-z][a-z0-9-]{0,15}', v)),
    'dport': lambda v: bool(re.fullmatch(r'[0-9A-Za-z][0-9A-Za-z:,-]{0,63}', v)),
    'source': lambda v: bool(re.fullmatch(r'[0-9A-Za-z+:.][0-9A-Za-z.:/,+_-]{0,255}', v)),
    'macro': lambda v: bool(re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,31}', v)),
    'comment': lambda v: len(v) <= 512 and not v.startswith('-'),
    'policy_in': lambda v: v in ('ACCEPT', 'DROP', 'REJECT'),
    'cores': lambda v: bool(re.fullmatch(r'[1-9][0-9]{0,3}', v)),
    'memory': lambda v: bool(re.fullmatch(r'[1-9][0-9]{1,9}', v)),
    'swap': lambda v: bool(re.fullmatch(r'0|[1-9][0-9]{0,9}', v)),
    'onboot': lambda v: v in ('0', '1'),
    'digest': lambda v: bool(re.fullmatch(r'[0-9a-f]{40,64}', v)),
}
RULE_OPTS = ['action', 'type', 'enable', 'proto', 'dport', 'source', 'macro', 'comment']

# (regex for the API path, allowed options)
PVESH_PATHS = {
    'get': [
        (r'/cluster/firewall/(?:options|rules)', []),
        (r'/cluster/nextid', []),
        (r'/nodes/' + N + r'/firewall/(?:options|rules)', []),
        (r'/nodes/' + N + r'/(?:lxc|qemu)', []),
        (r'/nodes/' + N + '/' + G + r'/(?:config|status/current|firewall/options|firewall/rules)', []),
        (r'/nodes/' + N + r'/subscription', []),
    ],
    'create': [
        (RULES, RULE_OPTS),
        (r'/nodes/' + N + '/' + G + r'/status/(?:start|stop|reboot|shutdown)', []),
    ],
    'set': [
        (OPTIONS, ['enable', 'policy_in']),
        (r'/nodes/' + N + '/' + G + r'/config', ['cores', 'memory', 'swap', 'onboot']),
    ],
    'delete': [
        (RULES + r'/(?:0|[1-9][0-9]{0,4})', ['digest']),
    ],
}


def pvesh_match(method, path):
    for pattern, allowed in PVESH_PATHS[method]:
        if re.fullmatch(pattern, path) and '..' not in path:
            return allowed
    reject('API-Pfad nicht erlaubt: %s %s' % (method, path))


def pvesh_options(opts, allowed):
    if len(opts) % 2:
        reject('Optionen müssen als --name Wert kommen')
    out = []
    seen = set()
    for i in range(0, len(opts), 2):
        flag, value = opts[i], opts[i + 1]
        m = re.fullmatch(r'--([a-z_]{1,20})', flag)
        if not m or m.group(1) not in allowed:
            reject('Option nicht erlaubt: %s' % flag)
        key = m.group(1)
        if key in seen:
            reject('Option doppelt: %s' % flag)
        seen.add(key)
        if not PVE_OPTS[key](value):
            reject('Ungültiger Wert für --%s' % key)
        out += [flag, value]
    return out


def v_pvesh_get(args):
    nargs(args, 1, 2)
    path = args[0]
    pvesh_match('get', path)
    argv = [binary('pvesh'), 'get', path]
    if len(args) == 2:
        choice(args[1], ['text'], 'Format')
    else:
        argv += ['--output-format', 'json']
    rc, out, err = run(argv, merge=False, timeout=120)
    finish(rc, out, err)


def _pvesh_change(method, args):
    if len(args) < 1:
        reject('API-Pfad fehlt')
    path = args[0]
    allowed = pvesh_match(method, path)
    opts = pvesh_options(args[1:], allowed)
    rc, out, _ = run([binary('pvesh'), method, path] + opts, timeout=300)
    finish(rc, out)


def v_pvesh_create(args):
    _pvesh_change('create', args)


def v_pvesh_set(args):
    _pvesh_change('set', args)


def v_pvesh_delete(args):
    _pvesh_change('delete', args)


GUEST_DIRS = {'lxc': '/etc/pve/lxc', 'qemu': '/etc/pve/qemu-server'}


def guest_clone_options(opts):
    """Port of vmsValidateSnapCloneInput."""
    out = {'net-disconnect': False}
    i = 0
    keys = ('ip', 'gw', 'ip6', 'gw6', 'bridge', 'dns')
    while i < len(opts):
        flag = opts[i]
        if flag == '--net-disconnect':
            out['net-disconnect'] = True
            i += 1
            continue
        m = re.fullmatch(r'--([a-z0-9]+)', flag)
        if not m or m.group(1) not in keys or i + 1 >= len(opts) or m.group(1) in out:
            reject('Option nicht erlaubt: %s' % flag)
        out[m.group(1)] = opts[i + 1]
        i += 2
    ip = out.get('ip', '')
    if ip and ip not in ('dhcp', 'manual') and not valid_ip(ip, 4, True, 32):
        reject('Ungültige IPv4-Adresse (erwartet z.B. 10.10.10.200/24 oder dhcp)')
    gw = out.get('gw', '')
    if gw and not valid_ip(gw, 4):
        reject('Ungültiges IPv4-Gateway')
    ip6 = out.get('ip6', '')
    if ip6 and ip6 not in ('dhcp', 'auto', 'manual') and not valid_ip(ip6, 6, True, 128):
        reject('Ungültige IPv6-Adresse (erwartet z.B. 2a01:4f9::100/64, dhcp oder auto)')
    gw6 = out.get('gw6', '')
    if gw6 and not valid_ip(gw6, 6):
        reject('Ungültiges IPv6-Gateway')
    bridge = out.get('bridge', '')
    if bridge and not re.fullmatch(r'[a-zA-Z0-9_.-]{1,15}', bridge):
        reject('Ungültiger Bridge-Name')
    dns = out.get('dns', '')
    if dns:
        if not re.fullmatch(r'[0-9a-fA-F.:, ]+', dns):
            reject('Ungültige DNS-Server-Angabe')
        for srv in [s for s in re.split(r'[\s,]+', dns.strip()) if s]:
            if not valid_ip(srv):
                reject('Ungültiger DNS-Server: ' + srv)
    return out


def clone_guest_config(conf, is_lxc, src, new, name, o):
    """Port of the config rewrite in pve-snap-clone (api/vms.php)."""
    prefix = 'subvol' if is_lxc else 'vm'
    conf = re.sub(r'(?:vm|subvol|base)-%d-' % src, '%s-%d-' % (prefix, new), conf)
    if is_lxc:
        conf = re.sub(r'^hostname:.*', lambda m: 'hostname: ' + name, conf, flags=re.M)
    else:
        conf = re.sub(r'^name:.*', lambda m: 'name: ' + name, conf, flags=re.M)
    rnd = random.SystemRandom()

    def new_mac():
        return 'BC:24:11:%02X:%02X:%02X' % (rnd.randint(0, 255), rnd.randint(0, 255), rnd.randint(0, 255))
    # A new address for every NIC: two NICs with the same MAC do not work
    conf = re.sub(r'^(net\d+:.*?\b(?:hwaddr|virtio|e1000e?|vmxnet3|rtl8139)=)[0-9A-Fa-f:]{17}',
                  lambda m: m.group(1) + new_mac(), conf, flags=re.I | re.M)
    conf = re.sub(r'^\[.*\]\n(?:(?!\[).*\n)*', '', conf, flags=re.M)
    # State of the source that makes no sense in the clone
    conf = re.sub(r'^(?:parent|lock|template):.*\n?', '', conf, flags=re.M)
    if not is_lxc:
        # New VM identity like `qm clone`: the guest must not see the source's
        # SMBIOS UUID or VM generation ID (Windows activation, cloud-init,
        # duplicate machine IDs). A literal `vmgenid: 1` only works through
        # the API, so a real UUID is written.
        conf = re.sub(r'^(smbios1:.*?\buuid=)[0-9A-Fa-f-]{36}', lambda m: m.group(1) + str(uuid.uuid4()), conf, flags=re.M)
        conf = re.sub(r'^vmgenid:[ \t]*\S+[ \t]*$', lambda m: 'vmgenid: ' + str(uuid.uuid4()), conf, flags=re.M)

    def net_line(line, options):
        """Set or replace key=value options of one net line."""
        name, _, rest = line.partition(':')
        parts = [p.strip() for p in rest.split(',')]
        for key, value in options:
            parts = [p for p in parts if p.split('=')[0] != key]
            if value is not None:
                parts.append('%s=%s' % (key, value))
        return name + ': ' + ','.join(parts)

    ip, gw, ip6, gw6 = o.get('ip', ''), o.get('gw', ''), o.get('ip6', ''), o.get('gw6', '')
    bridge, dns = o.get('bridge', ''), o.get('dns', '')
    if o['net-disconnect']:
        conf = re.sub(r'^net\d+:.*$', lambda m: net_line(m.group(0), [('link_down', '1')]), conf, flags=re.M)
    elif ip or gw or ip6 or gw6 or bridge or dns:
        # The dialog shows and changes net0 only
        options = [('link_down', None)]
        if is_lxc:
            options += [(k, v) for k, v in (('ip', ip), ('gw', gw), ('ip6', ip6), ('gw6', gw6)) if v]
            if ip in ('dhcp', 'manual') and not gw:
                options.append(('gw', None))
            if ip6 in ('dhcp', 'auto', 'manual') and not gw6:
                options.append(('gw6', None))
            if dns:
                if re.search(r'^nameserver[: ]', conf, flags=re.M):
                    conf = re.sub(r'^nameserver[: ]+.*', lambda m: 'nameserver: ' + dns, conf, flags=re.M)
                else:
                    conf += '\nnameserver: ' + dns
        if bridge:
            options.append(('bridge', bridge))
        conf = re.sub(r'^net0:.*$', lambda m: net_line(m.group(0), options), conf, flags=re.M)
    return conf


def zfs_storages():
    """Storage name -> ZFS dataset from /etc/pve/storage.cfg."""
    pools, current = {}, None
    for line in read_text(P('/etc/pve/storage.cfg')).split('\n'):
        head = re.match(r'(\w+):\s*(\S+)\s*$', line)
        if head:
            current = head.group(2) if head.group(1) == 'zfspool' else None
        elif current:
            m = re.match(r'\s+pool\s+(\S+)\s*$', line)
            if m:
                pools[current] = m.group(1)
    return pools


def clone_own_disks(conf, new, datasets, pools):
    """Every disk and mount of the clone must be one of the volumes cloned for
    it. Passed-through disks, bind mounts and disks on another storage would be
    shared with the source, two guests writing to the same data. Unused disks
    are dropped, CD-ROM and cloud-init drives stay."""
    out = []
    for line in conf.split('\n'):
        m = re.match(r'(rootfs|mp\d+|(?:ide|sata|scsi|virtio|efidisk|tpmstate|unused)\d+):\s*(.*)$', line)
        if not m:
            out.append(line)
            continue
        key, value = m.groups()
        first = re.sub(r'^(?:volume|file)=', '', value.split(',')[0].strip())
        storage, _, volume = first.partition(':')
        name = volume.rsplit('/', 1)[-1]
        # Disk names are only unique per storage
        if '%s/%s' % (pools.get(storage), name) in datasets and re.match(r'(?:vm|subvol)-%d-disk-\d+$' % new, name):
            out.append(line)
        elif key.startswith('unused'):
            continue
        elif first in ('none', 'cdrom') or re.search(r',media=cdrom(?:,|$)', value):
            out.append(line)
        else:
            reject('%s (%s) hat keinen passenden ZFS-Snapshot oder ist durchgereicht. '
                   'Der Klon würde dieselben Daten beschreiben, daher nicht möglich.' % (key, first[:80]))
    return '\n'.join(out)


FORBIDDEN_GUEST_LINE = re.compile(r'^\s*(?:hookscript\s*:|lxc\.hook\.)', re.M)


def v_guest_conf_clone(args):
    if len(args) < 4:
        reject('Falsche Anzahl Argumente')
    kind = choice(args[0], ['lxc', 'qemu'], 'Gast-Typ')
    src = int(check(args[1], VMID_RE, 'Quell-VMID'))
    new = int(check(args[2], VMID_RE, 'neue VMID'))
    name = check(args[3], r'[a-zA-Z0-9][a-zA-Z0-9.-]{0,62}',
                 'Name (erlaubt: Buchstaben, Ziffern, Punkt, Bindestrich; max. 63 Zeichen)')
    opts = guest_clone_options(args[4:])
    if src == new:
        reject('Quell- und Ziel-VMID sind gleich')
    for d in GUEST_DIRS.values():
        if os.path.lexists(P('%s/%d.conf' % (d, new))):
            reject('VMID %d ist bereits vergeben' % new)
    src_path = P('%s/%d.conf' % (GUEST_DIRS[kind], src))
    if os.path.islink(src_path) or not os.path.isfile(src_path):
        reject('Quell-Config %s/%d.conf nicht gefunden' % (GUEST_DIRS[kind], src))
    conf = clone_guest_config(read_text(src_path), kind == 'lxc', src, new, name, opts)
    if FORBIDDEN_GUEST_LINE.search(conf):
        reject('Quell-Config enthält hookscript/lxc.hook-Zeilen, Klonen über das Panel nicht erlaubt')
    rc, names, err = zfs(ZFS_LISTS['names'], merge=False)
    if rc != 0:
        reject('ZFS-Datasets nicht lesbar: ' + err.strip()[:200])
    conf = clone_own_disks(conf, new, set(names.split()), zfs_storages())
    target = P('%s/%d.conf' % (GUEST_DIRS[kind], new))
    # /etc/pve (pmxcfs) sets owner and mode itself.
    atomic_write(target, conf, set_owner=False)
    emit_json({'ok': True, 'path': '%s/%d.conf' % (GUEST_DIRS[kind], new)})


def pct_exec(vmid, cmd, merge=False):
    return run([binary('pct'), 'exec', str(vmid), '--'] + cmd, merge=merge, timeout=60)


def v_lxc_net_inspect(args):
    nargs(args, 1)
    vmid = check(args[0], VMID_RE, 'VMID')
    _, config, _ = run([binary('pct'), 'config', vmid], merge=False, timeout=60)
    _, routes, _ = pct_exec(vmid, ['ip', '-4', 'route', 'show', 'table', 'main'])
    _, addrs, _ = pct_exec(vmid, ['ip', '-4', '-o', 'addr', 'show', 'scope', 'global'])
    _, has_if, _ = pct_exec(vmid, ['sh', '-lc', 'test -f /etc/network/interfaces && echo yes || echo no'])
    emit_json({'ok': True, 'config': config, 'routes': routes, 'addrs': addrs,
               'has_interfaces': has_if.strip() == 'yes'})


def v_lxc_route_fix(args):
    if len(args) < 5 or len(args) > 68:
        reject('Falsche Anzahl Argumente')
    vmid = check(args[0], VMID_RE, 'VMID')
    gateway = args[1]
    if not valid_ip(gateway, 4):
        reject('Ungültig: Gateway')
    iface = check(args[2], IFNAME_RE, 'Interface')
    persist = choice(args[3], ['persist', 'runtime'], 'Modus') == 'persist'
    routes = [ipv4_cidr(r, 'Route') for r in args[4:]]
    q = shlex.quote
    script = 'set -e\n'
    for route in routes:
        script += 'ip route replace %s via %s dev %s\n' % (q(route), q(gateway), q(iface))
    if persist:
        script += 'test -f /etc/network/interfaces\n'
        script += 'cp /etc/network/interfaces /etc/network/interfaces.floppyops-lite.bak\n'
        for route in routes:
            line = 'post-up ip route replace %s via %s dev %s' % (route, gateway, iface)
            script += ("grep -qF %s /etc/network/interfaces || printf '\\n%%s\\n' %s >> /etc/network/interfaces\n"
                       % (q(line), q(line)))
    script += 'ip -4 route show table main\n'
    rc, out, _ = pct_exec(vmid, ['sh', '-lc', script], merge=True)
    finish(rc, out)


# ══════════════════════════════════════════════════════════
# ZFS
# ══════════════════════════════════════════════════════════
ZFS_LISTS = {
    'status': ['list', '-Hp', '-o', 'name,used,avail,refer,mountpoint,compression,compressratio,com.sun:auto-snapshot'],
    'snapshots': ['list', '-t', 'snapshot', '-Hp', '-o', 'name,used,creation,refer', '-s', 'creation'],
    'names': ['list', '-Hp', '-o', 'name'],
}
ZFS_RETENTION = {
    'frequent': '/etc/cron.d/zfs-auto-snapshot',
    'hourly': '/etc/cron.hourly/zfs-auto-snapshot',
    'daily': '/etc/cron.daily/zfs-auto-snapshot',
    'weekly': '/etc/cron.weekly/zfs-auto-snapshot',
    'monthly': '/etc/cron.monthly/zfs-auto-snapshot',
}


def zfs(argv, merge=True):
    return run([binary('zfs')] + argv, merge=merge, timeout=300)


# Guest disks as PVE names them on ZFS storage (vms.php pve-snap-clone).
GUEST_DISK_RE = r'(?:vm|subvol|base)-' + VMID_RE + r'-disk-[0-9]{1,3}'
SYSTEM_MOUNT_RE = re.compile(r'/(?:etc|usr|var|boot|root|bin|sbin|lib[^/]*|dev|proc|sys|run)(?:/.*)?')


def ds_parent(ds):
    return ds.rsplit('/', 1)[0] if '/' in ds else None


def zfs_mountpoint(ds):
    rc, out, _ = zfs(['get', '-H', '-o', 'value', 'mountpoint', ds], merge=False)
    value = out.strip()
    if rc != 0 or not value or '\n' in value:
        reject('Mountpoint von %s nicht lesbar' % ds)
    return value


def system_mount(mp):
    if not mp.startswith('/'):
        return False  # none, '-' (zvol)
    mp = os.path.normpath(mp)
    if mp.startswith('//'):
        mp = mp[1:]
    return mp == '/' or bool(SYSTEM_MOUNT_RE.fullmatch(mp))


def zfs_root_guard(ds):
    """Snapshots of the host system (a ROOT component) are neither made nor
    deleted from the panel: they are the host's own recovery points."""
    if 'ROOT' in ds.split('/'):
        reject('%s gehört zum Host-System (ROOT), Snapshots davon nur auf dem Host' % ds)


def zfs_guard(ds):
    """Refuse the host's own datasets: anything below a ROOT component (PVE
    and most ZFS-on-root installs) and anything mounted on / or a system
    directory. legacy mounts are refused too, their place is unknown here."""
    if 'ROOT' in ds.split('/'):
        reject('%s gehört zum Host-System (ROOT), nicht über das Panel' % ds)
    mp = zfs_mountpoint(ds)
    if mp == 'legacy':
        reject('%s hat mountpoint=legacy, Ort unbekannt, nicht über das Panel' % ds)
    if system_mount(mp):
        reject('%s ist unter %s eingehängt (System), nicht über das Panel' % (ds, mp))
    return mp


def v_zpool_list(args):
    nargs(args, 0)
    rc, out, err = run([binary('zpool'), 'list', '-Hp', '-o', 'name,size,alloc,free,health,frag,cap'],
                       merge=False, timeout=60)
    finish(rc, out, err)


def v_zfs_list(args):
    nargs(args, 1)
    kind = choice(args[0], sorted(ZFS_LISTS), 'Liste')
    rc, out, err = zfs(ZFS_LISTS[kind], merge=False)
    finish(rc, out, err)


def v_zfs_snapshots_of(args):
    nargs(args, 1)
    ds = dataset(args[0])
    rc, out, err = zfs(['list', '-t', 'snapshot', '-o', 'name', '-H', '-r', ds], merge=False)
    finish(rc, out, err)


def v_zfs_snapshot(args):
    nargs(args, 2)
    ds = dataset(args[0])
    zfs_root_guard(ds)
    name = check(args[1], SNAPPART_RE, 'Snapshot-Name')
    full = snapshot(ds + '@' + name)
    rc, out, _ = zfs(['snapshot', full])
    finish(rc, out)


def v_zfs_destroy_snapshot(args):
    nargs(args, 1)
    snap = snapshot(args[0])
    zfs_root_guard(snap.split('@', 1)[0])
    rc, out, _ = zfs(['destroy', snap])
    finish(rc, out)


def v_zfs_destroy_clone(args):
    nargs(args, 1)
    ds = dataset(args[0])
    # Only used to undo a failed guest clone (vms.php): guest disks only.
    if not re.fullmatch(GUEST_DISK_RE, ds.rsplit('/', 1)[-1]):
        reject('%s ist keine Gast-Disk, wird nicht gelöscht' % ds)
    zfs_guard(ds)
    rc, origin, _ = zfs(['get', '-H', '-o', 'value', 'origin', ds], merge=False)
    if rc != 0 or origin.strip() in ('', '-'):
        reject('%s ist kein Klon, wird nicht gelöscht' % ds)
    rc, out, _ = zfs(['destroy', ds])
    finish(rc, out)


def v_zfs_rollback(args):
    nargs(args, 1)
    snap = snapshot(args[0])
    zfs_guard(snap.split('@', 1)[0])
    rc, out, _ = zfs(['rollback', '-r', snap])
    finish(rc, out)


def v_zfs_clone(args):
    nargs(args, 2)
    snap = snapshot(args[0])
    target = dataset(args[1], 'Ziel-Dataset')
    source = snap.split('@', 1)[0]
    # Same parent as the source (a source that is a pool root counts as the
    # parent itself): the clone lands next to its origin, never elsewhere.
    parent = ds_parent(target)
    if parent is None or parent != (ds_parent(source) or source):
        reject('Ziel-Dataset muss im selben Eltern-Dataset liegen wie %s' % source)
    if 'ROOT' in target.split('/'):
        reject('Ziel-Dataset im Host-System (ROOT) nicht erlaubt')
    zfs_guard(source)
    # The clone inherits its mountpoint from the parent.
    parent_mp = zfs_mountpoint(parent)
    if parent_mp == 'legacy':
        reject('Eltern-Dataset %s hat mountpoint=legacy' % parent)
    if parent_mp.startswith('/') and system_mount(parent_mp.rstrip('/') + '/' + target.rsplit('/', 1)[-1]):
        reject('Klon würde unter einem System-Pfad eingehängt')
    rc, out, _ = zfs(['clone', snap, target])
    finish(rc, out)


def v_zfs_set_autosnap(args):
    nargs(args, 2)
    ds = dataset(args[0])
    value = 'true' if choice(args[1], ['on', 'off'], 'Zustand') == 'on' else 'false'
    rc, out, _ = zfs(['set', 'com.sun:auto-snapshot=' + value, ds])
    finish(rc, out)


def v_zfs_retention(args):
    nargs(args, 2)
    label = choice(args[0], sorted(ZFS_RETENTION), 'Intervall')
    keep = int_range(args[1], 1, 999, 'Anzahl')
    path = P(ZFS_RETENTION[label])
    if os.path.islink(path) or not os.path.isfile(path):
        reject('Cron-Datei nicht gefunden: %s' % ZFS_RETENTION[label])
    content = read_text(path)
    if '--keep=' not in content:
        reject('Kein --keep Parameter in Cron-Datei gefunden')
    new = re.sub(r'--keep=\d+', '--keep=%d' % keep, content)
    atomic_write(path, new, stat.S_IMODE(os.stat(path).st_mode))
    emit_json({'ok': True})


# ══════════════════════════════════════════════════════════
# fail2ban
# ══════════════════════════════════════════════════════════
JAIL_RE = r'[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}'  # same as F2B_SECTION_RE
F2B_LOG = '/var/log/fail2ban.log'


def v_f2b_status(args):
    nargs(args, 0, 1)
    argv = [binary('fail2ban-client'), 'status']
    if args:
        argv.append(check(args[0], JAIL_RE, 'Jail'))
    rc, out, err = run(argv, merge=False, timeout=60)
    finish(rc, out, err)


def v_f2b_unban(args):
    nargs(args, 2)
    jail = check(args[0], JAIL_RE, 'Jail')
    ip = args[1]
    if not valid_ip(ip):
        reject('Ungültig: IP')
    rc, out, _ = run([binary('fail2ban-client'), 'set', jail, 'unbanip', ip], timeout=60)
    finish(rc, out)


def v_f2b_restart(args):
    nargs(args, 0)
    rc, out, _ = run([binary('systemctl'), 'restart', 'fail2ban'], timeout=120)
    finish(rc, out)


# jail.local from the panel editor. fail2ban actions run commands as root,
# so only jail settings that select existing, root-owned filters/actions are
# allowed: no action/actionban/... keys, no *exec*/*command* keys, no
# %(...)s references except the log/backend names from paths-*.conf, and
# no characters that could break out of the action parameters that
# jail.conf builds from port/protocol/chain ("%(banaction)s[port="%(port)s"…]").
F2B_DIR = '/etc/fail2ban'
F2B_JAIL_LOCAL = F2B_DIR + '/jail.local'
F2B_SECTION_RE = r'[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}'
F2B_NAME_RE = r'[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}'
F2B_BOOL_RE = r'(?i:true|false|yes|no|on|off|1|0)'
F2B_TIME_RE = r'-1|[0-9]+(?:\.[0-9]+)?[ ]*[a-z]*(?:[ ]+[0-9]+(?:\.[0-9]+)?[ ]*[a-z]*)*'
F2B_LOG_REF_RE = r'%\((?:[a-z][a-z0-9_]*_log|syslog_[a-z0-9_]+)\)s'
F2B_MULTILINE = ('logpath', 'ignoreip')


def f2b_logpath_ok(value):
    for token in value.split():
        if token in ('tail', 'head'):
            continue
        if re.fullmatch(F2B_LOG_REF_RE, token):
            continue
        if not re.fullmatch(r'/[A-Za-z0-9_./*?+-]{1,255}', token) or '/../' in token + '/':
            return False
        real = os.path.realpath(P(token))
        if not real.startswith(P('/var/log') + '/'):
            return False
    return True


def f2b_banaction_ok(value):
    if not re.fullmatch(F2B_NAME_RE, value):
        return False
    base = P(F2B_DIR + '/action.d/' + value)
    return any(os.path.isfile(base + ext) and not os.path.islink(base + ext) for ext in ('.conf', '.local'))


F2B_KEYS = {
    'enabled': lambda v: bool(re.fullmatch(F2B_BOOL_RE, v)),
    'port': lambda v: bool(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9,: -]{0,199}', v)),
    'protocol': lambda v: v in ('tcp', 'udp', 'icmp', 'all'),
    'filter': lambda v: bool(re.fullmatch(F2B_NAME_RE + r'(?:\[mode=[a-z]{1,20}\])?', v)),
    'logpath': f2b_logpath_ok,
    'backend': lambda v: bool(re.fullmatch(r'auto|pyinotify|gamin|polling|systemd|%\([a-z][a-z0-9_]*_backend\)s', v)),
    'maxretry': lambda v: bool(re.fullmatch(r'[0-9]{1,6}', v)),
    'findtime': lambda v: bool(re.fullmatch(F2B_TIME_RE, v)),
    'bantime': lambda v: bool(re.fullmatch(F2B_TIME_RE, v)),
    'bantime.increment': lambda v: bool(re.fullmatch(F2B_BOOL_RE, v)),
    'bantime.factor': lambda v: bool(re.fullmatch(r'[0-9]{1,6}(?:\.[0-9]{1,6})?', v)),
    'bantime.maxtime': lambda v: bool(re.fullmatch(F2B_TIME_RE, v)),
    'ignoreip': lambda v: all(re.fullmatch(r'[A-Za-z0-9:][A-Za-z0-9.:/_-]{0,252}', t) for t in re.split(r'[\s,]+', v.strip()) if t),
    'banaction': f2b_banaction_ok,
    'chain': lambda v: bool(re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,29}', v)),
    'mode': lambda v: bool(re.fullmatch(r'[a-z]{1,20}', v)),
    # systemd journal match for backend = systemd, e.g. _SYSTEMD_UNIT=ssh.service + _COMM=sshd
    'journalmatch': lambda v: bool(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_=.@:/+ -]{0,499}', v)),
}


def jail_continuations(lines, i):
    """Continuation lines of the entry in LINES[i]: the indented lines that
    follow, comment lines in between skipped, up to a blank or unindented
    line. Returns (tuple of stripped values, list of their indices)."""
    values, idx = [], []
    for j in range(i + 1, len(lines)):
        line = lines[j].rstrip('\r')
        stripped = line.strip()
        if stripped == '':
            break
        if stripped[0] in '#;':
            continue
        if line[0] not in ' \t':
            break
        values.append(re.split(r'\s;', line, maxsplit=1)[0].strip())
        idx.append(j)
    return tuple(values), idx


def jail_local_entries(content):
    """(section, key, value, continuation lines) of every entry in CONTENT.
    Used to let unchanged entries of the jail.local on disk (root-owned,
    written by an admin) through, even if the panel would not accept them as
    new input. Only a complete, identical entry counts."""
    found = set()
    section = None
    lines = (content or '').split('\n')
    for i, raw in enumerate(lines):
        line = raw.rstrip('\r')
        stripped = line.strip()
        if stripped == '' or stripped[0] in '#;' or line[0] in ' \t':
            continue
        value_part = re.split(r'\s;', line, maxsplit=1)[0]
        m = re.fullmatch(r'\[([^\]]*)\]', value_part.strip())
        if m:
            section = m.group(1)
            continue
        m = re.fullmatch(r'([^=:\s][^=:]*?)\s*[=:]\s*(.*?)\s*', value_part)
        if m and section is not None:
            found.add((section, m.group(1), m.group(2), jail_continuations(lines, i)[0]))
    return frozenset(found)


def validate_jail_local(content, known=frozenset()):
    """Return None if CONTENT is an allowed jail.local, else the reason.
    KNOWN: (section, key, value, continuations) entries taken over unchanged
    from the file on disk; they pass as they are, with their continuation lines."""
    # CR included: configparser would split lines there (callers turn CRLF into LF first)
    if '\x00' in content or re.search(r'[\x01-\x08\x0b-\x1f\x7f]', content):
        return 'Steuerzeichen im Inhalt'
    section = None
    last_key = None
    lines = content.split('\n')
    skip = set()
    for no, raw in enumerate(lines, 1):
        if no - 1 in skip:
            continue
        line = raw.rstrip('\r')
        where = 'Zeile %d' % no
        stripped = line.strip()
        if stripped == '' or stripped[0] in '#;':
            last_key = None if stripped == '' else last_key
            continue
        # configparser: ';' after whitespace starts an inline comment.
        value_part = re.split(r'\s;', line, maxsplit=1)[0]
        if line[0] in ' \t':
            if last_key not in F2B_MULTILINE:
                return '%s: Fortsetzungszeile nur für logpath/ignoreip erlaubt' % where
            if not F2B_KEYS[last_key](value_part.strip()):
                return '%s: ungültiger Wert für %s' % (where, last_key)
            continue
        m = re.fullmatch(r'\[([^\]]*)\]', value_part.strip())
        if m:
            if not re.fullmatch(F2B_SECTION_RE, m.group(1)) or m.group(1).upper() in ('INCLUDES', 'DEFINITION', 'INIT'):
                return '%s: Sektion [%s] nicht erlaubt' % (where, m.group(1)[:64])
            section = m.group(1)
            last_key = None
            continue
        m = re.fullmatch(r'([^=:\s][^=:]*?)\s*[=:]\s*(.*?)\s*', value_part)
        if not m:
            return '%s: erwartet "schlüssel = wert" oder [sektion]' % where
        key, value = m.group(1), m.group(2)
        if section is not None and known:
            conts, idx = jail_continuations(lines, no - 1)
            if (section, key, value, conts) in known:
                skip.update(idx)
                last_key = None
                continue
        low = key.lower()
        if 'exec' in low or 'command' in low or low.startswith('action'):
            return '%s: Schlüssel "%s" nicht erlaubt (führt Befehle aus)' % (where, key[:64])
        if key not in F2B_KEYS:
            return '%s: Schlüssel "%s" nicht erlaubt (erlaubt: %s)' % (where, key[:64], ', '.join(sorted(F2B_KEYS)))
        if section is None:
            return '%s: Schlüssel außerhalb einer Sektion' % where
        if '%(' in value and key not in ('logpath', 'backend'):
            return '%s: %%(...)s-Verweis in %s nicht erlaubt' % (where, key)
        if value == '' and key in F2B_MULTILINE:
            last_key = key
            continue
        if not F2B_KEYS[key](value):
            return '%s: ungültiger Wert für %s' % (where, key)
        last_key = key
    return None


def v_f2b_write(args):
    nargs(args, 0)
    content = read_stdin(256 * 1024)
    if '\r' in content:
        content = content.replace('\r\n', '\n')
    # fail2ban reads jail.local through configparser in text mode, where a
    # lone CR ends a line too; the check here splits at LF only.
    if '\r' in content:
        reject('jail.local abgelehnt: einzelnes CR (\\r) im Inhalt')
    path = P(F2B_JAIL_LOCAL)
    known = jail_local_entries(read_text(path)) if os.path.isfile(path) and not os.path.islink(path) else frozenset()
    err = validate_jail_local(content, known)
    if err:
        reject('jail.local abgelehnt: ' + err)
    if content and not content.endswith('\n'):
        content += '\n'
    path = P(F2B_JAIL_LOCAL)
    if os.path.islink(path):
        reject('Ziel ist ein Symlink: %s' % F2B_JAIL_LOCAL)
    if not os.path.isdir(P(F2B_DIR)):
        reject('%s fehlt (fail2ban nicht installiert?)' % F2B_DIR)
    existed = os.path.exists(path)
    old = read_text(path) if existed else None
    old_mode = stat.S_IMODE(os.stat(path).st_mode) if existed else 0o644
    if existed:
        backup = backup_and_write(path, content)
    else:
        atomic_write(path, content, 0o644)
        backup = None

    def restore():
        if existed:
            atomic_write(path, old, old_mode)
            if backup:
                remove_file(backup)  # same content as the restored file
        else:
            remove_file(path)

    rc, out, _ = run([binary('fail2ban-client'), '-t'], timeout=120)
    if rc != 0:
        restore()
        emit_json({'ok': False, 'error': 'fail2ban-Konfigurationstest fehlgeschlagen, vorherige jail.local wiederhergestellt',
                   'output': out.strip()[-4000:], 'restored': True}, 1)
    rc_active, _, _ = run([binary('systemctl'), 'is-active', '--quiet', 'fail2ban'], timeout=30)
    if rc_active != 0:
        emit_json({'ok': True, 'changed': backup is not None or not existed, 'backup': strip_root(backup),
                   'reloaded': False, 'output': 'fail2ban läuft nicht, Konfiguration gespeichert und geprüft'})
    rc, out, _ = run([binary('fail2ban-client'), 'reload'], timeout=120)
    if rc != 0:
        restore()
        rc2, out2, _ = run([binary('fail2ban-client'), 'reload'], timeout=120)
        emit_json({'ok': False, 'error': 'fail2ban reload fehlgeschlagen, vorherige jail.local wiederhergestellt',
                   'output': (out.strip() + '\n' + out2.strip()).strip()[-4000:], 'restored': True}, 1)
    emit_json({'ok': True, 'changed': backup is not None or not existed, 'backup': strip_root(backup),
               'reloaded': True, 'output': out.strip()[-4000:]})


def v_f2b_log(args):
    nargs(args, 0)
    try:
        with open(P(F2B_LOG), 'rb') as fh:
            # Only the end of the file: the log can be large
            start = max(0, fh.seek(0, os.SEEK_END) - 256 * 1024)
            fh.seek(start)
            if start:
                fh.readline()
            lines = fh.read(256 * 1024).decode('utf-8', 'replace').splitlines()[-80:]
    except OSError:
        sys.exit(1)
    sys.stdout.write('\n'.join(lines) + ('\n' if lines else ''))
    sys.exit(0)


# ══════════════════════════════════════════════════════════
VERBS = {
    'cron-set': v_cron_set,
    'cron-remove': v_cron_remove,
    'apt-update': v_apt_update,
    'apt-upgrade-start': v_apt_upgrade_start,
    'apt-upgrade-run': v_apt_upgrade_run,
    'apt-install': v_apt_install,
    'apt-repo-toggle': v_apt_repo_toggle,
    'apt-repo-create': v_apt_repo_create,
    'apt-repo-nosub': v_apt_repo_nosub,
    'apt-repo-ceph-nosub': v_apt_repo_ceph_nosub,
    'nginx-site-write': v_nginx_site_write,
    'nginx-site-enable': v_nginx_site_enable,
    'nginx-site-delete': v_nginx_site_delete,
    'nginx-site-read': v_nginx_site_read,
    'nginx-test': v_nginx_test,
    'nginx-reload': v_nginx_reload,
    'nginx-start': v_nginx_start,
    'panel-public': v_panel_public,
    'certbot-certificates': v_certbot_certificates,
    'certbot-plugins': v_certbot_plugins,
    'certbot-certonly': v_certbot_certonly,
    'certbot-renew': v_certbot_renew,
    'certbot-nginx': v_certbot_nginx,
    'certbot-delete': v_certbot_delete,
    'cf-cred-write': v_cf_cred_write,
    'cf-cred-delete': v_cf_cred_delete,
    'sysconf-read': v_sysconf_read,
    'sysctl-conf': v_sysctl_conf,
    'sysctl-runtime': v_sysctl_runtime,
    'interfaces-nat': v_interfaces_nat,
    'nat-masq': v_nat_masq,
    'nat-list': v_nat_list,
    'wg-write': v_wg_write,
    'wg-delete': v_wg_delete,
    'wg-service': v_wg_service,
    'wg-peer-add': v_wg_peer_add,
    'wg-peer-remove': v_wg_peer_remove,
    'wg-dump': v_wg_dump,
    'wg-log': v_wg_log,
    'pvesh-get': v_pvesh_get,
    'pvesh-create': v_pvesh_create,
    'pvesh-set': v_pvesh_set,
    'pvesh-delete': v_pvesh_delete,
    'guest-conf-clone': v_guest_conf_clone,
    'lxc-net-inspect': v_lxc_net_inspect,
    'lxc-route-fix': v_lxc_route_fix,
    'zpool-list': v_zpool_list,
    'zfs-list': v_zfs_list,
    'zfs-snapshots-of': v_zfs_snapshots_of,
    'zfs-snapshot': v_zfs_snapshot,
    'zfs-destroy-snapshot': v_zfs_destroy_snapshot,
    'zfs-destroy-clone': v_zfs_destroy_clone,
    'zfs-rollback': v_zfs_rollback,
    'zfs-clone': v_zfs_clone,
    'zfs-set-autosnap': v_zfs_set_autosnap,
    'zfs-retention': v_zfs_retention,
    'f2b-status': v_f2b_status,
    'f2b-unban': v_f2b_unban,
    'f2b-restart': v_f2b_restart,
    'f2b-log': v_f2b_log,
    'f2b-write': v_f2b_write,
}


def main(argv):
    os.umask(0o022)
    if len(argv) < 2:
        sys.stderr.write('root-helper: Verb fehlt\n')
        return EXIT_REJECT
    verb, args = argv[1], argv[2:]
    func = VERBS.get(verb)
    try:
        if func is None:
            reject('Unbekanntes Verb: %s' % CTRL_RE.sub('?', verb)[:64])
        if len(args) > 200:
            reject('Zu viele Argumente')
        for a in args:
            if len(a) > MAX_ARG or CTRL_RE.search(a):
                reject('Steuerzeichen oder zu langes Argument')
        func(args)
    except Reject as exc:
        sys.stderr.write('root-helper: %s\n' % exc)
        return EXIT_REJECT
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
