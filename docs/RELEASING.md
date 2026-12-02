# Release signieren / Signing a release

Installationen ab v1.5.1 installieren nur Releases, deren `MANIFEST` mit dem
Release-Schlüssel signiert ist. Ohne Signatur gibt es kein Update. Ein Merge
nach `main` allein ändert auf keinem Host etwas.

Installations from v1.5.1 on only install releases whose `MANIFEST` is signed
with the release key. A merge to `main` alone changes nothing on any host.
English summary at the end.

## Was signiert wird

- `MANIFEST`: Formatzeile, `version X.Y.Z` und für jede Datei des Releases
  `sha256 <hash> <pfad>`. Erfasst sind alle Dateien, die `git archive` und
  damit das Tag-Archiv von GitHub enthalten. Nur `MANIFEST` und `MANIFEST.sig`
  selbst fehlen.
- `MANIFEST.sig`: SSH-Signatur über `MANIFEST`, erzeugt mit
  `ssh-keygen -Y sign -n floppyops-lite-release`.
- Öffentlicher Schlüssel: `keys/allowed_signers`, Principal
  `release@floppyops-lite`. Auf den Hosts liegt er unter
  `/etc/floppyops-lite/allowed_signers`.

Der Host prüft, ob die Signatur gültig ist und ob die Dateiliste exakt
stimmt. Er prüft jede Prüfsumme und lehnt Symlinks und `..`-Pfade ab.
MANIFEST-Version, Tag und `APP_VERSION` in `index.php` müssen
übereinstimmen, und die Version muss neuer sein als die installierte.

## Ablauf für einen Release

Voraussetzung: OpenSSH 8.1 oder neuer und der private Release-Schlüssel,
standardmäßig unter `~/.ssh/floppyops-lite-release`. Ein anderer Pfad wird als
Argument übergeben.

1. Änderungen auf einem Branch fertigstellen: `APP_VERSION` in `index.php`
   anheben, `CHANGELOG.md`, `RELEASE_NOTES.md` und `README.md` aktualisieren,
   alles committen.
2. Signieren (der Arbeitsbaum muss sauber sein):

   ```bash
   tools/release.sh sign                      # oder: tools/release.sh sign /pfad/zum/schluessel
   git add MANIFEST MANIFEST.sig
   git commit -m "release: signed manifest vX.Y.Z"
   tools/release.sh verify                    # muss "OK: signierter Release vX.Y.Z" melden
   ```

   Nach dem Signieren nichts mehr ändern. Jede spätere Änderung, auch an der
   Doku, macht das MANIFEST ungültig. Dann muss neu signiert werden.
3. Branch pushen und Pull Request öffnen. Beim Merge darf sich der Dateibaum
   nicht ändern. Das klappt mit Fast-Forward, Rebase oder Squash, solange
   `main` keine anderen neuen Commits hat. Ist `main` weitergelaufen, erst
   rebasen und dann Schritt 2 wiederholen.
4. Nach dem Merge den gemergten Stand prüfen und taggen:

   ```bash
   git fetch origin
   tools/release.sh verify origin/main        # OK: signierter Release vX.Y.Z
   git tag vX.Y.Z origin/main
   git push origin vX.Y.Z
   ```

   Erst mit dem Tag sehen die Hosts den Release. Das Panel zeigt ihn nach
   höchstens 10 Minuten als verfügbar, das Auto-Update installiert ihn beim
   nächsten Lauf.

Ein Tag ohne gültiges MANIFEST wird von den Hosts abgelehnt. Im Updates-Tab
steht dann „Update abgelehnt“ mit dem Grund. Ein falscher Tag lässt sich
löschen und richtig neu setzen.

## Release-Schlüssel

- Der private Schlüssel gehört auf einen Rechner, auf dem kein GitHub-Token
  liegt. Am besten auf einen Hardware-Schlüssel (`ssh-keygen -t ed25519-sk`)
  oder zumindest mit Passphrase. Wer Schreibrechte auf GitHub hat, soll damit
  allein keinen Release erzeugen können.
- Ein neuer Schlüssel wird so eingeführt:
  1. Neuen Schlüssel erzeugen:
     `ssh-keygen -t ed25519 -f ~/.ssh/floppyops-lite-release-neu -C floppyops-lite-release`.
  2. In `keys/allowed_signers` die Zeile mit dem neuen öffentlichen Schlüssel
     eintragen (Format wie die bestehende Zeile). Wer eine Übergangszeit will,
     lässt die alte Zeile vorerst stehen.
  3. In `update.sh` `RELEASE_KEY_FPR` auf den Fingerabdruck des neuen
     Schlüssels setzen (`ssh-keygen -lf neu.pub`). Der Wert wird nur bei neuen
     Installationen gebraucht, die noch keinen Schlüssel haben.
  4. Diesen Release noch mit dem **alten** Schlüssel signieren. Die Hosts
     prüfen ihn mit dem alten Schlüssel und übernehmen danach
     `keys/allowed_signers` aus dem Release.
  5. Ab dem nächsten Release mit dem neuen Schlüssel signieren.
- Ist der private Schlüssel verloren oder kompromittiert, hilft kein Release
  mehr. Auf jedem Host muss root dann `/etc/floppyops-lite/allowed_signers` von
  Hand ersetzen.

## Hosts ohne GitHub-Zugang

Den Release-Baum auf den Host bringen, als root in ein eigenes Verzeichnis
auspacken und installieren:

```bash
# im Repo: Archiv erzeugen und auf den Host kopieren
git archive -o floppyops-lite-vX.Y.Z.tar vX.Y.Z
# auf dem Host als root
rel="$(mktemp -d)"
tar -x -C "$rel" -f floppyops-lite-vX.Y.Z.tar
floppyops-lite-update --from "$rel"
```

Der Updater kopiert die Quelle zuerst in ein privates Verzeichnis und prüft
und installiert nur von dort. Die Signaturprüfung gilt genauso.

## Prüfen ohne Installation

```bash
tools/release.sh verify vX.Y.Z          # im Repo
floppyops-lite-update --verify DIR      # auf einem Host, ändert nichts
```

## English summary

1. Bump `APP_VERSION`, update the changelog and notes, commit.
2. `tools/release.sh sign [KEY]`, commit `MANIFEST` and `MANIFEST.sig`,
   `tools/release.sh verify`. Change nothing after signing.
3. Open a PR. The merge must not change the tree. If `main` moved, rebase
   and sign again.
4. `tools/release.sh verify origin/main`, then
   `git tag vX.Y.Z origin/main && git push origin vX.Y.Z`. Hosts only see a
   release once the tag exists.

Key rotation: put the new public key in `keys/allowed_signers`, set
`RELEASE_KEY_FPR` in `update.sh` to its fingerprint, and sign that release
with the old key. Sign later releases with the new key. If the private key is
lost, every host needs `/etc/floppyops-lite/allowed_signers` replaced by hand.
