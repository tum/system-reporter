# tum/system-reporter

Laravel-Paket, mit dem eine Anwendung ihren **System- und Patchstand** selbst an
das IT-Inventar des TUM IT-Portals meldet (`/systems`). Gedacht für Umgebungen
ohne Agent und ohne CI, insbesondere **Shared Webhosting**.

Für **Server ohne Laravel-Anwendung** liegt ein Shell-Skript bei
([`bin/tum-system-report`](#server)), das denselben Heartbeat ohne PHP schickt.

Das Paket meldet nur Fakten. Bewertet wird zentral im Portal (Meldestatus,
Support-Ende, bekannte Schwachstellen in den Paketen). Zuständigkeiten pflegt der Lehrstuhl
im Portal, nicht in der App.

## Was gemeldet wird

Einmal täglich ein Heartbeat im Format `tum.system-report/v2`:

| Bereich | Inhalt |
|---|---|
| `reporter` | Paketversion, Kontext (`cli`), Fähigkeiten |
| `instance` | Hostname, `APP_ENV`, `APP_URL` |
| `app` | Name, Version (`APP_VERSION` oder Commit aus `.git`), Laravel-Version, Fingerprint von `vendor/composer/installed.json` und `package-lock.json`, offene Migrationen |
| `runtime` | PHP-Version, SAPI und Extensions; Datenbank (Produkt + Version, MariaDB normalisiert); OpenSSL, cURL, ICU; `web_php`: PHP-Version im Web-Kontext |
| `os` | `/etc/os-release`, Patchstand der Distribution (`point_release`: Debian aus `/etc/debian_version`, Ubuntu aus `VERSION`, z. B. `13.8`, `24.04.3`), Kernel, Uptime; `patch`: ausstehende Updates und Sicherheitsupdates (`apt-get -s dist-upgrade`, zählt auch neue Kernel-Pakete), Neustart nötig (`null` = unbekannt, wenn das System keinen update-notifier hat), letztes Update |
| `signals` | `debug`, `https`, `secure_cookie`; aus dem Web-Kontext zusätzlich `display_errors`, `expose_php` (Werte aus der php.ini) |
| `packages` | installierte Produktionspakete, nur Name und Version: `composer` aus `vendor/composer/installed.json` (ohne dev), `npm` aus `package-lock.json` (ohne dev). Das Portal gleicht sie mit [OSV](https://osv.dev) ab |
| `collect_errors` | was nicht auslesbar war, z. B. `os.patch: exec disabled` |

Nicht gemeldet werden Secrets, Umgebungsvariablen oder personenbezogene Daten
(ein Test prüft das). Das Portal erkennt das System am Token. Der Payload
enthält deshalb keine System-ID.

**Warum `web_php`?** Der Cron läuft mit der PHP-CLI. Auf Shared Hosting ist das
oft eine andere Version als im Web (PHP-FPM). Eine kleine Middleware in der
`web`-Gruppe schreibt deshalb einmal am Tag
`storage/framework/system-reporter-web.json`. Pro Request kostet das nur ein
`stat()`.

## Installation

Das Paket liegt nicht auf Packagist. In der `composer.json` der App eintragen:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/tum/system-reporter.git" }
]
```

```bash
composer require tum/system-reporter:^2.0
```

Das Repo ist öffentlich, Composer braucht also keine Zugangsdaten.

Dann im Portal unter **IT-Systeme → System → Melde-Tokens** ein Token erzeugen
und in die `.env` der App eintragen:

```dotenv
SYSTEM_REPORTER_ENABLED=true
SYSTEM_REPORTER_TOKEN=itps_…
# optional:
SYSTEM_REPORTER_URL=https://portal.it.tum.de/interface/systems/report
APP_VERSION=          # z. B. vom Deploy gesetzt; leer: Commit aus .git
SYSTEM_REPORTER_TIME= # feste Uhrzeit "HH:MM"; leer: stabile Minute 03:00–05:59
```

Voraussetzung ist der übliche Cron für den Laravel-Scheduler:

```
* * * * * cd /pfad/zur/app && php artisan schedule:run >> /dev/null 2>&1
```

## Testen

```bash
php artisan system-reporter:report --dry-run   # Payload anzeigen, nichts senden
php artisan system-reporter:report             # jetzt melden
```

`SYSTEM_REPORTER_URL` muss `https://` sein (`http://` nur für localhost);
Redirects werden nicht verfolgt.

Bei Fehlern meldet der Befehl den HTTP-Status und die Antwort des Portals,
z. B. `HTTP 401: unauthorized` (Token falsch oder gesperrt) oder
`HTTP 422: {"os.patch.pending":[…]}`, und endet mit Exit-Code 1. Wiederholt
werden nur Verbindungsfehler und 5xx.

## Konfiguration

`php artisan vendor:publish --tag=system-reporter-config` legt
`config/system-reporter.php` an. Schalter:

| Variable | Default | |
|---|---|---|
| `SYSTEM_REPORTER_ENABLED` | `false` | Meldung und Zeitplan an/aus |
| `SYSTEM_REPORTER_SCHEDULE` | `true` | im Scheduler registrieren |
| `SYSTEM_REPORTER_RECORD_WEB_RUNTIME` | `true` | Middleware für `web_php` |
| `SYSTEM_REPORTER_OS_PATCH` | `true` | `apt-get -s dist-upgrade` ausführen |
| `SYSTEM_REPORTER_PACKAGES` | `true` | Paketliste (Composer, npm) mitsenden |

## Server

Für Server ohne Laravel-Anwendung (Datenbank-, Mail-, Reverse-Proxy-Server
usw.) meldet `bin/tum-system-report` Betriebssystem und Patchstand. Es braucht
nur `bash` und `curl`, keine Root-Rechte und kein PHP. Unterstützt werden
`apt` (Debian, Ubuntu) und `dnf` (RHEL, Rocky, Alma, Fedora).

```bash
# Version festlegen, Skript holen und prüfen
curl -fsSLo /usr/local/bin/tum-system-report \
  https://raw.githubusercontent.com/tum/system-reporter/v2.6.0/bin/tum-system-report
chmod 755 /usr/local/bin/tum-system-report
tum-system-report --dry-run        # zeigt den Payload, sendet nichts

# Token aus dem Portal (IT-Systeme → System → Melde-Tokens)
install -m 600 /dev/null /etc/tum-system-report.conf
echo 'TOKEN=itps_…' > /etc/tum-system-report.conf

# täglich melden, gestreut über eine Stunde
echo '0 4 * * * root /usr/local/bin/tum-system-report --random-delay 3600 >/dev/null' \
  > /etc/cron.d/tum-system-report
```

- Das Token steht nur in der Konfigurationsdatei. Das Skript liest sie, ohne
  sie auszuführen, und übergibt das Token per stdin an curl. So erscheint es
  nicht in der Prozessliste.
- `URL=` in derselben Datei überschreibt den Melde-Endpunkt; nur `https://`
  (`http://` nur für localhost). Redirects werden nicht verfolgt.
- Fehler gehen auf stderr (Cron mailt sie), Exit-Code 1 bei abgelehnter oder
  fehlgeschlagener Meldung, 2 bei falscher Konfiguration.
- Was nicht ermittelbar ist (z. B. kein unterstützter Paketmanager), steht in
  `collect_errors`; gemeldet wird trotzdem.

### PHP-Anwendungen ohne Laravel (Shared Webhosting)

Für Symfony oder eigene Composer-Projekte (WordPress und Joomla: siehe
[unten](#wordpress-und-joomla)), z. B. auf dem
Shared Webhosting des LRZ: Im Portal die Anwendung als *Webanwendung*
anlegen (als Server den gemeinsam genutzten Webhosting-Server wählen), ein
Token erzeugen und das Skript als normaler Benutzer per Cron laufen lassen.
`--composer` meldet dann die installierten Composer-Pakete für den Abgleich
mit bekannten Schwachstellen:

```bash
mkdir -p ~/bin && curl -fsSLo ~/bin/tum-system-report \
  https://raw.githubusercontent.com/tum/system-reporter/v2.6.0/bin/tum-system-report
chmod 700 ~/bin/tum-system-report
install -m 600 /dev/null ~/.tum-system-report.conf
echo 'TOKEN=itps_…' > ~/.tum-system-report.conf

~/bin/tum-system-report --config ~/.tum-system-report.conf \
  --composer ~/webroot/meine-app --dry-run

# crontab -e
17 5 * * * $HOME/bin/tum-system-report --config $HOME/.tum-system-report.conf --composer $HOME/webroot/meine-app >/dev/null
```

- Gelesen wird `vendor/composer/installed.json` (was installiert ist, ohne
  dev-Pakete), sonst `composer.lock` (ohne `packages-dev`). Gemeldet werden
  nur Name und Version, keine Pfade.
- Braucht die PHP-CLI; heißt sie anders, `--php /usr/bin/php8.3`.
- `--composer` lässt sich mehrfach angeben, wenn mehrere Projekte zu
  *einer* Anwendung gehören. Für getrennte Anwendungen je ein Token und ein
  Aufruf.
- Betriebssystem und Patchstand meldet das Skript wie immer mit; liegt die
  Anwendung im Portal auf einem gemeinsam genutzten Server, stehen diese
  Befunde dort und nicht bei der Anwendung.

### WordPress und Joomla

`--wordpress DIR` bzw. `--joomla DIR` (das Verzeichnis mit `wp-includes`
bzw. `administrator`) melden die Version des CMS als `app.framework` und die
installierten Erweiterungen samt Version als `packages.wordpress` bzw.
`packages.joomla`. Einrichtung wie oben, nur mit der CMS-Option statt
`--composer`:

```bash
~/bin/tum-system-report --config ~/.tum-system-report.conf \
  --wordpress ~/webroot/meine-seite --php /usr/bin/php8.3 --dry-run
```

- Gelesen werden nur Dateien, ausgeführt wird nichts von der Seite:
  WordPress `wp-includes/version.php`, die Header der Plugins
  (`wp-content/plugins`, `mu-plugins`) und Themes (`style.css`); Joomla
  `libraries/src/Version.php` (sonst `administrator/manifests/files/joomla.xml`)
  und die XML-Manifeste von Komponenten, Modulen, Plugins, Templates,
  Paketen und Bibliotheken.
- Gemeldet wird alles, was installiert ist, auch Deaktiviertes: der Code liegt
  trotzdem im Webroot. Ob etwas aktiv ist, stünde nur in der Datenbank, und die
  liest das Skript nicht.
- Joomla-Kernerweiterungen fallen weg, sie haben den Stand des Kerns:
  erkannt an der Liste in `libraries/src/Extension/ExtensionHelper.php`
  (Joomla 4+), am Autor „Joomla! Project“ oder am Copyright von Open Source
  Matters (mitgelieferte Fremdbibliotheken wie TinyMCE). Erweiterungen ohne
  lesbare Version fallen ebenfalls weg.
- Einträge: `{"type", "name", "version"}`; `name` ist der Slug (WordPress)
  bzw. das Element (`com_…`, `mod_…`, `plg_<gruppe>_<name>`, `pkg_…`).
  Joomla-Module und -Templates des Backends tragen zusätzlich
  `"client": "administrator"`.
- Bedrock: `--wordpress` auf das Kernverzeichnis (`web/wp`); Plugins und
  Themes liest das Skript dann aus `web/app`.
- Mit `--wordpress`, `--joomla` oder `--composer` meldet das Skript auch die
  Version der PHP-CLI (`runtime.php`, `sapi: cli`). Auf Shared Hosting
  kann die CLI eine andere Version haben als die Webseite: `--php` auf das
  Binary der Web-Version setzen.
- Eine CMS-Option je Aufruf; `--composer` lässt sich dazu kombinieren (z. B.
  Bedrock).

### Python-Anwendungen und Container-Images (CI)

`--python BINARY` meldet Version und installierte Pakete dieses Python
(Abgleich mit OSV im Ökosystem PyPI, Support-Ende über endoflife.date).
Gemeldet wird, was dieses Python importieren würde: für eine App im venv
also `--python /pfad/zum/venv/bin/python`. Ab Python 3.8; nur Name und
Version, keine Pfade.

Für Anwendungen, die als Container-Image laufen (z. B. Azure Container Apps),
meldet man am besten aus der CI nach dem Build, aus dem Image selbst.
`--container` lässt dabei weg, was dem Host statt dem Image gehört: Kernel,
Uptime, Neustart und den Patchstand. Ein Slim-Image hat keine apt-Listen,
`apt-get -s` meldete dort fälschlich „0 ausstehend“. Weil Slim-Images oft
kein `curl` haben, erzeugt man den Payload im Image und sendet ihn vom
Runner:

```bash
curl -fsSLo tum-system-report \
  https://raw.githubusercontent.com/tum/system-reporter/v2.6.0/bin/tum-system-report
docker run --rm -v "$PWD/tum-system-report:/tmp/tum-system-report:ro" --entrypoint bash "$IMAGE" \
  /tmp/tum-system-report --dry-run --container --python python \
  --hostname meine-app --environment production --app-version "$GITHUB_SHA" > payload.json
TUM_SYSTEM_REPORT_TOKEN="$TOKEN" bash tum-system-report --send-payload payload.json
```

- `--hostname` statt des Container-Hostnamens (der wechselt je Replica),
  `--environment`, `--app-name` und `--app-version` füllen `instance` und
  `app`.
- `--send-payload DATEI` (oder `-` für stdin) prüft nur, dass es ein
  JSON-Objekt ist, und sendet es wie gewohnt; Token und URL wie oben, in der
  CI am einfachsten über `TUM_SYSTEM_REPORT_TOKEN`.
- Das Portal erwartet eine Meldung je Tag. Wer nicht täglich deployt, meldet
  zusätzlich per Zeitplan (`schedule:` im Workflow) das aktuell deployte
  Image.
- PyPI-Pakete und `runtime.python` wertet das Portal ab der Version aus, die
  das Ökosystem PyPI kennt.

### Node.js-Anwendungen (npm)

`--npm DIR` meldet die Produktionspakete aus `DIR/package-lock.json` für den
Abgleich mit OSV im Ökosystem npm, nach denselben Regeln wie das
Laravel-Paket: ohne `dev`- und `devOptional`-Pakete und ohne verlinkte
Workspaces, lockfileVersion 1 bis 3. Gelesen wird mit der Node-CLI (`--node`,
Default `node`); deren Version meldet das Skript als `runtime.node`. `--node`
deshalb auf die Version zeigen lassen, mit der die Anwendung läuft.

```bash
tum-system-report --config ~/.tum-system-report.conf --npm ~/apps/meine-app --dry-run
```

- Gemeldet werden nur Name und Version, keine Pfade; nur prüfbare Versionen
  (keine Git- oder Datei-Quellen).
- `--npm` lässt sich mehrfach angeben, wenn mehrere Projekte zu *einer*
  Anwendung gehören.
- Für Container-Images wie oben aus der CI, im Image:
  `--dry-run --container --npm /app --node node`.
- `runtime.node` wertet das Portal für das Support-Ende aus (endoflife.date,
  Produkt `nodejs`), die Pakete im Abgleich mit OSV.

## Entwicklung

```bash
composer install
composer test      # PHPUnit + Orchestra Testbench
composer lint      # Pint
composer analyse   # PHPStan Level 8 (Larastan)
```

CI prüft PHP 8.2–8.5 gegen Laravel 12 und 13 und das Server-Skript mit
`shellcheck`; der Python-Teil braucht `python3`, der npm-Teil `node` auf dem Runner; `tests/Unit/ServerScriptTest.php` führt es gegen ein
Fixture-Verzeichnis und einen lokalen Testserver aus. Laravel 11 wird nicht
unterstützt: Die Linie ist EOL, und Composer blockiert alle 11.x-Versionen
wegen offener Sicherheitslücken.

## Änderungen

### 2.6.0

- `bin/tum-system-report --npm DIR`: Produktionspakete aus `package-lock.json`
  (`packages.npm`) nach denselben Regeln wie das Laravel-Paket
- `runtime.node` (Version der Node-CLI, wählbar mit `--node`), sobald das
  Skript Node braucht (`--npm`)

### 2.5.0

- `bin/tum-system-report --wordpress DIR` / `--joomla DIR`: Version des CMS
  (`app.framework`) und installierte Plugins, Themes und Erweiterungen
  (`packages.wordpress`, `packages.joomla`), nur aus Dateien gelesen
- `runtime.php` (Version der PHP-CLI), sobald das Skript PHP braucht
  (`--composer`, `--wordpress`, `--joomla`)

### 2.4.0

- `os.point_release`: Patchstand der Distribution (Debian `13.8` aus
  `/etc/debian_version`, Ubuntu `24.04.3` aus `VERSION` in os-release).
  `version_id` enthält nur den Zyklus; erst damit erkennt das Portal ein
  fehlendes Point-Release. Gilt für das Laravel-Paket und `bin/tum-system-report`
  (auch mit `--container`)

### 2.3.0

- `bin/tum-system-report --python BINARY`: Python-Version (`runtime.python`)
  und installierte Pakete (`packages.pypi`)
- `--container`: Meldung aus einem Container-Image ohne Kernel, Uptime und
  Patchstand des Hosts
- `--hostname`, `--environment`, `--app-name`, `--app-version`
- `--send-payload DATEI`: vorher erzeugten Payload senden (Images ohne curl)

### 2.2.1

- Der tägliche Report läuft im Hintergrund (`runInBackground()`). Vorher
  konnte er `schedule:run` bei einem langsamen Portal rund eine Minute
  aufhalten (`apt-get`, bis zu drei Versuche mit 15 s Timeout), samt Queue
  und anderer Aufgaben dieser Minute; ein Fehlschlag erschien zudem als
  Stacktrace des Schedulers.

### 2.2.0

- `bin/tum-system-report --composer DIR`: Composer-Pakete von PHP-Anwendungen
  ohne Laravel (z. B. auf Shared Webhosting) für den Schwachstellen-Abgleich

### 2.1.0

- `packages`: Composer- und npm-Produktionspakete für den Schwachstellen-Abgleich
  im Portal (abschaltbar mit `SYSTEM_REPORTER_PACKAGES=false`)
- `bin/tum-system-report`: Melde-Skript für Server ohne Laravel (apt, dnf)

### Gegenüber dem ersten Entwurf (v1)

- Format `tum.system-report/v2`: keine `system_id`/`owner` mehr, Identität per Token
- neu: `os.patch`, `runtime.web_php`, `collect_errors`, `reporter.context`
- Version aus `.git` auch bei `packed-refs`, detached HEAD und Worktrees
- MariaDB-Version normalisiert (`5.5.5-10.11.6-MariaDB` → `10.11.6`)
- Meldezeit je Installation gestreut (03:00–05:59) statt fest 04:17
- robust auf Shared Hosting: `open_basedir`, gesperrtes `exec`/`php_uname`
  führen zu `collect_errors`-Einträgen statt zum Abbruch
- Dependency-Track-Upload und Pull-Modus entfallen: das Portal gleicht die
  gemeldeten Pakete selbst mit OSV ab (seit 2.1.0)
