<?php

namespace MinecraftManager\Filament\Server\Pages;

use Filament\Facades\Filament;
use MinecraftManager\LoaderProfiles;

/** Same page as the plugins, but for the mods folder. */
class Mods extends Plugins
{
    protected static ?string $slug = 'mods';

    public static function canAccess(): bool
    {
        return ManagerPage::canAccess() && LoaderProfiles::folder(Filament::getTenant()) === 'mods';
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.mods');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.mods');
    }

    protected function projectType(): string
    {
        return 'mod';
    }
}
