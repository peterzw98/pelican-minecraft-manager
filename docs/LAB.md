# Testprotokoll 0.2.0 · 26.12.2026

## Umgebung

Isolierte KVM-VM mit Debian 13, zwei vCPUs, 3584 MiB RAM, 22 GiB virtuellem Datenträger und eigenem Docker-Dienst. Panel 1.0.1 im offiziellen Container, SQLite und Datenbank-Queue, Wings 1.0.0 als Dienst im Gast. Zwei gestoppte Testserver mit Paper-Egg, Java-21-Image und konfigurierter Minecraft-Version 1.21.4. Keine Verbindung zu einem produktiven Panel, kein Einbinden eines Host-Docker-Sockets. Die Installationsskripte wurden übersprungen. Minecraft selbst wurde nicht gestartet.

## Ausgeführte Prüfungen

| Ablauf | Ergebnis |
|---|---|
| Panelinstallation und Livewire | Manifest erkannt, Serverroute registriert, Rollenfilter und Darstellung geprüft. Serverbesitzer und Subuser getrennt getestet. |
| Binärtransfer über Wings | 2 MiB über die Dateischnittstelle geschrieben, umbenannt und vollständig zurückgelesen. |
| Backup und Restore | Inhalt nach der Sicherung geändert. Wiederherstellung über den Pelican-Controller ohne Truncate erfolgreich. SHA-256 vor und nach Restore identisch, 91d3beb88a9b2f778a6c44a1c53b63d3c79931845a9aef84b3fb414610bd1938. |
| LuckPerms | Download von Modrinth, Sicherung und Installation von v5.5.95-bukkit. Doppelte Bestätigung mit gleicher Anforderungs-ID erzeugte einen Auftrag. |
| Backup-Limit | Nach zwei Sicherungen innerhalb von 600 Sekunden lehnte Pelican die nächste ab. Keine Plugin-Datei geändert. |
| ViaBackwards | ViaVersion als Pflichtbibliothek automatisch ergänzt. Deaktivierung der verwendeten Bibliothek abgelehnt. Entfernen von ViaBackwards behielt ViaVersion. |
| Update | Älteren Stand 5.13.1 über den Testaufbau vorgegeben. Regulärer Updateplan ersetzte ihn durch 5.13.2. |
| Neustart | Worker gestoppt, Auftrag eingereiht, parallelen Auftrag abgelehnt. Fremde JAR hinzugefügt, Worker gestartet. Prüfung brach vor dem Tausch ab. |
| Wiederabgleich | Unterbrechung beim Schreiben durch Aufruf der Fehlerbehandlung simuliert. Zusätzliche temporäre Datei hielt die Sperre aufrecht. Nach manueller Bereinigung wurde der vorherige Stand bestätigt. |
| Kontrollserver | Gleiche Egg-Zuordnung, andere Server-UUID. Schreibzugriff abgelehnt. Verzeichnis nach den Tests leer. Fremdes Spiel im lokalen Filtertest abgedeckt. |
| Anbieterabweichung | WorldEdit meldete im Suchindex Serverunterstützung, im Projekt selbst unknown. Projekt nach zusätzlicher Prüfung ausgeschlossen. |

Der letzte Durchlauf umfasste auch Deaktivierung, Reaktivierung, Entfernung und Neuinstallation nach einem Neustart von Wings. Die Prüfungen nutzten Panel-Dienste, Queue, Livewire und reale Dateien. Kein vollständiger Browserdurchlauf aller Aktionen.

## Sicherheit und verbleibende Grenzen

- Der Laborbetrieb setzt exklusive Kontrolle über den Server voraus. Es gibt keine Sperre gegen manuelle Starts oder konkurrierende SFTP-Änderungen. Nur für einen freigegebenen, gestoppten Testserver verwenden.
- Maximal acht verwaltete Dateien, 16 MiB je Datei und 32 MiB insgesamt. Nur primäre JARs mit SHA-512 vom festgelegten Modrinth-CDN. Keine Redirects oder freien Downloadpfade. Dateihashes belegen keine Schadlosigkeit.
- Vor der Übernahme werden der letzte bestätigte Bestand und die bereitgestellten Dateien verglichen. Bei einem unklaren Schreibfehler bleibt der Auftrag gesperrt. Der Betreiber muss nach Prüfung den alten oder den neuen vollständigen Bestand herstellen. „Nach Reparatur erneut prüfen“ gleicht nur die Dateien ab und löst selbst keinen Restore aus.
- Ein harter Ausfall ohne ausgeführte Fehlerbehandlung kann eine manuelle Prüfung von Queue und Journal erfordern. Kein automatischer Rollback über mehrere Dateien, kein Nachweis eines vollständigen Wiederanlaufs nach Stromausfall.
- Noch offen sind ein echter Paper-Start mit expliziter EULA-Zustimmung des Betreibers, Prüfung der geladenen Plugins, vollständige Tests von Plattenmangel und Rechteentzug während laufender Schreibvorgänge sowie eine belastbare Lösung für konkurrierende Fremdzugriffe. Kein Produktivfreigabenachweis.

## Ergänzung zu 0.4.0

MM-Modded ist ein separater Testserver auf dem bestehenden Entwicklungsnode. Für die Tests wurden das Fabric- und Forge-Egg aus dem Pelican-Egg-Repository importiert und die Installer-Images auf Java 21 gesetzt. Das Spiel blieb gestoppt.

| Ablauf | Ergebnis |
|---|---|
| Softwarewechsel | Paper → Fabric 0.16.14 → Forge 52.1.0, jeweils Minecraft 1.21.1 und Java 21. Wings schloss beide Installer ab. Der Fabric-Launcher und die Forge-Argumentdatei wurden angelegt. |
| Fabric-Modpack | Synthetisches Modrinth-Manifest, echte Lithium-Releases 0.15.3 und 0.15.4. Installation, Update und Entfernung über Queue, Backup und Wings. |
| Forge-Modpack | Synthetisches Manifest mit Cloth Config 15.0.140 und 15.0.166. Installation, Update und Entfernung über dieselbe Pipeline. |
| Pack-Konfiguration | Eine statische TOML-Datei wurde mitgeliefert und aktualisiert. Der Server-Override hatte Vorrang. |
| Öffentliche Modrinth-Version | Saro’s City Modpack 1.0.0 wurde auf Forge mit fünf JARs installiert und blieb auf MM-Modded vorhanden. |

Die Tests decken Installationsdateien und Backups ab. Mod-Kompatibilität zur Laufzeit, ein Wechsel auf Servern mit vorhandenen Welten und ein automatischer Rollback bei teilweise ausgeführten Änderungen bleiben offen.

## Ergänzung zu 0.5.0

Die Oberfläche wurde auf Tabellen, Dialoge und Benachrichtigungen des Panels umgestellt. Die Installationslogik blieb unverändert.

| Ablauf | Ergebnis |
|---|---|
| Browser, MM-Lab | Katalog, Suche und Bestand geladen. ViaBackwards über den Dialog deaktiviert und wieder aktiviert, beide Aufträge liefen ohne Backup über Queue und Wings. Update auf dieselbe Version abgelehnt. |
| Livewire, MM-Lab | Chunky über die neue Plugin-Seite installiert und wieder entfernt, jeweils ohne Backup über Queue und Wings. Danach lagen wieder genau die drei vorherigen JAR-Dateien im Ordner. |
| Browser, MM-Modded | Modpack-Katalog und installiertes Pack angezeigt. Dialoge für Entfernen und Softwarewechsel geöffnet, aber nicht bestätigt. |
| Darstellung | Hell und dunkel, Plugin-Seite zusätzlich bei 375 Pixeln Breite. |

Nicht erneut über die neue Oberfläche ausgeführt wurden ein Plugin-Update auf eine neuere Version, Installation, Update und Entfernung von Modpacks sowie der Softwarewechsel.

## Ergänzung zu 0.6.0

Änderungen sind nicht mehr auf einzelne Server beschränkt. Geprüft auf MM-Control, der bis 0.5.0 nur lesbar war.

| Ablauf | Ergebnis |
|---|---|
| Eigene Plugins | Chunky neben zwei selbst abgelegten JAR-Dateien mit Backup installiert und wieder entfernt. Der Inhalt der geprüften eigenen Datei blieb gleich. |
| Doppeltes Plugin | Installation von LuckPerms abgelehnt, weil LuckPerms-Bukkit-5.4.1.jar bereits im Ordner lag. |
| Langes Backup | Laufendes Backup simuliert. Der Auftrag wartete, ohne Dateien zu ändern, und lief nach dem Abschluss weiter. |
| Fehlender Ordner | Installation auf einem Server ohne plugins-Ordner, der Ordner wurde angelegt. |

Nicht geprüft sind der Softwarewechsel auf weiteren Servern, eigene Mods neben einem Modpack und ein Server mit echter Welt.

## Ergänzung zu 0.7.0: echte Welten

Mit Zustimmung des Betreibers zur Minecraft-EULA liefen Paper 1.21.4 auf MM-Lab und Forge 52.1.0 für 1.21.1 auf MM-Modded. Beide erzeugten eine Welt, ein Diamantblock diente als Markierung.

| Ablauf | Ergebnis |
|---|---|
| Laufender Server | Änderung auf beiden Servern abgelehnt. |
| Paper | Chunky mit Backup installiert. Alle 42 Weltdateien bytegleich. Nach dem Start waren Plugin und Markierung vorhanden. |
| Forge | Cloth Config mit Backup neben dem Modpack installiert. Alle 20 Weltdateien bytegleich. Nach dem Start waren Mod und Markierung vorhanden. |
| Restore | Welt-Backup auf MM-Lab mit Löschen aller Dateien eingespielt. Prüfsumme der Welt identisch mit dem Stand vor der Änderung. |
| Bestand nach Restore | Fehler gefunden: Jede weitere Änderung schlug fehl. Behoben, die Liste wird jetzt mit dem Ordner abgeglichen. |
| Modpack | Saro’s City Modpack neben der Welt entfernt und wieder installiert. |
| Softwarewechsel | Prüfung erkennt die Welt auf MM-Lab und lehnt ab. |
| Seiten | Paper zeigt Plugins, Forge zeigt Mods und Modpacks. |

Vorschau für jeweils zwölf beliebte Einträge: Paper-Plugins 8 installierbar, 3 bereits vorhanden, 1 ohne passendes Release. Forge-Mods 10 von 12. Forge-Modpacks 1 von 12.

Die Welten waren frisch erzeugt und klein, 6 bis 13 MB. Fabric wurde nicht gestartet, und es waren keine Spieler verbunden.

## Ergänzung zu 0.8.0

Geprüft über Panel, Queue und Wings auf MM-Lab (Paper, Welt), MM-Modded (Forge, Welt) und MM-Control (ohne Welt). MM-Control wurde ohne EULA-Zustimmung jeweils nur bis zur EULA-Abfrage gestartet.

| Ablauf | Ergebnis |
|---|---|
| Installer | Purpur 1.21.4, Vanilla 26.3, Quilt 1.21.1, Fabric 1.21.1 und 26.3, Forge 1.16.5, 1.20.1 und 1.21.1 und NeoForge 1.21.1 installiert, 20 bis 90 Sekunden. |
| Start ohne EULA | Forge 1.16.5 und 1.20.1 und NeoForge 1.21.1 erreichten die EULA-Abfrage. Fabric, Quilt und Vanilla starteten Java und ihren Loader oder ihre Bibliotheken, erreichten die Abfrage mit 384 MB Speicher aber nicht in der Testzeit. Purpur wurde beim Umschreiben der Klassen beendet, vermutlich wegen Speichermangels. |
| Mehr als acht Plugins | Zehn Plugins auf MM-Lab installiert, sieben davon wieder entfernt. |
| Paper-Update mit Welt | 1.21.4 auf 1.21.8 mit drei Plugins. Welt vor dem Start bytegleich, danach Markierungsblock vorhanden. |
| Unzulässige Wechsel | Downgrade auf 1.20.6 und Wechsel von Paper zu Fabric mit Welt abgelehnt. |
| Modpack mit anderem Loader | Forge 52.1.0 auf 52.1.8 samt Pack neben der Welt installiert. Welt bytegleich, Server gestartet, Markierungsblock vorhanden. |
| Großes Modpack | Cobblemon Official für NeoForge mit 2464 Dateien. Erster Lauf 828 Sekunden, weil das Archiv für jede Datei neu geprüft wurde. Nach der Korrektur 54 Sekunden, dabei war die Software schon passend installiert. |
| Rückrollen | Falsche Prüfsumme, halb geschriebene Änderung und gescheiterter Installer führten jeweils zum vorherigen Stand. |
| Abgestürzter Worker | Auftrag halb ausgeführt und nicht zurückgegeben. Nach Ablauf der Queue-Frist wurde von selbst zurückgerollt. Die Frist wurde für den Test verkürzt. |
| Gescheitertes Rückrollen | Server blieb gesperrt, ein Start wurde abgelehnt. Erneuter Versuch und Freigabe geprüft, auch nach einer gescheiterten Neuinstallation. Diese wurde nur über den Serverstatus nachgestellt. |
| Unterbenutzer | Änderung mit passendem Recht ausgeführt. Nach Entzug des Rechts in der Warteschlange abgelehnt. |
| Speicherplatz | Pack mit 656 MB Bedarf auf einem Server mit 494 MB frei vor dem Start abgelehnt. |
| Spieler | Whitelist, OP, Sperren und Entsperren über die Seite an den laufenden Paper-Server geschickt und in den Dateien bestätigt. |
| Spieleinstellungen | Umlaute, Sonderzeichen, Zahlen und Schalter gespeichert, alle übrigen Zeilen unverändert. Ungültige Werte und zwischenzeitlich geänderte Datei abgelehnt. |
| Browser | Neue Seiten hell und dunkel, Spieler und Einstellungen zusätzlich bei 375 Pixeln Breite. |

Vorschau für jeweils zwölf beliebte Modpacks auf einem Server ohne Welt: Forge 11, NeoForge 11, Fabric 10. Das Speicherlimit des Testservers war dafür ausgeblendet. Mit 0.7.0 war es bei Forge eines von zwölf.

Dabei gefunden und behoben: Reste der alten Software störten den Quilt-Installer. Ältere Adressen des Modrinth-CDN wurden abgelehnt. Nach einer gescheiterten Neuinstallation fehlten die Knöpfe zum Wiederholen und Freigeben. Das Zeilenmenü der Spieler war leer, weil Pelican Aktionen ohne Symbol und Beschriftung darstellte. Vorsorglich wird zusätzlich geprüft, ob die server.jar wirklich ein Archiv ist. Nach einem Update des Plugins kannte ein laufender Worker die neuen Rechte erst nach einem Neustart.

Nicht geprüft sind Mitspieler auf dem Server, Kick, Inventare aus echten Spielständen, Welten über 13 MB, ein voller Datenträger des Nodes und Server mit 26.x über den ersten Start hinaus.

## Ergänzung zu 0.9.0

Geprüft am 26.12.2026 über den Spiegel `api.curse.tools`, ohne eigenen Schlüssel. Der Weg mit Schlüssel ist nur mit simulierten Antworten geprüft.

| Ablauf | Ergebnis |
|---|---|
| Neustart der Worker | Nach neuer Version und nach geänderter Einstellung lief nach dem ersten Seitenaufruf ein neuer Prozess. Weitere Aufrufe änderten nichts. |
| Plugin | WorldEdit von CurseForge auf Paper 1.21.8 installiert, deaktiviert und entfernt. Der Server wurde damit nicht gestartet. |
| Beide Kataloge | Waystones von CurseForge nutzte das von Modrinth installierte Balm. Balm ein zweites Mal und das Entfernen der benötigten Bibliothek wurden abgelehnt. |
| Pack mit Start | VanillaKatana+ auf Forge 61.0.8 mit vorhandener Welt installiert, Server nach dem Start bereit. Danach entfernt und die Welt aus dem Backup zurückgeholt. |
| Pack-Update | Claws of Berk 3.3.1 auf 3.3.2 und entfernt. |
| Großes Pack | SkyFactory 5 mit 8416 Dateien samt Forge-Wechsel in knapp zwei Minuten. Entfernt in 29 Sekunden ohne leere Ordner. |
| Browser | Reiter, Installationsdialog und Ablehnung im dunklen Design. |

Vorschau für jeweils zwölf beliebte CurseForge-Packs: Forge 7, NeoForge 6, Fabric 3. Gründe der übrigen: kein Serverpaket, Serverpaket ohne Mods, Download vom Autor gesperrt oder Minecraft 1.12.2.

Dabei gefunden und behoben: Archive mit Größenangaben im Zip64-Format galten als ungültig. Serverpakete, die nur einen Nachlader enthalten, galten als vollständig. Der Änderungsvorschlag großer Packs überschritt die Grenze von Livewire und liegt jetzt auf dem Server. Nach dem Entfernen eines Packs blieben leere Ordner zurück, die einen späteren Softwarewechsel verhinderten.

## Ergänzung zu 0.9.1

Geprüft am 26.12.2026 (UTC). WorldEdit 7.4.6 von CurseForge ließ sich unter 0.9.0 auf Paper 1.21.8 mit Java 21 installieren, wurde beim Start aber nicht geladen, weil es Java 25 braucht.

| Ablauf | Ergebnis |
|---|---|
| WorldEdit und WorldGuard (braucht WorldEdit) mit Java 21 | Vor Backup und Download abgelehnt, die Meldung nennt beide Java-Versionen. |
| VeinMiner Enchantment von Modrinth mit Java 21 | Ebenso abgelehnt. |
| WorldEdit mit Java 25 | Installiert und beim Start geladen. |
| Wechsel auf Paper 1.21.10 mit installiertem WorldEdit | Abgelehnt, weil der Server danach mit Java 21 liefe. |
| Beliebte Plugins und Mods aus beiden Katalogen | 44 Dateien für Paper, Fabric, Forge und NeoForge gelesen, jeweils in höchstens 0,9 Sekunden. Zu neu waren nur WorldEdit und VeinMiner Enchantment. |

## Ergänzung zu 1.0.0

Geprüft am 26. und 27.12.2026 (UTC) über Panel, Queue und Wings. CurseForge lief wieder über den Spiegel.

| Ablauf | Ergebnis |
|---|---|
| Datenbanken | MariaDB 11.8.10, MySQL 8.4.13 und PostgreSQL 17.12: Migration, Installieren, Deaktivieren, Aktivieren und Entfernen eines Plugins und ein Änderungsplan mit 8416 Dateien. |
| Große Welt | 2 GB. Backup von 2813 MB in 8 Sekunden, Buildwechsel insgesamt 30 Sekunden, Welt bytegleich. Danach gelöscht und bytegleich aus dem Backup geholt. |
| Voller Datenträger | Serverordner auf einem fast vollen Dateisystem. Eine Mod-Installation wurde zurückgerollt, alle Dateien bytegleich. Ein Softwarewechsel blieb gesperrt stehen und ließ sich nach dem Freiräumen über „Erneut zurücksetzen“ abschließen. |
| Welten | Eingespielt (338 MB, bytegleich), aktiviert, samt Nether umbenannt und mit Backup gelöscht. Ein kaputtes Archiv und eine Welt aus einer neueren Minecraft-Version wurden abgelehnt. |
| Bösartige Weltarchive | Pfade mit `../` und eine Verknüpfung nach außen vor dem Entpacken abgelehnt, `server.properties` unverändert. |
| Hangar | ViaRewind mit den von Modrinth installierten Bibliotheken ViaVersion und ViaBackwards auf Paper 1.21.8 installiert, beim Start geladen und entfernt. Von 20 beliebten Plugins waren 15 auflösbar, 5 verlinkt Hangar nur extern. |
| Quilt-Pack | Adrenaline auf 1.20.4 installiert, Mods geladen, EULA-Abfrage erreicht. Sodium Plus ließ sich installieren, stürzt aber wegen der enthaltenen Mod lilac beim Start ab. |
| CurseForge-Pack ohne Serverpaket | E.A.L Cozy Farming Pack auf Forge 1.20.1 mit 34 Mods installiert, Server nach dem Start bereit. |
| Forge 26.4.1 | Installiert, Build zweimal gewechselt, EULA-Abfrage erreicht. |
| Spieler | Bot auf dem Paper-Server ohne Kontoprüfung: Inventar, Whitelist, OP, Kick mit Grund, Bann mit abgelehnter Anmeldung, Entsperren und Besuchsliste. |
| Köpfe | Für zwei echte Konten geladen, für Spieler ohne Konto bleibt das Feld leer. |

Dabei gefunden und behoben: Wings folgt beim Entpacken `../` und Verknüpfungen, ein Testarchiv überschrieb so die `server.properties` von MM-Control. Eine zweite Quilt-Installation behielt die alten Bibliotheken, der Server startete danach nicht. Bei vollem Datenträger nannte die Meldung keinen Grund.

Nicht geprüft sind echte Mitspieler, CurseForge mit eigenem Schlüssel und die neuen Knöpfe im Browser. Deren Seiten wurden nur über die Ausgabe des Panels geprüft.

## Ergänzung zu 1.0.1

Vier unabhängige Prüfungen des Codes (Sicherheit, Datenverlust, Kataloge, Bedienung) hielten 1.0.0 noch nicht für fertig. Die belegten Befunde sind behoben oder unter „Grenzen“ im README genannt. Nachgeprüft am 27.12.2026 (UTC) in der Test-VM:

| Ablauf | Ergebnis |
|---|---|
| Datei, die zugleich tar und zip ist, mit `../` im tar-Teil | Vor dem Entpacken abgelehnt, keine Datei außerhalb angelegt, `server.properties` unverändert. |
| Welt aus `gut.tar.zip` | Eingespielt. Der Dateiname beeinflusst die Formaterkennung nicht mehr. |
| Welt löschen, die in `.pelicanignore` steht | Backup enthält die Welt vollständig, danach gelöscht. |
| Softwarewechsel, bei dem die alte Startdatei vorher gelöscht wird | Paper 1.21.8, Quilt 1.20.4, 1.20.6 und 1.21.1, NeoForge 1.21.1 und Forge 1.21.1 installiert. |
| Patchouli auf Quilt 1.21.1 | Samt Fabric API installiert, EULA-Abfrage erreicht. |
| WorldGuard auf Paper 1.21.8 mit Java 21 | WorldEdit wird jetzt gefunden. Abgelehnt, weil dessen Release Java 25 braucht. |

Unterbrochenes Löschen, Umbenennen und Einspielen von Welten, ein verschwundener Backup-Auftrag und die mehrdeutigen Purpur-Versionen sind durch Tests mit nachgebildetem Wings abgedeckt.

In 1.0.2 kam das wiederholte Entsperren dazu. Bei angehaltenem Wings blieb ein Auftrag in der Queue und entsperrte MM-Control, sobald Wings weiterlief.

## Ergänzung zu 1.0.3

Eine zweite Runde mit vier unabhängigen Prüfungen fand nichts, was den Einsatz verhindert. Die belegten Befunde sind behoben. Geprüft am 27.12.2026 in der Test-VM:

| Ablauf | Ergebnis |
|---|---|
| Seite während eines Softwarewechsels | Paper 1.21.8 von Build 60 auf 59 und zurück. Die Seite blieb erreichbar und zeigte „Software wird installiert“, danach „Abgeschlossen“. |

Nur mit nachgebildetem Wings oder am Code geprüft sind: Archive mit leerer tar-Prüfsumme, wiederholtes Entsperren, Einstellungsseite nach einem Ausfall des Nodes, liegen gebliebene Ordner, der Grund bei technischen Fehlern und die Ablehnung bei mehrdeutigen Purpur-Versionen und abweichenden Startdateien.

## Ergänzung zu 1.0.7: Übersicht, Menü und Spigot

Geprüft am 27.12.2026 in der Test-VM, im Browser mit einem Administratorkonto.

| Ablauf | Ergebnis |
|---|---|
| Klick auf MM-Lab in der Serverliste | Die Übersicht öffnet sich statt der Konsole. |
| Menü bei Paper, Forge und Spigot | Wichtige Seiten oben, darunter „Konfiguration“ und „Weitere“, kein Eintrag verloren. |
| Starten, Befehl senden, Backup erstellen, Stoppen auf MM-Lab | Funktioniert aus der Übersicht. Status, Spielerzahl und Konsole aktualisieren sich ohne Neuladen. |
| Darstellung auf 1440 und 375 Pixel Breite, dunkel und hell | Kein seitliches Scrollen. |
| Spigot 1.21.4 mit dem Egg gebaut | Dauerte gut vier Minuten. Ohne EULA-Zustimmung endet der Start, die Übersicht erklärt warum. |
| LuckPerms auf Spigot | Bukkit-Ausgabe samt Backup installiert. |
| Update-Suche mit LuckPerms 5.4.145 gegen Modrinth | 5.5.95 gefunden. |

Dabei gefunden und behoben: Die automatische Aktualisierung erneuerte nur den obersten Kasten der Übersicht.

Nicht geprüft: Namen, Köpfe und Anmeldezeit mit echten Spielern, ein laufender Spigot-Server und das Menü eines anderen Spiels im Browser. Die Ansicht von Unterbenutzern ist nur durch die automatischen Tests abgedeckt.

## Ergänzung zu 1.0.8: Modpacks auf Paper und sonstige Eggs

Geprüft am 27.12.2026 in der Test-VM, zusätzlich durch vier unabhängige Prüfungen (Datensicherheit, Kataloge, Oberfläche, Code).

| Ablauf | Ergebnis |
|---|---|
| Fabric-Pack auf Paper 1.21.8 mit Welt und Plugins | Server läuft danach mit Fabric 26.3 und neuer Welt. Alte Ordner unverändert in `old-paper-…`. |
| Weg zurück zu Paper laut README | Welt und Plugins haben dieselben Prüfsummen wie vorher. |
| Installationsskript absichtlich defekt | Alte Software und alle Ordner kommen unverändert zurück, auch `server` und eine Mod mit dem Namen einer Pack-Datei. |
| Forge-Pack von CurseForge auf Paper | 67 Dateien stimmen in Pfad und Prüfsumme. |
| Vorschau von 82 Packs aus beiden Katalogen | Software, Version, Build und Java-Image schlüssig, Ablehnungen begründet. |
| FTB-Egg unter „Sonstige Minecraft-Server“ | Übersicht, Menü, Spieler und Spieleinstellungen erscheinen, Plugins, Mods, Modpacks und Server-Software nicht. |

Dabei gefunden und behoben: Beim Zurücksetzen konnten ein eigener Ordner `server` und Dateien mit dem Namen einer Pack-Datei verloren gehen. Verknüpfte Welten blieben aktiv. Packs wurden abgelehnt, obwohl es sie für andere Software gab. Das Menü blieb nach dem Wechsel veraltet.

Nicht geprüft: Purpur und Vanilla als Ausgangspunkt in der VM, NeoForge- und Quilt-Packs von Paper aus nur als Vorschau, ein installierter und laufender FTB-Server.

## Ergänzung zu 1.0.9: Inventar wie im Spiel

Geprüft am 27.12.2026 in der Test-VM, im Browser mit einem Administratorkonto. Der Spieler und sein Inventar waren künstlich erzeugt, die acht Mods echt.

| Ablauf | Ergebnis |
|---|---|
| Ansicht ohne Originalbilder | Inventar, Figur, Herzen, Hunger und Erfahrung erscheinen, Gegenstände mit Kürzel und Namen. |
| Schalter im Zahnrad, danach dieselbe Ansicht | Bilder nach 3 Sekunden Hintergrundarbeit, ohne Neuladen. Auch AE2, dessen Dateiname nicht zur Kennung passt. |
| Darstellung auf 375 Pixel Breite | Kein seitliches Scrollen. |
| Alle Gegenstände von 1.21.1 und 26.4.1 gezeichnet | Je über 1.600 Bilder, keines dauerte länger als 0,03 Sekunden. Ohne Bild bleiben Truhen, Shulkerkisten, Banner, Köpfe, Schild und in 1.21.1 Betten. |
| Mod ohne passenden Dateinamen unter 308 Mod-Dateien, knapp 1 GB | Bild nach 3,8 Sekunden. Panel und Node liefen auf demselben Rechner. |

Nicht geprüft: ein echter Spielstand, ein entfernter Node, Versionen vor 1.21.1 und die Hinweise beim Antippen auf einem Handy.

Mit 1.0.10 ergänzt und ebenso geprüft: Truhen und Shulkerkisten in 1.21.1 und 26.4.1, das Level über der Erfahrungsleiste. Ein echter Spielstand des Betreibers zeigte mit 1.0.9 alle Bilder außer dem der Truhen.

Mit 1.0.11 ergänzt und in 1.21.1, 1.21.5 und 26.4.1 gezeichnet: Schild, Betten, Köpfe und Banner. Im Vergleich aller Gegenstände vorher und nachher änderten sich sonst nur Fernrohr und Speere, die jetzt wie im Inventar des Spiels aussehen. Schild, Bett und Creeper-Kopf auch im Dialog mit 1.21.1 angesehen. Ohne Bild bleiben Drachen- und Piglinkopf, verzierter Krug, Conduit und die Kupfergolem-Statuen.

Mit 1.0.12 ergänzt: die Schnittstelle für den Server Creator. In der VM eingerichtet wurden damit ein Paper-Server mit 1.21.11 und das Modpack Cobblemon auf Fabric. Beide wurden nicht gestartet. Für die übrigen Arten sind nur die gelieferten Versionen und Einstellungen geprüft, nicht die Installation.

Mit 1.0.13 ergänzt: Forge 1.12.2. In einer frischen VM wurde SkyFactory 4 von CurseForge über den Server Creator eingerichtet, gestartet und neu gestartet (Forge 14.23.5.2860, Java 8, 196 Mods). Der Server antwortete auf eine Statusabfrage, mit einem Minecraft-Client wurde er nicht betreten. RLCraft, SevTech Ages und Stoneblock 2 wurden nur aufgelöst, nicht installiert.
