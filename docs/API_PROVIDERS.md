# Kataloge, Versionen und Installationswege

Alle Anbieterzugriffe erfolgen serverseitig. Die Links führen zu Verträgen, Metadaten oder Anbieterhinweisen. Ein erreichbarer Endpunkt belegt weder ein SLA noch eine Lizenz zum Spiegeln. Vor Freischaltung je Anbieter Nutzungsbedingungen, kommerziellen Einsatz, Attribution, Bildnutzung und zulässige Zwischenspeicherung dokumentieren. Lizenz eines einzelnen Projekts separat anzeigen. Keine Weiterverteilung aus einem eigenen JAR-Archiv.

## Softwarematrix

| Software | Versionsquelle und Auswahl | Geplanter Installationsweg und Grenze |
|---|---|---|
| Vanilla | [Mojang-Manifest](https://piston-meta.mojang.com/mc/game/version_manifest_v2.json) → JSON der gewählten Version → downloads.server und javaVersion | Nur Releases mit Serverartefakt. Größe und veröffentlichten Digest prüfen. Kein automatisches Akzeptieren der [EULA](https://www.minecraft.net/en-us/eula). |
| Paper | [Fill v3](https://docs.papermc.io/misc/downloads-service/) → Projekt paper → Version → stabiler Build mit Serverdownload | Identifizierender User-Agent mit Kontakt. Build und Prüfsumme festhalten. JAR ins geprüfte Startziel. [Java-Tabelle](https://docs.papermc.io/paper/getting-started/) beachten, etwa Java 25 ab 26.1. |
| Purpur | [API v2](https://api.purpurmc.org/v2/purpur) → Version → Build → Download | Konkreten Build festschreiben. Java und Integritätsnachweis separat prüfen. Paper-Kompatibilität nicht für jede Erweiterung voraussetzen. |
| Spigot | [BuildTools](https://www.spigotmc.org/wiki/buildtools/) und [Revisionen](https://hub.spigotmc.org/versions/) | Freigegebene Revision mit BuildTools in isolierter Umgebung bauen. Git, JDK, Speicher und Zeitbudget berücksichtigen. Keine inoffiziellen Binärspiegel. Später, nur bei geklärter Nutzung. |
| Fabric | [Fabric Meta](https://meta.fabricmc.net/) über v2/versions/game, loader/{game} und installer | Stabile kompatible Kombination aus Spiel, Loader und Installer fixieren. Server-Launcher samt erforderlichen Dateien über das Profil. Fabric API ist eine separate Mod. |
| Forge | [Promotions](https://files.minecraftforge.net/net/minecraftforge/forge/promotions_slim.json) für Empfehlungen, [Maven](https://maven.minecraftforge.net/net/minecraftforge/forge/maven-metadata.xml) für weitere Artefakte | MC- und Forge-Version paarweise prüfen. Serverinstaller isolieren, Bibliotheken und Startargumente versionsabhängig übernehmen. Promotions allein sind unvollständig. |
| NeoForge | [Maven](https://maven.neoforged.net/releases/net/neoforged/neoforge/maven-metadata.xml) und [Serveranleitung](https://docs.neoforged.net/user/docs/server/) | Zuordnung zur Spielversion anhand geprüfter Metadaten und Profile. Installer im Servermodus, generierte Argumentdateien validieren. Keine reine Präfixheuristik. |
| Quilt | [Quilt Meta](https://meta.quiltmc.org/openapi.yaml), [Installation](https://quiltmc.org/en/install/server/) | Spiel, Loader und Installer abgleichen. Server-Launcher gesondert testen. Fabric-Mods nur bei explizitem Kompatibilitätsnachweis anbieten. |

Auswahl in der Oberfläche über Namen und Versionen. Intern immer auf exakte IDs auflösen. Schnittmenge aus Spielanforderung, konkretem Build, Loader, Pack, unterstützten JDKs und freigegebenen Egg-Images bilden. Bei leerer oder unbekannter Schnittmenge stoppen. Keine automatische Auswahl des höchsten Java-Majors. Snapshots und Vorabversionen standardmäßig ausblenden. Versionen anhand Herstellerreihenfolge und Release-Metadaten sortieren.

## Anbieter für Erweiterungen und Packs

| Anbieter | Integration | Entscheidung |
|---|---|---|
| [Modrinth](https://docs.modrinth.com/api/) | v2/search mit Facetten, project/{id}/version, version/{id}, version_file/{hash}. Projektseite, Icon, Versionen, Loader, Dateihashes, Abhängigkeiten und Servereignung kombinieren. | Erste Quelle für Mods, Plugins und Packs. Eindeutiger User-Agent, laut Dokumentation derzeit 300 Anfragen pro Minute. Restbudget und Reset aus Antwortheadern auswerten. |
| [CurseForge](https://docs.curseforge.com/rest-api/) | x-api-key, mods/search, Moddateien, Relationen und serverPackFileId. Verteilungsvorgaben einschließlich allowModDistribution und tatsächliche Downloadfreigabe prüfen. | Erst nach passendem [API-Zugang](https://console.curseforge.com/). Bei gesperrter Datei weder URL erraten noch Ersatzspiegel verwenden. Seit 0.9.0 umgesetzt, seit 1.0.0 auch für Packs ohne Serverpaket. Ohne Schlüssel optional über einen Spiegel der API, siehe [Entscheidung 14](DECISIONS.md). |
| [Feed The Beast](https://www.feed-the-beast.com/blog/p/ftb-api) | FTB gestattet laut Hinweis wieder Drittanbieter-Launchern API-Zugriff und bittet um eigene Clientkennung. [Pack-API](https://api.modpacks.ch/public/modpack/featured/10) als Prüfpunkt. | Hosting-Nutzung, Limits und unbeaufsichtigte Serverinstallation gesondert klären. Nur Releases mit geprüftem Serverweg. Keine Annahme aus Launcherfreigabe ableiten. |
| [Hangar](https://hangar.papermc.io/api-docs) | Paper-Projekte, Versionen, Plattformen und Dateien. Mit Versionsbereich der konkreten Plattform abgleichen. | Seit 1.0.0 zweite Pluginquelle. Externe Downloads und unklare Abhängigkeiten werden abgelehnt. |
| [Spiget](https://spiget.org/documentation/) | Inoffizieller Spigot-Ressourcenkatalog. Getestete Versionen sind keine vollständige Kompatibilitätszusage. | Zunächst nur Recherche. Premiumressourcen, externe Links und unbestätigte Builds aus dem installierbaren Katalog ausschließen. |
| [ATLauncher](https://github.com/ATLauncher/ATLauncher) | Möglicher weiterer Packanbieter. Im Vergleichsprojekt cosmii02 vertreten. | Nachrangig. Zuerst stabilen Serverpack-Vertrag, Nutzungsrechte und Mehrwert gegenüber Modrinth belegen. |

## Resolver und Lebenszyklus

1. Filter nach Name, Kategorie, Typ, MC-Version und Loader an die Quelle geben. Für Erweiterungen auf dem aktiven Server strikt nachfiltern. Erst wenn **eine einzelne Version** alle Kriterien zugleich erfüllt, darf die Karte erscheinen. Kein Treffer allein aufgrund getrennter Projekt-Tags. Unbekannte Servereignung ausblenden. Für Packs getrennte Zielauswahl mit sichtbarem Softwarewechsel.
2. Version vor Projektvorgabe beachten. Pflichtabhängigkeiten rekursiv auflösen, optionale anbieten, eingebettete nicht doppelt installieren, Konflikte blockieren. Knoten aus Anbieter, Projekt und Release bilden. Bei widersprüchlichen Pins, nicht auflösbaren Zyklen, zu vielen Knoten oder Zeitüberschreitung mit Abhängigkeitskette abbrechen. Keine stillen Anbieterwechsel.
3. Genau eine zulässige Serverdatei auswählen. Downloads und Eigentümer festhalten. Bei sauberem, risikoarmem Plan genügt ein Installationsklick. Zusätzliche Folgen wie Neustart, kostenpflichtige Sicherung oder Softwarewechsel separat bestätigen. Keine Ausführung im Webprozess.
4. Zum Deaktivieren bei Stillstand in einen reservierten Ordner außerhalb der Scanpfade verschieben. Abhängige Einträge vorher prüfen. Reaktivierung nur nach erneutem Abgleich. Bei Deinstallation Konfiguration und gemeinsame Bibliotheken erhalten. Fremde Dateien zunächst nur anzeigen.
5. Updates periodisch mit begrenzten Abfragen gegen den fixierten Spiel-, Loader- und Releasekanal prüfen. Neue Version als Differenz anbieten. Geänderte Dateien, gemeinsame Abhängigkeiten und Versionssprünge hervorheben. Kein automatisches Update beim Serverstart.

## Modpacks

Bei [mrpack](https://support.modrinth.com/en/articles/8802351-modrinth-modpack-format-mrpack) modrinth.index.json validieren. Spiel und Loader aus dependencies ableiten. Serverseitig ausgeschlossene Dateien überspringen, optionale explizit wählen, Hashes und alle Pfade prüfen. Erst overrides, dann server-overrides anwenden. client-overrides ignorieren. Überschreiben sensibler Dateien bleibt auch über diese Ebenen gesperrt. Kein ungeprüftes Installationsskript starten.

Bei CurseForge Export-Manifest und echtes Serverarchiv unterscheiden. IDs über die offizielle API auflösen, fehlende Rechte oder Client-only-Inhalte als konkrete Blocker nennen. Ein Archiv ohne stabiles Servermanifest braucht ein getestetes Spezialprofil.

Updates vergleichen alten Packbestand, aktuellen Dateistand und neues Manifest. Unveränderte verwaltete Dateien dürfen ersetzt werden. Lokal geänderte Konfigurationen als Konflikt vorlegen. Entfernte Dateien nur bei passendem alten Hash und ohne weitere Nutzer auslagern. Welt, Spielerdaten, Zugangsdaten und individuelle Einstellungen schützen. Vor Modentfernung Weltkompatibilität und Wiederherstellung prüfen.
