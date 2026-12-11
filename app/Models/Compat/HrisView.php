<?php

namespace App\Models\Compat;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * full-api: a read-only stand-in for an old hr_master / hr_transaksi table, answered from hris_api (connection "hris").
 * The model keeps the old table name as an alias and the old column names, so the code of the Time & Benefits / Talent
 * modules (Business Trip, Medical, IDP, Time ESS) reads it exactly like before: where, whereIn, pluck, with, latestOfMany.
 * It never reads the old databases (no code may, the user 11-12-2026). Writes are refused: the data belongs to HRIS.
 * Not for whereHas / join from another database (that would join across databases): use the NIK list instead.
 */
abstract class HrisView extends Model
{
    protected $connection = 'hris';

    public $timestamps = false;

    public $incrementing = false;

    protected $guarded = [];

    /** the rows with the old column names, as a query on the hris connection */
    abstract protected static function source(): QueryBuilder;

    protected static function booted(): void
    {
        CompatRelations::register();
        static::addGlobalScope('hris-view', function (Builder $builder) {
            $model = $builder->getModel();
            $builder->getQuery()->fromSub(static::source(), $model->getTable());
        });
    }

    /** the view as a plain query (old columns), for fromSub / joinSub on the hris connection */
    public static function sub(): QueryBuilder
    {
        return (new static())->newQuery()->toBase();
    }

    protected static function db(): \Illuminate\Database\Connection
    {
        return DB::connection('hris');
    }

    /** JSON value of master_records.data / employee_details.data, '' read as null */
    protected static function json(string $column, string $key): string
    {
        return "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($column, '$.\"$key\"')), '')";
    }

    /** Yes/No (or 1/0) flag of a JSON value as 1/0 */
    protected static function flag(string $column, string $key): string
    {
        $v = static::json($column, $key);

        return "(CASE WHEN $v IN ('Yes','1','true') THEN 1 ELSE 0 END)";
    }

    public function save(array $options = [])
    {
        throw new LogicException(static::class.' is read-only in full-api: the data belongs to HRIS.');
    }

    public function delete()
    {
        throw new LogicException(static::class.' is read-only in full-api: the data belongs to HRIS.');
    }
}
