<div role="status" @if ($last->active && $last->state !== 'blocked') wire:poll.4s @endif>
    Auftrag #{{ $last->id }} · {{ match ($last->state) {
        'queued' => 'Wartet auf den Worker',
        'checking' => 'Prüfe Server und Dateien',
        'backup' => 'Sicherung läuft',
        'download' => 'Prüfe Downloads',
        'writing' => 'Übertrage Dateien',
        'reverted' => 'Vorheriger Dateistand bestätigt.',
        'done' => 'Dateien geprüft. Starttest steht aus.',
        'blocked' => 'Änderung unterbrochen. Gesperrt bis zur manuellen Prüfung.',
        'failed-backup' => 'Sicherung fehlgeschlagen oder noch nicht fertig. Bitte Backups prüfen.',
        'failed-download' => 'Download oder Prüfsumme fehlgeschlagen.',
        default => 'Abgebrochen. Prüfe Serverstatus, Rechte und fremde JAR-Dateien.',
    } }}
    @if ($last->state === 'blocked')
        <x-filament::button color="gray" wire:click="reconcile({{ $last->id }})">Nach Reparatur erneut prüfen</x-filament::button>
    @endif
</div>
