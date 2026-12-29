<?php

namespace MinecraftManager;

use App\Enums\{ContainerStatus, ServerState, SubuserPermission};
use App\Models\{Server, User};
use App\Repositories\Daemon\{DaemonFileRepository, DaemonServerRepository};
use Illuminate\Support\Facades\{Context, DB};
use Illuminate\Support\Str;
use Throwable;

final class Operations
{
    private const CONTENT = [SubuserPermission::FileRead, SubuserPermission::FileReadContent, SubuserPermission::FileCreate,
        SubuserPermission::FileUpdate, SubuserPermission::FileDelete, SubuserPermission::BackupRead, SubuserPermission::BackupCreate, 'minecraft.content'];

    private const SOFTWARE = [SubuserPermission::StartupUpdate, SubuserPermission::StartupDockerImage, SubuserPermission::SettingsReinstall, 'minecraft.software'];

    public static function permitted(Server $server, User $user, bool $software = false): bool
    {
        if (!$server->uuid || !$user->canAccessTenant($server) || config('queue.default') !== 'database'
            || !LoaderProfiles::kind($server) || ($server->isInConflictState() && !self::recoverable($server))) {
            return false;
        }
        foreach ([...self::CONTENT, ...($software ? self::SOFTWARE : [])] as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }

    /** The rights a change needs, also for retrying or releasing it later. */
    public static function allowed(Server $server, User $user, array $plan): bool
    {
        return self::permitted($server, $user, isset($plan['runtime'])) && (!isset($plan['world']) || $user->can('minecraft.settings', $server));
    }

    /** An installation that belongs to a change or failed must not hide its progress and the way out. */
    public static function recoverable(Server $server): bool
    {
        return !$server->isInstalled() && !$server->node->isUnderMaintenance() && $server->transfer === null && self::locked($server->uuid);
    }

    public static function guard(Server $server, User $user, array $plan): void
    {
        // Pelican remembers granted permissions in the context, which would travel along into the queued job.
        Context::forget(array_values(array_filter(array_keys(Context::all()), fn ($key) => str_starts_with($key, 'users.'))));
        if ($server->status === ServerState::Installing) {
            throw new Problem('conflict');
        }
        if (!self::allowed($server, $user, $plan) || $server->uuid !== $plan['server'] || $user->id !== $plan['actor']) {
            throw new Problem('permission');
        }
        if (LoaderProfiles::game($server) !== $plan['game'] || $plan['profile'] !== self::profile($server)) {
            throw new Problem('server_changed');
        }
        if (app(DaemonServerRepository::class)->setServer($server)->getState(4) !== ContainerStatus::Offline) {
            throw new Problem('running');
        }
    }

    public static function profile(Server $server): string
    {
        return hash('sha256', serialize([$server->egg->uuid, $server->egg->updated_at?->timestamp,
            $server->node_id, $server->image, $server->startup, LoaderProfiles::version($server)]));
    }

    private static function lastPlan(string $uuid, ?string $key = null): array
    {
        $row = DB::table('mm_operations')->where('server', $uuid)->where('state', 'done')
            ->when($key, fn ($query) => $query->whereJsonContainsKey("plan->$key"))->latest('id')->first();

        return $row ? json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public static function inventory(string $uuid): array
    {
        return self::lastPlan($uuid)['after'] ?? [];
    }

    public static function loaderPack(string $uuid): ?array
    {
        return self::lastPlan($uuid, 'loaderAfter')['loaderAfter'] ?? null;
    }

    public static function preview(Server $server, User $user, string $action, string $id): array
    {
        $plan = self::basePlan($server, $user, $action);
        $loader = LoaderProfiles::catalog($server);
        if (!$loader || !$plan['game']) {
            throw new Problem('game_unset');
        }
        $loaderBefore = $loaderAfter = self::loaderPack($server->uuid);
        $before = self::inventory($server->uuid);
        $after = Plan::change($before, $action, $id,
            fn ($key, $pin, $library) => self::resolve($key, $pin, $plan['game'], $loader, $library), self::title(...));
        self::rejectDuplicates($server, $before, $after);
        self::checkSpace($server, array_sum(array_column($after, 'size')) - array_sum(array_column($before, 'size')));
        Java::check(array_filter($after, fn ($file, $key) => $file !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH), $server->image, $loader);

        return $plan + compact('before', 'after', 'loaderBefore', 'loaderAfter');
    }

    private static function resolve(string $id, ?string $pin, string $game, string $loader, bool $library): array
    {
        try {
            return app(Plan::source($id))->resolve($id, $pin, $game, $loader);
        } catch (Problem $e) {
            // Mods for Quilt often need libraries that are only published for Fabric, above all Fabric API. Quilt loads them too.
            if ($loader !== 'quilt' || !$library || $e->data()['key'] !== 'no_release') {
                throw $e;
            }

            return app(Plan::source($id))->resolve($id, $pin, $game, 'fabric');
        }
    }

    private static function title(string $id): string
    {
        return app(Plan::source($id))->title($id);
    }

    /** Finds a release of every managed plugin or mod for another Minecraft version. */
    public static function migrate(array $inventory, string $game, string $kind): array
    {
        $after = [];
        $loader = LoaderProfiles::KINDS[$kind]['catalog'];
        foreach ($inventory as $id => $file) {
            if (!isset($after[$id])) {
                try {
                    $after = Plan::change($after, 'install', (string) $id, fn ($key, $pin, $library) => self::resolve($key, $pin, $game, $loader, $library), self::title(...));
                } catch (Problem $e) {
                    if ($e->data()['key'] === 'throttled') {
                        throw $e;
                    }
                    throw new Problem('migrate', ['name' => $file['title'], 'game' => $game, 'reason' => $e->data()]);
                }
            }
        }
        foreach ($inventory as $id => $file) {
            $after[$id]['enabled'] = $file['enabled'];
        }
        Plan::validate($after);

        return $after;
    }

    /** Two copies of one plugin or mod keep the server from loading it, so new entries must not exist as own files. */
    public static function rejectDuplicates(Server $server, array $before, array $after): void
    {
        $folder = LoaderProfiles::folder($server);
        $added = array_filter($after, fn ($file, $id) => $file['enabled'] && !($before[$id]['enabled'] ?? false), ARRAY_FILTER_USE_BOTH);
        if (!$added || !$folder) {
            return;
        }
        $projects = LoaderPack::projects(self::loaderPack($server->uuid));
        foreach ($added as $id => $file) {
            if (in_array((string) $id, $projects, true)) {
                throw new Problem('in_pack', ['name' => $file['title']]);
            }
        }
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!collect($fs->getDirectory('/'))->contains('name', $folder)) {
            return;
        }
        $own = array_diff(Paper::jars($fs->getDirectory('/'.$folder)), array_map(Plan::filename(...), $before), array_map(Plan::filename(...), $after));
        if ($jar = Paper::duplicate($own, array_merge(...array_map(Plan::names(...), array_values($added))))) {
            throw new Problem('own_file', ['file' => $jar, 'folder' => $folder]);
        }
    }

    /** A disk that fills up in the middle of a change is avoidable. */
    public static function checkSpace(Server $server, int $bytes): void
    {
        if ($bytes <= 0 || !$server->disk) {
            return;
        }
        $used = app(DaemonServerRepository::class)->setServer($server)->getDetails(4)['utilization']['disk_bytes'] ?? 0;
        $free = $server->disk * 1000000 - $used;
        if ($bytes * 1.1 > $free) {
            throw new Problem('space', ['needed' => ceil($bytes * 1.1 / 1000000), 'free' => max(0, (int) ($free / 1000000))]);
        }
    }

    public static function basePlan(Server $server, User $user, string $action): array
    {
        if (self::locked($server->uuid)) {
            throw new Problem('busy');
        }
        if ($server->isInConflictState()) {
            throw new Problem('conflict');
        }
        if (!self::permitted($server, $user, $action === 'software')) {
            throw new Problem('permission');
        }
        Download::$owner = $server->uuid;
        $plan = ['request' => (string) Str::uuid(), 'server' => $server->uuid, 'actor' => $user->id, 'folder' => LoaderProfiles::folder($server),
            'game' => LoaderProfiles::game($server), 'profile' => self::profile($server), 'expires' => time() + 600, 'action' => $action];
        self::guard($server, $user, $plan);
        if (self::sync($server, $user)) {
            throw new Problem('synced');
        }

        return $plan;
    }

    /** Records what is really in the folder if files disappeared or came back since the last change. */
    private static function sync(Server $server, User $user): bool
    {
        $uuid = $server->uuid;
        $folder = LoaderProfiles::folder($server);
        $rows = DB::table('mm_operations')->where('server', $uuid)->where('state', 'done')->latest('id')->limit(20)->get(['id', 'plan->after as after']);
        if (!$folder || $rows->isEmpty() || DB::table('mm_operations')->where('active', $uuid)->exists()) {
            return false;
        }
        $current = self::inventory($uuid);
        $pack = self::loaderPack($uuid);
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $names = collect($fs->getDirectory('/'))->contains('name', $folder) ? array_column($fs->getDirectory('/'.$folder), 'name') : [];
        $decode = fn (?string $json) => json_decode($json ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $after = Plan::present($names, $current, $rows->flatMap(fn ($row) => array_values($decode($row->after) ?? []))->all());
        // File lists of packs are large, so older ones are only read one at a time and only if needed.
        $packAfter = LoaderPack::present($names, $pack, (function () use ($rows, $decode) {
            foreach ($rows as $row) {
                yield $decode(DB::table('mm_operations')->where('id', $row->id)->first(['plan->loaderAfter as pack'])?->pack);
            }
        })());
        if ($after === $current && ($packAfter['version'] ?? null) === ($pack['version'] ?? null)) {
            return false;
        }
        DB::table('mm_operations')->insert([
            'request' => (string) Str::uuid(), 'actor' => $user->id, 'server' => $uuid, 'active' => null, 'state' => 'done',
            'plan' => json_encode(['action' => 'sync', 'server' => $uuid, 'actor' => $user->id, 'before' => $current, 'after' => $after,
                'loaderBefore' => $pack, 'loaderAfter' => $packAfter], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return true;
    }

    public static function submit(Server $server, User $user, array $plan, bool $backup): void
    {
        self::guard($server, $user, $plan);
        DB::transaction(function () use ($server, $plan, $backup) {
            $uuid = $server->uuid;
            Server::whereKey($server->id)->lockForUpdate()->firstOrFail();
            if (DB::table('mm_operations')->where('request', $plan['request'])->exists()) {
                return;
            }
            if ($plan['expires'] < time() || $plan['before'] !== self::inventory($uuid) || $plan['loaderBefore'] !== self::loaderPack($uuid)
                || DB::table('mm_operations')->where('active', $uuid)->exists()) {
                throw new Problem('outdated');
            }
            $id = DB::table('mm_operations')->insertGetId([
                'request' => $plan['request'], 'actor' => $plan['actor'], 'server' => $uuid, 'active' => $uuid, 'state' => 'queued',
                'plan' => json_encode($plan + ['save' => $backup || self::needsBackup($plan)], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            dispatch(new ApplyPlan($id))->beforeCommit();
        });
    }

    public static function needsBackup(array $plan): bool
    {
        if ($plan['first'] ?? false) {
            return false;
        }

        return isset($plan['runtime']) || $plan['action'] === 'loader-pack' || ($plan['world']['do'] ?? null) === 'delete';
    }

    /** Starting is refused while files are being exchanged, and after an interrupted change until someone decided what to do. */
    public static function locked(string $uuid): bool
    {
        return DB::table('mm_operations')->where('active', $uuid)->exists();
    }

    /** A job that vanished without a trace, for example because the queue was cleared. */
    public static function stuck(object $row): bool
    {
        return $row->active && ($row->state === 'blocked' || now()->subMinutes(45)->gt($row->updated_at));
    }

    /** Ends an interrupted change. The next action compares the list with the files that are really there. */
    public static function release(Server $server, User $user, int $operation): void
    {
        $row = DB::table('mm_operations')->where('id', $operation)->where('active', $server->uuid)->first();
        abort_unless(self::allowed($server, $user, json_decode($row->plan ?? '[]', true)), 403);
        if (!$row || !self::stuck($row)) {
            throw new Problem('not_stuck');
        }
        DB::table('mm_operations')->where('id', $row->id)->where('state', $row->state)->update(['active' => null, 'state' => 'released', 'updated_at' => now()]);
        self::unlock($server);
    }

    /** Wings remembers the refusal until it reads the configuration again. */
    public static function unlock(Server $server): void
    {
        $job = new Unlock($server->id);
        try {
            $job->handle();
        } catch (Throwable $e) {
            report($e);
            dispatch($job->delay(15));
        }
    }
}
