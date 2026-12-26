<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Filament\Server\Pages\Console;
use App\Filament\Server\Resources\Backups\BackupResource;
use App\Filament\Server\Resources\Files\FileResource;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use MinecraftManager\Modrinth;
use MinecraftManager\Paper;
use Throwable;

class Minecraft extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-packages';
    protected static ?string $slug = 'minecraft-manager';
    protected string $view = 'minecraft-manager::minecraft';

    public string $query = '';
    #[Locked]
    public ?array $searchResult = null;

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();
        $user = auth()->user();

        return $server instanceof Server && $user && $user->canAccessTenant($server)
            && Paper::enabled(config('minecraft-manager.paper_eggs', []), $server->egg->uuid, $server->egg->tags ?? [])
            && !$server->isInConflictState() && $user->can(SubuserPermission::FileRead, $server)
            && parent::canAccess();
    }

    private function server(): Server
    {
        abort_unless(static::canAccess(), 403);

        return Filament::getTenant();
    }

    private function version(Server $server): ?string
    {
        $vars = [];
        foreach ($server->variables as $var) {
            $vars[$var->env_variable] = $var->server_value ?? $var->default_value;
        }

        return Paper::version($vars);
    }

    public function search(Modrinth $catalog): void
    {
        $server = $this->server();
        $game = $this->version($server);
        abort_unless($game !== null, 409);
        $this->searchResult = null;
        $this->query = trim($this->query);
        $this->validate(['query' => 'required|string|min:2|max:70'], [
            'query.*' => 'Bitte gib 2 bis 70 Zeichen ein.',
        ]);

        $key = 'mm:search:'.auth()->id().':'.$server->uuid;
        if (!RateLimiter::attempt($key, 10, fn () => true)) {
            $this->addError('query', 'Bitte warte einen Moment bis zur nächsten Suche.');
            return;
        }

        try {
            $this->searchResult = [
                'server' => $server->uuid, 'game' => $game, 'query' => $this->query,
                'items' => $catalog->search($this->query, $game),
            ];
        } catch (Throwable) {
            $this->addError('query', 'Modrinth ist gerade nicht erreichbar. Bitte versuche es später erneut.');
        }
    }

    protected function getViewData(): array
    {
        $server = $this->server();
        $game = $this->version($server);
        $links = ['Konsole' => Console::getUrl(tenant: $server)];
        if (FileResource::canViewAny()) {
            $links['Dateien'] = FileResource::getUrl(tenant: $server);
        }
        if (BackupResource::canViewAny()) {
            $links['Backups'] = BackupResource::getUrl(tenant: $server);
        }

        $jars = null;
        try {
            $files = app(DaemonFileRepository::class)->setServer($server)->getDirectory('/plugins');
            $jars = Paper::jars($files);
        } catch (Throwable) {
            // A missing directory or disconnected node is not an empty inventory.
        }

        $result = $this->searchResult;
        if (($result['server'] ?? null) !== $server->uuid || ($result['game'] ?? null) !== $game) {
            $result = null;
        }

        return compact('server', 'game', 'links', 'jars', 'result');
    }
}
