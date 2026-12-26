<?php

namespace MinecraftManager;

use DomainException;

/** A refusal with a reason for the user. It keeps the key, because the queue does not know the language of the reader. */
final class Problem extends DomainException
{
    public function __construct(private readonly string $key, private readonly array $replace = [])
    {
        parent::__construct(self::text($this->data()));
    }

    /** @return array{key: string, replace: array} */
    public function data(): array
    {
        return ['key' => $this->key, 'replace' => $this->replace];
    }

    /** @param  array|string|null  $data  Older entries hold the finished sentence */
    public static function text(array|string|null $data): ?string
    {
        return is_array($data) ? trans('minecraft-manager::errors.'.$data['key'],
            array_map(fn ($value) => is_array($value) ? self::text($value) : $value, $data['replace'])) : $data;
    }
}
