<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Filament\Server\Pages\Console;
use App\Filament\Server\Resources\Backups\BackupResource;
use App\Filament\Server\Resources\Files\FileResource;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use MinecraftManager\Operations;

class Overview extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-dashboard';
    protected static ?string $navigationLabel = 'Spielübersicht';
    protected static ?string $title = 'Minecraft';
    protected static ?int $navigationSort = 0;
    protected static ?string $slug = 'minecraft-manager';
    protected string $view = 'minecraft-manager::dashboard';

    public static function canAccess(): bool
    {
        return Minecraft::allowsTenant();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $server = Filament::getTenant();
        $links = [
            'Konsole' => Console::getUrl(tenant: $server),
            'Server-Software' => Software::getUrl(tenant: $server),
            'Modpacks' => Modpacks::getUrl(tenant: $server),
        ];
        if (Minecraft::canAccess()) {
            $links['Pluginverwaltung'] = Minecraft::getUrl(tenant: $server);
        }
        if (FileResource::canViewAny()) {
            $links['Dateien'] = FileResource::getUrl(tenant: $server);
        }
        if (BackupResource::canViewAny()) {
            $links['Backups'] = BackupResource::getUrl(tenant: $server);
        }

        return ['server'=>$server, 'game'=>Operations::game($server), 'links'=>$links, 'kind'=>ucfirst(\MinecraftManager\LoaderProfiles::kind($server))];
    }
}
