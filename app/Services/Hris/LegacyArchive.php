<?php

namespace App\Services\Hris;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * full-api (the user, 11-12-2026): takes what only the old databases have into HRIS, without changing them.
 * - payslips(): every payslip of the old HRIS before a month (2018-2025), of everyone including those who left, into
 *   payslip_archives (read only for the application). Lines and totals are sealed with the salary key, per row.
 * - taxAddress(): mst_biodata.alamat_npwp into employees.tax_address, only where HRIS has none yet.
 * The source is the connection hris_archive_source (read-only account); every table is named with its database.
 * Nothing here prints or logs a name or an amount; only counts are returned.
 */
class LegacyArchive
{
    private const CHUNK = 1000;

    public function __construct(private SalaryVault $vault)
    {
    }

    private function src(): Connection
    {
        return DB::connection('hris_archive_source');
    }

    private function dst(): Connection
    {
        return DB::connection('hris_owner');
    }

    public static function checkName(string $db): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $db)) {
            throw new RuntimeException('The database name is not allowed.');
        }

        return $db;
    }

    /** @return array<string, int> */
    public function payslips(string $payroll, string $master, string $transaksi, string $before, bool $dry, ?callable $say = null): array
    {
        $payroll = self::checkName($payroll);
        $master = self::checkName($master);
        $transaksi = self::checkName($transaksi);
        if (! preg_match('/^\d{4}-\d{2}$/', $before)) {
            throw new RuntimeException('--before must be YYYY-MM.');
        }
        $src = $this->src();
        $from = $src->table("$payroll.trn_gaji_final")->where('tanggal_periode', '<', "$before-01");
        $out = ['source payslips' => (clone $from)->count(), 'archived now' => 0, 'already archived' => 0, 'lines' => 0];
        if ($dry) {
            return $out;
        }
        $items = $src->table("$payroll.mst_komponen_gaji")->get(['kode', 'nama', 'iod', 'take_home_pay', 'type'])->keyBy('kode');
        $places = $src->table("$transaksi.trn_detail_perusahaan")->get(['id', 'kode_perusahaan', 'kode_lokasi'])->keyBy('id');
        $positions = $src->table("$transaksi.trn_posisi")->pluck('kode_posisi', 'id');
        $now = now()->format('Y-m-d H:i:s.v');

        $from->orderBy('id')->chunkById(self::CHUNK, function ($finals) use (&$out, $src, $payroll, $master, $items, $places, $positions, $now, $say) {
            $ids = $finals->pluck('id')->all();
            $have = $this->dst()->table('payslip_archives')->whereIn('id', $ids)->pluck('id')->flip();
            $details = $src->table("$payroll.trn_gaji_final_detail")->whereIn('id_trn_gaji', $ids)->orderBy('id')->get()->groupBy('id_trn_gaji');
            $names = $src->table("$master.mst_biodata")->whereIn('nik', $finals->pluck('nik')->unique()->all())->pluck('nama', 'nik');
            $rows = [];
            foreach ($finals as $f) {
                if (isset($have[$f->id])) {
                    $out['already archived']++;

                    continue;
                }
                $lines = [];
                foreach ($details[$f->id] ?? [] as $d) {
                    $item = $items[$d->kode_komponen_gaji] ?? null;
                    $lines[] = ['code' => (string) $d->kode_komponen_gaji, 'name' => $item?->nama, 'kind' => $item?->iod, 'type' => $item?->type,
                        'take_home_pay' => $item?->take_home_pay, 'amount' => (int) $d->upah, 'pay_date' => $d->tanggal_bayar, 'from_salary_decision' => (bool) $d->sk_gaji];
                }
                $totals = ['income' => (int) $f->total_income, 'deduction' => (int) $f->total_deduction, 'thp' => (int) $f->total_thp,
                    'thp_wage' => (int) $f->total_thp_upah, 'thp_non_wage' => (int) $f->total_thp_non_upah, 'thp_ik' => (int) $f->total_thp_ik,
                    'non_thp' => (int) $f->total_non_thp, 'back_pay' => (int) $f->rapel];
                $place = $places[$f->id_detail_perusahaan] ?? null;
                $rows[] = [
                    'id' => (int) $f->id,
                    'employee_no' => (string) $f->nik,
                    'full_name' => $names[$f->nik] ?? null,
                    'period' => substr((string) $f->tanggal_periode, 0, 7),
                    'period_date' => substr((string) $f->tanggal_periode, 0, 10),
                    'posting_date' => $f->tanggal_posting ? substr((string) $f->tanggal_posting, 0, 10) : null,
                    'join_date' => $f->tanggal_bergabung ? substr((string) $f->tanggal_bergabung, 0, 10) : null,
                    'resign_date' => $f->tanggal_resign ? substr((string) $f->tanggal_resign, 0, 10) : null,
                    'company_code' => $place?->kode_perusahaan,
                    'location_code' => $place?->kode_lokasi,
                    'position_code' => $positions[$f->id_trn_posisi] ?? null,
                    'job_level_code' => $f->kode_tingkat_jabatan,
                    'employee_type_code' => $f->kode_tipe_karyawan,
                    'is_final_tax' => (bool) $f->is_pph_21_final,
                    'line_count' => count($lines),
                    'totals_encrypted' => $this->vault->seal(SalaryVault::purpose('payslip_archives.totals', (int) $f->id), json_encode($totals, JSON_THROW_ON_ERROR)),
                    'lines_encrypted' => $this->vault->seal(SalaryVault::purpose('payslip_archives.lines', (int) $f->id), json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                    'source' => "$payroll.trn_gaji_final",
                    'created_at' => $now,
                ];
                $out['lines'] += count($lines);
            }
            if ($rows) {
                $this->dst()->transaction(fn () => $this->dst()->table('payslip_archives')->insert($rows));
                $out['archived now'] += count($rows);
            }
            if ($say) {
                $say($out['archived now'] + $out['already archived'].' / '.$out['source payslips']);
            }
        });

        return $out;
    }

    /** opens a random sample and compares its totals and line sums with the source; @return array<string, int> */
    public function verify(string $payroll, string $before, int $sample = 500): array
    {
        $payroll = self::checkName($payroll);
        $src = $this->src();
        $dst = $this->dst();
        $out = [
            'source payslips' => $src->table("$payroll.trn_gaji_final")->where('tanggal_periode', '<', "$before-01")->count(),
            'archive payslips' => $dst->table('payslip_archives')->where('period', '<', $before)->count(),
            'source lines' => $src->table("$payroll.trn_gaji_final_detail as d")->join("$payroll.trn_gaji_final as f", 'f.id', '=', 'd.id_trn_gaji')
                ->where('f.tanggal_periode', '<', "$before-01")->count(),
            'archive lines' => (int) $dst->table('payslip_archives')->where('period', '<', $before)->sum('line_count'),
            'sample same' => 0, 'sample different' => 0,
        ];
        $rows = $dst->table('payslip_archives')->inRandomOrder()->limit($sample)->get(['id', 'totals_encrypted', 'lines_encrypted']);
        $src_rows = $src->table("$payroll.trn_gaji_final")->whereIn('id', $rows->pluck('id')->all())->get(['id', 'total_thp', 'total_income'])->keyBy('id');
        $src_sums = $src->table("$payroll.trn_gaji_final_detail")->whereIn('id_trn_gaji', $rows->pluck('id')->all())
            ->groupBy('id_trn_gaji')->selectRaw('id_trn_gaji, SUM(upah) AS s')->pluck('s', 'id_trn_gaji');
        foreach ($rows as $r) {
            $t = json_decode((string) $this->vault->open(SalaryVault::purpose('payslip_archives.totals', (int) $r->id), $r->totals_encrypted), true);
            $l = json_decode((string) $this->vault->open(SalaryVault::purpose('payslip_archives.lines', (int) $r->id), $r->lines_encrypted), true);
            $s = $src_rows[$r->id] ?? null;
            $same = $s && is_array($t) && is_array($l) && $t['thp'] === (int) $s->total_thp && $t['income'] === (int) $s->total_income
                && array_sum(array_column($l, 'amount')) === (int) ($src_sums[$r->id] ?? 0);
            $out[$same ? 'sample same' : 'sample different']++;
        }

        return $out;
    }

    /** @return array<string, int> */
    public function taxAddress(string $master, bool $dry): array
    {
        $master = self::checkName($master);
        $dst = $this->dst();
        $out = ['employees' => 0, 'filled now' => 0, 'already set' => 0, 'no address in the old data' => 0];
        $dst->table('employees')->orderBy('id')->select(['id', 'employee_no', 'tax_address'])->chunkById(self::CHUNK, function ($emps) use (&$out, $master, $dry, $dst) {
            $old = $this->src()->table("$master.mst_biodata")->whereIn('nik', $emps->pluck('employee_no')->all())->pluck('alamat_npwp', 'nik');
            foreach ($emps as $e) {
                $out['employees']++;
                $a = trim((string) ($old[$e->employee_no] ?? ''));
                if ($e->tax_address !== null && $e->tax_address !== '') {
                    $out['already set']++;
                } elseif ($a === '') {
                    $out['no address in the old data']++;
                } else {
                    $out['filled now']++;
                    if (! $dry) {
                        $dst->table('employees')->where('id', $e->id)->whereNull('tax_address')->update(['tax_address' => $a]);
                    }
                }
            }
        });

        return $out;
    }
}
