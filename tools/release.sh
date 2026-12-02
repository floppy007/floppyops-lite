#!/bin/bash
#
# FloppyOps Lite: sign and check a release
#
#   tools/release.sh sign [KEY]          write MANIFEST and MANIFEST.sig for the
#                                        committed HEAD tree (default key:
#                                        ~/.ssh/floppyops-lite-release)
#   tools/release.sh verify [REF]        check REF (default HEAD) the way an
#                                        installation does, with keys/allowed_signers
#   tools/release.sh sign-dir DIR [KEY]  sign an exported tree in place (tests)
#
# The MANIFEST lists every file that `git archive` (and so the GitHub tag
# archive) contains, except MANIFEST and MANIFEST.sig. Commit the two files
# without changing anything else, then tag that commit.
#
set -euo pipefail
export LC_ALL=C

NAMESPACE="floppyops-lite-release"
FORMAT="floppyops-lite-manifest 1"
DEFAULT_KEY="$HOME/.ssh/floppyops-lite-release"
REPO_ROOT="$(cd "$(dirname "$(readlink -f "$0")")/.." && pwd)"

tmpdirs=()
cleanup() { local d; for d in "${tmpdirs[@]+"${tmpdirs[@]}"}"; do rm -rf -- "$d"; done; }
trap cleanup EXIT

export_tree() {
    local ref="$1" d
    d="$(mktemp -d)"; tmpdirs+=("$d")
    git -C "$REPO_ROOT" archive --format=tar "$ref" | tar -x -C "$d"
    printf '%s\n' "$d"
}

# Writes $2/MANIFEST and $2/MANIFEST.sig for the files in tree $1.
write_manifest() {
    local tree="$1" out="$2" key="$3" version
    [[ -f "$key" ]] || { echo "Signaturschlüssel fehlt: $key" >&2; return 1; }
    version="$(grep -oP "define\('APP_VERSION',\s*'\K[0-9]+\.[0-9]+\.[0-9]+(?=')" "$tree/index.php" | head -n1)"
    [[ -n "$version" ]] || { echo "APP_VERSION nicht gefunden" >&2; return 1; }
    if [[ -n "$(find "$tree" -mindepth 1 ! -type f ! -type d -print -quit)" ]]; then
        echo "Der Baum enthält Symlinks oder Sonderdateien, das lehnen Installationen ab." >&2
        return 1
    fi
    local list
    list="$(cd "$tree" && find . -type f ! -path ./MANIFEST ! -path ./MANIFEST.sig -printf '%P\n' | sort)"
    if grep -qvE '^[A-Za-z0-9._/@+-]+$' <<<"$list"; then
        echo "Dateiname mit unzulässigen Zeichen: $(grep -vE '^[A-Za-z0-9._/@+-]+$' <<<"$list" | head -n1)" >&2
        return 1
    fi
    {
        echo "$FORMAT"
        echo "version $version"
        while IFS= read -r f; do
            printf 'sha256 %s %s\n' "$(cd "$tree" && sha256sum -- "$f" | cut -d' ' -f1)" "$f"
        done <<<"$list"
    } > "$out/MANIFEST"
    rm -f "$out/MANIFEST.sig"
    ssh-keygen -Y sign -q -f "$key" -n "$NAMESPACE" "$out/MANIFEST"
    echo "MANIFEST für v$version signiert ($(grep -c '^sha256 ' "$out/MANIFEST") Dateien)."
}

cmd_sign() {
    local key="${1:-$DEFAULT_KEY}" tree
    cd "$REPO_ROOT"
    if [[ -n "$(git status --porcelain -- . ':!MANIFEST' ':!MANIFEST.sig')" ]]; then
        echo "Arbeitsverzeichnis hat nicht committete Änderungen. Erst committen, dann signieren." >&2
        exit 1
    fi
    tree="$(export_tree HEAD)"
    rm -f "$tree/MANIFEST" "$tree/MANIFEST.sig"
    write_manifest "$tree" "$REPO_ROOT" "$key"
    echo "Weiter: git add MANIFEST MANIFEST.sig && git commit -m \"release: signed manifest\""
}

cmd_sign_dir() {
    local dir="$1" key="${2:-$DEFAULT_KEY}"
    write_manifest "$dir" "$dir" "$key"
}

cmd_verify() {
    local ref="${1:-HEAD}" tree etc
    tree="$(export_tree "$ref")"
    etc="$(mktemp -d)"; tmpdirs+=("$etc")
    cp "$REPO_ROOT/keys/allowed_signers" "$etc/allowed_signers"
    # Use the checked-out updater, never code from the ref being checked.
    FLOPPYOPS_LITE_ETC_DIR="$etc" bash "$REPO_ROOT/update.sh" --verify "$tree"
}

case "${1:-}" in
    sign)     shift; cmd_sign "$@" ;;
    sign-dir) shift; cmd_sign_dir "$@" ;;
    verify)   shift; cmd_verify "$@" ;;
    *)        sed -n '2,15p' "$0"; exit 2 ;;
esac
