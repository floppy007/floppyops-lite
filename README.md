# FloppyOps Lite

Open-source admin panel for single-host Proxmox VE servers

FloppyOps Lite is a web UI that runs directly on your Proxmox VE host. It covers the routine work on a dedicated server that otherwise happens in the terminal: updates, firewall, reverse proxy, WireGuard, ZFS, Fail2ban and VM/CT operations. It is meant for one rented server and needs no cluster.

[![License](https://img.shields.io/badge/License-MIT%20with%20attribution-1f6feb)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.x-777bb4)](#requirements)
[![Proxmox VE](https://img.shields.io/badge/Proxmox_VE-8%20%7C%209-e57000)](#requirements)
[![Version](https://img.shields.io/badge/Version-v1.6.1-0a7f5a)](#whats-new-in-v161)
[![Issues](https://img.shields.io/badge/GitHub-Issues-111111?logo=github)](https://github.com/floppy007/floppyops-lite/issues)

[Deutsch](#deutsch) | [English](#english)

Current version: `v1.6.1`

Quick links:
- [Installation](#installation)
- [Updating](#updating)
- [Features](#features)

<a id="english"></a>

## Why FloppyOps Lite?

On a rented dedicated server with Proxmox VE, many routine tasks still mean logging in over SSH:

- Updates and repositories for the host and for the app itself
- WireGuard: creating tunnels, adding peers, importing and exporting configs, reading logs
- Nginx and SSL: running reverse proxies, issuing certificates, checking certificate health
- Security: exposed ports, host firewall rules, Fail2ban
- ZFS and VMs/CTs: snapshots, rollback, clones, guest hardware and network settings

FloppyOps Lite handles these jobs from a self-hosted web UI, without an external SaaS service and without cluster management.

## What's new in v1.6.1?

Fixes from a full audit, and the login asks for the second factor. See the [CHANGELOG](CHANGELOG.md) for details.

- **Login with a second factor:** if your account has a second factor in PVE, the panel now asks for it, also for the Linux login. Without one nothing changes. Remove a lost factor on the host: `pveum user tfa delete <user>`.
- Enabling the firewall opens all ports in use first, and closing the panel never locks out your own address.
- System updates survive a PHP restart. Rollbacks need a stopped guest, and clones never share a disk with the original.
- Editing nginx sites and WireGuard tunnels keeps your own settings. Failed actions no longer report success.

## What's new in v1.6.0?

One root helper instead of many sudo rules. See the [CHANGELOG](CHANGELOG.md) and [docs/ROOT-HELPER.md](docs/ROOT-HELPER.md).

- Everything the panel runs as root goes through `/usr/local/libexec/floppyops-lite/root-helper`. It checks every argument, builds file paths itself and checks nginx vhosts, WireGuard configs and guest configs again before writing them.
- `/etc/sudoers.d/server-admin` holds three rules: the root helper, `floppyops-lite-update --panel` and the PAM login helper.
- The nginx site directories belong to root again.
- From v1.5.1 the normal update installs everything.

## What's new in v1.5.1?

Updates are signed. See the [CHANGELOG](CHANGELOG.md) for details.

- The self-update and the auto-update cron only install releases whose signature matches the release key pinned on the host. The panel no longer installs the current state of `main`. When a check fails, nothing is installed, and the Updates tab shows the reason.
- The updater runs as root from `/usr/local/sbin/floppyops-lite-update`. The code directory belongs to root, and only `data/` stays writable for the web server.
- Plain HTTP requests to the panel are redirected to HTTPS. The redirect is only added to the panel's own nginx vhost, other sites on the host are not touched. If a local reverse proxy in front of the panel talks plain HTTP to it without `X-Forwarded-Proto`, create `/etc/floppyops-lite/no-https-redirect` before updating.
- Existing installations switch over by themselves, see [Updating](#updating).

## What's new in v1.5.0?

Security fixes from a new audit and a calmer interface. See the [CHANGELOG](CHANGELOG.md) for details.

- Saved configurations can no longer carry root commands: WireGuard `PreUp`/`PostUp` lines are checked the way wg-quick reads them, and container clones, the raw nginx editor and network interface names are validated.
- Login brake per IP and per user name, sessions that expire, and nginx no longer serves internal files of the install directory (`update.sh` adds the block to existing installs).
- Command palette on `Ctrl+K`, stacked toasts, bottom sheets on phones, and a dark theme without glow or gradient effects.
- Chart.js is bundled (see `THIRD_PARTY.md`) instead of loaded from a CDN.

## What's new in v1.4.0?

Alias redirects and Cloudflare DNS-01 for the reverse proxy, plus three rounds of hardening for the whole nginx/certificate code. See the [CHANGELOG](CHANGELOG.md) for details.

- Alias domains with 301 redirect. Alias domains (e.g. `www.example.com`, `example.net`) redirect permanently to a site's main domain. They are included in the certificate, so `https://alias` redirects without a warning, and they appear as `↳ alias → 301` pills in the site overview.
- Cloudflare DNS-01 validation, selectable per site. A dropdown selects `nginx` (HTTP-01) or `Cloudflare DNS` (DNS-01). DNS-01 also works for domains behind the Cloudflare proxy and for wildcards, where HTTP-01 fails. It needs a Cloudflare API token per domain (stored root-only, `0600`). You can switch the method at any time.
- Renewals succeed and the new certificates are served. Fixes: the `sudo: a password is required` failure (absolute `/usr/bin/certbot`), success detection via exit code and SAN coverage (independent of locale), a global deploy hook that reloads nginx after every renewal (so DNS-01 certificates are served), and defaults that stay within rate limits.
- Two-phase rollout. Adding or editing a site runs stage → issue → finalize with rollback. A failure falls back to a clean HTTP config instead of an insecure state, editing a live SSL site keeps HTTPS, and concurrent operations run one after another.

## What's new in v1.3.1?

Follow-up to the security audit: every finding is fixed and was checked again. See the [CHANGELOG](CHANGELOG.md) for details.

- Command/config injection in WireGuard closed. Live peer changes (`wg set`) no longer go through a shell, and every field written into a tunnel `.conf` is type-checked and rejected if it contains CR/LF, so an authenticated non-root user can no longer slip in a root `PostUp`.
- nginx reverse proxy editing is validated. The `ip`/`port`/`domain` inputs can no longer inject nginx directives (e.g. `alias /;` for reading arbitrary files).
- XSS closed across the UI. All server data an attacker could influence (log lines, peer/VM names, IPs, certificate fields, the `Host` header) is HTML-escaped before rendering.
- sudo allowlist reduced to least privilege. Catch-all rules (`cp *`, `chmod *`, `chown *`, `iptables *`, `pvesh *`, `cat /etc/pve/*`) that allowed a trivial `www-data` → root escape are replaced by rules for exactly the commands the panel runs. `setup.sh` writes the hardened ruleset on fresh installs.

## What's new in v1.3.0?

This is a security release with breaking changes to authentication. Read the [CHANGELOG](CHANGELOG.md) before upgrading.

- Panel access now requires admin rights in addition to a valid login. Like PVE itself, the panel checks `Sys.Modify` + `Sys.PowerMgmt` on `/` after authentication. PAM users must be root or in the `sudo`/`wheel` group. A read-only PVE user no longer gets full control of the panel.
- WireGuard PostUp/PostDown lines are checked against an allowlist. The wizard's NAT/forwarding/sysctl patterns still work. Arbitrary shell commands (which `wg-quick` would run as root) are rejected on create/edit and removed with a warning on import.
- Session and login hardening. The session cookie is HttpOnly + Secure + SameSite=Strict, the session ID is regenerated on login (no more session fixation), the login form is protected against CSRF with a double-submit cookie, and the PVE API call verifies TLS against PVE's own root CA.
- nginx security headers are refreshed on every update and now include a real Content-Security-Policy and `X-Frame-Options: DENY`. Before, the headers were only written on the first install.
- Carried over from v1.2.21-23: an autostart toggle for WireGuard tunnels and a clearer "BOOT AN" badge in the tunnel card header.

## Features

### Dashboard
- Server status: hostname, uptime, CPU %, RAM, disk
- Live charts for CPU, RAM, network I/O and disk I/O (Chart.js, refreshed every 4 s)
- Fail2ban stats, number of Nginx sites, number of pending updates
- Subscription status tile
- Auto-refresh every 4 seconds

### VMs and containers (on the dashboard)
- Compact table: status, VMID, name, type, vCPU, RAM, plus start/stop/restart buttons
- IP addresses and the assigned firewall template of each guest are listed under Security, Firewall

### Firewall templates
- 18 built-in templates: Mailcow, Webserver, Database, Proxmox, Docker, DNS, WireGuard, Virtualmin Web, Virtualmin Web+Mail, Nginx Proxy, PostgreSQL, Redis, Elasticsearch, Minecraft, TeamSpeak, Nextcloud, Gitea/GitLab, Monitoring
- Custom templates: create, save and reuse your own rule sets
- Ports and sources can be edited before a template is applied
- Rules that already exist are not created twice
- VM/CT firewall management: view and toggle the firewall per VM/CT, with status, policy, rule count and assigned template
- Two firewall levels: the PVE host firewall (Security Check) for the host and the VM/CT firewall (templates) for individual machines
- Compact cards with icon, name and rule count on one line

### Fail2ban
- All jails with status (banned IPs, failed logins)
- Unban button per IP
- Config editor for jail.local with save and restart
- Ban log viewer

### Nginx reverse proxy
- All proxy sites with domain, target, SSL status and expiry date
- Create new sites (multiple domains, SSL via Certbot)
- Alias domains *(new in v1.4.0)*: alias domains that 301-redirect to the site's main domain and are included in the certificate (so `https://alias` redirects without a warning); shown as `↳ alias → 301` in the overview
- SSL validation method per site *(new in v1.4.0)*: `nginx` (HTTP-01) or `Cloudflare DNS` (DNS-01); DNS-01 works behind the Cloudflare proxy and for wildcards. Cloudflare API token per domain, stored root-only (`0600`). Can be switched at any time.
- Edit sites (config editor) and delete them
- SSL renew button per site
- SSL health check that tests all sites for:
  - DNS A and AAAA records
  - SSL certificate validity and expiry
  - whether the certificate matches the domain
  - IPv4/IPv6 consistency (same certificate on both protocols)
  - `ipv6only=on`, with a one-click fix
- Optional Cloudflare proxy support during setup:
  - `real_ip` config so the correct client IP is seen behind the Cloudflare proxy
  - IP whitelists, logs and Fail2ban work with proxied domains
- Setup guide with live system checks:
  - IPv4/IPv6 forwarding (with fix button)
  - IPv6 NDP proxy (with fix button, needed for IPv6 between bridges)
  - NAT/masquerading (with activate button)
  - Forwarding/NDP/NAT fixes offer a backup, a diff and a dry run before persistent config is written
  - Detection of internal bridges
  - Nginx and Certbot status

### ZFS storage
- Pools and datasets: utilization, health, fragmentation
- Snapshots grouped by CT/VM with name, sortable and filterable
  - Rollback to a previous state
  - Clone a new CT/VM from a snapshot (full hardware: CPU, RAM, swap, onboot, plus IPv4/IPv6 network settings)
  - Only the 5 most recent are shown, the rest can be expanded
- Auto-snapshots: installs zfs-auto-snapshot and configures retention
  - Toggle per dataset
  - Retention editable per interval (frequent, hourly, daily, weekly, monthly)
  - Default: 4 frequent, 24 hourly, 31 daily, 8 weekly, 12 monthly (~1 year)

### WireGuard VPN
- Tunnel overview with peer info (VPN IP, endpoint, handshake, transfer)
- Tunnel info bar: VPN subnet, gateway, port, public key, peer count
- Live traffic graph (Chart.js, 5 s interval)
- Peer status refreshes every 10 seconds
- Start, stop and restart per tunnel
- New tunnel wizard in 3 steps:
  1. Basics: interface, port, IP, keys (generated automatically)
  2. Peer: endpoint, public key, allowed IPs, PSK
  3. Preview and remote config for copying
- Add-peer wizard in 2 steps for existing tunnels (keys generated, IPs suggested)
- Form for editing peers (name, endpoint, AllowedIPs, PSK, keepalive)
- Config import of .conf files from other WireGuard servers (upload or paste)
- Setup script generator: .sh scripts for remote peers that install WireGuard, check existing configs and start the tunnel
- Download buttons for .conf and .sh per peer and in the wizards
- Form for interface settings (address, port, PostUp/Down)
- Log viewer with journalctl and dmesg per tunnel
- Restart banner that stays visible when the config changed since the last service start
- Firewall integration: the UDP port is added to the PVE firewall when a tunnel is created or imported
- Firewall rules wizard with NAT, forwarding and IP forward as checkboxes

### Security check
- Port scanner: all listening ports with risk level (critical/high/medium/low)
- Detects whether a port is reachable externally or only locally
- PVE firewall: datacenter and node status, one-click enable (adds SSH and web UI safety rules automatically)
- Firewall rules: view, add (modal) and delete existing rules
- One-click block for risky ports (rpcbind, MySQL, Redis, etc.)
- Default rules: apply a recommended ruleset, selectable via checkboxes
- IPv6 NDP proxy check: detects whether an NDP proxy is needed, one-click fix (made permanent via sysctl.conf)

### Authentication
- Realm dropdown like in PVE: Proxmox VE (PVE) or Linux (PAM)
- PVE auth: log in with Proxmox VE users (root@pam, etc.)
- PAM auth: Linux system users
- CSRF tokens on all forms
- IP whitelist, configured during setup (detects the SSH client IP)

### PVE dashboard integration
- FloppyOps button in PVE's top toolbar
- SSL access on port 8443 with the PVE certificate, automatic HTTP->HTTPS redirect
- apt hook that restores the integration after PVE updates

### Updates and repositories
- System updates: check and install (apt dist-upgrade) with one click
- Repository management: Enterprise and No-Subscription repos with toggle switches
  - Detects PVE 8 (bookworm, .list) and PVE 9 (trixie, .sources DEB822)
  - Warnings for Enterprise without subscription, both repos active, or no PVE repo
  - Subscription status display
- App self-update: version check against GitHub, installs only signed releases (one click or on a schedule)
- Auto-update for system and app on a configurable schedule (day and time)
- Banner when a system reboot is required

### Navigation
- 6 tabs: Dashboard, Security, Network, ZFS, Updates, Help
- Dashboard includes the VM/CT table and the subscription status
- Security contains firewall templates, security check and Fail2ban
- Network contains the Nginx reverse proxy and WireGuard VPN
- Help page with search and collapsible sections
- Spinners on all loading states

### More
- Deutsch / English language toggle in the top bar
- Responsive layout (mobile-friendly)
- Dark theme with accent color
- The login page uses local system fonts only (no external font request)
- The current tab persists after a reload (URL hash)
- Links for bug reports and feature requests (GitHub Issues)

## Requirements

- Proxmox VE 8 or 9 on a dedicated server (Hetzner, OVH, Netcup, etc.)
- Root access (SSH or console)
- Internet connection (for package installation)

> The setup script installs PHP, Nginx and all other dependencies.

## Installation

**1. Clone the repository on your PVE host:**

```bash
git clone https://github.com/floppy007/floppyops-lite.git
cd floppyops-lite
```

**2. Run the setup script:**

```bash
bash setup.sh
```

Or with a domain for automatic SSL:

```bash
bash setup.sh --domain admin.example.com
```

**3. The setup wizard asks for the following:**

| Step | What happens |
|------|-------------|
| Language | Choose English or Deutsch |
| Modules | Select which modules to install (Fail2ban, Nginx Proxy, ZFS, WireGuard), or all of them |
| Dependencies | Installs PHP-FPM, Nginx and the packages for the selected modules |
| IP Whitelist | Restrict panel access to your IP or subnet (recommended). Your SSH client IP is detected automatically |
| Cloudflare | Optional: configure `real_ip` for correct client IPs behind the Cloudflare proxy |
| SSL | If `--domain` is set: Let's Encrypt certificate via Certbot |
| PVE Integration | Adds a FloppyOps button to the PVE toolbar and SSL access on port 8443 |

**4. Open the panel in your browser:**

| Access | URL |
|--------|-----|
| HTTP | `http://YOUR-SERVER-IP` |
| SSL (PVE cert) | `https://YOUR-SERVER-IP:8443` |
| Custom domain | `https://admin.example.com` (if `--domain` was used) |
| PVE Toolbar | Click the FloppyOps button in your PVE web interface |

Log in with a **PVE user holding the Administrator role** (Sys.Modify + Sys.PowerMgmt on `/`) or a **Linux user that is root or in the `sudo`/`wheel` group**. After login the panel checks these permissions the same way PVE does, so a valid ticket alone is not enough.

If the account has a **second factor in PVE** (authenticator app, security key, recovery key), the panel asks for it, for both realms. Without one nothing changes. Security keys need the panel to run under the WebAuthn domain set in PVE. To remove a lost factor, run `pveum user tfa delete <user>` on the host.

### Setup options

| Option | Description |
|--------|-------------|
| `--domain FQDN` | Domain for the panel - enables nginx vHost + SSL via Certbot |
| `--dir /path` | Install directory (default: `/var/www/server-admin`) |
| `--no-ssl` | Skip Let's Encrypt SSL certificate |

The default directory name `server-admin` is historical. `setup.sh` and `update.sh` still use `/var/www/server-admin` as the default, and the sudoers file is called `/etc/sudoers.d/server-admin`.

### Updating

The panel can update itself (Updates tab), and the auto-update can do it on a schedule. To update by hand, run as root:

```bash
floppyops-lite-update
```

From v1.5.1 on, every update path installs only signed releases:

- A release is a Git tag `vX.Y.Z`. Its tree contains `MANIFEST` (version and SHA-256 of every file) and `MANIFEST.sig`, an SSH signature over the manifest.
- The updater downloads the tag archive from GitHub and checks the signature against `/etc/floppyops-lite/allowed_signers`. Only root can change that file. It then checks every file hash, the file list and the version. Nothing from the download runs before these checks pass.
- Older versions are not installed (no downgrade). If a check fails, nothing changes; the reason goes to `/var/log/floppyops-lite-app-update.log` and the Updates tab.
- A backup of the code is kept for each update (last 5). `config.php` and `data/` are kept.
- `--from DIR` installs a release tree from a local directory, for hosts without access to GitHub. The same signature check applies.
- `update.sh` in the install directory only hands over to `/usr/local/sbin/floppyops-lite-update`. A `.git` directory in the install directory is no longer used.

**Switching from v1.5.0 or older.** The old updater still installs `main` once. After that, the next run of the new `update.sh` sets up signed updates. That run happens with the next auto-update, by the update button, or right away with:

```bash
sudo bash /var/www/server-admin/update.sh
```

It does this once:

1. It installs the release key in `/etc/floppyops-lite/allowed_signers`. It takes the key from `keys/allowed_signers` in the installed code. If that copy is missing, it fetches the key over HTTPS from GitHub. Either way, the key is only accepted if its fingerprint matches the one written into `update.sh` (`SHA256:zjWGMgmEJfKvLXW3UES4QDULkaRnpdf04dB45RqvE2U`).
2. It installs itself as `/usr/local/sbin/floppyops-lite-update`. It changes the owner of the code directory to root and leaves `data/` with `www-data`. It points the auto-update cron to the new updater and rewrites `/etc/sudoers.d/server-admin`. Afterwards the panel may only start `floppyops-lite-update --panel`.
3. It installs the signed tag of the same version again, so that every file on the host matches the signed release.

After that, every update is checked. A new release key arrives inside a release that is still signed with the old key.

How a release is signed: [docs/RELEASING.md](docs/RELEASING.md).

> **Upgrading from a version before v1.3.1:** the first update still runs your *old* `update.sh`, which only appends sudoers rules. To apply the hardened ruleset completely (remove the old `cp */chmod */pvesh *` catch-alls, add the new scoped rules), run `bash update.sh` once more afterwards, or run `sudo bash setup.sh` once. From v1.3.1 on, a single `update.sh` run regenerates `/etc/sudoers.d/server-admin` completely. Versions before v1.2.1 have no `update.sh` yet: run `sudo bash setup.sh` once, after that `update.sh` works. See [RELEASE_NOTES.md](RELEASE_NOTES.md#upgrade--update).

## Architecture

```
index.php           → Auth, Authorization, CSRF, Router, HTML/CSS Layout
api/                → PHP API modules (one per feature)
  dashboard.php     → System stats (CPU, RAM, Disk, Network)
  fail2ban.php      → Jails, Logs, Config
  nginx.php         → Reverse Proxy, Sites, SSL
  vms.php           → PVE VMs & Containers
  zfs.php           → Pools, Datasets, Snapshots
  wireguard.php     → VPN Tunnel Management
  updates.php       → App + System Updates, Repos
  security.php      → Port Scan, Host Firewall
  firewall.php      → VM/CT Firewall Templates
js/                 → JavaScript modules (one per feature)
  core.js           → Navigation, API helper, Toast, Modals
  dashboard.js      → Live charts + stats
  fail2ban.js       → Jails, Unban
  nginx.js          → Sites, SSL Health
  vms.js            → VM/CT list, Control
  zfs.js            → Pools, Snapshots, Auto-Snapshot
  wireguard.js      → Tunnels, Wizard, Traffic Graph
  security.js       → Port Scan, Host Firewall
  firewall.js       → Templates, VM/CT Rules
  updates.js        → App/System Updates, Repos
helpers/            → Out-of-tree helpers invoked via sudo
  pam_auth.py       → PAM authentication bridge (installed to /usr/local/libexec)
pve-integration/    → PVE web-UI toolbar button + apt hook
  install.sh        → Drops the button into the PVE UI, survives PVE updates
  floppyops.js      → The button itself
public/             → Static assets served as-is by nginx
  style.css         → Login + reserved styles (most CSS is inlined in index.php)
data/               → Runtime state (gitignored, 0750 www-data)
config.php          → Credentials + settings (not in Git, 0640 root:www-data)
config.example.php  → Template for config.php
lang.php            → Translations (DE/EN)
setup.sh            → Automated setup script, writes /etc/sudoers.d/server-admin
update.sh           → Signed-release updater, installed as /usr/local/sbin/floppyops-lite-update
MANIFEST(.sig)      → File hashes of the release and their signature
keys/               → Public release key (allowed_signers)
tools/release.sh    → Signs and checks a release (maintainers)
tests/              → Tests for the updater
docs/RELEASING.md   → How to sign and tag a release
```

Modular PHP app without framework, database or external dependencies (apart from Chart.js for the traffic graph).

## License

MIT License with an attribution clause, free to use and modify. See [LICENSE](LICENSE).

The footer credit ("FloppyOps Lite", "Florian Hesse", "Comnic-IT") must stay visible and unmodified in all copies and derivative works.

<a id="deutsch"></a>

## Deutsch

### Warum FloppyOps Lite?

Wer einen Dedicated Server mit Proxmox VE mietet, landet für viele Alltagsaufgaben immer noch im Terminal:

- Updates und Repositories für Host und App
- WireGuard: Tunnel anlegen, Peers verwalten, Configs importieren/exportieren, Logs prüfen
- Nginx und SSL: Reverse Proxies betreiben, Zertifikate ausstellen, SSL-Status prüfen
- Sicherheit: offene Ports, Host-Firewall und Fail2ban
- ZFS und VMs/CTs: Snapshots, Rollback, Clone, Hardware- und Netzwerk-Anpassungen

FloppyOps Lite erledigt diese Aufgaben in einer selbst gehosteten Weboberfläche auf deinem Proxmox-Host, ohne externe Plattform und ohne Cluster.

### Was ist neu in v1.6.1?

Fehlerbehebungen aus einem vollständigen Audit, und die Anmeldung fragt den zweiten Faktor ab. Details im [CHANGELOG](CHANGELOG.md).

- **Anmeldung mit zweitem Faktor:** Hat dein Konto in PVE einen zweiten Faktor, fragt das Panel ihn jetzt ab, auch beim Linux-Login. Ohne Faktor bleibt alles wie bisher. Verlorenen Faktor auf dem Host entfernen: `pveum user tfa delete <Benutzer>`.
- Firewall einschalten gibt vorher alle genutzten Ports frei, und das Schließen des Panels sperrt nie die eigene Adresse aus.
- Systemupdates überstehen einen PHP-Neustart. Rollbacks brauchen einen gestoppten Gast, Klone teilen nie eine Platte mit dem Original.
- Bearbeiten von nginx-Sites und WireGuard-Tunneln lässt eigene Einstellungen stehen. Fehlgeschlagene Aktionen melden keinen Erfolg mehr.

### Was ist neu in v1.6.0?

Ein Root-Helper statt vieler sudo-Regeln. Details im [CHANGELOG](CHANGELOG.md) und in [docs/ROOT-HELPER.md](docs/ROOT-HELPER.md).

- Alles, was das Panel als root ausführt, läuft über `/usr/local/libexec/floppyops-lite/root-helper`. Er prüft jedes Argument, baut Dateipfade selbst und prüft nginx-vHosts, WireGuard-Configs und Gast-Configs vor dem Schreiben noch einmal.
- `/etc/sudoers.d/server-admin` enthält drei Regeln: den Root-Helper, `floppyops-lite-update --panel` und den PAM-Login-Helper.
- Die nginx-Site-Verzeichnisse gehören wieder root.
- Ab v1.5.1 installiert das normale Update alles.

### Was ist neu in v1.5.1?

Updates sind signiert. Details im [CHANGELOG](CHANGELOG.md).

- Selbst-Update und Auto-Update-Cron installieren nur noch Releases, deren Signatur zum auf dem Host hinterlegten Release-Schlüssel passt. Der aktuelle Stand von `main` wird nicht mehr installiert. Schlägt eine Prüfung fehl, wird nichts installiert, und der Updates-Tab zeigt den Grund.
- Der Updater läuft als root aus `/usr/local/sbin/floppyops-lite-update`. Das Code-Verzeichnis gehört root, nur `data/` bleibt für den Webserver beschreibbar.
- HTTP-Aufrufe des Panels werden auf HTTPS umgeleitet. Die Umleitung steht nur im nginx-vHost des Panels, andere Seiten auf dem Host bleiben unverändert. Spricht ein lokaler Reverse-Proxy vor dem Panel ohne `X-Forwarded-Proto` per HTTP mit ihm, vor dem Update `/etc/floppyops-lite/no-https-redirect` anlegen.
- Bestehende Installationen stellen sich selbst um, siehe [Aktualisieren](#aktualisieren).

### Was ist neu in v1.5.0?

Sicherheits-Fixes aus einem neuen Audit und eine ruhigere Oberfläche. Details im [CHANGELOG](CHANGELOG.md).

- Gespeicherte Konfigurationen können keine root-Befehle mehr einschleusen: WireGuard-Zeilen `PreUp`/`PostUp` werden so geprüft, wie wg-quick sie liest, und Container-Klone, der nginx-Editor sowie Interface-Namen werden validiert.
- Login-Bremse pro IP und Benutzername, Sitzungen mit Ablauf, und nginx liefert keine internen Dateien des Installationsordners mehr aus (`update.sh` ergänzt die Sperre in bestehenden Installationen).
- Befehlspalette mit `Strg+K`, gestapelte Meldungen, Bottom-Sheets auf dem Handy und ein dunkles Design ohne Glow- oder Verlaufseffekte.
- Chart.js wird mitgeliefert (siehe `THIRD_PARTY.md`) statt von einem CDN geladen.

### Was ist neu in v1.4.0?

Alias-Weiterleitungen im Reverse Proxy und Cloudflare DNS-01, dazu drei Härtungsrunden für den gesamten nginx/Zertifikats-Teil. Details im [CHANGELOG](CHANGELOG.md).

- Alias-Domains mit 301-Weiterleitung. Eine Site kann Alias-Domains (z.B. `www.example.com`, `example.net`) haben, die dauerhaft auf die Hauptdomain umleiten. Die Aliase stehen mit im Zertifikat, daher leitet auch `https://alias` ohne Warnung um. In der Übersicht erscheinen sie als `↳ alias → 301`.
- SSL-Validierung pro Site umstellbar (HTTP-01 oder Cloudflare DNS-01). Ein Dropdown wählt `nginx` (HTTP-01) oder `Cloudflare DNS` (DNS-01). DNS-01 funktioniert auch hinter dem Cloudflare-Proxy und für Wildcards, wo HTTP-01 scheitert. Dafür wird pro Domain ein Cloudflare-API-Token eingetragen (nur für root lesbar, `0600`). Die Methode lässt sich jederzeit wechseln.
- Erneuerungen laufen zuverlässig, und die neuen Zertifikate werden auch ausgeliefert. Behoben: der Fehler „sudo: a password is required" (absoluter `/usr/bin/certbot`), Erfolgserkennung über Exit-Code und tatsächliche Zertifikatsabdeckung (sprachunabhängig), ein Deploy-Hook lädt nginx nach jeder Erneuerung neu (damit DNS-01-Zertifikate ausgeliefert werden) und Standardwerte, die innerhalb der Rate-Limits bleiben.
- Zweiphasiger Rollout. Anlegen oder Bearbeiten einer Site läuft in den Schritten Staging → Ausstellen → Abschluss, mit Rollback. Bei einem Fehler fällt die Site auf eine saubere HTTP-Konfiguration zurück statt in einem unsicheren Zustand zu bleiben, beim Bearbeiten einer laufenden SSL-Site bleibt HTTPS erhalten, und gleichzeitige Vorgänge laufen nacheinander.

### Was ist neu in v1.3.1?

Nacharbeit zum Security-Audit: Alle Befunde sind behoben und wurden erneut geprüft. Details im [CHANGELOG](CHANGELOG.md).

- Command- und Config-Injection in WireGuard geschlossen. Live-Änderungen an Peers (`wg set`) laufen nicht mehr über eine Shell, und jedes Feld, das in eine Tunnel-`.conf` geschrieben wird, wird typgeprüft und bei CR/LF abgelehnt. Ein angemeldeter Benutzer ohne root-Rechte kann so kein root-`PostUp` mehr einschleusen.
- Das Bearbeiten im nginx-Reverse-Proxy wird validiert. Über die Eingaben `ip`/`port`/`domain` lassen sich keine nginx-Direktiven mehr einschleusen (z.B. `alias /;` zum Lesen beliebiger Dateien).
- XSS in der gesamten Oberfläche geschlossen. Alle Serverdaten, die ein Angreifer beeinflussen könnte (Logzeilen, Peer- und VM-Namen, IPs, Zertifikatsfelder, der `Host`-Header), werden vor der Ausgabe HTML-escaped.
- sudo-Allowlist auf das Nötigste reduziert. Catch-all-Regeln (`cp *`, `chmod *`, `chown *`, `iptables *`, `pvesh *`, `cat /etc/pve/*`), mit denen `www-data` trivial zu root werden konnte, sind durch Regeln für genau die Befehle ersetzt, die das Panel ausführt. `setup.sh` schreibt das gehärtete Regelwerk bei Neuinstallationen.

### Was ist neu in v1.3.0?

Das ist ein Security-Release mit Breaking Changes bei der Anmeldung. Vor dem Upgrade bitte das [CHANGELOG](CHANGELOG.md) lesen.

- Für den Panel-Zugriff reicht ein gültiges Login nicht mehr, es braucht Admin-Rechte. Wie PVE selbst prüft das Panel nach der Authentifizierung `Sys.Modify` + `Sys.PowerMgmt` auf `/`. PAM-User müssen root oder in der `sudo`/`wheel`-Gruppe sein. Ein Read-Only-PVE-User kommt nicht mehr ins Panel.
- WireGuard PostUp/PostDown werden gegen eine Allowlist geprüft. Die NAT/Forwarding/sysctl-Muster des Wizards funktionieren weiter. Beliebige Shell-Befehle (die `wg-quick` als root ausführen würde) werden beim Anlegen/Bearbeiten abgelehnt und beim Import mit Warnung entfernt.
- Session- und Login-Härtung. Das Session-Cookie ist HttpOnly + Secure + SameSite=Strict, die Session-ID wird beim Login neu erzeugt (keine Session Fixation mehr), das Login-Formular ist per Double-Submit-Cookie gegen CSRF gesichert, und der PVE-API-Aufruf prüft TLS gegen die eigene Root-CA von PVE.
- Die nginx-Security-Header werden bei jedem Update aktualisiert und enthalten jetzt eine echte Content-Security-Policy und `X-Frame-Options: DENY`. Vorher wurden sie nur bei der Erstinstallation geschrieben.
- Übernommen aus v1.2.21-23: ein Autostart-Schalter für WireGuard-Tunnel und ein deutlicheres „BOOT AN"-Badge im Tunnel-Header.

### Features

| Bereich | Funktionen |
|---------|-----------|
| Dashboard | Uptime, CPU, RAM, Disk, Live-Charts, Fail2ban Stats, Nginx Sites, Subscription-Status, VMs/CTs Tabelle |
| VMs/CTs | Status, Start/Stop/Restart (Klonen über ZFS-Snapshots, siehe ZFS) |
| Firewall Templates | 18 Built-in + Custom Templates, editierbare Ports/Sources, Duplikat-Erkennung, VM/CT Firewall-Tabelle |
| Fail2ban | Jails, gebannte IPs, Unban, Config-Editor, Ban-Log |
| Nginx Proxy | Sites, SSL-Ablauf/Renew, Multi-Domain, Alias-Domains (301), SSL-Validierung wählbar (nginx/Cloudflare DNS-01), SSL Health Check, Cloudflare Proxy Support, Setup-Guide |
| ZFS | Eigener Tab: Pools, Datasets, Snapshots, Rollback, Clone (mit IPv6), Auto-Snapshots |
| WireGuard | Tunnel-Info, Live Traffic, Peer Wizard, Config Import, Setup Scripts, Downloads, Log Viewer, Auto-Refresh, Firewall-Integration |
| Security | Port-Scanner, PVE Firewall, Regeln verwalten, One-Click Block, Standard-Regeln, IPv6 NDP Proxy Check |
| Updates | System-Updates, Repositories, App-Update nur mit signierten Releases, Auto-Update nach Zeitplan |
| Navigation | 6 Tabs (Dashboard, Security, Network, ZFS, Updates, Help), Spinner, Hilfe mit Suche |
| Auth | Realm-Dropdown (PVE/PAM), CSRF, IP-Whitelist (im Setup konfigurierbar) |
| PVE Integration | Toolbar-Button, SSL Port 8443, apt-Hook |
| i18n | Deutsch + Englisch |

### Voraussetzungen

- Proxmox VE 8 oder 9 auf einem Dedicated Server (Hetzner, OVH, Netcup, etc.)
- Root-Zugriff (SSH oder Konsole)
- Internetverbindung (für die Paketinstallation)

> PHP, Nginx und alle weiteren Abhängigkeiten installiert das Setup-Script.

### Installation

**1. Repository auf dem PVE-Host klonen:**

```bash
git clone https://github.com/floppy007/floppyops-lite.git
cd floppyops-lite
```

**2. Setup-Script starten:**

```bash
bash setup.sh
```

Oder mit Domain für automatisches SSL:

```bash
bash setup.sh --domain admin.example.com
```

**3. Der Setup-Wizard fragt Folgendes ab:**

| Schritt | Was passiert |
|---------|-------------|
| Sprache | Deutsch oder English wählen |
| Module | Welche Module installiert werden sollen (Fail2ban, Nginx Proxy, ZFS, WireGuard), oder alle |
| Abhängigkeiten | Installiert PHP-FPM, Nginx und die Pakete der ausgewählten Module |
| IP-Whitelist | Panel-Zugriff auf deine IP oder dein Subnetz beschränken (empfohlen). Deine SSH-Client-IP wird automatisch erkannt |
| Cloudflare | Optional: `real_ip`-Konfiguration für korrekte Client-IPs hinter dem Cloudflare-Proxy |
| SSL | Bei `--domain`: Let's-Encrypt-Zertifikat via Certbot |
| PVE-Integration | FloppyOps-Button in der PVE-Toolbar und SSL-Zugang auf Port 8443 |

**4. Panel im Browser öffnen:**

| Zugang | URL |
|--------|-----|
| HTTP | `http://DEINE-SERVER-IP` |
| SSL (PVE-Zertifikat) | `https://DEINE-SERVER-IP:8443` |
| Eigene Domain | `https://admin.example.com` (wenn `--domain` gesetzt) |
| PVE-Toolbar | FloppyOps-Button in der PVE-Weboberfläche |

Anmelden mit einem **PVE-Benutzer mit Administrator-Rolle** (Sys.Modify + Sys.PowerMgmt auf `/`) oder einem **Linux-User, der root ist oder in der `sudo`/`wheel`-Gruppe**. Das Panel prüft diese Rechte nach dem Login genauso wie PVE selbst; ein gültiges Ticket allein reicht nicht.

Hat das Konto in PVE einen **zweiten Faktor** (Authenticator-App, Sicherheitsschlüssel, Wiederherstellungsschlüssel), fragt das Panel ihn ab, bei beiden Realms. Ohne Faktor ändert sich nichts. Sicherheitsschlüssel brauchen das Panel unter der in PVE eingetragenen WebAuthn-Domain. Einen verlorenen Faktor entfernt `pveum user tfa delete <Benutzer>` auf dem Host.

### Setup-Optionen

| Option | Beschreibung |
|--------|-------------|
| `--domain FQDN` | Domain für das Panel - aktiviert nginx vHost + SSL via Certbot |
| `--dir /path` | Installationsverzeichnis (Standard: `/var/www/server-admin`) |
| `--no-ssl` | Let's Encrypt SSL-Zertifikat überspringen |

Der Verzeichnisname `server-admin` ist historisch gewachsen. `setup.sh` und `update.sh` verwenden weiterhin `/var/www/server-admin` als Standard, und die sudoers-Datei heißt `/etc/sudoers.d/server-admin`.

### Aktualisieren

Das Panel kann sich selbst aktualisieren (Updates-Tab), das Auto-Update erledigt das nach Zeitplan. Von Hand als root:

```bash
floppyops-lite-update
```

Ab v1.5.1 installiert jeder Update-Weg nur signierte Releases:

- Ein Release ist ein Git-Tag `vX.Y.Z`. Sein Dateibaum enthält `MANIFEST` (Version und SHA-256 jeder Datei) und `MANIFEST.sig`, eine SSH-Signatur über das Manifest.
- Der Updater lädt das Tag-Archiv von GitHub und prüft die Signatur gegen `/etc/floppyops-lite/allowed_signers`. Diese Datei kann nur root ändern. Danach prüft er jede Prüfsumme, die Dateiliste und die Version. Aus dem Download läuft nichts, bevor diese Prüfungen bestanden sind.
- Ältere Versionen werden nicht installiert (kein Downgrade). Schlägt eine Prüfung fehl, bleibt alles, wie es ist. Der Grund steht in `/var/log/floppyops-lite-app-update.log` und im Updates-Tab.
- Pro Update bleibt eine Sicherung des Codes (die letzten 5). `config.php` und `data/` bleiben erhalten.
- `--from VERZEICHNIS` installiert einen Release aus einem lokalen Verzeichnis, für Hosts ohne Zugang zu GitHub. Die Signaturprüfung gilt genauso.
- `update.sh` im Installationsordner gibt nur an `/usr/local/sbin/floppyops-lite-update` weiter. Ein `.git`-Ordner im Installationsordner wird nicht mehr benutzt.

**Umstieg von v1.5.0 oder älter.** Der alte Updater installiert noch einmal `main`. Danach richtet der nächste Lauf des neuen `update.sh` die signierten Updates ein. Dieser Lauf kommt mit dem nächsten Auto-Update oder über den Update-Button. Sofort geht es so:

```bash
sudo bash /var/www/server-admin/update.sh
```

Einmalig passiert dabei:

1. Der Release-Schlüssel kommt nach `/etc/floppyops-lite/allowed_signers`. Er stammt aus `keys/allowed_signers` im installierten Code. Fehlt diese Datei, wird er über HTTPS von GitHub geholt. In beiden Fällen gilt er nur, wenn sein Fingerabdruck zu dem in `update.sh` eingetragenen passt (`SHA256:zjWGMgmEJfKvLXW3UES4QDULkaRnpdf04dB45RqvE2U`).
2. Der Updater installiert sich als `/usr/local/sbin/floppyops-lite-update`. Das Code-Verzeichnis gehört danach root, `data/` bleibt bei `www-data`. Der Auto-Update-Cron zeigt auf den neuen Updater, und `/etc/sudoers.d/server-admin` wird neu geschrieben. Das Panel darf danach nur noch `floppyops-lite-update --panel` starten.
3. Der signierte Tag derselben Version wird noch einmal installiert, damit jede Datei auf dem Host dem signierten Release entspricht.

Danach wird jedes Update geprüft. Ein neuer Release-Schlüssel kommt mit einem Release, der noch mit dem alten Schlüssel signiert ist.

Wie ein Release signiert wird: [docs/RELEASING.md](docs/RELEASING.md).

> **Upgrade von einer Version vor v1.3.1:** Das erste Update läuft noch über deine *alte* `update.sh`, die sudoers-Regeln nur ergänzt. Damit das gehärtete Regelwerk vollständig greift (alte `cp */chmod */pvesh *`-Catch-alls entfernen, neue eng gefasste Regeln ergänzen), danach einmal zusätzlich `bash update.sh` ausführen oder einmalig `sudo bash setup.sh`. Ab v1.3.1 genügt ein einziger `update.sh`-Lauf: `/etc/sudoers.d/server-admin` wird komplett neu erzeugt. Versionen vor v1.2.1 haben noch kein `update.sh`: einmal `sudo bash setup.sh`, danach funktioniert `update.sh`. Siehe [RELEASE_NOTES.md](RELEASE_NOTES.md#upgrade--update).

## Links

- FloppyOps PVE Manager (full version): [floppyops.com](https://floppyops.com)
- Author: Florian Hesse, [Comnic-IT](https://comnic-it.de)
