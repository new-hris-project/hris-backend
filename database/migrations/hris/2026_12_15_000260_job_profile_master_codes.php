<?php

use App\Services\Hris\JobProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Job Profile: a criteria of the type Master list keeps the code of the master value (the user, 15-12-2026: "jika yang kita
// sudah ada master, pakai master kita ya"). The values typed before as a name (e.g. Minimum Education) become the code of that
// value of the master. A text that is in no master value stays as it is; nothing is deleted. Gender stays a choice list: HRIS has
// no Gender master.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db) {
            // the counts are shown when there was something to read (not in an empty database)
            foreach (array_filter(JobProfile::toCodes($db, true), fn ($n) => array_sum($n) > 0) as $code => $n) {
                echo "  job profile {$code}: {$n['mapped']} mapped to a code, {$n['kept']} already a code, {$n['unmatched']} not in the master (kept as text)\n";
            }
        });
    }

    public function down(): void
    {
        // the codes stay: the form shows their names
    }
};
