<?php

// Keep in sync with api-employee-self-service/app/Models/DinasOmAssignmentModel.php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

// The same live organization seat predicate in both APIs; avoids depending on application-specific SO model names.
class DinasOmAssignmentModel extends ParentModel
{
    // full-api: the SO tables are in hris_api; the position title comes from the HRIS masters (Compat views).
    // Not used by the app any more (Office Management = User Group, RoleHolders); kept for the old e2e scripts.
    protected $connection = 'hris';

    protected $table = 'trn_struktur_organisasi';

    public function scopeOfficeManagement(Builder $query, string $nik, string $today): Builder
    {
        return $this->scopeActiveOfficeManagement($query, $today)->where($this->getTable().'.nik', $nik);
    }

    public function scopeActiveOfficeManagement(Builder $query, string $today): Builder
    {
        $table = $this->getTable();

        return $query->join('mst_struktur_organisasi_detail as dinas_so', 'dinas_so.id', '=', $table.'.id_so_detail')
            // id_trn_posisi = the id of the HRIS master record /trn_posisi
            ->join('master_records as dinas_position', fn ($j) => $j->on('dinas_position.id', '=', 'dinas_so.id_trn_posisi')->where('dinas_position.collection', '/trn_posisi'))
            ->joinSub(\App\Models\Compat\PosisiModel::sub(), 'dinas_title', 'dinas_title.kode', '=',
                \Illuminate\Support\Facades\DB::raw("JSON_UNQUOTE(JSON_EXTRACT(dinas_position.data, '$.kode_posisi'))"))
            ->where($table.'.start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull($table.'.end_date')->orWhere($table.'.end_date', '>=', $today))
            ->where('dinas_title.nama', 'like', 'OM %')->where('dinas_title.aktif', 1);
    }
}
