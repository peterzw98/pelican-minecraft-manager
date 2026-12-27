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
     * Chests and shulker boxes have a texture but no model, because the game builds them in its code.
     * Each part has its corners and the place of its texture. The game turns shulker boxes upside down.
     */
    private const BUILT = [
        'chest' => ['folder' => 'chest', 'turned' => false, 'parts' => [[[1, 0, 1], [15, 10, 15], 0, 19], [[1, 9, 1], [15, 14, 15], 0, 0], [[7, 7, 15], [9, 11, 16], 0, 0]]],
        'shulker_box' => ['folder' => 'shulker', 'turned' => true, 'parts' => [[[0, 0, 0], [16, 8, 16], 0, 28], [[0, 4, 0], [16, 16, 16], 0, 0]]],
    ];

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
            // Before version 1.21.4 only the name tells which texture belongs to it.
            $built = match (true) {
                (bool) preg_match('/\Aminecraft:(?:(trapped|ender)_)?chest\z/', $id, $match) => ['type' => 'chest', 'texture' => $match[1] ?? 'normal'],
                (bool) preg_match('/\Aminecraft:(?:([a-z_]+)_)?shulker_box\z/', $id, $match) => ['type' => 'shulker_box', 'texture' => isset($match[1]) ? "shulker_$match[1]" : 'shulker'],
                default => null,
            };
            if ($definition = $this->load($id, 'items')) {
                [$model, $tints, $built] = self::choose($definition['model'] ?? null);
            }
            [$textures, $elements, $view] = $this->model($model);
            $elements ??= self::built($built);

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

    /** The files list variants for example for a used or charged item. The inventory shows the plain one. */
    private static function choose(mixed $model): array
    {
        for ($i = 0; is_array($model) && $i < 16; $i++) {
            $type = str_replace('minecraft:', '', (string) ($model['type'] ?? ''));
            if ($type === 'model') {
                return [$model['model'] ?? null, array_map(fn ($tint) => match (true) {
                    is_int($tint['value'] ?? null) => $tint['value'] & 0xFFFFFF,
                    is_int($tint['default'] ?? null) => $tint['default'] & 0xFFFFFF,
                    str_ends_with($tint['type'] ?? '', 'grass') => self::GRASS,
                    default => null,
                }, $model['tints'] ?? []), null];
            }
            if ($type === 'special') {
                return [$model['base'] ?? null, [], $model['model'] ?? null];
            }
            $model = match ($type) {
                'condition' => $model['on_false'] ?? null,
                'select' => $model['fallback'] ?? $model['cases'][0]['model'] ?? null,
                'range_dispatch' => $model['fallback'] ?? $model['entries'][0]['model'] ?? null,
                'composite' => $model['models'][0] ?? null,
                default => null,
            };
        }

        return [null, [], null];
    }

    /** Elements for something the game builds itself. */
    private static function built(?array $what): ?array
    {
        $plan = self::BUILT[str_replace('minecraft:', '', $what['type'] ?? '')] ?? null;
        if (!$plan) {
            return null;
        }
        $texture = preg_replace('~\A(?:([^:]*:))?~', "$1entity/$plan[folder]/", $what['texture'] ?? '', 1);
        $elements = [];
        foreach ($plan['parts'] as [$from, $to, $u, $v]) {
            [$width, $height, $depth] = array_map(fn ($a, $b) => $b - $a, $from, $to);
            // The sides lie next to each other: west, north, east and south, with down and up above them.
            [$a, $b, $c, $d, $e] = [$u, $u + $depth, $u + $depth + $width, $u + 2 * $depth + $width, $u + 2 * $depth + 2 * $width];
            [$top, $middle, $bottom] = [$v, $v + $depth, $v + $depth + $height];
            $areas = $plan['turned']
                ? ['up' => [$b, $top, $c, $middle], 'south' => [$b, $middle, $c, $bottom], 'north' => [$d, $middle, $e, $bottom], 'west' => [$a, $middle, $b, $bottom], 'east' => [$c, $middle, $d, $bottom]]
                : ['up' => [$c, $middle, $c + $width, $top], 'south' => [$e, $bottom, $d, $middle], 'north' => [$c, $bottom, $b, $middle], 'west' => [$b, $bottom, $a, $middle], 'east' => [$d, $bottom, $c, $middle]];
            $elements[] = ['from' => $from, 'to' => $to, 'faces' => array_map(fn ($area) => ['texture' => $texture, 'uv' => array_map(fn ($value) => $value / 4, $area)], $areas)];
        }

        return $elements;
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
