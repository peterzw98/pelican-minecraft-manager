<?php

namespace MinecraftManager\Filament\Server\Widgets;

use Filament\Widgets\Widget;
use MinecraftManager\Filament\Server\Pages\Minecraft;

class MinecraftLinks extends Widget
{
    protected string $view = 'minecraft-manager::console-links';
    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Minecraft::allowsTenant();
    }
}
