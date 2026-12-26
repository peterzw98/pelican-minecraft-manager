# Minecraft Manager für Pelican

**Architekturvorschlag · 26.12.2026 · Freigabe ausstehend**

Ein Kunde soll eine passende Erweiterung finden, die Folgen einer Änderung verstehen und seinen Server bei Problemen wiederherstellen können. Ziel ist Minecraft Java Edition. Bedrock, Proxys und andere Spiele bleiben außerhalb des ersten Umfangs.

## Empfehlung

Ein eigenständiges Pelican-Plugin ergänzt das Serverpanel. Der Betreiber ordnet geprüften Eggs Installationsprofile zu. Kunden wählen verständliche Ziele wie „Paper mit Plugins“. Der Manager ermittelt Build und Java-Image, zeigt die betroffenen Dateien und startet nach Bestätigung einen überwachten Auftrag. Konsolen-, Datei- und Backupfunktionen bleiben bei Pelican.

Als erster durchgängiger Test dient ein entbehrlicher Paper-Testserver mit einer Modrinth-Erweiterung. Erst wenn Installation, Rechteentzug, Abbruch und Wiederherstellung nachweislich funktionieren, folgen Softwarewechsel und Modpacks.

## Lesereihenfolge

1. [Entscheidungen zur Freigabe](docs/DECISIONS.md) und [Vergleich der Eggs](docs/EGG_STRATEGY.md)
2. [Bestandsaufnahme und Fork-Kandidaten](docs/RESEARCH.md) sowie [Anbieter und Installationswege](docs/API_PROVIDERS.md)
3. [Architektur, Datenmodell und Aktionen](docs/ARCHITECTURE.md) und [Sicherheit und Wiederanlauf](docs/SECURITY.md)
4. [Spielerdaten und Inventar](docs/PLAYERS.md), [Bedienkonzept](docs/UX.md) und [Usability-Tests](docs/UX_TESTS.md)
5. [Machbarkeit, Reihenfolge und Abnahme](docs/ROADMAP.md)

Das Repository enthält ausschließlich Planung. Es gibt noch kein installierbares Paket, keine Datenbankmigration und keine Änderungen an einem Panel. Quellenprüfung und Konzept ersetzen keinen Test auf einer konkreten Installation.

[GPL-3.0-only](LICENSE) ist die vorgeschlagene Projektlizenz. Die Wahl ist vor Veröffentlichung zu bestätigen. Keine fremden Plugin-Quellen, Spielinhalte oder Serverdateien sind enthalten.
