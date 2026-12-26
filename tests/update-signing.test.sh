#!/bin/bash
#
# Tests for signed updates (update.sh + tools/release.sh). Run as root:
#
#   RELEASE_KEY=~/.ssh/floppyops-lite-release tests/update-signing.test.sh
#
# Everything happens in temporary directories. System steps are skipped with
# --no-system; key, state and updater paths are redirected via environment.
# Optional: NGINX_TEST_BIN=/path/to/nginx runs the nginx redirect test against
# a real nginx on 127.0.0.1:18080/18443.
# Optional: NETWORK=1 also checks the GitHub path (old unsigned tags must be
# rejected without changing the installation).
#
set -uo pipefail
export LC_ALL=C

REPO="$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)"
RELEASE_KEY="${RELEASE_KEY:-$HOME/.ssh/floppyops-lite-release}"
[[ ${EUID:-$(id -u)} -eq 0 ]] || { echo "Bitte als root ausführen (Rechte werden geprüft)."; exit 2; }
[[ -f "$RELEASE_KEY" ]] || { echo "RELEASE_KEY fehlt: $RELEASE_KEY"; exit 2; }

T="$(mktemp -d /tmp/floppyops-signing-test.XXXXXX)"
trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
pass() { PASS=$((PASS + 1)); echo "  ok    $1"; }
failt() { FAIL=$((FAIL + 1)); echo "  FAIL  $1"; [[ -n "${2:-}" ]] && echo "$2" | sed 's/^/        /' | head -n 8; }

export FLOPPYOPS_LITE_ETC_DIR="$T/etc"
export FLOPPYOPS_LITE_STATE_DIR="$T/state"
export FLOPPYOPS_LITE_SBIN="$T/sbin/floppyops-lite-update"
mkdir -p "$T/etc"
cp "$REPO/keys/allowed_signers" "$T/etc/allowed_signers"

ssh-keygen -q -t ed25519 -N "" -C other -f "$T/other-key"

# Tree of the working copy (tracked + new files), with APP_VERSION set to $2.
make_tree() {
    local dest="$1" version="$2" f
    mkdir -p "$dest"
    (cd "$REPO" && git ls-files --cached --others --exclude-standard) | grep -vxE 'MANIFEST|MANIFEST\.sig' | while IFS= read -r f; do
        [[ -f "$REPO/$f" ]] || continue
        mkdir -p "$dest/$(dirname "$f")"
        cp -p "$REPO/$f" "$dest/$f"
    done
    sed -i -E "s/define\('APP_VERSION', '[0-9.]+'\)/define('APP_VERSION', '$version')/" "$dest/index.php"
}
sign_tree() { bash "$REPO/tools/release.sh" sign-dir "$1" "${2:-$RELEASE_KEY}" >/dev/null; }
upd() { bash "$REPO/update.sh" "$@" 2>&1; }

echo "Signaturprüfung"
make_tree "$T/r151" 1.5.1; sign_tree "$T/r151"
out="$(upd --verify "$T/r151")" && [[ "$out" == *"v1.5.1"* ]] && pass "gültiger Release wird angenommen" || failt "gültiger Release" "$out"

check_reject() {
    local name="$1" dir="$2" expect="$3" out
    if out="$(upd --verify "$dir")"; then failt "$name (wurde angenommen)" "$out"; return; fi
    [[ "$out" == *"$expect"* ]] && pass "$name" || failt "$name (falscher Grund)" "$out"
}
cp -a "$T/r151" "$T/mod";   echo "// x" >> "$T/mod/js/core.js";        check_reject "geänderte Datei" "$T/mod" "Prüfsumme"
cp -a "$T/r151" "$T/extra"; echo "<?php" > "$T/extra/evil.php";          check_reject "zusätzliche Datei" "$T/extra" "zusätzlich: evil.php"
cp -a "$T/r151" "$T/miss";  rm "$T/miss/js/zfs.js";                       check_reject "fehlende Datei" "$T/miss" "fehlt: js/zfs.js"
cp -a "$T/r151" "$T/link";  ln -s /etc/shadow "$T/link/js/x.js";           check_reject "Symlink im Release" "$T/link" "Symlinks"
cp -a "$T/r151" "$T/okey";  sign_tree "$T/okey" "$T/other-key";             check_reject "fremder Schlüssel" "$T/okey" "Signatur ungültig"
cp -a "$T/r151" "$T/tamp";  sed -i '3s/^sha256 ./sha256 0/' "$T/tamp/MANIFEST"; check_reject "MANIFEST nachträglich geändert" "$T/tamp" "Signatur ungültig"
cp -a "$T/r151" "$T/nosig"; rm "$T/nosig/MANIFEST.sig";                    check_reject "ohne Signatur" "$T/nosig" "MANIFEST.sig fehlt"
cp -a "$T/r151" "$T/nomf";  rm "$T/nomf/MANIFEST" "$T/nomf/MANIFEST.sig";   check_reject "ohne MANIFEST (alter Tag)" "$T/nomf" "MANIFEST fehlt"
cp -a "$T/r151" "$T/ver";   sed -i 's/^version 1.5.1$/version 1.5.2/' "$T/ver/MANIFEST"; rm -f "$T/ver/MANIFEST.sig"; ssh-keygen -Y sign -q -f "$RELEASE_KEY" -n floppyops-lite-release "$T/ver/MANIFEST" </dev/null
check_reject "MANIFEST-Version passt nicht zu index.php" "$T/ver" "APP_VERSION"
cp -a "$T/r151" "$T/trav";  printf 'sha256 %064d ../../etc/passwd\n' 0 >> "$T/trav/MANIFEST"; rm "$T/trav/MANIFEST.sig"; ssh-keygen -Y sign -q -f "$RELEASE_KEY" -n floppyops-lite-release "$T/trav/MANIFEST" </dev/null
check_reject "Pfad mit .. im MANIFEST" "$T/trav" "unzulässiger Pfad"
cp -a "$T/r151" "$T/ns";    rm "$T/ns/MANIFEST.sig"; ssh-keygen -Y sign -q -f "$RELEASE_KEY" -n other-namespace "$T/ns/MANIFEST" </dev/null
check_reject "falscher Signatur-Namespace" "$T/ns" "Signatur ungültig"

echo "Installation"
make_install() {
    local dir="$1" version="$2"
    make_tree "$dir" "$version"
    rm -f "$dir/MANIFEST" "$dir/MANIFEST.sig"
    printf '<?php\ndefine("AUTH_METHOD","auto");\n' > "$dir/config.php"
    mkdir -p "$dir/data"; echo '{"keep":1}' > "$dir/data/firewall-templates.json"
    chown -R www-data:www-data "$dir"
}
make_install "$T/inst" 1.5.0
out="$(upd --from "$T/r151" --dir "$T/inst" --no-system)"; rc=$?
[[ $rc -eq 0 && "$(grep -oP "APP_VERSION', '\K[0-9.]+" "$T/inst/index.php")" == "1.5.1" ]] && pass "signierter Release wird installiert" || failt "Installation" "$out"
[[ "$(stat -c %U "$T/inst/index.php")" == root && "$(stat -c %U "$T/inst/update.sh")" == root && "$(stat -c %U "$T/inst/api")" == root ]] && pass "Code gehört root" || failt "Code-Besitzer" "$(stat -c '%U %n' "$T/inst/index.php" "$T/inst/api")"
[[ "$(stat -c '%U:%G %a' "$T/inst/config.php")" == "root:www-data 640" ]] && pass "config.php root:www-data 640" || failt "config.php" "$(stat -c '%U:%G %a' "$T/inst/config.php")"
[[ "$(stat -c '%U %a' "$T/inst/data")" == "www-data 750" && -f "$T/inst/data/firewall-templates.json" ]] && pass "data/ bleibt erhalten und gehört www-data" || failt "data/" "$(stat -c '%U %a' "$T/inst/data")"
cmp -s "$FLOPPYOPS_LITE_SBIN" "$T/r151/update.sh" && pass "Updater aus dem geprüften Release installiert" || failt "Updater-Kopie"
grep -q '"result":"ok"' "$T/state/update-status.json" && pass "Status für das Panel geschrieben" || failt "Status" "$(cat "$T/state/update-status.json" 2>&1)"
[[ "$(stat -c %a "$FLOPPYOPS_LITE_SBIN")" == 755 && "$(stat -c %U "$FLOPPYOPS_LITE_SBIN")" == root ]] && pass "Updater root 755" || failt "Updater-Rechte"

echo "Root-Helper und nginx-Verzeichnisse"
# Old layout: site directories writable by www-data (root:www-data 0775).
make_install "$T/inst4" 1.5.0
LX="$T/libexec"; NX="$T/nginx-perm"
mkdir -p "$NX/sites-available" "$NX/sites-enabled"
echo 'server {}' > "$NX/sites-available/customer"; ln -s ../sites-available/customer "$NX/sites-enabled/customer"
chown -h www-data:www-data "$NX/sites-available/customer" "$NX/sites-enabled/customer"
chown root:www-data "$NX/sites-available" "$NX/sites-enabled"; chmod 0775 "$NX/sites-available" "$NX/sites-enabled"
out="$(FLOPPYOPS_LITE_LIBEXEC="$LX" FLOPPYOPS_LITE_NGINX_DIR="$NX" upd --from "$T/r151" --dir "$T/inst4" --no-system)"; rc=$?
[[ $rc -eq 0 && -f "$LX/root-helper" ]] && cmp -s "$LX/root-helper" "$T/r151/helpers/root-helper.py" && pass "Root-Helper aus dem geprüften Release installiert" || failt "Root-Helper fehlt" "$out"
[[ "$(stat -c '%U:%G %a' "$LX/root-helper" 2>/dev/null)" == "root:root 755" && "$(stat -c '%U:%G %a' "$LX")" == "root:root 755" ]] && pass "Root-Helper root:root 755" || failt "Root-Helper-Rechte" "$(stat -c '%U:%G %a %n' "$LX" "$LX/root-helper" 2>&1)"
[[ "$(stat -c '%U:%G %a' "$NX/sites-available")" == "root:root 755" && "$(stat -c '%U:%G %a' "$NX/sites-enabled")" == "root:root 755" ]] && pass "nginx-Site-Verzeichnisse root:root 755" || failt "nginx-Verzeichnisse" "$(stat -c '%U:%G %a %n' "$NX"/sites-*)"
[[ "$(stat -c %U "$NX/sites-available/customer")" == root && "$(stat -c %U "$NX/sites-enabled/customer")" == root && -L "$NX/sites-enabled/customer" ]] && pass "vorhandene vHosts gehören root, Symlink bleibt Symlink" || failt "vHost-Besitzer" "$(stat -c '%U %n' "$NX"/sites-*/customer)"
[[ "$(cat "$NX/sites-available/customer")" == "server {}" ]] && pass "vHost-Inhalt unverändert" || failt "vHost-Inhalt"

# Stray entries from the www-data era: symlinks out of sites-available,
# subdirectories, hard links. floppyops_secure_nginx_sites (helpers/sudoers-rules.sh)
# moves them into a root-only quarantine; nginx -t decides whether that stays.
make_install "$T/inst5" 1.5.0
NQ="$T/nginx-q"; mkdir -p "$NQ/sites-available" "$NQ/sites-enabled"
# nginx stub: exit code from nginx-rc; "after" = fails only once out-link is gone
# (a config that worked before and breaks by moving entries aside).
printf '#!/bin/bash\nrc="$(cat %q 2>/dev/null || echo 0)"\nif [[ "$rc" == after ]]; then [[ -L %q ]] && exit 0 || exit 1; fi\nexit "$rc"\n' "$T/nginx-rc" "$T/nginx-q/sites-enabled/out-link" > "$T/nginx-stub"; chmod 755 "$T/nginx-stub"
setup_nq() {
    rm -rf "$NQ" "$T/state/nginx-quarantine"; mkdir -p "$NQ/sites-available" "$NQ/sites-enabled" "$T/outside"
    echo 'server {}' > "$NQ/sites-available/good"; ln -s ../sites-available/good "$NQ/sites-enabled/good"
    echo 'server {}' > "$NQ/sites-available/abs"; ln -s "$NQ/sites-available/abs" "$NQ/sites-enabled/abs"
    echo 'evil' > "$T/outside/secret"; chmod 600 "$T/outside/secret"
    ln -s "$T/outside/secret" "$NQ/sites-enabled/out-link"
    ln -s "$T/outside/secret" "$NQ/sites-available/out-avail"
    ln -s ../sites-available/missing "$NQ/sites-enabled/dangling"
    ln -s "$T/outside" "$NQ/sites-enabled/dir-link"
    mkdir -p "$NQ/sites-enabled/subdir"; echo 'server {}' > "$NQ/sites-enabled/subdir/x"
    mkdir -p "$NQ/sites-available/subdir2"
    echo 'server {}' > "$NQ/sites-enabled/plain"; chmod 600 "$NQ/sites-enabled/plain"
    echo 'hl' > "$T/outside/hl-target"; chown www-data:www-data "$T/outside/hl-target"; chmod 600 "$T/outside/hl-target"
    ln "$T/outside/hl-target" "$NQ/sites-available/hardlink"
    chown -h www-data:www-data "$NQ/sites-available/good" "$NQ/sites-enabled/good" "$NQ/sites-enabled/plain"
    chown root:www-data "$NQ/sites-available" "$NQ/sites-enabled"; chmod 0775 "$NQ/sites-available" "$NQ/sites-enabled"
}
setup_nq; echo 0 > "$T/nginx-rc"
out="$(FLOPPYOPS_LITE_NGINX_DIR="$NQ" FLOPPYOPS_LITE_NGINX_BIN="$T/nginx-stub" upd --from "$T/r151" --dir "$T/inst5" --no-system)"; rc=$?
qd="$(ls -d "$T/state/nginx-quarantine"/*/ 2>/dev/null | head -n 1)"
[[ $rc -eq 0 && -L "$NQ/sites-enabled/good" && -L "$NQ/sites-enabled/abs" && "$(stat -c '%U:%G %a' "$NQ/sites-available/good")" == "root:root 644" ]] \
    && pass "Quarantäne: gültige Symlinks bleiben, Dateien root:root 644" || failt "gültige Einträge" "$out"
[[ "$(stat -c '%U:%G %a' "$NQ/sites-enabled/plain")" == "root:root 644" ]] && pass "Quarantäne: normale Datei in sites-enabled -> root:root 644" || failt "plain" "$(stat -c '%U:%G %a' "$NQ/sites-enabled/plain")"
missing=""
for e in sites-enabled/out-link sites-available/out-avail sites-enabled/dangling sites-enabled/dir-link sites-enabled/subdir sites-available/subdir2 sites-available/hardlink; do
    [[ -e "$NQ/$e" || -L "$NQ/$e" ]] && missing+="$e noch da; "
    [[ -n "$qd" && ( -e "$qd$e" || -L "$qd$e" ) ]] || missing+="$e nicht in Quarantäne; "
done
[[ -z "$missing" ]] && pass "Quarantäne: Symlinks nach aussen, defekte Links, Unterordner, Hardlinks beiseitegelegt" || failt "Quarantäne" "$missing
$out"
[[ "$(stat -c '%U %a' "$T/state/nginx-quarantine")" == "root 700" && "$(stat -c '%U %a' "$qd")" == "root 700" ]] && pass "Quarantäne-Ordner root 0700" || failt "Quarantäne-Rechte" "$(stat -c '%U %a %n' "$T/state/nginx-quarantine" "$qd" 2>&1)"
[[ "$(stat -c '%U:%G %a' "$T/outside/secret")" == "root:root 600" && "$(stat -c '%U:%G %a' "$T/outside/hl-target")" == "www-data:www-data 600" ]] \
    && pass "Quarantäne: Ziele ausserhalb unverändert (kein chown/chmod über Links)" || failt "Ziel verändert" "$(stat -c '%U:%G %a %n' "$T/outside/secret" "$T/outside/hl-target")"
[[ "$out" == *"beiseitegelegt"* ]] && pass "Quarantäne wird protokolliert" || failt "kein Protokoll" "$out"
setup_nq; echo after > "$T/nginx-rc"
out="$(FLOPPYOPS_LITE_NGINX_DIR="$NQ" FLOPPYOPS_LITE_NGINX_BIN="$T/nginx-stub" upd --from "$T/r151" --dir "$T/inst5" --no-system --reinstall)"; rc=$?
[[ $rc -eq 0 && -L "$NQ/sites-enabled/out-link" && -d "$NQ/sites-enabled/subdir" && -f "$NQ/sites-available/hardlink" && "$out" == *"zurückgelegt"* ]] \
    && pass "Quarantäne: bricht das Beiseitelegen nginx -t, wird zurückgelegt" || failt "Rücknahme" "$out"
setup_nq; echo 1 > "$T/nginx-rc"
out="$(FLOPPYOPS_LITE_NGINX_DIR="$NQ" FLOPPYOPS_LITE_NGINX_BIN="$T/nginx-stub" upd --from "$T/r151" --dir "$T/inst5" --no-system --reinstall)"; rc=$?
[[ $rc -eq 0 && ! -L "$NQ/sites-enabled/out-link" && ! -e "$NQ/sites-available/hardlink" && "$out" != *"zurückgelegt"* && "$out" == *"schon vor dem Aufräumen"* ]] \
    && pass "Quarantäne: war nginx -t vorher schon kaputt, bleibt alles beiseite" || failt "vorher kaputt" "$out"
# The same function from setup.sh / the legacy path, sourced directly.
setup_nq; echo 0 > "$T/nginx-rc"
out="$(bash -c 'set -euo pipefail; source "$1/helpers/sudoers-rules.sh"; floppyops_secure_nginx_sites "$2" "$3" "$4"; echo RC=$?' _ "$REPO" "$NQ" "$T/state/nginx-quarantine" "$T/nginx-stub" 2>&1)"
[[ "$out" == *"RC=0"* && ! -L "$NQ/sites-enabled/out-link" && -L "$NQ/sites-enabled/good" ]] && pass "gemeinsame Funktion läuft unter set -euo pipefail" || failt "gemeinsame Funktion" "$out"
grep -q 'floppyops_secure_nginx_sites' "$REPO/setup.sh" && grep -q 'floppyops_secure_nginx_sites' "$REPO/update.sh" \
    && pass "setup.sh und update.sh nutzen dieselbe Funktion" || failt "Funktion nicht überall genutzt"
grep -q 'install -o root -g root -m 0755 "$SCRIPT_DIR/helpers/root-helper.py"' "$REPO/setup.sh" \
    && pass "setup.sh installiert den Helper aus dem Quellbaum" || failt "setup.sh Helper-Quelle"
rm -rf "$T/state/nginx-quarantine"

out="$(SUDO_USER=www-data FLOPPYOPS_ROOT_HELPER_TEST_ROOT="$T" python3 -I "$LX/root-helper" nginx-test 2>&1)"
[[ "$out" != *"$T"* ]] && pass "Test-Root des Helpers wird unter sudo ignoriert" || failt "Helper-Test-Root unter sudo" "$out"
# Legacy path: the v1.5.0 updater (defines sync_release + run_root_cmd, no
# install_root_helper) sources the new rules as root -> helper gets installed.
# Plain source + emit (no updater functions) installs nothing.
LEG="$T/legacy-helper/root-helper"
out="$(bash -c 'sync_release(){ :; }; run_root_cmd(){ "$@"; }; source "$1/helpers/sudoers-rules.sh"; ROOT_HELPER_PATH="$2"; floppyops_secure_nginx_sites(){ echo SECURE-CALLED; }; emit_sudoers_rules >/dev/null' _ "$REPO" "$LEG" 2>&1)"
[[ -x "$LEG" && "$(stat -c '%U %a' "$LEG")" == "root 755" && "$out" == *SECURE-CALLED* ]] \
    && pass "v1.5.0-Updater als root: Helper wird beim Erzeugen der Regeln installiert" || failt "Legacy-Helper v1.5.0" "$out"
rm -rf "$T/legacy-helper"
out="$(bash -c 'sync_release(){ :; }; post_install(){ :; }; source "$1/helpers/sudoers-rules.sh"; ROOT_HELPER_PATH="$2"; floppyops_secure_nginx_sites(){ :; }; emit_sudoers_rules >/dev/null' _ "$REPO" "$LEG" 2>&1)"
[[ -x "$LEG" ]] && pass "v1.5.1-Updater als root: Helper wird installiert" || failt "Legacy-Helper v1.5.1" "$out"
rm -rf "$T/legacy-helper"
out="$(bash -c 'source "$1/helpers/sudoers-rules.sh"; ROOT_HELPER_PATH="$2"; emit_sudoers_rules >/dev/null' _ "$REPO" "$LEG" 2>&1)"
[[ ! -e "$LEG" ]] && pass "Nur sourcen und Regeln ausgeben installiert nichts" || failt "Legacy-Helper ohne Updater" "$out"
out="$(bash -c 'sync_release(){ :; }; run_root_cmd(){ :; }; install_root_helper(){ :; }; source "$1/helpers/sudoers-rules.sh"; ROOT_HELPER_PATH="$2"; emit_sudoers_rules >/dev/null' _ "$REPO" "$LEG" 2>&1)"
[[ ! -e "$LEG" ]] && pass "Neuer Updater: Shim installiert nichts" || failt "Shim im neuen Updater" "$out"
rm -rf "$T/legacy-helper"
# sudoers rules: valid, and the only wildcard rules are the helper and PAM.
SUD="$(bash -c 'source "$1/helpers/sudoers-rules.sh"; emit_sudoers_rules' _ "$REPO")"
echo "$SUD" > "$T/sudoers.check"
if command -v visudo >/dev/null 2>&1; then
    visudo -cf "$T/sudoers.check" >/dev/null 2>&1 && pass "sudoers-Regeln bestehen visudo -c" || failt "visudo" "$(visudo -cf "$T/sudoers.check" 2>&1)"
fi
star="$(grep -v '^#' "$T/sudoers.check" | grep -F '*' | grep -vxF 'www-data ALL=(root) NOPASSWD: /usr/local/libexec/floppyops-lite/root-helper *' | grep -vxF 'www-data ALL=(root) NOPASSWD: /usr/local/libexec/floppyops-lite/pam_auth.py --user *')"
[[ -z "$star" ]] && pass "keine weiteren *-Regeln" || failt "weitere *-Regeln" "$star"
[[ "$(grep -c '^www-data ' "$T/sudoers.check")" == 3 ]] && pass "genau drei Regeln für www-data" || failt "Regelanzahl" "$(grep '^www-data ' "$T/sudoers.check")"

make_tree "$T/r150" 1.5.0; sign_tree "$T/r150"
out="$(upd --from "$T/r150" --dir "$T/inst" --no-system)" && failt "Downgrade wurde angenommen" "$out" || { [[ "$out" == *"kein Downgrade"* ]] && pass "Downgrade wird abgelehnt" || failt "Downgrade-Grund" "$out"; }
out="$(upd --from "$T/r151" --dir "$T/inst" --no-system)" && failt "gleiche Version ohne --reinstall angenommen" "$out" || pass "gleiche Version nur mit --reinstall"
out="$(upd --from "$T/r151" --dir "$T/inst" --no-system --reinstall)" && pass "--reinstall installiert dieselbe Version erneut" || failt "--reinstall" "$out"
before="$(cd "$T/inst" && find . -type f -exec sha256sum {} + | sort | sha256sum)"
out="$(upd --from "$T/mod" --dir "$T/inst" --no-system --reinstall)" && failt "manipulierter Release installiert" "$out" || true
after="$(cd "$T/inst" && find . -type f -exec sha256sum {} + | sort | sha256sum)"
[[ "$before" == "$after" ]] && pass "manipulierter Release ändert nichts an der Installation" || failt "Installation wurde verändert"
grep -q '"result":"verify-failed"' "$T/state/update-status.json" && pass "Ablehnung steht im Status" || failt "Status nach Ablehnung" "$(cat "$T/state/update-status.json")"
python3 -c 'import json,sys; json.load(open(sys.argv[1]))' "$T/state/update-status.json" && pass "Status ist gültiges JSON" || failt "Status-JSON" "$(cat "$T/state/update-status.json")"

# --from works on a private copy; a .git directory in the source is skipped.
make_install "$T/inst2" 1.5.0
cp -a "$T/r151" "$T/r151git"; mkdir -p "$T/r151git/.git"; echo x > "$T/r151git/.git/HEAD"
out="$(upd --from "$T/r151git" --dir "$T/inst2" --no-system)" && [[ ! -e "$T/inst2/.git/HEAD" ]] && pass "--from mit .git in der Quelle" || failt "--from mit .git" "$out"

# config.php as a symlink (planted by www-data) must not be followed.
make_install "$T/inst3" 1.5.0
printf 'secret\n' > "$T/secret"; chmod 600 "$T/secret"
rm -f "$T/inst3/config.php"; ln -s "$T/secret" "$T/inst3/config.php"
out="$(upd --from "$T/r151" --dir "$T/inst3" --no-system)"
[[ "$(stat -c '%U:%G %a' "$T/secret")" == "root:root 600" ]] && pass "Symlink config.php wird nicht verfolgt" || failt "config.php-Symlink verfolgt" "$(stat -c '%U:%G %a' "$T/secret")"

ln -s "$T/r151" "$T/r151link"; check_reject "Release-Verzeichnis als Symlink" "$T/r151link" "Symlinks"

# Overrides are ignored when another user starts the updater through sudo.
out="$(SUDO_USER=www-data bash "$REPO/update.sh" --verify "$T/r151" 2>&1)"
[[ "$out" == *"/etc/floppyops-lite/allowed_signers"* || ( -f /etc/floppyops-lite/allowed_signers && "$out" == OK* ) ]] \
    && pass "FLOPPYOPS_LITE_*-Variablen unter sudo verworfen" || failt "Variablen unter sudo" "$out"

echo "Migration bestehender Installationen"
rm -rf "$T/etc" "$T/sbin" "$T/state"; mkdir -p "$T/etc"
make_install "$T/old" 1.5.1
out="$(bash "$T/old/update.sh" --dir "$T/old" --migrate-only --no-system 2>&1)"; rc=$?
[[ $rc -eq 0 ]] && [[ "$(grep -v "^#" "$T/etc/allowed_signers")" == "$(grep "^release@" "$REPO/keys/allowed_signers")" ]] && pass "Schlüssel beim ersten Lauf übernommen (Fingerabdruck passt)" || failt "Schlüssel-Bootstrap" "$out"
[[ -x "$FLOPPYOPS_LITE_SBIN" && "$(stat -c %U "$T/old/index.php")" == root && "$(stat -c %U "$T/old/data")" == www-data ]] && pass "Updater installiert, Code an root übergeben" || failt "Migration Layout" "$out"
[[ "$(cat "$T/etc/install-dir")" == "$T/old" ]] && pass "Installationsordner gemerkt" || failt "install-dir"

rm -rf "$T/etc" "$T/sbin"; mkdir -p "$T/etc"
make_install "$T/old2" 1.5.1
printf '%s\n' "release@floppyops-lite namespaces=\"floppyops-lite-release\" $(awk '{print $1" "$2}' "$T/other-key.pub")" > "$T/old2/keys/allowed_signers"
grep -q "$(awk '{print $2}' "$T/other-key.pub")" "$T/old2/keys/allowed_signers" || failt "Testaufbau: fremder Schlüssel nicht eingesetzt"
out="$(bash "$T/old2/update.sh" --dir "$T/old2" --migrate-only --no-system 2>&1)"
# The local key does not match the pinned fingerprint; the HTTPS fallback
# fetches keys/allowed_signers from main, which only matches once this change
# is merged. Either way a wrong key must never be installed.
if [[ -f "$T/etc/allowed_signers" ]] && grep -q "$(awk '{print $2}' "$T/other-key.pub")" "$T/etc/allowed_signers"; then
    failt "fremder Schlüssel beim Bootstrap übernommen" "$out"
else
    pass "Schlüssel mit falschem Fingerabdruck wird nicht übernommen"
fi

rm -rf "$T/etc" "$T/sbin"; mkdir -p "$T/etc"
make_install "$T/old3" 1.5.1
printf '%s\n' "release@floppyops-lite namespaces=\"floppyops-lite-release\" $(awk '{print $1" "$2}' "$T/other-key.pub")" >> "$T/old3/keys/allowed_signers"
out="$(bash "$T/old3/update.sh" --dir "$T/old3" --migrate-only --no-system 2>&1)"
if [[ "$(grep -c '^release@' "$T/etc/allowed_signers")" == 1 ]] && ! grep -q "$(awk '{print $2}' "$T/other-key.pub")" "$T/etc/allowed_signers"; then
    pass "zusätzlicher Schlüssel in der Datei wird nicht übernommen"
else
    failt "zusätzlicher Schlüssel beim Bootstrap" "$out"
fi

echo "Weitergabe an den root-Updater"
mkdir -p "$T/sbin"; printf '#!/bin/bash\necho "STUB-REACHED $*"\n' > "$FLOPPYOPS_LITE_SBIN"; chmod 755 "$FLOPPYOPS_LITE_SBIN"
cp "$REPO/keys/allowed_signers" "$T/etc/allowed_signers"
out="$(bash "$T/old/update.sh" --cron 2>&1)"
[[ "$out" == *"STUB-REACHED --cron"* ]] && pass "update.sh im Installationsordner ruft den root-Updater auf" || failt "Weitergabe" "$out"
rm -f "$FLOPPYOPS_LITE_SBIN"

echo "Release-Werkzeug"
if out="$(bash "$REPO/tools/release.sh" sign-dir "$T/r151" "$RELEASE_KEY" 2>&1)" && bash "$REPO/update.sh" --verify "$T/r151" >/dev/null 2>&1; then
    pass "tools/release.sh sign-dir erzeugt prüfbare Signatur"
else
    failt "release.sh" "$out"
fi

if [[ "${NETWORK:-0}" == "1" ]]; then
    echo "GitHub (alte, unsignierte Tags)"
    rm -rf "$T/state"
    make_install "$T/net" 1.0.0
    mkdir -p "$T/sbin"; cp "$REPO/update.sh" "$FLOPPYOPS_LITE_SBIN"; chmod 755 "$FLOPPYOPS_LITE_SBIN"
    before="$(cd "$T/net" && find . -type f -exec sha256sum {} + | sort | sha256sum)"
    out="$(bash "$FLOPPYOPS_LITE_SBIN" --cron --dir "$T/net" --no-system 2>&1)"; rc=$?
    after="$(cd "$T/net" && find . -type f -exec sha256sum {} + | sort | sha256sum)"
    [[ $rc -ne 0 && "$out" == *"MANIFEST fehlt"* && "$before" == "$after" ]] && pass "unsignierte GitHub-Tags werden abgelehnt, Installation unverändert" || failt "GitHub-Weg" "$out"
fi

# Panel vHost parser without a real nginx (stub nginx -t = ok): both brace
# styles get the deny include, an unrecognised block is reported, not hidden.
echo "nginx: vHost-Erkennung"
NV="$T/nginx-vh"; mkdir -p "$NV/sites-available"
printf '#!/bin/bash\nexit 0\n' > "$NV/nginx-ok"; chmod 755 "$NV/nginx-ok"
printf 'server {\n    listen 8443 ssl;\n    root %s;\n}\n' "$T/inst" > "$NV/sites-available/a-same-line"
printf 'server\n{\n    listen 8443 ssl;\n    root %s;\n}\n' "$T/inst" > "$NV/sites-available/b-next-line"
printf 'server # comment\n\n  {\n    listen 80;\n    root %s;\n}\n' "$T/inst" > "$NV/sites-available/c-comment"
out="$(FLOPPYOPS_LITE_NGINX_DIR="$NV" FLOPPYOPS_LITE_NGINX_BIN="$NV/nginx-ok" upd --dir "$T/inst" --nginx-harden 2>&1)"
ndeny=0; for f in a-same-line b-next-line c-comment; do grep -q 'floppyops-lite-deny.conf' "$NV/sites-available/$f" && ndeny=$((ndeny+1)); done
[[ $ndeny -eq 3 && "$out" == *"Interne Pfade gesperrt"* ]] && pass "Deny-Include bei beiden Klammerstilen gesetzt" || failt "Klammerstil" "$ndeny $out"
printf 'map $x $y { default 0; }\nupstream u { server 127.0.0.1:1; }\nserver_names_hash_bucket_size 64;\n' > "$NV/sites-available/d-weird"
printf '  root %s;\n' "$T/inst" >> "$NV/sites-available/d-weird"
out="$(FLOPPYOPS_LITE_NGINX_DIR="$NV" FLOPPYOPS_LITE_NGINX_BIN="$NV/nginx-ok" upd --dir "$T/inst" --nginx-harden 2>&1)"
[[ "$out" == *"NICHT gesperrt"*"d-weird"* && "$out" != *"Interne Pfade gesperrt"* ]] && pass "Nicht erkannter server-Block wird gemeldet" || failt "stille Lücke" "$out"
rm -rf "$NV"

if [[ -n "${NGINX_TEST_BIN:-}" ]]; then
    echo "nginx: Sperre und HTTPS-Weiterleitung"
    N="$T/nginx"; mkdir -p "$N/sites-available" "$N/logs" "$N/tmp" "$N/www"
    W="$T/inst"
    openssl req -x509 -newkey rsa:2048 -nodes -keyout "$N/k.pem" -out "$N/c.pem" -days 1 -subj /CN=test >/dev/null 2>&1
    cat > "$N/sites-available/server-admin" <<EOF
server {
    listen 127.0.0.1:18080;
    server_name _;
    root $W;
    index index.php;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ { return 200 "PHP\n"; }
}
EOF
    # Brace on its own line: the parser must still find this server block.
    cat > "$N/sites-available/server-admin-ssl" <<EOF
server
{
    listen 127.0.0.1:18443 ssl;
    server_name _;
    root $W;
    ssl_certificate $N/c.pem;
    ssl_certificate_key $N/k.pem;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ { return 200 "PHP\n"; }
}
EOF
    cat > "$N/sites-available/customer" <<EOF
server { listen 127.0.0.1:18081; root /var/www/other; location / { return 200 "customer\n"; } }
EOF
    cat > "$N/nginx.conf" <<EOF
pid $N/nginx.pid; error_log $N/logs/err.log; daemon on;
events {}
http { access_log off; client_body_temp_path $N/tmp; proxy_temp_path $N/tmp; fastcgi_temp_path $N/tmp; uwsgi_temp_path $N/tmp; scgi_temp_path $N/tmp;
  include $N/sites-available/*; }
EOF
    printf '#!/bin/bash\nexec %q -c %q -p %q "$@"\n' "$NGINX_TEST_BIN" "$N/nginx.conf" "$N" > "$N/nginx-wrap"; chmod 755 "$N/nginx-wrap"
    # 8443 is the panel's TLS port in setup.sh; the test uses 18443, so map it.
    export FLOPPYOPS_LITE_NGINX_DIR="$N" FLOPPYOPS_LITE_NGINX_BIN="$N/nginx-wrap"
    cp "$N/sites-available/customer" "$N/customer.before"
    out="$(upd --dir "$W" --nginx-harden)"
    grep -q 'floppyops-lite-https-redirect.conf' "$N/sites-available/server-admin" && pass "Port-80-Block bekommt die Weiterleitung" || failt "Weiterleitung fehlt" "$out"
    ! grep -q 'https-redirect' "$N/sites-available/server-admin-ssl" && pass "TLS-Block bleibt ohne Weiterleitung" || failt "TLS-Block verändert"
    cmp -s "$N/customer.before" "$N/sites-available/customer" && pass "Kunden-vHost unverändert" || failt "Kunden-vHost verändert"
    grep -q 'https://$host:18443$request_uri' "$N/snippets/floppyops-lite-https-redirect.conf" && pass "Ziel ist der Panel-TLS-Port" || failt "Ziel-Port" "$(cat "$N/snippets/floppyops-lite-https-redirect.conf")"
    out2="$(upd --dir "$W" --nginx-harden)"
    [[ "$(grep -c 'floppyops-lite-https-redirect.conf' "$N/sites-available/server-admin")" == 1 && "$(grep -c 'floppyops-lite-deny.conf' "$N/sites-available/server-admin")" == 1 ]] && pass "zweiter Lauf ändert nichts doppelt" || failt "nicht idempotent"
    "$N/nginx-wrap" >/dev/null 2>&1; sleep 0.5
    code() { curl -sk -o /dev/null -w '%{http_code} %{redirect_url}' "$@"; }
    r="$(code http://127.0.0.1:18080/)"; [[ "$r" == "301 https://127.0.0.1:18443/" ]] && pass "HTTP -> 301 auf HTTPS" || failt "Redirect" "$r"
    r="$(code -H 'X-Forwarded-Proto: https' http://127.0.0.1:18080/)"; [[ "$r" == 200* ]] && pass "hinter Proxy mit HTTPS keine Schleife" || failt "X-Forwarded-Proto" "$r"
    r="$(code http://127.0.0.1:18080/.well-known/acme-challenge/abc)"; [[ "$r" != 301* ]] && pass "ACME-Challenge wird nicht umgeleitet" || failt "ACME" "$r"
    r="$(code https://127.0.0.1:18443/)"; [[ "$r" == 200* ]] && pass "HTTPS liefert das Panel" || failt "HTTPS" "$r"
    for p in /data/firewall-templates.json /helpers/sudoers-rules.sh /update.sh /MANIFEST /keys/allowed_signers /tools/release.sh /tests/update-signing.test.sh /config.php; do
        r="$(code "https://127.0.0.1:18443$p")"; [[ "$r" == 404* ]] && pass "gesperrt: $p" || failt "nicht gesperrt: $p" "$r"
    done
    r="$(code https://127.0.0.1:18443/js/core.js)"; [[ "$r" == 200* ]] && pass "js/ bleibt erreichbar" || failt "js/" "$r"
    touch "$T/etc/no-https-redirect"
    upd --dir "$W" --nginx-harden >/dev/null
    ! grep -q 'https-redirect' "$N/sites-available/server-admin" && grep -q 'floppyops-lite-deny.conf' "$N/sites-available/server-admin" && pass "Abschalten per no-https-redirect entfernt nur die Weiterleitung" || failt "Opt-out"
    kill "$(cat "$N/nginx.pid")" 2>/dev/null
fi

echo
echo "Ergebnis: $PASS bestanden, $FAIL fehlgeschlagen"
[[ $FAIL -eq 0 ]]
