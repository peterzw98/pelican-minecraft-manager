# Spielerverwaltung und Inventar

Umgesetzt sind die Spielerliste aus Whitelist, OP- und Bannliste und gespeicherten Daten, die Abfrage der Online-Spieler über `list`, die Moderation über Konsolenbefehle und die Ansicht der gespeicherten Werte samt Inventar. Seit 1.0.0 kommen die Köpfe der Spieler und ihre letzten Besuche dazu. Die Besuche stammen aus `logs/latest.log` und den fünf neuesten archivierten Logs. Das Inventar sieht aus wie im Spiel und zeigt auf Wunsch Originalbilder. Live-Werte und ein Companion sind nicht umgesetzt und unten nur beschrieben.

## Was ist wirklich live?

| Quelle | Nutzbare Daten | Einschränkung |
|---|---|---|
| Serverstatus, Konsole und list | Aktuelle Namen bei eindeutig auswertbarer, frischer Antwort. Join-/Leave-Ereignisse ab Beobachtungsbeginn. | Status-Ping kann nur eine Stichprobe liefern. Loglücken, Proxys oder übersetzte Antworten machen den Status unbekannt. |
| Profildateien, usercache und Listen | Frühere UUIDs, zuletzt bekannter Name, Einträge in Whitelist, OP- und Bannlisten. | Cacheablauf oder Dateiänderung ist kein letzter Login. Namen können wechseln. |
| [Playerdata](https://minecraft.wiki/w/Player.dat_format) | Letzte gespeicherte Lebenspunkte, Hunger, XP-Level, Spielmodus, Inventar, Rüstung, Nebenhand, Endertruhe. | Online-Spieler können seit der Speicherung andere Werte haben. Bei fehlendem Feld unbekannt anzeigen. |
| [RCON](https://minecraft.wiki/w/RCON) | Direkte Antworten auf list oder unterstützte data-get-Abfragen. | Breite Konsolenrechte, schwer zuverlässig zu parsen. Keine öffentliche Freigabe. Standardmäßig aus, vorhandenen Panelkanal bevorzugen. |
| [Paper-Plugin](https://jd.papermc.io/paper/1.21.8/org/bukkit/entity/Player.html) | Strukturierte Online-Liste, Login-Ereignisse, Werte und Slots zum Abfragezeitpunkt. | Zusätzliche Installation und Pflege je API-Generation. Erst bei Bedarf. |
| Companion-Mod für Fabric, Forge oder NeoForge | Registry-IDs, modifizierte Slots und optionale Werte. | Eigener Adapter je Loader und Spielgeneration, zusätzliche Clientdaten können fehlen. Keine Voraussetzung für Vanilla. |

Ein gemeinsamer Lesevertrag liefert je Feld Wert, Quelle, Zeitpunkt und Gültigkeit. Ein möglicher Startwert für die Live-Frist ist 15 Sekunden. Danach „Status unbekannt“ anzeigen. „Offline“ nur nach bestätigtem Verlassen, vollständiger aktueller Liste oder gestopptem Server. Letzten Login nur aus belegtem Eintritt anzeigen. UUIDs serverbezogen behandeln, insbesondere bei Offline-Modus oder Proxy. Skins nur über zulässige Profilquelle mit Cache und neutralem Ersatzbild, kein externer Abruf aus dem Kundenbrowser.

## Gespeichertes Inventar

1. Weltpfad über Profil und level-name ermitteln, häufig unter world/playerdata/{uuid}.dat. Dateiformat und abweichende Speicherlayouts versionsbezogen prüfen. Bei Änderung während des Lesens einmal erneut versuchen. Kein Schreiben in Playerdata.
2. Gzip begrenzt dekomprimieren, Big-Endian-NBT mit Tiefen-, String- und Listenlimits lesen. DataVersion bestimmt den Adapter. Alte Count-/tag-Felder und neuere count-/components-Varianten getrennt testen. [PocketMine NBT](https://github.com/pmmp/NBT) erst nach Prüfung der Tag-Abdeckung übernehmen.
3. Slotnummer statt Listenposition verwenden. Im klassischen Layout 0–8 Schnellleiste, 9–35 Hauptinventar, 100–103 Rüstung, −106 Nebenhand und EnderItems 0–26. Neuere Ausrüstungsfelder getrennt abbilden. Unbekannte Mod-Slots zusätzlich als Liste erhalten.
4. Ansicht mit neun Spalten, drei Hauptreihen und separater Schnellleiste. Rüstung und Nebenhand daneben, Endertruhe als eigener Reiter. Je Slot Zahl, lesbarer Name, technische ID und zulässige Details. „Daten fehlen“ optisch von einem leeren Slot unterscheiden.

## Texturen und Grenzen

`ItemModel` zeichnet Gegenstände aus Itemdefinition, Modell und Textur, `ItemImages` lädt die Archive im Hintergrund. Die folgenden Absätze beschreiben den Plan dahinter. Ressourcenpakete werden nicht ausgewertet.

Erste Stufe ist ein lesbares Raster mit Ersatzsymbol und Item-ID. Zweite Stufe ist eine isolierte Auswertung freigegebener Ressourcenpakete und Mod-JARs als Archive, ohne Klassen zu laden. Namespace, Itemdefinition, Modell, Elternmodell und Texturebene verfolgen. Beispiele sind assets/{namespace}/items und textures/item. [Fabric dokumentiert das Zusammenspiel](https://docs.fabricmc.net/develop/items/first-item). Reihenfolge der Packs berücksichtigen, Referenzzyklen begrenzen, PNG-Abmessungen vor Dekodierung prüfen. Nur zulässige Vorschaubilder lokal nach Server, Pack-Hash, Item-ID und Modellvariante cachen.

Ein Server-JAR enthält nicht zwangsläufig Clientressourcen. Dynamische Renderer, Shader, benutzerdefinierte Modelle und vom Spieler gewählte Packs sind ohne Clientzustand nicht exakt reproduzierbar. Keine fremden Textursammlungen mitliefern oder zwischen Kunden teilen. Fehlende Nutzungsrechte oder Assets führen zur beschrifteten Ersatzdarstellung.

## Moderation

Whitelist, OP, Kick, Ban und Entsperren als getrennte Aktionen mit Zielprofil und Bestätigung. UUID auf aktuellen eindeutigen Namen abbilden, nur erlaubte Befehlsformen und begrenzte Gründe ohne Steuerzeichen akzeptieren. Ergebnis erneut lesen oder als unbestätigt markieren. Keine gleichzeitigen JSON-Änderungen bei laufendem Server. Für einen späteren Companion nur ausgehende authentisierte Meldungen mit rotierbarem Serverschlüssel, Zeitfenster und begrenzter Payload. Niemals Panelzugriff über diesen Schlüssel gewähren.
