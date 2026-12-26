# Minecraft Manager für Pelican

**0.4.0 · Testversion für Pelican 1.0.1**

Die erste Ausbaustufe des freigegebenen Hybridmodells unterstützt ein bestehendes Paper-Egg. Sie zeigt den Server, native Links, JAR-Dateien aus /plugins und eine Modrinth-Suche. Standardmäßig bleibt der Manager im Lesemodus. Für einen isolierten Testserver gibt es jetzt Installation, Update, Deaktivierung, Reaktivierung und Entfernung über die Panel-Queue.

## Einrichtung auf einem Testpanel

1. Im Panel die UUID des geprüften Paper-Eggs ermitteln. Die UUID des Servers ist dafür ungeeignet. Das Egg benötigt das Tag minecraft und die Variablen PROJECT mit Wert paper sowie MINECRAFT_VERSION.
2. In der Panel-Umgebung MM_PAPER_EGGS auf die lokale Egg-UUID setzen. Mehrere UUIDs mit Komma trennen. Ohne diese ausdrückliche Zuordnung bleibt der Manager unsichtbar.
3. Das Release-ZIP im Pluginmanager importieren, installieren und aktivieren. Alternativ plugin.json, config, database, resources und src nach plugins/minecraft-manager kopieren und im Panelverzeichnis PHP Artisan mit dem Befehl `php artisan p:plugin:install minecraft-manager` ausführen. Nach Änderungen der Umgebung ggf. den Konfigurationscache erneuern und lang laufende Prozesse neu laden.
4. Als Besitzer oder berechtigter Subuser mit file.read den Server öffnen. Unter Spielverwaltung die Pluginverwaltung auswählen. Bei einer konkreten Spielversion wie 1.21.4 nach LuckPerms suchen. Keine Startvariable allein für diesen Test ändern.

Die Suche verwendet die **konfigurierte** Spielversion. Eine abweichende laufende JAR erkennt diese Version noch nicht. Bei latest oder einem anderen Projekt bleibt die Suche aus. Aus den ersten fünf Modrinth-Treffern werden nur stabile Releases mit passender Spielversion, Paper-Loader, Serverunterstützung und primärer JAR angezeigt. Suchbegriff, Spielversion und Loader gehen an Modrinth. Ergebnisse werden fünf Minuten zwischengespeichert. Die Dateiliste ist kein Nachweis aktiver Plugins.

## Optionaler Schreibtest

Nur auf einem entbehrlichen Testserver ohne fremde Benutzer, Zeitpläne, parallele SFTP-Zugriffe oder weitere schreibende Plugins. MM_LAB_SERVER auf die **volle Server-UUID** setzen, QUEUE_CONNECTION=database mit derselben Panel-Datenbank verwenden und Queue-Worker nach Installation oder Aktualisierung neu starten. Der vorhandene Ordner /plugins muss ein echtes Verzeichnis ohne fremde JARs sein. Nur der Eigentümer darf schreiben. Auf allen anderen Servern bleibt der Manager lesend.

1. Gestoppten Server öffnen, „Plugins entdecken“ nach ViaBackwards durchsuchen und „Installation prüfen“ wählen.
2. Versionsliste samt Pflichtbibliothek prüfen. Die Sicherung ist vorausgewählt und belegt einen Backup-Platz. Nur im entbehrlichen Labor auf die Sicherung verzichten.
3. Bestätigen und Auftrag abwarten. Bei einem Fehler den Status prüfen. Ein abgeschlossener Auftrag bestätigt ausschließlich Dateinamen und Hashes. Der Manager startet den Server nicht.
4. Über „Verwaltete Plugins“ die Aktionen testen. Zum Entfernen erst das abhängige Plugin und dann die nicht mehr benötigte Bibliothek wählen. Konfigurationen bleiben erhalten.

Die Datenbankmigration legt mm_operations an. Vor der Deinstallation den Bestand und das Journal sichern. Nach einer Wiederherstellung muss der Dateistand zur gespeicherten Zuordnung passen. Die Testversion importiert keine vorhandenen JARs. Keine Nutzung im Produktivbetrieb.

## Navigation und Modpack-Updates

Die Spielübersicht bündelt Direktlinks. Unter Spielverwaltung stehen Server-Software, Pluginverwaltung und Modpacks. Die native Konsole bietet bei freigegebenen Paper-Eggs zusätzliche Direktlinks. Dateien und Backups öffnen die Pelican-Seiten.

Für einen Schreibtest auf dem freigegebenen Paper-Server unter Modpacks den Projektnamen aus der Modrinth-Adresse eingeben und die Vorschau bestätigen. Nach der Installation prüft „Update prüfen“ den neuesten stabilen Release. Installation, Update und Entfernung belegen jeweils einen Backup-Platz. Ein Pack verwaltet seine Dateien gemeinsam. Einzelne Pack-Plugins lassen sich über die Pluginverwaltung nicht ändern.

Unterstützt werden derzeit nur Modrinth-Packs mit einer passenden Minecraft-Version, eindeutigen Paper-Plugins und Manifest ohne zusätzliche Archivdateien. Loader, Konfigurationsdateien und Welten benötigen eigene Installationsprofile. Der Test in der Entwicklungs-VM verwendete synthetische Pack-Manifeste mit zwei echten Chunky-Releases. Das Update lief über die Panel-Queue, verpflichtende Backups und den echten Wings-Dateitransfer.

## Softwarewechsel und Packs für Fabric und Forge

Auf dem isolierten Testserver MM-Modded unterstützt Server-Software den Wechsel zwischen freigegebenen Eggs für Paper, Fabric und Forge auf Minecraft 1.21.1 mit Java 21. Der Wechsel setzt einen gestoppten, ungestarteten Server ohne Welt, installiertem Pack oder belegten Mod-, Plugin- und Konfigurationsordnern voraus. Das Plugin zeigt eine Vorschau, erstellt ein Backup und ruft den nativen Wings-Installer auf. Das Spiel startet dabei nicht.

Unter Modpacks lässt sich ein Modrinth-Projekt anhand seines Projektnamens aus der Adresse auswählen. Das Pack muss die konfigurierte Minecraft- und Loader-Version verwenden. Updates vergleichen die geprüften Pfade und Prüfsummen, ersetzen veränderte Pack-Dateien und entfernen überholte Dateien aus dem bestätigten Bestand. Lokal bearbeitete Dateien führen zum Abbruch. Installationen, Updates und Entfernung erfordern eine erfolgreiche Sicherung. Ein Wechsel der für ein Pack benötigten Loader-Version ist ein separater Vorgang.

Der Funktionsumfang umfasst Modrinth-Downloads mit SHA-512 und statische Konfigurationen in config und defaultconfigs. Server-Overrides haben Vorrang. Skripte und fremde CDNs werden abgelehnt. Das Limit liegt bei 128 MiB Pack-Dateien. Damit sind größere Packs, eigene Startskripte und weitere Anbieter noch offen.

Zur Einrichtung sind MM_LOADER_SERVER, MM_FABRIC_EGG und MM_FORGE_EGG auf die freigegebenen UUIDs zu setzen. Die spezialisierten Eggs benötigen Java 21 für Installation und Laufzeit. Der Datenbank-Worker braucht einen Retry-Abstand oberhalb des Job-Timeouts, beispielsweise DB_QUEUE_RETRY_AFTER=450. Nach Änderungen den Entwicklungsworker neu laden. Unterbrochene Schreibphasen bleiben bis zur manuellen Wiederherstellung gesperrt.

## Tests und Grenzen

- `php tests/run.php` prüft die Filter ohne Panel-Abhängigkeiten.
- `sh tests/panel.sh` startet aus dem Repository einen flüchtigen Rootless-Podman-Container mit dem offiziellen Panel-Image, SQLite und deaktiviertem Netzwerk. Das Image muss lokal vorliegen oder beim ersten Start heruntergeladen werden.
- Reale Pelican-Klassen, Plugininstallation, Route und Livewire-Rendering werden geprüft. Die Modelle enthalten synthetische Testdaten. Wings-Dateiliste und Modrinth-Antworten sind simuliert. Eine öffentliche WorldEdit-Abfrage wurde zusätzlich separat geprüft.
- [Testergebnisse mit echtem Panel und Wings](docs/LAB.md) dokumentieren die zusätzlichen Prüfungen und den verbleibenden Umfang. Die ursprünglichen Architektur- und Roadmap-Dokumente beschreiben auch zukünftige Funktionen.

## Lesereihenfolge

1. [Entscheidungen zur Freigabe](docs/DECISIONS.md) und [Vergleich der Eggs](docs/EGG_STRATEGY.md)
2. [Bestandsaufnahme und Fork-Kandidaten](docs/RESEARCH.md) sowie [Anbieter und Installationswege](docs/API_PROVIDERS.md)
3. [Architektur, Datenmodell und Aktionen](docs/ARCHITECTURE.md) und [Sicherheit und Wiederanlauf](docs/SECURITY.md)
4. [Spielerdaten und Inventar](docs/PLAYERS.md), [Bedienkonzept](docs/UX.md) und [Usability-Tests](docs/UX_TESTS.md)
5. [Machbarkeit, Reihenfolge und Abnahme](docs/ROADMAP.md)

[GPL-3.0-only](LICENSE) gilt für dieses Projekt. Es enthält keine Spielinhalte oder Serverdateien.
