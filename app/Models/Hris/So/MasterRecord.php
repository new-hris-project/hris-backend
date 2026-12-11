<?php

namespace App\Models\Hris\So;

use Illuminate\Database\Eloquent\Builder;

/** a record of an HRIS master collection (master_records), read only */
abstract class MasterRecord extends SoModel
{
    protected const COLLECTION = '';

    protected $table = 'master_records';

    protected static function booted(): void
    {
        static::addGlobalScope('collection', fn (Builder $q) => $q->where('master_records.collection', static::COLLECTION));
    }

    protected function field(string $key): mixed
    {
        return (json_decode((string) ($this->attributes['data'] ?? ''), true) ?: [])[$key] ?? null;
    }
}
