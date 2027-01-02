# My Workspace installieren und betreiben

[English](OPERATIONS.md) · **Deutsch**

## Voraussetzungen

- PHP 8.4 oder neuer mit den Erweiterungen sodium, intl, mbstring, pdo_mysql, openssl, ctype und iconv
- MariaDB 10.5 oder neuer, alternativ MySQL 8
- Eine eigene Domain oder Subdomain mit Zertifikat (HTTPS)
- Der Webserver darf ausgehende Verbindungen zu fremden Mailservern aufbauen (IMAP 993, SMTP 465 und 587).
- Ein Cronjob, der jede Minute eine Adresse aufruft. Wenn der Anbieter das nicht anbietet, geht auch ein externer Cron-Dienst.

## Der einfache Weg

Für Webspace genügt `install.php`, siehe [README](README.de.md#installation-auf-deinem-webspace). Der Rest dieser Seite ist für alle, die es selbst in der Hand haben möchten.

## Was wo liegt

| Ordner | Inhalt |
|---|---|
| `public/` | nur, was der Browser braucht, dazu `index.php` und `base.php` mit dem Weg zum Programm |
| `system-…/versions/1.0.0/` | das Programm, je Version ein Ordner. Wird nie verändert |
| `system-…/data/` | deine Daten: Einstellungen, Schlüssel, Sicherungen, Bilder, Protokolle. Kein Update fasst sie an |
| `system-…/current` | die Nummer der laufenden Version |
| `index.php`, `.htaccess` | führen nach `public`, solange die Domain auf den Ordner darüber zeigt |

Auf eigenen Servern heißt `system-…` schlicht `my-workspace` und enthält auch `public`.

## Webspace ohne `install.php`

1. `my-workspace-….zip` entpacken. Darin ist `workspace/program.dat` selbst ein ZIP: Auch das entpacken und den Ordner `my-workspace` daraus hochladen.
2. Im Kundenmenü bei der Domain als Zielordner `my-workspace/public` eintragen, Zertifikat aktivieren, PHP 8.4 einstellen.
3. `https://deine-domain/` öffnen. Das geht nur zwei Stunden nach dem Hochladen; danach die Datei `my-workspace/current` noch einmal hochladen.

Die Regeln in `public/.htaccess` leiten auf HTTPS um, sperren versteckte Dateien und reichen alle Seiten an den Workspace weiter. `mod_rewrite` muss aktiv sein. Eigene Regeln gehören außerhalb des markierten Abschnitts, dort bleiben sie bei Updates stehen.

## vServer (nginx)

1. `my-workspace-….zip` entpacken, danach das Programm daraus nach `/var/www`: `unzip workspace/program.dat -d /var/www`. Die Dateien gehören dem PHP-Benutzer, zum Beispiel `www-data`:
   ```bash
   chown -R www-data:www-data /var/www/my-workspace
   ```
2. `deploy/nginx.conf.example` aus dem Quellcode nach `/etc/nginx/sites-available/my-workspace` kopieren und dort Domain, Pfad und PHP-Socket anpassen. Dann die Seite aktivieren und das Zertifikat holen, zum Beispiel mit certbot.
3. `https://deine-domain/` öffnen. Das geht nur zwei Stunden nach dem Entpacken; danach hilft `touch /var/www/my-workspace/current`. Den Cronjob trägst du in die crontab von `www-data` ein:
   ```
   * * * * * curl -fsS https://deine-domain/cron/<Geheimnis> > /dev/null
   ```

nginx kennt kein `.htaccess`. Der Webserver darf deshalb nur auf `public` zeigen, nie auf den Ordner darüber.

## Einstellungen in `data/.env.local`

Die Installation schreibt `data/.env.local` mit Datenbankzugang und Schlüssel. Nur in besonderen Fällen ergänzen:

| Eintrag | Wofür |
|---|---|
| `TRUSTED_PROXIES=127.0.0.1,REMOTE_ADDR` | Der Workspace läuft hinter einem Proxy oder Load-Balancer des Anbieters. Ohne diesen Eintrag haben für ihn alle Besucher dieselbe Adresse, und die Sperre nach falschen Passwörtern trifft alle. `REMOTE_ADDR` nur eintragen, wenn der Server ausschließlich über den Proxy erreichbar ist, sonst kann jeder eine fremde Adresse vortäuschen. |
| `WORKSPACE_ALLOW_INTERNAL_MAIL=1` | Der Mailserver läuft auf demselben Server oder im selben internen Netz. Sonst lehnt der Workspace interne Adressen, unübliche Ports und Verbindungen ohne Verschlüsselung für IMAP und SMTP ab. |
| `WORKSPACE_FORCE_HTTPS=0` | Schaltet die Umleitung auf HTTPS ab. Nur sinnvoll, wenn ein vorgeschalteter Server sie schon übernimmt und der Workspace das nicht erkennt. |

## Als App

Jede Person kann den Workspace unter Einstellungen → App installieren: in Chrome und Edge (Windows, macOS, Linux, Android) per Knopf, in Safari auf iPhone, iPad und Mac über das Teilen- bzw. Ablage-Menü. Dafür braucht es HTTPS. Die App speichert keine Daten auf dem Gerät; ohne Netz zeigt sie nur einen Hinweis.

## Sicherheit im Betrieb

- Die Schlüssel in `data/keys` sind das Wichtigste auf dem Server. Ohne `app.key` lassen sich gespeicherte Mail-Passwörter und Zwei-Faktor-Geheimnisse nicht entschlüsseln, ohne `backup.key` die nächtlichen Sicherungen nicht öffnen.
- Lade deshalb regelmäßig unter Einstellungen, System eine Sicherung herunter. Diese Datei enthält auch die Schlüssel und ist mit deinem eigenen Passwort verschlüsselt. Wer den ganzen Ordner `data` kopiert, hat ebenfalls alles.
- Nach fünf falschen Passwörtern oder Zwei-Faktor-Codes ist die Anmeldung 15 Minuten gesperrt, bei weiteren falschen Codes jedes Mal doppelt so lang, höchstens vier Stunden.
- Links in Mails an Gäste führen zu der Adresse, unter der zuletzt ein Admin den Workspace geöffnet hat.

## Aktualisieren

Am einfachsten unter Einstellungen, System. Darf sich der Webspace nicht selbst ändern, geht es per FTP:

1. Das neue `my-workspace-….zip` entpacken, danach `workspace/program.dat` daraus, das ist selbst ein ZIP.
2. Den Inhalt von `my-workspace` über den vorhandenen Ordner hochladen. **Nichts löschen**, `data` ist im Paket leer. Ist mit `install.php` installiert, gehören `versions` und `current` in den Ordner `system-…` und der Inhalt von `public` in den Ordner `public` daneben.

Bis die letzte Datei da ist, läuft die alte Version weiter. Dann sichert der Workspace, passt die Datenbank an und schaltet um. Klappt das nicht, läuft wieder die alte Version.

Bleibt ein Fehler, steht der Grund in `data/log`.

## Zugang verloren

Sind Passwort, zweiter Faktor und Notfallcodes einer Person weg, setzt ein Admin ihren Zugang unter Einstellungen, Team zurück. Betrifft es den einzigen Admin, geht es nur auf der Kommandozeile des Servers:

```bash
php versions/<Version>/bin/console workspace:admin-reset <Benutzername> --url https://deine-domain
```

## Auskunft nach DSGVO

```bash
php versions/<Version>/bin/console workspace:export-person <Benutzername> > person.json
```

## Was der Workspace selbst schützt

- Kein Suchmaschinen-Index: `noindex` in jeder Antwort und `robots.txt`
- Strenge Content-Security-Policy, kein Einbetten in fremde Seiten, HSTS
- Passwörter mit sicherem Hash (bcrypt oder Argon2), Zwei-Faktor für alle (App, Passkey oder Notfallcode). Jeder Code gilt nur einmal
- Sperre nach zu vielen falschen Passwörtern oder Codes, ein neues Passwort meldet alle anderen Geräte ab
- Noch einmal nachfragen vor neuen Passkeys, dem Zurücksetzen von Zugängen, neuen Admins, Updates und Sicherungen
- Sitzungscookies nur über HTTPS, `SameSite=Strict`, Abmeldung nach 8 Stunden ohne Aktivität
- E-Mails werden in einem abgeschotteten Rahmen ohne Skripte angezeigt, externe Bilder erst nach Freigabe
- Mail-Server und abonnierte Kalender dürfen nicht ins interne Netz zeigen
- Mail-Passwörter, Zwei-Faktor-Geheimnisse und Sicherungen sind verschlüsselt gespeichert
