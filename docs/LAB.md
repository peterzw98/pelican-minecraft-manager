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
