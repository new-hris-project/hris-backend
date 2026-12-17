<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Findings A2-24 (16-12-2026): the formula of Attendance Penalty and Attendance Payment is set per row by the user.
// - attendance_penalties.divisor: the base item / this number (was the one divisor of Payroll Policy, default 25); an old row
//   without it keeps the divisor of Payroll Policy.
// - daily_items: the formula of the rate per day of Attendance Payment: basis (empty = the amount of the item per day, as
//   before), the base item and its divisor, or a fixed amount per day.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        Schema::connection($this->connection)->table('attendance_penalties', function (Blueprint $t) {
            $t->decimal('divisor', 8, 2)->nullable()->after('amount');
        });
        Schema::connection($this->connection)->table('daily_items', function (Blueprint $t) {
            $t->string('basis', 30)->nullable()->after('item_code');
            $t->string('base_item_code', 50)->nullable()->after('basis');
            $t->decimal('divisor', 8, 2)->nullable()->after('base_item_code');
            $t->decimal('amount', 18, 2)->nullable()->after('divisor');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('attendance_penalties', fn (Blueprint $t) => $t->dropColumn('divisor'));
        Schema::connection($this->connection)->table('daily_items', fn (Blueprint $t) => $t->dropColumn(['basis', 'base_item_code', 'divisor', 'amount']));
    }
};
