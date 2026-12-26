<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ $pack['title'] ?? 'Modrinth-Pack hinzufügen' }}</x-slot>
        @if ($pack)
            <p>Installierte Version {{ $pack['number'] }}</p>
        @else
            <p>Das Paper-Profil unterstützt Packs aus kompatiblen Server-Plugins. Für Fabric, Forge und Packs mit Konfigurationsdateien sind eigene Profile nötig.</p>
        @endif
        @if ($lab && !$last?->active)
            <form wire:submit="checkPack" class="mt-4 grid gap-3">
                @unless ($pack)
                    <label for="mm-pack">Projektname aus der Modrinth-Adresse oder Projekt-ID</label>
                    <x-filament::input.wrapper>
                        <x-filament::input id="mm-pack" wire:model="project" maxlength="64" required />
                    </x-filament::input.wrapper>
                @endunless
                <div><x-filament::button type="submit" wire:loading.attr="disabled">{{ $pack ? 'Update prüfen' : 'Pack prüfen' }}</x-filament::button></div>
            </form>
            @if ($pack)
                <x-filament::button color="gray" wire:click="checkRemoval" class="mt-3">Entfernung prüfen</x-filament::button>
            @endif
            @if ($proposal && ($proposal['action'] ?? null) === 'pack' && $proposal['server'] === $server->uuid)
                <div class="mt-4 grid gap-2">
                    <strong>{{ $proposal['packAfter'] ? $proposal['packAfter']['title'].' · '.$proposal['packAfter']['number'] : 'Pack entfernen' }}</strong>
                    @foreach (($proposal['packAfter']['members'] ?? []) as $member)
                        <p>{{ $proposal['after'][$member]['title'] }} · {{ $proposal['after'][$member]['number'] }}</p>
                    @endforeach
                    @foreach (array_diff_key($proposal['before'], $proposal['after']) as $entry)
                        <p>{{ $entry['title'] }} entfernen</p>
                    @endforeach
                    <p>Vor der Änderung erstellt Pelican eine Sicherung. Der Server bleibt gestoppt.</p>
                    <div class="flex flex-wrap gap-3">
                        <x-filament::button wire:click="confirmPlan" wire:loading.attr="disabled">Sichern und {{ $proposal['packAfter'] ? ($pack ? 'aktualisieren' : 'installieren') : 'entfernen' }}</x-filament::button>
                        <x-filament::button color="gray" wire:click="cancelPreview">Abbrechen</x-filament::button>
                    </div>
                </div>
            @endif
        @endif
        @error('plan') <p role="alert">{{ $message }}</p> @enderror
        @if ($last)
            @include('minecraft-manager::operation-status')
        @endif
    </x-filament::section>
</x-filament-panels::page>
