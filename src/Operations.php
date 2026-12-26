<?php

namespace MinecraftManager;

use App\Enums\{ContainerStatus, SubuserPermission};
use App\Models\{Server, User};
use App\Repositories\Daemon\{DaemonFileRepository, DaemonServerRepository};
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Operations
{
    public static function permitted(Server $server, User $user): bool
    {
        if (!$server->uuid || $server->owner_id !== $user->id || !$user->canAccessTenant($server)
            || config('queue.default') !== 'database'
            || !LoaderProfiles::kind($server)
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
        $vars = LoaderProfiles::variables($server);
        if (in_array(LoaderProfiles::kind($server), ['fabric', 'forge'], true)) {
            return ($vars['MC_VERSION'] ?? null) === LoaderProfiles::MINECRAFT ? LoaderProfiles::MINECRAFT : null;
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
            $server->node_id, $server->image, $server->startup, LoaderProfiles::version($server)]));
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

    public static function loaderPack(string $uuid): ?array
    {
        $row = DB::table('mm_operations')->where('server', $uuid)->where('state', 'done')
            ->where('plan->action', 'loader-pack')->latest('id')->first();

        return $row ? json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR)['loaderAfter'] : null;
    }

    public static function installedPack(string $uuid): ?array
    {
        return self::lastPlan($uuid)['packAfter'] ?? null;
    }

    public static function packPreview(Server $server, User $user, string $reference): array
    {
        if (LoaderProfiles::kind($server) !== 'paper') {
            throw new DomainException('Dieses Pack benötigt Paper.');
        }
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
        self::rejectDuplicates($server, $before, $after);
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
        $loader = LoaderProfiles::kind($server);
        $packBefore = $packAfter = self::installedPack($server->uuid);
        $before = self::inventory($server->uuid);
        $after = Plan::change($before, $action, $id,
            fn ($key, $pin) => app(Modrinth::class)->resolve($key, $pin, $game, $loader));
        self::rejectDuplicates($server, $before, $after);

        foreach ($packBefore['members'] ?? [] as $member) {
            if (($after[$member] ?? null) !== ($before[$member] ?? null)) {
                throw new DomainException('Dieses Plugin wird über Modpacks verwaltet.');
            }
        }

        return $plan + compact('before', 'after', 'packBefore', 'packAfter');
    }

    /** Two copies of one plugin or mod keep the server from loading it, so new entries must not exist as own files. */
    public static function rejectDuplicates(Server $server, array $before, array $after): void
    {
        $folder = LoaderProfiles::folder($server);
        $added = array_filter($after, fn ($file, $id) => $file['enabled'] && !($before[$id]['enabled'] ?? false), ARRAY_FILTER_USE_BOTH);
        if (!$added) {
            return;
        }
        if ($folder === 'mods') {
            $pack = LoaderPack::projects(self::loaderPack($server->uuid)['files'] ?? []);
            foreach ($added as $id => $file) {
                if (in_array((string) $id, $pack, true)) {
                    throw new DomainException("{$file['title']} ist bereits Teil des installierten Modpacks.");
                }
            }
        }
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!collect($fs->getDirectory('/'))->contains('name', $folder)) {
            return;
        }
        $own = array_diff(Paper::jars($fs->getDirectory('/'.$folder)), array_map([Plan::class, 'filename'], $before + $after),
            array_map([Plan::class, 'filename'], $after));
        if ($jar = Paper::duplicate($own, array_column($added, 'title'))) {
            throw new DomainException("$jar liegt bereits als eigene Datei im Ordner $folder. Entferne die Datei zuerst.");
        }
    }

    public static function basePlan(Server $server, User $user, string $action): array
    {
        $game = self::game($server);
        if (!$game || !self::permitted($server, $user)) {
            throw new DomainException('Für diesen Server fehlen Berechtigungen oder eine feste Minecraft-Version.');
        }
        $plan = ['request'=>(string) Str::uuid(), 'server'=>$server->uuid, 'actor'=>$user->id,
            'game'=>$game, 'profile'=>self::profile($server), 'expires'=>time()+600, 'action'=>$action];
        self::guard($server, $user, $plan);
        if (self::sync($server, $user)) {
            throw new DomainException('Die Dateien wurden außerhalb dieser Seite geändert, zum Beispiel durch ein Backup. Die Liste ist jetzt wieder aktuell. Bitte wähle die Aktion erneut.');
        }

        return $plan;
    }

    /** Records what is really in the folder if files disappeared or came back since the last change. */
    private static function sync(Server $server, User $user): bool
    {
        $uuid = $server->uuid;
        $current = self::inventory($uuid);
        $pack = self::loaderPack($uuid);
        $rows = DB::table('mm_operations')->where('server', $uuid)->where('state', 'done')->latest('id')->pluck('plan');
        if ($rows->isEmpty() || DB::table('mm_operations')->where('active', $uuid)->exists()) {
            return false;
        }
        $folder = LoaderProfiles::folder($server);
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $names = collect($fs->getDirectory('/'))->contains('name', $folder) ? array_column($fs->getDirectory('/'.$folder), 'name') : [];
        $plans = $rows->map(fn ($plan) => json_decode($plan, true, flags: JSON_THROW_ON_ERROR));
        $after = Plan::present($names, $current, $plans->flatMap(fn ($plan) => array_values($plan['after'] ?? []))->all());
        $packAfter = LoaderPack::present($names, $pack, $plans->pluck('loaderAfter')->filter()->values()->all());
        if ($after === $current && ($packAfter['version'] ?? null) === ($pack['version'] ?? null)) {
            return false;
        }
        $installed = self::installedPack($uuid);
        DB::table('mm_operations')->insert([
            'request' => (string) Str::uuid(), 'actor' => $user->id, 'server' => $uuid, 'active' => null, 'state' => 'done',
            'plan' => json_encode([
                'action' => $packAfter === $pack ? 'sync' : 'loader-pack', 'server' => $uuid, 'actor' => $user->id,
                'before' => $current, 'after' => $after, 'packBefore' => $installed, 'packAfter' => $installed,
                'loaderBefore' => $pack, 'loaderAfter' => $packAfter,
            ], JSON_THROW_ON_ERROR),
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
            if ($plan['expires'] < time() || $plan['before'] !== self::inventory($uuid)
                || ($plan['packBefore'] ?? null) !== self::installedPack($uuid)
                || DB::table('mm_operations')->where('active', $uuid)->exists()) {
                throw new DomainException('Auftrag gesperrt oder Vorschau veraltet. Bitte erneut prüfen.');
            }
            if ($plan['action'] === 'loader-pack' && $plan['loaderBefore'] !== self::loaderPack($uuid)) {
                throw new DomainException('Das Pack wurde inzwischen geändert.');
            }
            $id = DB::table('mm_operations')->insertGetId([
                'request'=>$plan['request'], 'actor'=>$plan['actor'], 'server'=>$uuid, 'active'=>$uuid,
                'state'=>'queued', 'plan'=>json_encode($plan + ['save'=>$backup || in_array($plan['action'], ['pack', 'software', 'loader-pack'], true)], JSON_THROW_ON_ERROR),
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
            $job = new ApplyPlan($id);
            if (in_array($plan['action'], ['software', 'loader-pack'], true)) {
                $job->timeout = 380;
            }
            dispatch($job)->beforeCommit();
        });
    }
}
