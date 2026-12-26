# Minecraft Manager für Pelican

**0.1.0 · Testversion im Lesemodus für Pelican 1.0.1**

Die erste Ausbaustufe des freigegebenen Hybridmodells unterstützt ein bestehendes Paper-Egg. Sie zeigt den Server, native Links, JAR-Dateien aus /plugins und eine Modrinth-Suche. Es gibt keine Änderungen an Spieldateien, Eggs oder Startparametern.

## Einrichtung auf einem Testpanel

1. Im Panel die UUID des geprüften Paper-Eggs ermitteln. Die UUID des Servers ist dafür ungeeignet. Das Egg benötigt das Tag minecraft und die Variablen PROJECT mit Wert paper sowie MINECRAFT_VERSION.
2. In der Panel-Umgebung MM_PAPER_EGGS auf die lokale Egg-UUID setzen. Mehrere UUIDs mit Komma trennen. Ohne diese ausdrückliche Zuordnung bleibt der Manager unsichtbar.
3. Das Release-ZIP im Pluginmanager importieren, installieren und aktivieren. Alternativ plugin.json, config, resources und src nach plugins/minecraft-manager kopieren und im Panelverzeichnis PHP Artisan mit dem Befehl `php artisan p:plugin:install minecraft-manager` ausführen. Nach Änderungen der Umgebung ggf. den Konfigurationscache erneuern und lang laufende Prozesse neu laden.
4. Als Besitzer oder berechtigter Subuser mit file.read den Server öffnen. Im Menü Minecraft auswählen. Bei einer konkreten Spielversion wie 1.21.4 nach WorldEdit suchen. Keine Startvariable allein für diesen Test ändern.

Die Suche verwendet die **konfigurierte** Spielversion. Eine abweichende laufende JAR erkennt diese Version noch nicht. Bei latest oder einem anderen Projekt bleibt die Suche aus. Aus den ersten fünf Modrinth-Treffern werden nur stabile Releases mit passender Spielversion, Paper-Loader, Serverunterstützung und primärer JAR angezeigt. Suchbegriff, Spielversion und Loader gehen an Modrinth. Ergebnisse werden fünf Minuten zwischengespeichert. Die Dateiliste ist kein Nachweis aktiver Plugins.

## Tests und Grenzen

- `php tests/run.php` prüft die Filter ohne Panel-Abhängigkeiten.
- `sh tests/panel.sh` startet aus dem Repository einen flüchtigen Rootless-Podman-Container mit dem offiziellen Panel-Image, SQLite und deaktiviertem Netzwerk. Das Image muss lokal vorliegen oder beim ersten Start heruntergeladen werden.
- Reale Pelican-Klassen, Plugininstallation, Route und Livewire-Rendering werden geprüft. Die Modelle enthalten synthetische Testdaten. Wings-Dateiliste und Modrinth-Antworten sind simuliert. Eine öffentliche WorldEdit-Abfrage wurde zusätzlich separat geprüft.
- P0 bleibt für einen echten Wings-Node, Binärtransfer, Queue-Wiederanlauf und Backup-Restore offen. P1 liegt als lesende Testversion vor. P2 ist bis zum Nachweis des sicheren Schreib- und Wiederherstellungswegs zurückgestellt.

## Lesereihenfolge

1. [Entscheidungen zur Freigabe](docs/DECISIONS.md) und [Vergleich der Eggs](docs/EGG_STRATEGY.md)
2. [Bestandsaufnahme und Fork-Kandidaten](docs/RESEARCH.md) sowie [Anbieter und Installationswege](docs/API_PROVIDERS.md)
3. [Architektur, Datenmodell und Aktionen](docs/ARCHITECTURE.md) und [Sicherheit und Wiederanlauf](docs/SECURITY.md)
4. [Spielerdaten und Inventar](docs/PLAYERS.md), [Bedienkonzept](docs/UX.md) und [Usability-Tests](docs/UX_TESTS.md)
5. [Machbarkeit, Reihenfolge und Abnahme](docs/ROADMAP.md)

[GPL-3.0-only](LICENSE) gilt für dieses Projekt. Es enthält keine Spielinhalte oder Serverdateien.
