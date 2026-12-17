<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Keeps a file of an employee or a transaction: the content is checked (not the name), encrypted, and kept outside the web
 * folder under a random name. Used by AttachmentController (the screens) and by the profile changes from ESS. The rights are
 * checked by the caller. The limit and the types come from Personnel Policy > Documents.
 */
class AttachmentStore
{
    public const TYPES = ['PDF' => 'application/pdf', 'JPG' => 'image/jpeg', 'PNG' => 'image/png'];

    /** category of the files sent with a profile change from ESS */
    public const PDC = 'Personal Data Change';

    public function __construct(private PolicyService $policies, private SalaryVault $vault, private SensitiveData $sensitive)
    {
    }

    public static function disk()
    {
        return Storage::build(['driver' => 'local', 'root' => storage_path('hris-files'), 'throw' => true]);
    }

    /** The checked content of a base64 file: [content, type key of TYPES]. */
    public function checked(string $base64): array
    {
        $content = base64_decode($base64, true);
        $limit = max(0.1, min(10, (float) ($this->policies->value('emp', 'doc_max_mb') ?: 2)));
        if ($content === false || $content === '' || strlen($content) > $limit * 1024 * 1024) {
            throw new HrisStop(422, 'FILE', "Choose a file of at most $limit MB.");
        }
        $allowed = array_map(fn ($x) => strtoupper(trim($x)), explode(',', (string) ($this->policies->value('emp', 'doc_types') ?: 'PDF,JPG,PNG')));
        $type = array_search((new \finfo(FILEINFO_MIME_TYPE))->buffer($content), self::TYPES, true);
        if ($type === false || ! in_array($type, $allowed, true)) {
            throw new HrisStop(422, 'FILE', 'This type of file is not allowed. Use: '.implode(', ', array_intersect($allowed, array_keys(self::TYPES))).'.');
        }

        return [$content, $type];
    }

    /** No folders or control characters in the name that is shown later. */
    public static function name(string $name): string
    {
        return trim(preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', ' ', $name)) ?: 'file';
    }

    /** Writes the file and its row; the caller has a transaction open and calls forget() with the storage_key when it fails. */
    public function save(string $ownerType, int $ownerId, ?int $employee, ?string $category, string $name, string $content, string $type, ?int $by): object
    {
        $key = (string) Str::uuid();
        self::disk()->put($key, $this->sensitive->seal('attachment:'.$key, base64_encode($content))['encrypted']);
        try {
            $db = DB::connection('hris');
            $id = $db->table('attachments')->insertGetId(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'employee_id' => $employee, 'category' => $category,
                'file_name_encrypted' => $this->vault->seal(SalaryVault::purpose('attachments.file_name', $key), self::name($name)), 'mime_type' => self::TYPES[$type], 'size' => strlen($content),
                'storage_key' => $key, 'content_hash' => hash_hmac('sha256', $content, 'attachment|'.config('hris.hash_key')), 'is_active' => true, 'created_at' => HrisTime::now(), 'created_by' => $by]);

            return $db->table('attachments')->where('id', $id)->first();
        } catch (\Throwable $e) {
            self::forget($key);
            throw $e;
        }
    }

    public static function forget(string $key): void
    {
        self::disk()->delete($key);
    }
}
