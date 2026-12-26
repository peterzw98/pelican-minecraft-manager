<x-filament::section>
    <x-slot name="heading">{{ $server->name }}</x-slot>
    <x-slot name="description">Paper · {{ $game ? 'Minecraft '.$game.' laut Konfiguration' : 'Spielversion ungeklärt' }}</x-slot>
    <x-slot name="afterHeader"><x-filament::badge color="info">Lesemodus</x-filament::badge></x-slot>
    <div class="flex flex-wrap gap-3">
        @foreach ($links as $label => $url)
            <x-filament::button tag="a" color="gray" :href="$url">{{ $label }}</x-filament::button>
        @endforeach
    </div>
</x-filament::section>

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
