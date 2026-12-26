<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\TablerIcon;
use Filament\Facades\Filament;
use Filament\Tables\Table;
use MinecraftManager\{LoaderPack, LoaderProfiles, Operations};

class Modpacks extends CatalogPage
{
    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Box;

    protected static ?string $slug = 'modpacks';

    protected static ?int $navigationSort = 31;

    /** Paper cannot load mods. The page only stays available there while an older pack is still installed. */
    public static function canAccess(): bool
    {
        return parent::canAccess() && (LoaderProfiles::kind(Filament::getTenant()) !== 'paper'
            || Operations::installedPack(Filament::getTenant()->uuid) !== null);
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.modpacks');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.modpacks');
    }

    protected function projectType(): string
    {
        return 'modpack';
    }

    protected function getHeaderActions(): array
    {
        return [$this->reconcileAction()];
    }

    public function table(Table $table): Table
    {
        return $this->catalogTable($table)->recordActions([
            $this->changeAction('install', fn (array $record) => $this->plan($record['id']))
                ->icon(TablerIcon::Download)
                ->color('success')
                ->visible(fn () => $this->activeTab !== 'installed' && $this->pack() === null),
            $this->changeAction('update', fn () => $this->plan($this->pack()['id']))
                ->icon(TablerIcon::Refresh)
                ->color('warning')
                ->visible(fn () => $this->activeTab === 'installed'),
            $this->changeAction('remove', fn () => $this->removal())
                ->icon(TablerIcon::Trash)
                ->color('danger')
                ->visible(fn () => $this->activeTab === 'installed'),
        ]);
    }

    private function paper(): bool
    {
        return LoaderProfiles::kind($this->server()) === 'paper';
    }

    private function pack(): ?array
    {
        $uuid = $this->server()->uuid;

        return $this->paper() ? Operations::installedPack($uuid) : Operations::loaderPack($uuid);
    }

    private function plan(string $id): array
    {
        return $this->paper()
            ? Operations::packPreview($this->server(), auth()->user(), $id)
            : LoaderPack::preview($this->server(), auth()->user(), $id);
    }

    private function removal(): array
    {
        return $this->paper()
            ? Operations::removePackPreview($this->server(), auth()->user())
            : LoaderPack::preview($this->server(), auth()->user(), '', remove: true);
    }

    protected function installed(): array
    {
        $pack = $this->pack();

        return $pack ? [$pack['id'] => [
            'id' => $pack['id'], 'title' => $pack['title'], 'version' => $pack['number'], 'state' => 'enabled',
        ]] : [];
    }
}
