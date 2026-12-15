<?php

use App\Services\Hris\HrisTime;
use App\Services\Hris\JobProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Job Profile Criteria (the user, 15-12-2026): the job profile of a job title is the list of this master. The fixed fields of
// before become the starting criteria, with the same names and in the same order. The job titles are not changed: their old
// values are read as the values of these criteria until a job title is saved again (JobProfile::values).
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        if ($db->table('master_records')->where('collection', JobProfile::CRITERIA)->exists()) {
            return;
        }
        $order = 0;
        foreach (JobProfile::START as $code => [, $name, $section, $type, $choices, $master, $unit]) {
            $order += 10;
            $db->table('master_records')->insert(['collection' => JobProfile::CRITERIA, 'record_key' => $code, 'name' => $name, 'status' => 'Active',
                'data' => json_encode(['kode' => $code, 'nama' => $name, 'section' => $section, 'input_type' => $type, 'choices' => $choices,
                    'master_list' => $master, 'unit' => $unit, 'urutan' => (string) $order], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => HrisTime::now()]);
        }
    }

    public function down(): void
    {
        // the criteria stay: job titles may have values for them
    }
};
