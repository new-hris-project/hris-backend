<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\CnbOverride;
use App\Services\Hris\Payroll\Q;
use Illuminate\Support\Facades\DB;

/**
 * The lists that a report needs besides posted payroll, in the form of port 3100. A report only gets the parts of
 * config/hris_reports.php, and only of employees in the data scope of the user.
 */
class ReportData
{
    public function __construct(private EmployeeScope $scope, private SalaryVault $vault, private SensitiveData $sensitive, private ModuleStore $modules)
    {
    }

    /** @param string[] $parts */
    public function get(object $user, array $parts): array
    {
        $rows = $this->scope->employees($user)->orderBy('employees.id')->get(['employees.*'])->keyBy('id');
        $no = $rows->map(fn ($e) => $e->employee_no)->all();
        $out = ['lists' => [], 'employees' => (object) [], 'families' => (object) []];
        foreach ($parts as $part) {
            match ($part) {
                'ptkp' => $out['lists']['/employee_ptkp'] = $this->assignments($no, 'PTKP', fn ($r) => ['mapped_ptkp_type' => $r->code, 'start_date' => $r->effective_from]),
                'kpp' => $out['lists']['/employee_kpp'] = $this->assignments($no, 'KPP', fn ($r) => ['mapped_kpp' => $r->code, 'start_date' => $r->effective_from]),
                'tk' => $out['lists']['/employee_bpjs_tk'] = $this->assignments($no, 'BPJS_EMPLOYMENT', fn ($r) => $this->member($r) + ['mapped_bpjs_tk' => $r->code, 'npp' => $r->registration_code, 'mapped_npp' => $r->registration_code]),
                'kes' => $out['lists']['/employee_bpjs_kesehatan'] = $this->assignments($no, 'BPJS_HEALTH', fn ($r) => $this->member($r) + ['mapped_bpjs_kesehatan_template' => $r->code, 'bu' => $r->registration_code, 'reason' => $r->reason_code]),
                'loans' => $out['lists']['/employee_loan'] = $this->loans($no),
                'terminations' => $out['lists']['/employee_termination'] = $this->terminations($no),
                'units_tk' => $out['lists']['/employee_npp_bpjs_tk'] = $this->module('/employee_npp_bpjs_tk'),
                'units_kes' => $out['lists']['/employee_npp_bpjs_kesehatan'] = $this->module('/employee_npp_bpjs_kesehatan'),
                'identity' => [$out['employees'], $out['families']] = $this->identity($rows),
                'religion' => $out['employees'] = $this->religion($rows),
                'basic' => $out['basic'] = $this->basic($no),
                'tax_numbers' => $out['tax_numbers'] = $this->taxNumbers(),
                'appraisal' => [$out['lists']['/performance_appraisal'], $out['lists']['/pdr_result']] = [$this->people('/performance_appraisal', $no), $this->pdr($no)],
                'details' => $out['families'] = $this->more($rows, (array) $out['families']),
            };
        }
        $out['lists']['/report_category'] = $this->module('/report_category');
        $out['lists']['/report_signatory'] = $this->module('/report_signatory');

        return array_map(fn ($x) => is_array($x) && ! $x ? (object) [] : $x, $out);
    }

    /** Records of an employee, from the oldest. */
    /**
     * The KPP of each employee as the report screens took it from the list of /employee_kpp (curRow: the record with the
     * latest start date, the later one of the list on the same date), for a report filtered on the server.
     *
     * @param  array<int, string>  $no  employee id => Employee ID
     * @return array<string, string> Employee ID => KPP code
     */
    public function kpp(array $no): array
    {
        $best = [];
        foreach ($this->assignments($no, 'KPP', fn ($r) => ['mapped_kpp' => $r->code, 'start_date' => $r->effective_from]) as $r) {
            $s = (string) $r['start_date'];
            $b = $best[$r['nik']] ?? null;
            if ($b === null || $s >= $b[0]) {
                $best[$r['nik']] = [$s, (string) $r['mapped_kpp']];
            }
        }

        return array_map(fn ($b) => $b[1], $best);
    }

    private function assignments(array $no, string $type, callable $map): array
    {
        $out = [];
        foreach (array_chunk(array_keys($no), 1000) as $ids) {
            $by = [];
            foreach ($this->db()->table('employee_assignments')->where('type', $type)->where('is_active', true)->whereIn('employee_id', $ids)->orderBy('employee_id')->orderBy('effective_from')->orderBy('id')->get() as $r) {
                $by[$r->employee_id][] = $r;
            }
            // the C&B Diary exceptions (KPP, NPP, templates) in their months, as the payroll uses them (the user, 11-12-2026)
            foreach (CnbOverride::load(array_keys($by)) as $id => $types) {
                if (isset($types[$type])) {
                    $rows = CnbOverride::apply(array_map(fn ($r) => (array) $r, $by[$id]), $types[$type], 'effective_from', ['code' => 'code', 'registration_code' => 'registration_code']);
                    $by[$id] = array_map(fn ($r) => (object) $r, $rows);
                }
            }
            foreach ($by as $id => $list) {
                $seen = [];
                foreach ($list as $r) {
                    // a record cut by an exception is listed once per part, each with an id of its own
                    $n = $seen[$r->id] = ($seen[$r->id] ?? 0) + 1;
                    $out[] = ['id' => $n > 1 ? $r->id.'.'.$n : $r->id, 'nik' => $no[$id]] + array_map(fn ($v) => $v ?? '', $map($r));
                }
            }
        }

        return $out;
    }

    private function member(object $r): array
    {
        return ['member_no' => $r->member_no_encrypted === null ? '' : $this->sensitive->open('employee:'.$r->type, $r->member_no_encrypted),
            'membership' => $r->is_member === null || $r->is_member ? 'Active' : 'Inactive', 'membership_date' => $r->_start ?? $r->effective_from, 'start_date' => $r->effective_from, 'end_of_membership' => $r->effective_to];
    }

    private function loans(array $no): array
    {
        $out = [];
        $rows = $this->db()->table('employee_loans as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->where('t.status', 'Posted')->orderBy('l.id')
            ->get(['l.*', 't.number', 't.effective_date', 't.legacy_id', 't.created_at as made']);
        foreach ($rows as $l) {
            if (! isset($no[$l->employee_id])) {
                continue;
            }
            $open = fn (string $c) => $l->{$c.'_encrypted'} === null ? 0 : Q::text(Q::n($this->vault->open(SalaryVault::purpose('employee_loans.'.$c, $l->employee_id), $l->{$c.'_encrypted'}))) + 0;
            $date = (string) $l->effective_date;
            $out[] = ['id' => ctype_digit((string) $l->legacy_id) ? (int) $l->legacy_id : $l->id, 'nik' => $no[$l->employee_id], 'loan_type' => $l->loan_type_code, 'handover_date' => (string) $l->handover_date,
                'effective_date' => substr($date, 0, 7) === $l->first_installment_period ? $date : $l->first_installment_period.'-01', 'total' => $open('principal_amount'), 'tenor' => (int) $l->tenor, 'tenor_orig' => (int) $l->original_tenor,
                'amount_per_month' => $open('installment_amount'), 'no_loan' => (string) $l->number, 'status' => 'Posted', 'created_at' => (string) $l->made, 'eliminated' => (string) $l->eliminated_at,
                'elim_out' => $open('eliminated_amount'), 'elim_type' => (string) $l->elimination_type];
        }

        return $out;
    }

    private function terminations(array $no): array
    {
        $out = [];
        foreach ($this->db()->table('transactions')->where('type', '/employee_termination')->whereIn('status', ['Open', 'Approved', 'Posted'])->orderBy('id')->get(['id', 'employee_id', 'effective_date', 'reason_code', 'status', 'data']) as $t) {
            if (isset($no[$t->employee_id])) {
                $d = json_decode((string) $t->data, true) ?: [];
                $out[] = ['id' => $t->id, 'nik' => $no[$t->employee_id], 'tanggal_efektif' => (string) $t->effective_date, 'kode_terminasi' => (string) ($d['kode_terminasi'] ?? $t->reason_code), 'status' => $t->status];
            }
        }

        return $out;
    }

    private function module(string $name): array
    {
        return array_map(fn ($r) => ['id' => $r->id, 'kode' => $r->record_key, 'aktif' => $r->status] + $r->fields, $this->modules->all($name, 'Active'));
    }

    private function religion($rows): object
    {
        $names = $this->db()->table('master_records')->where('collection', '/agama')->pluck('name', 'record_key');

        return (object) $rows->mapWithKeys(fn ($e) => [$e->employee_no => ['agama' => $e->religion_code === null ? '' : $names[$e->religion_code] ?? $e->religion_code]])->all();
    }

    /** The basic salary of today, for the files of BPJS. */
    private function basic(array $no): object
    {
        $all = app(SalaryService::class)->all(array_keys($no), HrisTime::today());

        return (object) array_combine($no, array_map(fn ($id) => $all[$id]['basic'] === null ? 0 : $all[$id]['basic'] + 0, array_keys($no)));
    }

    /** Tax numbers of the companies. */
    private function taxNumbers(): array
    {
        $out = [];
        foreach ($this->db()->table('master_records')->where('collection', '/npwp_perusahaan')->where('status', '!=', 'Deleted')->get(['id', 'data']) as $r) {
            $data = json_decode($r->data, true) ?: [];
            foreach (['npwp', 'npwp_coretax'] as $k) {
                $out[$r->id][$k] = isset($data[$k]['encrypted']) ? $this->sensitive->open('master:/npwp_perusahaan:'.$k, $data[$k]['encrypted']) : '';
            }
        }

        return $out;
    }

    /** Records of a module of employees, with the employee ID. */
    /** PDR of talent_development.trn_pdr (PdrRows), in the shape of a list row of the Facecard: result = the predicate */
    private function pdr(array $no): array
    {
        return array_map(fn ($r) => ['id' => $r['id'], 'nik' => $r['nik'], 'status' => 'Active', 'year' => $r['year'], 'result' => $r['predikat'], 'saran' => $r['saran']],
            app(PdrRows::class)->of(array_values($no)));
    }

    private function people(string $name, array $no): array
    {
        return array_values(array_map(fn ($r) => ['id' => $r->id, 'nik' => $no[$r->employee_id], 'status' => $r->status] + $r->fields,
            array_filter($this->modules->all($name), fn ($r) => isset($no[$r->employee_id]))));
    }

    /** Education, work experience and emergency contacts, for the report builder of Personal Data Center. */
    private function more($rows, array $families): object
    {
        $key = ['education' => 'education', 'job_experience' => 'jobexp', 'emergency' => 'emergency'];
        foreach ($this->db()->table('employee_details')->whereIn('section', array_keys($key))->where('is_active', true)->orderBy('employee_id')->orderBy('sequence')->get() as $d) {
            if (isset($rows[$d->employee_id])) {
                $families[$rows[$d->employee_id]->employee_no][$key[$d->section]][] = json_decode((string) $d->data, true) ?: [];
            }
        }

        return (object) $families;
    }

    /** Full numbers: the files for BPJS and Coretax need them. */
    private function identity($rows): array
    {
        $names = [];
        foreach (['/status_pernikahan' => 'marital_status_code', '/agama' => 'religion_code', '/negara' => 'nationality_code'] as $collection => $column) {
            $names[$column] = $this->db()->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->all();
        }
        $name = fn ($e, string $c) => $e->{$c} === null ? '' : ($names[$c][$e->{$c}] ?? $e->{$c});
        $people = $families = [];
        foreach ($rows as $e) {
            $people[$e->employee_no] = array_map(fn ($v) => $v ?? '', ['jenis_kelamin' => $e->gender, 'tanggal_lahir' => $e->birth_date, 'tempat_lahir' => $e->birth_place, 'status_pernikahan' => $name($e, 'marital_status_code'),
                'agama' => $name($e, 'religion_code'), 'kewarganegaraan' => $name($e, 'nationality_code'), 'golongan_darah' => $e->blood_type, 'alamat_ktp' => $e->id_card_address, 'alamat_domisili' => $e->domicile_address,
                'kode_pos' => $e->postal_code, 'no_telp_1' => $e->phone_1, 'email_pribadi' => $e->personal_email, 'email_kantor' => $e->work_email,
                'npwp' => $e->tax_number_encrypted === null ? '' : $this->sensitive->open('employee:tax_number', $e->tax_number_encrypted)]);
        }
        $details = $this->db()->table('employee_details')->whereIn('section', ['id_card', 'family'])->where('is_active', true)->orderBy('employee_id')->orderBy('sequence')->get();
        foreach ($details as $d) {
            if (isset($rows[$d->employee_id])) {
                $data = json_decode((string) $d->data, true) ?: [];
                $families[$rows[$d->employee_id]->employee_no][$d->section === 'family' ? 'family' : 'idcard'][] = $d->section === 'family' ? array_intersect_key($data, ['rel' => 1, 'nama' => 1])
                    : ['tipe' => $data['tipe'] ?? $d->type_code, 'no' => $d->number_encrypted === null ? '' : $this->sensitive->open('employee:id_card', $d->number_encrypted), 'exp' => (string) $d->date_to];
            }
        }

        return [(object) $people, (object) $families];
    }

    private function db()
    {
        return DB::connection('hris');
    }
}
