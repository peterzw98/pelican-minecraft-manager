# Gesamtarchitektur und Datenvertrag

## Ein Plugin im bestehenden Panel

Filament-Seite im Serverkontext → autorisierte Aktion → Installationsplan → Pelican-Queue → Panel-Dienste → Wings. Für Kataloge greift nur der Backend-Teil auf Anbieter zu. Bestehende Panel-Datenbank, Queue und Cache genügen. Kein eigener Daemon, kein direkter Hostzugriff und keine Änderung am Panel-Kern.

| Teil | Zuständigkeit |
|---|---|
| Serveransicht | Tenant und Benutzer aus der Sitzung, Zustand und erlaubte Aktionen darstellen. Keine URLs, Pfade oder Befehle als Installationsauftrag annehmen. |
| Profil und Katalog | Beobachteten Zustand, Betreiberfreigabe und Metadaten zusammenführen. Anbieter liefern normalisierte Projekte, Versionen, Dateien und Beziehungen. |
| Planer | Ziel und Abhängigkeiten auflösen, Pfadkonflikte, Platz, Java, Rechte und Risiko prüfen. Unveränderliche Vorschau erstellen. |
| Auftragsverarbeitung | Bestätigung entgegennehmen, Auftrag ausführen, Prüfwerte und Fortschritt speichern. Für Software, Erweiterungen und Packs derselbe Ablauf. |
| Pelican-Anbindung | Zugriff auf Serverstatus, Dateien, Power, Backup, Startvariablen und Image kapseln. Bei fehlender Funktion betroffene Aktion ausblenden. |
| Spielerquellen | Getrennte Daten für gespeicherten Zustand, Online-Status und optionale Live-Werte. Siehe [Spielerdaten](PLAYERS.md). |

## Datenmodell für die Panel-Datenbank

Interne Fremdschlüssel auf Pelican-Server und Benutzer in deren tatsächlichem Typ. Nach außen nur UUIDs. Zeitangaben UTC. Präfix mm_ dient der Trennung. Kein Duplikat von Benutzerkonten, Konsolenausgabe, Backupinhalten oder vollständigem Katalog.

| Tabelle | Kernfelder und Regeln |
|---|---|
| mm_servers | server_id als PK und FK, profile_key, profile_revision, software, mc_version, loader_version, build, observed_hash, observed_at, revision, active_operation_id. Eine Zeile je freigeschaltetem Server. |
| mm_operations | uuid, server_id, actor_id, kind, idempotency_key, plan_json, plan_hash, expected_revision, expires_at, state, step, backup_uuid, before_json, error_code, timestamps. Eindeutig auf server_id und idempotency_key. Index auf state und updated_at. |
| mm_events | server_id, operation_id, sequence, timestamp, step, result, bereinigte Nachricht. Eindeutige Sequenz je Auftrag, nur anhängen. |
| mm_installations | server_id, id, type, provider, project_id, version_id, parent_pack_id, enabled, installed_at. Pro Server und Projekt eine aktive Version. Auch Pack und Laufzeit sind Einträge. |
| mm_files | server_id, normalized_path, installation_id, sha256, source_digest, size, state. Eindeutiger Pfad je Server. Auch deaktivierte Dateien bleiben zugeordnet. |
| mm_requires | server_id, installation_id, required_id, relation. Gemeinsame Bibliotheken einmal installieren, vor Entfernung alle Nutzer prüfen. |
| mm_players · später | server_id, uuid, last_name, last_seen_at, source, saved_at. Primärschlüssel aus Server und UUID. Inventare nur kurz zwischenspeichern. |

Zusammengesetzte Fremdschlüssel mit server_id für interne Beziehungen. Bei Serverlöschung laufende Arbeit stoppen, Daten gemäß Löschkonzept entfernen. Bei Benutzerlöschung Auftrag ohne gültigen Akteur sperren. Profile zunächst versionierte Konfiguration. Betriebsgeheimnisse getrennt halten. Für den ersten Lesetest ist keine eigene Tabelle nötig.

## Aktionsvertrag

Interne Filament-Aktionen genügen zunächst. Die folgenden Pfade beschreiben eine mögliche spätere Client-API unter /api/client/servers/{uuid}/minecraft. Sie sind keine bestehenden Pelican-Endpunkte. Dieselben Policies für beide Aufrufwege, bei API-Freigabe serverbezogene Middleware und Throttling explizit registrieren.

| Methode und Pfad | Eingabe → Ergebnis |
|---|---|
| GET /overview | Beobachtete Versionen, Alter, Fähigkeiten, Warnungen und laufender Auftrag |
| GET /catalog | Art, Suchbegriff, Kategorie, optionale MC-/Loader-Filter, Cursor → kompatible Karten und nächste Seite |
| GET /software | Profil → angebotene Spielversionen, Builds, Java-Anforderungen und Ausschlussgründe |
| GET /installed | Verwaltete und unbekannte Dateien, Änderungsstatus und kompatible Updates |
| POST /plans | Aktion, Anbieterreferenz, Release-Auswahl, Sicherungswunsch → Plan-ID, Hash, Änderungen, Risiken, Ablaufzeit und erforderliche Bestätigungen |
| POST /operations | Plan-ID, Hash, Bestätigungen, Idempotency-Key → 202 mit Auftrags-UUID. Derselbe Schlüssel und Inhalt liefern denselben Auftrag. |
| GET /operations/{id} | Schritt, Fortschritt, bereinigte Ereignisse, zulässige Folgeaktionen |
| POST /operations/{id}/cancel | Abbruch an sicherer Grenze anfordern. Nach Dateitausch nur kontrollierter Wiederanlauf. |
| GET /players/{uuid} | Je Feld Wert, Quelle, Beobachtungszeit und Aktualität |
| POST /players/{uuid}/actions | Feste Aktion und validierte Parameter → protokolliertes Ergebnis oder unbestätigt |

Beispiel für einen Plan aus Sicht des Kunden. „Plugin A wird aktualisiert. Bibliothek B wird neu installiert. Zwei Dateien ändern sich. Deine Welt bleibt unangetastet. Ein Neustart ist erforderlich.“ Intern bindet der Hash zusätzlich Server, Akteur, konkrete Releases, Dateihashes, Profilrevision und Ablaufzeit. Der Worker lädt ausschließlich den gespeicherten Plan.

Fehlervertrag mit stabiler Kennung, lokalisierter Meldung und nächster Aktion. 403 bei fehlendem Recht, 404 bei fremder Ressource, 409 bei Drift, Sperre oder anders belegtem Schlüssel, 422 bei inkompatiblem Ziel, 429 mit Wartezeit, 503 bei fehlender Quelle. Keine Stacktraces. Kurzes Polling nur bei aktivem Auftrag.

## Auftrag und Konsistenz

1. Vorschau erstellen und nach zehn Minuten verwerfen. Bei Bestätigung Berechtigungen prüfen, Serverzeile kurz sperren, Revision vergleichen und aktiven Auftrag setzen. Erst nach Commit einreihen. Liegengebliebene Aufträge über periodische Prüfung erneut zustellen.
2. Artefakte begrenzt zwischenlagern und prüfen. Bei laufendem Server Wartungszeit bestätigen, sauber stoppen, Stillstand abwarten. Bei bereits gestopptem Server keinen Start unterstellen.
3. Zustand erneut lesen, Dateiliste und Platz abgleichen. Erforderliches Backup mit Abschlussnachweis abwarten. Vorzustand von Image, Variablen und verwalteten Dateien protokollieren.
4. Änderungen einzeln mit Soll- und Ist-Hash dokumentieren. Im selben Dateisystem umbenennen, soweit getestet. Kein atomarer Mehrdateitausch vorausgesetzt. Vor jedem kritischen Schritt Berechtigung und Sperrbesitz prüfen.
5. Nur nach Freigabe starten. Prozessstatus und Minecraft-Bereitschaft mit Timeout prüfen. Andernfalls „installiert, Startprüfung ausstehend“. Erst nach erfolgreicher Prüfung als betriebsbereit melden.
6. Revision und Bestand abgleichen, Sperre freigeben. Bei Fehler vor Änderung Staging räumen. Danach Kompensation oder manuelle Wiederherstellung gemäß [Sicherheitskonzept](SECURITY.md). Ein doppelter Worker prüft zuerst den letzten belegten Schritt. Nie blind eine Installation wiederholen.

## Schnittstelle für andere Plugins

`src/NewServer.php` ist die einzige Klasse, die andere Plugins benutzen (zurzeit der Server Creator). Namen und Rückgaben dort nur ändern, wenn das andere Plugin mitgeändert wird.
