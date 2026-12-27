<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use MinecraftManager\{Operations, Properties, Worlds};
use Throwable;

/** Common values of server.properties and an overview of the worlds. Network and remote access settings stay with the panel. */
class GameSettings extends ManagerPage
{
    private const TOGGLES = ['white-list', 'enforce-whitelist', 'pvp', 'force-gamemode', 'allow-flight', 'allow-nether', 'spawn-monsters', 'enable-command-block'];

    private const NUMBERS = ['max-players' => [1, 1000], 'view-distance' => [2, 32], 'simulation-distance' => [2, 32],
        'spawn-protection' => [0, 1000], 'player-idle-timeout' => [0, 1440]];

    private const CHOICES = ['difficulty' => ['peaceful', 'easy', 'normal', 'hard'], 'gamemode' => ['survival', 'creative', 'adventure', 'spectator']];

    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::AdjustmentsHorizontal;

    protected static ?string $slug = 'game-settings';

    protected static ?int $navigationSort = 33;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** @var string[] Settings that exist in the file. They depend on the Minecraft version. */
    #[Locked]
    public array $known = [];

    #[Locked]
    public ?string $revision = null;

    #[Locked]
    public bool $unreachable = false;

    #[Locked]
    public array $worlds = [];

    /** Folder of the world the server loads. */
    #[Locked]
    public ?string $active = null;

    private bool $tried = false;

    /** Last change the list of worlds already contains. */
    #[Locked]
    public ?string $seen = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && auth()->user()->can(SubuserPermission::FileReadContent, \Filament\Facades\Filament::getTenant());
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.settings.title');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.settings.title');
    }

    public function getSubheading(): ?string
    {
        return $this->editable() ? null : trans('minecraft-manager::strings.read_only.permission');
    }

    private function editable(): bool
    {
        $user = auth()->user();

        return $user->can(SubuserPermission::FileUpdate, $this->server()) && $user->can('minecraft.settings', $this->server());
    }

    private function read(): ?string
    {
        $fs = app(DaemonFileRepository::class)->setServer($this->server());

        return collect($fs->getDirectory('/'))->contains('name', 'server.properties') ? $fs->getContent('/server.properties', 262144) : null;
    }

    public function mount(): void
    {
        $this->server();
        $this->load();
        $this->tried = true;
    }

    /** Fetches the settings once the node answers again. The form cannot be filled while the page is being built. */
    public function rendering(): void
    {
        if ($this->unreachable && $this->known === [] && !$this->tried) {
            $this->load();
        }
    }

    private function refreshWorlds(): void
    {
        $current = $this->operation() ? $this->operation()->id.$this->operation()->state : '';
        if ($this->seen !== $current) {
            $this->seen = $current;
            $fs = app(DaemonFileRepository::class)->setServer($this->server());
            try {
                $this->worlds = Worlds::list($this->server());
                $this->active = Worlds::active($fs, array_column($fs->getDirectory('/'), 'name'));
                $this->unreachable = $this->unreachable && $this->known === [];
            } catch (Throwable $e) {
                report($e);
                $this->unreachable = true;
                $this->seen = null;
            }
        }
    }

    /** Tries again by itself, otherwise the old list would stay after a change. */
    protected function pollingInterval(): ?string
    {
        return $this->unreachable ? '15s' : parent::pollingInterval();
    }

    private function changeable(): bool
    {
        return $this->writable() && $this->editable();
    }

    /** @param  \Closure(array): array  $plan  Builds the plan from the form */
    private function worldAction(string $name, array $fields, \Closure $plan): Action
    {
        return Action::make($name)
            ->label(trans("minecraft-manager::strings.worlds.$name"))
            ->tooltip(trans("minecraft-manager::strings.worlds.$name"))
            ->authorize(fn () => $this->changeable())
            ->disabled(fn () => $this->busy())
            ->modalWidth('lg')
            ->modalSubmitActionLabel(trans("minecraft-manager::strings.worlds.$name"))
            ->schema([...$fields, ...($name === 'delete' ? [] : [Toggle::make('backup')->label(trans('minecraft-manager::strings.modals.backup'))->default(true)])])
            ->action(function (Action $action, array $data) use ($plan) {
                $this->propose($this->attempt(fn () => $plan($data)));
                if ($this->proposal === null || !$this->submit((bool) ($data['backup'] ?? true))) {
                    $action->halt();
                }
            });
    }

    /** @return Action[] */
    private function worldActions(string $folder): array
    {
        $text = fn (string $key, array $replace = []) => trans("minecraft-manager::strings.worlds.$key", $replace);
        $plan = fn (string $do, string $to = '') => Worlds::preview($this->server(), auth()->user(), $do, $folder, $to);

        return [
            $this->worldAction('activate', [], fn () => $plan('activate'))->icon(TablerIcon::Check)->color('gray')->visible($folder !== $this->active)
                ->modalHeading("$folder: ".$text('activate')),
            $this->worldAction('rename', [TextInput::make('to')->label($text('new_name'))->default($folder)->maxLength(60)->required()],
                fn (array $data) => $plan('rename', $data['to']))->icon(TablerIcon::Pencil)->color('gray')->modalHeading("$folder: ".$text('rename')),
            $this->worldAction('delete', [TextInput::make('confirm')->label($text('confirm', ['name' => $folder]))->required()->in([$folder])],
                fn () => $plan('delete'))->icon(TablerIcon::Trash)->color('danger')->modalHeading("$folder: ".$text('delete'))->modalDescription($text('delete_info')),
        ];
    }

    /** The world is changed by its own actions and must not make the values in the form outdated. */
    private static function revision(string $text): string
    {
        return hash('sha256', serialize(array_diff_key(Properties::parse($text), ['level-name' => true])));
    }

    private function load(): void
    {
        try {
            $text = $this->read();
            $this->unreachable = false;
        } catch (Throwable $e) {
            report($e);
            $text = null;
            $this->unreachable = true;
        }
        $values = $text === null ? [] : Properties::parse($text);
        $this->revision = $text === null ? null : self::revision($text);
        $this->known = array_values(array_intersect(['motd', ...array_keys(self::CHOICES), ...array_keys(self::NUMBERS), ...self::TOGGLES], array_keys($values)));
        $state = [];
        foreach ($this->known as $key) {
            $state[$key] = in_array($key, self::TOGGLES, true) ? $values[$key] === 'true' : $values[$key];
        }
        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        $label = fn (string $key) => trans("minecraft-manager::strings.settings.$key");
        $fields = [TextInput::make('motd')->maxLength(250)->columnSpanFull()];
        foreach (self::CHOICES as $key => $options) {
            $fields[] = Select::make($key)->selectablePlaceholder(false)->required()
                ->options(collect($options)->mapWithKeys(fn ($option) => [$option => trans("minecraft-manager::strings.settings.options.$option")])->all());
        }
        foreach (self::NUMBERS as $key => [$min, $max]) {
            $fields[] = TextInput::make($key)->integer()->minValue($min)->maxValue($max)->required();
        }
        foreach (self::TOGGLES as $key) {
            $fields[] = Toggle::make($key)->inline(false);
        }

        return $schema
            ->statePath('data')
            ->disabled(fn () => !$this->editable())
            ->components([
                Section::make(trans('minecraft-manager::strings.settings.general'))
                    ->description(trans('minecraft-manager::strings.settings.restart'))
                    ->visible(fn () => $this->known !== [])
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                    ->schema(array_map(fn (Component $field) => $field->label($label($field->getName()))
                        ->visible(fn () => in_array($field->getName(), $this->known, true)), $fields)),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        $this->refreshWorlds();
        $folders = array_column($this->worlds, 'folder');
        $worlds = array_map(fn (array $world) => Section::make($world['folder'])
            ->key('world-'.md5($world['folder']))
            ->icon(TablerIcon::World)
            ->description($world['folder'] === $this->active ? trans('minecraft-manager::strings.worlds.active') : null)
            // Nether and End of a Paper world follow the world they belong to.
            ->headerActions(in_array(preg_replace('/_(?:nether|the_end)\z/', '', $world['folder']), array_diff($folders, [$world['folder']]), true)
                ? [] : $this->worldActions($world['folder']))
            ->columns(['default' => 2, 'lg' => 4])
            ->schema(array_map(fn (string $key) => TextEntry::make("$world[folder].$key")
                ->label(trans("minecraft-manager::strings.worlds.$key"))
                ->placeholder(trans('minecraft-manager::strings.unknown'))
                ->copyable($key === 'seed')
                ->state(match ($key) {
                    'played' => $world['played'] ? Carbon::createFromTimestamp($world['played'])->diffForHumans() : null,
                    'difficulty' => ($name = self::CHOICES['difficulty'][$world['difficulty'] ?? -1] ?? null)
                        ? trans("minecraft-manager::strings.settings.options.$name").($world['hardcore'] ? ', Hardcore' : '') : null,
                    default => $world[$key],
                }), ['version', 'played', 'difficulty', 'seed'])), $this->worlds);

        return $schema->components([
            Section::make()->poll(fn () => $this->pollingInterval())->visible(fn () => $this->operation() !== null)->schema([$this->statusEntries()]),
            TextEntry::make('missing')
                ->hiddenLabel()
                ->state(fn () => trans('minecraft-manager::strings.'.($this->unreachable ? 'notifications.unavailable' : 'settings.missing')))
                ->visible(fn () => $this->known === [] || $this->unreachable),
            EmbeddedSchema::make('form'),
            Section::make(trans('minecraft-manager::strings.worlds.title'))
                ->key('worlds')
                ->headerActions([$this->importAction()])
                ->schema($worlds ? [Grid::make(1)->schema($worlds)] : [TextEntry::make('none')->hiddenLabel()->state(trans('minecraft-manager::strings.'.($this->unreachable ? 'notifications.unavailable' : 'worlds.none')))]),
        ]);
    }

    private function importAction(): Action
    {
        $text = fn (string $key) => trans("minecraft-manager::strings.worlds.$key");

        return $this->worldAction('import', [
            Select::make('archive')->label($text('archive'))->required()
                ->placeholder(fn (Select $component) => $component->getOptions() ? null : $text('no_archive'))
                ->options(fn () => rescue(function () {
                    $names = array_keys(Worlds::archives(app(DaemonFileRepository::class)->setServer($this->server())->getDirectory('/')));

                    return array_combine($names, $names);
                }, [])),
            TextInput::make('to')->label($text('new_name'))->maxLength(60)->required(),
        ], fn (array $data) => Worlds::preview($this->server(), auth()->user(), 'import', $data['archive'], $data['to']))
            ->icon(TablerIcon::FileUpload)->color('gray')->modalDescription($text('import_info'));
    }

    protected function getHeaderActions(): array
    {
        return [
            ...$this->recoveryActions(),
            Action::make('save')
                ->label(trans('minecraft-manager::strings.actions.save'))
                ->icon(TablerIcon::DeviceFloppy)
                ->keyBindings(['mod+s'])
                ->disabled(fn () => $this->busy())
                ->authorize(fn () => $this->editable())
                ->visible(fn () => $this->known !== [])
                ->action(fn () => $this->save()),
        ];
    }

    private function save(): void
    {
        abort_unless($this->editable(), 403);
        $values = array_intersect_key($this->form->getState(), array_flip($this->known));
        try {
            if (Operations::locked($this->server()->uuid)) {
                $this->fail(trans('minecraft-manager::errors.busy'), 'warning');

                return;
            }
            $text = $this->read();
            if ($text === null || self::revision($text) !== $this->revision) {
                $this->load();
                $this->fail(trans('minecraft-manager::strings.settings.changed'), 'warning');

                return;
            }
            app(DaemonFileRepository::class)->setServer($this->server())->putContent('/server.properties',
                Properties::replace($text, array_map(fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, $values)))->throw();
            $this->load();
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));

            return;
        }
        Notification::make()->title(trans('minecraft-manager::strings.settings.saved'))->body(trans('minecraft-manager::strings.settings.restart'))->success()->send();
    }
}
