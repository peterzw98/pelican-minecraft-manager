<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\TablerIcon;
use App\Filament\Server\Pages\Startup;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use MinecraftManager\{LoaderProfiles, Operations, RuntimeSwitch, Versions};

class Software extends ManagerPage
{
    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Versions;

    protected static ?string $slug = 'software';

    protected static ?int $navigationSort = 32;

    public static function canAccess(): bool
    {
        return parent::canAccess() && LoaderProfiles::kind(Filament::getTenant()) !== 'misc';
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.software.title');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.software.title');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->poll(fn () => $this->pollingInterval())
                ->schema([
                    $this->statusEntries(),
                    TextEntry::make('image')
                        ->label(trans('server/startup.docker_image'))
                        ->state(fn () => $this->server()->image)
                        ->copyable(),
                ]),
        ]);
    }

    protected function writable(): bool
    {
        return Operations::permitted($this->server(), auth()->user(), software: true);
    }

    public function getSubheading(): ?string
    {
        return LoaderProfiles::switchable(LoaderProfiles::kind($this->server())) ? parent::getSubheading() : trans('minecraft-manager::errors.software_spigot');
    }

    /** @return array<string, string> */
    private function versions(string $list, ?string ...$of): array
    {
        if (in_array(null, $of, true) || !isset(LoaderProfiles::targets()[$of[0]])) {
            return [];
        }
        $versions = rescue(fn () => Versions::$list(...$of), []);

        return array_combine($versions, $versions);
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->recoveryActions(),
            Action::make('startup')
                ->label(trans('minecraft-manager::strings.actions.startup'))
                ->icon(TablerIcon::PlayerPlay)
                ->color('gray')
                ->visible(fn () => Startup::canAccess())
                ->url(fn () => Startup::getUrl()),
            Action::make('switch')
                ->label(trans('minecraft-manager::strings.actions.switch'))
                ->icon(TablerIcon::Switch3)
                ->visible(fn () => LoaderProfiles::switchable(LoaderProfiles::kind($this->server())))
                ->authorize(fn () => $this->writable())
                ->disabled(fn () => $this->busy())
                ->modalDescription(trans('minecraft-manager::strings.software.description'))
                ->modalSubmitActionLabel(trans('minecraft-manager::strings.actions.review'))
                ->modalWidth('lg')
                ->fillForm(fn () => ['kind' => LoaderProfiles::kind($this->server()), 'game' => LoaderProfiles::game($this->server()),
                    'build' => LoaderProfiles::version($this->server()) ?: null])
                ->schema([
                    Select::make('kind')
                        ->label(trans('minecraft-manager::strings.software.label'))
                        ->options(fn () => LoaderProfiles::targets())
                        ->selectablePlaceholder(false)
                        ->live()
                        ->afterStateUpdated(function (Set $set) {
                            $set('game', null);
                            $set('build', null);
                        })
                        ->required(),
                    Select::make('game')
                        ->label(trans('minecraft-manager::strings.minecraft_version'))
                        ->options(fn (Get $get) => $this->versions('games', $get('kind')))
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set, ?string $state) => $set('build', array_key_first($this->versions('builds', $get('kind'), $state))))
                        ->required(),
                    Select::make('build')
                        ->label(fn (Get $get) => trans('minecraft-manager::strings.software.'.(in_array($get('kind'), ['paper', 'purpur'], true) ? 'build' : 'loader')))
                        ->options(fn (Get $get) => $this->versions('builds', $get('kind'), $get('game')))
                        ->searchable()
                        ->helperText(fn (Get $get) => $get('game') && !$this->versions('builds', $get('kind'), $get('game'))
                            ? trans('minecraft-manager::strings.software.no_build') : null)
                        ->visible(fn (Get $get) => (bool) (LoaderProfiles::KINDS[$get('kind')]['build'] ?? null))
                        ->required(),
                ])
                ->action(function (Action $action, array $data) {
                    $this->propose($this->attempt(fn () => RuntimeSwitch::preview($this->server(), auth()->user(),
                        $data['kind'], (string) $data['game'], (string) ($data['build'] ?? ''))));
                    if ($this->proposal === null) {
                        $action->halt();
                    }
                    $this->replaceMountedAction('confirm');
                }),
        ];
    }

    public function confirmAction(): Action
    {
        return Action::make('confirm')
            ->authorize(fn () => $this->writable())
            ->modalHeading(trans('minecraft-manager::strings.actions.switch'))
            ->modalDescription(trans('minecraft-manager::strings.software.own_files'))
            ->modalSubmitActionLabel(trans('minecraft-manager::strings.actions.install'))
            ->modalWidth('lg')
            ->fillForm(['backup' => true])
            ->schema($this->review())
            ->action(function (Action $action) {
                if (!$this->submit(true)) {
                    $action->halt();
                }
            });
    }
}
