# Minecraft Manager für Pelican

Plugin für das [Pelican Panel](https://pelican.dev). Es ergänzt Minecraft-Server um drei Seiten in der normalen Servernavigation:

- **Plugins** durchsucht Modrinth nach Paper-Plugins und installiert, aktualisiert, deaktiviert und entfernt sie samt Pflichtbibliotheken.
- **Modpacks** installiert und aktualisiert Modrinth-Packs für Paper, Fabric und Forge.
- **Server-Software** zeigt Loader, Spielversion und Docker-Image und wechselt zwischen Paper, Fabric und Forge.

Die Seiten verwenden Tabellen, Dialoge und Benachrichtigungen des Panels, folgen dessen Theme und liegen auf Deutsch und Englisch vor. Einige Fehlermeldungen gibt es bisher nur auf Deutsch.

**Version 0.5.0** für Pelican 1.0.1. Noch nicht für den Produktivbetrieb.

## Installation

1. Release-ZIP im Pluginmanager importieren oder `plugin.json`, `config`, `database`, `lang` und `src` nach `plugins/minecraft-manager` kopieren.
2. Im Panelverzeichnis `php artisan p:plugin:install minecraft-manager` ausführen.
3. Die Variablen unten in der Umgebung des Panels setzen, dann Konfigurationscache und Queue-Worker neu starten.

| Variable | Bedeutung |
|---|---|
| `MM_PAPER_EGGS` | UUIDs der Paper-Eggs, mit Komma getrennt. Ohne Eintrag bleiben die Seiten für Paper-Server ausgeblendet. |
| `MM_FABRIC_EGG`, `MM_FORGE_EGG` | UUIDs der Eggs für Fabric und Forge |
| `MM_LAB_SERVER` | UUID des Servers, auf dem Änderungen erlaubt sind |
| `MM_LOADER_SERVER` | UUID des Servers, auf dem zusätzlich der Softwarewechsel erlaubt ist |
| `QUEUE_CONNECTION` | Muss `database` sein. |
| `DB_QUEUE_RETRY_AFTER` | Muss über 380 Sekunden liegen, zum Beispiel `450`. |

Die Eggs brauchen das Tag `minecraft`. Paper-Eggs brauchen außerdem `PROJECT=paper` und eine feste `MINECRAFT_VERSION` wie `1.21.4`. Bei `latest` bleibt der Katalog leer.

## Verhalten

- Änderungen darf derzeit nur der Besitzer der eingetragenen Server vornehmen. Auf allen anderen Servern zeigen die Seiten den Bestand und den Katalog ohne Aktionen.
- Der Server muss gestoppt sein und wird vom Plugin nicht gestartet.
- Vor jeder Änderung zeigt ein Dialog, welche Dateien betroffen sind. Ein Backup ist vorausgewählt, bei Modpacks und Softwarewechseln ist es Pflicht.
- Heruntergeladen wird nur vom Modrinth-CDN und nur mit passender SHA-512-Prüfsumme.
- Weicht eine Datei vom erwarteten Stand ab, bricht die Änderung ab. Liegen fremde JAR-Dateien in `/plugins`, sind dort keine Änderungen möglich.

## Grenzen

- Höchstens acht verwaltete Plugins, 16 MiB je Datei und 32 MiB insgesamt
- Modpacks für Fabric und Forge bis 128 MiB, ohne Skripte und nur mit statischen Konfigurationsdateien
- Fabric, Forge und Softwarewechsel nur für Minecraft 1.21.1 mit Java 21
- Softwarewechsel nur auf Servern ohne Welt
- Kein automatischer Rollback nach einem Schreibfehler. Die Änderung bleibt als „Unterbrochen“ gesperrt, bis die Dateien geprüft sind.

## Tests

```sh
sh tests/panel.sh               # mit Podman
ENGINE=docker sh tests/panel.sh # mit Docker
```

Der Befehl startet das offizielle Panel-Image ohne Netzwerk in einem Wegwerf-Container und prüft Logik, Rechte und Darstellung mit simulierten Wings- und Modrinth-Antworten. Die Prüfungen mit echtem Wings stehen im [Testprotokoll](docs/LAB.md).

## Dokumentation

[Architektur](docs/ARCHITECTURE.md) · [Sicherheit](docs/SECURITY.md) · [Entscheidungen](docs/DECISIONS.md) · [Eggs](docs/EGG_STRATEGY.md) · [Anbieter](docs/API_PROVIDERS.md) · [Roadmap](docs/ROADMAP.md)

Diese Dokumente beschreiben auch geplante Funktionen.

## Lizenz

[GPL-3.0-only](LICENSE)
