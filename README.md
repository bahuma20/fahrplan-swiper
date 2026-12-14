# Fahrplan Swiper

Eine mobile Web-App für die offiziellen Talks des 40C3. Ein Swipe nach links setzt einen Favoriten im CCC Hub. Ein Swipe nach rechts überspringt den Talk. Beide Entscheidungen sind auch per Button verfügbar.

Die Farbpalette und die CC0-Grafiken stammen aus dem [40C3-Styleguide](https://events.ccc.de/congress/2026/infos/styleguide/). Jersey 10 und Hack werden lokal ausgeliefert. Ihre Lizenztexte liegen in [src/40c3/fonts](src/40c3/fonts) und im Build unter `licenses/40c3/`.

## Lokal starten

Vorausgesetzt sind Docker Desktop mit WSL-Integration und Lando in der WSL-Distribution. PHP 8.4, Composer, Node.js 24 und MySQL 8 laufen in Lando-Containern.

```bash
cd /mnt/c/Users/maxba/development/fahrplan-swipe
lando start
lando composer install
lando npm ci
lando npm run build
lando info
```

Öffne die von `lando info` angezeigte Appserver-Adresse unter `http://localhost:…`. Für laufende Frontend-Änderungen nutze `lando npm run watch` und lade die Seite nach dem Build neu.

## Hub und Datenspeicherung

Erstelle im [CCC Hub](https://events.ccc.de/congress/2026/hub/accounts/api_tokens/) einen Token mit `openid`, `read_public`, `read_favorites` und `write_favorites`. PHP prüft ihn über `GET /congress/2026/auth/me/`. Anschließend lädt PHP alle Seiten der offiziellen Events und löst die Track-Namen auf. Auch Favoriten und Banner werden serverseitig abgerufen. [OpenAPI-Spezifikation des CCC Hub](https://api.events.ccc.de/congress/2026/openapi.json)

Der Browser erhält ein HttpOnly-Sitzungscookie ohne Ablaufdatum. Die PHP-Sitzung enthält den Token, die stabile Hub-Nutzer-ID und die IDs und Banner-Adressen der geladenen Talks. Beim Abmelden werden die Sitzung und das Cookie gelöscht. MySQL speichert pro gesehenem Talk ausschließlich das Paar `USER_ID` und `EVENT_ID` in `SWIPED_EVENTS`. Die Tabelle wird beim ersten Zugriff angelegt. Bei „Gefällt mir“ wird der Talk erst nach erfolgreicher Übernahme in die Hub-Favoriten als gesehen gespeichert.

## Konfiguration

Das Apache-Webroot ist `public/`. Für einen Betrieb außerhalb von Lando sind PHP 8.4 mit `curl` und `pdo_mysql`, Apache mit `mod_rewrite` und aktivierter `.htaccess`, MySQL und HTTPS vorgesehen. PHP lädt die Werte `DB_DSN`, `DB_USER` und `DB_PASSWORD` mit [phpdotenv](https://github.com/vlucas/phpdotenv) aus `backend/.env`. Bereits gesetzte Prozessvariablen haben Vorrang. Lokal verwendet Lando ohne eigene `.env` die Zugangsdaten des mitgelieferten MySQL-Dienstes. Für Integrationstests kann `HUB_API_ORIGIN` serverseitig auf einen API-Testserver zeigen.

## Automatisch über GitHub Actions bereitstellen

Der [Workflow](.github/workflows/deploy.yml) baut Angular mit `npm ci`, prüft die PHP-Dateien mit PHP 8.4 und installiert die PHP-Abhängigkeiten aus `composer.lock`. Ein separater Job überträgt das Release per rsync über SSH, wenn auf dem Standardbranch gebaut wird und `DEPLOY_WEB_ROOT` sowie `DEPLOY_USER` gesetzt sind. Pushes auf `main` und `master` starten Builds. Auf dem Standardbranch lässt sich der Workflow auch manuell im Actions-Tab starten.

Richte einen eigenen Apache-DocumentRoot für Fahrplan Swiper ein. Das Skript legt `DEPLOY_BACKEND_DIR` außerhalb des öffentlich erreichbaren Verzeichnisses an und konfiguriert Apache mit `SetEnv FAHRPLAN_BACKEND_DIR`. Auf Plesk muss das Backend außerhalb des gesamten `httpdocs` liegen, auch wenn die Subdomain einen eigenen DocumentRoot darunter hat. Der SSH-Benutzer braucht Schreibrechte im DocumentRoot und im Backend-Verzeichnis oder dessen Elternverzeichnis. PHP braucht Lesezugriff auf das Backend. Der MySQL-Benutzer benötigt für `SWIPED_EVENTS` Lese- und Schreibrechte sowie zur erstmaligen automatischen Tabellenerstellung das Recht `CREATE`.

Hinterlege die folgenden Werte in GitHub Actions. `DEPLOY_WEB_ROOT` und `DEPLOY_USER` müssen als Repository-Variablen gesetzt sein. Die übrigen Werte können in der Umgebung `production` hinterlegt werden. Falls die Umgebung eine Branch-Regel hat, muss der Standardbranch für Deployments zugelassen sein.

| Typ | Name | Wert |
| --- | --- | --- |
| Variable | `DEPLOY_HOST` | SSH-Hostname |
| Repository-Variable | `DEPLOY_USER` | SSH-Benutzer |
| Variable | `DEPLOY_PORT` | SSH-Port, Standard `22` |
| Repository-Variable | `DEPLOY_WEB_ROOT` | Absoluter, kanonischer Pfad zum projektspezifischen DocumentRoot |
| Variable | `DEPLOY_BACKEND_DIR` | Absoluter, privater Backend-Pfad außerhalb aller DocumentRoots |
| Variable | `DEPLOY_PUBLIC_URL` | Optionale HTTPS-Adresse der App für den API-Check nach dem Upload |
| Variable | `DEPLOY_PHP_CACHE_HOOK` | Optionaler absoluter Pfad zu einem ausführbaren Skript zum Aktualisieren des Web-PHP-OPcache |
| Secret | `DEPLOY_SSH_PRIVATE_KEY` | Privater Deployment-Schlüssel für den automatischen SSH-Login |
| Secret | `DEPLOY_SSH_KNOWN_HOSTS` | Verifizierte `known_hosts`-Zeile des SSH-Servers, bei abweichendem Port mit `[hostname]:port` |

Lege die Datei `.env` direkt in `DEPLOY_BACKEND_DIR` an. Für die aktuelle Plesk-Site ist das `/var/www/vhosts/bahuma.de/fahrplan-swiper-backend/.env`. Verwende [backend/.env.example](backend/.env.example) als Vorlage und setze deine MySQL-Zugangsdaten.

```dotenv
DB_DSN="mysql:host=localhost;dbname=fahrplan;charset=utf8mb4"
DB_USER=fahrplan
DB_PASSWORD='hier-das-datenbankpasswort-eintragen'
```

Das Deployment überträgt die Angular-Assets, die PHP-Dateien und den Composer-Ordner `vendor/`. Danach tauscht es `public/browser/index.html` aus. Die private `.env` und bereits ausgelieferte, gehashte Assets bleiben auf dem Server erhalten.
