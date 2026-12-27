<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\ContainerStatus;
use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Facades\Activity;
use App\Repositories\Daemon\DaemonServerRepository;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\{ImageColumn, TextColumn};
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use MinecraftManager\Players as Roster;
use Throwable;

class Players extends ManagerPage implements HasTable
{
    use HasTabs;
    use InteractsWithTable;

    private const PER_PAGE = 25;

    protected static string|\BackedEnum|null $navigationIcon = TablerIcon::UsersGroup;

    protected static ?string $slug = 'players';

    protected static ?int $navigationSort = 34;

    /** @var array{names: string[], at: int}|null Answer of the server to the last request */
    #[Locked]
    public ?array $online = null;

    private ?bool $running = null;

    private bool $unreachable = false;

    public static function canAccess(): bool
    {
        return parent::canAccess() && auth()->user()->can(SubuserPermission::FileReadContent, Filament::getTenant());
    }

    public static function getNavigationLabel(): string
    {
        return trans('minecraft-manager::strings.players.title');
    }

    public function getTitle(): string
    {
        return trans('minecraft-manager::strings.players.title');
    }

    public function getSubheading(): ?string
    {
        return match (true) {
            !$this->allowed() => trans('minecraft-manager::strings.read_only.permission'),
            !$this->running() => trans('minecraft-manager::strings.players.stopped'),
            default => null,
        };
    }

    public function mount(): void
    {
        $this->server();
        $this->loadDefaultActiveTab();
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return collect(['all', 'whitelisted', 'operator', 'banned'])
            ->mapWithKeys(fn ($tab) => [$tab => Tab::make(trans("minecraft-manager::strings.players.tabs.$tab"))])->all();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getTabsContentComponent(), EmbeddedTable::make()]);
    }

    private function allowed(): bool
    {
        $user = auth()->user();

        return $user->can(SubuserPermission::ControlConsole, $this->server()) && $user->can('minecraft.players', $this->server());
    }

    private function running(): bool
    {
        return $this->running ??= rescue(fn () => app(DaemonServerRepository::class)->setServer($this->server())->getState(3) === ContainerStatus::Running, false, false);
    }

    private function entries(?string $search, int $page): LengthAwarePaginator
    {
        try {
            $players = Roster::list($this->server());
        } catch (Throwable) {
            $players = [];
            $this->unreachable = true;
        }
        $search = trim((string) $search);
        $players = array_filter($players, fn (array $player) => ($this->activeTab === 'all' || $player[$this->activeTab] ?? false)
            && ($search === '' || mb_stripos($player['name'].' '.$player['uuid'], $search) !== false));
        uasort($players, fn ($a, $b) => [$a['name'] === null, mb_strtolower($a['name'] ?? $a['uuid'])] <=> [$b['name'] === null, mb_strtolower($b['name'] ?? $b['uuid'])]);
        $players = array_map(fn (array $player) => $player + ['states' => [
            ...($this->online && in_array($player['name'], $this->online['names'], true) ? ['online'] : []),
            ...array_filter(['operator', 'whitelisted', 'banned'], fn ($state) => $player[$state]),
        ]], $players);

        $shown = array_slice($players, ($page - 1) * self::PER_PAGE, self::PER_PAGE, true);
        $heads = rescue(fn () => Roster::heads(array_column($shown, 'uuid')), []);

        return new LengthAwarePaginator(array_map(fn (array $player) => $player + ['head' => $heads[$player['uuid']] ?? null], $shown),
            count($players), self::PER_PAGE, $page);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, int $page) => $this->entries($search, $page))
            ->paginated([self::PER_PAGE])
            ->columns([
                ImageColumn::make('head')->label('')->imageSize(32)->square(),
                TextColumn::make('name')
                    ->label(trans('minecraft-manager::strings.columns.title'))
                    ->searchable()
                    ->placeholder(trans('minecraft-manager::strings.unknown'))
                    ->description(fn (array $record) => $record['reason'] ?? null),
                TextColumn::make('states')
                    ->label(trans('minecraft-manager::strings.columns.state'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => trans("minecraft-manager::strings.players.states.$state"))
                    ->color(fn (string $state) => ['online' => 'success', 'banned' => 'danger', 'operator' => 'warning'][$state] ?? 'gray'),
                TextColumn::make('saved')
                    ->label(trans('minecraft-manager::strings.players.saved'))
                    ->placeholder('–')
                    ->formatStateUsing(fn (string $state) => Carbon::parse($state)->diffForHumans())
                    ->visibleFrom('md'),
                TextColumn::make('uuid')->label('UUID')->copyable()->color('gray')->visibleFrom('xl'),
            ])
            ->recordActions([
                $this->detailsAction(),
                ActionGroup::make([
                    $this->commandAction('whitelist_add', fn (array $record) => !$record['whitelisted']),
                    $this->commandAction('whitelist_remove', fn (array $record) => $record['whitelisted']),
                    $this->commandAction('op', fn (array $record) => !$record['operator'], 'warning'),
                    $this->commandAction('deop', fn (array $record) => $record['operator']),
                    $this->commandAction('kick', fn (array $record) => in_array('online', $record['states'], true), 'danger', reason: true),
                    $this->commandAction('ban', fn (array $record) => !$record['banned'], 'danger', reason: true),
                    $this->commandAction('pardon', fn (array $record) => $record['banned']),
                ])->visible(fn () => $this->allowed() && $this->running()),
            ])
            ->emptyStateIcon(TablerIcon::UsersGroup)
            ->emptyStateHeading(fn () => trans('minecraft-manager::strings.'.($this->unreachable ? 'empty.unreachable' : 'players.none')));
    }

    private function detailsAction(): Action
    {
        $text = fn (string $key) => trans("minecraft-manager::strings.players.$key");

        return Action::make('details')
            ->label($text('details'))
            ->tooltip($text('details'))
            ->iconButton()
            ->icon(TablerIcon::Backpack)
            ->visible(fn (array $record) => $record['saved'] !== null)
            ->modalHeading(fn (array $record) => $record['name'] ?? $record['uuid'])
            ->modalDescription(fn (array $record) => trans('minecraft-manager::strings.players.as_of', ['time' => Carbon::parse($record['saved'])->diffForHumans()]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel($text('close'))
            ->schema(function (array $record) use ($text) {
                try {
                    $details = Roster::details($this->server(), $record['uuid']);
                } catch (DomainException $e) {
                    return [TextEntry::make('error')->hiddenLabel()->state($e->getMessage())];
                }
                $entries = [];
                foreach (['health' => fn ($value) => round($value / 2, 1).' / 10', 'food' => fn ($value) => ($value / 2).' / 10', 'level' => strval(...),
                    'mode' => fn ($value) => trans('minecraft-manager::strings.settings.options.'.(['survival', 'creative', 'adventure', 'spectator'][$value] ?? 'survival'))] as $key => $format) {
                    $entries[] = TextEntry::make($key)->label($text($key))->placeholder('–')->state($details[$key] === null ? null : $format($details[$key]));
                }
                $sections = [Grid::make(['default' => 2, 'sm' => 4])->schema($entries),
                    TextEntry::make('position')->label($text('position'))->placeholder('–')
                        ->state($details['position'] ? implode(' / ', $details['position']).' ('.$details['dimension'].')' : null)];
                foreach ($details['items'] as $group => $items) {
                    $sections[] = TextEntry::make("items_$group")->label($text("items.$group"))->badge()->color('gray')
                        ->state(array_map(fn (array $item) => $item['count'].'× '.str_replace('minecraft:', '', $item['id']), $items));
                }

                $visits = $record['name'] === null ? [] : rescue(fn () => Roster::visits($this->server(), $record['name']), []);
                $sections[] = TextEntry::make('visits')->label($text('visits'))->placeholder($text('no_visits'))->listWithLineBreaks()
                    ->state(array_map(fn (array $visit) => $visit['date'].'  '.$visit['joined'].' – '.($visit['left'] ?? '?'), $visits));

                return $sections;
            });
    }

    private function commandAction(string $name, Closure $visible, string $color = 'gray', bool $reason = false): Action
    {
        // Pelican turns actions into icon buttons without a label unless their name starts with "exclude_".
        return Action::make("exclude_$name")
            ->label(trans("minecraft-manager::strings.players.actions.$name"))
            ->icon(['whitelist_add' => TablerIcon::UserPlus, 'whitelist_remove' => TablerIcon::UserMinus, 'op' => TablerIcon::ShieldPlus, 'deop' => TablerIcon::ShieldMinus,
                'kick' => TablerIcon::DoorExit, 'ban' => TablerIcon::Ban, 'pardon' => TablerIcon::LockOpen][$name])
            ->color($color)
            ->visible(fn (array $record) => $record['name'] !== null && $visible($record))
            ->authorize(fn () => $this->allowed())
            ->disabled(fn () => !$this->running())
            ->requiresConfirmation()
            ->modalHeading(fn (array $record) => $record['name'].': '.trans("minecraft-manager::strings.players.actions.$name"))
            ->schema($reason ? [TextInput::make('reason')->label(trans('minecraft-manager::strings.players.reason'))->maxLength(100)] : [])
            ->action(fn (array $record, array $data) => $this->run($name, $record['name'], $data['reason'] ?? null));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('online')
                ->label(trans('minecraft-manager::strings.players.actions.online'))
                ->icon(TablerIcon::Refresh)
                ->color('gray')
                ->authorize(fn () => $this->allowed())
                ->disabled(fn () => !$this->running())
                ->action(fn () => $this->askOnline()),
            Action::make('add')
                ->label(trans('minecraft-manager::strings.players.actions.whitelist_add'))
                ->icon(TablerIcon::UserPlus)
                ->authorize(fn () => $this->allowed())
                ->disabled(fn () => !$this->running())
                ->schema([TextInput::make('name')->label(trans('minecraft-manager::strings.columns.title'))->required()->regex('/\A[A-Za-z0-9_]{3,16}\z/')])
                ->action(fn (array $data) => $this->run('whitelist_add', $data['name'])),
        ];
    }

    private function send(string $command): void
    {
        abort_unless($this->allowed() && $this->running(), 403);
        $this->server()->send($command);
        Activity::event('server:console.command')->property('command', $command)->log();
    }

    private function askOnline(): void
    {
        try {
            $before = Roster::log($this->server());
            $this->send('list');
            for ($i = 0; $i < 8; $i++) {
                usleep(300000);
                $lines = Roster::log($this->server());
                // Only an answer written after the question counts.
                $new = $lines === $before ? [] : array_slice($lines, ($at = array_search(end($before), $lines, true)) === false ? 0 : $at + 1);
                if (($names = Roster::online($new)) !== null) {
                    $this->online = ['names' => $names, 'at' => time()];
                    Notification::make()->title(trans('minecraft-manager::strings.players.online', ['count' => count($names)]))
                        ->body(implode(', ', $names))->success()->send();

                    return;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        $this->fail(trans('minecraft-manager::strings.players.no_answer'), 'warning');
    }

    /** Sends the command and reports success only if the files of the server confirm it. */
    private function run(string $action, string $name, ?string $reason = null): void
    {
        try {
            $this->send(Roster::command($action, $name, $reason));
            [$field, $value] = ['whitelist_add' => ['whitelisted', true], 'whitelist_remove' => ['whitelisted', false], 'op' => ['operator', true],
                'deop' => ['operator', false], 'ban' => ['banned', true], 'pardon' => ['banned', false]][$action] ?? [null, null];
            for ($i = 0; $field && $i < 8; $i++) {
                usleep(400000);
                $player = collect(Roster::list($this->server()))->first(fn ($player) => strcasecmp($player['name'] ?? '', $name) === 0);
                if (($player[$field] ?? false) === $value) {
                    Notification::make()->title(trans('minecraft-manager::strings.players.confirmed', ['name' => $name]))->success()->send();

                    return;
                }
            }
            Notification::make()->title(trans('minecraft-manager::strings.players.sent'))
                ->body($field ? trans('minecraft-manager::strings.players.unconfirmed') : null)->status($field ? 'warning' : 'success')->send();
        } catch (DomainException $e) {
            $this->fail($e->getMessage(), 'warning');
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));
        }
    }
}
