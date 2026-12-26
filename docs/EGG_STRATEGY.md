# Egg-Strategie

Dieses Dokument beschreibt die Abwägung vor der Umsetzung. Seit 0.8.0 wechselt das Plugin auf das Egg der Zielsoftware und führt dessen Installer aus, siehe [Entscheidung 09](DECISIONS.md). Fingerabdrücke der Eggs werden nur zwischen Vorschau und Ausführung verglichen.

Ein Egg definiert unter anderem Startbefehl, Variablen, Images und Installationsablauf. Ein Profil beschreibt hier nur, welche dieser vorab geprüften Möglichkeiten der Manager für eine Software nutzen darf. Es gibt keine vom Kunden programmierbaren Profile.

| Kriterium | A · ein universelles Egg | B · Egg pro Wechsel ersetzen | C · geprüfte Profile und Spezial-Eggs |
|---|---|---|---|
| Wartung | Ein Einstieg, zunehmend verzweigtes Skript | Viele fremde Revisionen und Variablen | Kleine Profilmatrix mit expliziten Tests |
| Pelican und Wings | Standardstart, eigener Installer | Mapping und Reinstall-Verhalten pro Paar zu prüfen | Standardoperationen im selben Egg, Sonderfälle separat |
| Java und Images | Große erlaubte Bildauswahl | Ziel-Egg kann andere Images und Defaults verlangen | Schnittmenge von Profil, Egg und Node |
| Installation | JAR einfach, Argumentdateien aufwendig | Herstellerspezifische Skripte vorhanden | JAR direkt, komplexe Installer isoliert |
| Datenverlust | Falsche Bereinigung kann alle Varianten treffen | Reinstall und Pfadwechsel besonders kritisch | Änderungen über Dateiliste, Sicherung und Sperre |
| Rechte | Wenig Verwaltungsrechte, mächtiges Skript | Egg-Zuordnung erfordert privilegierten Pfad | Kunden nur im freigegebenen Profilbereich |
| Updates | Jede Änderung betrifft alle Nutzer | Abweichungen zwischen Eggs | Revisionen getrennt ausrollen und zurücknehmen |
| Migration | Bestehende Server müssen angepasst werden | Variablen und Startparameter je Wechsel umsetzen | Bestehendes passendes Egg behalten |
| Weitere Loader | Sonderfälle häufen sich | Neues Egg genügt nur bei bekanntem Mapping | Neues Profil, Spezial-Egg nur bei Bedarf |

## Auswahl C mit kleinem Einstieg

Zunächst ein vorhandenes freigegebenes Java-Egg mit festem JAR-Start für Paper. Für Vanilla und Purpur dasselbe Egg nur dann verwenden, wenn Startbefehl, Installations- und Updateverhalten passen. Kein neues universelles Egg im ersten Schritt. Fabric hat einen eigenen Launcher. Forge und NeoForge können Bibliotheken und Argumentdateien benötigen. Sie erhalten getrennte Profile auf geeigneten [Eggs](https://github.com/pelican-eggs/minecraft/tree/main/java). Quilt separat testen.

Ein Profil bindet lokale Egg-ID und geprüften Fingerabdruck der relevanten Felder an Software, MC-Bereich, Java-Liste, erlaubte Images, Variablen, Startform, verwaltete Pfade, Bereitschaftstest und erlaubte Übergänge. Keine Remote-Aktualisierung von Egg-Skripten. Änderungen am Fingerabdruck sperren Schreibzugriffe bis zur erneuten Prüfung.

## Bestand und Wechsel

1. Betreiber ordnet das Egg zu. Ein Minecraft-Tag allein gewährt keine Rechte. Vorhandene Startvariable, JAR-Hash, Loader, Version, Weltpfad und Java-Image nur lesend erfassen. Bei Widerspruch bleibt die Diagnose sichtbar, Installation gesperrt.
2. Bestehende Dateien nach bestätigter Zuordnung importieren. Manuell geänderte Dateien bleiben fremd. Bei parallelem Modrinth-Plugin genau einen schreibenden Manager je Server zulassen.
3. Beispiel Paper → Purpur bei gleicher Spielversion. Weltenlayout und Plugins prüfen, neue Datei separat bereitstellen, alten Stand sichern, Startziel wechseln. Inkompatible Plugins zur Prüfung auflisten. Keine stillen Löschungen.
4. Beispiel Paper → Vanilla. Unterschiedliche Dimensionsordner können Nether und Ende scheinbar verschwinden lassen. Ohne geprüfte Migration blockieren. Ebenso Welt-Downgrades und das Entfernen weltrelevanter Mods ohne Migrationspfad.
5. Erfordert das Ziel ein anderes Egg, endet der Kundenablauf mit einer verständlichen Begründung. Betreiber kann später auf einer Kopie Variablen, Limits, Mounts, Ports, Ressourcen und Start prüfen. Erst nach Restore-Probe und Abnahme umschalten. Alte Instanz bis zur Abnahme gestoppt erhalten.

Kein pauschaler Reinstall. Dessen Wirkung hängt vom jeweiligen Skript ab. Automatisches Umschalten zwischen Eggs bleibt eine eigene spätere Entscheidung.
