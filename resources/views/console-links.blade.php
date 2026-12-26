<x-filament-widgets::widget>
    @if (\MinecraftManager\Filament\Server\Pages\Minecraft::allowsTenant())
        @php($tenant = \Filament\Facades\Filament::getTenant())
        <x-filament::section compact>
            <div class="flex flex-wrap items-center gap-3">
                <strong>Minecraft</strong>
                <x-filament::button tag="a" color="gray" :href="\MinecraftManager\Filament\Server\Pages\Overview::getUrl(tenant: $tenant)">Spielübersicht</x-filament::button>
                @if (\MinecraftManager\Filament\Server\Pages\Minecraft::canAccess())
                <x-filament::button tag="a" color="gray" :href="\MinecraftManager\Filament\Server\Pages\Minecraft::getUrl(tenant: $tenant)">Pluginverwaltung</x-filament::button>
                @endif
                <x-filament::button tag="a" color="gray" :href="\MinecraftManager\Filament\Server\Pages\Modpacks::getUrl(tenant: $tenant)">Modpacks</x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
