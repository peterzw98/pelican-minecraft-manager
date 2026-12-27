<?php

namespace MinecraftManager;

use Closure;
use GdImage;
use RuntimeException;
use Throwable;

/**
 * Draws an item the way the inventory of the game shows it, from the models and textures in the game or a mod.
 * The files may come from the owner of a server, so sizes and the amount of work are limited.
 */
final class ItemModel
{
    private const SIZE = 64;
    private const GRID = 128;
    private const MAX_PIXELS = 3000000;

    private const SHADE = ['up' => 1, 'down' => .5, 'north' => .8, 'south' => .8, 'west' => .6, 'east' => .6];

    private const GRASS = 0x7CBD6B;

    /** Colors that the game applies itself before version 1.21.4, where they moved into the item files. */
    private const TINTS = ['leather_helmet' => 0xA06540, 'leather_chestplate' => 0xA06540, 'leather_leggings' => 0xA06540, 'leather_boots' => 0xA06540,
        'grass_block' => self::GRASS, 'grass' => self::GRASS, 'short_grass' => self::GRASS, 'tall_grass' => self::GRASS, 'fern' => self::GRASS, 'large_fern' => self::GRASS,
        'oak_leaves' => 0x48B518, 'jungle_leaves' => 0x48B518, 'acacia_leaves' => 0x48B518, 'dark_oak_leaves' => 0x48B518, 'vine' => 0x48B518,
        'spruce_leaves' => 0x619961, 'birch_leaves' => 0x80A755, 'mangrove_leaves' => 0x92C648, 'lily_pad' => 0x71C35C,
        'potion' => 0x385DC6, 'splash_potion' => 0x385DC6, 'lingering_potion' => 0x385DC6];

    /**
     * Some items have a texture but no model, because the game builds them in its code. Each part has the way its
     * texture is laid out, its corners and the place in the texture. A last value marks parts that take on a color.
     */
    private const BUILT = [
        'chest' => [['upright', [1, 0, 1], [15, 10, 15], 0, 19], ['upright', [1, 9, 1], [15, 14, 15], 0, 0], ['upright', [7, 7, 15], [9, 11, 16], 0, 0]],
        'shulker_box' => [['turned', [0, 0, 0], [16, 8, 16], 0, 28], ['turned', [0, 4, 0], [16, 16, 16], 0, 0]],
        'shield' => [['turned', [-6, -11, 1], [6, 11, 2], 0, 0], ['turned', [-1, -3, -5], [1, 3, 1], 26, 0]],
        'head' => [['turned', [4, 0, 4], [12, 8, 12], 0, 0]],
        'bed' => [['lying', [0, 3, 0], [16, 9, 16], 0, 0], ['lying', [0, 3, -16], [16, 9, 0], 0, 22], ['turned', [0, 0, 13], [3, 3, 16], 50, 6], ['turned', [13, 0, 13], [16, 3, 16], 50, 18],
            ['turned', [0, 0, -16], [3, 3, -13], 50, 0], ['turned', [13, 0, -16], [16, 3, -13], 50, 12]],
        'banner' => [['turned', [22 / 3, 0, 22 / 3], [26 / 3, 28, 26 / 3], 44, 0], ['turned', [4 / 3, 28, 22 / 3], [44 / 3, 88 / 3, 26 / 3], 0, 42],
            ['turned', [4 / 3, 8 / 3, 26 / 3], [44 / 3, 88 / 3, 28 / 3], 0, 0, true]],
    ];

    /** Texture and its height */
    private const HEADS = ['skeleton' => ['skeleton/skeleton', 32], 'wither_skeleton' => ['skeleton/wither_skeleton', 32], 'creeper' => ['creeper/creeper', 32],
        'zombie' => ['zombie/zombie', 64], 'player' => ['player/wide/steve', 64]];

    private const DYES = ['white' => 0xF9FFFE, 'orange' => 0xF9801D, 'magenta' => 0xC74EBD, 'light_blue' => 0x3AB3DA, 'yellow' => 0xFED83D, 'lime' => 0x80C71F, 'pink' => 0xF38BAA, 'gray' => 0x474F52,
        'light_gray' => 0x9D9D97, 'cyan' => 0x169C9C, 'purple' => 0x8932B8, 'blue' => 0x3C44AA, 'brown' => 0x835432, 'green' => 0x5E7C16, 'red' => 0xB02E26, 'black' => 0x1D1D21];

    private int $pixels = 0;

    /** @param  Closure(string): ?string  $read  Content of a file such as assets/minecraft/models/item/stick.json */
    public function __construct(private readonly Closure $read) {}

    /** Path of a file in the assets, or null if the name is not a valid one. */
    public static function path(mixed $id, string $folder, string $type): ?string
    {
        if (!is_string($id) || strlen($id) > 200 || str_contains($id, '..') || !preg_match('~\A(?:([a-z0-9_.-]+):)?([a-z0-9_./-]+)\z~', $id, $match)) {
            return null;
        }

        return 'assets/'.($match[1] ?: 'minecraft')."/$folder/$match[2].$type";
    }

    public function exists(string $id): bool
    {
        return ($this->load($id, 'items') ?? $this->load(str_replace(':', ':item/', $id), 'models')) !== null;
    }

    /** PNG image, or null for items that the game draws with special code. */
    public function draw(string $id): ?string
    {
        try {
            $this->pixels = 0;
            $tints = array_filter([self::TINTS[str_replace('minecraft:', '', $id)] ?? null]);
            $model = str_replace(':', ':item/', $id);
            if ($definition = $this->load($id, 'items')) {
                [$parts, $tints, $built] = self::choose($definition['model'] ?? null);
            } else {
                [$parts, $built] = [[[$model, [0, 0, 0]]], self::named($id)];
            }
            [$textures, $elements, $view] = $this->join($parts);
            if (!$elements && $built) {
                [$elements, $tints] = $this->built($built);
            }

            return $elements ? $this->solid($textures, $elements, $view, $tints) : $this->flat($textures, $tints);
        } catch (Throwable) {
            return null;
        }
    }

    private function load(mixed $id, string $folder): ?array
    {
        $path = self::path($id, $folder, 'json');
        $data = $path === null ? null : json_decode(($this->read)($path) ?? '', true, 32);

        return is_array($data) ? $data : null;
    }

    /** Before version 1.21.4 only the name tells how the game builds an item. The result looks like the newer files. */
    private static function named(string $id): ?array
    {
        if (!preg_match('/\Aminecraft:(?:([a-z_]+)_)?(chest|shulker_box|bed|banner|head|skull|shield)\z/', $id, $match)) {
            return null;
        }
        [, $name, $type] = $match;

        return match ($type) {
            'chest' => ['type' => $type, 'texture' => $name ?: 'normal'],
            'shulker_box' => ['type' => $type, 'texture' => $name ? "shulker_$name" : 'shulker'],
            'head', 'skull' => ['type' => 'head', 'kind' => $name],
            default => ['type' => $type, 'texture' => $name, 'color' => $name],
        };
    }

    /**
     * The files list variants for example for a used or charged item. The inventory shows the plain one.
     *
     * @return array{array<array{mixed, array}>, array, ?array} Models with their position, colors, and what the game builds itself
     */
    private static function choose(mixed $model): array
    {
        for ($i = 0; is_array($model) && $i < 16; $i++) {
            $type = str_replace('minecraft:', '', (string) ($model['type'] ?? ''));
            if ($type === 'model') {
                return [[[$model['model'] ?? null, $model['transformation']['translation'] ?? [0, 0, 0]]], array_map(fn ($tint) => match (true) {
                    is_int($tint['value'] ?? null) => $tint['value'] & 0xFFFFFF,
                    is_int($tint['default'] ?? null) => $tint['default'] & 0xFFFFFF,
                    str_ends_with($tint['type'] ?? '', 'grass') => self::GRASS,
                    default => null,
                }, $model['tints'] ?? []), null];
            }
            if ($type === 'special') {
                return [[[$model['base'] ?? null, [0, 0, 0]]], [], $model['model'] ?? null];
            }
            if ($type === 'composite') {
                $all = array_map(self::choose(...), array_slice($model['models'] ?? [], 0, 8));

                return [array_merge(...array_column($all, 0)), $all[0][1] ?? [], $all[0][2] ?? null];
            }
            $shown = array_filter($model['cases'] ?? [], fn ($case) => in_array('gui', (array) ($case['when'] ?? []), true));
            $model = match ($type) {
                'condition' => $model['on_false'] ?? null,
                'select' => reset($shown)['model'] ?? $model['fallback'] ?? $model['cases'][0]['model'] ?? null,
                'range_dispatch' => $model['fallback'] ?? $model['entries'][0]['model'] ?? null,
                default => null,
            };
        }

        return [[], [], null];
    }

    /**
     * Elements and colors for something the game builds itself.
     *
     * @return array{?array, array}
     */
    private function built(array $what): array
    {
        $type = str_replace('minecraft:', '', $what['type'] ?? '');
        if ($type === 'player_head') {
            [$type, $what] = ['head', ['kind' => 'player']];
        }
        [$space, $name] = str_contains($what['texture'] ?? '', ':') ? explode(':', $what['texture'], 2) : ['minecraft', $what['texture'] ?? ''];
        [$head, $high] = self::HEADS[$what['kind'] ?? ''] ?? [null, 64];
        // Some textures moved to a folder of their own later.
        $texture = collect(match ($type) {
            'chest', 'bed' => ["$type/$name"],
            'shulker_box' => ["shulker/$name"],
            'shield' => ['shield/shield_base_nopattern', 'shield_base_nopattern'],
            'banner' => ['banner/banner_base', 'banner_base'],
            'head' => $head ? [$head] : [],
            default => [],
        })->map(fn ($path) => "$space:entity/$path")->first(fn ($id) => ($path = self::path($id, 'textures', 'png')) && ($this->read)($path) !== null);
        if (!$texture) {
            return [null, []];
        }
        // Banners are built larger and then shrunk.
        $unit = $type === 'banner' ? 1.5 : 1;
        $elements = [];
        foreach (self::BUILT[$type] as $part) {
            [$layout, $from, $to, $u, $v] = $part;
            [$width, $height, $depth] = array_map(fn ($a, $b) => (int) round(($b - $a) * $unit), $from, $to);
            if ($layout === 'lying') {
                [$height, $depth] = [$depth, $height];
            }
            // The sides lie next to each other: west, north, east and south, with down and up above them.
            [$a, $b, $c, $d, $e] = [$u, $u + $depth, $u + $depth + $width, $u + 2 * $depth + $width, $u + 2 * $depth + 2 * $width];
            [$top, $middle, $bottom] = [$v, $v + $depth, $v + $depth + $height];
            $areas = match ($layout) {
                'turned' => ['up' => [$b, $top, $c, $middle], 'south' => [$b, $middle, $c, $bottom], 'north' => [$d, $middle, $e, $bottom], 'west' => [$a, $middle, $b, $bottom], 'east' => [$c, $middle, $d, $bottom]],
                'upright' => ['up' => [$c, $middle, $c + $width, $top], 'south' => [$e, $bottom, $d, $middle], 'north' => [$c, $bottom, $b, $middle], 'west' => [$b, $bottom, $a, $middle], 'east' => [$d, $bottom, $c, $middle]],
                'lying' => ['up' => [$c, $bottom, $b, $middle], 'south' => [$c, $middle, $b, $top], 'north' => [$c, $middle, $c + $width, $top], 'west' => [$c, $middle, $d, $bottom], 'east' => [$a, $middle, $b, $bottom]],
            };
            $faces = [];
            foreach ($areas as $side => [$x, $y, $X, $Y]) {
                $faces[$side] = ['texture' => $texture, 'uv' => [$x / 4, $y * 16 / $high, $X / 4, $Y * 16 / $high],
                    'rotation' => $layout === 'lying' ? ['west' => 90, 'east' => 270][$side] ?? 0 : 0] + (isset($part[5]) ? ['tintindex' => 0] : []);
            }
            $elements[] = compact('from', 'to', 'faces');
        }

        return [$elements, [self::DYES[$what['color'] ?? ''] ?? null]];
    }

    /** Puts the models of an item together. Each one keeps its own textures. */
    private function join(array $parts): array
    {
        $all = $view = [];
        $solid = null;
        foreach ($parts as $i => [$id, $move]) {
            [$textures, $elements, $gui] = $this->model($id);
            $view = $view ?: $gui;
            if (count($parts) === 1) {
                return [$textures, $elements, $view];
            }
            foreach ($textures as $name => $value) {
                $all["$i:$name"] = is_string($value) && str_starts_with($value, '#') ? "#$i:".substr($value, 1) : $value;
            }
            foreach ($elements ?? [] as $element) {
                $element['faces'] = array_intersect_key($element['faces'] ?? [], self::SHADE);
                foreach ($element['faces'] as $side => $face) {
                    $element['faces'][$side] = ['texture' => "#$i:".ltrim($face['texture'] ?? '', '#')] + $face + ['uv' => self::side($side, $element['from'], $element['to'])[1]];
                }
                foreach (['from', 'to'] as $corner) {
                    $element[$corner] = array_map(fn ($value, $by) => $value + $by * 16, $element[$corner], $move);
                }
                if (isset($element['rotation']['origin'])) {
                    $element['rotation']['origin'] = array_map(fn ($value, $by) => $value + $by * 16, $element['rotation']['origin'], $move);
                }
                $solid[] = $element;
            }
        }

        return $solid ? [$all, $solid, $view] : $this->model($parts[0][0] ?? null);
    }

    /** Collects a model and what it inherits. */
    private function model(mixed $id): array
    {
        $textures = [];
        $elements = $view = null;
        for ($i = 0; $i < 16 && ($model = $this->load($id, 'models')); $i++) {
            $textures += $model['textures'] ?? [];
            $elements ??= $model['elements'] ?? null;
            $view ??= $model['display']['gui'] ?? null;
            $id = $model['parent'] ?? null;
        }

        return [$textures, $elements, $view ?? []];
    }

    /** Reads an image and keeps the first picture of an animation. */
    public static function image(?string $data): ?GdImage
    {
        $size = $data === null ? false : @getimagesizefromstring($data);
        if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] > 1024 || $size[0] * $size[1] > 2097152 || !($image = @imagecreatefromstring($data))) {
            return null;
        }
        imagepalettetotruecolor($image);

        return $size[1] > $size[0] ? imagecrop($image, ['x' => 0, 'y' => 0, 'width' => $size[0], 'height' => $size[0]]) : $image;
    }

    public static function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagefill($image, 0, 0, 0x7F000000);
        imagesavealpha($image, true);

        return $image;
    }

    public static function png(GdImage $image): string
    {
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    private function texture(array $textures, mixed $name): ?GdImage
    {
        for ($i = 0; $i < 16; $i++) {
            $name = is_array($name) ? $name['sprite'] ?? null : $name;
            // Some models leave out the sign in front of a reference.
            if (!is_string($name) || (!str_starts_with($name, '#') && !isset($textures[$name]))) {
                break;
            }
            $name = $textures[ltrim($name, '#')] ?? null;
        }
        $path = self::path($name, 'textures', 'png');

        return $path === null ? null : self::image(($this->read)($path));
    }

    private static function shade(int $color, float $light, ?int $tint): int
    {
        $tint ??= 0xFFFFFF;
        $part = fn (int $shift) => (int) (($color >> $shift & 255) * ($tint >> $shift & 255) / 255 * $light) << $shift;

        return ($color & 0x7F000000) | $part(16) | $part(8) | $part(0);
    }

    private function flat(array $textures, array $tints): ?string
    {
        $result = null;
        for ($layer = 0; $layer < 8 && isset($textures["layer$layer"]); $layer++) {
            if (!$image = $this->texture($textures, "#layer$layer")) {
                continue;
            }
            $size = imagesx($image);
            if (isset($tints[$layer]) && $size <= 256) {
                imagealphablending($image, false);
                for ($y = 0; $y < imagesy($image); $y++) {
                    for ($x = 0; $x < $size; $x++) {
                        imagesetpixel($image, $x, $y, self::shade(imagecolorat($image, $x, $y), 1, $tints[$layer]));
                    }
                }
            }
            $result ??= self::canvas(self::SIZE, self::SIZE);
            imagealphablending($result, true);
            imagecopyresized($result, $image, 0, 0, 0, 0, self::SIZE, self::SIZE, $size, imagesy($image));
        }

        return $result ? self::png($result) : null;
    }

    /** @return array<array<float>> Matrix of a rotation in degrees */
    private static function rotation(float $angle, string $axis): array
    {
        [$c, $s] = [cos(deg2rad($angle)), sin(deg2rad($angle))];

        return match ($axis) {
            'x' => [[1, 0, 0], [0, $c, -$s], [0, $s, $c]],
            'y' => [[$c, 0, $s], [0, 1, 0], [-$s, 0, $c]],
            'z' => [[$c, -$s, 0], [$s, $c, 0], [0, 0, 1]],
        };
    }

    private static function turn(array $matrix, array $point): array
    {
        return array_map(fn ($row) => $row[0] * $point[0] + $row[1] * $point[1] + $row[2] * $point[2], $matrix);
    }

    /** Corners of a side and the part of the texture on it, unless the model names another one. */
    private static function side(string $side, array $a, array $b): array
    {
        [[$x, $y, $z], [$X, $Y, $Z]] = [$a, $b];

        return match ($side) {
            'down' => [[[$x, $y, $Z], [$x, $y, $z], [$X, $y, $z], [$X, $y, $Z]], [$x, 16 - $Z, $X, 16 - $z]],
            'up' => [[[$x, $Y, $z], [$x, $Y, $Z], [$X, $Y, $Z], [$X, $Y, $z]], [$x, $z, $X, $Z]],
            'north' => [[[$X, $Y, $z], [$X, $y, $z], [$x, $y, $z], [$x, $Y, $z]], [16 - $X, 16 - $Y, 16 - $x, 16 - $y]],
            'south' => [[[$x, $Y, $Z], [$x, $y, $Z], [$X, $y, $Z], [$X, $Y, $Z]], [$x, 16 - $Y, $X, 16 - $y]],
            'west' => [[[$x, $Y, $z], [$x, $y, $z], [$x, $y, $Z], [$x, $Y, $Z]], [$z, 16 - $Y, $Z, 16 - $y]],
            'east' => [[[$X, $Y, $Z], [$X, $y, $Z], [$X, $y, $z], [$X, $Y, $z]], [16 - $Z, 16 - $Y, 16 - $z, 16 - $y]],
        };
    }

    private function solid(array $textures, array $elements, array $view, array $tints): ?string
    {
        $grid = self::canvas(self::GRID, self::GRID);
        $near = $images = [];
        $drawn = false;
        [$scale, $move] = [$view['scale'] ?? [1, 1, 1], $view['translation'] ?? [0, 0, 0]];
        [$rx, $ry, $rz] = array_map(self::rotation(...), $view['rotation'] ?? [0, 0, 0], ['x', 'y', 'z']);
        foreach (array_slice($elements, 0, 512) as $element) {
            foreach (array_intersect_key($element['faces'] ?? [], self::SHADE) as $side => $face) {
                $name = $face['texture'] ?? '';
                $image = $images[$name] ??= $this->texture($textures, $name) ?? false;
                if (!$image) {
                    continue;
                }
                [$corners, $area] = self::side($side, $element['from'], $element['to']);
                [$u, $v, $U, $V] = $face['uv'] ?? $area;
                $on = [[$u, $v], [$u, $V], [$U, $V], [$U, $v]];
                $points = [];
                foreach ($corners as $i => $point) {
                    $turn = $element['rotation'] ?? [];
                    if (isset($turn['axis'], $turn['angle'], $turn['origin'])) {
                        $point = self::turn(self::rotation($turn['angle'], $turn['axis']), array_map(fn ($p, $o) => $p - $o, $point, $turn['origin']));
                        $wide = ($turn['rescale'] ?? false) ? 1 / cos(deg2rad($turn['angle'])) : 1;
                        $point = array_map(fn ($p, $o, $axis) => $p * ($axis === $turn['axis'] ? 1 : $wide) + $o, $point, $turn['origin'], ['x', 'y', 'z']);
                    }
                    $point = array_map(fn ($p, $s) => ($p / 16 - .5) * $s, $point, $scale);
                    $point = self::turn($rx, self::turn($ry, self::turn($rz, $point)));
                    $points[] = [($point[0] + $move[0] / 16 + .5) * self::GRID, (.5 - $point[1] - $move[1] / 16) * self::GRID, $point[2],
                        ...$on[($i + intdiv($face['rotation'] ?? 0, 90)) % 4]];
                }
                $tint = isset($face['tintindex']) ? $tints[$face['tintindex']] ?? null : null;
                foreach ([[0, 1, 2], [0, 2, 3]] as [$a, $b, $c]) {
                    $drawn = $this->triangle($grid, $near, $image, $points[$a], $points[$b], $points[$c], self::SHADE[$side], $tint) || $drawn;
                }
            }
        }
        if (!$drawn) {
            return null;
        }
        $result = self::canvas(self::SIZE, self::SIZE);
        imagecopyresampled($result, $grid, 0, 0, 0, 0, self::SIZE, self::SIZE, self::GRID, self::GRID);

        return self::png($result);
    }

    private function triangle(GdImage $grid, array &$near, GdImage $image, array $a, array $b, array $c, float $light, ?int $tint): bool
    {
        $area = ($b[1] - $c[1]) * ($a[0] - $c[0]) + ($c[0] - $b[0]) * ($a[1] - $c[1]);
        if (abs($area) < 1e-6) {
            return false;
        }
        [$width, $height] = [imagesx($image), imagesy($image)];
        [$left, $right] = [(int) max(0, min($a[0], $b[0], $c[0])), (int) min(self::GRID - 1, max($a[0], $b[0], $c[0]))];
        [$top, $bottom] = [(int) max(0, min($a[1], $b[1], $c[1])), (int) min(self::GRID - 1, max($a[1], $b[1], $c[1]))];
        if (($this->pixels += max(0, $right - $left + 1) * max(0, $bottom - $top + 1)) > self::MAX_PIXELS) {
            throw new RuntimeException('Too complex');
        }
        $drawn = false;
        for ($y = $top; $y <= $bottom; $y++) {
            for ($x = $left; $x <= $right; $x++) {
                $i = (($b[1] - $c[1]) * ($x + .5 - $c[0]) + ($c[0] - $b[0]) * ($y + .5 - $c[1])) / $area;
                $j = (($c[1] - $a[1]) * ($x + .5 - $c[0]) + ($a[0] - $c[0]) * ($y + .5 - $c[1])) / $area;
                $k = 1 - $i - $j;
                if ($i < -1e-9 || $j < -1e-9 || $k < -1e-9) {
                    continue;
                }
                $depth = $i * $a[2] + $j * $b[2] + $k * $c[2];
                $at = $y * self::GRID + $x;
                if ($depth <= ($near[$at] ?? -INF)) {
                    continue;
                }
                $color = imagecolorat($image, max(0, min($width - 1, (int) (($i * $a[3] + $j * $b[3] + $k * $c[3]) / 16 * $width))),
                    max(0, min($height - 1, (int) (($i * $a[4] + $j * $b[4] + $k * $c[4]) / 16 * $height))));
                if ($color >> 24 > 114) {
                    continue;
                }
                $near[$at] = $depth;
                imagesetpixel($grid, $x, $y, self::shade($color, $light, $tint));
                $drawn = true;
            }
        }

        return $drawn;
    }
}
