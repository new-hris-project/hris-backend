<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Time Management, daily wages (the user, 11-12-2026; findings image38-40):
// - daily_items: a salary item paid per day (value type Daily) and the attendance statuses that are paid (Attendance Payment);
// - daily_cutoffs: the cut-off day of a company: period 2026-11 with cut-off 16 pays 16-10-2026 to 15-11-2026;
// - daily_wage_results: what Daily Wages Calculation found (days x the rate of the employee); the payroll pays the active rows.
// The application account cannot delete: a removed status or result is made inactive.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $audit = function (Blueprint $t) {
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('created_at', 3)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('updated_at', 3)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
        };
        $s = Schema::connection($this->connection);
        $s->create('daily_items', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('item_code', 50)->unique();
            $t->boolean('is_active')->default(true);
            $audit($t);
        });
        $s->create('daily_item_statuses', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('item_code', 50);
            $t->string('status_code', 50);
            $t->boolean('is_active')->default(true);
            $audit($t);
            $t->unique(['item_code', 'status_code']);
        });
        $s->create('daily_cutoffs', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->string('company_code', 30)->unique();
            $t->unsignedTinyInteger('cutoff_day');
            $audit($t);
        });
        $s->create('daily_wage_results', function (Blueprint $t) use ($audit) {
            $t->id();
            $t->unsignedBigInteger('employee_id');
            $t->char('period', 7);
            $t->string('item_code', 50);
            $t->date('date_from');
            $t->date('date_to');
            $t->unsignedSmallInteger('days');
            $t->text('rate_encrypted');
            $t->text('amount_encrypted');
            // the counted dates and their status
            $t->json('data')->nullable();
            $t->boolean('is_active')->default(true);
            $audit($t);
            $t->unique(['employee_id', 'period', 'item_code']);
            $t->index(['period', 'is_active']);
        });
    }

    public function down(): void
    {
        $s = Schema::connection($this->connection);
        foreach (['daily_wage_results', 'daily_cutoffs', 'daily_item_statuses', 'daily_items'] as $t) {
            $s->dropIfExists($t);
        }
    }
};
