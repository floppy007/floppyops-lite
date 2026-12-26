# Root helper

Since v1.6.0 the panel (www-data) runs nothing as root except three programs:

```
Defaults!/usr/local/libexec/floppyops-lite/root-helper env_reset
www-data ALL=(root) NOPASSWD: /usr/local/libexec/floppyops-lite/root-helper *
Defaults!/usr/local/sbin/floppyops-lite-update env_reset
www-data ALL=(root) NOPASSWD: /usr/local/sbin/floppyops-lite-update --panel
www-data ALL=(root) NOPASSWD: /usr/local/libexec/floppyops-lite/pam_auth.py --user *
```

Up to v1.5.1 the sudoers file had about 95 rules, about 70 of them with `*`.
In sudo, `*` matches every character including `/` and spaces, so rules like
`certbot *`, `zfs *`, `pvesh *`, `tee /etc/nginx/sites-available/*` or
`cat /etc/wireguard/*` were each a way from www-data to root.

## How it works

- Source: `helpers/root-helper.py` (Python 3, standard library only).
  Installed by `update.sh` (`install_root_helper`) and `setup.sh` to
  `/usr/local/libexec/floppyops-lite/root-helper`, `root:root 0755`.
  Updates from v1.5.x run the old updater, which sources the new
  `helpers/sudoers-rules.sh`; that file installs the helper in this one case
  (`_floppyops_legacy_install_root_helper`).
- Call: `sudo -n root-helper VERB ARG…`. File content (nginx vhost, WireGuard
  config, Cloudflare token, PSK) goes via stdin, at most 1 MiB.
- PHP side: `runRootHelper($verb, $args, $stdin)` in `index.php` (proc_open
  with an argv array, no shell). Helpers on top: `rootHelperText`,
  `rootHelperJson`, `pveGet/pveCreate/pveSet/pveDelete`, and
  `rootHelperShellCommand` for the two background jobs (apt upgrade log,
  delayed snapshot delete), which quotes every word with `escapeshellarg`.
- Every verb is a fixed function. Unknown verbs, more than 200 arguments,
  arguments over 4096 bytes and any control character (including newline and
  tab) are refused before the verb runs.
- The helper builds all paths itself from validated names (no path ever comes
  from PHP), never passes a value that starts with `-` where a tool could read
  it as an option, runs tools via argv without a shell, with a clean
  environment (`PATH=/usr/sbin:/usr/bin:/sbin:/bin`, `LC_ALL=C`), and writes
  files atomically (temp file in the same directory, fsync, rename; on
  `/etc/pve` without chown/chmod because pmxcfs does not support it). Targets
  that are symlinks are refused.
- Content is checked again in the helper, not only in PHP (the helper is
  stricter than `nginxValidateSiteConfig`):
  - nginx vhosts. Directive names are a denylist, because hand-edited sites
    may use any proxy or static directive: no `load_module`, `*_by_lua`,
    `lua_/perl_/js_/mruby_/wasm_/passenger_*`, `*_temp_path`, `*_cache_path`,
    no module directives that load files when nginx starts (`xslt_stylesheet`,
    `geoip_*`, `geoip2`, `modsecurity*`, `ip2location*`, `acme_*` and similar).
    Everything that makes the root nginx master open a file or socket is
    checked against an allowlist: `listen` only `[addr:]port` (IPv4, `[IPv6]`,
    `*`) plus known flags, never `unix:`; includes only `snippets/*.conf`, the
    `*_params` files and the certbot options; logs only under `/var/log/nginx`,
    and only while that directory is root-owned and not group/other-writable;
    TLS file directives (`ssl_certificate*`, `ssl_dhparam`, `ssl_password_file`,
    `ssl_trusted_certificate`, `ssl_client_certificate`, `ssl_crl`,
    `ssl_stapling_file`, `ssl_session_ticket_key`, also the `proxy_/grpc_/uwsgi_`
    variants) only with a resolved path under `/etc/letsencrypt/`, `/etc/ssl/`,
    `/etc/nginx/ssl/` or the PVE certificates (`/etc/pve/local/pve-ssl.*`,
    `pveproxy-ssl.*`); `root`/`alias` must not point into the panel install
    directory (a variable before that path counts as pointing into it).
  - WireGuard: hook lines on the same allowlist as `wgValidatePostHook` (a
    hook line identical to the one already in the file on disk is kept). Only
    printable ASCII, tab and CR outside comments, no control characters at
    all, because wg-quick trims with bash `[[:space:]]`. Comments may contain
    non-ASCII text (peer names).
  - PVE guest configs: no `hookscript:`, no `lxc.hook.*`.
  - ZFS: rollback, clone and clone-destroy refuse datasets with a `ROOT`
    component and datasets mounted on `/`, under `/etc`, `/usr`, `/var`,
    `/boot`, `/root`, `/bin`, `/sbin`, `/lib*`, `/dev`, `/proc`, `/sys`, `/run`,
    or with `mountpoint=legacy` (read with `zfs get mountpoint`). A clone must
    land in the same parent dataset as its source, and the mountpoint it would
    inherit is checked the same way. `zfs-destroy-clone` only accepts guest
    disks (`vm|subvol|base-VMID-disk-N`). Rollback stays open for other data
    datasets because the ZFS page offers it for every snapshot.
- Exit codes: `2` = refused (`root-helper: reason` on stderr), `124` =
  timeout, otherwise the tool's own exit code.
- nginx site directories: `floppyops_secure_nginx_sites` in
  `helpers/sudoers-rules.sh` (used by `setup.sh`, `update.sh` and the legacy
  path) makes the directories `root:root 0755` and regular files
  `root:root 0644`. Symlinks that do not resolve to a root-owned file directly
  in `sites-available`, subdirectories, hard-linked files and other entries are
  moved to `/var/lib/floppyops-lite/nginx-quarantine/<timestamp>/` (root,
  0700) and logged. If `nginx -t` fails afterwards, they are put back.
- Tests: `FLOPPYOPS_ROOT_HELPER_TEST_ROOT=/tmp/x` puts every path under
  `/tmp/x` and runs tools from `/tmp/x/bin`. It is ignored as soon as
  `SUDO_USER`, `SUDO_UID`, `SUDO_GID` or `SUDO_COMMAND` is set, and sudo resets
  the environment anyway (`env_reset`).
  PHP-side checks without a helper: `php tests/wireguard-peers.test.php`
  (peer block removal, interface names) and `php tests/security-fw.test.php`
  (firewall rules with protocol, error reporting, `sec-fw-enable` safety, with a
  stubbed `runRootHelper`).

## Verbs

Tests column: `T` = `tests/root-helper.test.py` (valid call, exact argv or
file content, and the refusals listed), `X` = static PHP cross-check in the
same test, `PVE` = needs a real Proxmox host to confirm behaviour.

| Verb | Arguments | Validation in the helper | PHP call sites | Tested |
|---|---|---|---|---|
| `cron-set` | `app\|system HOUR DOW` | kind fixed, hour 0-23, dow 0-7; lines as before; `app` needs the updater in `/usr/local/sbin`; removes old cron.daily file | updates.php `app-cron-save`, `cron-save` | T: exact line, 0644 root, hour 24, dow 8, `-1`, `4 root id`, path as kind, missing updater |
| `cron-remove` | `app\|system` | kind fixed | updates.php | T |
| `apt-update` | `[quiet]` | only the word `quiet` (`-qq`) | updates.php `apt-refresh`, repo toggle | T: `-o` refused, clean env |
| `apt-upgrade-start` | none | refuses a second run; starts `apt-upgrade-run` as systemd unit `floppyops-lite-apt-upgrade`, so a php-fpm restart during the upgrade does not kill it | updates.php `apt-upgrade` | T: unit, start error, already running |
| `apt-upgrade-run` | none | fixed `dist-upgrade` + `autoremove`, keeps changed config files; log `/var/log/floppyops-lite-apt-upgrade.log`, state `/var/lib/floppyops-lite/apt-upgrade.json` | the unit above | T: argv, state, error, options refused |
| `apt-install` | `certbot-nginx\|certbot-dns-cloudflare\|zfs-auto-snapshot` | package set fixed | nginx.php (certbot, DNS plugin), zfs.php | T: other package refused |
| `apt-repo-toggle` | `FILE on\|off` | file name `[A-Za-z0-9_.-]+\.(list\|sources)` in `/etc/apt/sources.list.d`, existing file only; `.sources` via `Enabled:`, `.list` on uncomments only `deb`/`deb-src` lines | updates.php `repo-toggle` | T: `.list`, `.sources`, other comments kept, `../`, `/`, wrong suffix |
| `apt-repo-create` | `COMPONENT CODENAME` | component `pve-enterprise` or `pve-no-subscription`, codename `[a-z]{2,20}`; content built by the helper | updates.php | T: free component, codename with space |
| `apt-repo-nosub` | `CODENAME` | as above | updates.php | T: newline refused |
| `apt-repo-ceph-nosub` | `FILE CODENAME` | as toggle; only URI/component lines are rewritten; refused (file unchanged) if the Ceph repository name cannot be read from a `URIs:` line | updates.php | T: unclear name |
| `nginx-site-write` | `NAME` + stdin | name `[A-Za-z0-9_][A-Za-z0-9._-]{0,199}`; content check (see above); panel vhost and symlink targets refused, also a `sites-enabled` symlink that does not point to `sites-available/NAME` (a dangling link to it is repaired by the write); 0644 root | nginx.php `nginxWriteSite` (add, update, save, SSL, fixes) | T: 36 forbidden contents (incl. `listen unix:`, TLS files outside the cert dirs, module directives, root/alias into the panel), allowed listen/TLS variants, log dir check, every `nginxBuildSiteConfig` variant, `../`, `/`, leading `-`, panel vhost (3 ways), symlink |
| `nginx-site-enable` | `NAME` | as above; symlink to `sites-available/NAME` | nginx.php add | T |
| `nginx-site-delete` | `NAME` | as above, panel vhost refused; returns `remaining` | nginx.php delete, rollback paths | T |
| `nginx-site-read` | `NAME` | as above; reads only regular files inside `sites-available` | nginx.php, security.php `secReadRootFile` fallback | T: symlink not followed |
| `nginx-test`, `nginx-reload`, `nginx-start` | none | fixed | nginx.php, security.php | T |
| `panel-public` | `on` or `off CLIENT [NET ...]` | `on` stores the IP list in `/etc/floppyops-lite/panel-whitelist`, `off` restores it or takes the given one; IPs/networks parsed, `/0` refused, refused if CLIENT is not covered; helper edits only the panel vhost (`server-admin-ssl`/`server-admin`), runs `nginx -t`, rolls back on failure | security.php `app-public-toggle` | T: on, off, rollback |
| `certbot-certonly` | `nginx\|dns NAME keep\|force DOMAIN…` | domains as in nginx.php, no leading `-`, wildcards only with `dns`; credentials path built from NAME | nginx.php `nginxAcquireCert` | T: `--deploy-hook`, `-d…`, wildcard main domain, `manual` |
| `certbot-renew`, `certbot-nginx` | `NAME [force]` | cert name `(\*\.)?[A-Za-z0-9][A-Za-z0-9._-]*` | nginx.php `nginx-renew`, SSL fix | T: `--pre-hook` refused |
| `certbot-delete`, `certbot-certificates`, `certbot-plugins` | `NAME` / `[NAME]` / none | as above | nginx.php | T: `/`, `--config-dir` |
| `cf-cred-write` | `MAINDOMAIN` + stdin token | domain; token `[A-Za-z0-9_-]{20,200}`; file `/etc/letsencrypt/cloudflare-DOMAIN.ini` 0600 | nginx.php `nginxSaveCfToken` | T: newline in token, short token |
| `cf-cred-delete` | `SITENAME` | site name pattern | nginx.php delete | T: `../` |
| `sysconf-read` | `sysctl\|interfaces` | fixed files (`sysctl` = `/etc/sysctl.d/99-floppyops-lite.conf`, empty if missing; symlink refused) | nginx.php checks | T: other path refused, missing drop-in, symlink |
| `sysctl-conf` | `ipv4_fwd\|ipv6_fwd\|ndp_proxy` | key fixed, value always 1; writes the drop-in `/etc/sysctl.d/99-floppyops-lite.conf` (created 0644 if missing, else backup `.bak-YmdHis`; Debian 13 has no `/etc/sysctl.conf`), then `sysctl -p` on it; JSON `changed`, `backup`, `applied`, `warning` if an existing `/etc/sysctl.conf` sets the key to another value (it is loaded later and is not changed) | nginx.php fixes | T: new drop-in without sysctl.conf, append + backup, warning, symlink |
| `sysctl-runtime` | same | fixed `sysctl -w` | nginx.php fixes | T |
| `interfaces-nat` | `BRIDGE SUBNET IFACE` | interface names `[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,14}` (no leading `-`), IPv4 CIDR; bridge must exist; backup | nginx.php NAT fix | T: newline, `;`, extra words, leading `-`, missing bridge |
| `nat-masq`, `nat-list` | `SUBNET IFACE` / none | as above; `-C` before `-A` | nginx.php | T: `--modprobe` |
| `wg-write` | `IFACE [new]` + stdin | iface `[A-Za-z0-9][A-Za-z0-9_.-]{0,14}`; hook allowlist; `new` refuses existing file; `root:www-data 0640` | wireguard.php `wgWriteConf` (create, import, save, peers) | T: 5 forbidden hooks, non-ASCII space in key/value, invalid UTF-8, control characters, umlauts in comments allowed, kept hook from disk, changed hook, `../`, `/`, length |
| `wg-delete` | `IFACE` | as above | wireguard.php | T |
| `wg-service` | `start\|stop\|restart\|enable\|disable IFACE` | fixed actions, unit `wg-quick@IFACE` | wireguard.php `wgService` | T: `mask` refused |
| `wg-peer-add` | `IFACE PUBKEY ALLOWED KEEPALIVE` + stdin PSK | key `[A-Za-z0-9+/]{43}=`, CIDR list, keepalive 0-65535; PSK in a private 0600 temp file, removed afterwards | wireguard.php peer add | T: option instead of key, extra words in AllowedIPs, bad PSK |
| `wg-peer-remove`, `wg-dump`, `wg-log` | `IFACE PUBKEY` / none / `IFACE 10-500` | as above | wireguard.php | T |
| `pvesh-get` | `PATH [text]` | path from a fixed list (firewall, guest config/status, lists, storage, nextid) | firewall.php, security.php, vms.php, wireguard.php, index.php | T, X: every pvesh call in the PHP code matches the list |
| `pvesh-create` | `PATH --opt val…` | path list (firewall rules, CT snapshot, clone, status start/stop/reboot/shutdown); options per path, each value validated, no value with leading `-` | firewall.php, security.php, vms.php, wireguard.php | T: `/access/users`, `/nodes/x/execute`, new CT, option in value; X; PVE |
| `pvesh-set` | `PATH --opt val…` | firewall options (`enable`, `policy_in`), guest config (`cores`, `memory`, `swap`, `onboot`, `delete net0..99`, only `delete` repeats) | firewall.php, security.php, vms.php | T: `hookscript`, `mp0`, `onboot 2`, duplicate option; X; PVE |
| `pvesh-delete` | `PATH` | firewall rule position, CT snapshot | firewall.php, security.php, vms.php | T, X |
| `guest-conf-clone` | `lxc\|qemu SRC NEW NAME [opts]` | VMIDs, hostname, `--ip/--gw/--ip6/--gw6/--bridge/--dns` validated; same transform as before in vms.php; VMs get a new `smbios1` uuid and `vmgenid`; result without `hookscript`/`lxc.hook.*`; new id must be free | vms.php `snap-clone` | T: newline in name, `,mp0=` in IP, bridge, DNS, unknown option, `../`, hook in source; PVE |
| `lxc-net-inspect` | `VMID` | fixed commands inside the CT; JSON | wireguard.php route audit | T: only fixed argv |
| `lxc-route-fix` | `VMID GW IFACE persist\|runtime ROUTE…` | IPv4, iface name, IPv4 CIDR; script text built by the helper | wireguard.php route fix | T: `; id`, quote injection, bad gateway; PVE |
| `zpool-list`, `zfs-list` | none / `dashboard\|status\|snapshots\|names` | fixed argv | zfs.php, dashboard.php | T |
| `zfs-snapshots-of` | `DATASET` | dataset name, no leading `-`, no `.`-components | vms.php, zfs.php | T |
| `zfs-snapshot` | `DATASET NAME` | dataset + snapshot part; not on host system datasets (`ROOT` component) | zfs.php | T: space in dataset, ROOT |
| `zfs-destroy-snapshot` | `SNAP` | must contain `@` (never a dataset); not on host system datasets (`ROOT` component), so the host's recovery points stay; `/var/lib/vz` and other data datasets are fine | zfs.php | T: dataset, `-r`, ROOT snapshot, `/var/lib/vz` |
| `zfs-destroy-clone` | `DATASET` | guest disk name only, host/system guard (see above), only if `origin` is not `-` | vms.php cleanup | T: non-guest dataset, ROOT |
| `zfs-rollback`, `zfs-clone` | `SNAP` / `SNAP TARGET` | as above; host/system guard; clone target in the source's parent dataset, inherited mountpoint checked | zfs.php, vms.php | T: leading `-`, `..`, ROOT, mountpoint `/` and `/var/...`, legacy, other parent, inherited `/etc` |
| `zfs-set-autosnap` | `DATASET on\|off` | property fixed | zfs.php | T: other property |
| `zfs-retention` | `LABEL KEEP` | label from a fixed set, keep 1-999; edits only `--keep=` in `/etc/cron.<label>/zfs-auto-snapshot`, mode kept | zfs.php | T |
| `f2b-status`, `f2b-unban`, `f2b-restart`, `f2b-log` | `[JAIL]` / `JAIL IP` / none / none | jail `[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}` (same as the section names of `f2b-write`), IP without zone id; log = last 80 lines of `/var/log/fail2ban.log` | fail2ban.php, dashboard.php | T: space, extra words, leading `-` |
| `f2b-write` | stdin | only `/etc/fail2ban/jail.local` (0644 root, backup `.bak-YmdHis`, symlink refused). Every line: comment, `[section]` (`[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}`, not `INCLUDES/Definition/Init`) or `key = value` with key from `enabled port protocol filter logpath backend maxretry findtime bantime bantime.increment bantime.factor bantime.maxtime ignoreip banaction chain mode journalmatch`; entries that stand unchanged in the current jail.local on disk (same section, key, value and continuation lines) pass as they are, so an admin's own lines do not block saving; `action*`, `*exec*`, `*command*` refused; each value has its own pattern (no quotes, brackets except `filter = name[mode=x]`, `%`, `$`, `;`); `%(…)s` only `*_log`/`syslog_*` in `logpath` and `*_backend` in `backend`; `logpath` resolved (realpath) under `/var/log/`; `banaction` = name of a file in `action.d`; continuation lines only for `logpath`/`ignoreip`. Then no lone CR (fail2ban's configparser would split lines there, CRLF is turned into LF); `fail2ban-client -t` and, if the service runs, `reload`; on failure the old file is restored (removed if new) | fail2ban.php `f2b-save` | T: valid file, backup, restore after failed test/reload, 28 refused contents |

## Static cross-check of PHP call sites

`tests/root-helper.test.py` (section "PHP-Abgleich") checks:

- every verb used in PHP (`runRootHelper`, `rootHelperShellCommand`,
  `nginxSystemRun`, `nginxSystemWriteFile`, `aptRepoHelper`) exists in the
  helper;
- no direct `sudo …` tool call is left in PHP (only `buildSudoCommand` for the
  updater and the PAM helper);
- every `pveGet/pveCreate/pveSet/pveDelete` and `pvesh-*` path in PHP, with
  sample values for node and VMID, matches the helper's path list.

Checked by reading the code (PHP validation vs. helper validation):

- The helper is never looser than PHP. Where it is stricter, a request PHP
  accepted is now refused with an error instead of reaching the tool:
  nginx site files and fail2ban jails starting with `-`, ZFS dataset
  components starting with `.`, invalid IPv4 octets (`999.1.1.1/24`), old
  certificate names with characters outside the cert-name pattern, WireGuard
  interface names over 15 characters (Linux limit anyway).
- PVE option values come from PHP code that already restricts them
  (`ACCEPT/DROP/REJECT`, `in/out`, numeric ports, `[\d./]+` sources).
  Comments and clone descriptions are now sent as one line without a
  leading `-`, since the helper refuses control characters in arguments.
- Firewall templates with a rule the helper refuses (for example a macro or
  source outside the patterns) fail for that rule only.

## Not routed through the helper

- Read-only status checks without root (`systemctl is-active`, `ip`, `hostname`)
  run without sudo.
