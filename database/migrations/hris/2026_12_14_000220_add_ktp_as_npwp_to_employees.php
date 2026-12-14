<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * KTP as NPWP (the user, 14-12-2026: "KTP sebagai NPWP wajib dimigrasi"): the old HRIS kept it in trn_pph_status.ktp_as_npwp.
 * Shown in Personal Data Center › PPh 21 and PPh-21 Employee Define; changed through a Personal Data Change, as the NPWP.
 */
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE employees ADD COLUMN ktp_as_npwp TINYINT(1) NOT NULL DEFAULT 0 AFTER is_foreign_worker');
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE employees DROP COLUMN ktp_as_npwp');
    }
};
