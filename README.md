# Minecraft Manager für Pelican

Plugin für das [Pelican Panel](https://pelican.dev). Es ordnet das Menü von Minecraft-Servern neu und ergänzt eigene Seiten. Welche Seiten erscheinen, hängt von der Software ab:

| Seite | Paper, Purpur | Spigot | Vanilla | Fabric, Quilt, Forge, NeoForge | Sonstige, zum Beispiel FTB |
|---|---|---|---|---|---|
| Übersicht | ja | ja | ja | ja | ja |
| Plugins | ja | ja | nein | nein | nein |
| Mods | nein | nein | nein | ja | nein |
| Modpacks | ja, mit Softwarewechsel | nein | ja, mit Softwarewechsel | ja | nein |
| Server-Software | ja | nur Anzeige | ja | ja | nein |
| Spieleinstellungen | ja | ja | ja | ja | ja |
| Spieler | ja | ja | ja | ja | ja |

- **Übersicht** zeigt Status, Adresse, Spieler, die letzten Konsolenmeldungen, Auslastung, Plugins oder Mods, Spieleinstellungen und Backups. Starten, Stoppen, Befehle und Backups gehen direkt von dort. Ein Klick in der Serverliste öffnet diese Seite. Jeder sieht nur, was seine Rechte erlauben.
- **Menü:** Übersicht, Konsole, Spieler, Plugins oder Mods, Dateien und Backups stehen oben. Darunter folgen die Gruppen „Konfiguration“ und „Weitere“. Server anderer Spiele behalten das normale Menü.
- **Plugins** und **Mods** durchsuchen Modrinth, bei Plugins auch Hangar und auf Wunsch CurseForge, und installieren, aktualisieren, deaktivieren und entfernen Einträge samt Pflichtbibliotheken.
- **Modpacks** installiert, aktualisiert und entfernt Packs von Modrinth und CurseForge. Braucht ein Pack eine andere Minecraft- oder Loader-Version, wird sie gleich mitinstalliert. Bei Paper, Purpur und Vanilla stellt das Pack den Server auf Fabric, Quilt, Forge oder NeoForge um. Angeboten werden nur Packs für Software, deren Egg ausgewählt ist.
- **Server-Software** wechselt Software, Minecraft-Version und Build und wählt das passende Java-Image.
- **Spieleinstellungen** ändert die gängigen Werte der `server.properties`. Welten lassen sich dort aktivieren, umbenennen, löschen und aus einem zip-Archiv einspielen.
- **Sonstige Server** wie FTB oder Technic bekommen Übersicht, Menü, Spieler und Spieleinstellungen. Installation und Updates bleiben Sache ihres Eggs. Ihre Eggs wählst du im Zahnrad unter „Sonstige Minecraft-Server“ aus. Auch sie brauchen das Tag `minecraft`.
- **Spieler** verwaltet Whitelist, Operatoren und Sperren und zeigt das gespeicherte Inventar wie im Spiel, mit Herzen, Hunger, Erfahrung und Endertruhe, dazu die letzten Besuche laut Server-Log.

Die Seiten verwenden Tabellen, Dialoge und Benachrichtigungen des Panels, folgen dessen Theme und liegen auf Deutsch und Englisch vor.

**Version 1.0.13** für Pelican 1.0.1. Sollen Nutzer ihre Server selbst erstellen, ergänzt das der [Server Creator](https://github.com/peterzw98/pelican-server-creator). Was geprüft ist und was nicht, steht unter [Stand und Roadmap](docs/ROADMAP.md).

## Installation

1. Im Adminbereich unter Plugins „Von URL importieren“ wählen und `https://github.com/peterzw98/pelican-minecraft-manager/archive/refs/heads/main.zip` eintragen. Alternativ `plugin.json`, `config`, `database`, `lang` und `src` nach `plugins/minecraft-manager` kopieren.
2. Beim Plugin auf „Installieren“ klicken oder im Panelverzeichnis `php artisan p:plugin:install minecraft-manager` ausführen.
3. Beim Plugin auf das Zahnrad klicken und zu jeder Software das Egg auswählen. Ohne diese Auswahl erscheinen die Seiten des Plugins bei keinem Server.

**Update:** Gibt es eine neue Version, zeigt die Plugin-Liste das an. In den drei Punkten beim Plugin „Aktualisieren“ wählen. Dieselbe Adresse noch einmal zu importieren geht auch. Wer Dateien kopiert, wiederholt Schritt 2. Vorher müssen laufende Änderungen abgeschlossen sein.

**Backups:** Modpacks, Softwarewechsel und das Löschen von Welten brauchen einen freien Backup-Platz. Pelican legt Server ohne Angabe mit einem Backup-Limit von 0 an, dann werden diese Änderungen abgelehnt. Außerdem erlaubt Pelican standardmäßig nur zwei Backups in zehn Minuten.

Nach einem Update des Plugins oder geänderten Variablen starten die Queue-Worker von selbst neu, sobald jemand das Panel aufruft. Dafür müssen Panel und Worker denselben Cache nutzen, und ein Dienst wie systemd oder Supervisor muss beendete Worker wieder starten. Das offizielle Docker-Image erledigt beides. Mit `php artisan queue:restart` geht es weiterhin von Hand.

| Variable | Bedeutung |
|---|---|
| `MM_PAPER_EGGS` | UUIDs der Paper-Eggs |
| `MM_PURPUR_EGG`, `MM_SPIGOT_EGG`, `MM_VANILLA_EGG`, `MM_FABRIC_EGG`, `MM_QUILT_EGG`, `MM_FORGE_EGG`, `MM_NEOFORGE_EGG` | UUIDs der übrigen Eggs |
| `MM_MISC_EGGS` | UUIDs sonstiger Minecraft-Eggs, die nur das neue Design bekommen |
| `MM_CURSEFORGE_KEY` | Eigener API-Schlüssel für CurseForge, optional |
| `MM_ITEM_IMAGES` | `true` lädt Originalbilder der Gegenstände von Mojang und aus den Mods des Servers, Standard ist `false` |
| `MM_CURSEFORGE_MIRROR` | `true` erlaubt CurseForge ohne Schlüssel über einen öffentlichen Spiegel, Standard ist `false` |
| `QUEUE_CONNECTION` | Muss `database` sein. |

Die Eggs, den CurseForge-Schlüssel und die Bilder der Gegenstände stellst du im Adminbereich unter Plugins über das Zahnrad ein. Pelican speichert sie in der `.env` des Panels. Ist ein Wert schon in der Umgebung des Containers gesetzt, gilt dieser und das Feld ist gesperrt. `MM_CURSEFORGE_MIRROR` und `QUEUE_CONNECTION` lassen sich nur in der Umgebung setzen, danach den Konfigurationscache leeren.

Stehen die Variablen nur in der Datei `.env`, darf das Panel keinen Konfigurationscache verwenden (`php artisan config:cache` oder `optimize`). Laravel liest die Datei dann nicht mehr, und alle Seiten des Plugins verschwinden. `php artisan config:clear` behebt das. Das offizielle Docker-Image legt keinen solchen Cache an.

Mehrere UUIDs werden mit Komma getrennt. Eine Software ohne Eintrag wird weder erkannt noch zum Wechsel angeboten. Vorgesehen sind die Eggs aus [pelican-eggs/minecraft](https://github.com/pelican-eggs/minecraft/tree/main/java). Sie brauchen das Tag `minecraft` und eine feste Minecraft-Version wie `1.21.4`, Paper-Eggs außerdem die Variable `PROJECT=paper`. Bei `latest` bleibt der Katalog leer. Das gilt auch für Spigot, dort steht die Version in `DL_VERSION`.

`DB_QUEUE_RETRY_AFTER` darf auf dem Standard von 90 Sekunden bleiben und muss über 80 liegen. Ältere Versionen verlangten `450`. Der Wert schadet nicht, nach einem Absturz des Workers beginnt das Zurücksetzen dann aber erst nach siebeneinhalb Minuten.

### CurseForge

Ohne eine der beiden Variablen bleibt CurseForge ausgeblendet.

- **Mit Schlüssel** fragt das Plugin die offizielle API. Einen Schlüssel gibt es in der [CurseForge-Konsole](https://console.curseforge.com/). Er gehört in einfache Anführungszeichen, weil er `$` enthält: `MM_CURSEFORGE_KEY='…'`. Gesendet wird er nur an `api.curseforge.com` und `edge.forgecdn.net`.
- **Ohne Schlüssel** dient der Spiegel `api.curse.tools`. Den betreibt ein Dritter mit eigenem Schlüssel. Er kann ausfallen, und die [CurseForge-Bedingungen](https://support.curseforge.com/en/support/solutions/articles/9000207405-curse-forge-3rd-party-api-terms-and-conditions) untersagen den Zugriff über Proxys. Außerdem hat CurseForge [angekündigt](https://blog.curseforge.com/introducing-api-key-authentication-for-curseforge-file-downloads/), auch für Downloads einen Schlüssel zu verlangen. Für den Dauerbetrieb ist der eigene Schlüssel der richtige Weg.

Steht im Reiter CurseForge „Derzeit nicht erreichbar“, zuerst den Schlüssel prüfen.

## Rechte

Besitzer und Administratoren dürfen alles. Unterbenutzer brauchen das Minecraft-Recht und die dazugehörigen Pelican-Rechte:

| Recht | Erlaubt | Zusätzlich nötig |
|---|---|---|
| `minecraft.content` | Plugins, Mods und Modpacks ändern | Dateien lesen, anlegen, ändern und löschen, Backups sehen und erstellen |
| `minecraft.software` | Software wechseln, auch durch ein Modpack | Alles aus der Zeile darüber, Startvariablen und Docker-Image ändern, Server neu installieren |
| `minecraft.settings` | Spieleinstellungen speichern, Welten ändern | Dateien und deren Inhalt lesen, Dateien ändern, für Welten zusätzlich `minecraft.content` und alles aus dessen Zeile |
| `minecraft.players` | Spieler verwalten | Dateien und deren Inhalt lesen, Konsolenbefehle senden |

Die Rechte werden vor jedem Arbeitsschritt erneut geprüft. Die Übersicht braucht kein eigenes Recht, ihre Teile richten sich nach den vorhandenen Pelican-Rechten.

## Verhalten

- Für Änderungen an Software, Plugins, Mods und Welten muss der Server gestoppt sein. Bis zum Abschluss lehnt Wings jeden Start ab, auch den aus Zeitplänen.
- Vor jeder Änderung zeigt ein Dialog, welche Dateien betroffen sind. Ein Backup ist vorausgewählt, bei Modpacks, Softwarewechseln und beim Löschen einer Welt ist es Pflicht. Diese Backups enthalten alle Dateien, auch die in `.pelicanignore` genannten.
- Hat das Löschen einer Welt begonnen, lässt es sich nicht mehr zurücknehmen. Die Welt gibt es dann nur noch im Backup.
- Schlägt eine Änderung fehl, stellt das Plugin die vorherigen Dateien und die vorherige Software wieder her. Gelingt das nicht, bleibt der Server gesperrt, bis jemand den Versuch wiederholt oder ihn freigibt.
- Ist der Node beim Entsperren gerade nicht erreichbar, versucht es das Plugin bis zu einen Tag lang alle 30 Sekunden erneut.
- Heruntergeladen wird nur von den Servern von Modrinth, Hangar und CurseForge und nur mit passender Prüfsumme. Modrinth liefert SHA-512, Hangar SHA-256, CurseForge nur das schwächere SHA-1.
- Plugins und Mods, die eine neuere Java-Version als die des Servers brauchen, werden vor der Installation abgelehnt. Die Kataloge nennen sie nicht, deshalb liest das Plugin sie aus der Datei. Nicht geprüft werden Mods innerhalb eines Modpacks, Archive mit mehr als 20000 Dateien und Server, deren Docker-Image die Java-Version nicht im Namen trägt.
- Braucht eine Mod eine Bibliothek, die schon aus einem anderen Katalog installiert ist, wird diese verwendet. Fehlt für Quilt eine Bibliothek wie Fabric API, nimmt das Plugin die Ausgabe für Fabric. Dieselbe Mod aus zwei Katalogen wird abgelehnt. Erkannt wird das an Titel und Dateiname.
- Selbst hochgeladene Plugins und Mods bleiben unangetastet und stehen als „Manuell hinzugefügt“ in der Liste. Liegt dasselbe Plugin schon als eigene Datei im Ordner, wird die Installation abgelehnt. Erkannt wird das am Dateinamen, stark abweichende Namen fallen nicht auf.
- Geänderte oder gelöschte Einstellungen eines Modpacks bleiben bei Updates und beim Entfernen so, wie sie sind. Bleibt dadurch ein Ordner zurück, den das Plugin nicht kennt, lehnt es einen Softwarewechsel ab, bis der Ordner gelöscht oder verschoben ist. Wurde eine JAR-Datei verändert, bricht die Änderung ab.
- Eine Welt zum Einspielen kommt zuerst unter „Dateien“ als zip in den Hauptordner des Servers. Das Plugin entpackt sie in einen leeren Ordner und übernimmt sie nur, wenn genau eine Welt darin liegt. Archive mit Pfaden oder Verknüpfungen, die aus dem Ordner herausführen, werden vorher abgelehnt.
- Bietet der Autor eines CurseForge-Packs kein nutzbares Serverpaket an, verwendet das Plugin das Pack für Spieler und lässt die Mods weg, die als reine Spielermods bekannt sind. Der Dialog weist darauf hin. Bleibt eine unbekannte übrig, startet der Server unter Umständen nicht.
- Köpfe der Spieler lädt das Panel mit deren UUID von Mojang.
- Stellt ein Modpack einen Server mit Paper, Purpur oder Vanilla um, wandern Welten, Plugins und unbekannte Ordner in einen Ordner wie `old-paper-20261227-153000`. Der Server beginnt mit einer neuen Welt. Schlägt die Installation fehl, kommen die Ordner zurück, sobald die alte Software wieder installiert ist. Gelingt auch das nicht, bleiben sie bis zum nächsten Versuch in diesem Ordner. Verknüpfungen (Symlinks) im Hauptordner und Server mit Welt, deren Version auf `latest` steht, werden vorher abgelehnt. Für den Weg zurück zu Paper das Modpack entfernen, die neue Welt löschen, die Software wechseln und die Ordner im Dateimanager wieder in den Hauptordner verschieben.
- Eine Welt lässt sich nur auf neuere Minecraft-Versionen übernehmen. Zwischen verschiedenen Softwarearten geht das nur bei Paper und Purpur.

## Grenzen

- Wer online ist, erfährt die Übersicht über die Statusabfrage des Spiels. Das Panel muss die Adresse des Servers dafür erreichen. Der Server nennt höchstens zwölf Namen und bei `hide-online-players=true` gar keine. Mit `enable-status=false` fehlt auch die Anzahl.
- Updates zeigen Übersicht und Menü nur für Plugins und Mods, die über das Plugin installiert wurden. Das Ergebnis wird 30 Minuten gemerkt.
- Spigot lässt sich nicht über „Server-Software“ wechseln, weil das Egg es bei jeder Installation neu baut. Der Katalog zeigt nur Plugins, die für Spigot oder Bukkit freigegeben sind.
- Das Menü hängt von der Menüverwaltung des Panels ab. Nach einem größeren Panel-Update kann eine Anpassung nötig sein.
- Höchstens 100 verwaltete Plugins oder Mods, 512 MiB je Datei und 2 GiB insgesamt
- Modpacks bis 12000 Dateien. Modrinth-Packs nur mit Dateien von Modrinth. Skripte aus Packs werden nicht ausgeführt.
- Quilt-Server bekommen immer den neuesten Loader, weil das Egg keinen anderen anbietet.
- Verbietet ein Autor bei CurseForge den Download durch andere Programme, lehnt das Plugin ab. Dasselbe gilt für Plugins, die Hangar nur auf eine fremde Seite verlinkt.
- Nur stabile Releases. Gibt es ein Plugin, eine Mod oder eine Pflichtbibliothek nur als Beta, lässt sie sich nicht installieren. Verlangt eine Mod eine bestimmte ältere Fassung einer Bibliothek, wird sie neben der neuen abgelehnt.
- Minecraft ab 1.16.5, Purpur ab 1.17, Forge zusätzlich 1.12.2. Dafür gibt es nur Builds ab 14.23.5.2860, weil ältere die Sicherheitslücke Log4Shell haben. Modpacks für einen älteren Build bekommen 14.23.5.2860. Einige Purpur-Versionen fehlen in der Auswahl, zurzeit 1.17, 1.18, 1.19, 1.20, 1.21, 1.21.1 und 26.4, weil das Egg dafür stillschweigend die neueste Version installiert. Läuft ein Server schon mit einer davon, sollte er nicht neu installiert werden. Das Plugin lehnt Softwarewechsel dort ab, weil es sie nicht zurücksetzen könnte.
- Spieler lassen sich nur bei laufendem Server ändern. Inventare zeigen den zuletzt gespeicherten Stand und lassen sich nicht bearbeiten.
- Weltarchive bis 2 GiB und nur als zip. Prüfen und Entpacken dürfen je gut eine Minute dauern. Größere Welten gehören per SFTP auf den Server.
- Bilder der Gegenstände gehören Mojang und den Mod-Autoren und liegen dem Plugin nicht bei. Ohne den Schalter im Zahnrad erscheinen nur Namen. Mit ihm fehlen Bilder für Gegenstände, die Mods mit eigenem Code zeichnen, und für wenige aus dem Spiel, etwa Drachenkopf und verzierter Krug. Muster auf Schilden und Bannern, eigene Spielerköpfe, Verzauberungen, Haltbarkeit und Zusatzplätze von Mods erscheinen nicht. Die Namen sind englisch. Köpfe und Figuren gibt es nur für Spieler mit Minecraft-Konto.

## Tests

```sh
sh tests/panel.sh               # mit Podman
ENGINE=docker sh tests/panel.sh # mit Docker
```

Der Befehl startet das offizielle Panel-Image ohne Netzwerk in einem Wegwerf-Container und prüft Logik, Rechte und Darstellung mit simulierten Antworten von Wings, Modrinth und CurseForge. Die Prüfungen mit echtem Wings stehen im [Testprotokoll](docs/LAB.md).

## Dokumentation

[Architektur](docs/ARCHITECTURE.md) · [Sicherheit](docs/SECURITY.md) · [Entscheidungen](docs/DECISIONS.md) · [Eggs](docs/EGG_STRATEGY.md) · [Anbieter](docs/API_PROVIDERS.md) · [Stand und Roadmap](docs/ROADMAP.md)

Diese Dokumente beschreiben auch geplante Funktionen.

## Lizenz

[GPL-3.0-only](LICENSE)
