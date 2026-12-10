<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\DevelopmentAccess;
use App\Services\Hris\LegacyModuleAccess;
use Illuminate\Support\Facades\DB;

/**
 * IDP and Talent Development as in the old HRIS app (the user, 10-12-2026): hris-api/development/{path} runs the old routes of
 * routes/api.php (IdpController) on the talent_development database, for the signed-in HRIS user. The progress, reviews and
 * photos come from mobile ESS (api-employee-self-service) on the same tables. Rights: menu buttons of User Group (DevelopmentAccess).
 * The old routes read the job title from the position history of the old tables, which HRIS does not fill: an empty title is taken
 * from the HRIS employee (job_title_code, master /posisi).
 */
class DevelopmentController extends LegacyModuleController
{
    protected const LABEL = 'IDP';

    protected const CODE = 'IDP';

    /** job title field => the NIK field beside it */
    private const TITLES = ['jabatan_leader' => 'nik_leader', 'jabatan_staff' => 'nik_staff', 'jabatan_pic' => 'nik_pic',
        'nama_jabatan' => 'nik', 'posisi' => 'nik'];

    private ?array $titles = null;

    protected function rights(): LegacyModuleAccess
    {
        return app(DevelopmentAccess::class);
    }

    protected function finish(string $name, array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            $data['data'] = $this->fill($data['data']);
        }

        return $data;
    }

    private function fill(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $row[$k] = $this->fill($v);
            } elseif (is_string($k) && isset(self::TITLES[$k]) && ($v === null || $v === '') && ! empty($row[self::TITLES[$k]])) {
                $row[$k] = $this->title((string) $row[self::TITLES[$k]]);
            }
        }

        return $row;
    }

    private function title(string $nik): string
    {
        if ($this->titles === null) {
            $names = DB::connection('hris')->table('master_records')->where('collection', '/posisi')->pluck('name', 'record_key')->all();
            $this->titles = DB::connection('hris')->table('employees')->whereNotNull('job_title_code')->pluck('job_title_code', 'employee_no')
                ->map(fn ($c) => (string) ($names[$c] ?? $c))->all();
        }

        return $this->titles[$nik] ?? '';
    }
}
