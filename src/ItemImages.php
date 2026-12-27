<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\{Cache, Http};
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Pictures of the items for the inventory. They belong to Mojang and the authors of the mods, so the plugin does not
 * contain them. If the operator allows it, the panel loads them from Mojang and from the mods on the server.
 *
 * Pictures from mods are kept apart by server, because the owner of a server can put any file there.
 */
final class ItemImages implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 80;

    private const BUDGET = 20;
    private const MAX_JAR = 157286400;

    /** Parts of the game display. The slot pictures moved with version 1.21.4. */
    private const PARTS = ['heart' => ['gui/sprites/hud/heart/full'], 'heart_half' => ['gui/sprites/hud/heart/half'], 'heart_empty' => ['gui/sprites/hud/heart/container'],
        'food' => ['gui/sprites/hud/food_full'], 'food_half' => ['gui/sprites/hud/food_half'], 'food_empty' => ['gui/sprites/hud/food_empty'],
        'xp' => ['gui/sprites/hud/experience_bar_progress'], 'xp_empty' => ['gui/sprites/hud/experience_bar_background'],
        'head' => ['gui/sprites/container/slot/helmet', 'item/empty_armor_slot_helmet'], 'chest' => ['gui/sprites/container/slot/chestplate', 'item/empty_armor_slot_chestplate'],
        'legs' => ['gui/sprites/container/slot/leggings', 'item/empty_armor_slot_leggings'], 'feet' => ['gui/sprites/container/slot/boots', 'item/empty_armor_slot_boots'],
        'offhand' => ['gui/sprites/container/slot/shield', 'item/empty_armor_slot_shield']];

    /** @var array<int, array{key: string, name: string, size: int, spaces: ?string[]}> */
    private array $jars = [];

    /** @var array<string, ?ZipArchive> */
    private array $open = [];

    /** @var array<string, array> */
    private array $names = [];

    private float $until = 0;

    /** A mod could not be loaded, so a missing picture means nothing yet. */
    private bool $failed = false;

    /** @param  string[]  $ids */
    public function __construct(public string $uuid, public string $game, public array $ids) {}

    /**
     * What is known about the items so far. Whatever is missing is loaded in the background.
     *
     * @param  string[]  $ids
     * @return array{items: array<string, array{name: string, image: ?string}>, parts: array<string, string>, loading: bool}
     */
    public static function for(Server $server, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $items = array_combine($ids, array_map(fn ($id) => ['name' => Str::headline(Str::afterLast(Str::after($id, ':'), '/')), 'image' => null], $ids));
        if (!config('minecraft-manager.images')) {
            return ['items' => $items, 'parts' => [], 'loading' => false];
        }
        $game = self::game($server);
        $missing = [];
        foreach (array_filter($ids, fn ($id) => ItemModel::path($id, 'items', 'json') !== null && str_contains($id, ':')) as $id) {
            $known = Cache::get(self::key($server->uuid, $game, $id));
            $known === null ? $missing[] = $id : $items[$id] = ['name' => $known['name'] ?? $items[$id]['name'], 'image' => $known['image']];
        }
        $parts = Cache::get("mm:parts:$game");
        $missing = array_slice($missing, 0, 200);
        // The lock ends by itself, so that a failed attempt is repeated a little later.
        if (($missing || $parts === null) && Cache::add("mm:images:$server->uuid", 1, 90)) {
            dispatch(new self($server->uuid, $game, $missing));
        }

        return ['items' => $items, 'parts' => $parts ?? [], 'loading' => $missing || $parts === null];
    }

    private static function key(string $uuid, string $game, string $id): string
    {
        // The number changes when items are drawn differently.
        return 'mm:item:3:'.(str_starts_with($id, 'minecraft:') ? $game : $uuid).":$id";
    }

    /** Minecraft version as stored in the world, because not every egg knows it. */
    private static function game(Server $server): string
    {
        return Cache::remember("mm:game:$server->uuid", 3600, fn () => rescue(function () use ($server) {
            $fs = app(DaemonFileRepository::class)->setServer($server);
            $world = Worlds::active($fs, array_column($fs->getDirectory('/'), 'name'));
            $game = str_contains($world, '..') ? null : Nbt::read($fs->getContent("/$world/level.dat", 8388608))['Data']['Version']['Name'] ?? null;

            return is_string($game) && preg_match('/\A\d+(\.\d+){1,2}\z/', $game) ? $game : null;
        }, null, false) ?? 'latest');
    }

    public function handle(): void
    {
        $server = Server::where('uuid', $this->uuid)->first();
        if (!$server || !config('minecraft-manager.images')) {
            return;
        }
        $this->until = microtime(true) + self::BUDGET;
        // An error leaves the lock in place, which delays the next attempt.
        rescue(function () use ($server) {
            $this->clean();
            $this->work($server);
            Cache::forget("mm:images:$this->uuid");
        });
    }

    private function late(): bool
    {
        return microtime(true) > $this->until;
    }

    private function work(Server $server): void
    {
        $client = $this->client();
        if (!$client) {
            return;
        }
        $this->jars[] = ['key' => 'client', 'name' => '', 'size' => 0, 'spaces' => ['minecraft']];
        $this->open['client'] = $client;
        if (Cache::get("mm:parts:$this->game") === null) {
            Cache::put("mm:parts:$this->game", $this->parts(), now()->addDays(30));
        }

        $todo = $this->ids;
        if (array_filter($todo, fn ($id) => !str_starts_with($id, 'minecraft:'))) {
            $this->list($server);
        }
        $model = new ItemModel(fn (string $path) => $this->read($server, $path));
        while ($todo) {
            foreach ($todo as $i => $id) {
                $name = $this->name($server, $id);
                // The mod with the name of an item is the one it belongs to, even if there is no model.
                if ($name === null && !$model->exists($id) && !str_starts_with($id, 'minecraft:')) {
                    continue;
                }
                $image = $model->draw($id);
                if ($this->late()) {
                    return;
                }
                if ($image !== null || !$this->failed) {
                    $this->store($id, $name, $image);
                }
                unset($todo[$i]);
            }
            if ($this->late()) {
                return;
            }
            $next = $todo ? $this->next($todo) : null;
            if ($next === null) {
                if ($this->failed) {
                    throw new RuntimeException('Mods could not be read from the node');
                }
                foreach ($todo as $id) {
                    $this->store($id, null, null);
                }

                return;
            }
            $this->open($server, $next, true);
        }
    }

    private function store(string $id, ?string $name, ?string $image): void
    {
        Cache::put(self::key($this->uuid, $this->game, $id), ['name' => $name, 'image' => $image === null ? null : base64_encode($image)], now()->addDays($image === null ? 1 : 14));
    }

    /** The game itself, which Mojang offers for download. */
    private function client(): ?ZipArchive
    {
        $lock = Cache::lock('mm:client', 100);
        if (!$lock->get()) {
            return null;
        }
        try {
            $file = Versions::client($this->game);
            Download::$owner = 'client';
            $path = Download::file($file, $this->until);
        } finally {
            $lock->release();
        }
        if ($path === null) {
            return null;
        }
        touch($path);
        $zip = new ZipArchive;

        return $zip->open($path, ZipArchive::RDONLY) === true ? $zip : throw new RuntimeException('Client archive');
    }

    private function list(Server $server): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!collect($fs->getDirectory('/'))->contains(fn ($entry) => $entry['name'] === 'mods' && $entry['directory'] && !$entry['symlink'])) {
            return;
        }
        foreach ($fs->getDirectory('/mods') as $entry) {
            if ($entry['file'] && !$entry['symlink'] && str_ends_with($entry['name'], '.jar') && $entry['size'] <= self::MAX_JAR) {
                $key = sha1(json_encode([$this->uuid, $entry['name'], $entry['size'], $entry['modified']]));
                $this->jars[] = ['key' => $key, 'name' => $entry['name'], 'size' => $entry['size'], 'spaces' => Cache::get("mm:spaces:$key")];
            }
        }
    }

    /** The unread mod that most likely contains one of the items: by its name, otherwise the smallest one. */
    private function next(array $ids): ?int
    {
        $plain = fn (string $text) => preg_replace('/[^a-z0-9]/', '', strtolower($text));
        $wanted = array_unique(array_map(fn ($id) => $plain(Str::before($id, ':')), $ids));
        $unread = array_filter($this->jars, fn ($jar) => $jar['spaces'] === null);
        uasort($unread, fn ($a, $b) => [!Str::contains($plain($a['name']), $wanted), $a['size']] <=> [!Str::contains($plain($b['name']), $wanted), $b['size']]);

        return array_key_first($unread);
    }

    private static function jar(string $key): string
    {
        return sys_get_temp_dir()."/mm-jar-$key";
    }

    /** @param  bool  $scan  Only its list of contents is of interest, unless it has one of the items */
    private function open(Server $server, int $index, bool $scan = false): ?ZipArchive
    {
        $key = $this->jars[$index]['key'];
        if (array_key_exists($key, $this->open)) {
            return $this->open[$key];
        }
        $path = self::jar($key);
        if (!is_file($path)) {
            if ($this->late()) {
                return null;
            }
            $part = $path.'.'.Str::random(8);
            $loaded = rescue(function () use ($server, $index, $part) {
                Http::daemon($server->node)->timeout(30)->withOptions(['sink' => $part, 'progress' => static function ($total, $received) {
                    if (max($total, $received) > self::MAX_JAR) {
                        throw new RuntimeException('Size');
                    }
                }])->get("/api/servers/$server->uuid/files/contents", ['file' => '/mods/'.$this->jars[$index]['name']])->throw();

                return true;
            }, false, false);
            if (!$loaded) {
                @unlink($part);
                $this->failed = true;
                $this->jars[$index]['spaces'] ??= [];

                return $this->open[$key] = null;
            }
            rename($part, $path);
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $zip = null;
        }
        $spaces = [];
        for ($i = 0; $zip && $i < min($zip->numFiles, 100000); $i++) {
            if (preg_match('~\Aassets/([a-z0-9_.-]+)/(?:items|models|textures|lang)/~', (string) $zip->getNameIndex($i), $match)) {
                $spaces[$match[1]] = true;
            }
        }
        $this->jars[$index]['spaces'] = array_map(strval(...), array_keys($spaces));
        Cache::put("mm:spaces:$key", $this->jars[$index]['spaces'], now()->addDays($zip ? 14 : 1));
        if ($scan && !array_intersect($this->jars[$index]['spaces'], array_map(fn ($id) => Str::before($id, ':'), $this->ids))) {
            $zip?->close();
            @unlink($path);

            return null;
        }
        @touch($path);

        return $this->open[$key] = $zip;
    }

    /** @return iterable<string> The file from every archive with this part of the assets */
    private function find(Server $server, string $path, int $limit): iterable
    {
        $space = explode('/', $path)[1];
        foreach ($this->jars as $index => $jar) {
            // Nothing on the server replaces the pictures of the game, because all servers share those.
            if (in_array($space, $jar['spaces'] ?? [], true) && ($space !== 'minecraft' || $jar['key'] === 'client')) {
                $zip = $this->open($server, $index);
                $entry = $zip?->statName($path);
                if ($entry && $entry['size'] <= $limit && is_string($data = $zip->getFromIndex($entry['index'], $limit))) {
                    yield $data;
                }
            }
        }
    }

    private function read(Server $server, string $path): ?string
    {
        foreach ($this->find($server, $path, 1048576) as $data) {
            return $data;
        }

        return null;
    }

    private function name(Server $server, string $id): ?string
    {
        [$space, $item] = explode(':', $id, 2);
        if (!isset($this->names[$space])) {
            $names = [];
            foreach ($this->find($server, "assets/$space/lang/en_us.json", 8388608) as $data) {
                $names += (array) json_decode($data, true);
            }
            if (!$names) {
                return null;
            }
            $this->names[$space] = $names;
        }
        $item = str_replace('/', '.', $item);
        $name = $this->names[$space]["item.$space.$item"] ?? $this->names[$space]["block.$space.$item"] ?? null;

        return is_string($name) ? mb_substr(preg_replace('/§./u', '', $name) ?? '', 0, 100) : null;
    }

    /** @return array<string, string> */
    private function parts(): array
    {
        $zip = $this->open['client'];
        $read = fn (string $path) => ItemModel::image($zip->getFromName("assets/minecraft/textures/$path.png", 1048576) ?: null);
        $parts = [];
        foreach (self::PARTS as $part => $paths) {
            foreach ($paths as $path) {
                if (!isset($parts[$part]) && $image = $read($path)) {
                    $parts[$part] = base64_encode(ItemModel::png($image));
                }
            }
        }
        if (($font = $read('font/ascii')) && imagesx($font) === 128) {
            $digits = ItemModel::canvas(80, 8);
            imagecopy($digits, $font, 0, 0, 0, 24, 80, 8);
            $parts['digits'] = base64_encode(ItemModel::png($digits));
        }
        if ($steve = $zip->getFromName('assets/minecraft/textures/entity/player/wide/steve.png', 65536)) {
            $parts['player'] = base64_encode((string) Players::body($steve));
        }

        return $parts;
    }

    /** Archives are only needed until their pictures are drawn. This includes the game and what aborted downloads left behind. */
    private function clean(): void
    {
        foreach (glob(sys_get_temp_dir().'/mm-*') ?: [] as $path) {
            if (filemtime($path) < time() - 86400) {
                @unlink($path);
            }
        }
    }
}
