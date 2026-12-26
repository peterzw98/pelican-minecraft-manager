# Minecraft Manager für Pelican

Plugin für das [Pelican Panel](https://pelican.dev). Es ergänzt die normale Navigation von Minecraft-Servern. Welche Seiten erscheinen, hängt von der Software ab:

| Seite | Paper, Purpur | Vanilla | Fabric, Forge, NeoForge | Quilt |
|---|---|---|---|---|
| Plugins | ja | nein | nein | nein |
| Mods | nein | nein | ja | ja |
| Modpacks | nein | nein | ja | nein |
| Server-Software | ja | ja | ja | ja |
| Spieleinstellungen | ja | ja | ja | ja |
| Spieler | ja | ja | ja | ja |

- **Plugins** und **Mods** durchsuchen Modrinth und installieren, aktualisieren, deaktivieren und entfernen Einträge samt Pflichtbibliotheken.
- **Modpacks** installiert, aktualisiert und entfernt Modrinth-Packs. Braucht ein Pack eine andere Minecraft- oder Loader-Version, wird sie gleich mitinstalliert.
- **Server-Software** wechselt Software, Minecraft-Version und Build und wählt das passende Java-Image.
- **Spieleinstellungen** ändert die gängigen Werte der `server.properties` und zeigt die vorhandenen Welten.
- **Spieler** verwaltet Whitelist, Operatoren und Sperren und zeigt gespeicherte Werte samt Inventar.

Die Seiten verwenden Tabellen, Dialoge und Benachrichtigungen des Panels, folgen dessen Theme und liegen auf Deutsch und Englisch vor. Einige Fehlermeldungen gibt es bisher nur auf Deutsch.

**Version 0.8.0** für Pelican 1.0.1. Noch nicht für den Produktivbetrieb.

## Installation

1. Release-ZIP im Pluginmanager importieren oder `plugin.json`, `config`, `database`, `lang` und `src` nach `plugins/minecraft-manager` kopieren.
2. Im Panelverzeichnis `php artisan p:plugin:install minecraft-manager` ausführen.
3. Die Variablen unten in der Umgebung des Panels setzen, dann den Konfigurationscache leeren und die Queue-Worker mit `php artisan queue:restart` neu starten.

Die Queue-Worker auch nach jedem Update des Plugins neu starten. Sonst arbeiten sie mit dem alten Stand weiter.

| Variable | Bedeutung |
|---|---|
| `MM_PAPER_EGGS` | UUIDs der Paper-Eggs |
| `MM_PURPUR_EGG`, `MM_VANILLA_EGG`, `MM_FABRIC_EGG`, `MM_QUILT_EGG`, `MM_FORGE_EGG`, `MM_NEOFORGE_EGG` | UUIDs der übrigen Eggs |
| `QUEUE_CONNECTION` | Muss `database` sein. |

Mehrere UUIDs werden mit Komma getrennt. Eine Software ohne Eintrag wird weder erkannt noch zum Wechsel angeboten. Vorgesehen sind die Eggs aus [pelican-eggs/minecraft](https://github.com/pelican-eggs/minecraft/tree/main/java). Sie brauchen das Tag `minecraft` und eine feste Minecraft-Version wie `1.21.4`, Paper-Eggs außerdem die Variable `PROJECT=paper`. Bei `latest` bleibt der Katalog leer.

`DB_QUEUE_RETRY_AFTER` darf auf dem Standard von 90 Sekunden bleiben und muss über 80 liegen. Ältere Versionen verlangten `450`. Der Wert schadet nicht, nach einem Absturz des Workers beginnt das Zurücksetzen dann aber erst nach siebeneinhalb Minuten.

## Rechte

Besitzer und Administratoren dürfen alles. Unterbenutzer brauchen das Minecraft-Recht und die dazugehörigen Pelican-Rechte:

| Recht | Erlaubt | Zusätzlich nötig |
|---|---|---|
| `minecraft.content` | Plugins, Mods und Modpacks ändern | Dateien lesen, anlegen, ändern und löschen, Backups sehen und erstellen |
| `minecraft.software` | Software wechseln, auch durch ein Modpack | Alles aus der Zeile darüber, Startvariablen und Docker-Image ändern, Server neu installieren |
| `minecraft.settings` | Spieleinstellungen speichern | Dateien ändern |
| `minecraft.players` | Spieler verwalten | Konsolenbefehle senden |

Die Rechte werden vor jedem Arbeitsschritt erneut geprüft.

## Verhalten

- Für Änderungen an Software, Plugins und Mods muss der Server gestoppt sein. Bis zum Abschluss lehnt Wings jeden Start ab, auch den aus Zeitplänen.
- Vor jeder Änderung zeigt ein Dialog, welche Dateien betroffen sind. Ein Backup ist vorausgewählt, bei Modpacks und Softwarewechseln ist es Pflicht.
- Schlägt eine Änderung fehl, stellt das Plugin die vorherigen Dateien und die vorherige Software wieder her. Gelingt das nicht, bleibt der Server gesperrt, bis jemand den Versuch wiederholt oder ihn freigibt.
- Heruntergeladen wird nur vom Modrinth-CDN und nur mit passender SHA-512-Prüfsumme.
- Selbst hochgeladene Plugins und Mods bleiben unangetastet und stehen als „Manuell hinzugefügt“ in der Liste. Liegt dasselbe Plugin schon als eigene Datei im Ordner, wird die Installation abgelehnt. Erkannt wird das am Dateinamen, stark abweichende Namen fallen nicht auf.
- Geänderte oder gelöschte Einstellungen eines Modpacks bleiben bei Updates und beim Entfernen so, wie sie sind. Bleibt dadurch ein Ordner zurück, den das Plugin nicht kennt, lehnt es einen Softwarewechsel ab, bis der Ordner gelöscht oder verschoben ist. Wurde eine JAR-Datei verändert, bricht die Änderung ab.
- Eine Welt lässt sich nur auf neuere Minecraft-Versionen übernehmen. Zwischen verschiedenen Softwarearten geht das nur bei Paper und Purpur.

## Grenzen

- Höchstens 100 verwaltete Plugins oder Mods, 512 MiB je Datei und 2 GiB insgesamt
- Modpacks bis 6000 Dateien und nur mit Dateien vom Modrinth-CDN. Quilt-Packs werden nicht unterstützt.
- Minecraft ab 1.16.5, Purpur ab 1.17, Forge nur bis zu den 1.x-Versionen, weil das Egg für 26.x keine Startdateien anlegt
- Spieler lassen sich nur bei laufendem Server ändern. Inventare zeigen den zuletzt gespeicherten Stand und lassen sich nicht bearbeiten.
- Welten werden nur angezeigt, nicht umbenannt oder gelöscht.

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
