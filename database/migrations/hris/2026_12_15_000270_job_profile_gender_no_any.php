<?php

use App\Services\Hris\JobProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Job Profile Gender (the user, 15-12-2026): the criteria offers Male / Female only; an empty value means no gender
// requirement. The choice "Any" of the criteria goes, and a job title with Gender "Any" gets an empty Gender. Nothing else
// of a job title changes.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db) {
            $c = $db->table('master_records')->where('collection', JobProfile::CRITERIA)->where('record_key', 'JS_GENDER')->where('status', '!=', 'Deleted')->first();
            if (! $c) {
                return;
            }
            $d = json_decode((string) $c->data, true) ?: [];
            $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($d['choices'] ?? ''))), fn ($x) => $x !== '' && strcasecmp($x, 'Any') !== 0));
            if (($d['input_type'] ?? '') === 'Choice list' && implode("\n", $lines) !== (string) ($d['choices'] ?? '')) {
                $d['choices'] = implode("\n", $lines ?: ['Male', 'Female']);
                $db->table('master_records')->where('id', $c->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $c->version + 1]);
            }
            $n = 0;
            foreach ($db->table('master_records')->where('collection', JobProfile::POSITION)->where('status', '!=', 'Deleted')->orderBy('id')->get(['id', 'data', 'version']) as $p) {
                $data = json_decode((string) $p->data, true);
                if (! is_array($data) || strcasecmp(trim((string) (JobProfile::values($data)['JS_GENDER'] ?? '')), 'Any') !== 0) {
                    continue;
                }
                $saved = is_string($data['criteria'] ?? null) ? json_decode($data['criteria'], true) : null;
                $saved = is_array($saved) ? $saved : [];
                $saved['JS_GENDER'] = '';
                $data['criteria'] = json_encode((object) $saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (array_key_exists('js_gender', $data)) {
                    $data['js_gender'] = '';
                }
                $db->table('master_records')->where('id', $p->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $p->version + 1]);
                $n++;
            }
            if ($n) {
                echo "  job profile JS_GENDER: {$n} job title(s) with Any made empty\n";
            }
        });
    }

    public function down(): void
    {
        // an empty Gender is "no requirement", as Any was
    }
};
