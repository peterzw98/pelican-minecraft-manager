<?php

namespace MinecraftManager\Filament\Server\Pages;

use Filament\Facades\Filament;
use MinecraftManager\LoaderProfiles;

/** Same page as the plugins, but for the mods folder of Fabric and Forge servers. */
class Mods extends Plugins
{
    protected static ?string $slug = 'mods';

    public static function canAccess(): bool
    {
        return ManagerPage::canAccess() && in_array(LoaderProfiles::kind(Filament::getTenant()), ['fabric', 'forge'], true);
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
