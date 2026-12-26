# Minecraft Manager für Pelican

Plugin für das [Pelican Panel](https://pelican.dev). Es ergänzt die normale Navigation von Minecraft-Servern. Welche Seiten erscheinen, hängt von der Software ab:

| Seite | Paper | Fabric, Forge |
|---|---|---|
| Plugins | ja | nein |
| Mods | nein | ja |
| Modpacks | nein | ja |
| Server-Software | ja | ja |

- **Plugins** und **Mods** durchsuchen Modrinth und installieren, aktualisieren, deaktivieren und entfernen Einträge samt Pflichtbibliotheken.
- **Modpacks** installiert und aktualisiert Modrinth-Packs.
- **Server-Software** zeigt Loader, Spielversion und Docker-Image und wechselt zwischen Paper, Fabric und Forge.

Die Seiten verwenden Tabellen, Dialoge und Benachrichtigungen des Panels, folgen dessen Theme und liegen auf Deutsch und Englisch vor. Einige Fehlermeldungen gibt es bisher nur auf Deutsch.

**Version 0.7.0** für Pelican 1.0.1. Noch nicht für den Produktivbetrieb.

## Installation

1. Release-ZIP im Pluginmanager importieren oder `plugin.json`, `config`, `database`, `lang` und `src` nach `plugins/minecraft-manager` kopieren.
2. Im Panelverzeichnis `php artisan p:plugin:install minecraft-manager` ausführen.
3. Die Variablen unten in der Umgebung des Panels setzen, dann Konfigurationscache und Queue-Worker neu starten.

| Variable | Bedeutung |
|---|---|
| `MM_PAPER_EGGS` | UUIDs der Paper-Eggs, mit Komma getrennt. Ohne Eintrag bleiben die Seiten für Paper-Server ausgeblendet. |
| `MM_FABRIC_EGG`, `MM_FORGE_EGG` | UUIDs der Eggs für Fabric und Forge |
| `QUEUE_CONNECTION` | Muss `database` sein. |
| `DB_QUEUE_RETRY_AFTER` | Muss über 380 Sekunden liegen, zum Beispiel `450`. |

Änderungen sind auf allen Servern möglich, die eines der eingetragenen Eggs verwenden. `MM_LAB_SERVER` und `MM_LOADER_SERVER` aus älteren Versionen haben keine Wirkung mehr.

Die Eggs brauchen das Tag `minecraft`. Paper-Eggs brauchen außerdem `PROJECT=paper` und eine feste `MINECRAFT_VERSION` wie `1.21.4`. Bei `latest` bleibt der Katalog leer.

## Verhalten

- Änderungen darf nur der Besitzer des Servers vornehmen. Alle anderen mit Leserecht sehen Bestand und Katalog ohne Aktionen.
- Der Server muss gestoppt sein und wird vom Plugin nicht gestartet.
- Vor jeder Änderung zeigt ein Dialog, welche Dateien betroffen sind. Ein Backup ist vorausgewählt, bei Modpacks und Softwarewechseln ist es Pflicht.
- Heruntergeladen wird nur vom Modrinth-CDN und nur mit passender SHA-512-Prüfsumme.
- Selbst hochgeladene Plugins und Mods bleiben unangetastet und stehen als „Manuell hinzugefügt“ in der Liste. Liegt dasselbe Plugin schon als eigene Datei im Ordner, wird die Installation abgelehnt. Erkannt wird das am Dateinamen, stark abweichende Namen fallen nicht auf.
- Fehlen installierte Dateien, zum Beispiel nach einem eingespielten Backup, gleicht die nächste Aktion die Liste mit dem Ordner ab.
- Wurde der Inhalt einer installierten Datei verändert, bricht die Änderung ab. Das gilt auch für mitgelieferte Konfigurationen eines Modpacks.
- Während einer Änderung den Server nicht starten. Das Panel verhindert das nicht, und ein Start kann die Änderung mittendrin unterbrechen.

## Grenzen

- Höchstens acht verwaltete Plugins oder Mods, 16 MiB je Datei und 32 MiB insgesamt
- Modpacks nur mit exakt der Loader-Version des Servers, bis 128 MiB, ohne Skripte und nur mit statischen Konfigurationsdateien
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

[Architektur](docs/ARCHITECTURE.md) · [Sicherheit](docs/SECURITY.md) · [Entscheidungen](docs/DECISIONS.md) · [Eggs](docs/EGG_STRATEGY.md) · [Anbieter](docs/API_PROVIDERS.md) · [Stand und Roadmap](docs/ROADMAP.md)

Diese Dokumente beschreiben auch geplante Funktionen.

## Lizenz

[GPL-3.0-only](LICENSE)
