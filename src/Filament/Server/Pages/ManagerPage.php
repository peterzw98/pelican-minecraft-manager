<?php

namespace MinecraftManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Enums\TablerIcon;
use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use MinecraftManager\{ApplyPlan, LoaderProfiles, Operations};
use Throwable;

abstract class ManagerPage extends Page
{
    use BlockAccessInConflict {
        canAccess as private accessibleOutsideConflict;
    }

    /** The reviewed change. Locked, because the submitted plan contains download URLs and hashes. */
    #[Locked]
    public ?array $proposal = null;

    private false|null|object $operation = false;

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();
        $user = auth()->user();

        return $server instanceof Server && $user && $user->canAccessTenant($server)
            && LoaderProfiles::kind($server) !== null
            && $user->can(SubuserPermission::FileRead, $server)
            && static::accessibleOutsideConflict();
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        return match (true) {
            $this->writable() => null,
            $this->server()->owner_id !== auth()->id() => trans('minecraft-manager::strings.read_only.owner'),
            default => trans('minecraft-manager::strings.read_only.setup'),
        };
    }

    protected function server(): Server
    {
        abort_unless(static::canAccess(), 403);

        return Filament::getTenant();
    }

    protected function writable(): bool
    {
        return Operations::permitted($this->server(), auth()->user());
    }

    /** Latest change of this server, loaded once per request. */
    protected function operation(): ?object
    {
        if ($this->operation === false) {
            $this->operation = $this->writable()
                ? DB::table('mm_operations')->where('server', $this->server()->uuid)->latest('id')->first() : null;
        }

        return $this->operation;
    }

    protected function busy(): bool
    {
        return (bool) $this->operation()?->active;
    }

    protected function pollingInterval(): ?string
    {
        return $this->busy() && $this->operation()->state !== 'blocked' ? '5s' : null;
    }

    protected function operationType(): string
    {
        return json_decode($this->operation()?->plan ?? '{}', true)['action'] ?? '';
    }

    protected function statusEntries(): Grid
    {
        return Grid::make(3)->schema([
            TextEntry::make('software')
                ->label(trans('minecraft-manager::strings.software.label'))
                ->state(fn () => trim(ucfirst(LoaderProfiles::kind($this->server())).' '.LoaderProfiles::version($this->server())))
                ->badge(),
            TextEntry::make('minecraft_version')
                ->label(trans('minecraft-manager::strings.minecraft_version'))
                ->state(fn () => Operations::game($this->server()) ?? trans('minecraft-manager::strings.unknown'))
                ->badge(),
            TextEntry::make('operation')
                ->label(trans('minecraft-manager::strings.last_change'))
                ->visible(fn () => $this->operation() !== null)
                ->state(fn () => $this->operationLabel())
                ->color(fn () => match (true) {
                    $this->operation()->state === 'done' => 'success',
                    $this->operation()->state === 'reverted' => 'gray',
                    $this->operation()->state === 'blocked', !$this->operation()->active => 'danger',
                    default => 'warning',
                })
                ->badge(),
        ]);
    }

    private function operationLabel(): string
    {
        $state = $this->operation()->state;
        if ($state === 'writing' && $this->operationType() === 'software') {
            $state = 'installing';
        }
        $key = "minecraft-manager::strings.states.$state";

        return trans()->has($key) ? trans($key) : trans('minecraft-manager::strings.states.failed');
    }

    /** After a manual repair, accept only a file state that matches one side of the interrupted change. */
    protected function reconcileAction(): Action
    {
        return Action::make('reconcile')
            ->label(trans('minecraft-manager::strings.actions.reconcile'))
            ->icon(TablerIcon::Refresh)
            ->color('warning')
            ->visible(fn () => $this->operation()?->state === 'blocked'
                && !in_array($this->operationType(), ['software', 'loader-pack'], true))
            ->action(function () {
                abort_unless($this->writable(), 403);
                try {
                    (new ApplyPlan($this->operation()->id))->reconcile($this->server(), auth()->user());
                    $this->operation = false;
                    Notification::make()->title(trans('minecraft-manager::strings.notifications.reconciled'))->success()->send();
                } catch (Throwable) {
                    $this->fail(trans('minecraft-manager::strings.notifications.reconcile_failed'));
                }
            });
    }

    /**
     * Opens a dialog with the exact changes and queues them once confirmed.
     *
     * @param  Closure(array): array  $plan  Builds the plan for the selected record.
     */
    protected function changeAction(string $name, Closure $plan): Action
    {
        return Action::make($name)
            ->label(trans("minecraft-manager::strings.actions.$name"))
            ->tooltip(trans("minecraft-manager::strings.actions.$name"))
            ->iconButton()
            ->disabled(fn () => $this->busy())
            ->authorize(fn () => $this->writable())
            ->modalHeading(fn (array $record) => trans("minecraft-manager::strings.modals.$name", ['name' => $record['title']]))
            ->modalSubmitActionLabel(trans("minecraft-manager::strings.actions.$name"))
            ->modalWidth('lg')
            ->schema([
                TextEntry::make('changes')
                    ->label(trans('minecraft-manager::strings.modals.changes'))
                    ->state(fn () => $this->changes())
                    ->listWithLineBreaks(),
                Toggle::make('backup')
                    ->label(trans('minecraft-manager::strings.modals.backup'))
                    ->helperText(fn () => $this->backupRequired() ? trans('minecraft-manager::strings.modals.backup_required') : null)
                    ->disabled(fn () => $this->backupRequired())
                    ->default(true),
            ])
            ->mountUsing(function (Action $action, ?Schema $schema, array $record) use ($plan) {
                $this->proposal = $this->attempt(fn () => $plan($record));
                if ($this->proposal === null) {
                    $action->cancel();
                }
                $schema?->fill();
            })
            ->action(function (Action $action, array $data) {
                if (!$this->submit((bool) ($data['backup'] ?? true))) {
                    $action->halt();
                }
            });
    }

    protected function attempt(Closure $plan): ?array
    {
        abort_unless($this->writable(), 403);
        if (!RateLimiter::attempt('mm:preview:'.$this->server()->uuid, 10, fn () => true)) {
            $this->fail(trans('minecraft-manager::strings.notifications.rate_limit'));

            return null;
        }
        try {
            return $plan();
        } catch (DomainException $e) {
            $this->fail($e->getMessage(), 'warning');
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));
        }

        return null;
    }

    protected function submit(bool $backup): bool
    {
        abort_unless($this->proposal && $this->writable(), 403);
        try {
            Operations::submit($this->server(), auth()->user(), $this->proposal, $backup);
        } catch (DomainException $e) {
            $this->fail($e->getMessage(), 'warning');

            return false;
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));

            return false;
        }
        $this->proposal = null;
        $this->operation = false;
        Notification::make()
            ->title(trans('minecraft-manager::strings.notifications.queued'))
            ->body(trans('minecraft-manager::strings.notifications.queued_body'))
            ->success()
            ->send();

        return true;
    }

    /** A refused plan is a warning, a technical failure is an error. */
    protected function fail(string $message, string $status = 'danger'): void
    {
        Notification::make()
            ->title(trans('minecraft-manager::strings.notifications.failed'))
            ->body($message)
            ->status($status)
            ->send();
    }

    private function backupRequired(): bool
    {
        return in_array($this->proposal['action'] ?? null, ['pack', 'loader-pack'], true);
    }

    /** @return string[] */
    private function changes(): array
    {
        $plan = $this->proposal ?? ['before' => [], 'after' => []];
        $lines = [];
        foreach ($plan['after'] as $id => $entry) {
            $prior = $plan['before'][$id] ?? null;
            if ($entry === $prior) {
                continue;
            }
            $lines[] = match (true) {
                !$prior => trans('minecraft-manager::strings.changes.add', ['name' => $entry['title'], 'version' => $entry['number']]),
                $prior['version'] !== $entry['version'] => trans('minecraft-manager::strings.changes.update', [
                    'name' => $entry['title'], 'old' => $prior['number'], 'new' => $entry['number'],
                ]),
                default => trans('minecraft-manager::strings.changes.'.($entry['enabled'] ? 'enable' : 'disable'), ['name' => $entry['title']]),
            };
        }
        foreach (array_diff_key($plan['before'], $plan['after']) as $entry) {
            $lines[] = trans('minecraft-manager::strings.changes.remove', ['name' => $entry['title']]);
        }
        if ($plan['action'] ?? null) {
            $old = $plan['loaderBefore'] ?? null;
            $new = $plan['loaderAfter'] ?? null;
            if ($new) {
                $lines[] = trans('minecraft-manager::strings.changes.add', ['name' => $new['title'], 'version' => $new['number']]);
                $lines[] = trans('minecraft-manager::strings.changes.files', ['count' => count($new['files'])]);
            }
            if ($gone = count(array_diff_key($old['files'] ?? [], $new['files'] ?? []))) {
                $lines[] = trans('minecraft-manager::strings.changes.files_removed', ['count' => $gone]);
            }
        }

        return $lines;
    }
}
