<?php

// Keep in sync with api-employee-self-service/app/Support/FileStorage.php (only config('file_storage.*') differs in meaning:
// "other" is api-employee-self-service here and hris-backend there).

namespace App\Support;

/**
 * Where uploaded files live. The folders come from .env only, so production can point them to a file server:
 * - FILE_STORAGE_PATH: this API's own uploads (empty = storage/ of this app)
 * - the other API's folder (read only), see config/file_storage.php
 *
 * The database keeps paths relative to these folders (e.g. "medical/2026/12/x.png"). Old rows may still hold an absolute path
 * from the machine that saved them ("/var/www/api/storage/izin/..."): resolve() finds such a file again under the configured
 * folders by the part after "/storage/", so moving the files to another server does not break them.
 */
final class FileStorage
{
    /** This API's upload folder, without a trailing slash. */
    public static function root(): string
    {
        $root = trim((string) config('file_storage.root'));

        return rtrim($root !== '' ? $root : storage_path(), '/\\');
    }

    /** Absolute path of a path relative to root(). */
    public static function path(string $relative = ''): string
    {
        $relative = ltrim($relative, '/\\');

        return $relative === '' ? self::root() : self::root().'/'.$relative;
    }

    /** Folders a stored path may be read from: this API's folder, then the other API's (when configured). */
    public static function readRoots(): array
    {
        $roots = [self::root(), trim((string) config('file_storage.other_root'))];

        return array_values(array_unique(array_filter(array_map(
            fn (string $root) => $root === '' ? false : realpath($root),
            $roots
        ))));
    }

    /** Path to save in the database for a file written under root(). */
    public static function relative(string $absolute): string
    {
        $root = self::root().'/';

        return str_starts_with($absolute, $root) ? substr($absolute, strlen($root)) : $absolute;
    }

    /**
     * Absolute path of a stored file that is on disk inside one of $roots (default readRoots()), or null.
     * Relative paths are looked up under each root; absolute paths must lie inside a root, or (old rows from another machine)
     * are looked up again by the part after the last "/storage/".
     */
    public static function resolve(string $stored, ?array $roots = null): ?string
    {
        $stored = trim($stored);
        if ($stored === '' || str_contains($stored, "\0")) {
            return null;
        }
        $roots ??= self::readRoots();

        $relatives = [];
        if (str_starts_with($stored, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $stored)) {
            $real = realpath($stored);
            if ($real && is_file($real) && self::inside($real, $roots)) {
                return $real;
            }
            $normal = str_replace('\\', '/', $stored);
            $at = strrpos($normal, '/storage/');
            if ($at === false) {
                return null;
            }
            $relatives[] = substr($normal, $at + strlen('/storage/'));
        } else {
            $relatives[] = $stored;
        }

        foreach ($relatives as $relative) {
            foreach ($roots as $root) {
                $real = realpath($root.'/'.ltrim($relative, '/'));
                if ($real && is_file($real) && self::inside($real, $roots)) {
                    return $real;
                }
            }
        }

        return null;
    }

    /** Delete a stored file of this API's folder (relative or absolute inside it); missing files are ignored. */
    public static function delete(?string $stored): void
    {
        if (! $stored) {
            return;
        }
        $own = realpath(self::root());
        $file = $own ? self::resolve($stored, [$own]) : null;
        if ($file) {
            @unlink($file);
        }
    }

    private static function inside(string $real, array $roots): bool
    {
        foreach ($roots as $root) {
            if (str_starts_with($real, rtrim($root, '/\\').DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
