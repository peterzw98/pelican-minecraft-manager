<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Filament\Server\Pages\Startup;
use Filament\Facades\Filament;
use DomainException;
use Illuminate\Support\Facades\DB;
use MinecraftManager\{LoaderProfiles, RuntimeSwitch};
use MinecraftManager\Operations;

class Software extends Minecraft
{
    protected static string|\UnitEnum|null $navigationGroup = 'Spielverwaltung';
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-server';
    protected static ?string $slug = 'software';
    protected static ?string $navigationLabel = 'Server-Software';
    protected static ?string $title = 'Server-Software';
    protected static ?int $navigationSort = 10;
    protected string $view = 'minecraft-manager::software';

    public static function canAccess(): bool
    {
        return Minecraft::allowsTenant();
    }

    public string $loaderVersion = '';

    public function checkSwitch(string $target): void
    {
        $server = $this->server();
        $this->proposal = null;
        abort_unless(Operations::permitted($server, auth()->user()), 403);
        try {
            $this->proposal = RuntimeSwitch::preview($server, auth()->user(), $target, $target === 'paper' ? null : (trim($this->loaderVersion) ?: null));
        } catch (DomainException $e) {
            $this->addError('plan', $e->getMessage());
        } catch (\Throwable) {
            $this->addError('plan', 'Die Serverdateien konnten nicht geprüft werden.');
        }
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $server = Filament::getTenant();

        return [
            'server'=>$server,
            'kind'=>LoaderProfiles::kind($server),
            'loader'=>LoaderProfiles::version($server),
            'targets'=>$server->uuid === config('minecraft-manager.loader_server') && Operations::permitted($server, auth()->user())
                ? array_keys(LoaderProfiles::targets()) : [],
            'last'=>Operations::permitted($server, auth()->user()) ? DB::table('mm_operations')->where('server', $server->uuid)->latest('id')->first() : null,
            'game'=>Operations::game($server),
            'image'=>$server->image,
            'startup'=>Startup::canAccess() ? Startup::getUrl(tenant: $server) : null,
        ];
    }
}
