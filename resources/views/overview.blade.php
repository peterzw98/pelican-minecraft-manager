<x-filament::section>
    <x-slot name="heading">{{ $server->name }}</x-slot>
    <x-slot name="description">Paper · {{ $game ? 'Minecraft '.$game.' laut Konfiguration' : 'Spielversion ungeklärt' }}</x-slot>
    <x-slot name="afterHeader"><x-filament::badge color="info">{{ $lab ? 'Testbetrieb' : 'Lesemodus' }}</x-filament::badge></x-slot>
    <div class="flex flex-wrap gap-3">
        @foreach ($links as $label => $url)
            <x-filament::button tag="a" color="gray" :href="$url">{{ $label }}</x-filament::button>
        @endforeach
    </div>
</x-filament::section>

@if ($lab)
    <x-filament::section>
        <x-slot name="heading">Verwaltete Plugins</x-slot>
        <p>Nur auf dem gestoppten Testserver. Während der Änderung keine Dateien bearbeiten und den Server nicht starten.</p>
        @if ($last)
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
        @endif
        @foreach ($inventory as $entry)
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <strong>{{ $entry['title'] }} · {{ $entry['number'] }}</strong>
                {{ $entry['enabled'] ? 'Aktiviert' : 'Deaktiviert' }}
                @unless ($last?->active)
                    <x-filament::button color="gray" wire:click="preview('{{ $entry['enabled'] ? 'disable' : 'enable' }}', '{{ $entry['id'] }}')">{{ $entry['enabled'] ? 'Deaktivieren' : 'Aktivieren' }}</x-filament::button>
                    <x-filament::button color="gray" wire:click="preview('install', '{{ $entry['id'] }}')">Update prüfen</x-filament::button>
                    <x-filament::button color="danger" wire:click="preview('remove', '{{ $entry['id'] }}')">Entfernen</x-filament::button>
                @endunless
            </div>
        @endforeach
        @error('plan') <p role="alert">{{ $message }}</p> @enderror
        @if ($proposal && $proposal['server'] === $server->uuid && !$last?->active)
            <div class="mt-4 grid gap-3">
                <strong>Änderungen für {{ $server->name }} prüfen</strong>
                @foreach ($proposal['after'] as $entry)
                    @php($prior = $proposal['before'][$entry['id']] ?? null)
                    @if ($entry !== $prior)
                        <p>{{ $entry['title'] }} · {{ $prior ? $prior['number'].' → ' : '' }}{{ $entry['number'] }} · {{ $entry['enabled'] ? 'aktiviert' : 'deaktiviert' }}</p>
                    @endif
                @endforeach
                @foreach (array_diff_key($proposal['before'], $proposal['after']) as $entry)
                    <p>{{ $entry['title'] }} entfernen · Konfiguration bleibt erhalten</p>
                @endforeach
                <p>Plugins führen beim nächsten Start fremden Code aus. Prüfe die Quelle vor der Freigabe.</p>
                <label><input type="checkbox" wire:model="backup"> Vorher sichern</label>
                <div>
                    <x-filament::button wire:click="confirmPlan" wire:loading.attr="disabled">Änderung bestätigen</x-filament::button>
                    <x-filament::button color="gray" wire:click="cancelPreview">Abbrechen</x-filament::button>
                </div>
            </div>
        @endif
    </x-filament::section>
@endif

<x-filament::section>
    <x-slot name="heading">Plugins entdecken</x-slot>
    @if ($game)
        <form wire:submit="search" class="grid gap-3">
            <label for="mm-query">Modrinth nach Paper-Plugins für {{ $game }} durchsuchen</label>
            <div class="flex flex-wrap gap-3">
                <x-filament::input.wrapper class="flex-1">
                    <x-filament::input id="mm-query" wire:model="query" placeholder="z. B. WorldEdit" maxlength="70" required />
                </x-filament::input.wrapper>
                <x-filament::button type="submit" wire:loading.attr="disabled">Suchen</x-filament::button>
            </div>
            @error('query') <p role="alert">{{ $message }}</p> @enderror
            <span wire:loading wire:target="search" role="status">Prüfe verfügbare Versionen …</span>
        </form>
        @if ($result)
            <div class="mt-4 grid gap-4" aria-live="polite">
                <p>Bis zu fünf Treffer für „{{ $result['query'] }}“ · nur stabile Versionen</p>
                @forelse ($result['items'] as $item)
                    <x-filament::section :compact="true">
                        <x-slot name="heading">{{ $item['title'] }} · {{ $item['version'] }}</x-slot>
                        <p>{{ $item['description'] }}</p>
                    @if ($lab && !$last?->active)
                        <x-filament::button wire:click="preview('install', '{{ $item['id'] }}')" wire:loading.attr="disabled">
                            {{ isset($inventory[$item['id']]) ? 'Update prüfen' : 'Installation prüfen' }}
                        </x-filament::button>
                    @endif
                        <x-filament::link :href="'https://modrinth.com/plugin/'.$item['id']" target="_blank" rel="noopener noreferrer">Auf Modrinth ansehen</x-filament::link>
                    </x-filament::section>
                @empty
                    <p>Unter den ersten fünf Treffern ist keine passende Version. Versuche einen genaueren Namen.</p>
                @endforelse
            </div>
        @endif
    @else
        <p>Für die Suche muss das Paper-Egg eine konkrete Spielversion angeben. Bei „latest“ lässt sich die Kompatibilität nicht prüfen.</p>
    @endif
</x-filament::section>

<x-filament::section>
    <x-slot name="heading">Plugin-Dateien{{ is_array($jars) ? ' · '.count($jars) : '' }}</x-slot>
    <x-slot name="description">Dateien im Ordner /plugins. Ob der Server sie geladen hat, siehst du in der Konsole.</x-slot>
    @if ($jars === null)
        <p>Der Ordner fehlt oder ist gerade nicht erreichbar.</p>
    @elseif (!$jars)
        <p>Keine JAR-Dateien gefunden.</p>
    @else
        <ul class="grid gap-2">
            @foreach ($jars as $jar)
                <li style="overflow-wrap:anywhere">{{ $jar }}</li>
            @endforeach
        </ul>
    @endif
</x-filament::section>
