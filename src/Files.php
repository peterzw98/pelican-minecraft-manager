<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use DomainException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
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

        return hash_equals($file['hash'], $this->hash($path));
    }

    private function hash(string $path): string
    {
        $local = tempnam(sys_get_temp_dir(), 'mm-check-');
        try {
            $response = $this->fs->getHttpClient()->timeout(45)->withOptions(['sink' => $local])
                ->get("/api/servers/{$this->server->uuid}/files/contents", ['file' => '/'.$path]);
            if ($response->status() === 404) {
                throw new FileNotFoundException;
            }
            $response->throw();

            return hash_file('sha512', $local);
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
                    : ($old && $this->matches($path, $item, $old)) || ($new && isset($new['hash']) && $this->matches($path, $item, $new));
                if (!$known) {
                    $kept[] = (string) $path;
                }
            } elseif ($item !== null && !($old && $this->matches($path, $item, $old))) {
                throw new DomainException($old ? basename($path).' wurde auf dem Server verändert. Entferne oder ersetze die Datei zuerst.'
                    : basename($path).' liegt bereits als eigene Datei auf dem Server. Entferne sie zuerst.');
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

        return true;
    }

    private function write(string $path, array $file, float $until): bool
    {
        $local = $this->source($file, $until);
        if ($local === null) {
            return false;
        }
        $this->fs->getHttpClient()->timeout(45)->withQueryParameters(['file' => '/'.$path])
            ->withBody(Utils::streamFor(fopen($local, 'rb')), 'application/octet-stream')
            ->post("/api/servers/{$this->server->uuid}/files/write")->throw();
        @unlink($local);
        if (!hash_equals($file['hash'], $this->hash($path))) {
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
            throw new DomainException('Das Pack-Archiv ist ungültig.');
        }

        return $zip;
    }
}
