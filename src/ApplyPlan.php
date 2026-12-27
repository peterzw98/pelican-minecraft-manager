<?php

namespace MinecraftManager;

use App\Enums\BackupStatus;
use App\Exceptions\Service\Backup\TooManyBackupsException;
use App\Models\{Backup, Server, User};
use App\Services\Backups\InitiateBackupService;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Carries out one change. Each run does a limited amount of work and queues the next one, so that long backups,
 * installations and downloads neither block the queue nor hit its time limit.
 *
 * queued → checking → backup → download → installing → writing → done
 * An error before anything was changed ends as failed-*. Later errors lead to rollback → reinstalling → reverted.
 */
final class ApplyPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 80;
    public bool $failOnTimeout = true;

    private const BUDGET = 20;

    /** From these states on files may have changed, so there is something to undo. */
    public const UNDOABLE = ['installing', 'writing', 'rollback', 'reinstalling', 'blocked'];

    public function __construct(public int $operation) {}

    private function row()
    {
        return DB::table('mm_operations')->where('id', $this->operation)->whereNotNull('active');
    }

    private function phase(string $state, ?array $plan = null): void
    {
        $this->row()->update(['state' => $state, 'updated_at' => now()] + ($plan ? ['plan' => json_encode($plan, JSON_THROW_ON_ERROR)] : []));
    }

    private function finish(string $state, array $plan): void
    {
        Download::$owner = $plan['server'];
        foreach (['loaderBefore', 'loaderAfter'] as $side) {
            if (isset($plan[$side]['archive'])) {
                @unlink(Download::path($plan[$side]['archive']));
            }
        }
        $this->row()->update(['state' => $state, 'active' => null, 'updated_at' => now()]);
        if ($server = Server::where('uuid', $plan['server'])->first()) {
            Operations::unlock($server);
        }
    }

    private function later(int $seconds = 0): void
    {
        $this->row()->update(['updated_at' => now()]);
        dispatch((new self($this->operation))->delay($seconds));
    }

    private function recheck(array $plan): Server
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        Operations::guard($server, User::findOrFail($plan['actor']), $plan);

        return $server;
    }

    public function handle(): void
    {
        $until = microtime(true) + self::BUDGET;
        $row = $this->row()->first();
        if (!$row) {
            return;
        }
        $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
        Download::$owner = $plan['server'];
        match ($row->state) {
            'queued' => $this->start($row, $plan, $until),
            'backup' => $this->backup($row, $plan, $until),
            'download' => $this->download($plan, $until),
            'installing' => $this->install($plan, $until),
            'writing' => $this->write($plan, $until),
            'rollback' => $this->rollback($plan, $until),
            'reinstalling' => $this->reinstall($plan),
            default => null,
        };
    }

    private function start(object $row, array $plan, float $until): void
    {
        if (!$this->row()->where('state', 'queued')->update(['state' => 'checking', 'updated_at' => now()])) {
            return;
        }
        $server = $this->recheck($plan);
        if ($plan['expires'] < time() || $plan['before'] !== Operations::inventory($server->uuid) || $plan['loaderBefore'] !== Operations::loaderPack($server->uuid)) {
            throw new RuntimeException('Expired');
        }
        if (!isset($plan['runtime'])) {
            Operations::rejectDuplicates($server, $plan['before'], $plan['after']);
        }
        if ($plan['save']) {
            try {
                $backup = app(InitiateBackupService::class)
                    // Without a list of its own Wings would leave out what .pelicanignore names, possibly the world.
                    ->setIgnoredFiles(['# Minecraft Manager'])->handle($server, 'Minecraft Manager '.$row->request);
            } catch (TooManyBackupsException) {
                throw new Problem('backup_slots');
            } catch (TooManyRequestsHttpException) {
                throw new Problem('backup_throttled');
            }
            $this->row()->update(['backup' => $backup->uuid]);
            $this->phase('backup');
            $this->later(5);

            return;
        }
        $this->phase('download');
        $this->download($plan, $until);
    }

    private function backup(object $row, array $plan, float $until): void
    {
        $backup = Backup::where('uuid', $row->backup)->first();
        if ($backup?->status === BackupStatus::Successful) {
            $this->phase('download');
            $this->download($plan, $until);

            return;
        }
        if ($backup?->status !== BackupStatus::InProgress || $backup->created_at->lt(now()->subHours(3))) {
            throw new RuntimeException('Backup incomplete');
        }
        $this->later(5);
    }

    private function download(array $plan, float $until): void
    {
        $server = $this->recheck($plan);
        if ($plan['loaderAfter'] && $plan['loaderAfter'] !== $plan['loaderBefore']) {
            $pack = LoaderPack::complete($plan['loaderAfter'], $until);
            if ($pack === null) {
                $this->later();

                return;
            }
            $plan['loaderAfter'] = $pack;
        }
        if (isset($plan['aside']) && RuntimeSwitch::leftovers($server) !== $plan['aside']['folders']) {
            throw new Problem('outdated');
        }
        $plan['kept'] = match (true) {
            isset($plan['world']) => [],
            // Files in folders that are set aside cannot be in the way of the pack.
            isset($plan['aside']) => (new Files($server))->check([], array_filter(Files::set($plan, 'after'),
                fn ($path) => !in_array(explode('/', $path)[0], $plan['aside']['folders'], true), ARRAY_FILTER_USE_KEY)),
            default => (new Files($server))->check(Files::set($plan, 'before'), Files::set($plan, 'after')),
        };
        if (isset($plan['runtime'])) {
            $plan['started'] = true;
            $this->phase('installing', $plan);
            if (isset($plan['aside'])) {
                RuntimeSwitch::setAside($server, $plan['aside']);
            }
            RuntimeSwitch::begin($server, $plan['runtime']);
        } else {
            $this->phase('writing', $plan);
        }
        $this->later(isset($plan['runtime']) ? 5 : 0);
    }

    private function install(array $plan, float $until): void
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        if (!RuntimeSwitch::finished($server, $plan['runtime'])) {
            if (!$this->withinLimit()) {
                throw new RuntimeException('Installation timed out');
            }
            $this->later(5);

            return;
        }
        if (LoaderProfiles::kind($server) !== $plan['runtime']['kind'] || LoaderProfiles::game($server) !== $plan['runtime']['game']) {
            throw new RuntimeException('Software differs from plan');
        }
        $plan['game'] = $plan['runtime']['game'];
        $plan['profile'] = Operations::profile($server);
        $this->phase('writing', $plan);
        $this->write($plan, $until);
    }

    private function write(array $plan, float $until): void
    {
        $server = $this->recheck($plan);
        if (($plan['world']['do'] ?? null) === 'import' && !isset($plan['staged'])) {
            Worlds::stage($server, $plan['world']);
            $plan['staged'] = true;
            $this->phase('writing', $plan);
            $this->later();

            return;
        }
        if (isset($plan['world'])) {
            Worlds::apply($server, $plan['world'], $plan['game']);
            $this->finishWorld($server, 'done', $plan);

            return;
        }
        if ((new Files($server))->converge(Files::set($plan, 'after'), isset($plan['aside']) ? [] : Files::set($plan, 'before'), $plan['kept'], $until)) {
            $this->finish('done', $plan);
        } else {
            $this->later();
        }
    }

    /** Runs without checking the permissions of the user again, because half a change must not stay behind. */
    private function rollback(array $plan, float $until): void
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        if (isset($plan['world'])) {
            $this->finishWorld($server, Worlds::undo($server, $plan['world']) ? 'reverted' : 'done', $plan);

            return;
        }
        [$before, $after] = [Files::set($plan, 'before'), Files::set($plan, 'after')];
        if (isset($plan['aside'])) {
            // Files that were set aside come back with their folders and must not be downloaded again.
            // In a folder that was never moved or is already back, a path of the pack is a file of the owner.
            $own = array_diff($plan['aside']['folders'], RuntimeSwitch::moved($server, $plan['aside']));
            [$before, $after] = [[], array_filter($after, fn ($path) => !in_array(explode('/', $path)[0], $own, true), ARRAY_FILTER_USE_KEY)];
        }
        if (!(new Files($server))->converge($before, $after, $plan['kept'], $until)) {
            $this->later();

            return;
        }
        if (isset($plan['started'])) {
            $plan['resumed'] = time();
            $this->phase('reinstalling', $plan);
            RuntimeSwitch::begin($server, $plan['previous']);
            $this->later(5);

            return;
        }
        $this->finish('reverted', $plan);
    }

    /** Names a folder that is still there. A reason that was already found is more important. */
    private function finishWorld(Server $server, string $state, array $plan): void
    {
        if (($plan['error']['key'] ?? 'technical') === 'technical' && $folder = Worlds::leftover($server, $plan['world'])) {
            $plan['error'] = (new Problem('world_leftover', ['folder' => $folder]))->data();
            $this->row()->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        }
        $this->finish($state, $plan);
    }

    private function reinstall(array $plan): void
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        if (RuntimeSwitch::finished($server, $plan['previous'])) {
            // Not earlier: a world must never lie next to software that would change it.
            if (isset($plan['aside'])) {
                RuntimeSwitch::takeBack($server, $plan['aside']);
            }
            $this->finish('reverted', $plan);
        } elseif ($plan['resumed'] < time() - 1200) {
            throw new RuntimeException('Installation timed out');
        } else {
            $this->later(5);
        }
    }

    private function withinLimit(): bool
    {
        // Counted from the end of the backup at the latest, which itself may take up to three hours.
        $row = $this->row()->first();
        $backup = $row->backup ? Backup::where('uuid', $row->backup)->value('completed_at') : null;

        return now()->subMinutes(30)->lt($backup ?? $row->created_at);
    }

    /** Starts another attempt to undo an interrupted change. */
    public function retry(Server $server): void
    {
        $row = $this->row()->where('server', $server->uuid)->whereIn('state', self::UNDOABLE)->first();
        if ($row && Operations::stuck($row) && $this->row()->where('state', $row->state)->where('updated_at', $row->updated_at)->update(['state' => 'rollback', 'updated_at' => now()])) {
            dispatch(new self($this->operation));
        }
    }

    public function failed(?Throwable $error): void
    {
        $row = $this->row()->first();
        if (!$row) {
            return;
        }
        $plan = json_decode($row->plan, true);
        if ($error instanceof DomainException) {
            $plan['error'] = $error instanceof Problem ? $error->data() : $error->getMessage();
        }
        $plan['error'] ??= (new Problem('technical'))->data();
        if (in_array($row->state, ['installing', 'writing'], true)) {
            $this->phase('rollback', $plan);
            dispatch((new self($this->operation))->delay(3));
        } elseif (in_array($row->state, ['rollback', 'reinstalling', 'blocked'], true)) {
            $this->phase('blocked', $plan);
        } else {
            $this->phase($row->state, $plan);
            $this->finish('failed-'.$row->state, $plan);
        }
    }
}
