<?php

declare(strict_types=1);

namespace Tests\Concurrency\Support;

use RuntimeException;

/**
 * Minimal --key=value argument parser for the harness entry points.
 */
final class Cli
{
    /**
     * @param  array<int, string>  $argv
     * @return array<string, string>
     */
    public static function options(array $argv): array
    {
        $options = [];

        foreach (array_slice($argv, 1) as $argument) {
            if (! str_starts_with($argument, '--')) {
                continue;
            }

            $pair = explode('=', substr($argument, 2), 2);
            $options[$pair[0]] = $pair[1] ?? '1';
        }

        return $options;
    }

    /**
     * @param  array<string, string>  $options
     * @param  array<int, string>  $keys
     * @return array<string, string>
     */
    public static function requireOptions(array $options, array $keys): array
    {
        $missing = array_values(array_filter($keys, fn (string $key): bool => ! isset($options[$key])));

        if ($missing !== []) {
            throw new RuntimeException('Opsi wajib tidak ada: --'.implode(', --', $missing));
        }

        return $options;
    }

    /**
     * @param  array<string, string>  $options
     */
    public static function intOption(array $options, string $key, int $default): int
    {
        if (! isset($options[$key]) || ! is_numeric($options[$key])) {
            return $default;
        }

        return (int) $options[$key];
    }
}
