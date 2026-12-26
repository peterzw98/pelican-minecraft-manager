<?php

namespace MinecraftManager;

use App\Enums\BackupStatus;
use App\Models\{Backup, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Backups\InitiateBackupService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\{DB, Http};
use RuntimeException;
use Throwable;

final class ApplyPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 80;
    public bool $failOnTimeout = true;

    private string $folder = 'plugins';

    public function __construct(public int $operation) {}

    private function row()
    {
        return DB::table('mm_operations')->where('id', $this->operation)->whereNotNull('active');
    }

    private function phase(string $state, bool $release = false): void
    {
        $this->row()->update(['state'=>$state, 'updated_at'=>now()] + ($release ? ['active'=>null] : []));
    }

    private function recheck(array $plan): Server
    {
        $server = Server::where('uuid', $plan['server'])->firstOrFail();
        Operations::guard($server, User::findOrFail($plan['actor']), $plan);

        return $server;
    }

    private function verify(DaemonFileRepository $fs, array $files, array $extra = []): void
    {
        $dir = collect($fs->getDirectory('/'))->firstWhere('name', $this->folder);
        if (!($dir['directory'] ?? false) || ($dir['symlink'] ?? true)) {
            throw new RuntimeException('Directory');
        }
        $items = $fs->getDirectory('/'.$this->folder);
        $expected = $extra;
        foreach ($files as $file) {
            $expected[Plan::filename($file)] = $file;
        }
        foreach ($items as $item) {
            $name = $item['name'];
            if (isset($expected[$name])) {
                $file = $expected[$name];
                if (!$item['file'] || $item['symlink'] || $item['size'] !== $file['size']
                    || hash('sha512', $fs->getContent('/'.$this->folder.'/'.$name, $file['size'])) !== $file['hash']) {
                    throw new RuntimeException('Drift');
                }
                unset($expected[$name]);
            } elseif (preg_match('/\Amm-(?:[a-zA-Z0-9]{8}-[a-zA-Z0-9]{8}\.jar|[0-9a-f-]{36}-[a-zA-Z0-9]{8}\.part)/', $name)) {
                // Files the owner added are left alone. Leftovers of this plugin point to an interrupted change.
                throw new RuntimeException('Unexpected managed file');
            }
        }
        if ($expected) {
            throw new RuntimeException('Missing file');
        }
    }

    public static function download(array $file): string
    {
        $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(15)
            ->withUserAgent('Pelican-MinecraftManager/0.2.0')
            ->withOptions(['decode_content'=>false, 'progress'=>static function ($total, $received) use ($file) {
                if (max($total, $received) > $file['size']) {
                    throw new RuntimeException('Size');
                }
            }])->get($file['url']);
        $body = $response->body();
        if (!$response->ok() || strlen($body) !== $file['size'] || !hash_equals($file['hash'], hash('sha512', $body))
            || !str_starts_with($body, "PK\x03\x04")) {
            throw new RuntimeException('Checksum');
        }

        return $body;
    }

    /** After manual repair, accept only an exact, fully verified endpoint. */
    public function reconcile(Server $server, User $actor): void
    {
        $row = $this->row()->where('server', $server->uuid)->where('state', 'blocked')->firstOrFail();
        $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
        if (in_array($plan['action'], ['software', 'loader-pack'], true)) {
            throw new RuntimeException('This operation requires operator recovery.');
        }
        Operations::guard($server, $actor, $plan);
        $this->folder = LoaderProfiles::folder($server);
        $fs = app(DaemonFileRepository::class)->setServer($server);
        try {
            $this->verify($fs, $plan['before']);
            $state = 'reverted';
        } catch (RuntimeException) {
            $this->verify($fs, $plan['after']);
            $state = 'done';
        }
        $this->row()->where('state', 'blocked')->update(['active'=>null, 'state'=>$state, 'updated_at'=>now()]);
    }

    /** Large worlds take longer than a job may run, so the worker is released while Wings writes the backup. */
    private function continueLater(): void
    {
        $next = new self($this->operation);
        $next->timeout = $this->timeout;
        dispatch($next->delay(5));
    }

    private function backupFinished(string $uuid): bool
    {
        $backup = Backup::where('uuid', $uuid)->first();
        if ($backup?->status === BackupStatus::Successful) {
            return true;
        }
        $this->phase('backup');
        if ($backup?->status !== BackupStatus::InProgress || $backup->created_at->lt(now()->subHours(3))) {
            throw new RuntimeException('Backup incomplete');
        }
        $this->continueLater();

        return false;
    }

    public function handle(): void
    {
        $resumed = false;
        if (!$this->row()->where('state', 'queued')->update(['state'=>'checking', 'updated_at'=>now()])) {
            $resumed = (bool) $this->row()->where('state', 'backup')->whereNotNull('backup')->update(['state'=>'checking', 'updated_at'=>now()]);
            if (!$resumed) {
                return;
            }
        }
        $row = $this->row()->firstOrFail();
        $plan = json_decode($row->plan, true, flags: JSON_THROW_ON_ERROR);
        if ($resumed && !$this->backupFinished($row->backup)) {
            return;
        }
        $server = $this->recheck($plan);
        $this->folder = LoaderProfiles::folder($server);
        if ((!$resumed && $plan['expires'] < time()) || $plan['before'] !== Operations::inventory($server->uuid)
            || ($plan['packBefore'] ?? null) !== Operations::installedPack($server->uuid)) {
            throw new RuntimeException('Expired');
        }
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $special = in_array($plan['action'], ['software', 'loader-pack'], true);
        if ($special && (int) config('queue.connections.database.retry_after') <= $this->timeout) {
            throw new RuntimeException('Database queue retry_after must exceed worker timeout.');
        }
        if (!$special) {
            if (!$plan['before'] && !collect($fs->getDirectory('/'))->contains('name', $this->folder)) {
                $fs->createDirectory($this->folder, '/')->throw();
            }
            $this->verify($fs, $plan['before']);
            Operations::rejectDuplicates($server, $plan['before'], $plan['after']);
        }
        if ($plan['save'] && !$resumed) {
            $this->phase('backup');
            $backup = app(InitiateBackupService::class)->handle($server, 'Minecraft Manager '.$row->request);
            $this->row()->update(['backup'=>$backup->uuid]);
            $this->continueLater();
            return;
        }

        if ($special) {
            $this->recheck($plan);
            if ($plan['action'] === 'software') {
                $this->phase('writing');
                RuntimeSwitch::apply($server, $plan);
            } else {
                LoaderPack::apply($server, $plan, fn () => $this->recheck($plan), fn () => $this->phase('writing'));
            }
            $this->phase('done', true);
            return;
        }

        $stage = $moves = $remove = [];
        foreach ($plan['after'] as $id => $file) {
            $old = $plan['before'][$id] ?? null;
            if ($old && Plan::filename($old) === Plan::filename($file) && $old['hash'] === $file['hash']) {
                continue;
            }
            if ($old && $old['version'] === $file['version'] && $old['hash'] !== $file['hash']) {
                throw new RuntimeException('Published file changed under the same release');
            }
            if ($old && $old['version'] === $file['version']) {
                $from = Plan::filename($old);
            } else {
                $from = 'mm-'.$row->request.'-'.$id.'.part';
                $stage[$from] = $file;
            }
            $moves[] = ['from'=>$from, 'to'=>Plan::filename($file)];
        }
        foreach ($plan['before'] as $id => $old) {
            if (($plan['after'][$id]['version'] ?? null) !== $old['version']) {
                $remove[] = Plan::filename($old);
            }
        }
        $this->phase('download');
        $payloads = array_map(fn ($file) => self::download($file), $stage);
        $this->recheck($plan);
        $this->verify($fs, $plan['before']);
        $this->phase('writing');
        foreach ($payloads as $name => $body) {
            $fs->putContent('/'.$this->folder.'/'.$name, $body)->throw();
        }
        $this->verify($fs, $plan['before'], $stage);
        $this->recheck($plan);
        if ($moves) {
            $fs->renameFiles('/'.$this->folder, $moves)->throw();
        }
        if ($remove) {
            $retired = [];
            foreach ($plan['before'] as $old) {
                if (in_array(Plan::filename($old), $remove, true)) {
                    $retired[Plan::filename($old)] = $old;
                }
            }
            $this->verify($fs, $plan['after'], $retired);
            $this->recheck($plan);
            $fs->deleteFiles('/'.$this->folder, $remove)->throw();
        }
        $this->verify($fs, $plan['after']);
        $this->phase('done', true);
    }

    public function failed(?Throwable $error): void
    {
        $state = $this->row()->value('state');
        if ($state === 'writing' || $state === 'blocked') {
            $this->phase('blocked');
        } elseif ($state) {
            $this->phase('failed-'.$state, true);
        }
    }
}
