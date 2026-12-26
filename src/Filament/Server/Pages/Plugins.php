<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\TablerIcon;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use MinecraftManager\{LoaderProfiles, Operations, Paper, Plan};
use Throwable;

class Plugins extends CatalogPage
{
    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Packages;

    protected static ?string $slug = 'plugins';

    protected static ?int $navigationSort = 30;

    public static function canAccess(): bool
    {
        return parent::canAccess() && LoaderProfiles::kind(Filament::getTenant()) === 'paper';
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.plugins');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.plugins');
    }

    protected function projectType(): string
    {
        return 'plugin';
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->reconcileAction(),
            Action::make('open_folder')
                ->hiddenLabel()
                ->tooltip(trans('minecraft-manager::strings.actions.open_folder'))
                ->icon(TablerIcon::FolderOpen)
                ->url(fn () => ListFiles::getUrl(['path' => LoaderProfiles::folder($this->server())])),
        ];
    }

    public function table(Table $table): Table
    {
        $managed = fn (array $record) => in_array($record['state'] ?? null, ['enabled', 'disabled'], true);

        return $this->catalogTable($table)->recordActions([
            $this->changeAction('install', fn (array $record) => $this->plan('install', $record))
                ->icon(TablerIcon::Download)
                ->color('success')
                ->visible(fn (array $record) => !isset($record['state']) && !isset($this->inventory()[$record['id']])),
            $this->changeAction('update', fn (array $record) => $this->plan('install', $record))
                ->icon(TablerIcon::Refresh)
                ->color('warning')
                ->visible($managed),
            $this->changeAction('enable', fn (array $record) => $this->plan('enable', $record))
                ->icon(TablerIcon::PlayerPlay)
                ->visible(fn (array $record) => ($record['state'] ?? null) === 'disabled'),
            $this->changeAction('disable', fn (array $record) => $this->plan('disable', $record))
                ->icon(TablerIcon::PlayerPause)
                ->color('gray')
                ->visible(fn (array $record) => ($record['state'] ?? null) === 'enabled'),
            $this->changeAction('remove', fn (array $record) => $this->plan('remove', $record))
                ->icon(TablerIcon::Trash)
                ->color('danger')
                ->visible($managed),
        ]);
    }

    private function plan(string $action, array $record): array
    {
        return Operations::preview($this->server(), auth()->user(), $action, $record['id']);
    }

    private function inventory(): array
    {
        return $this->writable() ? Operations::inventory($this->server()->uuid) : [];
    }

    /** Mods that came with a Fabric or Forge pack are managed on the modpack page. */
    private function packFiles(string $uuid): array
    {
        return $this->projectType() === 'mod'
            ? array_filter(Operations::loaderPack($uuid)['files'] ?? [], fn (string $path) => str_starts_with($path, 'mods/'), ARRAY_FILTER_USE_KEY) : [];
    }

    protected function installed(): array
    {
        $server = $this->server();
        $inventory = $this->inventory();
        $members = $inventory ? (Operations::installedPack($server->uuid)['members'] ?? []) : [];
        $entries = $files = [];
        foreach ($inventory as $entry) {
            $files[] = Plan::filename($entry);
            $entries[(string) $entry['id']] = [
                'id' => (string) $entry['id'], 'title' => $entry['title'], 'version' => $entry['number'],
                'state' => match (true) {
                    in_array($entry['id'], $members, true) => 'pack',
                    default => $entry['enabled'] ? 'enabled' : 'disabled',
                },
            ];
        }
        foreach (array_keys($this->packFiles($server->uuid)) as $path) {
            $files[] = $name = basename($path);
            $entries["file:$name"] = ['id' => null, 'title' => $name, 'version' => null, 'state' => 'pack'];
        }
        try {
            $jars = Paper::jars(app(DaemonFileRepository::class)->setServer($server)->getDirectory('/'.LoaderProfiles::folder($server)));
        } catch (Throwable) {
            // A missing directory or disconnected node is not an empty inventory.
            $this->markUnreachable();
            $jars = [];
        }
        foreach (array_diff($jars, $files) as $jar) {
            $entries["file:$jar"] = ['id' => null, 'title' => $jar, 'version' => null, 'state' => 'manual'];
        }

        return $entries;
    }
}
