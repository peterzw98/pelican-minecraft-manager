<?php

namespace MinecraftManager;

use Filament\Contracts\Plugin;
use Filament\Panel;
use MinecraftManager\Filament\Server\Pages\{Modpacks, Mods, Plugins, Software};

final class MinecraftManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'minecraft-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([Plugins::class, Mods::class, Modpacks::class, Software::class]);
        }
    }

    public function boot(Panel $panel): void {}
}
