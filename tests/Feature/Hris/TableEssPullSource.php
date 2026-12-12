<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Bridge\EssPullSource;
use Illuminate\Support\Facades\DB;

/**
 * The tests of the ESS pulls keep the ESS tables in the test database; this answers as api-ess hris/pull_final and hris/pull_gone
 * (api-employee-self-service HrisPullController) do, from those tables. Keep the rules the same as that controller.
 */
class TableEssPullSource extends EssPullSource
{
    public function __construct()
    {
    }

    private function db()
    {
        return DB::connection('hris');
    }

    private static function day($x): ?string
    {
        return $x ? substr((string) $x, 0, 10) : null;
    }

    public function final(string $kind, string $from, array $done, int $limit): array
    {
        $done = array_values(array_unique(array_map('strval', $done)));
        switch ($kind) {
            case 'leave':
                $rows = $this->db()->table('trn_cuti as c')
                    ->whereNotNull('c.approved_at')->whereNull('c.rejected_at')->whereNull('c.canceled_at')
                    ->where(fn ($q) => $q->whereNotNull('c.approved_final_at')
                        ->orWhereNotExists(fn ($d) => $d->from('trn_cuti_detail as d')->whereColumn('d.id_header', 'c.id')->where('d.tipe', 'potong_gaji')))
                    ->whereExists(fn ($d) => $d->from('trn_cuti_detail as d')->whereColumn('d.id_header', 'c.id')->where('d.date', '>=', $from))
                    ->when($done, fn ($q) => $q->whereNotIn('c.id', $done))->orderBy('c.id')->limit($limit)->get(['c.id', 'c.nik', 'c.reason']);

                return ['rows' => $rows->map(fn ($r) => ['id' => (int) $r->id, 'nik' => (string) $r->nik, 'reason' => $r->reason,
                    'days' => $this->db()->table('trn_cuti_detail')->where('id_header', $r->id)->orderBy('date')->get(['date', 'tipe'])
                        ->map(fn ($d) => ['date' => self::day($d->date), 'tipe' => $d->tipe])->all()])->all()];
            case 'permit':
                $rows = $this->db()->table('trn_izin as c')
                    ->whereNotNull('c.approved_at')->whereNull('c.rejected_at')->whereNull('c.canceled_at')
                    ->whereExists(fn ($d) => $d->from('trn_izin_detail as d')->whereColumn('d.id_header', 'c.id')->where('d.date', '>=', $from))
                    ->when($done, fn ($q) => $q->whereNotIn('c.id', $done))->orderBy('c.id')->limit($limit)->get(['c.id', 'c.nik', 'c.reason']);
                $days = $this->db()->table('trn_izin_detail')->whereIn('id_header', $rows->pluck('id')->all() ?: [0])->orderBy('date')
                    ->get(['id_header', 'date', 'kode_activity', 'start_time', 'end_time']);

                return ['rows' => $rows->map(fn ($r) => ['id' => (int) $r->id, 'nik' => (string) $r->nik, 'reason' => $r->reason,
                    'days' => $days->where('id_header', $r->id)->map(fn ($d) => ['date' => self::day($d->date), 'kode_activity' => $d->kode_activity,
                        'start_time' => $d->start_time, 'end_time' => $d->end_time])->values()->all()])->all(),
                    'activities' => $this->db()->table('mst_activity')->whereIn('kode', $days->pluck('kode_activity')->unique()->all() ?: [''])->get()
                        ->mapWithKeys(fn ($a) => [(string) $a->kode => ['nama' => (string) $a->nama, 'is_cuti_tidak_dibayar' => (int) $a->is_cuti_tidak_dibayar,
                            'is_late' => (int) $a->is_late]])->all()];
            case 'attendance':
                return ['rows' => $this->db()->table('trn_attendance')->whereNotNull('approved_hrd_at')->whereNull('rejected_hrd_at')->whereNull('rejected_superior_at')
                    ->whereNull('canceled_at')->where('date', '>=', $from)->when($done, fn ($q) => $q->whereNotIn('id', $done))
                    ->orderBy('id')->limit($limit)->get(['id', 'nik', 'date', 'time_in', 'time_out'])
                    ->map(fn ($r) => ['id' => (int) $r->id, 'nik' => (string) $r->nik, 'date' => self::day($r->date), 'time_in' => $r->time_in, 'time_out' => $r->time_out])->all()];
            default:
                return ['rows' => $this->db()->table('trn_medical')->whereNotNull('approved_hrd_at')->whereNull('rejected_hrd_at')->whereNull('rejected_superior_at')
                    ->whereNull('canceled_at')->whereNull('cancel_approved_at')->where('pembayaran_muka', 'Employee')->where('approved_hrd_at', '>=', $from)
                    ->when($done, fn ($q) => $q->whereNotIn('id', $done))->orderBy('id')->limit($limit)
                    ->get(['id', 'nik', 'kode_medical_type', 'tgl_dokumen', 'klaim_total', 'klaim_total_penyesuaian', 'approved_hrd_at'])
                    ->map(fn ($r) => ['id' => (string) $r->id, 'nik' => (string) $r->nik, 'kode_medical_type' => (string) $r->kode_medical_type,
                        'tgl_dokumen' => self::day($r->tgl_dokumen), 'klaim_total' => $r->klaim_total, 'klaim_total_penyesuaian' => $r->klaim_total_penyesuaian,
                        'approved_hrd_at' => $r->approved_hrd_at ? substr((string) $r->approved_hrd_at, 0, 19) : null])->all()];
        }
    }

    public function gone(string $kind, array $ids, int $limit): array
    {
        if (! $ids) {
            return [];
        }
        $q = match ($kind) {
            'leave' => $this->db()->table('trn_cuti')->where(fn ($q) => $q->whereNotNull('canceled_at')->orWhereNotNull('rejected_at')),
            'permit' => $this->db()->table('trn_izin')->where(fn ($q) => $q->whereNotNull('canceled_at')->orWhereNotNull('rejected_at')),
            'attendance' => $this->db()->table('trn_attendance')->where(fn ($q) => $q->whereNotNull('canceled_at')->orWhereNotNull('rejected_hrd_at')),
            default => $this->db()->table('trn_medical')->where(fn ($q) => $q->whereNotNull('canceled_at')->orWhereNotNull('cancel_approved_at')->orWhereNotNull('rejected_hrd_at')),
        };

        return $q->whereIn('id', array_map('strval', $ids))->orderBy('id')->limit($limit)->get($kind === 'attendance' ? ['id', 'nik', 'date'] : ['id', 'nik'])
            ->map(fn ($r) => ['id' => $kind === 'medical' ? (string) $r->id : (int) $r->id, 'nik' => (string) $r->nik,
                'date' => isset($r->date) ? self::day($r->date) : null])->all();
    }
}
