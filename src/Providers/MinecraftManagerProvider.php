<?php

namespace MinecraftManager\Providers;

use App\Enums\TablerIcon;
use App\Models\Subuser;
use App\Services\Servers\ServerConfigurationStructureService;
use Illuminate\Support\Facades\{Artisan, Cache};
use Illuminate\Support\ServiceProvider;
use Filament\Navigation\NavigationManager;
use MinecraftManager\{LockedConfiguration, Modrinth, Navigation};

final class MinecraftManagerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ServerConfigurationStructureService::class, LockedConfiguration::class);
        $this->app->scoped(NavigationManager::class, Navigation::class);
    }

    public function boot(): void
    {
        Subuser::registerCustomPermissions('minecraft', ['content', 'software', 'settings', 'players'],
            'minecraft-manager::strings.permissions', TablerIcon::Cube);
        // Changes are only submitted through the web, so its first request after an update comes before any job.
        if (!$this->app->runningInConsole()) {
            rescue(self::refreshWorkers(...));
        }
    }

    /** Workers keep the old code and settings in memory until they are restarted. */
    public static function refreshWorkers(): void
    {
        $current = hash('sha256', serialize([Modrinth::AGENT, config('minecraft-manager')]));
        if (Cache::get('mm:installed') !== $current) {
            Cache::forever('mm:installed', $current);
            Artisan::call('queue:restart');
        }
    }
}
