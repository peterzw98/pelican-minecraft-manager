# Machbarkeit und priorisierte Roadmap

## Stand am 26.12.2026, Version 0.7.0

| Phase | Stand | Was fehlt |
|---|---|---|
| P0 Integration | Fertig | Fremdspiel nur im Filtertest geprüft, nicht mit echtem Server |
| P1 Lesen | Fertig | Nichts Wesentliches |
| P2 Plugins | Weitgehend fertig | Tests für vollen Datenträger, Rechteentzug und abgestürzten Worker mitten im Schreiben. Ein Update auf eine neuere Version lief zuletzt in 0.2.0. |
| P3 Software | Teilweise | Wechsel des Paper-Builds und der Spielversion, Vanilla, Purpur, Java-Auswahl, Konfiguration und Weltübersicht |
| P4 Mods und Packs | Teilweise | Andere Loader- und Spielversionen, geänderte Konfigurationen erhalten, Quilt und NeoForge |
| P5 Spieler | Nicht begonnen | Alles |
| P6 Ausbau | Nicht begonnen | Alles |

### Nächste Schritte nach Nutzen

1. **Loader-Version des Modpacks übernehmen.** Von zwölf beliebten Forge-Packs ließ sich eines installieren. Zehn scheiterten daran, dass Minecraft- oder Loader-Version nicht exakt passten.
2. **Weitere Minecraft-Versionen für Fabric und Forge.** Bisher ist 1.21.1 fest eingebaut.
3. **Geänderte Konfigurationen bei Pack-Updates erhalten.** Laut Code bricht ein Update ab, sobald der Server oder Betreiber eine mitgelieferte Datei geändert hat.
4. **Grenze von acht Einträgen und 32 MiB anheben.** Dafür muss die Prüfung Dateien blockweise statt vollständig im Speicher lesen.
5. **Server während einer Änderung gegen Starten sperren** und nach einem Schreibfehler automatisch zurückrollen.
6. **Rechte für Unterbenutzer.** Bisher darf nur der Besitzer ändern.
7. **P3 abschließen,** danach P5 beginnen.

Vor einem Produktiveinsatz sollten mindestens Punkt 5 und die offenen Fehlertests aus P2 erledigt sein.

## Machbarkeit

Die Reihenfolge richtet sich nach Risiko und prüfbarem Kundennutzen. Die Architektur ist freigegeben. Der aktuelle Fortschritt steht im [README](../README.md). Aufwand ist relativ angegeben. Ohne Testinstallation wären konkrete Terminzusagen spekulativ.

| Funktion | Machbarkeit | Wesentliche Grenze |
|---|---|---|
| Dashboard, Konsole, Dateien und Backups | Hoch, klein | Native Seiten und Tenant-Zugriff versionsbezogen prüfen |
| Versionen, Builds, Java-Vorschlag | Hoch für dokumentierte Quellen, mittel | Kein universelles Versionsschema, schwache oder fehlende Prüfsummen |
| Vanilla, Paper, Purpur | Hoch mit passendem Profil, mittel | Images, Weltlayout und Downloadvertrauen |
| Fabric, Quilt | Mittel | Launcher, Bibliotheken, Installer und Kompatibilitätsmatrix |
| Forge, NeoForge, Spigot | Bedingt, groß | Sicherer Installer- oder Buildkontext und Startargumente |
| Suche, Bilder, Beschreibungen, Filter | Hoch, mittel | Nutzungsrechte, Rate-Limits, unvollständige Versionsangaben |
| Ein-Klick-Installation, Abhängigkeiten, Aktivieren, Entfernen, Updates | Hoch bei vollständigen Metadaten, sonst eingeschränkt | Konflikte, gemeinsam genutzte Dateien und manuelle Änderungen |
| Modrinth-Packs und Updates | Mittel bis groß | Serveranteil, Überschreibungen und Weltmigration |
| CurseForge, FTB, weitere Quellen | Bedingt | Zugang, Serverpakete und Anbieterbedingungen |
| Online-Status, Historie, Skin und UUID | Mittel | Keine vollständige rückwirkende Login-Historie aus Dateien |
| Gespeicherte Werte, Rüstung, Inventar und Endertruhe | Mittel | Versionsadapter, fehlende Tags und zusätzliche Mod-Slots |
| Live-Werte und vollständige Spielerliste | Bedingt, groß | Verlässliche Live-Quelle je Servertyp nötig |
| Mod-Texturen | Teilweise machbar, groß | Fehlende Clientressourcen, dynamische Modelle und Rechte |
| Whitelist, OP, Kick, Ban und Spielmodus | Hoch für geprüfte Befehle, mittel | Zielidentität, Einzelrechte und Rückmeldung |
| Welten, Konfiguration und Migration | Lesend hoch, schreibend bedingt | Dimensionspfade, externe Daten und konkurrierende Änderungen |
| Backup und Rollback | Für abgegrenzte Dateien gut, systemweit bedingt | Ein Dateibackup allein sichert keine externen Datenbanken und Panelwerte |

## Reihenfolge nach Freigabe

| Phase | Ergebnis | Bedingung für die nächste Phase |
|---|---|---|
| P0 · Integration | Wegwerf-Testumgebung mit Panel 1.0.1, Wings 1.0.0, [Paper-Egg](https://github.com/pelican-eggs/minecraft/blob/main/java/paper/egg-paper.yaml), zweitem Server und Fremdspiel. | Native Rechte, Binärtransfer, Queue, Dateitausch und Backup-Restore getestet. Bei ungeeignetem Transferweg Schreibbetrieb zurückstellen. |
| P1 · Lesen | Serverbereich, Profilprüfung, Dashboard, native Links, Modrinth-Suche und installierte Dateien. | Unbekanntes Egg bleibt unverändert. Kein Fremdzugriff per Direktaufruf. Nur gemeinsam passende Versionen sichtbar. |
| P2 · Erster nutzbarer Umfang | Eine Paper-Erweiterung samt Pflichtabhängigkeit installieren, aktualisieren, deaktivieren, reaktivieren und entfernen. | Doppelauftrag, Rechteentzug, verlorene Verbindung, voller Datenträger und Wiederanlauf getestet. Fremde Dateien bleiben bytegleich. |
| P3 · Software | Paper-Buildwechsel, anschließend Vanilla und Purpur auf geeigneten Profilen. Java-Auswahl, Konfiguration und Weltübersicht. | Ungeeignetes Image und Downgrade gesperrt. Sicherung auf Kopie wiederhergestellt. Welten und Dimensionen nach Neustart geprüft. |
| P4 · Mods und Packs | Fabric, Modrinth-Mods und ein serverfähiges mrpack inklusive Versionswechsel. Danach Quilt, Forge und NeoForge einzeln qualifizieren. | Clientdateien ausgeschlossen, Override-Reihenfolge korrekt, lokale Konfiguration erhalten. Keine ungeprüfte Skriptausführung. |
| P5 · Spieler | Profil, belegter Status, NBT-Raster, Ersatzbilder und einzeln autorisierte Moderation. | Mehrere Datenversionen, beschädigte Dateien, Offline-Modus, fehlende Rechte und veraltete Daten getestet. |
| P6 · Ausbau | Hangar, genehmigte Packquellen, Spigot-Build, Companion und Texturauflösung nach Bedarf. | Je Quelle Nutzungsprüfung und Vertragstests. Je Companion messbarer Mehrwert gegenüber gespeichertem Stand. |

## Querschnittstests für jede Freigabe

- Matrix aus Eigentümer, lesendem Subuser, Installationsberechtigtem und fremdem Benutzer. Zusätzlich entzogenes Recht nach Einreihung testen.
- Katalogtests mit festgehaltenen Beispieldaten für fehlende Hashes, Projekt-Tags ohne passendes Release, Konflikt, Zyklus, 429, Zeitüberschreitung und Schemaänderung.
- Dateitests mit kontrollierten ungültigen Archiven, Links, kollidierenden Namen und Grenzwerten. Bei Ablehnung keine Änderung außerhalb der isolierten Testfläche.
- Worker vor und nach jedem schreibenden Schritt anhalten. Nach Wiederanlauf genau einen nachvollziehbaren Endzustand oder gesperrte manuelle Wiederherstellung verlangen.
- Freigabeprotokoll mit Panel-, Wings-, Egg-, Image- und Profilversion, Ergebnissen der [Bedientests](UX_TESTS.md) und Restore-Probe. Neue Kombinationen zunächst nur lesend zulassen.
