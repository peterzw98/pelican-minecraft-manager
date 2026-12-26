<?php

namespace MinecraftManager\Providers;

use App\Enums\TablerIcon;
use App\Models\Subuser;
use App\Services\Servers\ServerConfigurationStructureService;
use Illuminate\Support\ServiceProvider;
use MinecraftManager\LockedConfiguration;

final class MinecraftManagerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ServerConfigurationStructureService::class, LockedConfiguration::class);
    }

    public function boot(): void
    {
        Subuser::registerCustomPermissions('minecraft', ['content', 'software', 'settings', 'players'],
            'minecraft-manager::strings.permissions', TablerIcon::Cube);
    }
}
