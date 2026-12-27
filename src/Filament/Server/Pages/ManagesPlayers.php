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
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Carbon;
use MinecraftManager\Players as Roster;
use Throwable;

/** Details and commands for a player in a table. */
trait ManagesPlayers
{
    private ?bool $running = null;

    private function allowed(): bool
    {
        $user = auth()->user();

        return $user->can(SubuserPermission::ControlConsole, $this->server()) && $user->can('minecraft.players', $this->server());
    }

    private function running(): bool
    {
        return $this->running ??= rescue(fn () => app(DaemonServerRepository::class)->setServer($this->server())->getState(3) === ContainerStatus::Running, false, false);
    }

    /** @return array<Action|ActionGroup> */
    private function playerActions(): array
    {
        return [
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
        ];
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

    private function send(string $command): void
    {
        abort_unless($this->allowed() && $this->running(), 403);
        $this->server()->send($command);
        Activity::event('server:console.command')->property('command', $command)->log();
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
