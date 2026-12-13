<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PPh-21 Employee Define gets "Link to Payroll" (UAT 09-12-2026 of the user's colleague; the user, 13-12-2026): ticked, the
 * bruto, BPJS and PPh of the months of the PPh-21 Income Master come from that record and not from the salary process.
 */
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        DB::connection($this->connection)->statement("ALTER TABLE employee_assignments MODIFY type ENUM('PTKP','KPP','PPH_TEMPLATE','SALARY_TEMPLATE','BPJS_HEALTH','BPJS_EMPLOYMENT','LOCATION','LINK_PAYROLL') NOT NULL");
    }

    public function down(): void
    {
        DB::connection($this->connection)->table('employee_assignments')->where('type', 'LINK_PAYROLL')->delete();
        DB::connection($this->connection)->statement("ALTER TABLE employee_assignments MODIFY type ENUM('PTKP','KPP','PPH_TEMPLATE','SALARY_TEMPLATE','BPJS_HEALTH','BPJS_EMPLOYMENT','LOCATION') NOT NULL");
    }
};
