<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Delete in Employee Bank Account (UAT 11-12-2026): an account entered by mistake is marked deleted, not removed, because the
// application account may not delete rows of this table. A deleted account is inactive and no list shows it any more.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE employee_bank_accounts ADD COLUMN deleted_at DATETIME(3) NULL AFTER is_active, ADD COLUMN deleted_by BIGINT UNSIGNED NULL AFTER deleted_at');
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE employee_bank_accounts DROP COLUMN deleted_by, DROP COLUMN deleted_at');
    }
};
