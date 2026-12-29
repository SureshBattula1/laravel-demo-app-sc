<?php

namespace App\Support;

/**
 * Stored public-disk paths only. Boolean false, "0", and similar junk
 * must never be treated as a photo filename.
 */
final class PublicMediaPath
{
    public static function normalize(mixed $value): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        $path = trim((string) $value);
        if ($path === '') {
            return null;
        }

        $lower = strtolower($path);
        if (in_array($lower, ['0', 'null', 'false', 'undefined', 'nan'], true)) {
            return null;
        }

        if (preg_match('/^\d+$/', $path) === 1) {
            return null;
        }

        return $path;
    }
}
