# Changelog

## v1.6.1 (2026-12-26): fixes from a full audit

Every page was operated in a real browser against a Proxmox test host, and each finding was checked twice before it was fixed.

### Changed: second factor at login
- **The login asks for the second factor set up in PVE**, for the PVE realm and for the Linux (PAM) login. Supported: authenticator app (TOTP), security key or passkey (WebAuthn), recovery key and Yubico OTP. PVE itself checks the answer, so its lockout and recovery key rules apply. Before, accounts with a second factor could not use the PVE login at all.
- **Accounts without a second factor log in as before**, also while PVE is not running.
- Security keys work only if the panel's address belongs to the WebAuthn domain set in PVE (Datacenter, Options). Otherwise use the app or a recovery key.
- **Locked out?** On the host as root: `pveum user tfa list`, then `pveum user tfa unlock <user>` or `pveum user tfa delete <user>`.

### Fixed: could lock you out or damage data
- **Enabling the firewall** opened only 22 and 8006. Now every port in use (panel, nginx, WireGuard, other services) gets an ACCEPT rule first. The dialog lists what is opened, which risky services will be closed, and which guests have their own firewall that takes effect. Ports already named by a rule (port, list, range or any PVE macro) keep that rule.
- **Node firewall status:** with the datacenter firewall on, a node counts as protected unless it is switched off explicitly, as in PVE. Before, it was shown as off with an enable button.
- **"Close" for the panel** inserted fixed networks. Now it uses the address list that was configured before, or asks for one, and refuses a list without your own address. All server blocks of the panel vhost are covered; allow/deny rules of single locations stay.
- **ZFS rollback** is refused while the guest is running.
- **Clone from snapshot** is refused if a disk or mount is not part of the snapshot (passed-through disks, bind mounts, other storages). Every NIC gets its own MAC address, "disconnected" covers all NICs, and a new IP also replaces DHCP.
- **System updates** run as their own systemd unit and keep running when the update restarts PHP. Changed config files are kept. An interrupted run no longer blocks the next one.
- **nginx:** adding a site never overwrites an existing one. Editing keeps `https://` targets and asks before removing lines the form does not know. A certificate that another site uses is not deleted.
- **WireGuard:** editing a tunnel changes only the edited settings; MTU, DNS, Table and comments stay. Stop and restart ask first.
- **Guest firewall:** template rules are created before the policy is set to DROP and taken back if one is refused. A rule with an invalid port or source is refused instead of saved without it. Deleting a rule checks that the list has not changed in the meantime.

### Fixed: results
- Failed actions no longer report success (firewall, repositories, schedules, autostart, container routes, tunnel start, templates), and lists that cannot be loaded show an error instead of "empty".
- The subscription status is read as root. It was always shown as missing.
- Auto-snapshot switches show the real setting.
- The nightly system update logs all steps. `update.sh` renews the cron line.
- Failed sudo rules appear in the update status.

### Changed
- Slow requests no longer block the rest of the panel. Changes run one after another across all logins.
- The guest firewall list reads `/etc/pve` directly and loads in a fraction of the time. Lists are fresh after every change.
- Stop and restart of a guest ask first. Click outside and Escape close every dialog, except a running site setup.
- Reloading the page returns to the open tab.
- Login: one counter per account; a PAM login with another realm is refused.
- The first run of the signed updater trusts only the pinned release key.
- The root helper no longer allows cloning, snapshots, storage lists and removing NICs through the PVE API, the panel does not use them.
- Removed: the VM clone dialog that no button opened, with its endpoints. Cloning works from ZFS snapshots.

### Tests
- New: `login-tfa` (PHP), `pam-auth` (Python), `action-lock`, `panel-cache`, `guest-fw`, `nginx-site`, `zfs-guest` (PHP) and `wg-config` (node). More cases in `root-helper`, `security-fw`, `update-status`, `update-signing`.

## v1.6.0 (2026-12-17): one root helper instead of sudo wildcards

Everything the panel does as root now goes through one root-owned helper that checks every argument. The sudoers file shrinks from about 95 rules to three.

### Security
- **Root helper.** New `helpers/root-helper.py`, installed as `/usr/local/libexec/floppyops-lite/root-helper` (`root:root 0755`). It knows a fixed list of verbs (cron, apt and repositories, nginx sites, certbot, Cloudflare credentials, sysctl and NAT, WireGuard, PVE API, guest config clone, container routes, ZFS, fail2ban). It validates every argument, builds all file paths itself, runs tools without a shell and with a clean environment, and writes files atomically. File content (nginx vhosts, WireGuard configs, tokens, keys) is passed on stdin and checked again by the helper: nginx directives and log paths, WireGuard hook lines, and no `hookscript`/`lxc.hook.*` in cloned guest configs. The PVE API is limited to the paths and options the panel uses. See `docs/ROOT-HELPER.md`.
- **sudoers.** www-data may run exactly the root helper, `floppyops-lite-update --panel` and the PAM helper. All per-tool rules (`certbot *`, `zfs *`, `pvesh *`, `tee …/*`, `cat …/*` and others) are gone.
- **nginx site directories** (`sites-available`, `sites-enabled`) belong to `root:root 0755` again. Before, they were `root:www-data 0775`. `setup.sh` and `update.sh` set this, and existing vhost files are handed to root.
- **Stricter checks in the helper** (from a review before release): nginx `listen` only on IP ports, TLS key/certificate files only from the certificate directories, more module directives that load files refused, no second vhost serving the panel directory, log paths only while `/var/log/nginx` is root-only; ZFS rollback/clone/clone-destroy refuse the host's own datasets and system mountpoints, clones stay next to their source; WireGuard configs may contain only ASCII outside comments; wildcard certificates only with DNS validation; interface names cannot start with `-`; enabling a `.list` repository uncomments only `deb` lines.
- **nginx site directories** are cleaned up by one shared function in `setup.sh` and `update.sh`: stray symlinks, subdirectories and hard links are moved to `/var/lib/floppyops-lite/nginx-quarantine/` (put back only if they made a working `nginx -t` fail; a config that already failed before keeps them aside). `setup.sh` installs the root helper from the source tree.
- Root writes no longer go through staging files in `/tmp`. WireGuard preshared keys reach `wg` through a 0600 temporary file the helper creates and removes, instead of a file www-data left in `/tmp`.

### Changed
- PHP calls the helper through one function, `runRootHelper()`, with an argument array (no shell). JSON responses of the API are unchanged.
- Requests the helper refuses return an error instead of reaching the tool. This affects edge cases that were accepted before: nginx files or fail2ban jails whose name starts with `-`, rolling back a vhost that contains directives the editor does not allow, saving a WireGuard config with a changed hook line outside the allowlist, and cloning a guest whose config uses a hookscript or `lxc.hook.*`, ZFS rollback of datasets mounted under `/var` (for example `/var/lib/vz`) or with `mountpoint=legacy`, and nginx sites with `root /var/www/$host`-style paths. ZFS clones must now land in the source's parent dataset (before, any dataset name was accepted), and the ZFS page suggests such a target. ZFS rollback refuses the host's own datasets (`ROOT`, system mountpoints); snapshots of the host system datasets (`ROOT`) are neither created nor deleted from the panel. Firewall rule comments and clone descriptions are sent as one line.
- Read-only `systemctl is-active` checks run without sudo.
- New tests: `tests/update-status.test.php` (status of the background update), `tests/root-helper.test.py` (every verb, valid calls and refusals, against a fake root) and more checks in `tests/update-signing.test.sh` (helper install, nginx directory permissions, sudoers rules).

### Fixed (end-to-end test before release)
- **WireGuard: removing a peer no longer deletes the peers before it.** `wg-remove-peer` dropped every `[Peer]` block in front of the removed one. Peer blocks are now cut out by one function (`wgRemovePeerBlock`) that `wg-update-peer` uses as well; tests in `tests/wireguard-peers.test.php`. A failed write is reported.
- **Host firewall:** rules with a port are created with `proto tcp` (PVE refuses a port without protocol; the rule dialog has a TCP/UDP choice). Failed `pvesh` calls return `ok:false` with the error. `sec-fw-enable` only switches the firewall on after the SSH (22) and 8006 ACCEPT rules were created and read back; on DC level these rules are checked in the cluster rules. Tests in `tests/security-fw.test.php`.
- **fail2ban:** saving `jail.local` goes through the new helper verb `f2b-write` (allowlist of jail settings, `banaction` only from `action.d`, log paths only under `/var/log`, no `action*`/`*exec*`/`*command*` keys, backup, `fail2ban-client -t` and `reload`, old file restored on failure). Before, the panel wrote it as www-data, which failed and still reported success. Filter files are not saved from the panel. A missing `jail.local` opens as an empty file.
- **nginx-save** restores the previous site file when `nginx -t` fails.
- **System checks (sysctl) on PVE 9 / Debian 13**, which has no `/etc/sysctl.conf`: the fixes write `/etc/sysctl.d/99-floppyops-lite.conf` and load it. A conflicting value in an existing `/etc/sysctl.conf` is shown as a warning.
- **Clone of a running container** no longer blocks the request for 60 seconds; the temporary snapshot is deleted in a detached background job (retried every minute while the clone still uses it).
- **ZFS snapshot clone of a VM** gets a new SMBIOS UUID and VM generation ID instead of the source's.
- **Deleting a WireGuard tunnel** also removes the PVE firewall rule the panel added for its port (matched by the panel's comment).
- WireGuard interface names: `-` and `.` are accepted like in the helper (`wg-test0` stayed `wgtest0` before); other characters are refused with a message.
- The public IP in the WireGuard client view is only used and cached if it is a valid IP (`curl -4` against a plain-text endpoint).
- Update check: the tag cache in `data/release-tags.json` is refreshed after 10 minutes, error answers are not cached, tags are sorted by version.
- Root helper backups (`.bak-YmdHis`) get a numeric suffix instead of overwriting a backup made in the same second.

### Fixed (review before release)
- **Update button:** the updater runs in the background (`systemd-run`) and the panel follows its status. Before, the request waited for the whole run and ran into the 30-second FastCGI timeout on slow downloads. If another update (cron) holds the lock at that moment, the background run waits for it. A certificate error without a staging write no longer reports a failed rollback.
- **Update from v1.5.0:** the old updater also installs the root helper when it runs as root (cron or by hand). If it ran from the panel button as www-data, the panel says that one root run of `update.sh` finishes the update.
- **nginx vhost update:** a write the helper refuses is reported, and a rollback that could not be written is reported as such (`restored: false`) instead of claiming success.
- **nginx:** editing a site whose `sites-enabled` entry is a symlink to a file outside `sites-available` is refused with a message, instead of writing a new file that nginx does not load. A dangling link to `sites-available/NAME` is repaired by saving the site.
- **Panel nginx hardening:** server blocks with the `{` on the next line are recognised; a panel vhost that still has no deny include is reported instead of "internal paths blocked".
- **fail2ban:** jail names with a dot (`[web.example]`) work in the jail list, dashboard and unban; unban reports errors. Saving keeps entries of the current `jail.local` that are unchanged, including their continuation lines (for example an admin's own multi-line `action` or `destemail`), `journalmatch` is allowed, and a restored file keeps its file mode.
- **ZFS:** snapshots of the host system datasets (`ROOT`) are neither created nor deleted from the panel; data datasets such as `/var/lib/vz` keep working.
- **fail2ban:** `jail.local` content with a lone CR is refused; fail2ban would read it as a line break and the check would not.
- **Repositories:** switching the Ceph repository to no-subscription leaves the file unchanged if the repository name cannot be read.
- **nginx vhost update:** if the site did not exist before, a failed certificate or `nginx -t` removes the newly written file again.
- Help texts for fail2ban, the protocol label in the host firewall dialog and two details in `docs/ROOT-HELPER.md` corrected.

### Upgrade
- From v1.5.1 the normal signed update is enough. The old updater installs the helper while it rewrites sudoers, so the panel keeps working right after the update.
- From v1.5.0 the cron update (root) installs the helper as well. Started from the panel button, the update finishes with one root run of `update.sh`; the panel shows that hint until then.

## v1.5.1 (2026-12-02): signed updates

Updates are only installed from signed releases. The updater moved out of the web server's reach, and the panel redirects plain HTTP to HTTPS.

### Security
- **Signed releases only.** The self-update, the update button and the auto-update cron no longer install `main`. A release is a tag `vX.Y.Z` whose tree holds `MANIFEST` (format line, version, SHA-256 of every file) and `MANIFEST.sig`, an SSH signature (`ssh-keygen -Y sign`, namespace `floppyops-lite-release`). The updater checks the signature against `/etc/floppyops-lite/allowed_signers`, then the exact file list, every hash, no symlinks or `..` paths, and that MANIFEST version, tag and `APP_VERSION` match. Releases older than the installed version are refused. If a check fails, nothing is installed. The reason is written to `/var/log/floppyops-lite-app-update.log` and `/var/lib/floppyops-lite/update-status.json`, and the Updates tab shows it.
- **Root-owned updater.** `update.sh` is installed as `/usr/local/sbin/floppyops-lite-update`. The copy in the install directory only hands over to it. The sudo rule for the panel allows exactly `floppyops-lite-update --panel`; the cron runs `--cron` as root.
- **Code directory belongs to root.** Only `data/` stays `www-data` (0750); `config.php` is `root:www-data 0640`. Before, the web server user owned the code that root executed during updates.
- **HTTP to HTTPS for the panel.** The updater adds `snippets/floppyops-lite-https-redirect.conf` to the panel's own server blocks that listen on plain HTTP. Requests that already came in over HTTPS at a proxy (`X-Forwarded-Proto: https`, e.g. Cloudflare) and ACME HTTP-01 challenges are not redirected. Other vhosts and `conf.d` are not changed. `nginx -t` runs first, and on failure the old files are restored. To switch the redirect off, create `/etc/floppyops-lite/no-https-redirect`. Do that before updating if the panel's plain-HTTP vhost sits behind a local reverse proxy that does not send `X-Forwarded-Proto`, otherwise requests loop.
- The nginx block for internal paths also covers `keys/`, `tools/`, `tests/` and `MANIFEST`. It is now applied by `setup.sh` and on every update.

### Changed
- `update.sh --from DIR` only accepts a signed release tree. Git-based installs no longer use `git pull`. A `.git` directory in the install directory is left alone and is not used.
- The Updates tab shows "Signed releases" as the update method, the time and result of the last run, and a notice when signed updates are not set up yet.
- New: `tools/release.sh` signs and checks releases, `docs/RELEASING.md` describes the steps, `tests/update-signing.test.sh` tests the updater.

### Upgrade
- From v1.5.0 or older, the first update still runs the old updater and installs `main`. The next run of the new `update.sh` (the next auto-update, the update button, or `sudo bash update.sh`) sets up signed updates once. It installs the release key, but only if its fingerprint matches the one in `update.sh`. It also installs the updater in `/usr/local/sbin`, hands the code directory to root and rewrites cron and sudoers. Then it reinstalls the signed tag of the same version.

## v1.5.0 (2026-12-01): security fixes and a calmer interface

Fixes from a new security audit, a login brake, and a reworked interface with a command palette, stacked toasts and bottom sheets on phones.

### Security
- **WireGuard hook lines are checked the way wg-quick reads them.** The allowlist now covers `PreUp` and `PreDown` as well as `PostUp`/`PostDown`, and it applies to indented lines and any capitalisation of the key. Before, such lines in a saved or imported config could run commands as root when the tunnel started.
- **Cloning a container from a snapshot validates every field.** Host name, IPs, gateways, bridge and DNS are checked before they go into the PVE guest config; control characters are rejected.
- **Interface and bridge names** for the NAT fix are validated before anything is written to `/etc/network/interfaces`.
- **The raw nginx editor (`nginx-save`) only accepts safe directives.** `include` is limited to the files the panel itself uses, logs must stay under `/var/log/nginx/`, and `log_format`, `load_module`, scripting modules and temp/cache paths are refused. The panel's own vhost can no longer be edited there, and `nginx -t` output is filtered before it is shown.
- **ZFS names:** snapshot and clone targets are validated for destroy, rollback and clone, and names may not start with `-`.
- **Login brake.** After 5 failed logins from one IP within 15 minutes the panel waits 30 seconds, doubling up to 15 minutes. 30 failures for one user name from any IPs lock that name for 5 minutes. Failures are written to the PHP error log with user and IP. Behind Cloudflare the real client IP is used, but only for requests that come from Cloudflare's networks.
- **Login realm:** the realm chosen in the form only counts when `AUTH_METHOD` is `auto`. With `pve` or `pam` set in `config.php`, the client can no longer switch to the other method.
- **Login errors no longer tell whether a Linux user exists.**
- **Redirects and logout:** after login and logout the panel only redirects to its own path, and logout needs the session token, so a foreign link can't log you out.
- **Sessions expire** 12 hours after login or after 2 hours without a request. CSRF tokens are compared in constant time.
- **nginx no longer serves internal files.** A snippet blocks `data/`, `helpers/`, `api/`, `pve-integration/`, `screenshots/`, dotfiles (except `.well-known`) and `*.md`/`*.sh`/`*.py`. `setup.sh` includes it in new vhosts; `update.sh` adds it to existing panel vhosts, runs `nginx -t` and restores the old files if the test fails.
- **The PVE toolbar button no longer puts the PVE login ticket into the URL.** `update.sh` replaces an installed older copy.
- **Chart.js is bundled** (`js/chart.umd.min.js`, 4.6.2, checksum verified against npm) instead of loaded from jsdelivr with a floating `@4` tag. See `THIRD_PARTY.md`.
- Generated WireGuard peer setup scripts shell-quote their values and use a heredoc marker that can't collide with the config.
- The apt upgrade script, log and state file moved from fixed names in `/tmp` to a private `data/apt-upgrade/` directory.
- Update backups are created with mode `0700` and only the last 5 are kept.

### Changed
- **Interface:** calmer dark theme with one accent colour, system fonts, no glows, gradients, blur or animated backgrounds. Text is at least 12px and meets WCAG AA contrast. Status is shown with text or an icon, not colour alone.
- **Command palette:** `Ctrl+K` / `Cmd+K` (or the search button in the top bar) jumps to every section and starts common actions.
- **Toasts** stack in the bottom right, close on their own and pause while hovered.
- **Phones:** dialogs open as bottom sheets, the tab bar scrolls so every section is reachable at 390px, and the top bar uses two rows.
- **Login page:** plain card without effects; labels are linked to their fields.
- UI texts in German and English are shorter and use real umlauts.

## v1.4.0 (2026-06-14): alias domains, Cloudflare DNS-01, cert-path hardening

Reverse-proxy sites can redirect alias domains to a main domain and get certificates through Cloudflare DNS-01. The nginx and certificate code went through three audit passes.

### Added
- **Alias domains with 301 redirect.** A site can list alias domains (e.g. `www.example.com`, `example.net`) that permanently (301) redirect to the main domain. Aliases are included in the certificate, so `https://alias` redirects without a certificate warning. Aliases are shown in the site overview as `↳ <domain> Alias → 301` pills, and prefilled in the edit dialog.
- **SSL validation method per site (HTTP-01 ↔ Cloudflare DNS-01).** A dropdown in the add/edit dialog selects `nginx` (HTTP-01) or `Cloudflare DNS` (DNS-01). DNS-01 issues via `certbot certonly --dns-cloudflare` and works for domains behind the Cloudflare proxy (orange cloud) and for wildcards, where HTTP-01 cannot. The validation method can be switched at any time on an existing site.
- **Per-domain Cloudflare API token.** Entered in the UI, stored at `/etc/letsencrypt/cloudflare-<domain>.ini` (root:root, `0600`) so only root/certbot can read it. `setup.sh` now installs `python3-certbot-dns-cloudflare`; the token file is removed when its site is deleted.
- **Global certbot deploy hook.** `/etc/letsencrypt/renewal-hooks/deploy/00-reload-nginx.sh` reloads nginx after **every** renewal (timer, CLI or panel), so DNS-01 certificates — which have no nginx installer — are actually served after an automatic renewal. Shipped and installed by `setup.sh` and `update.sh`.

### Fixed
- **SSL renewal failed with "sudo: a password is required".** The panel called `sudo certbot` by name; because `secure_path` lists `/usr/local/bin` (a pip certbot) before `/usr/bin` (the apt certbot in the sudoers allowlist), it resolved to the un-allowlisted binary and was refused. All call sites now use the absolute `/usr/bin/certbot`; `setup.sh` first-issuance too.
- **Renewal could report success on failure.** Success detection matched the substring `renewed`, which also appears in certbot's failure line "could not be renewed". Success is now determined by the process exit code plus actual certificate SAN coverage (read via `certbot certificates`), and is locale-independent (`LC_ALL=C`) so it works on non-English hosts.
- **Renewing a freshly issued cert is now served.** The renew handler and the deploy hook reload nginx on success; the `--nginx` fallback is gated on `authenticator = nginx` (never rewrites a dns-cloudflare cert to HTTP-01) and passes `--cert-name` (no forked/duplicate lineage).
- **No more accidental Let's Encrypt rate-limit burn.** The renew button no longer force-renews by default; wildcard-aware coverage checks avoid unnecessary reissues; re-entering a Cloudflare token only forces a reissue when the renewal config still points at a stale credentials path.
- **Cert-acquisition failures never leave an insecure/serving-wrong state.** Add/edit use a staging→issue→final two-phase rollout with rollback; on failure the site falls back to a clean HTTP config (with alias 301s) instead of leaving the staging block live, and editing a live SSL site no longer briefly drops HTTPS. An expired/invalid existing cert now forces a reissue instead of being served.
- **Hardening.** Strict domain regex (only a leading `*.` wildcard); wildcard domains require DNS-01; `http2 on;` on generated 443 blocks; `options-ssl-nginx.conf` include is conditional with safe inline TLS defaults; timeouts on all certbot/openssl/dig calls; `ssl-fix-ipv6only` writes via the privileged path with rollback; a `flock` guard serializes concurrent add/update/renew requests.
- **Install/update integrity.** `setup.sh` now writes `/etc/sudoers.d/server-admin` atomically (temp file → `visudo` gate → atomic install) instead of writing the live file before validating it.

## v1.3.1 (2026-05-31): security audit follow-up

Security audit of the whole application (command injection, config injection, XSS, sudo rules). All findings are fixed and were checked again after the fix.

### Security
- **WireGuard live peer changes no longer run through a shell.** `wg-add-peer` and `wg-remove-peer` built `shell_exec("sudo wg set $iface peer $peerPubKey allowed-ips $peerAllowedIps …")` directly from POST fields. An authenticated user (including a non-root member of the `sudo`/`wheel` group, who can log in but should not have full root) could inject `; …` / `$(…)` through `public_key`/`allowed_ips` and execute arbitrary commands as root. These now run via `proc_open` with an argv array (no shell), and the public key (base64, 44 chars) and AllowedIPs (CIDR list) are strictly validated first.
- **WireGuard config writes can no longer smuggle a root `PostUp`.** `wg-create`, `wg-add-peer` and `wg-update-peer` wrote `Address`, keys, `Endpoint`, `AllowedIPs`, `PresharedKey` and the client meta-comment fields into the `.conf` after only `trim()`. A newline in any field injected a real `PostUp = …` line that `wg-quick` runs as root on the next start — bypassing the v1.3.0 PostUp allowlist, which only ran on the dedicated hook fields. All of these fields are now type-validated (key charset, CIDR, `host:port`) and rejected if they contain CR/LF; peer names strip line breaks.
- **nginx reverse-proxy editing can no longer inject arbitrary nginx directives.** `nginx-update` wrote the `ip`/`port`/`domains` POST fields into the site config with no validation (unlike `nginx-add`), so a crafted value could inject directives such as `alias /;` (arbitrary file read of `/etc/shadow`, certbot keys) or an internal `proxy_pass`. The fields are now validated (IP/host, port range, anchored domain regex) before the config is written. Input-validation regexes in `nginx-add` and `nginx-renew` were re-anchored with `\A…\z` so a trailing newline can't slip past.
- **Client-side output is now HTML-escaped everywhere.** Server data that an attacker can influence — fail2ban-banned IPs and log lines, WireGuard peer names/endpoints/keys, nginx server-names and certificate fields, VM/CT names, firewall rule fields, port-scan process names, the request `Host` header — was interpolated raw into `innerHTML` and inline `onclick` handlers across every JS module, allowing stored/DOM XSS. A shared `escapeHtml()` (plus `escapeJsArg()` for inline handlers) is now applied to all of it; `toast()` renders its message as text, not markup.
- **sudo allowlist tightened to least privilege.** The deployed `/etc/sudoers.d/server-admin` had accreted catch-all rules (`cp *`, `chmod *`, `chown *`, `iptables *`, `pvesh *`, `cat /etc/pve/*`), each a trivial `www-data` → root escape (`chmod u+s /bin/bash`, `cp` into `/etc/sudoers.d`, `pvesh create /access/users`, `iptables --modprobe`, reading `/etc/pve/priv/` cluster secrets). These are replaced by rules scoped to the exact commands and paths the panel uses; `pvesh` write verbs are limited to `/nodes/` and `/cluster/firewall/` (PVE admin-user creation is no longer reachable), and `cat`/`cp` of PVE configs are scoped to the guest-config directories. `certbot` and `pct exec` remain broad by necessity (their arguments are inherently arbitrary) and are reachable only by the authenticated, CSRF-protected admin.
- **The sudo ruleset now has a single source and `update.sh` repairs drift instead of growing it.** The ruleset lives in `helpers/sudoers-rules.sh`; both `setup.sh` and `update.sh` generate the identical, `visudo`-validated file. Previously `update.sh` only *appended* missing lines (`ensure_sudoers_line`), so a host that already had the broad catch-alls kept them after an update — the exact mechanism that let the allowlist drift wide in the first place. `update.sh` now fully regenerates the file atomically, so running it on an old install actively *removes* the dangerous catch-alls and converges on the hardened set.

### Improved
- **nginx site creation now shows live, step-by-step progress.** Adding a reverse-proxy site opens a progress modal that reports each stage (config written, site enabled, `nginx -t`, reload, certbot/SSL, delivery verification) with its own output, instead of a single spinner. Bilingual (DE/EN).
- **Deep-linking via URL hash.** Opening `/#network` (or `#zfs`, `#system`, the legacy `#wireguard`/`#firewall` names, …) jumps straight to that tab and sub-tab on load and triggers its data load, so bookmarks and shared links land where expected.
- **Favicon is now served from `/favicon.png`** instead of an inline base64 data URI, shrinking the HTML and letting the browser cache it.
- **JS assets are cache-busted by file modification time** (`?v=<version>-<mtime>`), so client updates take effect immediately after an update without a manual version bump.

## v1.3.0 (2026-05-11): security release

### Security (breaking)
- **Panel access now requires admin-level authorization, not just a valid login.** Previously every PVE user with a valid ticket and every successful PAM authentication granted full panel control — including users with read-only PVE roles. The panel now mirrors PVE's own authorization model: after authentication it queries `/access/permissions` and requires `Sys.Modify` + `Sys.PowerMgmt` on `/` (the rights the `Administrator` role grants). PAM users must be root or a member of the `sudo`/`wheel` group. Operators who relied on logging in with a non-admin PVE user will be denied with a clear error message and need to grant their account the appropriate role (or use root).
- **WireGuard `PostUp` / `PostDown` directives are now validated against a strict allowlist.** `wg-quick` executes these lines as root when a tunnel starts, so an authenticated user with import/edit access could previously smuggle arbitrary root commands through the config (e.g. via `wg-import`, the config editor, or the new-tunnel form). The allowlist covers exactly the patterns the in-UI wizard produces (`echo {0,1} > /proc/sys/net/...`, `iptables`/`ip6tables` NAT/FORWARD rules, `sysctl -w net.*`, `ip route add/del`, `resolvconf`). `wg-create` and `wg-save` reject configs with disallowed commands; `wg-import` strips them with a warning so migration flows still work. If you had a non-standard PostUp in a manually-managed tunnel, the panel will refuse to save edits until you either bring it into the allowlist or set the line outside the panel.
- **WireGuard public-key derivation no longer goes through a shell.** The old `echo '$priv' | wg pubkey` pattern was reachable from imported config content; a private-key field containing a single quote let the imported config break out and execute commands as `www-data` (which trivially escalates via the sudo allowlist). `wg pubkey` now runs through `proc_open` with the key written to stdin, and inputs are pre-validated as base64.

### Hardened
- **Session cookies are now HttpOnly + Secure + SameSite=Strict, and the session id is regenerated on login.** The previous defaults left the cookie readable by JavaScript and accepted on cross-site navigations; combined with the absence of `session_regenerate_id()` this allowed session fixation (pre-set the visitor's `PHPSESSID`, wait for them to log in, inherit their authenticated session). Secure is gated on `$_SERVER['HTTPS']` so plain-HTTP installs aren't locked out, but operators behind TLS get the full hardening automatically.
- **nginx security headers refreshed and now applied on update, not only on first install.** The previous `if [[ ! -f ... ]]` gate meant existing installations never received header updates. `update.sh` now rewrites `/etc/nginx/conf.d/security-headers.conf` every run. `X-Frame-Options` is tightened from `SAMEORIGIN` to `DENY` (the panel doesn't need to frame itself), and a Content-Security-Policy is added with `frame-ancestors 'none'`, `default-src 'self'`, scripts pinned to `'self'` + jsdelivr (Chart.js), and `connect-src 'self'` so injected scripts can't exfiltrate to a third-party origin. The deprecated `X-XSS-Protection` header is dropped.
- **PVE API auth call verifies TLS against PVE's own root CA.** The previous `verify_peer => false` only happened to be safe because the URL was `127.0.0.1` — any future change to the API hostname would have silently accepted a forged certificate. Verification now uses `/etc/pve/pve-root-ca.pem` as trust anchor and connects to the node hostname so SNI and CN line up. If the CA file isn't available, the panel falls back to the old unverified behavior so a non-standard PVE host still works.
- **Login form is now CSRF-protected via a double-submit cookie.** Before the session exists there's no token to compare against, so the panel issues a random `_login_csrf` cookie + matching hidden form field on every login render and requires both to match on submit. This blocks the login-CSRF variant where an attacker silently logs the victim into an attacker-controlled account.

## v1.2.23 (2026-04-15)

### Improved
- **WireGuard cards now show boot persistence clearly at a glance**: active boot-start state is highlighted directly in the card header with a stronger `BOOT AN` badge and matching status button styling
- **WireGuard tunnels now support direct autostart toggling from the dashboard**: each tunnel card can enable or disable `wg-quick@...` boot activation without re-importing or recreating the config

## v1.2.20 (2026-04-15)

### Fixed
- **WireGuard import/export flow is now consistent for client use**: peer exports now generate single-client configs instead of dumping the whole server file, preserve the client address correctly, and keep enough metadata for later re-export of newly created peers
- **WireGuard import is more robust and clearer in the UI**: imported peers can be named directly, keep that name visible immediately, and no longer rewrite the suggested interface name from the uploaded filename
- **WireGuard import no longer fails on common host mismatches**: configs with `DNS = ...` are automatically softened when `resolvconf` is unavailable, avoiding broken starts on hosts without that tool
- **WireGuard tunnel deletion now works end-to-end from the dashboard**: the UI exposes tunnel removal, the backend deletes root-owned configs correctly, and setup/update keep the required sudoers rules in sync
- **Update/runtime plumbing is aligned with the latest WireGuard fixes**: current setup, update, and live UI behaviour now match each other instead of leaving repo and installed app on different logic paths

## v1.2.19 (2026-04-15)

### Fixed
- **WireGuard networks can now be deleted from the UI reliably**: the delete action now removes root-owned configs through the sudo-backed path instead of failing on plain `unlink()`
- **WireGuard runtime sudoers now include config removal**: setup/update keep the `/etc/wireguard/*.conf` delete permission in sync so tunnel cleanup works after upgrades
- **Client import keeps the default interface suggestion stable**: uploading a peer config no longer silently rewrites the suggested interface name from the filename
- **Imported peer names now show up immediately without a later edit**: the import path now writes the chosen name into the first `[Peer]` block as well as the interface block, matching what the UI reads back
- **WireGuard cards now expose full tunnel deletion in the UI**: complete WG networks can be removed directly from the dashboard with confirmation

## v1.2.18 (2026-04-15)

### Fixed
- **Imported peer configs can now get a readable name immediately**: the WireGuard import modal now includes a peer-name field and writes it into the imported config for later display
- **WireGuard import no longer dies on `DNS = ...` when `resolvconf` is missing**: the importer now disables the DNS line with a warning instead of saving a config that `wg-quick` cannot start on this host

## v1.2.17 (2026-04-15)

### Fixed
- **Peer export now preserves the client tunnel address correctly**: exported peer configs now include the original client `Address` instead of trying to infer it from routed `AllowedIPs`
- **Stored peer export metadata now keeps client address separately**: newly created peers retain enough data for later single-peer export without mangling interface addressing

## v1.2.16 (2026-04-15)

### Fixed
- **Peer export now targets the peer instead of the whole server config**: the peer-row `.conf` and `.sh` exports no longer dump the complete server-side WireGuard file
- **New peers keep client export metadata for later download**: when a peer is created through FloppyOps, its client-side private key, DNS, endpoint and routed networks are stored as internal comments so the exact peer config can be exported again later
- **Peer add/update writes use the current `wgWriteConf()` result format correctly**: the API no longer treats config writes as a plain boolean

## v1.2.15 (2026-04-15)

### Fixed
- **WireGuard import/save can now really write configs as `www-data`**: the host sudoers/runtime update now permits copying temporary `wgconf_*` files into `/etc/wireguard/` and applying the expected ownership and mode
- **WireGuard create/import now reports real write/start failures**: the API stops claiming success when the config was not written or `wg-quick@...` failed to start, and returns the backend command output instead

## v1.2.14 (2026-04-15)

### Fixed
- **App auto-update cron now runs the updater with valid shell quoting**: the generated cron command now builds the `update.sh --dir ...` call safely instead of producing a broken path expression
- **Manual web self-update now uses the same safe command builder**: the in-app update trigger now constructs the updater command consistently, avoiding path and quoting drift between manual and scheduled updates

## v1.2.13 (2026-04-13)

### Added
- **Public-access toggles in Security Check**: the Lite app can now switch public reachability for both the Lite web UI and the direct PVE WebUI port `8006` from the Security tab

### Fixed
- **PVE WebUI public toggle now writes valid firewall rules**: the `8006` toggle creates/removes proper TCP ACCEPT rules and reflects the effective state correctly
- **Lite app public toggle now edits the live Nginx vhost reliably**: the Security API detects the real Lite site file, inserts/removes the allow/deny block robustly and reloads Nginx after validation
- **Host scripts now preserve the new access controls**: `setup.sh` and `update.sh` now re-apply the needed sudoers rules for the Security toggles so fresh installs and future updates keep working

## v1.2.12 (2026-04-13)

### Fixed
- **Web self-update now reports real success/failure**: the updates API now evaluates the updater exit code instead of treating any shell output as success
- **Web self-update no longer dies on backup path permissions**: non-root update runs now write backups to `/var/tmp/floppyops-lite-update-backups` instead of failing on `/root`
- **Web self-update no longer breaks on PHP-FPM reload**: app-triggered updates defer the PHP-FPM reload into the background so the HTTP request can finish cleanly instead of returning `502 Bad Gateway`
- **Updater no longer dirties Git worktrees via file mode drift**: `pve-integration/install.sh` keeps its executable mode during update syncs

## v1.2.11 (2026-04-13)

### Fixed
- **Fail2ban and NAT checks stop spamming sudo mails**: runtime checks now guard missing tools/modules better and use the matching sudo command paths for Fail2ban and iptables
- **Repository repair now really switches to community repos**: the in-app repo fix disables enterprise repos and enables the free `pve-no-subscription` and matching Ceph community repos on `trixie`
- **Update actions no longer fail on empty POST CSRF**: the shared JS API helper now sends `_csrf` for every POST, including actions without a payload body
- **Manual system updates no longer collapse into HTML/502 responses**: `apt dist-upgrade` now runs as a background job with status polling instead of blocking PHP-FPM until the web request times out
- **Auto-update schedules can be saved from the web UI again**: cron files are now written through the sudo-backed root file path instead of failing silently as `www-data`

### Improved
- **Reboot hints show more context**: the updates panel can include package names from `/var/run/reboot-required.pkgs`
- **Updater keeps runtime sudoers fixes during future app upgrades**: `update.sh` now re-applies the newer sudoers lines for repo writes, cron writes, and NAT checks

## v1.2.9 (2026-04-12)

### Fixed
- **PAM login works reliably again**: the PHP PAM helper process now uses the correct pipe directions, fixing the live `Bad file descriptor` failure during Linux/PAM sign-in
- **Network tab no longer feels stuck on open**: Nginx now shows an immediate loading spinner while proxy sites are fetched
- **Network tab avoids unnecessary background work**: opening the grouped `Network` section now loads only the active sub-tab instead of always starting both Nginx and WireGuard paths
- **Hash restore for `#network` respects the active/default sub-tab**: restores now land on the intended Nginx view instead of jumping into WireGuard

### Improved
- **Updates panel UX cleaned up**: the dashboard updates card now opens the correct tab, app updates show a busy state, and update action labels stay consistent after reload/check/install flows
- **Updates panel localization improved**: visible update/repository status strings were moved out of hardcoded JS text into `lang.php`
- **Updates panel styling is less inline-heavy**: repeated card/banner/status layout styling now uses dedicated CSS classes instead of repeating large inline style blocks
- **Setup verification is stricter**: `setup.sh` now validates that `helpers/pam_auth.py` is present in the installed tree

## v1.2.8 (2026-04-11)

### Fixed
- **Live cache bust for updated WireGuard UI text**: bumped the app version so deployments fetch the fresh `wireguard.js` bundle instead of serving a stale CDN-cached copy
- **German UI text restored with umlauts**: reverted the accidental ASCII-only text downgrade in the visible Lite frontend strings

## v1.2.7 (2026-04-11)

### Added
- **LXC reachability helper in WireGuard**: the WireGuard tab now audits running LXC containers for missing return routes to tunnel networks and can apply a direct fix for ifupdown-based guests

### Fixed
- **WireGuard UI cache bust for live updates**: JS modules now include the app version in their script URL so browser/CDN caches pick up new frontend code reliably

## v1.2.6 (2026-04-11)

### Fixed
- **Updater repairs PAM login prerequisites completely**: `update.sh` now also ensures `python3-pam` is installed and re-adds the `sudoers` rule for the dedicated PAM helper, so existing Lite installs do not lose Linux login support after partial host changes

## v1.2.5 (2026-04-11)

### Fixed
- **App updates now use one backend path**: In-app updates and the app auto-update cron now both go through `update.sh`, so Git and non-Git installs use the same validated full-tree update flow
- **PHP-FPM reload is now explicit**: Update reloads now detect concrete `php*-fpm.service` units instead of relying on wildcard `systemctl` calls
- **PAM login no longer uses `su` shell piping**: Linux authentication now goes through a dedicated root-owned PAM helper via `sudo`, while the PVE/PAM realm split stays intact
- **Linux PAM login finalized**: PAM auth now uses a dedicated `floppyops-lite` PAM service, supports the host `PAM` Python module variant, strips accidental realm suffixes like `@pam`, and returns the helper error path correctly for explicit PAM logins
- **Setup and update keep PAM auth in sync**: `setup.sh` and `update.sh` now both install/update the dedicated PAM service file alongside the PAM helper

## v1.2.4 (2026-04-11)

### Improved
- Login page font loading: Removed external Google Fonts import and switched the login UI to local system font stacks only
- Safer Nginx system fixes: Forwarding, NDP proxy and NAT persistence now go through a shared system-change helper with backup creation, diff output, dry-run support and clearer error reporting

## v1.2.3 (2026-04-10)

### Improved
- **Nginx sites load instantly**: SSL certificate expiry is now loaded lazily via batch endpoint. Sites appear immediately, SSL badges update in background
- **Firewall VM/CT table loads instantly**: Basic VM list renders immediately, firewall details (status, rules, IPs, templates) load in background
- **WireGuard public IP cached**: `ifconfig.me` result cached for 5 minutes in Add Peer dialog

### Added
- **`nginx-ssl-batch` endpoint**: Batch SSL cert check for all sites
- **`fw-vm-list?quick=1` parameter**: Fast VM list without per-VM firewall queries

## v1.1.4 (2026-04-06)

### Added
- **Add Peer Wizard**: 2-step wizard to add new peers to existing tunnels (auto-generated keys, suggested IPs)
- **Peer Edit Modal**: Form-based peer settings (Name, Endpoint, AllowedIPs, PSK, Keepalive)
- **Config Import**: Import .conf files from other WireGuard servers (upload or paste)
- **Setup Script Generator**: Download .sh scripts for remote peers (installs WG, checks existing configs, starts tunnel)
- **Download Buttons**: .conf and .sh downloads per peer and in both wizards
- **Peer Info Display**: VPN IP, Peer Name, PSK (click to copy), Public Key per peer row
- **Tunnel Info Bar**: VPN subnet, gateway, port, public key, peer count per tunnel
- **Log Viewer**: Logs button per tunnel — journalctl + dmesg in modal with line count selector
- **Interface Settings Modal**: Form-based interface editing (Address, Port, PostUp/Down) — consistent with peer edit
- **Restart Banner**: Persistent notification when config was changed since last service start (survives page reload)
- **Auto-Refresh**: Peer status updates every 10 seconds (handshake, transfer, endpoint)
- **Firewall Integration**: Auto-add UDP port to PVE firewall when creating/importing tunnels

### Changed
- **Navigation restructured**: Dashboard | Security | Network | ZFS | Updates | Help
- **ZFS own top tab**: Moved out of System sub-tab for better visibility
- **System tab renamed to Updates**: Cleaner, dedicated updates management
- **VMs/CTs moved to Dashboard**: Compact table with Status, VMID, Name, Type, vCPU, RAM + Start/Stop/Restart buttons
- **Subscription status**: New dashboard tile showing Active/None + subscription level

### Improved
- Peers always visible (merged from config + live data, no restart needed to see new peers)
- Peer rows use CSS Grid for consistent alignment regardless of content
- Remove peer button per peer row with confirmation
- Config writes use sudo fallback when www-data lacks write permissions
- **Firewall template cards**: Compact single-line layout (icon + name + badge inline)

### Performance
- **pve-vms**: 15s response cache (pvesh calls ~2s each, was the main bottleneck)
- **fw-vm-list**: 30s response cache (3x pvesh per VM/CT)
- **zfs-status**: 5s response cache
- **Updates tab**: All 3 checks (repo, app, apt) load in parallel via Promise.all
- **Security tab**: All loads run in parallel
- **ZFS tab**: No longer loads PVE VMs, loads in ~160ms instead of ~2s

### Fixed
- JS syntax error from regex in template literal
- WG data not loading on page reload with #network hash
- ZFS "Pools & Datasets" button not highlighted on tab switch

---

## v1.1.3 (2026-04-05)

### Added
- **IPv6 Network Config**: IPv6 address + gateway fields in ZFS Snap Clone dialog
- **IPv6 NDP Proxy Check**: Security tab now checks if NDP proxy is enabled when needed, with one-click fix (permanent via sysctl.conf)
- **IPv6 in VM list**: Clone modal shows IPv6 addresses in network info

### Improved
- Security checks now cover IPv4 forwarding, IPv6 forwarding, and NDP proxy status
- Network section in clone dialog split into clear IPv4/IPv6 sections

---

## v1.1.2 (2026-04-04)

### Fixed
- System tab showing empty page due to broken HTML nesting (Network sub-panels were incorrectly placed inside System panel)

---

## v1.1.1 (2026-04-03)

- Initial public release
- Dashboard with live charts (CPU, RAM, Network, Disk I/O)
- Fail2ban management (jails, banned IPs, log viewer)
- Nginx reverse proxy (sites, SSL, diagnostics)
- WireGuard VPN tunnel management
- ZFS snapshots, pools, auto-snapshots
- VM/CT management (clone, start/stop, resize)
- Firewall templates (iptables presets)
- System updates (APT, repositories, auto-update)
- PVE & PAM authentication
- Dark theme, responsive, i18n (EN/DE)
