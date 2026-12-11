<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * full-api stand-in for the old hr_transaksi.trn_terminasi: one row per employee whose termination HRIS has posted
 * (employees.resign_date filled). approved_at = the resign date (HRIS posts only approved terminations).
 */
class TrnTerminasiModel extends EmployeeView
{
    protected $table = 'trn_terminasi';

    protected static function source(): QueryBuilder
    {
        return static::db()->table('employees as e')->whereNotNull('e.resign_date')->select([
            'e.id', 'e.employee_no AS nik', 'e.termination_code AS kode_terminasi', 'e.resign_date AS tanggal_efektif',
            'e.resign_date AS approved_at', 'e.created_at', 'e.updated_at',
        ]);
    }
}
