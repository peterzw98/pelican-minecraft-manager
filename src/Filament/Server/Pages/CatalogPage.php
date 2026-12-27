<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\TablerIcon;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use MinecraftManager\{CurseForge, Hangar, LoaderProfiles, Modrinth, Problem};
use Throwable;

abstract class CatalogPage extends ManagerPage implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    private const PER_PAGE = 20;

    private bool $unreachable = false;

    private bool $throttled = false;

    /** Project type shown in the catalog. */
    abstract protected function projectType(): string;

    /** @return array<string, array<string, mixed>> Installed entries keyed by record key. */
    abstract protected function installed(): array;

    public function mount(): void
    {
        $this->server();
        $this->loadDefaultActiveTab();
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $more = [
            // Hangar only lists plugins for Paper.
            ...($this->loader() === 'paper' ? ['hangar' => Tab::make('Hangar')] : []),
            ...(CurseForge::available() ? ['curseforge' => Tab::make('CurseForge')] : []),
        ];

        return [
            'all' => Tab::make($more ? 'Modrinth' : trans('minecraft-manager::strings.tabs.all')),
            ...$more,
            'installed' => Tab::make(trans('minecraft-manager::strings.tabs.installed')),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->statusEntries(),
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    protected function catalogTable(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int $page) => $this->entries(trim((string) $search), $page))
            ->paginated([self::PER_PAGE])
            ->poll(fn () => $this->pollingInterval())
            ->columns([
                ImageColumn::make('icon')
                    ->imageSize(40)
                    ->square()
                    ->label('')
                    ->visible(fn () => $this->activeTab !== 'installed'),
                TextColumn::make('title')
                    ->label(trans('minecraft-manager::strings.columns.title'))
                    ->searchable()
                    ->wrap()
                    // Descriptions can contain long slash-separated lists that would push the actions out of view.
                    ->extraCellAttributes(['style' => 'min-width: 14rem; overflow-wrap: anywhere'])
                    ->description(fn (array $record) => str($record['description'] ?? '')->limit(120)->toString() ?: null),
                TextColumn::make('version')
                    ->label(trans('minecraft-manager::strings.columns.version'))
                    ->placeholder('–')
                    ->visible(fn () => $this->activeTab === 'installed'),
                TextColumn::make('state')
                    ->label(trans('minecraft-manager::strings.columns.state'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => trans("minecraft-manager::strings.entry.$state"))
                    ->color(fn (string $state) => $state === 'enabled' ? 'success' : 'gray')
                    ->visible(fn () => $this->activeTab === 'installed'),
                TextColumn::make('author')
                    ->label(trans('minecraft-manager::strings.columns.author'))
                    ->visibleFrom('lg')
                    ->visible(fn () => $this->activeTab !== 'installed'),
                TextColumn::make('downloads')
                    ->label(trans('minecraft-manager::strings.columns.downloads'))
                    ->icon(TablerIcon::Download)
                    ->numeric()
                    ->visibleFrom('md')
                    ->visible(fn () => $this->activeTab !== 'installed'),
                TextColumn::make('modified')
                    ->label(trans('minecraft-manager::strings.columns.modified'))
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans())
                    ->visibleFrom('xl')
                    ->visible(fn () => $this->activeTab !== 'installed'),
            ])
            ->recordUrl(fn (array $record) => $record['url'] ?? match (true) {
                !$record['id'] => null,
                CurseForge::owns($record['id']) => 'https://www.curseforge.com/projects/'.substr($record['id'], 3),
                Hangar::owns($record['id']) => null,
                default => 'https://modrinth.com/project/'.$record['id'],
            }, true)
            ->emptyStateIcon(TablerIcon::Packages)
            ->emptyStateHeading(fn () => trans('minecraft-manager::strings.empty.'.match (true) {
                $this->throttled => 'throttled',
                $this->unreachable => 'unreachable',
                $this->activeTab === 'installed' => 'installed',
                $this->game() === null => 'version',
                default => 'results',
            }));
    }

    /** Minecraft version the catalog is limited to. Empty shows all versions, null means the version is not fixed. */
    protected function game(): ?string
    {
        return LoaderProfiles::game($this->server());
    }

    /** @return string|string[]|null */
    protected function loader(): string|array|null
    {
        return LoaderProfiles::catalog($this->server());
    }

    private function entries(string $search, int $page): LengthAwarePaginator
    {
        $this->unreachable = $this->throttled = false;
        if ($this->activeTab === 'installed') {
            $entries = array_filter($this->installed(), fn (array $entry) => $search === ''
                || mb_stripos($entry['title'], $search) !== false);
            uasort($entries, fn ($a, $b) => strcasecmp($a['title'], $b['title']));

            return new LengthAwarePaginator(array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true),
                count($entries), self::PER_PAGE, $page);
        }

        $game = $this->game();
        $result = ['items' => [], 'total' => 0];
        if ($game !== null) {
            try {
                $result = app(['curseforge' => CurseForge::class, 'hangar' => Hangar::class][$this->activeTab] ?? Modrinth::class)->search(mb_substr($search, 0, 70), $game ?: null,
                    $this->loader(), $this->projectType(), $page, self::PER_PAGE);
            } catch (Throwable $e) {
                $this->unreachable = true;
                $this->throttled = $e instanceof Problem && $e->data()['key'] === 'throttled';
            }
        }

        return new LengthAwarePaginator($result['items'], $result['total'], self::PER_PAGE, $page);
    }

    protected function markUnreachable(): void
    {
        $this->unreachable = true;
    }
}
