<?php

namespace App\Support;

final class OwnedMediaPath
{
    public static function allows(mixed $path, string $prefix): bool
    {
        if (!is_string($path) || $prefix === '' || !str_starts_with($path, $prefix.'/')) {
            return false;
        }
        $name = substr($path, strlen($prefix) + 1);
        // Only a single generated filename below the exact owner directory.
        return preg_match('/\A[A-Za-z0-9_-]+\.[A-Za-z0-9]{1,12}\z/D', $name) === 1;
    }
}
