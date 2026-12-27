# Betrieb, Sicherheit und Wiederherstellung

## Vertrauensgrenzen

Panelnutzer, Serverdateien, Archivnamen, Mod-Metadaten, Spielertexte und Antworten eines laufenden Servers sind unvertrauenswürdig. JARs können beliebigen Code im Spielcontainer ausführen. Ein korrekter Hash weist die Dateiidentität nach und garantiert keine Schadlosigkeit. Nur freigegebene Quellen, isolierte Spielcontainer ohne Panelgeheimnisse und nachvollziehbare Herkunft zulassen.

| Vorgang | Erforderliche Prüfung |
|---|---|
| Lesen | Authentifizierter Tenant, Serverzugehörigkeit, freigegebenes Profil und Lesezugriff auf die konkrete Ressource |
| Erweiterung oder Software | Eigenes Installationsrecht plus passende Datei-, Start-, Stop-, Konfigurations- und ggf. Backuprechte. Installation als Codeausführung behandeln. |
| Backup und Restore | Getrennte Pelican-Rechte. Wiederherstellung benötigt eigene Bestätigung und passende Backup-UUID desselben Servers. |
| Spielerdaten | Getrennte Rechte für Liste, Inventar und Moderation. OP-Vergabe zusätzlich privilegiert. Kein genereller Konsolenzugriff durch Formulare. |
| Profile und Schlüssel | Nur Betreiber. Keine Weitergabe an Subuser, Browser, Queue-Payload oder Spielcontainer. |

Bezeichnungen sind fachliche Anforderungen. Die tatsächlichen Pelican-Policies je Version in einer Testmatrix zuordnen. Fremde Objekt-IDs niemals global auflösen. Auch Cache, Ereignisse und Live-Kanäle an Server und Rechte binden. Bei Rechteentzug zwischen Anforderung und Ausführung stoppen. CSRF-Schutz für Sitzungen. Pro Server und Nutzer begrenzen. Bei Sperrung, Transfer, Löschung oder laufendem Restore keine Installation beginnen.

## Dateien und Netz

- Nur HTTPS und freigegebene Anbieter- und CDN-Hosts. Keine freien URLs. DNS-Ergebnisse einschließlich IPv6 prüfen, private, lokale und Metadatenziele sperren, geprüfte Zieladresse für Verbindung binden und jeden Redirect neu bewerten. Keine Authentifizierungsheader an fremde Hosts. TLS-Prüfung, kurze Fristen und Größenlimits auch ohne Content-Length.
- Dateien streamen, erwartete Größe und stärksten veröffentlichten Digest prüfen. SHA-256 oder SHA-512 bevorzugen. Bei ausschließlich SHA-1 oder MD5 zusätzliche vertrauenswürdige Freigabe mit starkem Digest verlangen. Eigenes nachträgliches Hashen allein authentifiziert keine Quelle. Bei fehlendem Nachweis keine unbeaufsichtigte Aktivierung. Für CurseForge gilt seit 0.9.0 die Ausnahme aus [Entscheidung 15](DECISIONS.md): SHA-1 aus der API genügt. Wer den Spiegel erlaubt, vertraut dessen Betreiber die Auswahl der Datei und die Prüfsumme an.
- Archiv in leerem isoliertem Arbeitsbereich prüfen. Nur normale Dateien und Ordner. Absolute Pfade, Laufwerkspräfixe, Traversal, NUL, Links, Gerätedateien, doppelte normalisierte Pfade und kollidierende Schreibweisen verwerfen. Einträge, Tiefe, tatsächliche entpackte Bytes, Verhältnis, Zeit und freien Speicher begrenzen. Kein rekursives Entpacken fremder Archive.
- Zielwurzel profilgebunden. Auch existierende Elternverzeichnisse auf Symlinks prüfen. Falls sich ein sicherer Schreibpfad bei parallelem SFTP-Zugriff nicht garantieren lässt, betroffene Operation sperren. Kein blindes Wings-Decompress im Serverroot. Auch ein leerer Zielordner schützt nicht, weil Wings `../` und Verknüpfungen folgt. Seit 1.0.0 liest das Plugin deshalb zuerst das Verzeichnis des Archivs und lehnt alles Ungewöhnliche ab. Fremde Skripte und JVM-Argumente nicht aus Packs übernehmen.
- Beschreibungen als Text oder strikt bereinigtes Markdown. Bilder begrenzt und ohne aktive Inhalte bereitstellen. API-Schlüssel über Betreiber-Secrets oder verschlüsselte Einstellungen mit Rotation. Signierte Links, Tokens und Pfade aus Fehlern entfernen. Der CurseForge-Schlüssel steht nur in der Umgebung, nicht im Auftrag oder in gespeicherten Antworten. Antworten der Kataloge werden fünf Minuten zwischengespeichert. Die Bedingungen von CurseForge untersagen das Zwischenspeichern dem Wortlaut nach.
- Gemeinsames Anbieterbudget, kurze Suchcaches, identische Anfragen zusammenfassen. 429 und Retry-After respektieren. Begrenzte Wiederholungen mit wachsendem Abstand und Zufallsanteil nur für sichere Lesevorgänge. Bei Ausfall Alter der Daten anzeigen, keine ungeprüften Schreibvorgänge.

## Fehlerfälle und Rückweg

Die Auftragssperre schützt vor anderen Manageraufträgen und seit 0.8.0 vor Starts über Panel, API und Zeitpläne, weil Wings den Start ablehnt. Dateimanager, SFTP und weitere Plugins können weiterhin parallel ändern. Vor dem Austausch Stillstand, Wartungsfenster, Revision und Hashes erneut prüfen. Bei Drift neu planen. Für riskante Mehrdateiwechsel ohne ausreichende Exklusivität keine Freigabe.

| Situation | Verhalten |
|---|---|
| Leerer Testserver oder reversibler JAR-Tausch ohne Weltkonvertierung | Backup anbieten und Verzicht protokollieren. Vorgängerversion und Einstellungen bis zur Abnahme behalten. |
| Packwechsel, mögliche Weltmigration, destruktiver Schritt | Abgeschlossenes wiederherstellbares Backup verlangen. Quota, ausgeschlossene Pfade, externe Mounts und Datenbanken prüfen. Bei Lücken sperren. |
| Downloadfehler, Platzmangel oder Backup fehlgeschlagen | Vor Austausch abbrechen. Nur eigene temporäre Dateien entfernen. Ursprünglichen Betriebszustand nach Möglichkeit wiederherstellen. |
| Worker bricht beim Tausch ab | Sperre nicht allein nach Zeitablauf lösen. Journal mit Dateien und Prozessstatus abgleichen. Nur eindeutig nachgewiesenen Schritt fortsetzen oder rückgängig machen. |
| Start scheitert vor Weltzugriff | Gestoppt halten, bekannte Dateien und Image/Variablen zurücksetzen, vorherigen Zustand testen. |
| Welt könnte bereits konvertiert sein | Keinen alten Server gegen die neue Welt starten. Zustand erhalten, Folgen eines Restores erklären, nach Freigabe zusammengehöriges Backup und Konfiguration wiederherstellen. |
| Restore scheitert | Schreibsperre beibehalten, Betreiber mit Auftragskennung und bereinigtem Protokoll einschalten. Keine Endlosschleife. |

Vorschlag für Aufbewahrung nach Betreiberprüfung: temporäre Dateien nach Abschluss entfernen, bereinigte Auftragsereignisse 30 Tage, Inventare nur kurz im Speicher. Für die Köpfe der Spieler sendet das Panel deren UUID an Mojang. Keine IP-Adressen oder vollständigen NBT-Dateien im Audit. Spielerliste löschbar und zeitlich begrenzen. Backup-Aufbewahrung obliegt dem Betreiber. Bei Deinstallation neue Jobs blockieren, aktive abschließen, deaktivierte Dateien dokumentieren und keine Welten löschen.

Prüfgrundlagen sind die [Pelican-Routen](https://github.com/pelican/panel/blob/v1.0.1/routes/api-client.php), der [Wings-Router](https://github.com/pelican/wings/blob/v1.0.0/router/router.go) sowie die OWASP-Empfehlungen zu [Dateien](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html) und [ausgehenden Anfragen](https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html).
