<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ ucfirst($kind) }}{{ $loader ? ' '.$loader : '' }}</x-slot>
        <dl class="grid gap-3">
            <div><dt>Konfigurierte Minecraft-Version</dt><dd>{{ $game ?? 'Ungeklärt' }}</dd></div>
            <div><dt>Java-Image</dt><dd class="break-all">{{ $image }}</dd></div>
        </dl>
        @if ($startup)
            <x-filament::button tag="a" color="gray" :href="$startup" class="mt-4">Startparameter öffnen</x-filament::button>
        @endif
    </x-filament::section>
    @if ($targets)
        <x-filament::section>
            <x-slot name="heading">Software wechseln</x-slot>
            <p>Der Testserver wird gesichert. Pelican installiert das gewählte Egg für Minecraft 1.21.1 mit Java 21.</p>
            <div class="mt-4 grid gap-2">
                <label for="mm-loader">Gewünschte Loader-Version (optional)</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="mm-loader" wire:model="loaderVersion" maxlength="24" placeholder="Fabric 0.16.14 oder Forge 52.1.0" />
                </x-filament::input.wrapper>
            </div>
            <div class="mt-4 flex flex-wrap gap-3">
                @foreach ($targets as $target)
                    @if (($target !== $kind || $target !== 'paper') && !$last?->active)
                        <x-filament::button wire:click="checkSwitch('{{ $target }}')" wire:loading.attr="disabled">{{ ucfirst($target) }} prüfen</x-filament::button>
                    @endif
                @endforeach
            </div>
            @if ($proposal && ($proposal['action'] ?? '') === 'software' && $proposal['server'] === $server->uuid && !$last?->active)
                <div class="mt-4">
                    <p>{{ ucfirst($kind) }} → {{ ucfirst($proposal['target']) }} {{ $proposal['loader'] ?? '' }} · Minecraft 1.21.1</p>
                    <x-filament::button wire:click="confirmPlan" wire:loading.attr="disabled">Sichern und wechseln</x-filament::button>
                    <x-filament::button color="gray" wire:click="cancelPreview">Abbrechen</x-filament::button>
                </div>
            @endif
            @error('plan') <p role="alert">{{ $message }}</p> @enderror
            @if ($last)
                @include('minecraft-manager::operation-status')
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
