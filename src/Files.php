<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;
use ZipArchive;

/**
 * Brings the managed files of a server from one set to another. The same steps install, update, remove and roll back.
 *
 * A set maps paths to files with "size", "hash" and a source: "url", "entry" of the pack "archive", or "data".
 */
final class Files
{
    private DaemonFileRepository $fs;

    /** @var array<string, array<string, array>> */
    private array $listings = [];

    /** @var array<string, ZipArchive> */
    private array $archives = [];

    public function __construct(private readonly Server $server)
    {
        $this->fs = app(DaemonFileRepository::class)->setServer($server);
    }

    /** @param 'before'|'after' $side */
    public static function set(array $plan, string $side): array
    {
        $files = [];
        foreach ($plan[$side] as $file) {
            $files[($plan['folder'] ?? 'plugins').'/'.Plan::filename($file)] = $file;
        }
        $pack = $plan[$side === 'before' ? 'loaderBefore' : 'loaderAfter'] ?? null;
        foreach ($pack['files'] ?? [] as $path => $file) {
            $files[$path] = $file + (isset($file['entry']) ? ['archive' => $pack['archive']] : []);
        }

        return $files;
    }

    /** Settings that came with a pack may be changed by the owner or the mods. Jars may not. */
    private static function editable(string $path, array $file): bool
    {
        return !isset($file['url']) && !str_ends_with(strtolower($path), '.jar');
    }

    private function item(string $path): ?array
    {
        $directory = '';
        foreach (explode('/', dirname($path)) as $component) {
            if ($component === '.') {
                break;
            }
            $entry = $this->directory($directory)[$component] ?? null;
            if ($entry === null) {
                return null;
            }
            if (!($entry['directory'] ?? false) || ($entry['symlink'] ?? true)) {
                throw new RuntimeException('Unsafe parent directory');
            }
            $directory .= '/'.$component;
        }

        return $this->directory($directory)[basename($path)] ?? null;
    }

    private function directory(string $path): array
    {
        return $this->listings[$path] ??= array_column($this->fs->getDirectory($path ?: '/'), null, 'name');
    }

    private function matches(string $path, array $item, array $file): bool
    {
        if (!($item['file'] ?? false) || ($item['symlink'] ?? true) || $item['size'] !== $file['size']) {
            return false;
        }

        return hash_equals($file['hash'], $this->hash($path, $file['hash']));
    }

    /** @param string $expected Decides which kind of checksum is calculated */
    private function hash(string $path, string $expected): string
    {
        $local = tempnam(sys_get_temp_dir(), 'mm-check-');
        try {
            $response = $this->fs->getHttpClient()->timeout(45)->withOptions(['sink' => $local])
                ->get("/api/servers/{$this->server->uuid}/files/contents", ['file' => '/'.$path]);
            if ($response->status() === 404) {
                throw new FileNotFoundException;
            }
            $response->throw();

            return hash_file(Download::algorithm($expected), $local);
        } finally {
            @unlink($local);
        }
    }

    /**
     * Compares the server with the known state before anything is written.
     *
     * @return string[] Pack settings that were changed or deleted on the server and therefore stay as they are
     */
    public function check(array $before, array $after): array
    {
        $kept = [];
        foreach ($before + $after as $path => $file) {
            $old = $before[$path] ?? null;
            $new = $after[$path] ?? null;
            if ($old && $new && $old['hash'] === $new['hash']) {
                continue;
            }
            $item = $this->item($path);
            if (self::editable($path, $file)) {
                $known = $item === null ? $old === null
                    // A file that was there before the pack belongs to the owner, even if the pack brings the same one.
                    : $old && ($this->matches($path, $item, $old) || ($new && isset($new['hash']) && $this->matches($path, $item, $new)));
                if (!$known) {
                    $kept[] = (string) $path;
                }
            } elseif ($item !== null && !($old && $this->matches($path, $item, $old))) {
                throw new Problem($old ? 'file_changed' : 'file_exists', ['file' => basename($path)]);
            }
        }

        return $kept;
    }

    /** @return bool False if time ran out. Calling it again continues where it stopped. */
    public function converge(array $target, array $other, array $kept, float $until): bool
    {
        $kept = array_flip($kept);
        $renames = array_column(array_map(fn ($path, $file) => [$path, $file['hash']], array_keys($other), $other), 0, 1);
        foreach ($target as $path => $file) {
            if (isset($kept[$path])) {
                continue;
            }
            $item = $this->item($path);
            $same = isset($other[$path]) && $other[$path]['hash'] === $file['hash'];
            // Every write is verified, so only a path that also belongs to the other set can hold different content of equal size.
            if ($item && ($same || ($item['size'] === $file['size'] && (!isset($other[$path]) || $this->matches($path, $item, $file))))) {
                continue;
            }
            if ($same && self::editable($path, $file)) {
                continue;
            }
            if (microtime(true) > $until) {
                return false;
            }
            $source = $renames[$file['hash']] ?? null;
            if ($source !== null && !$item && !isset($target[$source]) && !self::editable($path, $file) && $this->item($source)) {
                $this->fs->renameFiles('/', [['from' => $source, 'to' => $path]])->throw();
                $this->listings = [];
            } elseif (!$this->write($path, $file, $until)) {
                return false;
            }
        }
        $remove = [];
        foreach (array_diff_key($other, $target, $kept) as $path => $file) {
            if ($this->item($path)) {
                $remove[] = $path;
            }
        }
        foreach (array_chunk($remove, 200) as $paths) {
            $this->fs->deleteFiles('/', $paths)->throw();
        }
        $this->listings = [];
        foreach ($remove as $path) {
            if ($this->item($path)) {
                throw new RuntimeException('File not removed');
            }
        }

        return $this->prune(array_map(strval(...), array_keys(array_diff_key($other, $target, $kept))), $until);
    }

    /** Removes folders that are empty without these files. Unknown folders would block a later change of the software. */
    private function prune(array $paths, float $until): bool
    {
        $levels = $gone = [];
        foreach ($paths as $path) {
            while (($path = dirname($path)) !== '.') {
                if (!in_array($path, Worlds::OTHER, true)) {
                    $levels[substr_count($path, '/')][$path] = $path;
                }
            }
        }
        krsort($levels);
        foreach ($levels as $folders) {
            $empty = [];
            foreach ($folders as $folder) {
                if ($late = microtime(true) > $until) {
                    break;
                }
                if ($this->item($folder) && !array_diff(array_keys($this->directory('/'.$folder)), $gone[$folder] ?? [])) {
                    $empty[] = $folder;
                    $gone[dirname($folder)][] = basename($folder);
                }
            }
            foreach (array_chunk($empty, 200) as $chunk) {
                $this->fs->deleteFiles('/', $chunk)->throw();
            }
            if ($late) {
                return false;
            }
        }
        $this->listings = [];

        return true;
    }

    private function write(string $path, array $file, float $until): bool
    {
        $local = $this->source($file, $until);
        if ($local === null) {
            return false;
        }
        try {
            $this->fs->getHttpClient()->timeout(45)->withQueryParameters(['file' => '/'.$path])
                ->withBody(Utils::streamFor(fopen($local, 'rb')), 'application/octet-stream')
                ->post("/api/servers/{$this->server->uuid}/files/write")->throw();
        } catch (RequestException $e) {
            // Wings does not say why, and a full disk is by far the most common reason.
            throw $e->response->serverError() ? new Problem('write_failed', ['file' => basename($path)]) : $e;
        }
        @unlink($local);
        if (!hash_equals($file['hash'], $this->hash($path, $file['hash']))) {
            throw new RuntimeException('Written file differs');
        }

        return true;
    }

    private function source(array $file, float $until): ?string
    {
        if (isset($file['url'])) {
            return Download::file($file, $until);
        }
        $local = tempnam(sys_get_temp_dir(), 'mm-entry-');
        if (isset($file['data'])) {
            file_put_contents($local, base64_decode($file['data'], true));

            return $local;
        }
        // Verifying the archive is expensive, so it happens once and not for each of its files.
        $zip = $this->archives[$file['archive']['hash']] ?? null;
        if ($zip === null) {
            $archive = Download::file($file['archive'], $until);
            if ($archive === null) {
                unlink($local);

                return null;
            }
            $zip = $this->archives[$file['archive']['hash']] = self::open($archive);
        }
        file_put_contents($local, $zip->getStream($file['entry']));

        return $local;
    }

    public static function open(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new Problem('archive_invalid');
        }

        return $zip;
    }
}
