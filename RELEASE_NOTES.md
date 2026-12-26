# Release Notes: FloppyOps Lite

Benutzerfreundliche Release-Hinweise pro Version. Die vollständige, technische
Änderungshistorie steht in [CHANGELOG.md](CHANGELOG.md).

User-facing release notes per version. The complete technical change history is
in [CHANGELOG.md](CHANGELOG.md).

---

## Upgrade / Update

### DE — Deutsch

**Normales Update (ab v1.5.1, nur signierte Releases):**

    sudo floppyops-lite-update

**Umstieg von v1.5.0 oder älter auf signierte Updates:** nach dem ersten Update
einmal `sudo bash /var/www/server-admin/update.sh` (oder den nächsten
Auto-Update-Lauf abwarten). Details im README unter „Aktualisieren“.

**Update von v1.2.1 bis v1.5.0 (alter Weg):**

    cd /var/www/server-admin && ./update.sh

**Wichtig beim Sprung von einer Version VOR v1.3.1:** Das laufende Update wird
noch von der *alten* `update.sh` gesteuert, die sudoers-Regeln nur ergänzt
(nicht neu erzeugt). Damit das gehärtete Regelwerk vollständig greift (alte
Catch-all-Regeln entfernen, neue scoped Rules wie `wg set *` setzen), nach dem
ersten Update **einmalig** zusätzlich ausführen:

    cd /var/www/server-admin && ./update.sh      # zweiter Lauf, jetzt neue update.sh
    # ODER gleichwertig:
    sudo ./setup.sh

Ab v1.3.1 aufwärts genügt **ein** `update.sh`-Lauf: die Datei
`/etc/sudoers.d/server-admin` wird vollständig neu generiert und validiert.

**Sehr alte Installationen (v1.1.x / v1.2.0):** Diese Versionen haben noch kein
`update.sh`. Einmal `sudo ./setup.sh` ausführen; danach funktioniert `update.sh`
dauerhaft.

### EN — English

**Normal update (v1.5.1 and newer, signed releases only):**

    sudo floppyops-lite-update

**Switching from v1.5.0 or older to signed updates:** after the first update,
run `sudo bash /var/www/server-admin/update.sh` once (or wait for the next
auto-update). Details in the README under "Updating".

**Updating v1.2.1 to v1.5.0 (old way):**

    cd /var/www/server-admin && ./update.sh

**Important when jumping from a version BEFORE v1.3.1:** that update run is still
driven by the *old* `update.sh`, which only appends sudoers rules (it does not
regenerate them). For the hardened ruleset to fully apply (remove old catch-alls,
add the new scoped rules such as `wg set *`), run once more after the first
update:

    cd /var/www/server-admin && ./update.sh      # second run, now the new update.sh
    # OR equivalently:
    sudo ./setup.sh

From v1.3.1 onward, a **single** `update.sh` run is enough: it fully regenerates
and validates `/etc/sudoers.d/server-admin`.

**Very old installs (v1.1.x / v1.2.0):** these predate `update.sh`. Run
`sudo ./setup.sh` once; `update.sh` works from then on.

---

## v1.6.1 (2026-12-26)

### DE: Deutsch

**Fehlerbehebungen aus einem vollständigen Audit, dazu der zweite Faktor bei der Anmeldung.**

- **Anmeldung mit zweitem Faktor:** Hat dein Konto in PVE einen zweiten Faktor, fragt das Panel ihn jetzt ab, auch beim Linux-Login. Ohne Faktor bleibt alles wie bisher. Verlorenen Faktor auf dem Host entfernen: `pveum user tfa delete <Benutzer>`.
- **Firewall einschalten** sperrt nichts mehr aus Versehen: Alle heute genutzten Ports werden vorher freigegeben, der Dialog zeigt die Liste.
- **Panel „Schließen“** benutzt deine eigene Adressliste und lehnt ab, wenn deine Adresse darin fehlt.
- **Systemupdates** laufen sauber zu Ende, auch wenn dabei PHP neu gestartet wird.
- **ZFS:** Rollback nur bei gestopptem Gast. Klone bekommen eigene Netzwerkadressen und teilen nie eine Platte mit dem Original.
- **nginx und WireGuard:** Bearbeiten lässt eigene Einstellungen stehen oder fragt vorher.
- Fehlgeschlagene Aktionen melden keinen Erfolg mehr, und das Panel reagiert deutlich schneller.

**Update:** das normale Update genügt.

### EN: English

**Fixes from a full audit.**

- **Login with a second factor:** if your account has a second factor in PVE, the panel now asks for it, also for the Linux login. Without one nothing changes. Remove a lost factor on the host: `pveum user tfa delete <user>`.
- **Enabling the firewall** no longer cuts anything off by accident: all ports in use are opened first, the dialog shows the list.
- **"Close" for the panel** uses your own address list and refuses if your address is missing.
- **System updates** finish cleanly even if they restart PHP.
- **ZFS:** rollback only while the guest is stopped. Clones get their own network addresses and never share a disk with the original.
- **nginx and WireGuard:** editing keeps your own settings or asks first.
- Failed actions no longer report success, and the panel responds much faster.

**Update:** the normal update is enough.

---

## v1.6.0 (2026-12-17)

### DE: Deutsch

**Ein Root-Helper statt vieler sudo-Regeln.**

**Geändert**
- Alles, was das Panel als root ausführt, läuft über ein einziges Programm: `/usr/local/libexec/floppyops-lite/root-helper`. Es prüft jedes Argument, baut Dateipfade selbst und kontrolliert Inhalte wie nginx-vHosts und WireGuard-Configs ein zweites Mal.
- Die sudoers-Datei enthält nur noch drei Regeln: den Root-Helper, den Updater und den PAM-Login.
- Die nginx-Verzeichnisse `sites-available` und `sites-enabled` gehören wieder root.
- Bedienung und Anzeige im Panel bleiben gleich. Einzelne Sonderfälle, die bisher durchgingen, lehnt das Panel jetzt mit einer Meldung ab, etwa das Klonen eines Gasts mit Hookscript.
- Das Update über den Button läuft im Hintergrund weiter, das Panel zeigt das Ergebnis, sobald es da ist.

**Update**
- Ab v1.5.1 genügt das normale Update. Der Helper wird dabei mit installiert.
- Ab v1.5.0 installiert das automatische Update (Cron) den Helper ebenfalls. Wurde über den Button aktualisiert, schließt ein einmaliger Aufruf von `update.sh` als root das Update ab; das Panel weist bis dahin darauf hin.

### EN: English

**One root helper instead of many sudo rules.**

**Changed**
- Everything the panel runs as root goes through one program: `/usr/local/libexec/floppyops-lite/root-helper`. It checks every argument, builds file paths itself and checks content such as nginx vhosts and WireGuard configs a second time.
- The sudoers file holds three rules: the root helper, the updater and the PAM login.
- The nginx directories `sites-available` and `sites-enabled` belong to root again.
- The panel looks and works the same. A few edge cases that used to go through are now refused with a message, for example cloning a guest that uses a hookscript.
- An update started with the button keeps running in the background; the panel shows the result when it is there.

**Update**
- From v1.5.1 the normal update is enough. It installs the helper as well.
- From v1.5.0 the automatic update (cron) installs the helper too. After an update through the button, one run of `update.sh` as root finishes it; until then the panel says so.

---

## v1.5.1 (2026-12-02)

### DE: Deutsch

**Signierte Updates.**

**Geändert**
- Das Panel installiert nur noch signierte Releases. Vor jedem Update prüft es die Signatur und jede Datei. Schlägt die Prüfung fehl, wird nichts installiert, und im Updates-Tab steht der Grund.
- Der Updater liegt jetzt unter `/usr/local/sbin/floppyops-lite-update` und gehört root, genauso wie das Code-Verzeichnis. Nur `data/` bleibt für den Webserver beschreibbar.
- Das Panel leitet HTTP auf HTTPS um. Die Umleitung steht nur in seinem eigenen nginx-vHost.
- Der Updates-Tab zeigt, wann das letzte Update lief und mit welchem Ergebnis.

**Umstieg**
- Von v1.5.0 oder älter: Das erste Update installiert noch über den alten Weg. Der nächste Lauf richtet die signierten Updates einmalig ein. Er kommt mit dem nächsten Auto-Update oder über den Update-Button. Sofort geht es mit `sudo bash /var/www/server-admin/update.sh`. Danach steht im Updates-Tab „Signierte Releases“.

### EN: English

**Signed updates.**

**Changed**
- The panel only installs signed releases. Before each update it checks the signature and every file. If a check fails, nothing is installed and the Updates tab shows why.
- The updater now lives in `/usr/local/sbin/floppyops-lite-update`. It belongs to root, and so does the code directory. Only `data/` stays writable for the web server.
- The panel redirects HTTP to HTTPS, only in its own nginx vhost.
- The Updates tab shows when the last update ran and how it went.

**Switching over**
- From v1.5.0 or older: the first update still installs the old way. The next run sets up signed updates once. It comes with the next auto-update, or you can start it with the update button. To do it right away, run `sudo bash /var/www/server-admin/update.sh`. Afterwards the Updates tab shows "Signed releases".

---

## v1.5.0 (2026-12-01)

### DE: Deutsch

**Sicherheits-Fixes und eine ruhigere Oberfläche.**

**Neu**
- Befehlspalette mit `Strg+K` (Mac: `Cmd+K`) oder über die Suche oben: springt in jeden Bereich und startet häufige Aktionen.
- Meldungen erscheinen gestapelt unten rechts und verschwinden von selbst.
- Auf dem Handy öffnen Dialoge als Bottom-Sheet, und alle Bereiche sind über die Tab-Leiste erreichbar.

**Geändert**
- Ruhigeres dunkles Design mit einer Akzentfarbe, Systemschriften, mindestens 12px Schriftgröße und ausreichendem Kontrast. Status wird immer auch als Text oder Symbol angezeigt.
- Login: nach 5 Fehlversuchen von einer IP wartet das Panel, zuerst 30 Sekunden, bei weiteren Fehlversuchen bis zu 15 Minuten. Sitzungen laufen nach 12 Stunden bzw. 2 Stunden ohne Aktivität ab.

**Behoben**
- Mehrere Wege, über gespeicherte Konfigurationen (WireGuard, Container-Klon, nginx-Editor, Netzwerk-Interfaces) Befehle als root einzuschleusen, sind geschlossen.
- nginx liefert interne Dateien des Installationsordners nicht mehr aus. `update.sh` ergänzt die Sperre in bestehenden Installationen und prüft vorher mit `nginx -t`.
- Der FloppyOps-Knopf in der PVE-Oberfläche hängt kein PVE-Ticket mehr an die Adresse.
- Chart.js wird mitgeliefert statt von einem CDN geladen.

### EN: English

**Security fixes and a calmer interface.**

**New**
- Command palette on `Ctrl+K` (Mac: `Cmd+K`) or the search button in the top bar: jump to any section and start common actions.
- Toasts stack in the bottom right and close on their own.
- On phones, dialogs open as bottom sheets and every section can be reached from the tab bar.

**Changed**
- Calmer dark theme with one accent colour, system fonts, text of at least 12px and enough contrast. Status is always shown as text or an icon as well.
- Login: after 5 failed attempts from one IP the panel waits, 30 seconds at first and up to 15 minutes after more failures. Sessions expire after 12 hours, or after 2 hours without activity.

**Fixed**
- Several ways to slip root commands into saved configurations (WireGuard, container clone, nginx editor, network interfaces) are closed.
- nginx no longer serves internal files from the install directory. `update.sh` adds the block to existing installs and checks it with `nginx -t` first.
- The FloppyOps button in the PVE web UI no longer appends a PVE ticket to the URL.
- Chart.js is bundled instead of loaded from a CDN.

---

## v1.4.0 (2026-06-14)

### DE — Deutsch

**Alias-Domains, Cloudflare-DNS-Zertifikate und ein rundum gehärteter SSL-Teil.**

**Neu**
- **Alias-Domains (301-Weiterleitung).** Im Reverse-Proxy kannst du jetzt Alias-Domains
  (z.B. `www.example.com`, `example.net`) angeben, die dauerhaft auf die Hauptdomain
  umleiten. Die Aliase kommen ins Zertifikat — auch `https://alias` leitet ohne Warnung
  um. In der Übersicht erscheinen sie als `↳ alias → 301`.
- **SSL-Validierung pro Site umstellbar.** Im Hinzufügen-/Bearbeiten-Dialog wählst du
  `nginx` (HTTP-01) oder `Cloudflare DNS` (DNS-01). DNS-01 funktioniert auch für Domains
  hinter dem Cloudflare-Proxy (orange Wolke) und für Wildcards — dafür einen Cloudflare-
  API-Token eintragen (wird pro Domain, nur für root lesbar, gespeichert). Methode jederzeit
  wechselbar.

**Behoben**
- Das Renewal scheiterte mit „sudo: a password is required" (falscher certbot-Pfad) —
  jetzt behoben. Erfolg wird zuverlässig (Exit-Code + tatsächliche Domain-Abdeckung,
  sprachunabhängig) erkannt; ein Deploy-Hook lädt nginx nach jeder Erneuerung neu, sodass
  auch DNS-Zertifikate sofort ausgeliefert werden. Kein versehentliches Verbrennen des
  Let's-Encrypt-Limits mehr; fehlgeschlagene Ausstellungen fallen sauber auf HTTP zurück
  statt einen unsicheren Zustand zu hinterlassen.

### EN — English

**Alias domains, Cloudflare DNS certificates, and a thoroughly hardened SSL path.**

**New**
- **Alias domains (301 redirect).** Reverse-proxy sites can list alias domains
  (e.g. `www.example.com`, `example.net`) that permanently redirect to the main domain.
  Aliases are included in the certificate, so `https://alias` redirects without a warning;
  they show as `↳ alias → 301` in the overview.
- **SSL validation method per site.** Choose `nginx` (HTTP-01) or `Cloudflare DNS`
  (DNS-01) in the add/edit dialog. DNS-01 works behind the Cloudflare proxy and for
  wildcards — enter a per-domain Cloudflare API token (stored root-only). Switch anytime.

**Fixed**
- Renewal no longer fails with "sudo: a password is required" (absolute certbot path).
  Success is detected reliably (exit code + actual SAN coverage, locale-independent); a
  deploy hook reloads nginx after every renewal so DNS certs are served immediately. No
  more accidental Let's Encrypt rate-limit burn; failed issuance falls back cleanly to
  HTTP instead of an insecure state.

---

## v1.3.1 (2026-05-31)

### DE — Deutsch

**Sicherheits-Audit: alle Befunde behoben und nachgeprüft.** Diese Version
schließt mehrere Wege, über die ein angemeldeter (auch nicht-root-)Benutzer oder
ein per CSRF/XSS missbrauchter Admin-Browser Root-Rechte auf dem Host erlangen
konnte.

**Sicherheit**
- **WireGuard:** Live-Peer-Änderungen (`wg set`) laufen nicht mehr über eine
  Shell, und alle in eine Tunnel-Konfiguration geschriebenen Felder (Schlüssel,
  Adressen, Endpoint, AllowedIPs, PSK, Client-Daten) werden streng geprüft und
  auf Zeilenumbrüche zurückgewiesen. Damit ist kein eingeschleustes
  `PostUp = …` mehr möglich, das `wg-quick` als root ausführt.
- **nginx:** Beim Bearbeiten eines Reverse-Proxy-Eintrags werden `IP`, `Port`
  und `Domains` validiert, bevor sie in die Site-Konfiguration geschrieben
  werden, kein Einschleusen beliebiger nginx-Direktiven (z. B. `alias /;` zum
  Lesen beliebiger Dateien) mehr.
- **Oberfläche (XSS):** Alle von außen beeinflussbaren Serverdaten (Logzeilen,
  gebannte IPs, Peer-/VM-Namen, Zertifikatsfelder, der `Host`-Header …) werden
  vor der Anzeige HTML-escaped. Keine gespeicherten oder DOM-basierten
  Cross-Site-Scripting-Lücken mehr.
- **sudo-Rechte:** Die Root-Freigaben für `www-data` wurden von Sammel-Regeln
  (`cp *`, `chmod *`, `chown *`, `iptables *`, `pvesh *`, `cat /etc/pve/*`) auf
  exakt die Befehle und Pfade eingegrenzt, die das Panel braucht. Ein
  Kompromittieren des Webdienstes führt damit nicht mehr trivial zu Root.
- **Installer/Updater:** Das sudo-Regelwerk hat jetzt eine einzige Quelle
  (`helpers/sudoers-rules.sh`); `setup.sh` und `update.sh` erzeugen dieselbe,
  per `visudo` geprüfte Datei. `update.sh` regeneriert sie vollständig und
  **entfernt** dabei alte, zu breite Regeln auf bestehenden Installationen
  (früher wurden nur Zeilen ergänzt, nie entfernt).

**Verbesserungen**
- **nginx-Site-Erstellung mit Live-Fortschritt:** Jeder Schritt (Konfiguration
  geschrieben, Site aktiviert, `nginx -t`, Reload, SSL/Certbot, Auslieferung
  geprüft) wird einzeln mit Ausgabe angezeigt.
- **Deep-Links per URL-Anker:** `/#network`, `#zfs`, `#system` usw. öffnen direkt
  den passenden Tab und laden dessen Daten.
- **Favicon** wird jetzt aus `/favicon.png` geladen (statt als Inline-Data-URI).
- **JS-Dateien werden anhand des Änderungsdatums versioniert**, sodass Updates
  im Browser sofort greifen.

**Update**

    cd /var/www/server-admin && ./update.sh

Keine manuellen Schritte nötig: `update.sh` schreibt das gehärtete sudoers-Regelwerk mit.

### EN — English

**Security audit: all findings fixed and re-verified.** This release closes
several paths by which a logged-in (including non-root) user, or an admin browser
abused via CSRF/XSS, could gain root on the host.

**Security**
- **WireGuard:** live peer changes (`wg set`) no longer go through a shell, and
  every field written into a tunnel config (keys, addresses, endpoint,
  AllowedIPs, PSK, client data) is strictly validated and rejected if it
  contains line breaks. A smuggled `PostUp = …` that `wg-quick` would run as root
  is no longer possible.
- **nginx:** editing a reverse-proxy entry now validates `ip`, `port` and
  `domains` before they are written into the site config, no more injection of
  arbitrary nginx directives (e.g. `alias /;` for arbitrary file reads).
- **UI (XSS):** all attacker-influenceable server data (log lines, banned IPs,
  peer/VM names, certificate fields, the `Host` header, …) is HTML-escaped before
  rendering. No more stored or DOM-based cross-site scripting.
- **sudo grants:** the root grants for `www-data` were narrowed from catch-all
  rules (`cp *`, `chmod *`, `chown *`, `iptables *`, `pvesh *`, `cat /etc/pve/*`)
  to exactly the commands and paths the panel uses, so compromising the web
  service no longer trivially yields root.
- **Installer/updater:** the sudo ruleset now has a single source
  (`helpers/sudoers-rules.sh`); `setup.sh` and `update.sh` generate the same
  `visudo`-validated file. `update.sh` fully regenerates it and **removes**
  stale, over-broad rules on existing installs (it used to only append, never
  remove).

**Improvements**
- **nginx site creation with live progress:** each stage (config written, site
  enabled, `nginx -t`, reload, SSL/certbot, delivery verified) is shown
  individually with its output.
- **Deep-linking via URL hash:** `/#network`, `#zfs`, `#system`, etc. open the
  right tab and load its data on page load.
- **Favicon** is now served from `/favicon.png` (instead of an inline data URI).
- **JS assets are versioned by file modification time**, so client updates take
  effect immediately.

**Upgrade**

    cd /var/www/server-admin && ./update.sh

No manual steps required: `update.sh` installs the hardened sudoers ruleset.

---

_Ältere Versionen / older versions: see [CHANGELOG.md](CHANGELOG.md)._
