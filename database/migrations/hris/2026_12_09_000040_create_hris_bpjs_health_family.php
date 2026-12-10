<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// BPJS Kesehatan additional members (UAT 09-12-2026, as the old HRIS): a family member above the members that are covered
// with the employee (for example a parent, or a fourth child). Each member in force in a month adds the percentage of the
// BPJS Kesehatan Template (default 1%) to the deduction of the employee, on the same base and ceiling as the employee share.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        Schema::connection($this->connection)->create('employee_bpjs_health_family', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->index();
            $t->string('name', 150);
            $t->string('relation_code', 50);
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('note', 300)->nullable();
            // the application account does not delete rows: a removed member is inactive and never counts again
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('created_at', 3)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('updated_at', 3)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('employee_bpjs_health_family');
    }
};
