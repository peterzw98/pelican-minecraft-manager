<?php

namespace MinecraftManager;

use App\Filament\Server\Pages\{Console, Mounts, Settings, Startup};
use App\Filament\Server\Resources\{Allocations\AllocationResource, Backups\BackupResource, Databases\DatabaseResource, Files\FileResource, Schedules\ScheduleResource, Subusers\SubuserResource};
use App\Models\Server;
use Filament\Facades\Filament;
use Filament\Navigation\{NavigationGroup, NavigationManager};
use MinecraftManager\Filament\Server\Pages\{GameSettings, Modpacks, Mods, Overview, Players, Plugins, Software};

/** Sorts the menu of Minecraft servers into groups. Pages this plugin does not know, for example from a newer panel, end up in the last group. */
final class Navigation extends NavigationManager
{
    private const TOP = [Overview::class, Console::class, Players::class, Plugins::class, Mods::class, Modpacks::class, FileResource::class, BackupResource::class];

    private const CONFIGURATION = [GameSettings::class, Software::class, Startup::class, ScheduleResource::class, DatabaseResource::class,
        AllocationResource::class, SubuserResource::class, Mounts::class, Settings::class];

    public function mountNavigation(): void
    {
        parent::mountNavigation();
        $server = Filament::getTenant();
        if ($this->panel->getId() !== 'server' || !$server instanceof Server || LoaderProfiles::kind($server) === null) {
            return;
        }

        $configuration = trans('minecraft-manager::strings.navigation.configuration');
        $more = trans('minecraft-manager::strings.navigation.more');
        $this->navigationGroups([NavigationGroup::make($configuration), NavigationGroup::make($more)]);
        foreach ($this->navigationItems as $item) {
            // Entries of other plugins that already have a group or a parent keep their place.
            if ($item->getGroup() !== null || $item->getParentItem() !== null) {
                continue;
            }
            $key = $item->getKey();
            if (($position = array_search($key, self::TOP, true)) !== false) {
                $item->sort($position);
            } elseif (($position = array_search($key, self::CONFIGURATION, true)) !== false) {
                $item->group($configuration)->sort($position);
            } else {
                $item->group($more);
            }
        }
    }
}
