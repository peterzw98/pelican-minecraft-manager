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
| 09 | Softwarewechsel über das Egg der Zielsoftware und dessen Installer (0.8.0) | Ersetzt die Zurückhaltung aus Nr. 02 und aus der [Egg-Strategie](EGG_STRATEGY.md). Der Betreiber legt die erlaubten Eggs in der Umgebung fest. Vorher entsteht ein Backup, bei einem Fehler kehren Egg, Variablen, Image und Dateien zurück. |
| 10 | Startsperre über die Serverkonfiguration (0.8.0) | Wings fragt das Panel vor jedem Start. Während einer Änderung meldet das Plugin den Server dort als gesperrt. Dateizugriffe per SFTP verhindert das nicht. |
| 11 | Eigene Rechte für Unterbenutzer (0.8.0) | Vier Rechte in der Gruppe `minecraft`, jeweils zusätzlich zu den passenden Pelican-Rechten. |
| 12 | Kein Welt-Downgrade, Welten nur zwischen Paper und Purpur (0.8.0) | Minecraft kann neuere Welten nicht mit älteren Versionen öffnen. Zwischen anderen Softwarearten unterscheiden sich Weltordner und Inhalte. |
| 13 | Plugin-Packs für Paper entfallen (0.8.0) | Modpacks gibt es nur für Mod-Loader. Bereits installierte Plugins aus solchen Packs bleiben als einzelne Plugins erhalten. |
| 14 | CurseForge mit eigenem Schlüssel, sonst Spiegel nach Freigabe (0.9.0) | Vom Auftraggeber so gewählt. Der Spiegel `api.curse.tools` ist abgeschaltet, bis der Betreiber ihn erlaubt, weil er am Schlüssel eines Dritten hängt und den Bedingungen von CurseForge widersprechen kann. |
| 15 | SHA-1 für CurseForge (0.9.0) | CurseForge veröffentlicht nichts Stärkeres. Dateien kommen nur per HTTPS von den Servern von CurseForge. Bei Modrinth bleibt SHA-512 Pflicht. |
| 16 | CurseForge-Packs nur als Serverpaket (0.9.0) | Das Clientpack nennt weder Prüfsummen noch, welche Mods auf den Server gehören. Minecraft- und Loader-Version stammen aus dem Manifest des Clientpacks. |
| 17 | Ausnahme zu Nr. 05 für CurseForge (0.9.0) | Es gibt dort keine verlässliche Angabe zur Serverunterstützung. Als reine Clientdateien markierte Versionen werden abgelehnt, Dateien ohne Angabe zugelassen. |
| 18 | Java-Version aus der Datei lesen (0.9.1) | Weder Modrinth noch CurseForge nennt sie. Bei Plugins und Fabric zählt die Hauptklasse, sonst die häufigste Version der ersten Klassen. Ist nichts erkennbar, wird installiert wie bisher. |
| 19 | Welten nur aus zip-Archiven, deren Verzeichnis vorher geprüft ist (1.0.0) | Wings folgt beim Entpacken `../` und Verknüpfungen und überschreibt damit Dateien des Servers. Bei zip steht das Verzeichnis am Ende und lässt sich vorab streng prüfen, bei tar.gz nicht. Seit 1.0.1 werden auch Dateien abgelehnt, die zugleich tar sind, weil Wings das Format errät. |
| 20 | CurseForge-Packs auch ohne Serverpaket (1.0.0) | Ersetzt Nr. 16 für Packs ohne nutzbares Serverpaket. Reine Spielermods werden über die Angaben von CurseForge und Modrinth erkannt. Gesperrte Dateien kommen nur dann von Modrinth, wenn sie dort mit gleicher Prüfsumme liegen, sonst wird das Pack abgelehnt. |
| 21 | Hangar als zweite Pluginquelle (1.0.0) | Betrieben vom Paper-Team, liefert SHA-256. Nur Releases im Kanal „Release“ und nur Dateien, die Hangar selbst ausliefert. |
| 22 | Köpfe direkt von Mojang, keine Bilder der Gegenstände (1.0.0) | Kein weiterer Dienst erfährt, wer auf dem Server spielt. Die Texturen der Gegenstände dürfen nicht weiterverbreitet werden. |
| 23 | Purpur-Versionen ausblenden, die Teil eines anderen Versionsnamens sind (1.0.1) | Das Egg erkennt sie nicht eindeutig und installiert dann die neueste Version. Eine Welt würde dadurch unwiderruflich angehoben. |
| 24 | Pflichtbackups ohne `.pelicanignore` (1.0.1) | Steht die Welt dort, wäre das Backup vor dem Löschen wertlos. Dafür werden diese Backups größer. |
| 25 | Bibliotheken für Fabric auch auf Quilt (1.0.1) | Fabric API erscheint bei Modrinth nicht für Quilt. Es gilt nur für Pflichtbibliotheken und nur, wenn es keine Ausgabe für Quilt gibt. |
| 26 | Bilder der Gegenstände auf Wunsch des Betreibers, ersetzt den zweiten Teil von 22 | Das Plugin enthält keine fremden Bilder. Das Panel lädt sie von Mojang und liest die Mods auf dem Server. Bilder aus Mods gelten nur für ihren Server, weil dessen Besitzer dort beliebige Dateien ablegen kann. |

## Umfang der Freigabe

Beginn mit P0 bis P2 der [Roadmap](ROADMAP.md) in einer isolierten Testumgebung. Die hier gewählten Versionsstände sind Testziele. Vor dem ersten Eingriff sind tatsächliche Panel- und Wings-Version, verwendetes Egg, verfügbare Java-Images, Queue und Sicherungsziel festzustellen.

Nicht umfasst sind eine Veröffentlichung, ein Eingriff in Kundensysteme, das Akzeptieren fremder Verträge oder der Einsatz kostenpflichtiger Anbieter. Bleibt die sichere Dateiübertragung, Rechteprüfung oder Wiederherstellung im Test ungeklärt, endet die erste Lieferung beim lesenden Umfang.

## Wann die Entscheidung neu bewertet wird

- Ein bestehendes Projekt bietet separat nutzbare, getestete Installationslogik mit denselben Schutzregeln. Dann diesen Teil übernehmen oder upstream beitragen.
- Der Betreiber nutzt ausschließlich spezialisierte Eggs. Dann zunächst nur vorhandene Profile freigeben und Softwarewechsel gesondert bewerten.
- Live-Inventare werden zur Startvoraussetzung. Dann vor der Umsetzung die unterstützten Servertypen und den Companion-Betrieb verbindlich begrenzen.
