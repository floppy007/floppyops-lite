#!/bin/bash
#
# FloppyOps Lite: updater
#
# Installs only signed releases. A release is a git tag vX.Y.Z whose tree
# contains MANIFEST (version + SHA-256 of every file) and MANIFEST.sig, an
# SSH signature made with `ssh-keygen -Y sign`. The signature is checked
# against the public key in /etc/floppyops-lite/allowed_signers, which only
# root can change. Nothing from a downloaded tree is executed before the
# signature and every file hash have been checked.
#
# Installed as /usr/local/sbin/floppyops-lite-update (root-owned). The copy
# in the install directory only forwards to it.
#
# Usage:
#   floppyops-lite-update                 update to the newest signed release
#   floppyops-lite-update --cron          same, for the cron job
#   floppyops-lite-update --panel         same, started from the panel (sudo);
#                                         runs in the background (systemd-run),
#                                         progress in update-status.json
#   floppyops-lite-update --from DIR      install a signed release tree from DIR
#   floppyops-lite-update --verify DIR    only check the signature of DIR
#   floppyops-lite-update --migrate-only  set up key, updater and permissions
#   floppyops-lite-update --nginx-harden  only (re)apply the panel nginx rules
#
# Options: --dir INSTALL_DIR, --reinstall (allow the installed version again),
#          --no-system (skip sudoers/PAM/nginx/cron/php-fpm, for tests)
#
set -euo pipefail
umask 022
export LC_ALL=C

# The FLOPPYOPS_LITE_* overrides below exist for tests only. When another
# user starts the updater through sudo (the panel), they are dropped, whatever
# the sudo environment settings of the host are.
if [[ -n "${SUDO_USER:-}" && "${SUDO_USER}" != "root" ]] || [[ " $* " == *" --panel "* ]]; then
    while IFS= read -r _v; do
        [[ -n "$_v" ]] && unset "$_v"
    done < <(compgen -e | grep '^FLOPPYOPS_LITE_' || true)
    unset _v
fi

# ── Constants ─────────────────────────────────────────────
REPO_SLUG="floppy007/floppyops-lite"
SBIN_PATH="${FLOPPYOPS_LITE_SBIN:-/usr/local/sbin/floppyops-lite-update}"
ETC_DIR="${FLOPPYOPS_LITE_ETC_DIR:-/etc/floppyops-lite}"
STATE_DIR="${FLOPPYOPS_LITE_STATE_DIR:-/var/lib/floppyops-lite}"
SIGNERS_FILE="$ETC_DIR/allowed_signers"
STATUS_FILE="$STATE_DIR/update-status.json"
SIGN_PRINCIPAL="release@floppyops-lite"
SIGN_NAMESPACE="floppyops-lite-release"
MANIFEST_FORMAT="floppyops-lite-manifest 1"
# Fingerprint of the key in keys/allowed_signers. It is only used once, when an
# installation has no /etc/floppyops-lite/allowed_signers yet. Later key
# changes arrive inside a release signed with the previous key.
RELEASE_KEY_FPR="SHA256:zjWGMgmEJfKvLXW3UES4QDULkaRnpdf04dB45RqvE2U"
TAGS_URL="${FLOPPYOPS_LITE_TAGS_URL:-https://api.github.com/repos/$REPO_SLUG/tags?per_page=100}"
ARCHIVE_URL_BASE="https://codeload.github.com/$REPO_SLUG/tar.gz/refs/tags"
KEY_URL="https://raw.githubusercontent.com/$REPO_SLUG/main/keys/allowed_signers"
# Overridable for tests only (see above).
NGINX_DIR="${FLOPPYOPS_LITE_NGINX_DIR:-/etc/nginx}"
NGINX_BIN="${FLOPPYOPS_LITE_NGINX_BIN:-nginx}"
NGINX_SNIPPETS="$NGINX_DIR/snippets"
DENY_SNIPPET="$NGINX_SNIPPETS/floppyops-lite-deny.conf"
REDIRECT_SNIPPET="$NGINX_SNIPPETS/floppyops-lite-https-redirect.conf"
LIBEXEC_DIR="${FLOPPYOPS_LITE_LIBEXEC:-/usr/local/libexec/floppyops-lite}"
MAX_CANDIDATES=10

# ── Output ────────────────────────────────────────────────
if [[ -t 1 ]]; then
    RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; CYAN='\033[0;36m'; BOLD='\033[1m'; NC='\033[0m'
else
    RED=''; GREEN=''; YELLOW=''; CYAN=''; BOLD=''; NC=''
fi
ok()   { echo -e "  ${GREEN}ok${NC}    $1"; }
warn() { echo -e "  ${YELLOW}warn${NC}  $1"; }
fail() { echo -e "  ${RED}fail${NC}  $1" >&2; }
info() { echo -e "  ${CYAN}info${NC}  $1"; }

WORK_DIRS=()
cleanup() {
    local d
    for d in "${WORK_DIRS[@]+"${WORK_DIRS[@]}"}"; do
        [[ -n "$d" && -d "$d" ]] && rm -rf -- "$d"
    done
}
trap cleanup EXIT

# Sets NEW_DIR. Not called in a subshell, so the cleanup list stays complete.
new_work_dir() {
    NEW_DIR="$(mktemp -d /tmp/floppyops-lite-update-XXXXXX)"
    WORK_DIRS+=("$NEW_DIR")
}

json_escape() {
    local s="${1//\\/\\\\}"
    s="${s//\"/\\\"}"
    s="${s//$'\n'/ }"
    s="${s//$'\r'/ }"
    s="${s//$'\t'/ }"
    s="$(printf '%s' "$s" | tr -d '\000-\037\177')"
    printf '%s' "$s"
}

# result: ok | up-to-date | migrated | verify-failed | error | running
write_status() {
    local result="$1" message="$2" latest="${3:-}"
    [[ "$NO_SYSTEM" == "1" && -z "${FLOPPYOPS_LITE_STATE_DIR:-}" ]] && return 0
    mkdir -p "$STATE_DIR"
    chmod 0755 "$STATE_DIR"
    local tmp
    tmp="$(mktemp "$STATE_DIR/.status.XXXXXX")"
    printf '{"time":%s,"result":"%s","installed":"%s","latest":"%s","message":"%s"}\n' \
        "$(date +%s)" "$(json_escape "$result")" "$(json_escape "$(installed_version)")" \
        "$(json_escape "$latest")" "$(json_escape "$message")" > "$tmp"
    chmod 0644 "$tmp"
    mv -f "$tmp" "$STATUS_FILE"
}

die_status() {
    local result="$1" message="$2" latest="${3:-}"
    fail "$message"
    write_status "$result" "$message" "$latest" || true
    exit 1
}

# ── Versions ──────────────────────────────────────────────
valid_version() { [[ "$1" =~ ^[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}$ ]]; }

# true if $1 > $2
version_gt() {
    [[ "$1" != "$2" ]] && [[ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -n1)" == "$1" ]]
}

tree_version() {
    grep -oP "define\('APP_VERSION',\s*'\K[0-9]+\.[0-9]+\.[0-9]+(?=')" "$1/index.php" 2>/dev/null | head -n1 || true
}

installed_version() {
    local v
    v="$(tree_version "$INSTALL_DIR")"
    printf '%s' "${v:-0.0.0}"
}

# ── Signature and manifest check ──────────────────────────
# Checks a release tree. $1 = tree, $2 = expected version (optional).
# Prints the version and returns 0, or prints the reason and returns 1.
verify_release_tree() {
    local tree="$1" expected="${2:-}"
    local manifest="$tree/MANIFEST" sig="$tree/MANIFEST.sig"

    [[ -f "$SIGNERS_FILE" ]] || { echo "kein Release-Schlüssel ($SIGNERS_FILE fehlt)"; return 1; }
    # Before any file of the tree is read: only regular files and directories.
    if [[ -L "$tree" || -n "$(find "$tree" -mindepth 1 ! -type f ! -type d -print -quit)" ]]; then
        echo "Release enthält Symlinks oder Sonderdateien"; return 1
    fi
    [[ -f "$manifest" && ! -L "$manifest" ]] || { echo "MANIFEST fehlt (kein signierter Release)"; return 1; }
    [[ -f "$sig" && ! -L "$sig" ]] || { echo "MANIFEST.sig fehlt (kein signierter Release)"; return 1; }

    if ! ssh-keygen -Y verify -f "$SIGNERS_FILE" -I "$SIGN_PRINCIPAL" -n "$SIGN_NAMESPACE" \
            -s "$sig" < "$manifest" >/dev/null 2>&1; then
        echo "Signatur ungültig oder von einem unbekannten Schlüssel"
        return 1
    fi

    # From here on the MANIFEST content is trusted.
    local first version line
    first="$(head -n1 "$manifest")"
    [[ "$first" == "$MANIFEST_FORMAT" ]] || { echo "unbekanntes MANIFEST-Format"; return 1; }
    version="$(grep -m1 -E '^version [0-9]+\.[0-9]+\.[0-9]+$' "$manifest" | cut -d' ' -f2 || true)"
    valid_version "$version" || { echo "MANIFEST ohne gültige Version"; return 1; }
    if [[ -n "$expected" && "$version" != "$expected" ]]; then
        echo "Version im MANIFEST ($version) passt nicht zum Tag (v$expected)"
        return 1
    fi
    if [[ "$(tree_version "$tree")" != "$version" ]]; then
        echo "APP_VERSION in index.php passt nicht zum MANIFEST ($version)"
        return 1
    fi

    local listed actual sums
    listed="$(mktemp)"; actual="$(mktemp)"; sums="$(mktemp)"
    local bad=""
    while IFS= read -r line; do
        case "$line" in
            "$MANIFEST_FORMAT"|version\ *) continue ;;
            sha256\ *)
                if [[ "$line" =~ ^sha256\ ([0-9a-f]{64})\ ([A-Za-z0-9._/@+-]+)$ ]]; then
                    local h="${BASH_REMATCH[1]}" p="${BASH_REMATCH[2]}"
                    if [[ "$p" == /* || "/$p/" == */../* || "/$p/" == */./* || "$p" == MANIFEST || "$p" == MANIFEST.sig ]]; then
                        bad="unzulässiger Pfad im MANIFEST: $p"; break
                    fi
                    printf '%s\n' "$p" >> "$listed"
                    printf '%s  %s\n' "$h" "$p" >> "$sums"
                else
                    bad="unlesbare MANIFEST-Zeile"; break
                fi
                ;;
            *) bad="unbekannte MANIFEST-Zeile"; break ;;
        esac
    done < "$manifest"
    if [[ -n "$bad" ]]; then rm -f "$listed" "$actual" "$sums"; echo "$bad"; return 1; fi

    if [[ -n "$(find "$tree" -mindepth 1 ! -type f ! -type d -print -quit)" ]]; then
        rm -f "$listed" "$actual" "$sums"; echo "Release enthält Symlinks oder Sonderdateien"; return 1
    fi
    (cd "$tree" && find . -type f ! -path ./MANIFEST ! -path ./MANIFEST.sig -printf '%P\n') | sort > "$actual"
    sort -o "$listed" "$listed"
    if [[ -n "$(sort "$listed" | uniq -d)" ]]; then
        rm -f "$listed" "$actual" "$sums"; echo "MANIFEST listet Dateien doppelt"; return 1
    fi
    if ! cmp -s "$listed" "$actual"; then
        local extra missing
        extra="$(comm -13 "$listed" "$actual" | head -n3 | tr '\n' ' ')"
        missing="$(comm -23 "$listed" "$actual" | head -n3 | tr '\n' ' ')"
        rm -f "$listed" "$actual" "$sums"
        echo "Dateiliste weicht vom MANIFEST ab (zusätzlich: ${extra:-keine}; fehlt: ${missing:-keine})"
        return 1
    fi
    if ! (cd "$tree" && sha256sum --quiet --strict -c "$sums") >/dev/null 2>&1; then
        local which
        which="$(cd "$tree" && sha256sum --quiet -c "$sums" 2>/dev/null | head -n1 | cut -d: -f1 || true)"
        rm -f "$listed" "$actual" "$sums"
        echo "Prüfsumme stimmt nicht${which:+: $which}"
        return 1
    fi
    rm -f "$listed" "$actual" "$sums"
    printf '%s\n' "$version"
    return 0
}

# ── Release key ───────────────────────────────────────────
key_fingerprints() {
    # Prints the fingerprint of every key line in an allowed_signers file.
    local file="$1" line keyfile
    keyfile="$(mktemp)"
    while IFS= read -r line; do
        [[ -z "$line" || "$line" == \#* ]] && continue
        printf '%s\n' "$line" | grep -oE '(ssh-ed25519|ssh-rsa|ecdsa-sha2-[a-z0-9-]+|sk-ssh-ed25519@openssh.com|sk-ecdsa-sha2-nistp256@openssh.com) [A-Za-z0-9+/=]+' > "$keyfile" || continue
        ssh-keygen -lf "$keyfile" 2>/dev/null | awk '{print $2}'
    done < "$file"
    rm -f "$keyfile"
}

valid_signers_file() {
    # Only lines for our principal and namespace are accepted.
    local file="$1" line n=0
    while IFS= read -r line; do
        [[ -z "$line" || "$line" == \#* ]] && continue
        [[ "$line" =~ ^release@floppyops-lite\ namespaces=\"floppyops-lite-release\"\ (ssh-ed25519|ssh-rsa|ecdsa-sha2-[a-z0-9-]+|sk-ssh-ed25519@openssh.com|sk-ecdsa-sha2-nistp256@openssh.com)\ [A-Za-z0-9+/=]+(\ .*)?$ ]] || return 1
        n=$((n + 1))
    done < "$file"
    [[ $n -gt 0 ]]
}

install_signers_file() {
    local src="$1"
    mkdir -p "$ETC_DIR"
    chmod 0755 "$ETC_DIR"
    install -o root -g root -m 0644 "$src" "$SIGNERS_FILE"
}

# First run only: take the key from the local tree or over HTTPS, but only if
# its fingerprint matches RELEASE_KEY_FPR in this script.
bootstrap_signers() {
    [[ -f "$SIGNERS_FILE" ]] && return 0
    local candidate="" c
    for c in "$SCRIPT_DIR/keys/allowed_signers" "$INSTALL_DIR/keys/allowed_signers"; do
        if [[ -f "$c" ]] && valid_signers_file "$c" && key_fingerprints "$c" | grep -qxF "$RELEASE_KEY_FPR"; then
            candidate="$c"; break
        fi
    done
    if [[ -z "$candidate" ]]; then
        local dl
        new_work_dir
        dl="$NEW_DIR/allowed_signers"
        info "Lade Release-Schlüssel einmalig über HTTPS"
        if curl -fsSL --proto '=https' --tlsv1.2 --max-time 30 --max-filesize 65536 -A "FloppyOps-Lite" -o "$dl" "$KEY_URL" \
                && valid_signers_file "$dl" && key_fingerprints "$dl" | grep -qxF "$RELEASE_KEY_FPR"; then
            candidate="$dl"
        fi
    fi
    [[ -n "$candidate" ]] || die_status error "Release-Schlüssel nicht gefunden oder Fingerabdruck passt nicht ($RELEASE_KEY_FPR)"
    # Trust only the expected key. Further keys come with a signed release.
    local line one
    one="$(mktemp)"
    while IFS= read -r line; do
        printf '%s\n' "$line" > "$one"
        [[ "$(key_fingerprints "$one")" == "$RELEASE_KEY_FPR" ]] && break
    done < "$candidate"
    if [[ "$(key_fingerprints "$one")" != "$RELEASE_KEY_FPR" ]]; then
        rm -f "$one"
        die_status error "Release-Schlüssel nicht lesbar"
    fi
    install_signers_file "$one"
    rm -f "$one"
    ok "Release-Schlüssel installiert ($RELEASE_KEY_FPR)"
}

# A verified release may carry a new key (rotation). It was signed with the
# previous key, so it is trusted.
update_signers_from_tree() {
    local tree="$1" src="$1/keys/allowed_signers"
    [[ -f "$src" ]] || return 0
    cmp -s "$src" "$SIGNERS_FILE" && return 0
    valid_signers_file "$src" || { warn "keys/allowed_signers im Release ist ungültig, Schlüssel bleibt"; return 0; }
    install_signers_file "$src"
    ok "Release-Schlüssel aus signiertem Release übernommen"
}

# ── Fetching releases ─────────────────────────────────────
list_remote_versions() {
    curl -fsSL --proto '=https' --tlsv1.2 --max-time 30 -A "FloppyOps-Lite" "$TAGS_URL" \
        | grep -oE '"name": *"v[0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4}"' \
        | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' \
        | sort -uV
}

# Downloads tag v$1 and sets FETCHED_TREE to the extracted tree.
fetch_release_tree() {
    local version="$1" dir archive top
    FETCHED_TREE=""
    new_work_dir
    dir="$NEW_DIR"
    archive="$dir/release.tar.gz"
    curl -fsSL --proto '=https' --tlsv1.2 --max-time 120 --max-filesize 52428800 -A "FloppyOps-Lite" \
        -o "$archive" "$ARCHIVE_URL_BASE/v$version" || return 1
    mkdir "$dir/x"
    tar -xzf "$archive" -C "$dir/x" --no-same-owner --no-same-permissions 2>/dev/null || return 1
    top="$(find "$dir/x" -mindepth 1 -maxdepth 1)"
    [[ -n "$top" && "$(printf '%s\n' "$top" | wc -l)" -eq 1 && -d "$top" && ! -L "$top" ]] || return 1
    FETCHED_TREE="$top"
}

# ── Installing ────────────────────────────────────────────
require_file() { [[ -f "$1" ]] || { fail "Pflichtdatei fehlt: $1"; return 1; }; }
require_dir()  { [[ -d "$1" ]] || { fail "Pflichtverzeichnis fehlt: $1"; return 1; }; }

validate_tree() {
    local tree="$1"
    require_file "$tree/index.php" && require_file "$tree/lang.php" \
        && require_file "$tree/setup.sh" && require_file "$tree/update.sh" \
        && require_dir "$tree/api" && require_dir "$tree/helpers" && require_dir "$tree/js" \
        && require_file "$tree/helpers/pam_auth.py" && require_file "$tree/helpers/sudoers-rules.sh" \
        && require_file "$tree/helpers/root-helper.py" \
        || return 1
    if command -v php >/dev/null 2>&1; then
        local f
        while IFS= read -r f; do
            php -l "$f" >/dev/null || { fail "PHP-Syntaxfehler: $f"; return 1; }
        done < <(find "$tree" -maxdepth 2 -type f -name '*.php' | sort)
    fi
}

set_permissions() {
    # data/ and config.php may have been written by www-data: never follow a
    # symlink there, and leave the content of data/ alone.
    if [[ -L "$INSTALL_DIR/data" ]]; then
        fail "$INSTALL_DIR/data ist ein Symlink, Rechte nicht gesetzt"; return 1
    fi
    find "$INSTALL_DIR" -path "$INSTALL_DIR/data" -prune -o -path "$INSTALL_DIR/config.php" -prune \
        -o -exec chown -h root:root {} +
    find "$INSTALL_DIR" -path "$INSTALL_DIR/data" -prune -o -type d -exec chmod 0755 {} +
    find "$INSTALL_DIR" -path "$INSTALL_DIR/data" -prune -o -path "$INSTALL_DIR/config.php" -prune \
        -o -type f -exec chmod 0644 {} +
    local f
    for f in setup.sh update.sh pve-integration/install.sh tools/release.sh; do
        [[ -f "$INSTALL_DIR/$f" ]] && chmod 0755 "$INSTALL_DIR/$f"
    done
    if [[ -L "$INSTALL_DIR/config.php" ]]; then
        warn "config.php ist ein Symlink, Rechte nicht geändert"
    elif [[ -f "$INSTALL_DIR/config.php" ]]; then
        chown root:www-data "$INSTALL_DIR/config.php"
        chmod 0640 "$INSTALL_DIR/config.php"
    fi
    mkdir -p "$INSTALL_DIR/data"
    chown -h www-data:www-data "$INSTALL_DIR/data"
    chmod 0750 "$INSTALL_DIR/data"
}

sync_release() {
    local source="$1"
    local backup_root="/root/floppyops-lite-update-backups"
    local backup_dir="$backup_root/$(date +%Y%m%d-%H%M%S)"
    (umask 077; mkdir -p "$backup_root" "$backup_dir")
    chmod 0700 "$backup_root" "$backup_dir"
    rsync -a --exclude='/.git' --exclude='/data/' "$INSTALL_DIR/" "$backup_dir/" >/dev/null
    info "Backup erstellt: $backup_dir"
    find "$backup_root" -mindepth 1 -maxdepth 1 -type d -name '20*' | sort | head -n -5 \
        | while IFS= read -r old; do rm -rf -- "$old"; done

    rsync -a --delete --no-owner --no-group \
        --exclude='/.git' --exclude='/config.php' --exclude='/data/' \
        "$source/" "$INSTALL_DIR/"
    set_permissions
}

install_self() {
    local src="$1"
    [[ "$NO_SYSTEM" == "1" && -z "${FLOPPYOPS_LITE_SBIN:-}" ]] && return 0
    mkdir -p "$(dirname "$SBIN_PATH")"
    install -o root -g root -m 0755 "$src" "$SBIN_PATH"
}

# Added to the status the panel shows: without the rules its root actions fail.
SUDOERS_NOTE=""
SUDOERS_FAILED=". ACHTUNG: Sudo-Regeln konnten nicht erneuert werden, Aktionen im Panel können fehlschlagen. Bitte update.sh als root ausführen"

install_sudoers() {
    local tree="$1" helper="$1/helpers/sudoers-rules.sh"
    [[ -f "$helper" ]] || { warn "helpers/sudoers-rules.sh fehlt, Sudoers unverändert"; return 0; }
    # shellcheck source=helpers/sudoers-rules.sh
    source "$helper"
    local tmp
    tmp="$(mktemp /tmp/floppyops-sudoers.XXXXXX)"
    emit_sudoers_rules > "$tmp"
    if ! visudo -cf "$tmp" >/dev/null 2>&1; then
        rm -f "$tmp"
        fail "Erzeugte Sudoers-Regeln ungültig, /etc/sudoers.d/server-admin unverändert"
        return 1
    fi
    install -o root -g root -m 0440 "$tmp" /etc/sudoers.d/server-admin
    rm -f "$tmp"
    ok "Sudoers neu erzeugt"
}

install_pam_helper() {
    local source="$INSTALL_DIR/helpers/pam_auth.py"
    [[ -f "$source" ]] || return 0
    if ! python3 - <<'PY' >/dev/null 2>&1
import importlib.util
import sys
sys.exit(0 if importlib.util.find_spec("pam") or importlib.util.find_spec("PAM") else 1)
PY
    then
        info "Installiere python3-pam"
        apt-get update -qq || true
        apt-get install -y -qq python3-pam || warn "python3-pam konnte nicht installiert werden"
    fi
    mkdir -p /usr/local/libexec/floppyops-lite
    install -o root -g www-data -m 0750 "$source" /usr/local/libexec/floppyops-lite/pam_auth.py
    cat > /etc/pam.d/floppyops-lite <<'PAMEOF'
# PAM stack for FloppyOps Lite local Linux auth
@include common-auth
@include common-account
PAMEOF
    chmod 644 /etc/pam.d/floppyops-lite
    ok "PAM-Helper aktualisiert"
}

# Root helper: the only thing besides the updater and PAM that the panel may
# start through sudo. Installed from the verified release tree, owned by root.
# With --no-system only when the test sets FLOPPYOPS_LITE_LIBEXEC.
install_root_helper() {
    local tree="$1" source="$1/helpers/root-helper.py"
    [[ "$NO_SYSTEM" == "1" && -z "${FLOPPYOPS_LITE_LIBEXEC:-}" ]] && return 0
    [[ -f "$source" && ! -L "$source" ]] || { warn "helpers/root-helper.py fehlt im Release"; return 0; }
    command -v python3 >/dev/null 2>&1 || warn "python3 fehlt, der Root-Helper läuft so nicht"
    mkdir -p "$LIBEXEC_DIR"
    chown root:root "$LIBEXEC_DIR"
    chmod 0755 "$LIBEXEC_DIR"
    install -o root -g root -m 0755 "$source" "$LIBEXEC_DIR/root-helper"
    ok "Root-Helper installiert ($LIBEXEC_DIR/root-helper)"
}

# Up to v1.5.x the nginx site directories were root:www-data 0775, so the web
# server user could write vhosts (log paths, includes) that the nginx master
# loads as root. Sites are written by the root helper now. The checks live in
# helpers/sudoers-rules.sh (floppyops_secure_nginx_sites), shared with setup.sh;
# taken from the verified tree ($1).
# With --no-system only when the test sets FLOPPYOPS_LITE_NGINX_DIR.
fix_nginx_site_perms() {
    local tree="$1"
    [[ "$NO_SYSTEM" == "1" && -z "${FLOPPYOPS_LITE_NGINX_DIR:-}" ]] && return 0
    [[ -f "$tree/helpers/sudoers-rules.sh" ]] || { warn "helpers/sudoers-rules.sh fehlt, nginx-Site-Rechte unverändert"; return 0; }
    # shellcheck source=helpers/sudoers-rules.sh
    source "$tree/helpers/sudoers-rules.sh"
    floppyops_secure_nginx_sites "$NGINX_DIR" "$STATE_DIR/nginx-quarantine" "$NGINX_BIN"
    return 0
}

install_security_headers() {
    command -v nginx >/dev/null 2>&1 || return 0
    cat > /etc/nginx/conf.d/security-headers.conf <<'SECEOF'
add_header X-Frame-Options "DENY" always;
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "no-referrer" always;
add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
add_header Content-Security-Policy "default-src 'self'; script-src 'self' https://cdn.jsdelivr.net 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; font-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'" always;
SECEOF
    if nginx -t >/dev/null 2>&1; then
        systemctl reload nginx >/dev/null 2>&1 || true
        ok "Security-Header aktualisiert"
    else
        warn "Security-Header geschrieben, aber nginx -t schlug fehl, bitte prüfen"
    fi
}

install_certbot_deploy_hook() {
    command -v certbot >/dev/null 2>&1 || return 0
    install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
    cat > /etc/letsencrypt/renewal-hooks/deploy/00-reload-nginx.sh <<'HOOK'
#!/bin/sh
systemctl reload nginx 2>/dev/null || true
HOOK
    chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/00-reload-nginx.sh
}

# Older PVE toolbar buttons put the PVE auth ticket into the URL.
refresh_pve_toolbar_js() {
    local target=/usr/share/pve-manager/js/floppyops.js
    local source="$INSTALL_DIR/pve-integration/floppyops.js"
    [[ -f "$target" && -f "$source" ]] || return 0
    if grep -q 'pve_ticket' "$target" 2>/dev/null; then
        install -o root -g root -m 0644 "$source" "$target"
        ok "PVE-Toolbar-Script ersetzt (kein Ticket mehr in der URL)"
    fi
}

reload_php_fpm() {
    local defer="$1" units=() unit
    while IFS= read -r unit; do
        [[ -n "$unit" ]] && units+=("$unit")
    done < <(systemctl list-units --type=service --all 'php*-fpm.service' --no-legend 2>/dev/null | awk '{print $1}')
    [[ ${#units[@]} -gt 0 ]] || { warn "Keine php-fpm-Unit gefunden"; return 0; }
    if [[ "$defer" == "1" ]]; then
        # Started from the panel: reload after this request has answered.
        ( sleep 2; for unit in "${units[@]}"; do systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit" 2>/dev/null || true; done ) >/dev/null 2>&1 &
        disown || true
        ok "PHP-FPM-Reload geplant"
        return 0
    fi
    for unit in "${units[@]}"; do
        systemctl reload "$unit" 2>/dev/null || systemctl restart "$unit" || true
    done
    ok "PHP-FPM neu geladen"
}

# ── Cron and layout migration ─────────────────────────────
cron_command() {
    printf '%s --cron' "$SBIN_PATH"
}

remember_install_dir() {
    [[ "$INSTALL_DIR" =~ ^/[A-Za-z0-9._/-]+$ ]] || return 0
    mkdir -p "$ETC_DIR"
    chmod 0755 "$ETC_DIR"
    printf '%s\n' "$INSTALL_DIR" > "$ETC_DIR/install-dir"
    chmod 0644 "$ETC_DIR/install-dir"
}

migrate_cron() {
    local f=/etc/cron.d/floppyops-lite-app-update
    if [[ -f "$f" ]] && grep -q 'update\.sh' "$f"; then
        local sched
        sched="$(grep -m1 -E '^[0-9*]' "$f" | awk '{print $1, $2, $3, $4, $5}')"
        [[ -n "$sched" ]] || sched="0 4 * * *"
        printf '# FloppyOps Lite App Auto-Update (signed releases only)\n%s root %s > /var/log/floppyops-lite-app-update.log 2>&1\n' \
            "$sched" "$(cron_command)" > "$f.new"
        chmod 0644 "$f.new"
        mv -f "$f.new" "$f"
        ok "Auto-Update-Cron auf $SBIN_PATH umgestellt"
    fi
    # System updates: up to v1.6.0 the line aborted at changed config files and
    # logged only its last step. The helper writes the current one.
    local s=/etc/cron.d/floppyops-lite-update hour day
    if [[ -f "$s" ]] && ! grep -q 'force-confold' "$s"; then
        read -r hour day < <(awk '/^0 [0-9]+ \* \* [0-9*]+ root apt-get update/ {print $2, ($5 == "*" ? 0 : $5); exit}' "$s") || true
        if [[ -n "${day:-}" ]] && "$LIBEXEC_DIR/root-helper" cron-set system "$hour" "$day" >/dev/null 2>&1; then
            ok "Cron für System-Updates erneuert"
        fi
    fi
    local d=/etc/cron.daily/floppyops-lite-app-update
    if [[ -f "$d" ]] && grep -q 'update\.sh' "$d"; then
        printf '#!/bin/sh\nexec %s >> /var/log/floppyops-lite-app-update.log 2>&1\n' "$(cron_command)" > "$d.new"
        chmod 0755 "$d.new"
        mv -f "$d.new" "$d"
        ok "cron.daily-Eintrag auf $SBIN_PATH umgestellt"
    fi
}

# ── nginx: internal paths and HTTPS redirect for the panel ─
write_deny_snippet() {
    mkdir -p "$NGINX_SNIPPETS"
    cat > "$DENY_SNIPPET" <<'DENYEOF'
# FloppyOps Lite: internal paths, not for the web (managed by floppyops-lite-update)
location = /config.php        { deny all; return 404; }
location ^~ /data/            { deny all; return 404; }
location ^~ /helpers/         { deny all; return 404; }
location ^~ /api/             { deny all; return 404; }
location ^~ /keys/            { deny all; return 404; }
location ^~ /tools/           { deny all; return 404; }
location ^~ /tests/           { deny all; return 404; }
location ^~ /pve-integration/ { deny all; return 404; }
location ^~ /screenshots/     { deny all; return 404; }
location ~ /\.(?!well-known/) { deny all; return 404; }
location ~ (\.(md|sh|py|example\.php)|/MANIFEST(\.sig)?)$ { deny all; return 404; }
DENYEOF
}

write_redirect_snippet() {
    local port="$1" target='https://$host$request_uri'
    [[ "$port" != "443" ]] && target="https://\$host:${port}\$request_uri"
    mkdir -p "$NGINX_SNIPPETS"
    cat > "$REDIRECT_SNIPPET" <<REDIREOF
# FloppyOps Lite: plain HTTP to HTTPS for the panel (managed by floppyops-lite-update)
# Not redirected: requests that already arrived over HTTPS at a proxy in front
# (X-Forwarded-Proto, e.g. Cloudflare) and ACME HTTP-01 challenges.
set \$floppyops_to_https 1;
if (\$scheme = https) { set \$floppyops_to_https 0; }
if (\$http_x_forwarded_proto = https) { set \$floppyops_to_https 0; }
if (\$request_uri ~ "^/\\.well-known/acme-challenge/") { set \$floppyops_to_https 0; }
if (\$floppyops_to_https = 1) { return 301 ${target}; }
REDIREOF
}

# awk over one vhost file. mode=ports prints the TLS ports of panel server
# blocks; mode=patch prints the file with the include lines added to panel
# server blocks (deny: every panel block, redirect: blocks with a plain-HTTP
# listen). mode=strip removes the redirect include.
vhost_awk() {
    local mode="$1" file="$2" redirect="${3:-0}"
    awk -v mode="$mode" -v root="$INSTALL_DIR" -v redirect="$redirect" \
        -v deny_inc="include $DENY_SNIPPET;" -v redir_inc="include $REDIRECT_SNIPPET;" '
    function strip(s) { sub(/#.*/, "", s); return s }
    function count(s, ch,   n, i) { n = 0; for (i = 1; i <= length(s); i++) if (substr(s, i, 1) == ch) n++; return n }
    { line[NR] = $0 }
    END {
        depth = 0; inblock = 0; pending = 0
        for (i = 1; i <= NR; i++) {
            s = strip(line[i])
            # "server {" on one line, or "server" with "{" on a following line
            start = 0
            if (!inblock && depth == 0) {
                if (s ~ /^[ \t]*server[ \t]*\{/) start = 1
                else if (pending && s ~ /^[ \t]*\{/) start = 1
                else if (s ~ /^[ \t]*server[ \t]*$/) pending = 1
                else if (s !~ /^[ \t]*$/) pending = 0
            }
            if (start) { pending = 0; inblock = 1; bstart = i; rootl = 0; plain = 0; hasdeny = 0; hasredir = 0; nports = 0 }
            if (inblock) {
                t = s; gsub(/^[ \t]+|[ \t;]+$/, "", t); split(t, w, /[ \t]+/)
                if (w[1] == "root" && (w[2] == root || w[2] == root "/")) rootl = i
                if (w[1] == "listen") {
                    if (t ~ /(^|[ \t])ssl([ \t]|$)/ || t ~ /(^|[ \t])quic([ \t]|$)/) {
                        p = w[2]; sub(/.*:/, "", p); if (p ~ /^[0-9]+$/) ports[++nports] = p
                    } else plain = 1
                }
                if (index(line[i], deny_inc)) hasdeny = 1
                if (index(line[i], redir_inc)) hasredir = 1
            }
            depth += count(s, "{") - count(s, "}")
            if (inblock && depth == 0) {
                inblock = 0
                if (rootl) {
                    for (k = 1; k <= nports; k++) tls[ports[k]] = 1
                    if (!hasdeny) adddeny[rootl] = 1
                    if (redirect == 1 && plain && !hasredir) addredir[rootl] = 1
                }
            }
        }
        if (mode == "ports") { for (p in tls) print p; exit }
        for (i = 1; i <= NR; i++) {
            if (mode == "strip" && index(line[i], redir_inc)) continue
            print line[i]
            if (mode == "patch") {
                ind = line[i]; sub(/[^ \t].*$/, "", ind)
                if (i in adddeny) print ind deny_inc
                if (i in addredir) print ind redir_inc
            }
        }
    }' "$file"
}

panel_vhost_files() {
    local re
    re="$(printf '%s' "$INSTALL_DIR" | sed 's/[.[\*^$()+?{|]/\\&/g')"
    grep -lE "^[[:space:]]*root[[:space:]]+${re}/?;" "$NGINX_DIR"/sites-available/* 2>/dev/null || true
}

nginx_harden() {
    command -v "$NGINX_BIN" >/dev/null 2>&1 || return 0
    local files=() f
    while IFS= read -r f; do [[ -n "$f" ]] && files+=("$f"); done < <(panel_vhost_files)
    [[ ${#files[@]} -gt 0 ]] || { info "Kein Panel-vHost gefunden, nginx unverändert"; return 0; }

    local ports="" port="" redirect=1
    for f in "${files[@]}"; do ports+="$(vhost_awk ports "$f")"$'\n'; done
    if grep -qx 443 <<<"$ports"; then port=443
    elif grep -qx 8443 <<<"$ports"; then port=8443
    else port="$(grep -m1 -E '^[0-9]+$' <<<"$ports" || true)"; fi
    if [[ -f "$ETC_DIR/no-https-redirect" ]]; then
        redirect=0; info "HTTPS-Weiterleitung abgeschaltet ($ETC_DIR/no-https-redirect)"
    elif [[ -z "$port" ]]; then
        redirect=0; warn "Kein HTTPS-vHost für das Panel gefunden, keine Weiterleitung von Port 80"
    fi

    local bak changed=() snapshot_deny="" snapshot_redir=""
    new_work_dir
    bak="$NEW_DIR"
    [[ -f "$DENY_SNIPPET" ]] && cp -a "$DENY_SNIPPET" "$bak/deny.conf" && snapshot_deny=1
    [[ -f "$REDIRECT_SNIPPET" ]] && cp -a "$REDIRECT_SNIPPET" "$bak/redir.conf" && snapshot_redir=1
    write_deny_snippet
    [[ "$redirect" == "1" ]] && write_redirect_snippet "$port"

    local i=0
    for f in "${files[@]}"; do
        i=$((i + 1))
        local mode=patch
        [[ "$redirect" == "0" ]] && mode=strip
        vhost_awk "$mode" "$f" "$redirect" > "$bak/new.$i"
        if [[ "$redirect" == "0" ]]; then
            # strip only removes; deny includes are added in a second pass
            vhost_awk patch "$bak/new.$i" 0 > "$bak/new2.$i" && mv -f "$bak/new2.$i" "$bak/new.$i"
        fi
        if ! cmp -s "$f" "$bak/new.$i"; then
            cp -a "$f" "$bak/orig.$i"
            cat "$bak/new.$i" > "$f"
            changed+=("$i:$f")
        fi
    done

    if "$NGINX_BIN" -t >/dev/null 2>&1; then
        if [[ ${#changed[@]} -gt 0 || "$redirect" == "1" ]]; then
            [[ "$NGINX_BIN" == "nginx" ]] && { systemctl reload nginx >/dev/null 2>&1 || true; }
        fi
        [[ ${#changed[@]} -gt 0 ]] && ok "Panel-vHost angepasst (${#changed[@]} Datei(en))"
        [[ "$redirect" == "1" ]] && ok "HTTP leitet auf HTTPS (Port $port) um"
        # Only claim what is really in place: a server block the parser did
        # not recognise gets no deny include.
        local missing=()
        for f in "${files[@]}"; do
            grep -qF "include $DENY_SNIPPET;" "$f" || missing+=("$f")
        done
        if [[ ${#missing[@]} -gt 0 ]]; then
            warn "Interne Pfade NICHT gesperrt in: ${missing[*]} (server-Block nicht erkannt). Bitte 'include $DENY_SNIPPET;' von Hand in den server-Block mit 'root $INSTALL_DIR;' setzen"
        else
            ok "Interne Pfade gesperrt"
        fi
        return 0
    fi
    local entry
    for entry in "${changed[@]+"${changed[@]}"}"; do
        cat "$bak/orig.${entry%%:*}" > "${entry#*:}"
    done
    if [[ -n "$snapshot_deny" ]]; then cp -a "$bak/deny.conf" "$DENY_SNIPPET"; fi
    if [[ -n "$snapshot_redir" ]]; then cp -a "$bak/redir.conf" "$REDIRECT_SNIPPET"; else rm -f "$REDIRECT_SNIPPET"; fi
    warn "nginx -t schlug nach der Anpassung fehl, alte vHost-Dateien wiederhergestellt"
    return 0
}

# ── System integration after a verified install ───────────
post_install() {
    local tree="$1" defer="$2"
    install_self "$tree/update.sh"
    update_signers_from_tree "$tree"
    install_root_helper "$tree"
    fix_nginx_site_perms "$tree"
    [[ "$NO_SYSTEM" == "1" ]] && return 0
    install_pam_helper
    install_sudoers "$tree" || { warn "Sudoers unverändert"; SUDOERS_NOTE="$SUDOERS_FAILED"; }
    install_security_headers
    nginx_harden
    refresh_pve_toolbar_js
    install_certbot_deploy_hook
    migrate_cron
    reload_php_fpm "$defer"
}

# ── Arguments ─────────────────────────────────────────────
# The install dir is remembered in $ETC_DIR/install-dir, so the panel (which may
# only call "--panel" through sudo) and cron update the right directory.
INSTALL_DIR="/var/www/server-admin"
if [[ -f "$ETC_DIR/install-dir" ]]; then
    _dir="$(head -n1 "$ETC_DIR/install-dir")"
    [[ "$_dir" =~ ^/[A-Za-z0-9._/-]+$ ]] && INSTALL_DIR="$_dir"
fi
MODE="update"
SOURCE_DIR=""
REINSTALL=0
NO_SYSTEM=0
DEFER_RELOAD=0
DETACH=0
PANEL_RUN=0
SCRIPT_PATH="$(readlink -f "${BASH_SOURCE[0]}")"
SCRIPT_DIR="$(dirname "$SCRIPT_PATH")"
ORIG_ARGS=("$@")

while [[ $# -gt 0 ]]; do
    case "$1" in
        --cron)          MODE="update"; shift ;;
        --panel)         MODE="update"; DEFER_RELOAD=1; DETACH=1; shift ;;
        # internal: the background run started by --panel (root only)
        --panel-run)     MODE="update"; PANEL_RUN=1; shift ;;
        --from)          MODE="from"; SOURCE_DIR="${2:-}"; shift 2 ;;
        --verify)        MODE="verify"; SOURCE_DIR="${2:-}"; shift 2 ;;
        --migrate-only)  MODE="migrate"; shift ;;
        --nginx-harden)  MODE="nginx"; shift ;;
        --dir)           INSTALL_DIR="${2:-}"; shift 2 ;;
        --reinstall)     REINSTALL=1; shift ;;
        --no-system)     NO_SYSTEM=1; shift ;;
        --help|-h)       sed -n '2,26p' "$SCRIPT_PATH"; exit 0 ;;
        *)               echo "Unbekannte Option: $1" >&2; exit 2 ;;
    esac
done
INSTALL_DIR="${INSTALL_DIR%/}"

# --verify needs no root and changes nothing.
if [[ "$MODE" == "verify" ]]; then
    [[ -d "$SOURCE_DIR" ]] || { echo "Verzeichnis fehlt: $SOURCE_DIR" >&2; exit 2; }
    if out="$(verify_release_tree "$SOURCE_DIR")"; then
        echo "OK: signierter Release v$out"
        exit 0
    fi
    echo "FEHLER: $out" >&2
    exit 1
fi

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
    echo "floppyops-lite-update muss als root laufen (im Panel über sudo)." >&2
    exit 1
fi

# A copy in the install dir hands over to the root-owned updater, unless this
# run is the migration that installs it.
if [[ "$SCRIPT_PATH" != "$(readlink -f "$SBIN_PATH" 2>/dev/null || echo "$SBIN_PATH")" && -x "$SBIN_PATH" \
      && "$(stat -c %u "$SBIN_PATH")" == "0" && -z "${FLOPPYOPS_LITE_REEXEC:-}" ]]; then
    export FLOPPYOPS_LITE_REEXEC=1
    exec "$SBIN_PATH" "${ORIG_ARGS[@]+"${ORIG_ARGS[@]}"}"
fi

[[ -f "$INSTALL_DIR/index.php" ]] || { echo "Keine Installation in $INSTALL_DIR" >&2; exit 1; }

mkdir -p "$STATE_DIR"
exec 9>"$STATE_DIR/update.lock"
# The background run of the panel waits for a run that took the lock in the
# moment between --panel and its start (cron, a second tab); that run writes
# the status the panel is waiting for, this one then finds nothing to do.
if [[ "$PANEL_RUN" == "1" ]]; then
    if ! flock -w 1800 9; then
        write_status error "Ein anderes Update lief zu lange, bitte später erneut starten" ""
        echo "Ein anderes Update läuft gerade." >&2
        exit 1
    fi
elif ! flock -n 9; then
    echo "Ein anderes Update läuft gerade." >&2
    exit 1
fi

# The panel answers within 30 s (fastcgi_read_timeout), an update can take
# longer. So --panel hands the run to systemd and returns; the panel follows
# update-status.json. Without systemd-run it runs inline as before.
if [[ "$DETACH" == "1" && "$NO_SYSTEM" != "1" ]] && command -v systemd-run >/dev/null 2>&1; then
    write_status running "Update läuft" ""
    exec 9>&-
    if systemd-run --unit "floppyops-lite-update-$(date +%s)-$$" --collect --quiet --no-block \
            "$SBIN_PATH" --panel-run --dir "$INSTALL_DIR"; then
        echo "Update im Hintergrund gestartet (journalctl -u 'floppyops-lite-update-*')"
        exit 0
    fi
    warn "systemd-run fehlgeschlagen, Update läuft direkt"
    exec 9>"$STATE_DIR/update.lock"
    flock -n 9 || { echo "Ein anderes Update läuft gerade." >&2; exit 1; }
fi

echo -e "${BOLD}FloppyOps Lite: Update${NC} ($(date '+%F %T %Z'))"
echo "  Installation: $INSTALL_DIR, Version v$(installed_version)"

if [[ "$MODE" == "nginx" ]]; then
    nginx_harden
    exit 0
fi

# ── Migration of older installations (runs once) ──────────
MIGRATING=0
if [[ ! -f "$SIGNERS_FILE" || ! -x "$SBIN_PATH" ]]; then
    MIGRATING=1
    info "Erster Lauf mit signierten Updates: richte Schlüssel und Updater ein"
fi
bootstrap_signers
remember_install_dir
if [[ ! -x "$SBIN_PATH" ]]; then
    install_self "$SCRIPT_PATH"
    ok "Updater nach $SBIN_PATH installiert"
fi
if [[ "$MIGRATING" == "1" ]]; then
    set_permissions
    ok "Code-Verzeichnis gehört jetzt root (nur data/ gehört www-data)"
    if [[ "$NO_SYSTEM" != "1" ]]; then
        migrate_cron
        # Rules and helper from the updater's own tree, not from the install
        # dir that www-data could write until now.
        install_root_helper "$SCRIPT_DIR"
        fix_nginx_site_perms "$SCRIPT_DIR"
        install_sudoers "$SCRIPT_DIR" || { warn "Sudoers unverändert"; SUDOERS_NOTE="$SUDOERS_FAILED"; }
    fi
fi
if [[ "$MODE" == "migrate" ]]; then
    write_status migrated "Signierte Updates eingerichtet$SUDOERS_NOTE" ""
    exit 0
fi

# ── Choose the release ────────────────────────────────────
INSTALLED="$(installed_version)"
TREE=""
LATEST=""
if [[ "$MODE" == "from" ]]; then
    [[ -d "$SOURCE_DIR" && ! -L "$SOURCE_DIR" ]] || die_status error "Quelle fehlt: $SOURCE_DIR"
    # Check and install from a private copy, so nobody can swap files in the
    # source directory between the check and the install. Symlinks are copied
    # as links and then rejected by the check; .git of a checkout is skipped.
    new_work_dir
    rsync -a --no-owner --no-group --exclude='/.git' "$SOURCE_DIR/" "$NEW_DIR/tree/" \
        || die_status error "Quelle nicht lesbar: $SOURCE_DIR"
    SOURCE_DIR="$NEW_DIR/tree"
    if ! out="$(verify_release_tree "$SOURCE_DIR")"; then
        die_status verify-failed "Quelle abgelehnt: $out"
    fi
    LATEST="$out"
    if ! version_gt "$LATEST" "$INSTALLED" && ! [[ "$LATEST" == "$INSTALLED" && "$REINSTALL" == "1" ]]; then
        die_status error "Quelle hat v$LATEST, installiert ist v$INSTALLED (kein Downgrade)" "$LATEST"
    fi
    TREE="$SOURCE_DIR"
else
    info "Suche signierte Releases auf GitHub"
    versions="$(list_remote_versions)" || die_status error "Release-Liste von GitHub nicht abrufbar"
    LATEST="$(tail -n1 <<<"$versions")"
    candidates=()
    while IFS= read -r v; do
        [[ -z "$v" ]] && continue
        if version_gt "$v" "$INSTALLED" || [[ "$v" == "$INSTALLED" && ( "$REINSTALL" == "1" || "$MIGRATING" == "1" ) ]]; then
            candidates+=("$v")
        fi
    done < <(sort -rV <<<"$versions")
    if [[ ${#candidates[@]} -eq 0 ]]; then
        ok "Kein neuerer Release (installiert v$INSTALLED, neuester Tag v${LATEST:-?})"
        write_status up-to-date "Aktuell$SUDOERS_NOTE" "$LATEST"
        exit 0
    fi
    errors=""
    for v in "${candidates[@]:0:$MAX_CANDIDATES}"; do
        info "Prüfe v$v"
        if ! fetch_release_tree "$v"; then
            errors+="v$v: Download fehlgeschlagen; "
            continue
        fi
        if out="$(verify_release_tree "$FETCHED_TREE" "$v")"; then
            TREE="$FETCHED_TREE"; LATEST="$v"
            ok "v$v: Signatur und alle Prüfsummen gültig"
            break
        fi
        warn "v$v abgelehnt: $out"
        errors+="v$v: $out; "
    done
    if [[ -z "$TREE" ]]; then
        if [[ "$MIGRATING" == "1" ]] && ! version_gt "${candidates[0]}" "$INSTALLED"; then
            # Only the installed version was a candidate and it has no signed
            # tag yet: the migration itself succeeded.
            write_status migrated "Signierte Updates eingerichtet. Der installierte Code (v$INSTALLED) ist noch nicht gegen einen signierten Release geprüft, das passiert mit dem nächsten Release$SUDOERS_NOTE." "$LATEST"
            ok "Migration abgeschlossen"
            exit 0
        fi
        die_status verify-failed "Kein Update installiert: ${errors%; }" "$LATEST"
    fi
fi

# ── Install ───────────────────────────────────────────────
validate_tree "$TREE" || die_status error "Release v$LATEST ist unvollständig" "$LATEST"
info "Installiere v$LATEST"
set -o errtrace
trap 'write_status error "Update auf v$LATEST abgebrochen, Details im Update-Log" "$LATEST" || true' ERR
sync_release "$TREE"
post_install "$TREE" "$DEFER_RELOAD"
write_status ok "v$LATEST installiert (Signatur geprüft)$SUDOERS_NOTE" "$LATEST"
echo -e "  ${GREEN}${BOLD}Update abgeschlossen: v$INSTALLED -> v$(installed_version)${NC}"
