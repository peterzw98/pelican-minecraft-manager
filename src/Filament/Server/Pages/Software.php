<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Filament\Server\Pages\Startup;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use MinecraftManager\Operations;

class Software extends Page
{
    protected static string|\UnitEnum|null $navigationGroup = 'Spielverwaltung';
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-server';
    protected static ?string $navigationLabel = 'Server-Software';
    protected static ?string $title = 'Server-Software';
    protected static ?int $navigationSort = 10;
    protected string $view = 'minecraft-manager::software';

    public static function canAccess(): bool
    {
        return Minecraft::canAccess();
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $server = Filament::getTenant();

        return [
            'game'=>Operations::game($server),
            'image'=>$server->image,
            'startup'=>Startup::canAccess() ? Startup::getUrl(tenant: $server) : null,
        ];
    }
}
