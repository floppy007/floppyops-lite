# shellcheck shell=bash
#
# FloppyOps Lite — kanonisches sudoers-Regelwerk (gemeinsame Quelle)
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
# helper but sources this file from the new, signature-checked release tree.
# In that one case install the helper here, otherwise the new sudoers rule
# would point to a missing file until the next update. The new updater
# (install_root_helper defined) and setup.sh install it themselves; plain
# "source + emit" (tests, visudo checks) does nothing.
_floppyops_legacy_install_root_helper() {
    [[ ${EUID:-$(id -u)} -eq 0 ]] || return 0
    declare -F post_install >/dev/null 2>&1 || return 0
    declare -F install_root_helper >/dev/null 2>&1 && return 0
    local src
    src="$(dirname "${BASH_SOURCE[0]}")/root-helper.py"
    [[ -f "$src" ]] || return 0
    mkdir -p /usr/local/libexec/floppyops-lite >&2
    install -o root -g root -m 0755 "$src" "$ROOT_HELPER_PATH" >&2 || return 0
    local d
    for d in /etc/nginx/sites-available /etc/nginx/sites-enabled; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        { chown root:root "$d" && chmod 0755 "$d"; } >&2 || true
        find "$d" -mindepth 1 -maxdepth 1 -exec chown -h root:root {} + >&2 2>/dev/null || true
    done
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
