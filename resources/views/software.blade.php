<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Paper</x-slot>
        <dl class="grid gap-3">
            <div><dt>Konfigurierte Minecraft-Version</dt><dd>{{ $game ?? 'Ungeklärt' }}</dd></div>
            <div><dt>Java-Image</dt><dd class="break-all">{{ $image }}</dd></div>
        </dl>
        @if ($startup)
            <x-filament::button tag="a" color="gray" :href="$startup" class="mt-4">Startparameter öffnen</x-filament::button>
        @endif
    </x-filament::section>
</x-filament-panels::page>
