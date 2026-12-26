<?php

return [
    'plugins' => 'Plugins',
    'mods' => 'Mods',
    'modpacks' => 'Modpacks',
    'minecraft_version' => 'Minecraft-Version',
    'last_change' => 'Letzte Änderung',
    'unknown' => 'Unbekannt',
    'read_only' => [
        'owner' => 'Nur der Besitzer des Servers kann hier Änderungen vornehmen.',
        'setup' => 'Änderungen sind erst möglich, wenn das Panel die Datenbank-Queue verwendet.',
    ],

    'software' => [
        'title' => 'Server-Software',
        'label' => 'Software',
        'loader' => 'Loader-Version',
        'loader_helper' => 'Leer lassen, um die angezeigte Version zu verwenden.',
        'description' => 'Der Server wird gesichert und anschließend neu installiert. Er muss dafür gestoppt sein und darf noch keine Welt enthalten.',
    ],

    'tabs' => [
        'all' => 'Alle',
        'installed' => 'Installiert',
    ],

    'columns' => [
        'title' => 'Name',
        'version' => 'Version',
        'state' => 'Status',
        'author' => 'Autor',
        'downloads' => 'Downloads',
        'modified' => 'Aktualisiert',
    ],

    'entry' => [
        'enabled' => 'Aktiv',
        'disabled' => 'Deaktiviert',
        'pack' => 'Teil des Modpacks',
        'manual' => 'Manuell hinzugefügt',
    ],

    'empty' => [
        'results' => 'Keine Treffer',
        'installed' => 'Nichts installiert',
        'version' => 'Keine feste Minecraft-Version eingestellt',
        'unreachable' => 'Derzeit nicht erreichbar',
    ],

    'actions' => [
        'install' => 'Installieren',
        'update' => 'Aktualisieren',
        'enable' => 'Aktivieren',
        'disable' => 'Deaktivieren',
        'remove' => 'Entfernen',
        'switch' => 'Software wechseln',
        'startup' => 'Startparameter',
        'open_folder' => 'Ordner öffnen',
        'reconcile' => 'Dateien erneut prüfen',
    ],

    'modals' => [
        'install' => ':name installieren',
        'update' => ':name aktualisieren',
        'enable' => ':name aktivieren',
        'disable' => ':name deaktivieren',
        'remove' => ':name entfernen',
        'changes' => 'Änderungen',
        'backup' => 'Vorher ein Backup erstellen',
        'backup_required' => 'Bei Modpacks wird immer ein Backup erstellt.',
    ],

    'changes' => [
        'add' => ':name :version installieren',
        'update' => ':name :old → :new',
        'enable' => ':name aktivieren',
        'disable' => ':name deaktivieren',
        'remove' => ':name entfernen, Konfiguration bleibt erhalten',
        'files' => ':count Dateien im Modpack',
        'files_removed' => ':count Dateien werden gelöscht',
    ],

    'states' => [
        'queued' => 'Wartet',
        'checking' => 'Wird geprüft',
        'backup' => 'Backup läuft',
        'download' => 'Lädt herunter',
        'writing' => 'Wird übertragen',
        'installing' => 'Wird installiert',
        'done' => 'Abgeschlossen',
        'reverted' => 'Zurückgesetzt',
        'blocked' => 'Unterbrochen',
        'failed-backup' => 'Backup fehlgeschlagen',
        'failed-download' => 'Download fehlgeschlagen',
        'failed' => 'Fehlgeschlagen',
    ],

    'notifications' => [
        'queued' => 'Änderung gestartet',
        'queued_body' => 'Der Server bleibt gestoppt, bis du ihn wieder startest.',
        'failed' => 'Änderung nicht möglich',
        'unavailable' => 'Server oder Modrinth sind gerade nicht erreichbar. Bitte versuche es später erneut.',
        'rate_limit' => 'Zu viele Anfragen. Bitte warte einen Moment.',
        'reconciled' => 'Dateien stimmen wieder überein',
        'reconcile_failed' => 'Die Dateien passen zu keinem bekannten Stand oder der Server läuft noch.',
    ],
];
