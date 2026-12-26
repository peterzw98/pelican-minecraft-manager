# Architektur zur Freigabe

**Architektur freigegeben.** Das hybride Egg-Modell beginnt mit einem lesenden Paper-Profil. Der aktuelle Stand ist im [README](../README.md) dokumentiert.

| Nr. | Entscheidung | Begründung und Folge |
|---|---|---|
| 01 | Eigenständiges Pelican-Plugin für Java Edition | Gemeinsames Eigentums- und Wiederherstellungsmodell. Vorhandene Projekte gezielt wiederverwenden, wenn Lizenz und Schnittstelle passen. |
| 02 | Hybridmodell C mit bestehenden Eggs | Normale JAR-Wechsel bleiben im freigegebenen Profil. Für Spezialfälle gibt es getrennte Profile. Automatische Egg-Importe und privilegierte Wechsel entfallen zunächst. |
| 03 | Pelican als einzige Verwaltungsinstanz | Filament, bestehende Benutzerrechte, Queue, Cache, Datenbank und Wings-Anbindung nutzen. Versionsabhängigkeiten im Adapter testen. |
| 04 | Paper und Modrinth als erster Praxistest | Kleiner vollständiger Ablauf mit Abhängigkeiten, Sicherung und Wiederanlauf vor komplexen Installern. |
| 05 | Kompatibilität nur bei positivem Nachweis | Unklare Releases fehlen im Katalog. Das reduziert die Auswahl und vermeidet falsche Installationsversprechen. Seit 0.5.0 filtert der Katalog nach den Angaben im Modrinth-Suchindex. Das konkrete Release wird erst beim Öffnen des Installationsdialogs geprüft. |
| 06 | Risikogestufte Sicherung | Reversible Änderungen mit optionaler Sicherung. Bei möglicher Weltänderung erzwingt der Manager ein geprüftes Backup oder blockiert. |
| 07 | Gespeicherte Inventare zuerst | Ohne zusätzliche Serverkomponente nutzbar. Live-Werte und spezielle Mod-Darstellung später je Quelle qualifizieren. |
| 08 | GPL-3.0-only als Lizenzvorschlag | Passt zur geplanten offenen Entwicklung und zu möglichen GPLv3-Komponenten. Vor Veröffentlichung bestätigen. |

## Umfang der Freigabe

Beginn mit P0 bis P2 der [Roadmap](ROADMAP.md) in einer isolierten Testumgebung. Die hier gewählten Versionsstände sind Testziele. Vor dem ersten Eingriff sind tatsächliche Panel- und Wings-Version, verwendetes Egg, verfügbare Java-Images, Queue und Sicherungsziel festzustellen.

Nicht umfasst sind eine Veröffentlichung, ein Eingriff in Kundensysteme, das Akzeptieren fremder Verträge oder der Einsatz kostenpflichtiger Anbieter. Bleibt die sichere Dateiübertragung, Rechteprüfung oder Wiederherstellung im Test ungeklärt, endet die erste Lieferung beim lesenden Umfang.

## Wann die Entscheidung neu bewertet wird

- Ein bestehendes Projekt bietet separat nutzbare, getestete Installationslogik mit denselben Schutzregeln. Dann diesen Teil übernehmen oder upstream beitragen.
- Der Betreiber nutzt ausschließlich spezialisierte Eggs. Dann zunächst nur vorhandene Profile freigeben und Softwarewechsel gesondert bewerten.
- Live-Inventare werden zur Startvoraussetzung. Dann vor der Umsetzung die unterstützten Servertypen und den Companion-Betrieb verbindlich begrenzen.
