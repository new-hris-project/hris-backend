<?php

namespace App\Services;

// Whether a stored booking / ticket path is really on disk. HRIS keeps these files in its own folder (FILE_STORAGE_PATH).
// ESS has its own version of this class (it also reads HRIS_STORAGE_PATH), so the two are not copied between the repos.
class DinasFileAvailability
{
    private const MIME_BY_EXTENSION = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];

    public function exists(string $file_path): bool
    {
        // booking / ticket files are uploaded in HRIS: this API's folder (FILE_STORAGE_PATH) only
        $own = realpath(\App\Support\FileStorage::root());

        return $own !== false && \App\Support\FileStorage::resolve($file_path, [$own]) !== null;
    }

    // Type from the extension only, so the detail does not read every file.
    public function mime_type(string $name): string
    {
        return self::MIME_BY_EXTENSION[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
