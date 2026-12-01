#!/bin/bash
#
# FloppyOps Lite — Update Script
# Aktualisiert eine bestehende Installation auf die neueste Version.
#
# Usage:
#   bash update.sh                  # Update aus Git (wenn .git vorhanden)
#   bash update.sh --from /pfad     # Update aus lokalem Verzeichnis
#
set -euo pipefail

# ── Colors ────────────────────────────────────────────────
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

ok()   { echo -e "  ${GREEN}✓${NC}  $1"; }
warn() { echo -e "  ${YELLOW}⚠${NC}  $1"; }
fail() { echo -e "  ${RED}✗${NC}  $1"; }
info() { echo -e "  ${CYAN}ℹ${NC}  $1"; }
cleanup() { [[ -n "${WORK_DIR:-}" && -d "${WORK_DIR:-}" ]] && rm -rf "$WORK_DIR"; }
trap cleanup EXIT

run_root_cmd() {
    if [[ ${EUID:-$(id -u)} -eq 0 ]]; then
        "$@"
    else
        sudo -n "$@"
    fi
}

download_release_to_temp() {
    WORK_DIR="$(mktemp -d /tmp/floppyops-lite-update-XXXXXX)"
    local archive="$WORK_DIR/release.tar.gz"

    info "Kein Git-Repository erkannt, lade Release-Archiv von GitHub..."
    curl -L --fail -A "FloppyOps-Lite" \
        -o "$archive" \
        "https://codeload.github.com/floppy007/floppyops-lite/tar.gz/refs/heads/main"

    tar -xzf "$archive" -C "$WORK_DIR"

    local extracted_dir
    extracted_dir="$(find "$WORK_DIR" -maxdepth 1 -mindepth 1 -type d -name 'floppyops-lite-*' | head -n 1)"
    [[ -n "$extracted_dir" ]] || { fail "Entpacktes Release-Verzeichnis nicht gefunden"; exit 1; }

    SOURCE_DIR="$extracted_dir"
}

reload_php_fpm() {
    local units=()
    while IFS= read -r unit; do
        [[ -n "$unit" ]] && units+=("$unit")
    done < <(run_root_cmd systemctl list-units --type=service --all 'php*-fpm.service' --no-legend 2>/dev/null | awk '{print $1}')

    if [[ ${#units[@]} -eq 0 ]]; then
        warn "Keine php-fpm systemd Units gefunden, ueberspringe Reload"
        return 0
    fi

    if [[ "${FLOPPYOPS_LITE_DEFER_PHP_FPM_RELOAD:-0}" == "1" ]]; then
        (
            sleep 1
            local unit
            for unit in "${units[@]}"; do
                if run_root_cmd systemctl reload "$unit" 2>/dev/null; then
                    continue
                fi
                run_root_cmd systemctl restart "$unit" >/dev/null 2>&1 || true
            done
        ) >/dev/null 2>&1 &
        ok "PHP-FPM Reload im Hintergrund geplant"
        return 0
    fi

    local unit
    for unit in "${units[@]}"; do
        if run_root_cmd systemctl reload "$unit" 2>/dev/null; then
            ok "PHP-FPM neu geladen: $unit"
            continue
        fi

        warn "Reload fehlgeschlagen, versuche Restart: $unit"
        run_root_cmd systemctl restart "$unit"
        ok "PHP-FPM neu gestartet: $unit"
    done
}

require_file() {
    local file="$1"
    [[ -f "$file" ]] || { fail "Pflichtdatei fehlt: $file"; exit 1; }
}

require_dir() {
    local dir="$1"
    [[ -d "$dir" ]] || { fail "Pflichtverzeichnis fehlt: $dir"; exit 1; }
}

# Regeneriert /etc/sudoers.d/server-admin VOLLSTÄNDIG aus der gemeinsamen Quelle
# helpers/sudoers-rules.sh und ersetzt die Datei atomar. Anders als das frühere
# additive ensure_sudoers_line() entfernt das auch veraltete/zu breite Altregeln
# (cp */chmod */chown */iptables */pvesh */cat /etc/pve/*) auf bestehenden Hosts.
install_sudoers() {
    if ! run_root_cmd true 2>/dev/null; then
        warn "Sudoers-Update uebersprungen (kein root/sudo ohne Passwort)"
        return 0
    fi
    local helper="$INSTALL_DIR/helpers/sudoers-rules.sh"
    if [[ ! -f "$helper" ]]; then
        warn "helpers/sudoers-rules.sh fehlt — Sudoers unveraendert"
        return 0
    fi
    # shellcheck source=helpers/sudoers-rules.sh
    source "$helper"
    local tmp
    tmp="$(mktemp /tmp/floppyops-sudoers.XXXXXX)"
    emit_sudoers_rules > "$tmp"
    if ! visudo -cf "$tmp" >/dev/null 2>&1; then
        rm -f "$tmp"
        fail "Erzeugte Sudoers-Regeln ungueltig — /etc/sudoers.d/server-admin unveraendert"
        return 1
    fi
    run_root_cmd install -o root -g root -m 0440 "$tmp" /etc/sudoers.d/server-admin
    rm -f "$tmp"
    ok "Sudoers neu generiert (gehaertetes Regelwerk, Catch-alls entfernt)"
}

install_pam_helper() {
    local source="$INSTALL_DIR/helpers/pam_auth.py"
    [[ -f "$source" ]] || return 0

    if ! run_root_cmd true 2>/dev/null; then
        warn "PAM-Helper-Update uebersprungen (kein root/sudo ohne Passwort)"
        return 0
    fi

    if ! python3 - <<'PY' >/dev/null 2>&1
import importlib.util
import sys
sys.exit(0 if importlib.util.find_spec("pam") or importlib.util.find_spec("PAM") else 1)
PY
    then
        info "Installiere python3-pam..."
        run_root_cmd apt-get update
        run_root_cmd apt-get install -y python3-pam
        ok "python3-pam installiert"
    fi

    run_root_cmd mkdir -p /usr/local/libexec/floppyops-lite
    run_root_cmd install -o root -g www-data -m 0750 "$source" /usr/local/libexec/floppyops-lite/pam_auth.py
    ok "PAM-Helper aktualisiert"

    run_root_cmd tee /etc/pam.d/floppyops-lite >/dev/null <<'PAMEOF'
# PAM stack for FloppyOps Lite local Linux auth
@include common-auth
@include common-account
PAMEOF
    run_root_cmd chmod 644 /etc/pam.d/floppyops-lite
    ok "PAM-Service aktualisiert"
    # Die sudoers-Regel für den PAM-Helper wird zentral in install_sudoers()
    # mitgeschrieben (gemeinsame Quelle helpers/sudoers-rules.sh).
}

install_security_headers() {
    if ! command -v nginx >/dev/null 2>&1; then
        return 0
    fi
    if ! run_root_cmd true 2>/dev/null; then
        return 0
    fi
    run_root_cmd tee /etc/nginx/conf.d/security-headers.conf >/dev/null <<'SECEOF'
add_header X-Frame-Options "DENY" always;
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "no-referrer" always;
add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
add_header Content-Security-Policy "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
SECEOF
    if run_root_cmd nginx -t >/dev/null 2>&1; then
        run_root_cmd systemctl reload nginx >/dev/null 2>&1 || true
        ok "Security-Header in /etc/nginx/conf.d/security-headers.conf aktualisiert"
    else
        warn "Security-Header geschrieben, aber nginx -t fehlgeschlagen — bitte manuell pruefen"
    fi
}

# Globaler certbot-Deploy-Hook: nach JEDER Erneuerung nginx neu laden, damit auch
# DNS-01/dns-cloudflare-Zerts (ohne Installer) nach Auto-Renew sofort ausgeliefert
# werden. Idempotent — wird bei jedem Update überschrieben.
install_certbot_deploy_hook() {
    command -v certbot >/dev/null 2>&1 || return 0
    run_root_cmd true 2>/dev/null || return 0
    run_root_cmd install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    run_root_cmd tee /etc/letsencrypt/renewal-hooks/deploy/00-reload-nginx.sh >/dev/null <<'HOOK'
#!/bin/sh
systemctl reload nginx 2>/dev/null || true
HOOK
    run_root_cmd chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/00-reload-nginx.sh
    ok "Certbot Deploy-Hook (nginx reload nach Renew) installiert"
}

# Older versions of the PVE toolbar button put the PVE auth ticket into the
# URL (?pve_ticket=...). Replace an installed copy that still does that.
refresh_pve_toolbar_js() {
    local target=/usr/share/pve-manager/js/floppyops.js
    local source="$INSTALL_DIR/pve-integration/floppyops.js"
    [[ -f "$target" && -f "$source" ]] || return 0
    run_root_cmd true 2>/dev/null || return 0
    if grep -q 'pve_ticket' "$target" 2>/dev/null; then
        run_root_cmd install -o root -g root -m 0644 "$source" "$target"
        ok "PVE-Toolbar-Script ersetzt (kein Ticket mehr in der URL)"
    fi
}

# Keep internal files of the install dir away from the web. The vhost's
# document root is the whole install dir, so without this nginx serves
# data/firewall-templates.json, helpers/, .git/, *.sh and *.md to anyone.
# Prefix locations with ^~ win over the "\.php$" regex location.
write_deny_snippet() {
    run_root_cmd install -d -m 0755 /etc/nginx/snippets
    run_root_cmd tee /etc/nginx/snippets/floppyops-lite-deny.conf >/dev/null <<'DENYEOF'
# FloppyOps Lite: internal paths, not for the web (managed by update.sh/setup.sh)
location = /config.php        { deny all; return 404; }
location ^~ /data/            { deny all; return 404; }
location ^~ /helpers/         { deny all; return 404; }
location ^~ /api/             { deny all; return 404; }
location ^~ /pve-integration/ { deny all; return 404; }
location ^~ /screenshots/     { deny all; return 404; }
location ~ /\.(?!well-known/) { deny all; return 404; }
location ~ \.(md|sh|py|example\.php)$ { deny all; return 404; }
DENYEOF
}

harden_panel_vhosts() {
    command -v nginx >/dev/null 2>&1 || return 0
    run_root_cmd true 2>/dev/null || return 0
    local vhosts=() f
    while IFS= read -r f; do vhosts+=("$f"); done < <(
        grep -lE "^[[:space:]]*root[[:space:]]+${INSTALL_DIR}/?;" /etc/nginx/sites-available/* 2>/dev/null)
    [[ ${#vhosts[@]} -gt 0 ]] || return 0
    write_deny_snippet
    local bak changed=()
    bak="$(mktemp -d /tmp/floppyops-vhost-bak.XXXXXX)"
    for f in "${vhosts[@]}"; do
        grep -q 'floppyops-lite-deny.conf' "$f" && continue
        run_root_cmd cp -a "$f" "$bak/$(basename "$f")"
        run_root_cmd sed -i -E "s#^([[:space:]]*)root[[:space:]]+${INSTALL_DIR}/?;#&\n\1include /etc/nginx/snippets/floppyops-lite-deny.conf;#" "$f"
        changed+=("$f")
    done
    if [[ ${#changed[@]} -eq 0 ]]; then
        rm -rf "$bak"; return 0
    fi
    if run_root_cmd nginx -t >/dev/null 2>&1; then
        run_root_cmd systemctl reload nginx >/dev/null 2>&1 || true
        ok "Interne Pfade (data/, helpers/, .git, *.sh, *.md) im Panel-vHost gesperrt"
    else
        for f in "${changed[@]}"; do run_root_cmd cp -a "$bak/$(basename "$f")" "$f"; done
        warn "nginx -t schlug nach dem Sperr-Include fehl, vHosts zurueckgesetzt"
    fi
    rm -rf "$bak"
}

set_permissions() {
    find "$INSTALL_DIR" -type d -exec chmod 755 {} + 2>/dev/null || true
    find "$INSTALL_DIR" -type f -exec chmod 644 {} + 2>/dev/null || true
    chown -R www-data:www-data "$INSTALL_DIR" 2>/dev/null || true
    chmod 755 "$INSTALL_DIR/setup.sh" "$INSTALL_DIR/update.sh" 2>/dev/null || true
    chmod 755 "$INSTALL_DIR/pve-integration/install.sh" 2>/dev/null || true
    chmod 640 "$INSTALL_DIR/config.php" 2>/dev/null || true
    chown root:www-data "$INSTALL_DIR/config.php" 2>/dev/null || true
    chmod 750 "$INSTALL_DIR/data" 2>/dev/null || true
    chown -R www-data:www-data "$INSTALL_DIR/data" 2>/dev/null || true
}

validate_tree() {
    local tree="$1"
    require_file "$tree/index.php"
    require_file "$tree/lang.php"
    require_file "$tree/setup.sh"
    require_file "$tree/update.sh"
    require_dir "$tree/api"
    require_dir "$tree/helpers"
    require_dir "$tree/js"
    require_dir "$tree/public"
    require_file "$tree/helpers/pam_auth.py"
    require_file "$tree/public/style.css"

    php -l "$tree/index.php" >/dev/null
    while IFS= read -r phpfile; do
        php -l "$phpfile" >/dev/null
    done < <(find "$tree/api" -maxdepth 1 -type f -name '*.php' | sort)
}

sync_release() {
    local source="$1"
    local backup_dir="$BACKUP_ROOT/$(date +%Y%m%d-%H%M%S)"

    # Backups contain config.php, so keep them private and only the last 5.
    (umask 077; mkdir -p "$BACKUP_ROOT" "$backup_dir")
    chmod 700 "$BACKUP_ROOT" "$backup_dir" 2>/dev/null || true
    rsync -a --exclude='.git' "$INSTALL_DIR/" "$backup_dir/" >/dev/null
    info "Backup erstellt: $backup_dir"
    find "$BACKUP_ROOT" -mindepth 1 -maxdepth 1 -type d -name '20*' | sort | head -n -5 \
        | while IFS= read -r old; do rm -rf -- "$old"; done

    rsync -a --delete \
        --exclude='.git' \
        --exclude='config.php' \
        --exclude='data/' \
        "$source/" "$INSTALL_DIR/"

    mkdir -p "$INSTALL_DIR/data"
    set_permissions
    validate_tree "$INSTALL_DIR"
}

# ── Defaults ──────────────────────────────────────────────
INSTALL_DIR="/var/www/server-admin"
SOURCE_DIR=""
BACKUP_ROOT="/root/floppyops-lite-update-backups"
WORK_DIR=""

# ── Parse Arguments ───────────────────────────────────────
while [[ $# -gt 0 ]]; do
    case $1 in
        --from)    SOURCE_DIR="$2"; shift 2 ;;
        --dir)     INSTALL_DIR="$2"; shift 2 ;;
        --help|-h)
            echo "FloppyOps Lite — Update"
            echo ""
            echo "Usage: bash update.sh [OPTIONS]"
            echo ""
            echo "Options:"
            echo "  --from /pfad   Update aus lokalem Verzeichnis (statt Git)"
            echo "  --dir /pfad    Installationsverzeichnis (default: /var/www/server-admin)"
            echo "  --help         Hilfe anzeigen"
            exit 0
            ;;
        *) echo "Unbekannte Option: $1"; exit 1 ;;
    esac
done

if ! run_root_cmd true 2>/dev/null; then
    BACKUP_ROOT="/var/tmp/floppyops-lite-update-backups"
fi

# ── Pre-Checks ───────────────────────────────────────────
if [[ ! -f "$INSTALL_DIR/index.php" ]]; then
    fail "Keine Installation gefunden in $INSTALL_DIR"
    echo "  Nutze setup.sh fuer die Erstinstallation."
    exit 1
fi

OLD_VERSION=$(grep -oP "define\('APP_VERSION',\s*'\\K[^']+" "$INSTALL_DIR/index.php" 2>/dev/null || echo "unbekannt")
echo ""
echo -e "${BOLD}FloppyOps Lite — Update${NC}"
echo -e "Installiert in: ${CYAN}$INSTALL_DIR${NC}"
echo -e "Aktuelle Version: ${YELLOW}v$OLD_VERSION${NC}"
echo ""

# ── Update-Methode bestimmen ─────────────────────────────
if [[ -n "$SOURCE_DIR" ]]; then
    [[ -f "$SOURCE_DIR/index.php" ]] || { fail "Keine gueltige Quelle: $SOURCE_DIR/index.php nicht gefunden"; exit 1; }
    info "Update-Quelle: $SOURCE_DIR"
elif [[ -d "$INSTALL_DIR/.git" ]]; then
    info "Git-Repository erkannt, hole Release-Stand aus Git..."
    cd "$INSTALL_DIR"
    if [[ -n "$(git status --porcelain)" ]]; then
        fail "Git-Worktree ist nicht sauber. Bitte zuerst committen oder stashen."
        exit 1
    fi
    git fetch origin main 2>&1 | while read -r line; do echo "  $line"; done
    git pull --ff-only origin main 2>&1 | while read -r line; do echo "  $line"; done
    WORK_DIR="$(mktemp -d /tmp/floppyops-lite-update-XXXXXX)"
    git archive --format=tar HEAD | tar -xf - -C "$WORK_DIR"
    SOURCE_DIR="$WORK_DIR"
else
    download_release_to_temp
fi

info "Validiere Release-Dateisatz..."
validate_tree "$SOURCE_DIR"
ok "Release-Dateisatz validiert"

info "Synchronisiere vollstaendigen Release-Stand..."
sync_release "$SOURCE_DIR"
ok "Dateien vollstaendig synchronisiert"

info "config.php bleibt unveraendert"
install_pam_helper
install_sudoers
install_security_headers
harden_panel_vhosts
refresh_pve_toolbar_js
install_certbot_deploy_hook
reload_php_fpm

# ── Ergebnis ─────────────────────────────────────────────
NEW_VERSION=$(grep -oP "define\('APP_VERSION',\s*'\\K[^']+" "$INSTALL_DIR/index.php" 2>/dev/null || echo "unbekannt")
echo ""
echo -e "${GREEN}${BOLD}  ✓ Update abgeschlossen: v$OLD_VERSION → v$NEW_VERSION${NC}"
echo ""
