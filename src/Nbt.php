<?php

namespace MinecraftManager;

use RuntimeException;

/** Reads the binary format of level.dat and player files. Read-only and limited, because the files belong to the server owner. */
final class Nbt
{
    private const MAX = 16777216;

    private int $at = 0;
    private int $tags = 0;

    private function __construct(private readonly string $data) {}

    public static function read(string $file): array
    {
        $data = str_starts_with($file, "\x1f\x8b") ? @gzdecode($file, self::MAX) : $file;
        if ($data === false || strlen($data) > self::MAX) {
            throw new RuntimeException('Unreadable or too large');
        }
        $reader = new self($data);
        if ($reader->int(1) !== 10) {
            throw new RuntimeException('Not a compound');
        }
        $reader->take($reader->int(2));

        return $reader->value(10, 0);
    }

    private function take(int $length): string
    {
        if ($length < 0 || $this->at + $length > strlen($this->data)) {
            throw new RuntimeException('Truncated');
        }
        $this->at += $length;

        return substr($this->data, $this->at - $length, $length);
    }

    private function int(int $bytes): int
    {
        return (int) hexdec(bin2hex($this->take($bytes)));
    }

    private function signed(int $bytes): int
    {
        $raw = $this->take($bytes);

        return $bytes === 8 ? unpack('J', $raw)[1] : (($value = (int) hexdec(bin2hex($raw))) >= 1 << ($bytes * 8 - 1) ? $value - (1 << ($bytes * 8)) : $value);
    }

    private function value(int $type, int $depth): mixed
    {
        if ($depth > 64 || ++$this->tags > 500000) {
            throw new RuntimeException('Too complex');
        }
        switch ($type) {
            case 1: return $this->signed(1);
            case 2: return $this->signed(2);
            case 3: return $this->signed(4);
            case 4: return $this->signed(8);
            case 5: return unpack('G', $this->take(4))[1];
            case 6: return unpack('E', $this->take(8))[1];
            case 7: return $this->take($this->signed(4));
            case 8: return mb_scrub($this->take($this->int(2)), 'UTF-8');
            case 9:
                $child = $this->int(1);
                $count = $this->signed(4);
                $list = [];
                for ($i = 0; $i < $count; $i++) {
                    $list[] = $this->value($child, $depth + 1);
                }

                return $list;
            case 10:
                $compound = [];
                while ($child = $this->int(1)) {
                    $name = mb_scrub($this->take($this->int(2)), 'UTF-8');
                    $compound[$name] = $this->value($child, $depth + 1);
                }

                return $compound;
            // Number arrays hold UUIDs and map data, which nothing here shows. Only their length matters.
            case 11: return bin2hex($this->take($this->signed(4) * 4));
            case 12: return bin2hex($this->take($this->signed(4) * 8));
        }
        throw new RuntimeException('Unknown tag');
    }
}
