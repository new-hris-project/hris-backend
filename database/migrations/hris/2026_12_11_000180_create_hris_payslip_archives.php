<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// full-api (the user, 11-12-2026):
// - payslip_archives: the payslips of the old HRIS before 2026 (2018-2025), of everyone including those who left. Read only:
//   the application account may only read it (HrisMigrate READ_ONLY). The amounts are sealed with the salary key; HRIS payroll,
//   reports and tax do not read this table. Filled by php artisan hris:legacy-archive.
// - employees.tax_address: the NPWP address, which the old HRIS kept only in mst_biodata.alamat_npwp. No screen change.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $s = Schema::connection($this->connection);

        $s->create('payslip_archives', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary(); // the id of the old trn_gaji_final
            $t->string('employee_no', 30);
            $t->string('full_name', 255)->nullable();
            $t->char('period', 7); // YYYY-MM
            $t->date('period_date');
            $t->date('posting_date')->nullable();
            $t->date('join_date')->nullable();
            $t->date('resign_date')->nullable();
            $t->string('company_code', 30)->nullable();
            $t->string('location_code', 30)->nullable();
            $t->string('position_code', 30)->nullable();
            $t->string('job_level_code', 30)->nullable();
            $t->string('employee_type_code', 30)->nullable();
            $t->boolean('is_final_tax')->default(false);
            $t->unsignedInteger('line_count')->default(0);
            $t->longText('totals_encrypted');
            $t->longText('lines_encrypted');
            $t->string('source', 50);
            $t->dateTime('created_at', 3);
            $t->index(['employee_no', 'period'], 'payslip_archives_employee_period');
            $t->index('period', 'payslip_archives_period');
        });

        $s->table('employees', function (Blueprint $t) {
            $t->text('tax_address')->nullable()->after('tax_number_last4');
        });
    }

    public function down(): void
    {
        $s = Schema::connection($this->connection);
        $s->table('employees', fn (Blueprint $t) => $t->dropColumn('tax_address'));
        $s->dropIfExists('payslip_archives');
    }
};
