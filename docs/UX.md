# Bedienkonzept

**Orientierung am Kundenauftrag.** Der Einstieg im Pelican-Servermenü heißt Minecraft. Oben bleiben Servername, Betriebsstatus und letzte Aktualisierung sichtbar. Die Startseite beantwortet „Was läuft?“, „Was kann ich ändern?“ und „Wie komme ich zurück?“. Keine zweite Anmeldung. Andere Spiele erhalten weder Menüeintrag noch Hintergrundabfragen.

| Bereich | Was der Kunde sieht und tut | Umsetzung |
|---|---|---|
| Dashboard | Software, Spielversion, Spielerzahl, letzte Sicherung, anstehende Updates und aktuelle Aufgabe | Eigene kompakte Übersicht mit Pelican-Status |
| Konsole | Start, Stopp, Neustart und Ausgaben | Bestehende Pelican-Seite öffnen |
| Server-Software | „Originalspiel“, „Plugins“ oder „Mods“ mit kurzer Erläuterung wählen. Version, Build und Java-Vorschlag prüfen. | Geführte Auswahl auf erlaubten Profilen |
| Modpacks | Nach Name, Kategorie, Spielversion und Loader suchen. Speicherbedarf, Serverdateien und Weltfolgen prüfen. | Karten und Vergleich vor Installation |
| Mods und Plugins | „Entdecken“ und „Installiert“. Bild, Kurztext, Autor, Quelle, kompatible Version, Abhängigkeiten und Updates. | Nur passende Releases. Fremde Dateien als „Manuell hinzugefügt“ |
| Spieler | Online, offline oder unbekannt filtern. Profil, UUID, Skin, Eintritt, Werte und Inventar öffnen. | Zeitpunkt pro Datenquelle, Moderation nach Recht |
| Welten | Aktive Welt, Dimensionen, Sicherung und Hinweise zur Migration | Zunächst lesend, keine ungeprüfte Löschfunktion |
| Konfiguration | Häufige Einstellungen wie Schwierigkeit oder Spielerlimit mit Hilfetext und Neustarthinweis | Validierte Felder, unbekannte Schlüssel erhalten, Konflikte vor Speichern zeigen |
| Backups | Letzte erfolgreiche Sicherung, neue Sicherung und Wiederherstellung | Native Backup-Seite mit Serverkontext |
| Dateien | Verzeichnisse und manuell abgelegte Dateien prüfen | Nativer Dateimanager mit bestehenden Rechten |

## Beispiel für die wichtigste Ansicht

> **Survival · Online**<br>
> Paper · 4 Spieler online · Letzte Sicherung heute um 13 Uhr<br>
> **Zwei Plugins können aktualisiert werden**<br>
> Änderungen prüfen · Konsole öffnen
>
> **Geplante Änderung**<br>
> Ein Plugin wird ersetzt. Eine Bibliothek kommt hinzu. Deine Welt bleibt erhalten.<br>
> Der Server muss neu starten. Spieler werden dabei getrennt.<br>
> **Sichern und installieren** · Später

Beispielwerte sind fiktiv. Für kritische Änderungen bleibt die Sicherung verpflichtend. Bei einem blockierten Wechsel steht direkt am Ziel „Diese Spielversion ist älter als deine Welt. Wähle eine neuere Version oder stelle eine passende Sicherung auf einem Testserver wieder her.“

## Verhalten in schwierigen Situationen

- Lange Aufträge zeigen konkrete Schritte wie „Sicherung läuft“ und „Server startet“. Prozentwerte nur bei messbarem Fortschritt. Nach Tabwechsel ist derselbe Auftrag wieder sichtbar.
- Leere Trefferliste nennt aktive Filter. Bei Anbieterausfall „Katalog derzeit nicht erreichbar“ mit Zeit der letzten Daten. Fehlende Rechte von technischen Fehlern unterscheiden.
- Beispiel Spielerprofil „Online · vor 6 Sekunden bestätigt“ und darunter „Inventar · gespeichert um 13:42 Uhr“. Datum bei älteren Werten ergänzen. Unbekannte Items bleiben auswählbar.
- Desktop mit Filament-Navigation, ruhigen Flächen und einer primären Aktion je Ansicht. Auf schmalen Displays Filter als ausklappbarer Bereich, einspaltige Karten und große Schaltflächen. Inventar bei Platzmangel horizontal scrollbar mit alternativer Liste.
- Hell- und Dunkelmodus übernehmen, Status immer mit Text, Tastaturfokus sichtbar, Dialogfokus zurückgeben und Fortschritt für Screenreader ankündigen. Deutsche Texte zuerst, Übersetzungsschlüssel vorbereiten. Keine fremden Panelgrafiken übernehmen.
