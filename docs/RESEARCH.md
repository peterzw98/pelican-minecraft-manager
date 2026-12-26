# Bestandsaufnahme und Auswahl der technischen Grundlage

Stand 26.12.2026. Untersucht wurden Dokumentation, Release-Seiten, Routen, Projektbeschreibungen, Lizenzangaben und öffentlich abrufbare Metadaten. Die Funktionsangaben der Vergleichsprojekte sind Aussagen ihrer Autoren. Es gab weder einen Lauf mit Kundendaten noch ein Audit des Fremdcodes.

## Was Pelican bereits bereitstellt

| Grundlage | Beobachtung | Konsequenz |
|---|---|---|
| [Panel 1.0.1](https://github.com/pelican/panel/releases/tag/v1.0.1), [AGPL-3.0](https://github.com/pelican/panel) | Laravel und Filament. Das frühere [pelican-dev](https://github.com/pelican-dev) verweist auf pelican. | Gegen diesen Stand beginnen. Die tatsächliche Betreiberinstallation ist unbekannt. |
| [Plugin-Handbuch](https://pelican.dev/docs/panel/advanced/plugins/) | Artisan-Generator p:plugin:make, plugin.json, Plugin-Klasse, Service Provider, Discovery für Migrationen, Views und Übersetzungen. API-Version 1. Server ist Tenant im Filament-Panel server. | Manifest auf server begrenzen. Admin-Einstellungen nur bei Bedarf separat registrieren. panel_version zunächst exakt 1.0.1. Paketabhängigkeiten über composer_packages. |
| [Kompatibilitätsregeln](https://pelican.dev/docs/panel/advanced/plugins/#compatibility-policy) | Manifest, Discovery, HasPluginSettings und Versionssemantik bilden die stabile Basis. Interne Dienste, Models und Filament-Details können sich ändern. Auch Registrierungshooks sind nur bestmöglich stabil. | Integrationscode isolieren, nach jedem Update Vertragstests. Subuser::registerCustomPermissions für Kundenrechte, Role für administrative Rechte. |
| [Client-Routen 1.0.1](https://github.com/pelican/panel/blob/v1.0.1/routes/api-client.php) | Unter /api/client/servers/{uuid} liegen websocket, command, power, files, backups, startup und settings. Zugriff und Ressourcenzuordnung sind eigene Middleware-Schritte. | Dateiliste, Inhalt, Upload, Umbenennen, Backupstatus, Restore und Docker-Image sind Anknüpfungspunkte. Eigene Aktionen erben diese Prüfungen nicht automatisch. |
| [Wings 1.0.0](https://github.com/pelican/wings/releases/tag/v1.0.0), [MIT](https://github.com/pelican/wings), [Router](https://github.com/pelican/wings/blob/v1.0.0/router/router.go) | Serverbezogene Power-, Command-, WebSocket-, Backup-, Restore-, Reinstall- und Dateioperationen. Remote-Pull hängt von der Node-Konfiguration ab. | Über das Panel vermitteln. Kein Node-Token im Browser. Einzeloperationen ergeben keine Transaktion. Keine generische Inventar- oder Modpack-API erkennbar. |

Die Client-Routen sind ein Funktionsnachweis. Ein Plugin kann nicht voraussetzen, dass interne Aufrufe dieselben Nebenwirkungen, Events und Autorisierungen auslösen. Im ersten Test sind insbesondere binäre Übertragung großer JARs, Backupabschluss, Status nach Worker-Neustart und Verhalten bei ausgeschaltetem Remote-Pull zu messen.

## Vergleich der Projekte

| Projekt und Lizenz laut Repository | Verwertbare Funktion | Grenze und Empfehlung |
|---|---|---|
| [Pelican Minecraft Modrinth](https://github.com/pelican/plugins/tree/main/minecraft-modrinth), [GPLv3](https://github.com/pelican/plugins/blob/main/minecraft-modrinth/LICENSE) | Manifest 1.1.3, API 1. Egg-Features modrinth_mods und modrinth_plugins, Minecraft- und Loader-Tags. Suche, Versionsfilter, Installation, Update, Entfernen, Deutsch. | Beste Referenz für native Einbindung. Kein dokumentierter Gesamtprozess für Software, Packs und Spieler. Vorhandene Installationen nur nach Hash-Abgleich übernehmen. |
| [cosmii02 Modpack Manager](https://github.com/cosmii02/pelican-modpackmanager), MIT laut GitHub | Engster Kandidat. Vier Packquellen, Loader, Wechsel von Eggs, Backup, Erhalt von Welten, Einzelmods und Plugins. | Fork spart voraussichtlich Katalogarbeit. Automatischer Egg-Import und Bereinigung greifen tief in den Betrieb ein. Vor Wiederverwendung Anbieterlogik auf Trennbarkeit, Rechte und Tests prüfen. |
| [Fate9707](https://github.com/Fate9707/pelican-minecraft-plugins), GPLv3 | Modrinth, Hangar und Spigot-Beta, Versionsauswahl. | Gute Vergleichsbasis für Pluginfilter. Deckt keine vollständige Mod- und Spielerverwaltung ab. |
| [CCBlueX Minecraft Content](https://github.com/CCBlueX/Pterodactyl-Extension-Minecraft-Content), MIT | Für Pterodactyl 2.0. Software, Packs, Backup und Schutz vor Welt-Downgrade. | Geeignet für Ablaufvergleich und Testfälle. Andere Erweiterungsschnittstelle, kein direkter Pelican-Einbau. |
| [Enforcer0952](https://github.com/Enforcer0952/pterodactyl-v2-extensions), GPL-3.0 | Modrinth, Spieler und Konsolenergänzung für Pterodactyl. | Interaktionsmuster untersuchen. Keine Annahme über Live-Inventare oder kompatible Berechtigungen. |
| [Pelican Minecraft Eggs](https://github.com/pelican-eggs/minecraft), MIT | Getrennte Java- und Bedrock-Vorlagen, teils mehrere Exportformate. | Passendes Pelican-Format wählen. Installationsskripte, Images und Variablen je Revision überprüfen. |
| [itzg mc-image-helper](https://github.com/itzg/mc-image-helper), MIT | Bestehendes CLI für Minecraft-Images und Artefaktverwaltung. | Für komplexe Installer im isolierten Container evaluieren. Zusätzliche Java-Laufzeit und Dateizugriff sprechen gegen Einsatz im Panelprozess. |
| [PocketMine NBT](https://github.com/pmmp/NBT), LGPL-3.0 | PHP, BigEndianNbtSerializer für Java. README nennt fehlendes TAG_LongArray. | Nur nach Tests mit echten Formatvarianten verwenden. Bei unbekannten Tags keine Teilwerte vortäuschen. |

## Entscheidung und Lizenzgrenzen

Eine Erweiterung des offiziellen Plugins wäre bei reiner Modrinth-Verwaltung die günstigste Wahl. Für reinen Packbetrieb wäre cosmii02 der erste Testkandidat. Hier müssen Software, Einzeldateien und Packs dieselbe Eigentümerliste, Rechteprüfung und Wiederherstellung verwenden. Dazu kommt eine unabhängige Spieleransicht. Ein kleines eigenes Plugin mit diesen gemeinsamen Regeln vermeidet eine dauerhafte Abspaltung der fremden Oberflächen. Die Empfehlung beruht auf dem Funktionsvergleich. Vor einem eigenen Pack-Installer gezielt prüfen, ob sich ein vorhandener Resolver unverändert einsetzen lässt.

[Pelicans Lizenzhinweise](https://pelican.dev/docs/panel/advanced/plugins/) gestatten eine eigene Plugin-Lizenz. Vorschlag [GPLv3](https://www.gnu.org/licenses/gpl-3.0.html) für das eigenständige Werk, ohne Panel-Code zu kopieren. Vor jeder Übernahme Commit, genaue Lizenzvariante, Dateiköpfe und Abhängigkeiten prüfen. MIT-Hinweise erhalten, bei GPL-Verteilung Quelltextpflichten berücksichtigen, LGPL-Bibliothek austauschbar halten. Bei Kombination mit AGPL-Code gesondert die Netzwerkpflichten prüfen. Repository-Lizenzen gelten nicht automatisch für heruntergeladene JARs, Bilder, Modpacks oder Anbieterzugänge. Keine rechtliche Freigabe für Weiterverteilung abgeleitet.
