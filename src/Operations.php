<?php

namespace MinecraftManager;

use App\Enums\{ContainerStatus, SubuserPermission};
use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonServerRepository;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Operations
{
    public static function permitted(Server $server, User $user): bool
    {
        if (!$server->uuid || $server->uuid !== config('minecraft-manager.lab_server')
            || $server->owner_id !== $user->id || !$user->canAccessTenant($server)
            || config('queue.default') !== 'database'
            || !Paper::enabled(config('minecraft-manager.paper_eggs', []), $server->egg->uuid, $server->egg->tags ?? [])
            || $server->isInConflictState()) {
            return false;
        }
        foreach ([SubuserPermission::FileRead, SubuserPermission::FileReadContent, SubuserPermission::FileCreate,
            SubuserPermission::FileUpdate, SubuserPermission::FileDelete, SubuserPermission::BackupCreate,
            SubuserPermission::BackupRead] as $permission) {
            if (!$user->can($permission, $server)) {
                return false;
            }
        }

        return true;
    }

    public static function game(Server $server): ?string
    {
        $vars = [];
        foreach ($server->variables as $var) {
            $vars[$var->env_variable] = $var->server_value ?? $var->default_value;
        }

        return Paper::version($vars);
    }

    public static function guard(Server $server, User $user, array $plan): void
    {
        if (!self::permitted($server, $user) || $server->uuid !== $plan['server'] || $user->id !== $plan['actor']
            || self::game($server) !== $plan['game'] || $plan['profile'] !== self::profile($server)
            || app(DaemonServerRepository::class)->setServer($server)->getState(4) !== ContainerStatus::Offline) {
            throw new DomainException('Bitte Server stoppen und Profil sowie Berechtigungen prüfen.');
        }
    }

    private static function profile(Server $server): string
    {
        return hash('sha256', serialize([$server->egg->uuid, $server->egg->updated_at?->timestamp,
            $server->node_id, $server->image, $server->startup]));
    }

    private static function lastPlan(string $uuid): array
    {
        $row = DB::table('mm_operations')->where('server', $uuid)->where('state', 'done')->latest('id')->first();

        return $row ? json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public static function inventory(string $uuid): array
    {
        return self::lastPlan($uuid)['after'] ?? [];
    }

    public static function installedPack(string $uuid): ?array
    {
        return self::lastPlan($uuid)['packAfter'] ?? null;
    }

    public static function packPreview(Server $server, User $user, string $reference): array
    {
        $plan = self::basePlan($server, $user, 'pack');
        $catalog = app(Modrinth::class);
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{1,63}\z/', $reference)) {
            throw new DomainException('Bitte Modrinth-Projektnamen aus der URL oder Projekt-ID eingeben.');
        }
        $project = $catalog->get("project/$reference", []);
        $packAfter = Pack::resolve($catalog, $project['id'] ?? '', $plan['game']);
        $packBefore = self::installedPack($server->uuid);
        $before = self::inventory($server->uuid);
        $after = Pack::merge($before, $packBefore, $packAfter);
        unset($packAfter['files']);

        return $plan + compact('before', 'after', 'packBefore', 'packAfter');
    }

    public static function removePackPreview(Server $server, User $user): array
    {
        $plan = self::basePlan($server, $user, 'pack');
        $packBefore = self::installedPack($server->uuid);
        if (!$packBefore) {
            throw new DomainException('Auf diesem Server ist kein Pack installiert.');
        }
        $before = self::inventory($server->uuid);
        $after = array_diff_key($before, array_flip($packBefore['members']));
        Plan::validate($after);

        return $plan + compact('before', 'after', 'packBefore') + ['packAfter'=>null];
    }

    public static function preview(Server $server, User $user, string $action, string $id): array
    {
        $plan = self::basePlan($server, $user, $action);
        $game = $plan['game'];
        $packBefore = $packAfter = self::installedPack($server->uuid);
        $before = self::inventory($server->uuid);
        $after = Plan::change($before, $action, $id,
            fn ($key, $pin) => app(Modrinth::class)->resolve($key, $pin, $game));

        foreach ($packBefore['members'] ?? [] as $member) {
            if (($after[$member] ?? null) !== ($before[$member] ?? null)) {
                throw new DomainException('Dieses Plugin wird über Modpacks verwaltet.');
            }
        }

        return $plan + compact('before', 'after', 'packBefore', 'packAfter');
    }

    private static function basePlan(Server $server, User $user, string $action): array
    {
        $game = self::game($server);
        if (!$game || !self::permitted($server, $user)) {
            throw new DomainException('Schreibbetrieb ist gesperrt.');
        }
        $plan = ['request'=>(string) Str::uuid(), 'server'=>$server->uuid, 'actor'=>$user->id,
            'game'=>$game, 'profile'=>self::profile($server), 'expires'=>time()+600, 'action'=>$action];
        self::guard($server, $user, $plan);

        return $plan;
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
            if ($plan['expires'] < time() || $plan['before'] !== self::inventory($uuid)
                || ($plan['packBefore'] ?? null) !== self::installedPack($uuid)
                || DB::table('mm_operations')->where('active', $uuid)->exists()) {
                throw new DomainException('Auftrag gesperrt oder Vorschau veraltet. Bitte erneut prüfen.');
            }
            $id = DB::table('mm_operations')->insertGetId([
                'request'=>$plan['request'], 'actor'=>$plan['actor'], 'server'=>$uuid, 'active'=>$uuid,
                'state'=>'queued', 'plan'=>json_encode($plan + ['save'=>$backup || $plan['action'] === 'pack'], JSON_THROW_ON_ERROR),
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
            dispatch(new ApplyPlan($id))->beforeCommit();
        });
    }
}
