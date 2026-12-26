<?php

return [
    'plugins' => 'Plugins',
    'mods' => 'Mods',
    'modpacks' => 'Modpacks',
    'minecraft_version' => 'Minecraft version',
    'last_change' => 'Last change',
    'unknown' => 'Unknown',
    'read_only' => [
        'owner' => 'Only the server owner can make changes here.',
        'setup' => 'Changes require the panel to use the database queue.',
    ],

    'software' => [
        'title' => 'Server software',
        'label' => 'Software',
        'loader' => 'Loader version',
        'loader_helper' => 'Leave empty to use the version shown.',
        'description' => 'The server is backed up and then reinstalled. It must be stopped beforehand and must not contain a world yet.',
    ],

    'tabs' => [
        'all' => 'All',
        'installed' => 'Installed',
    ],

    'columns' => [
        'title' => 'Name',
        'version' => 'Version',
        'state' => 'Status',
        'author' => 'Author',
        'downloads' => 'Downloads',
        'modified' => 'Updated',
    ],

    'entry' => [
        'enabled' => 'Active',
        'disabled' => 'Disabled',
        'pack' => 'Part of the modpack',
        'manual' => 'Manually added',
    ],

    'empty' => [
        'results' => 'No results',
        'installed' => 'Nothing installed',
        'version' => 'No fixed Minecraft version set',
        'unreachable' => 'Currently unreachable',
    ],

    'actions' => [
        'install' => 'Install',
        'update' => 'Update',
        'enable' => 'Enable',
        'disable' => 'Disable',
        'remove' => 'Remove',
        'switch' => 'Switch software',
        'startup' => 'Startup',
        'open_folder' => 'Open folder',
        'reconcile' => 'Recheck files',
    ],

    'modals' => [
        'install' => 'Install :name',
        'update' => 'Update :name',
        'enable' => 'Enable :name',
        'disable' => 'Disable :name',
        'remove' => 'Remove :name',
        'changes' => 'Changes',
        'backup' => 'Create a backup first',
        'backup_required' => 'A backup is always created for modpacks.',
    ],

    'changes' => [
        'add' => 'Install :name :version',
        'update' => ':name :old → :new',
        'enable' => 'Enable :name',
        'disable' => 'Disable :name',
        'remove' => 'Remove :name, configuration is preserved',
        'files' => ':count files in the modpack',
        'files_removed' => ':count files will be removed',
    ],

    'states' => [
        'queued' => 'Queued',
        'checking' => 'Checking',
        'backup' => 'Backing up',
        'download' => 'Downloading',
        'writing' => 'Writing',
        'installing' => 'Installing',
        'done' => 'Completed',
        'reverted' => 'Reverted',
        'blocked' => 'Interrupted',
        'failed-backup' => 'Backup failed',
        'failed-download' => 'Download failed',
        'failed' => 'Failed',
    ],

    'notifications' => [
        'queued' => 'Change started',
        'queued_body' => 'The server remains stopped until you start it again.',
        'failed' => 'Change not possible',
        'unavailable' => 'The server or Modrinth is currently unavailable. Please try again later.',
        'rate_limit' => 'Too many requests. Please wait a moment.',
        'reconciled' => 'Files are consistent again',
        'reconcile_failed' => 'Files do not match any known state, or the server is still running.',
    ],
];

