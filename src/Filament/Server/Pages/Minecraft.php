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
use MinecraftManager\Operations;
use Illuminate\Support\Facades\DB;
use DomainException;
use Throwable;

class Minecraft extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'tabler-packages';
    protected static ?string $slug = 'pluginverwaltung';
    protected static ?string $navigationLabel = 'Pluginverwaltung';
    protected static ?string $title = 'Pluginverwaltung';
    protected static ?int $navigationSort = 20;
    protected static string|\UnitEnum|null $navigationGroup = 'Spielverwaltung';
    protected string $view = 'minecraft-manager::minecraft';

    public string $query = '';
    #[Locked]
    public ?array $searchResult = null;

    public static function canAccess(): bool
    {
        return static::allowsTenant() && \MinecraftManager\LoaderProfiles::kind(Filament::getTenant()) === 'paper';
    }

    public static function allowsTenant(): bool
    {
        $server = Filament::getTenant();
        $user = auth()->user();

        return $server instanceof Server && $user && $user->canAccessTenant($server)
            && \MinecraftManager\LoaderProfiles::kind($server)
            && !$server->isInConflictState() && $user->can(SubuserPermission::FileRead, $server)
            && parent::canAccess();
    }

    protected function server(): Server
    {
        abort_unless(static::canAccess(), 403);

        return Filament::getTenant();
    }

    #[Locked]
    public ?array $proposal = null;
    public bool $backup = true;

    public function preview(string $action, string $id): void
    {
        $server = $this->server();
        $this->proposal = null;
        $this->backup = true;
        abort_unless(Operations::permitted($server, auth()->user()), 403);
        if (!RateLimiter::attempt('mm:preview:'.$server->uuid, 10, fn () => true)) {
            $this->addError('plan', 'Bitte warte einen Moment.');
            return;
        }
        try {
            $this->proposal = Operations::preview($server, auth()->user(), $action, $id);
        } catch (DomainException $e) {
            $this->addError('plan', $e->getMessage());
        } catch (Throwable) {
            $this->addError('plan', 'Vorschau derzeit nicht verfügbar.');
        }
    }

    public function confirmPlan(): void
    {
        $server = $this->server();
        abort_unless($this->proposal && Operations::permitted($server, auth()->user()), 403);
        try {
            Operations::submit($server, auth()->user(), $this->proposal, $this->backup);
            $this->proposal = null;
        } catch (DomainException $e) {
            $this->addError('plan', $e->getMessage());
        } catch (Throwable) {
            $this->addError('plan', 'Auftrag konnte nicht übernommen werden.');
        }
    }

    public function reconcile(int $operation): void
    {
        $server = $this->server();
        abort_unless(Operations::permitted($server, auth()->user()), 403);
        try {
            (new \MinecraftManager\ApplyPlan($operation))->reconcile($server, auth()->user());
        } catch (Throwable) {
            $this->addError('plan', 'Dateien entsprechen keinem bestätigten Stand oder Server läuft noch.');
        }
    }

    public function cancelPreview(): void
    {
        $this->proposal = null;
    }

    public function search(Modrinth $catalog): void
    {
        $server = $this->server();
        $game = Operations::game($server);
        abort_unless($game !== null, 409);
        $this->searchResult = null;
        $this->proposal = null;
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
        $game = Operations::game($server);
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

        $lab = $game && Operations::permitted($server, auth()->user());
        $inventory = $lab ? Operations::inventory($server->uuid) : [];
        $last = $lab ? DB::table('mm_operations')->where('server', $server->uuid)->latest('id')->first() : null;

        $packMembers = $lab ? (Operations::installedPack($server->uuid)['members'] ?? []) : [];

        return compact('packMembers', 'lab', 'inventory', 'last', 'server', 'game', 'links', 'jars', 'result');
    }
}
