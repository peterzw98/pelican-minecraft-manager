<?php

namespace MinecraftManager;

use App\Enums\ConsoleWidgetPosition;
use App\Filament\Server\Pages\Console;
use MinecraftManager\Filament\Server\Pages\{Overview, Software, Modpacks};
use MinecraftManager\Filament\Server\Widgets\MinecraftLinks;
use Filament\Contracts\Plugin;
use Filament\Panel;
use MinecraftManager\Filament\Server\Pages\Minecraft;

final class MinecraftManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'minecraft-manager';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() === 'server') {
            $panel->pages([Overview::class, Software::class, Minecraft::class, Modpacks::class]);
            Console::registerCustomWidgets(ConsoleWidgetPosition::AboveConsole, [MinecraftLinks::class]);
        }
    }

    public function boot(Panel $panel): void {}
}
