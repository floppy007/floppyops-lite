# shellcheck shell=bash
#
# FloppyOps Lite — kanonisches sudoers-Regelwerk (gemeinsame Quelle)
# und die gemeinsame Rechte-Korrektur der nginx-Site-Verzeichnisse
# (floppyops_secure_nginx_sites, unten).
#
# Wird von setup.sh (Erstinstallation) UND update.sh (Update) eingebunden, damit
# beide DASSELBE, gehärtete Regelwerk erzeugen und es keine Drift gibt. Frühere
# Versionen pflegten die Regeln getrennt/additiv — dadurch blieben gefährliche
# Catch-all-Regeln (cp */chmod */chown */iptables */pvesh */cat /etc/pve/*) auf
# bestehenden Hosts erhalten. Diese Datei ist die einzige Wahrheit.
#
# Sicherheitsmodell: www-data darf als root nur den root-eigenen Helper
# (/usr/local/libexec/floppyops-lite/root-helper), den signierten Updater mit
# --panel und den PAM-Helper starten. Der Helper kennt feste Verben, prüft
# jedes Argument und baut Zielpfade selbst. KEINE Werkzeug-Regeln mit *
# aufnehmen: in sudo passt * auf beliebige Zeichen einschließlich / und
# Leerzeichen, jede solche Regel wäre ein www-data -> root-Ausbruch.

ROOT_HELPER_PATH="/usr/local/libexec/floppyops-lite/root-helper"

emit_sudoers_rules() {
    # Seit v1.6.0 gibt es keine Einzelregeln pro Werkzeug mehr. Alles, was das
    # Panel als root tut, läuft über den root-eigenen Helper; er prüft jedes
    # Argument selbst und baut alle Pfade selbst (helpers/root-helper.py).
    # Die MOD_*-Schalter wirken weiter in setup.sh (Pakete), hier nicht mehr.
    _floppyops_legacy_install_root_helper

    echo "# FloppyOps Lite Panel"
    echo "#"
    echo "# Generiert aus helpers/sudoers-rules.sh — NICHT von Hand erweitern."
    echo "# Keine Werkzeug-Regeln (cp/cat/pvesh/zfs/certbot … mit *) hinzufügen:"
    echo "# in sudo passt * auf alles, auch auf / und Leerzeichen."
    # Root helper: verb + arguments, every argument is checked by the helper.
    echo "Defaults!${ROOT_HELPER_PATH} env_reset"
    echo "www-data ALL=(root) NOPASSWD: ${ROOT_HELPER_PATH} *"
    # Self-Update: only the root-owned updater with one fixed argument. It
    # installs nothing that isn't a signed release, so the panel can start it.
    echo "Defaults!/usr/local/sbin/floppyops-lite-update env_reset"
    echo "www-data ALL=(root) NOPASSWD: /usr/local/sbin/floppyops-lite-update --panel"
    # PAM login check (password via stdin, user name checked by the helper)
    echo "www-data ALL=(root) NOPASSWD: /usr/local/libexec/floppyops-lite/pam_auth.py --user *"
}

# Updates from v1.5.x run the OLD updater, which knows nothing about the root
# helper but sources this file from the release tree it just synced. In that
# one case install the helper here, otherwise the new sudoers rule would point
# to a missing file until the next update. The old updaters (v1.5.0 and
# v1.5.1) are recognised by their own functions: both define sync_release and
# run_root_cmd (v1.5.0) or post_install (v1.5.1), none defines
# install_root_helper. The new updater and setup.sh install the helper
# themselves; plain "source + emit" (tests, visudo checks) does nothing.
# When the old updater runs as www-data (panel button) the helper cannot be
# installed here; the panel then says so (index.php, runRootHelper) and the
# next root run of update.sh (cron or by hand) finishes the migration.
_floppyops_legacy_install_root_helper() {
    [[ ${EUID:-$(id -u)} -eq 0 ]] || return 0
    declare -F install_root_helper >/dev/null 2>&1 && return 0
    declare -F sync_release >/dev/null 2>&1 || return 0
    declare -F run_root_cmd >/dev/null 2>&1 || declare -F post_install >/dev/null 2>&1 || return 0
    local src
    src="$(dirname "${BASH_SOURCE[0]}")/root-helper.py"
    [[ -f "$src" ]] || return 0
    mkdir -p "$(dirname "$ROOT_HELPER_PATH")" >&2
    install -o root -g root -m 0755 "$src" "$ROOT_HELPER_PATH" >&2 || return 0
    floppyops_secure_nginx_sites /etc/nginx /var/lib/floppyops-lite/nginx-quarantine nginx >&2 || true
}

# ── nginx site directories ───────────────────────────────
# Shared by setup.sh, update.sh and the legacy path above (one function, no
# drift). Up to v1.5.x www-data could write /etc/nginx/sites-*; the nginx
# master loads these files as root, so after taking the directories back:
#   * regular files      -> root:root 0644 (hard-linked files are moved aside)
#   * symlinks           -> must resolve to a regular file directly inside
#                           sites-available, otherwise moved aside
#   * directories, other -> moved aside
# "Moved aside" means into a root-only quarantine directory
# (QUARANTINE_BASE/<timestamp>/sites-*/NAME), with a log line. If anything was
# moved and `nginx -t` fails afterwards although it passed before, the moved
# entries are put back. A config that was already broken keeps them aside.
#
#   floppyops_secure_nginx_sites NGINX_DIR QUARANTINE_BASE [NGINX_BIN]
#
# Safe under `set -euo pipefail`. Returns 0 unless the arguments are missing.
floppyops_secure_nginx_sites() {
    local ndir="${1:-}" qbase="${2:-}" nbin="${3:-nginx}"
    [[ -n "$ndir" && -n "$qbase" ]] || return 1
    local avail="$ndir/sites-available" en="$ndir/sites-enabled"
    local qdir="" stamp d e name real real_avail="" changed=0
    local -a moved=()
    stamp="$(date +%Y%m%d-%H%M%S)-$$"

    _fo_log() { echo "  nginx $*"; }
    _fo_aside() {
        local entry="$1" why="$2" sub dest
        sub="$(basename "$(dirname "$entry")")"
        if [[ -z "$qdir" ]]; then
            if [[ -L "$qbase" ]] || ! mkdir -p -m 0700 "$qbase" || [[ "$(stat -c %u -- "$qbase")" != 0 ]] \
                    || ! chmod 0700 "$qbase" || ! mkdir -m 0700 "$qbase/$stamp"; then
                _fo_log "FEHLER: Quarantäne $qbase nicht nutzbar, $entry bleibt"
                return 0
            fi
            qdir="$qbase/$stamp"
        fi
        mkdir -p "$qdir/$sub" || return 0
        dest="$qdir/$sub/$(basename "$entry")"
        if mv -T -- "$entry" "$dest"; then
            moved+=("$entry|$dest")
            _fo_log "beiseitegelegt ($why): $entry -> $dest"
        else
            _fo_log "FEHLER: $entry konnte nicht beiseitegelegt werden"
        fi
        return 0
    }

    for d in "$avail" "$en"; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        if [[ "$(stat -c '%u:%g %a' "$d")" != "0:0 755" ]]; then
            chown root:root "$d" && chmod 0755 "$d" && changed=1
        fi
    done
    [[ -d "$avail" && ! -L "$avail" ]] && real_avail="$(realpath -e -- "$avail")"
    # nginx -t before anything is moved: only a config that worked before can
    # be broken by moving entries aside, so only then are they put back.
    local base_ok=0 have_nbin=0
    if command -v "$nbin" >/dev/null 2>&1; then
        have_nbin=1
        "$nbin" -t >/dev/null 2>&1 && base_ok=1
    fi

    # Pass 1: everything that is not a symlink.
    for d in "$avail" "$en"; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        while IFS= read -r -d '' e; do
            [[ -L "$e" ]] && continue
            if [[ -f "$e" ]]; then
                if [[ "$(stat -c %h -- "$e")" != 1 ]]; then
                    _fo_aside "$e" "Hardlink"
                elif [[ "$(stat -c '%u:%g %a' -- "$e")" != "0:0 644" ]]; then
                    chown root:root -- "$e" && chmod 0644 -- "$e" && changed=1
                fi
            elif [[ -d "$e" ]]; then
                _fo_aside "$e" "Unterverzeichnis"
            else
                _fo_aside "$e" "keine normale Datei"
            fi
        done < <(find "$d" -mindepth 1 -maxdepth 1 -print0)
    done

    # Pass 2: symlinks must end at a root-owned regular file directly inside
    # sites-available (checked after pass 1 took those files over).
    for d in "$avail" "$en"; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        while IFS= read -r -d '' e; do
            [[ -L "$e" ]] || continue
            real="$(realpath -e -- "$e" 2>/dev/null || true)"
            if [[ -z "$real" || -z "$real_avail" || "$(dirname -- "$real")" != "$real_avail" \
                  || ! -f "$real" || "$(stat -c %u -- "$real")" != 0 ]]; then
                _fo_aside "$e" "Symlink zeigt nicht auf eine Datei in sites-available"
                continue
            fi
            if [[ "$(stat -c '%u:%g' -- "$e")" != "0:0" ]]; then
                chown -h root:root -- "$e" && changed=1
            fi
        done < <(find "$d" -mindepth 1 -maxdepth 1 -print0)
    done

    if [[ ${#moved[@]} -gt 0 ]]; then
        if [[ "$have_nbin" == 1 && "$base_ok" == 1 ]] && ! "$nbin" -t >/dev/null 2>&1; then
            local m
            for m in "${moved[@]}"; do
                mv -T -- "${m#*|}" "${m%%|*}" && _fo_log "zurückgelegt (nginx -t schlug fehl): ${m%%|*}"
            done
            _fo_log "WARNUNG: nginx -t schlug ohne die beiseitegelegten Einträge fehl, alles zurückgelegt; bitte von Hand prüfen"
        else
            _fo_log "${#moved[@]} Eintrag/Einträge nach $qdir beiseitegelegt"
            if [[ "$have_nbin" == 1 && "$base_ok" == 0 ]]; then
                _fo_log "WARNUNG: nginx -t schlug schon vor dem Aufräumen fehl; Einträge bleiben in der Quarantäne, bitte nginx-Konfiguration prüfen"
            fi
        fi
    fi
    [[ "$changed" == "1" ]] && _fo_log "Site-Verzeichnisse und -Dateien gehören root (0755/0644)"
    unset -f _fo_log _fo_aside
    return 0
}

# Schreibt das Regelwerk atomar nach /etc/sudoers.d/server-admin, prüft es mit
# visudo und installiert es nur bei Erfolg (440 root:root). $1 = optionaler
# Runner-Prefix für Root-Rechte (z.B. "sudo -n"); leer, wenn bereits root.
install_sudoers_file() {
    local runner="${1:-}"
    local target="/etc/sudoers.d/server-admin"
    local tmp
    tmp="$(mktemp /tmp/floppyops-sudoers.XXXXXX)"
    emit_sudoers_rules > "$tmp"
    if ! visudo -cf "$tmp" >/dev/null 2>&1; then
        rm -f "$tmp"
        echo "FEHLER: erzeugte sudoers-Regeln sind ungültig" >&2
        return 1
    fi
    $runner install -o root -g root -m 0440 "$tmp" "$target"
    local rc=$?
    rm -f "$tmp"
    return $rc
}
