<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\ContainerStatus;
use App\Enums\ServerResourceType;
use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Filament\Server\Pages\Console;
use App\Filament\Server\Resources\Backups\BackupResource;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\InitiateBackupService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\{ImageColumn, TextColumn};
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use MinecraftManager\Players as Roster;
use MinecraftManager\{LoaderPack, LoaderProfiles, Operations, Paper, Ping, Plan, Properties, Updates, Worlds};
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class Overview extends ManagerPage implements HasTable
{
    use InteractsWithTable;
    use ManagesPlayers;

    private const LINES = 8;

    private const PLAYERS = 12;

    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::Home;

    protected static ?string $slug = 'overview';

    protected static ?int $navigationSort = 0;

    /** The page opens at once and asks the server afterwards. */
    public bool $loaded = false;

    public ?string $command = null;

    /** @var array<string, mixed> Answers of the server, asked for once per request */
    private array $answers = [];

    /** Everyone who may open the server sees the page, each part checks its own permission. */
    public static function canAccess(): bool
    {
        return static::reachable();
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.overview.title');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.overview.title');
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function mount(): void
    {
        $this->server();
    }

    public function load(): void
    {
        $this->server();
        $this->loaded = true;
    }

    private function may(SubuserPermission|string ...$permissions): bool
    {
        foreach ($permissions as $permission) {
            if (!auth()->user()->can($permission, $this->server())) {
                return false;
            }
        }

        return true;
    }

    /** Asks the server once per request. A failed answer is null and never breaks the page. */
    private function ask(string $name, \Closure $question): mixed
    {
        if (!$this->loaded) {
            return null;
        }
        if (!array_key_exists($name, $this->answers)) {
            // One unanswered question is enough, the others would only wait for the same node.
            $this->answers[$name] = $name !== 'state' && $this->state() === null ? null : rescue($question, null, false);
        }

        return $this->answers[$name];
    }

    private function state(): ?ContainerStatus
    {
        return $this->ask('state', fn () => app(DaemonServerRepository::class)->setServer($this->server())->getState(3));
    }

    private function running(): bool
    {
        return $this->state() === ContainerStatus::Running;
    }

    private function files(): DaemonFileRepository
    {
        return app(DaemonFileRepository::class)->setServer($this->server());
    }

    /** @return array<string, string>|null Values from server.properties */
    private function properties(): ?array
    {
        return !$this->may(SubuserPermission::FileRead, SubuserPermission::FileReadContent) ? null : $this->ask('properties', fn () => collect($this->files()->getDirectory('/'))->contains('name', 'server.properties')
            ? Properties::parse($this->files()->getContent('/server.properties', 262144)) : null);
    }

    private function ping(): ?array
    {
        return $this->running() ? $this->ask('ping', fn () => Ping::server($this->server())) : null;
    }

    /** @return string[]|null */
    private function lines(): ?array
    {
        return !$this->may(SubuserPermission::WebsocketConnect) ? null : $this->ask('log', fn () => array_map(
            fn ($line) => trim(preg_replace('/\x1b\[[0-9;?]*[a-zA-Z]|§.|[\x00-\x08\x0b-\x1f]/u', '', (string) $line) ?? ''), Roster::log($this->server())));
    }

    /** Players online, or those who played last if the server is stopped. */
    private function entries(): array
    {
        $known = $this->may(SubuserPermission::FileRead, SubuserPermission::FileReadContent) ? $this->ask('players', fn () => Roster::list($this->server())) ?? [] : [];
        if ($this->running()) {
            $players = [];
            foreach ($this->ping()['players'] ?? [] as $uuid => $name) {
                $players[$uuid] = ['uuid' => $uuid, 'name' => $name, 'online' => true]
                    + ($known[$uuid] ?? ['whitelisted' => false, 'operator' => false, 'banned' => false, 'reason' => null, 'saved' => null]);
            }
            $since = $players && $known ? $this->since(array_column($players, 'name')) : [];
        } else {
            $players = array_filter($known, fn ($player) => $player['saved'] !== null);
            uasort($players, fn ($a, $b) => strtotime($b['saved']) <=> strtotime($a['saved']));
        }
        $players = array_slice($players, 0, self::PLAYERS, true);
        $heads = $players ? rescue(fn () => Roster::heads(array_keys($players)), [], false) : [];

        return array_map(fn (array $player) => $player + [
            'head' => $heads[$player['uuid']] ?? null,
            'states' => [...(isset($player['online']) ? ['online'] : []), ...array_filter(['operator', 'whitelisted', 'banned'], fn ($state) => $player[$state])],
            'time' => match (true) {
                !isset($player['online']) => Carbon::parse($player['saved'])->diffForHumans(),
                isset($since[$player['name']]) => trans('minecraft-manager::strings.overview.since', ['time' => $since[$player['name']]]),
                default => null,
            },
        ], $players);
    }

    /** @return array<string, string> Time of joining by name, taken from the current log */
    private function since(array $names): array
    {
        // The log can be large, so it is not read again for every refresh.
        return Cache::remember('mm:joins:'.$this->server()->uuid.':'.hash('sha256', implode(',', $names)), 60, fn () => rescue(function () use ($names) {
            $text = $this->files()->getContent('/logs/latest.log', 4194304);
            $visits = array_combine($names, array_map(fn ($name) => Roster::sessions([['', $text]], $name)[0] ?? null, $names));

            return array_map(fn ($visit) => $visit['joined'], array_filter($visits, fn ($visit) => $visit && $visit['left'] === null));
        }, [], false));
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn () => $this->entries())
            ->paginated(false)
            ->heading(fn () => match (true) {
                !$this->running() => trans('minecraft-manager::strings.overview.played'),
                $this->ping() === null => trans('minecraft-manager::strings.players.title'),
                default => trans('minecraft-manager::strings.overview.online', ['online' => $this->ping()['online'], 'max' => $this->ping()['max']]),
            })
            ->headerActions([
                $this->link('players', Players::class),
            ])
            ->columns([
                ImageColumn::make('head')->label('')->imageSize(32)->square()->width('1%'),
                TextColumn::make('name')->label(trans('minecraft-manager::strings.columns.title'))->placeholder(trans('minecraft-manager::strings.unknown')),
                TextColumn::make('states')
                    ->label(trans('minecraft-manager::strings.columns.state'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => trans("minecraft-manager::strings.players.states.$state"))
                    ->color(fn (string $state) => ['online' => 'success', 'banned' => 'danger', 'operator' => 'warning'][$state] ?? 'gray')
                    ->visibleFrom('sm'),
                TextColumn::make('time')->label('')->placeholder('')->color('gray')->alignEnd(),
            ])
            ->recordActions($this->playerActions())
            ->emptyStateIcon(TablerIcon::UsersGroup)
            ->emptyStateHeading(fn () => trans('minecraft-manager::strings.'.match (true) {
                !$this->loaded => 'overview.loading',
                $this->state() === null => 'empty.unreachable',
                $this->running() && $this->ping() === null => 'overview.no_ping',
                $this->running() && $this->ping()['online'] > 0 => 'overview.hidden',
                default => 'players.none',
            }));
    }

    /** @param  class-string<ManagerPage>|class-string  $page */
    private function link(string $name, string $page): Action
    {
        return Action::make("open_$name")
            ->label(trans("minecraft-manager::strings.overview.open.$name"))
            ->link()
            ->visible(fn () => $page::canAccess())
            ->url(fn () => $page::getUrl());
    }

    public function content(Schema $schema): Schema
    {
        $text = fn (string $key, array $replace = []) => trans("minecraft-manager::strings.overview.$key", $replace);
        $server = $this->server();

        return $schema->components([
            Section::make()
                ->key('facts')
                // Section::poll() would only refresh this section, not the whole page.
                ->extraAttributes(fn () => ['wire:init' => 'load', 'wire:poll.'.($this->pollingInterval() ?? '15s') => '$refresh'])
                ->columns(['default' => 2, 'lg' => 5])
                ->schema([
                    TextEntry::make('state')->label(trans('server/console.labels.status'))->badge()
                        ->state(fn () => match (true) {
                            !$this->loaded => $text('loading'),
                            $this->state() === null => trans('minecraft-manager::strings.empty.unreachable'),
                            $this->running() => $this->state()->getLabel().', '.$server->formatResource(ServerResourceType::Uptime),
                            default => $this->state()->getLabel(),
                        })
                        ->color(fn () => $this->state()?->getColor() ?? 'gray'),
                    TextEntry::make('address')->label(trans('server/console.labels.address'))->state(fn () => $server->allocation?->display_address)->placeholder('–')->copyable(),
                    TextEntry::make('software')->label(trans('minecraft-manager::strings.software.label'))
                        ->state(fn () => trim(LoaderProfiles::name($server).' '.LoaderProfiles::game($server))),
                    TextEntry::make('world')->label($text('world'))->placeholder('–')
                        ->state(fn () => ($properties = $this->properties()) === null ? null : (($properties['level-name'] ?? '') ?: 'world')),
                    TextEntry::make('backup')->label($text('last_backup'))->placeholder('–')->visible(fn () => $this->may(SubuserPermission::BackupRead))
                        ->state(fn () => $server->backups()->where('is_successful', true)->max('completed_at'))
                        ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans()),
                ]),
            Section::make()->key('operation')->visible(fn () => $this->busy())->schema([$this->statusEntries()]),
            Grid::make(['default' => 1, 'xl' => 5])->schema([
                Group::make([EmbeddedTable::make(), $this->consoleSection()])->columnSpan(['default' => 1, 'xl' => 3]),
                Group::make([$this->usageSection(), $this->addonSection(), $this->settingsSection(), $this->backupSection()])->columnSpan(['default' => 1, 'xl' => 2]),
            ]),
        ]);
    }

    private function consoleSection(): Section
    {
        return Section::make(trans('minecraft-manager::strings.overview.console'))
            ->key('console')
            ->visible(fn () => $this->may(SubuserPermission::WebsocketConnect))
            ->headerActions([$this->link('console', Console::class)])
            ->schema([
                TextEntry::make('eula')->hiddenLabel()->color('warning')->icon(TablerIcon::AlertTriangle)
                    ->visible(fn () => !$this->running() && preg_grep('/agree to the EULA/i', $this->lines() ?? []) !== [])
                    ->state(trans('minecraft-manager::strings.overview.eula')),
                TextEntry::make('lines')->hiddenLabel()->placeholder(fn () => trans('minecraft-manager::strings.overview.'.($this->loaded ? 'no_lines' : 'loading')))
                    ->state(function () {
                        $lines = array_slice(array_filter($this->lines() ?? [], fn ($line) => $line !== ''), -self::LINES);

                        return $lines ? new HtmlString('<div style="font-family: ui-monospace, Consolas, monospace; font-size: 0.8125rem; line-height: 1.5rem; overflow-wrap: anywhere">'
                            .implode('', array_map(fn ($line) => '<div>'.e(mb_substr($line, 0, 500)).'</div>', $lines)).'</div>') : null;
                    }),
                TextInput::make('command')
                    ->label(trans('minecraft-manager::strings.overview.command'))
                    ->hiddenLabel()
                    ->placeholder(trans('minecraft-manager::strings.overview.command'))
                    ->extraInputAttributes(['wire:keydown.enter.prevent' => 'sendCommand'])
                    ->maxLength(1000)
                    ->visible(fn () => $this->running() && $this->may(SubuserPermission::ControlConsole))
                    ->suffixAction(Action::make('send')->label(trans('minecraft-manager::strings.overview.send'))->icon(TablerIcon::Send)->action(fn () => $this->sendCommand())),
            ]);
    }

    public function sendCommand(): void
    {
        abort_unless($this->may(SubuserPermission::ControlConsole) && $this->running(), 403);
        // A line break would start a second command.
        $command = trim(mb_substr(preg_replace('/\p{C}+/u', ' ', (string) $this->command) ?? '', 0, 1000));
        if ($command === '') {
            return;
        }
        try {
            $this->server()->send($command);
            Activity::event('server:console.command')->property('command', $command)->log();
            $this->command = null;
            usleep(300000);
            unset($this->answers['log']);
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));
        }
    }

    private function usageSection(): Section
    {
        $server = $this->server();
        $entry = fn (string $name, ServerResourceType $used, ServerResourceType $limit) => TextEntry::make($name)->label(trans("server/console.labels.$name"))
            ->state(function () use ($server, $used, $limit) {
                if ($this->state() === null) {
                    return '–';
                }
                $most = $limit->getResourceAmount($server);
                $percent = $most > 0 ? min(100, max(0, round($used->getResourceAmount($server) / $most * 100))) : null;

                return new HtmlString('<div style="font-variant-numeric: tabular-nums">'.e($server->formatResource($used, $used->isPercentage() ? 0 : 1).' / '.$server->formatResource($limit, $limit->isPercentage() ? 0 : 1)).'</div>'
                    .($percent === null ? '' : '<div aria-hidden="true" style="height: 0.375rem; margin-top: 0.375rem; border-radius: 0.25rem; overflow: hidden; background: color-mix(in srgb, currentColor 15%, transparent)">'
                        .'<div style="height: 100%; width: '.$percent.'%; background: var('.($percent >= 90 ? '--danger-500' : '--primary-500').')"></div></div>'));
            })
            ->columnSpanFull();

        return Section::make(trans('minecraft-manager::strings.overview.usage'))->key('usage')->schema([
            $entry('cpu', ServerResourceType::CPU, ServerResourceType::CPULimit),
            $entry('memory', ServerResourceType::Memory, ServerResourceType::MemoryLimit),
            $entry('disk', ServerResourceType::Disk, ServerResourceType::DiskLimit),
        ]);
    }

    private function addonSection(): Section
    {
        $folder = LoaderProfiles::folder($this->server());

        return Section::make(trans('minecraft-manager::strings.'.($folder ?? 'plugins')))
            ->key('addons')
            ->visible(fn () => $folder !== null && $this->may(SubuserPermission::FileRead))
            ->headerActions([$this->link('addons', $folder === 'mods' ? Mods::class : Plugins::class)])
            ->schema([
                TextEntry::make('addons')->hiddenLabel()->state(fn () => $this->addons($folder)),
                TextEntry::make('updates')->hiddenLabel()->listWithLineBreaks()->limitList(5)
                    ->visible(fn () => (bool) ($this->updates()['found'] ?? []))
                    ->state(fn () => array_map(fn ($update) => "$update[title]: $update[old] → $update[new]", array_values($this->updates()['found'] ?? []))),
            ]);
    }

    private function addons(string $folder): string
    {
        if (!$this->loaded) {
            return trans('minecraft-manager::strings.overview.loading');
        }
        $root = $this->ask('root', fn () => array_column($this->files()->getDirectory('/'), 'name'));
        $jars = $root === null ? null : (in_array($folder, $root, true) ? $this->ask('jars', fn () => Paper::jars($this->files()->getDirectory("/$folder"))) : []);
        if ($jars === null) {
            return trans('minecraft-manager::strings.empty.unreachable');
        }
        $updates = $this->updates();

        return trans('minecraft-manager::strings.overview.installed', ['count' => count($jars)]).match (true) {
            $updates === null => '',
            $updates['found'] !== [] => ', '.trans_choice('minecraft-manager::strings.overview.updates', count($updates['found']), ['count' => count($updates['found'])]),
            default => ', '.trans('minecraft-manager::strings.overview.current'),
        }.($updates['open'] ?? 0 ? '. '.trans('minecraft-manager::strings.overview.unchecked', ['count' => $updates['open']]) : '');
    }

    /** Only covers what this plugin installed. Own files have no known source. */
    private function updates(): ?array
    {
        $server = $this->server();
        $inventory = Operations::inventory($server->uuid);
        $game = LoaderProfiles::game($server);
        $loader = LoaderProfiles::catalog($server);

        return $inventory && $game && $loader ? $this->ask('updates', fn () => Updates::find($inventory, $game, $loader)) : null;
    }

    private function settingsSection(): Section
    {
        $value = fn (string $key, \Closure $format) => TextEntry::make("setting_$key")->label(trans("minecraft-manager::strings.settings.$key"))->placeholder('–')
            ->state(fn () => isset($this->properties()[$key]) ? $format($this->properties()[$key]) : null);
        $option = fn (string $name) => trans()->has("minecraft-manager::strings.settings.options.$name") ? trans("minecraft-manager::strings.settings.options.$name") : $name;

        return Section::make(trans('minecraft-manager::strings.settings.title'))
            ->key('settings')
            ->visible(fn () => GameSettings::canAccess())
            ->headerActions([$this->link('settings', GameSettings::class)])
            ->columns(['default' => 2, 'sm' => 3])
            ->schema([
                $value('gamemode', $option),
                $value('difficulty', $option),
                $value('white-list', fn (string $value) => trans('minecraft-manager::strings.overview.'.($value === 'true' ? 'on' : 'off'))),
            ]);
    }

    private function backupSection(): Section
    {
        $server = $this->server();
        $used = fn () => $server->backups()->nonFailed()->count();

        return Section::make(trans('server/backup.title'))
            ->key('backups')
            ->visible(fn () => $this->may(SubuserPermission::BackupRead))
            ->headerActions([$this->link('backups', BackupResource::class)])
            ->schema([
                TextEntry::make('slots')->hiddenLabel()
                    ->state(fn () => $server->backup_limit ? trans('minecraft-manager::strings.overview.slots', ['used' => $used(), 'limit' => $server->backup_limit])
                        : trans('minecraft-manager::strings.overview.no_slots'))
                    ->afterContent(Action::make('exclude_backup')
                        ->label(trans('minecraft-manager::strings.overview.backup'))
                        ->icon(TablerIcon::FileZip)
                        ->color('gray')
                        ->button()
                        ->extraAttributes(['style' => 'white-space: nowrap'])
                        ->authorize(fn () => $this->may(SubuserPermission::BackupCreate))
                        ->disabled(fn () => $this->busy() || !$server->backup_limit || $used() >= $server->backup_limit)
                        ->requiresConfirmation()
                        ->action(fn () => $this->backup())),
            ]);
    }

    private function backup(): void
    {
        abort_unless($this->may(SubuserPermission::BackupCreate), 403);
        try {
            $backup = app(InitiateBackupService::class)->handle($this->server());
            Activity::event('server:backup.start')->subject($backup)->property(['name' => $backup->name, 'locked' => false])->log();
            $this->dispatch('refresh-sidebar');
            Notification::make()->title(trans('server/backup.actions.create.notification_success'))->success()->send();
        } catch (HttpException) {
            $this->fail(trans('minecraft-manager::strings.overview.backup_wait'), 'warning');
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));
        }
    }

    protected function getHeaderActions(): array
    {
        $power = fn (string $name, SubuserPermission $permission, string $color, TablerIcon $icon, \Closure $visible) => Action::make("exclude_$name")
            ->label(trans("server/console.power_actions.$name"))
            ->color($color)
            ->icon($icon)
            ->authorize(fn () => $this->may($permission))
            ->visible(fn () => $this->state() !== null && $visible($this->state()))
            ->disabled(fn () => $this->server()->isInConflictState() || ($name !== 'stop' && $name !== 'kill' && $this->busy()))
            ->action(fn () => $this->power($name, $permission));

        return [
            ...$this->recoveryActions(),
            $power('start', SubuserPermission::ControlStart, 'primary', TablerIcon::PlayerPlayFilled, fn (ContainerStatus $state) => $state->isStartable()),
            $power('restart', SubuserPermission::ControlRestart, 'gray', TablerIcon::Reload, fn (ContainerStatus $state) => $state === ContainerStatus::Running),
            $power('stop', SubuserPermission::ControlStop, 'danger', TablerIcon::PlayerStopFilled, fn (ContainerStatus $state) => $state->isStoppable() && !$state->isKillable()),
            $power('kill', SubuserPermission::ControlStop, 'danger', TablerIcon::AlertSquare, fn (ContainerStatus $state) => $state->isKillable())
                ->requiresConfirmation()->modalDescription(trans('server/console.power_actions.kill_tooltip')),
        ];
    }

    private function power(string $name, SubuserPermission $permission): void
    {
        abort_unless($this->may($permission) && !$this->server()->isInConflictState(), 403);
        try {
            app(DaemonServerRepository::class)->setServer($this->server())->power($name)->throw();
            // The panel would show the old state for some seconds.
            Cache::forget('servers.'.$this->server()->uuid.'.status');
            // The server needs a moment before it reports the new state.
            usleep(700000);
            $this->answers = [];
            Notification::make()->title(trans("minecraft-manager::strings.overview.sent.$name"))->success()->send();
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));
        }
    }
}
