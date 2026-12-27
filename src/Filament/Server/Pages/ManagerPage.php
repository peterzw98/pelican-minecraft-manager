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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use MinecraftManager\{ApplyPlan, LoaderProfiles, Operations, Problem};
use Throwable;

abstract class ManagerPage extends Page
{
    use BlockAccessInConflict {
        canAccess as private accessibleOutsideConflict;
    }

    /** Key of the reviewed change. The plan itself stays on the server, because packs list more files than a page may carry. */
    #[Locked]
    public ?string $proposal = null;

    /** Whether a change was running when the page was last updated. */
    #[Locked]
    public bool $watched = false;

    private ?array $reviewed = null;

    private false|null|object $operation = false;

    public static function canAccess(): bool
    {
        return static::reachable() && auth()->user()->can(SubuserPermission::FileRead, Filament::getTenant());
    }

    public function mountCanAuthorizeAccess(): void
    {
        if (self::obsolete()) {
            abort(redirect(Overview::getUrl()));
        }
        parent::mountCanAuthorizeAccess();
    }

    public function hydrateCanAuthorizeAccess(): void
    {
        if (self::obsolete()) {
            $this->redirect(Overview::getUrl());

            return;
        }
        parent::hydrateCanAuthorizeAccess();
    }

    /** After a change of the software some pages do not apply anymore, but may still be open or bookmarked. */
    private static function obsolete(): bool
    {
        return !static::canAccess() && self::canAccess();
    }

    /** The menu depends on the software and shows the number of backups, but does not refresh itself. */
    public function booted(): void
    {
        if (!static::canAccess()) {
            return;
        }
        $busy = $this->busy();
        if ($this->watched && !$busy) {
            $this->dispatch('refresh-sidebar');
        }
        $this->watched = $busy;
    }

    /** Whether this is a Minecraft server the user may open right now. */
    protected static function reachable(): bool
    {
        $server = Filament::getTenant();
        $user = auth()->user();

        return $server instanceof Server && $user && $user->canAccessTenant($server)
            && LoaderProfiles::kind($server) !== null
            && (static::accessibleOutsideConflict() || Operations::recoverable($server));
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getSubheading(): ?string
    {
        return match (true) {
            $this->writable() => null,
            config('queue.default') !== 'database' => trans('minecraft-manager::strings.read_only.setup'),
            default => trans('minecraft-manager::strings.read_only.permission'),
        };
    }

    protected function server(): Server
    {
        // Tables are still built once before the browser leaves an obsolete page.
        abort_unless(static::canAccess() || self::obsolete(), 403);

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

    protected function statusEntries(): Grid
    {
        return Grid::make(3)->schema([
            TextEntry::make('software')
                ->label(trans('minecraft-manager::strings.software.label'))
                ->state(fn () => trim(LoaderProfiles::name($this->server()).' '.LoaderProfiles::version($this->server())))
                ->badge(),
            TextEntry::make('minecraft_version')
                ->label(trans('minecraft-manager::strings.minecraft_version'))
                ->state(fn () => LoaderProfiles::game($this->server()) ?? trans('minecraft-manager::strings.unknown'))
                ->badge(),
            TextEntry::make('operation')
                ->label(trans('minecraft-manager::strings.last_change'))
                ->visible(fn () => $this->operation() !== null)
                ->state(fn () => $this->operationLabel())
                ->helperText(fn () => Problem::text(json_decode($this->operation()->plan, true)['error'] ?? null))
                ->color(fn () => match (true) {
                    $this->operation()->state === 'done' => 'success',
                    in_array($this->operation()->state, ['reverted', 'released'], true) => 'gray',
                    $this->operation()->state === 'blocked', !$this->operation()->active => 'danger',
                    default => 'warning',
                })
                ->badge(),
        ]);
    }

    private function operationLabel(): string
    {
        $key = 'minecraft-manager::strings.states.'.$this->operation()->state;

        return trans()->has($key) ? trans($key) : trans('minecraft-manager::strings.states.failed');
    }

    /** @return Action[] Ways out of a change that could not be completed or undone. */
    protected function recoveryActions(): array
    {
        $stuck = fn () => $this->operation() !== null && Operations::stuck($this->operation());
        $allowed = fn () => $this->writable() && Operations::allowed($this->server(), auth()->user(), json_decode($this->operation()?->plan ?? '[]', true));

        return [
            Action::make('retry')
                ->label(trans('minecraft-manager::strings.actions.retry'))
                ->icon(TablerIcon::Refresh)
                ->color('warning')
                ->visible(fn () => $stuck() && in_array($this->operation()->state, ApplyPlan::UNDOABLE, true))
                ->authorize($allowed)
                ->action(function () {
                    (new ApplyPlan($this->operation()->id))->retry($this->server());
                    $this->operation = false;
                }),
            Action::make('release')
                ->label(trans('minecraft-manager::strings.actions.release'))
                ->icon(TablerIcon::LockOpen)
                ->color('danger')
                ->visible($stuck)
                ->authorize($allowed)
                ->requiresConfirmation()
                ->modalDescription(trans('minecraft-manager::strings.modals.release'))
                ->action(function () {
                    try {
                        Operations::release($this->server(), auth()->user(), $this->operation()->id);
                        $this->operation = false;
                    } catch (DomainException $e) {
                        $this->fail($e->getMessage(), 'warning');
                    }
                }),
        ];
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
            ->schema($this->review())
            ->mountUsing(function (Action $action, ?Schema $schema, array $record) use ($plan) {
                $this->propose($this->attempt(fn () => $plan($record)));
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

    /** @return array<int, TextEntry|Toggle> */
    protected function review(): array
    {
        return [
            TextEntry::make('changes')
                ->label(trans('minecraft-manager::strings.modals.changes'))
                ->state(fn () => $this->changes())
                ->bulleted(),
            Toggle::make('backup')
                ->label(trans('minecraft-manager::strings.modals.backup'))
                ->helperText(fn () => $this->backupRequired() ? trans('minecraft-manager::strings.modals.backup_required') : null)
                ->disabled(fn () => $this->backupRequired())
                ->default(true),
        ];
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
            Operations::submit($this->server(), auth()->user(), $this->reviewed() ?? throw new DomainException(trans('minecraft-manager::strings.notifications.expired')), $backup);
        } catch (DomainException $e) {
            $this->fail($e->getMessage(), 'warning');

            return false;
        } catch (Throwable $e) {
            report($e);
            $this->fail(trans('minecraft-manager::strings.notifications.unavailable'));

            return false;
        }
        $this->propose(null);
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
            // Filament accepts HTML here, and messages may contain names from catalogs and archives.
            ->body(e($message))
            ->status($status)
            ->send();
    }

    private function backupRequired(): bool
    {
        return $this->reviewed() !== null && Operations::needsBackup($this->reviewed());
    }

    protected function propose(?array $plan): void
    {
        if ($this->proposal !== null) {
            Cache::forget("mm:proposal:$this->proposal");
        }
        $this->reviewed = $plan;
        $this->proposal = $plan['request'] ?? null;
        if ($plan) {
            Cache::put("mm:proposal:$this->proposal", $plan, 600);
        }
    }

    private function reviewed(): ?array
    {
        return $this->reviewed ??= $this->proposal === null ? null : Cache::get("mm:proposal:$this->proposal");
    }

    /** @return string[] */
    private function changes(): array
    {
        $plan = $this->reviewed() ?? ['before' => [], 'after' => []];
        $lines = [];
        if ($folders = $plan['aside']['folders'] ?? []) {
            $lines[] = trans('minecraft-manager::strings.changes.aside', ['folders' => implode(', ', $folders), 'folder' => $plan['aside']['folder'],
                'software' => LoaderProfiles::KINDS[$plan['previous']['kind']]['name']]);
        }
        if ($runtime = $plan['runtime'] ?? null) {
            $name = fn (array $side) => trim(LoaderProfiles::KINDS[$side['kind']]['name'].' '.$side['build']);
            if ($runtime['game'] !== ($plan['previous']['game'] ?? null)) {
                $lines[] = trans('minecraft-manager::strings.changes.update', ['name' => 'Minecraft', 'old' => $plan['previous']['game'] ?? '?', 'new' => $runtime['game']]);
            }
            $lines[] = trans('minecraft-manager::strings.changes.software', ['old' => $name($plan['previous']), 'new' => $name($runtime)]);
            if ($runtime['image'] !== $plan['previous']['image']) {
                $lines[] = trans('minecraft-manager::strings.changes.java', ['image' => $runtime['image']]);
            }
        }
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
        foreach (isset($plan['aside']) ? [] : array_diff_key($plan['before'], $plan['after']) as $entry) {
            $lines[] = trans('minecraft-manager::strings.changes.remove', ['name' => $entry['title']]);
        }
        if (($plan['action'] ?? null) === 'loader-pack') {
            $old = isset($plan['aside']) ? null : $plan['loaderBefore'] ?? null;
            $new = $plan['loaderAfter'] ?? null;
            if ($new) {
                $lines[] = trans('minecraft-manager::strings.changes.add', ['name' => $new['title'], 'version' => $new['number']]);
                $lines[] = trans('minecraft-manager::strings.changes.files', ['count' => count($new['files']), 'size' => round(array_sum(array_column($new['files'], 'size')) / 1000000)]);
                $lines[] = trans('minecraft-manager::strings.changes.settings');
                if (isset($new['client'])) {
                    $lines[] = trans('minecraft-manager::strings.changes.client_pack', ['count' => $new['client']]);
                }
            }
            if ($gone = count(array_diff_key($old['files'] ?? [], $new['files'] ?? []))) {
                $lines[] = trans('minecraft-manager::strings.changes.files_removed', ['count' => $gone]);
            }
            if (!$new) {
                $lines[] = trans('minecraft-manager::strings.changes.software_stays', ['software' => LoaderProfiles::name($this->server())]);
            }
        }

        return $lines;
    }
}
