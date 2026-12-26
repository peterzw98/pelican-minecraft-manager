<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ $server->name }}</x-slot>
        <x-slot name="description">{{ $kind }} · {{ $game ? 'Minecraft '.$game.' laut Konfiguration' : 'Spielversion ungeklärt' }}</x-slot>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($links as $label => $url)
                <x-filament::button tag="a" color="gray" :href="$url">{{ $label }}</x-filament::button>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-panels::page>
