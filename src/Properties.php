<?php

namespace MinecraftManager;

/** Reads and changes single values of a server.properties file. All other lines stay exactly as they are. */
final class Properties
{
    private const LINE = '/^([^\S\r\n]*)([^#!\s=:][^\s=:]*)([^\S\r\n]*[=:][^\S\r\n]*)([^\r\n]*)/m';

    /** @return array<string, string> */
    public static function parse(string $text): array
    {
        preg_match_all(self::LINE, $text, $lines, PREG_SET_ORDER);
        $values = [];
        foreach ($lines as $line) {
            $values[$line[2]] = preg_replace_callback('/\\\\(u[0-9a-fA-F]{4}(?:\\\\u[dD][c-fC-F][0-9a-fA-F]{2})?|.)/s', fn ($match) => match (true) {
                strlen($match[1]) >= 5 => mb_convert_encoding(hex2bin(str_replace(['\\u', 'u'], '', $match[1])), 'UTF-8', 'UTF-16BE'),
                $match[1] === 'n' => "\n",
                default => $match[1],
            }, $line[4]);
        }

        return $values;
    }

    /** @param array<string, string> $values */
    public static function replace(string $text, array $values): string
    {
        $encode = fn (string $value) => preg_replace_callback('/[^\x20-\x7e]/u',
            fn ($match) => '\\u'.implode('\\u', str_split(strtoupper(bin2hex(mb_convert_encoding($match[0], 'UTF-16BE', 'UTF-8'))), 4)),
            str_replace(['\\', "\r", "\n"], ['\\\\', '', '\\n'], $value));
        // Newlines are already escaped above, so the callback only sees characters outside ASCII.
        $text = preg_replace_callback(self::LINE, function ($line) use (&$values, $encode) {
            if (!array_key_exists($line[2], $values)) {
                return $line[0];
            }
            $value = $encode($values[$line[2]]);
            unset($values[$line[2]]);

            return $line[1].$line[2].$line[3].$value;
        }, $text);
        foreach ($values as $key => $value) {
            $text .= ($text === '' || str_ends_with($text, "\n") ? '' : "\n")."$key=".$encode($value)."\n";
        }

        return $text;
    }
}
