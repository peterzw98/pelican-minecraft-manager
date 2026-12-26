<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\TablerIcon;
use App\Filament\Server\Pages\Startup;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use MinecraftManager\{LoaderProfiles, RuntimeSwitch};

class Software extends ManagerPage
{
    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Versions;

    protected static ?string $slug = 'software';

    protected static ?int $navigationSort = 32;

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

    private function canSwitch(): bool
    {
        return $this->server()->uuid === config('minecraft-manager.loader_server') && $this->writable();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('startup')
                ->label(trans('minecraft-manager::strings.actions.startup'))
                ->icon(TablerIcon::PlayerPlay)
                ->color('gray')
                ->visible(fn () => Startup::canAccess())
                ->url(fn () => Startup::getUrl()),
            Action::make('switch')
                ->label(trans('minecraft-manager::strings.actions.switch'))
                ->icon(TablerIcon::Switch3)
                ->authorize(fn () => $this->canSwitch())
                ->disabled(fn () => $this->busy())
                ->modalDescription(trans('minecraft-manager::strings.software.description'))
                ->modalSubmitActionLabel(trans('minecraft-manager::strings.actions.switch'))
                ->modalWidth('lg')
                ->schema([
                    Select::make('target')
                        ->label(trans('minecraft-manager::strings.software.label'))
                        ->options(fn () => collect(LoaderProfiles::targets())->keys()->mapWithKeys(fn ($kind) => [$kind => ucfirst($kind)])->all())
                        ->default(fn () => LoaderProfiles::kind($this->server()))
                        ->selectablePlaceholder(false)
                        ->live()
                        ->required(),
                    TextInput::make('loader')
                        ->label(trans('minecraft-manager::strings.software.loader'))
                        ->helperText(trans('minecraft-manager::strings.software.loader_helper'))
                        ->placeholder(fn (Get $get) => $get('target') === 'forge' ? '52.1.0' : '0.16.14')
                        ->maxLength(24)
                        ->visible(fn (Get $get) => $get('target') !== 'paper'),
                ])
                ->action(function (Action $action, array $data) {
                    abort_unless($this->canSwitch(), 403);
                    $this->proposal = $this->attempt(fn () => RuntimeSwitch::preview($this->server(), auth()->user(),
                        $data['target'], trim($data['loader'] ?? '') ?: null));
                    if ($this->proposal === null || !$this->submit(true)) {
                        $action->halt();
                    }
                }),
        ];
    }
}
