<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Time Management › Attendance Penalty (the user, 14-12-2026): the deduction of an approved unpaid permission of ESS
// ("Izin Potong Upah"): the leave type, the salary item (Calculated by another module = Attendance Penalty), the amount
// basis per day (an item / the working days of the cut-off period, or a fixed amount), active and the effective date.
// The application account cannot delete: a row is made inactive. One row per leave type, item and effective date.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        Schema::connection($this->connection)->create('attendance_penalties', function (Blueprint $t) {
            $t->id();
            $t->string('leave_type', 50);
            $t->string('item_code', 50);
            $t->string('basis', 30);
            $t->string('base_item_code', 50)->nullable();
            $t->decimal('amount', 18, 2)->nullable();
            $t->date('effective_from');
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('created_at', 3)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('updated_at', 3)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unique(['leave_type', 'item_code', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('attendance_penalties');
    }
};
