<?php

namespace App\Http\Controllers;

use App\Models\Compat\BiodataModel;
use App\Models\Compat\LokasiGrupModel;
use App\Models\Compat\LokasiModel;
use App\Models\MstKompetensiPdrModel;
use App\Models\TrnPdrDetailModel;
use App\Models\TrnPdrModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * People Development Review (the user, 11-12-2026): the PDR of the tables talent_development.trn_pdr and trn_pdr_detail, which
 * mobile ESS reads for the Face Card (old app: sync/pdr_new, pdr/{nik}) and the HRIS Facecard shows. No app made a PDR any more
 * (Informance only read it), so HRIS fills it for the leader: per staff and year, a score 1-5 with a note for every active
 * competency (mst_kompetensi_pdr), strengths, weaknesses, a recommendation and a predicate. One PDR per staff per year.
 * The names, job titles and work location are kept as they are on the day of saving (the columns of the table), from the HRIS
 * employee (the source of the employee data).
 */
class PdrController extends BaseController
{
    public const SARAN = ['Dipertahankan', 'Rotasi', 'Promosi', 'Terminasi'];

    public const PREDIKAT = ['Low Performer', 'Performer', 'Star Performer'];

    public const MIN_SCORE = 1;

    public const MAX_SCORE = 5;

    // GET pdr_kompetensi: the active competencies, in their order
    public function kompetensi()
    {
        $res['data'] = MstKompetensiPdrModel::where('is_active', 1)->orderBy('kode')->get(['kode', 'deskripsi'])
            ->map(fn ($k) => ['kode' => (string) $k->kode, 'deskripsi' => (string) $k->deskripsi]);
        $res['scale'] = ['min' => self::MIN_SCORE, 'max' => self::MAX_SCORE];
        $res['saran'] = self::SARAN;
        $res['predikat'] = self::PREDIKAT;
        $res['message'] = 'PDR competencies retrieved successfully';

        return $this->jsonTrue($res);
    }

    // GET pdr?page&limit&text&year&predikat
    public function index(Request $request)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limit = min(max((int) $request->query('limit', $this->defaultPerPagePagination), 1), 100);
        $text = trim((string) $request->query('text', ''));
        $year = (int) $request->query('year', 0);
        $predikat = (string) $request->query('predikat', '');

        $builder = TrnPdrModel::query();
        if ($year > 0) {
            $builder->where('year', $year);
        }
        if ($text !== '') {
            $builder->where(fn ($q) => $q->where('nik_staff', 'like', "%$text%")->orWhere('nama_staff', 'like', "%$text%")
                ->orWhere('nik_leader', 'like', "%$text%")->orWhere('nama_leader', 'like', "%$text%"));
        }
        // the number per predicate of the year and search, before the predicate filter (the cards above the list)
        $summary = array_fill_keys(self::PREDIKAT, 0);
        foreach ((clone $builder)->selectRaw('predikat, count(*) as n')->groupBy('predikat')->get() as $g) {
            $summary[(string) $g->predikat] = (int) $g->n;
        }
        if (in_array($predikat, self::PREDIKAT, true)) {
            $builder->where('predikat', $predikat);
        }

        $total = (clone $builder)->count();
        $rows = $builder->orderByDesc('year')->orderBy('nama_staff')->orderByDesc('id')->forPage($page, $limit)->get();
        $scores = $this->scores($rows->pluck('id')->all());

        $res['total_data'] = $total;
        $res['total_pages'] = (int) ceil($total / $limit);
        $res['page'] = $page;
        $res['summary'] = $summary;
        $res['years'] = TrnPdrModel::query()->distinct()->orderByDesc('year')->pluck('year')->map(fn ($y) => (int) $y)->values();
        $res['data'] = $rows->map(fn ($p) => $this->map_pdr($p, $scores[(int) $p->id] ?? []))->values();
        $res['message'] = 'PDR retrieved successfully';

        return $this->jsonTrue($res);
    }

    // GET pdr/{id}: the PDR with the score and note of every competency
    public function show($id)
    {
        $pdr = TrnPdrModel::find((int) $id);
        if (! $pdr) {
            return $this->jsonFalse('PDR not found', 404);
        }
        $res['data'] = $this->map_pdr($pdr, $this->scores([(int) $pdr->id])[(int) $pdr->id] ?? [], true);
        $res['message'] = 'PDR retrieved successfully';

        return $this->jsonTrue($res);
    }

    // POST pdr {year, nik_staff, nik_leader, deskripsi?, kelebihan, kelemahan, saran, predikat, details: [{kode_kompetensi, nilai, catatan?}]}
    public function store(Request $request)
    {
        $input = $request->all();
        $header = $this->check_header($input, null);
        $details = $this->check_details($input);
        $nik = $this->biodata_nik($this->getNik($request->bearerToken()) ?: null);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();
            $pdr = new TrnPdrModel;
            foreach ($header as $k => $v) {
                $pdr->{$k} = $v;
            }
            $pdr->created_at = $now;
            $pdr->updated_at = $now;
            $pdr->created_by = $nik;
            $pdr->updated_by = $nik;
            $pdr->save();
            $this->write_details((int) $pdr->id, $details, $nik, $now);
            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();

            return $this->jsonFalse('Failed to save the PDR. '.$th->getMessage());
        }

        return $this->show($pdr->id);
    }

    // PUT pdr/{id}: the same body; the staff and year may change while no other PDR of that staff has that year
    public function update(Request $request, $id)
    {
        $pdr = TrnPdrModel::find((int) $id);
        if (! $pdr) {
            return $this->jsonFalse('PDR not found', 404);
        }
        $input = $request->all();
        $header = $this->check_header($input, (int) $pdr->id);
        $details = $this->check_details($input);
        $nik = $this->biodata_nik($this->getNik($request->bearerToken()) ?: null);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            DB::beginTransaction();
            foreach ($header as $k => $v) {
                $pdr->{$k} = $v;
            }
            $pdr->updated_at = $now;
            $pdr->updated_by = $nik;
            $pdr->save();
            $this->write_details((int) $pdr->id, $details, $nik, $now);
            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();

            return $this->jsonFalse('Failed to save the PDR. '.$th->getMessage());
        }

        return $this->show($pdr->id);
    }

    // DELETE pdr/{id}: the PDR and its scores
    public function destroy($id)
    {
        $pdr = TrnPdrModel::find((int) $id);
        if (! $pdr) {
            return $this->jsonFalse('PDR not found', 404);
        }
        try {
            DB::beginTransaction();
            TrnPdrDetailModel::where('id_trn_pdr', $pdr->id)->delete();
            $pdr->delete();
            DB::commit();
        } catch (Throwable $th) {
            DB::rollBack();

            return $this->jsonFalse('Failed to delete the PDR. '.$th->getMessage());
        }

        return $this->jsonTrue('PDR deleted');
    }

    /** id => [kode => [nilai, catatan]] */
    private function scores(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach (TrnPdrDetailModel::whereIn('id_trn_pdr', $ids)->orderBy('kode_kompetensi')->get() as $d) {
            $out[(int) $d->id_trn_pdr][(string) $d->kode_kompetensi] = ['nilai' => (int) $d->nilai, 'catatan' => (string) $d->catatan];
        }

        return $out;
    }

    private function map_pdr($p, array $scores, bool $detail = false): array
    {
        $values = array_column($scores, 'nilai');
        $row = [
            'id' => (int) $p->id,
            'year' => (int) $p->year,
            'nik_staff' => (string) $p->nik_staff,
            'nama_staff' => (string) $p->nama_staff,
            'jabatan_staff' => (string) $p->jabatan_staff,
            'nik_leader' => (string) $p->nik_leader,
            'nama_leader' => (string) $p->nama_leader,
            'jabatan_leader' => (string) $p->jabatan_leader,
            'kode_lokasi' => (string) $p->kode_lokasi,
            'kode_lokasi_grup' => (string) $p->kode_lokasi_grup,
            'deskripsi' => (string) $p->deskripsi,
            'kelebihan' => (string) $p->kelebihan,
            'kelemahan' => (string) $p->kelemahan,
            'saran' => (string) $p->saran,
            'predikat' => (string) $p->predikat,
            'average' => $values ? round(array_sum($values) / count($values), 2) : null,
            'scores_count' => count($values),
            'created_at' => (string) $p->created_at,
            'updated_at' => (string) $p->updated_at,
            'created_by_name' => (string) ($p->created_by ? BiodataModel::where('nik', $p->created_by)->value('nama') : ''),
            'updated_by_name' => (string) ($p->updated_by ? BiodataModel::where('nik', $p->updated_by)->value('nama') : ''),
        ];
        if ($detail) {
            $names = MstKompetensiPdrModel::pluck('deskripsi', 'kode')->all();
            $row['details'] = array_values(array_map(fn ($k, $s) => ['kode_kompetensi' => (string) $k, 'deskripsi' => (string) ($names[$k] ?? ''),
                'nilai' => $s['nilai'], 'catatan' => $s['catatan']], array_keys($scores), $scores));
        }

        return $row;
    }

    private function check_header(array $input, ?int $self): array
    {
        $year = $input['year'] ?? null;
        $staff = trim((string) ($input['nik_staff'] ?? ''));
        $leader = trim((string) ($input['nik_leader'] ?? ''));
        $max = (int) Carbon::now()->format('Y') + 1;
        if (! is_numeric($year) || (int) $year != $year || (int) $year < 2000 || (int) $year > $max) {
            $this->jsonFalse("Year must be a year from 2000 to $max");
        }
        $year = (int) $year;
        if ($staff === '' || $leader === '') {
            $this->jsonFalse('Staff and leader are required');
        }
        if ($staff === $leader) {
            $this->jsonFalse('Staff and leader must be different employees');
        }
        $s = $this->employee($staff, 'Staff');
        $l = $this->employee($leader, 'Leader');
        $other = TrnPdrModel::where('nik_staff', $staff)->where('year', $year)->when($self, fn ($q) => $q->where('id', '!=', $self))->exists();
        if ($other) {
            $this->jsonFalse("{$s['nama']} already has a PDR for $year");
        }
        $text = [];
        foreach (['kelebihan' => 'Strengths', 'kelemahan' => 'Weaknesses', 'deskripsi' => 'Description'] as $k => $label) {
            $text[$k] = trim((string) ($input[$k] ?? ''));
            if ($k !== 'deskripsi' && $text[$k] === '') {
                $this->jsonFalse("$label is required");
            }
            if (mb_strlen($text[$k]) > 5000) {
                $this->jsonFalse("$label may not be longer than 5000 characters");
            }
        }
        $saran = (string) ($input['saran'] ?? '');
        if (! in_array($saran, self::SARAN, true)) {
            $this->jsonFalse('Recommendation must be one of '.implode(', ', self::SARAN));
        }
        $predikat = (string) ($input['predikat'] ?? '');
        if (! in_array($predikat, self::PREDIKAT, true)) {
            $this->jsonFalse('Predicate must be one of '.implode(', ', self::PREDIKAT));
        }

        return ['year' => $year, 'nik_staff' => $staff, 'nama_staff' => $s['nama'], 'jabatan_staff' => $s['jabatan'],
            'nik_leader' => $leader, 'nama_leader' => $l['nama'], 'jabatan_leader' => $l['jabatan'],
            'kode_lokasi' => $s['lokasi'], 'kode_lokasi_grup' => $s['grup'],
            'deskripsi' => $text['deskripsi'] === '' ? null : $text['deskripsi'], 'kelebihan' => $text['kelebihan'], 'kelemahan' => $text['kelemahan'],
            'saran' => $saran, 'predikat' => $predikat];
    }

    /** kode => [nilai, catatan]: every active competency once, a whole score in the scale */
    private function check_details(array $input): array
    {
        $list = $input['details'] ?? null;
        if (! is_array($list)) {
            $this->jsonFalse('Score every competency');
        }
        $active = MstKompetensiPdrModel::where('is_active', 1)->orderBy('kode')->pluck('kode')->map(fn ($k) => (string) $k)->all();
        $out = [];
        foreach (array_values($list) as $d) {
            $kode = (string) (is_array($d) ? ($d['kode_kompetensi'] ?? '') : '');
            if (! in_array($kode, $active, true)) {
                $this->jsonFalse("Competency $kode is not an active PDR competency");
            }
            if (isset($out[$kode])) {
                $this->jsonFalse("Competency $kode is scored twice");
            }
            $nilai = $d['nilai'] ?? null;
            if (! is_numeric($nilai) || (int) $nilai != $nilai || (int) $nilai < self::MIN_SCORE || (int) $nilai > self::MAX_SCORE) {
                $this->jsonFalse("Competency $kode: the score must be a whole number from ".self::MIN_SCORE.' to '.self::MAX_SCORE);
            }
            $note = trim((string) ($d['catatan'] ?? ''));
            if (mb_strlen($note) > 5000) {
                $this->jsonFalse("Competency $kode: the note may not be longer than 5000 characters");
            }
            $out[$kode] = ['nilai' => (int) $nilai, 'catatan' => $note];
        }
        $missing = array_values(array_diff($active, array_keys($out)));
        if ($missing) {
            $this->jsonFalse('Score every competency: '.implode(', ', $missing).' is not scored');
        }

        return $out;
    }

    /** the scores of the active competencies replace theirs; a score of a competency made inactive later stays */
    private function write_details(int $id, array $details, ?string $nik, string $now): void
    {
        $old = TrnPdrDetailModel::where('id_trn_pdr', $id)->get()->keyBy('kode_kompetensi');
        foreach ($details as $kode => $d) {
            $m = $old[$kode] ?? new TrnPdrDetailModel;
            if (! $m->exists) {
                $m->id_trn_pdr = $id;
                $m->kode_kompetensi = $kode;
                $m->created_at = $now;
                $m->created_by = $nik;
            }
            $m->nilai = $d['nilai'];
            $m->catatan = $d['catatan'];
            $m->updated_at = $now;
            $m->updated_by = $nik;
            $m->save();
        }
    }

    /**
     * The HRIS employee (Active), as on the day of saving: name, job title, work location and its location group. The old tables
     * need the NIK in mst_biodata and the location group in mst_lokasi_grup.
     */
    private function employee(string $nik, string $label): array
    {
        $e = DB::connection('hris')->table('employees')->where('employee_no', $nik)->first(['full_name', 'employment_status', 'job_title_code', 'physical_location_code']);
        if (! $e || $e->employment_status !== 'Active') {
            $this->jsonFalse("$label is not an active employee");
        }
        if (! BiodataModel::where('nik', $nik)->exists()) {
            $this->jsonFalse("$label $nik is not in the employee data of ESS yet");
        }
        $jabatan = $e->job_title_code
            ? (string) (DB::connection('hris')->table('master_records')->where('collection', '/posisi')->where('record_key', $e->job_title_code)->value('name') ?? $e->job_title_code)
            : '';
        $lokasi = $e->physical_location_code ? LokasiModel::where('kode', $e->physical_location_code)->first(['kode', 'kode_lokasi_grup']) : null;
        $grup = $lokasi && $lokasi->kode_lokasi_grup && LokasiGrupModel::where('kode', $lokasi->kode_lokasi_grup)->exists()
            ? (string) $lokasi->kode_lokasi_grup : '';
        if ($label === 'Staff' && $grup === '') {
            $this->jsonFalse('The work location of the staff ('.($e->physical_location_code ?: 'empty').') has no location group; set it in the employee data first');
        }

        return ['nama' => mb_substr((string) $e->full_name, 0, 100), 'jabatan' => mb_substr($jabatan, 0, 100),
            'lokasi' => $lokasi ? (string) $lokasi->kode : null, 'grup' => $grup];
    }

    // created_by / updated_by of the scores refer to mst_biodata: a HRIS user without an employee record leaves them empty
    private function biodata_nik(?string $nik): ?string
    {
        return $nik && BiodataModel::where('nik', $nik)->exists() ? $nik : null;
    }
}
