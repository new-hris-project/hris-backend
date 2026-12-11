<?php

namespace App\Models\Compat;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * An old master table (mst_*) answered from hris_api.master_records: kode, nama, aktif, created_at, updated_at, plus the
 * old columns in FIELDS (old column => JSON key of master_records.data) and FLAGS (old 1/0 column => JSON Yes/No key).
 */
abstract class MasterView extends HrisView
{
    protected $primaryKey = 'kode';

    protected $keyType = 'string';

    public const COLLECTION = '';

    public const FIELDS = [];

    public const FLAGS = [];

    protected static function source(): QueryBuilder
    {
        $cols = ['record_key AS kode', static::db()->raw('COALESCE(name, '.static::json('data', 'nama').') AS nama'),
            static::db()->raw("(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) AS aktif"), 'created_at', 'updated_at'];
        foreach (static::FIELDS as $old => $key) {
            $cols[] = static::db()->raw(static::json('data', $key)." AS `$old`");
        }
        foreach (static::FLAGS as $old => $key) {
            $cols[] = static::db()->raw(static::flag('data', $key)." AS `$old`");
        }

        return static::db()->table('master_records')->where('collection', static::COLLECTION)->where('status', '!=', 'Deleted')->select($cols);
    }
}
