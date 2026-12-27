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

    public static function canAccess(): bool
    {
        return parent::canAccess() && LoaderProfiles::packs(Filament::getTenant()) !== [];
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.modpacks');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.modpacks');
    }

    public function getSubheading(): ?string
    {
        $kind = LoaderProfiles::kind($this->server());

        return parent::getSubheading() ?? (LoaderProfiles::packs($this->server()) === [$kind] ? null
            : trans('minecraft-manager::strings.pack_switch', ['software' => LoaderProfiles::KINDS[$kind]['name']]));
    }

    protected function loader(): array
    {
        return LoaderProfiles::packs($this->server());
    }

    protected function projectType(): string
    {
        return 'modpack';
    }

    protected function getHeaderActions(): array
    {
        return $this->recoveryActions();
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
            $this->changeAction('remove', fn () => $this->plan('', remove: true))
                ->icon(TablerIcon::Trash)
                ->color('danger')
                ->visible(fn () => $this->activeTab === 'installed'),
        ]);
    }

    private function pack(): ?array
    {
        return Operations::loaderPack($this->server()->uuid);
    }

    private function plan(string $id, bool $remove = false): array
    {
        return LoaderPack::preview($this->server(), auth()->user(), $id, $remove);
    }

    /** A pack brings its own Minecraft version, so the catalog shows all of them. */
    protected function game(): ?string
    {
        return '';
    }

    protected function installed(): array
    {
        $pack = $this->pack();

        return $pack ? [$pack['id'] => [
            'id' => $pack['id'], 'title' => $pack['title'], 'version' => $pack['number'], 'state' => 'enabled',
        ]] : [];
    }
}
