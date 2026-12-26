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
    public array $worlds = [];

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
        $this->worlds = rescue(fn () => Worlds::list($this->server()), []);
    }

    private function load(): void
    {
        $text = rescue(fn () => $this->read());
        $values = $text === null ? [] : Properties::parse($text);
        $this->revision = $text === null ? null : hash('sha256', $text);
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
        $worlds = array_map(fn (array $world) => Section::make($world['folder'])
            ->icon(TablerIcon::World)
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
            TextEntry::make('missing')
                ->hiddenLabel()
                ->state(trans('minecraft-manager::strings.settings.missing'))
                ->visible(fn () => $this->known === []),
            EmbeddedSchema::make('form'),
            Section::make(trans('minecraft-manager::strings.worlds.title'))
                ->schema($worlds ? [Grid::make(1)->schema($worlds)] : [TextEntry::make('none')->hiddenLabel()->state(trans('minecraft-manager::strings.worlds.none'))]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label(trans('minecraft-manager::strings.actions.save'))
                ->icon(TablerIcon::DeviceFloppy)
                ->keyBindings(['mod+s'])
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
            $text = Operations::locked($this->server()->uuid) ? null : $this->read();
            if ($text === null || hash('sha256', $text) !== $this->revision) {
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
