<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\Q;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Takes a backup of port 3100 into empty tables, as it is. Everything is saved together or not at all. What has no table
 * of its own is kept encrypted in module_records ("legacy:…" and "profile:…"), so nothing is lost. Messages only have
 * names of lists and counts.
 */
class ImportService
{
    private const SECTIONS = ['family' => 'family', 'education' => 'education', 'idcard' => 'id_card', 'emergency' => 'emergency', 'jobexp' => 'job_experience'];

    /** lists that are written by another step */
    private const DONE = ['/personal_data_center', '/employee_ptkp', '/employee_template_gaji', '/employee_bpjs_kesehatan', '/employee_bpjs_tk', '/employee_template_pph', '/employee_kpp',
        '/employee_location_history', '/employee_bank_account', '/cnb_exception', '/tp_ik_rate', '/tp_rate_annual', '/thr_setup', 'payruns', 'thr', 'leaveBal', '__x', 'policy'];

    private const SETTINGS = ['ltaArea', 'ltaMx', 'kppMem', 'sevTab', 'sev', 'so', 'bpjsPay', '/pph_tpl_item'];

    /** field of an employee on port 3100 => column */
    private const JOB = ['kode_perusahaan' => 'company_code', 'kode_lokasi_fisik' => 'physical_location_code', 'kode_department' => 'department_code', 'kode_posisi' => 'job_title_code',
        'kode_tingkat_jabatan' => 'job_level_code', 'kode_tipe_karyawan' => 'employee_type_code', 'kontrak_awal' => 'contract_start', 'kontrak_akhir' => 'contract_end'];

    private const META = ['id', 'created_at', 'created_by', 'updated_at', 'updated_by'];

    private array $in;

    private array $count;

    /** @var array<string, int> employee ID => id */
    private array $ids;

    /** @var array<int, object> */
    private array $employees;

    public function __construct(private SchemaService $schema, private SalaryVault $vault, private SensitiveData $sensitive, private EmployeeDetails $details,
        private ModuleStore $modules, private AuditService $audit)
    {
    }

    /** @return array<string, int> */
    public function run(array $backup): array
    {
        $this->in = $backup;
        $this->count = $this->ids = $this->employees = [];
        $this->db()->transaction(function () {
            $this->db()->table('settings')->where('setting_key', 'audit_head')->lockForUpdate()->first();
            foreach (['employees', 'transactions', 'master_records', 'module_records', 'payroll_runs', 'leave_entries'] as $t) {
                if ($this->db()->table($t)->exists()) {
                    throw new RuntimeException("The table $t is not empty. Nothing was changed.");
                }
            }
            $this->masters();
            $this->people();
            $this->transactions();
            $this->assignments();
            $this->payroll();
            $this->leave();
            $this->rest();
            $this->audit->add(['action' => 'Import', 'record' => 'Backup of port 3100', 'user_code' => 'SERVER', 'detail' => json_encode($this->count)]);
        });

        return $this->count;
    }

    /**
     * Port 3300: the masters of port 3200 stay as they are; a record of the old HRIS is added only when its key is not there
     * yet. Only the fields of the form are kept (the server refuses other fields when the record is saved again).
     */
    public function addMasters(array $lists): array
    {
        $this->count = [];
        $this->db()->transaction(function () use ($lists) {
            foreach ($lists as $name => $rows) {
                $c = $this->schema->collection($name);
                $have = array_flip(array_map('mb_strtolower', $this->db()->table('master_records')->where('collection', $name)->pluck('record_key')->all()));
                foreach ($rows as $r) {
                    $key = implode('|', array_map(fn ($k) => (string) ($r[$k] ?? ''), $c['key']));
                    if ($key === '' || isset($have[mb_strtolower($key)])) {
                        continue;
                    }
                    $have[mb_strtolower($key)] = 1;
                    $this->master($name, $c, array_intersect_key($r, $c['fields'] + array_flip([...($c['extra'] ?? []), 'aktif', 'status'])), $key);
                }
            }
        });

        return $this->count;
    }

    /**
     * Port 3300: the employees, their transactions, assignments and payroll from the old HRIS, into a database that keeps its
     * masters and settings (those of port 3200). The employee tables must be empty.
     */
    public function runPeople(array $backup): array
    {
        $this->in = $backup;
        $this->count = $this->ids = $this->employees = [];
        $this->db()->transaction(function () {
            foreach (['employees', 'transactions', 'payroll_runs', 'payroll_results', 'leave_entries', 'employee_assignments', 'employee_details', 'employee_bank_accounts'] as $t) {
                if ($this->db()->table($t)->exists()) {
                    throw new RuntimeException("The table $t is not empty. Nothing was changed.");
                }
            }
            $this->people();
            $this->transactions();
            $this->assignments();
            $this->payroll();
            $this->audit->add(['action' => 'Import', 'record' => 'Backup of the old HRIS (port 3300)', 'user_code' => 'SERVER', 'detail' => json_encode($this->count)]);
        });

        return $this->count;
    }

    private function master(string $name, array $c, array $r, string $key): void
    {
        $data = array_diff_key($r, array_flip([...self::META, 'aktif', 'status', '__undo']));
        foreach ($c['fields'] as $k => $f) {
            if (! empty($f['secret'])) {
                $data[$k] = ($data[$k] ?? '') === '' ? null : $this->sensitive->seal('master:'.$name.':'.$k, (string) $data[$k]);
            }
        }
        $get = fn (?string $k) => $k !== null && is_scalar($r[$k] ?? null) && (string) $r[$k] !== '' ? (string) $r[$k] : null;
        $this->db()->table('master_records')->insert(['collection' => $name, 'record_key' => $key, 'name' => $get($c['name']) === null ? null : mb_substr($get($c['name']), 0, 255),
            'parent_key' => $get($c['parent']), 'effective_from' => $this->date($get($c['from'])), 'effective_to' => $this->date($get($c['to'])),
            'status' => in_array('Inactive', [$r['aktif'] ?? '', $r['status'] ?? ''], true) ? 'Inactive' : 'Active',
            'data' => $this->json($this->vault->sealJson($data, SalaryVault::purpose('master_records.data', $name.'|'.$key), config('hris.salary_masters')[$name] ?? [])),
            'legacy_table' => mb_substr('old HRIS '.$name, 0, 100), 'legacy_id' => mb_substr($key, 0, 100), 'created_at' => HrisTime::now()]);
        $this->add('masters '.$name);
    }

    private function masters(): void
    {
        foreach ($this->schema->collections() as $name) {
            $c = $this->schema->collection($name);
            $seen = [];
            foreach ($this->list($name) as $r) {
                $data = array_diff_key($r, array_flip([...self::META, 'aktif', 'status', '__undo']));
                $key = implode('|', array_map(fn ($k) => (string) ($r[$k] ?? ''), $c['key']));
                $plain = json_encode($data);
                if (isset($seen[mb_strtolower($key)])) {
                    if ($seen[mb_strtolower($key)] !== $plain) {
                        throw new RuntimeException("$name has two different records with one key. Nothing was changed.");
                    }
                    $this->add('duplicate masters skipped');

                    continue;
                }
                $seen[mb_strtolower($key)] = $plain;
                foreach ($c['fields'] as $k => $f) {
                    if (! empty($f['secret'])) {
                        $data[$k] = ($data[$k] ?? '') === '' ? null : $this->sensitive->seal('master:'.$name.':'.$k, (string) $data[$k]);
                    }
                }
                $get = fn (?string $k) => $k !== null && is_scalar($r[$k] ?? null) && (string) $r[$k] !== '' ? (string) $r[$k] : null;
                $this->db()->table('master_records')->insert(['collection' => $name, 'record_key' => $key, 'name' => $get($c['name']) === null ? null : mb_substr($get($c['name']), 0, 255),
                    'parent_key' => $get($c['parent']), 'effective_from' => $this->date($get($c['from'])), 'effective_to' => $this->date($get($c['to'])),
                    'status' => in_array('Inactive', [$r['aktif'] ?? '', $r['status'] ?? ''], true) ? 'Inactive' : 'Active',
                    'data' => $this->json($this->vault->sealJson($data, SalaryVault::purpose('master_records.data', $name.'|'.$key), config('hris.salary_masters')[$name] ?? [])),
                ] + $this->legacy($name, $r) + $this->made($r));
                $this->add('masters');
            }
        }
        foreach ($this->in['policy'] ?? [] as $key => $value) {
            $this->db()->table('master_records')->insert(['collection' => '/policy', 'record_key' => $key, 'name' => $key, 'status' => 'Active', 'data' => $this->json($value), 'created_at' => HrisTime::now()]);
            $this->add('policies');
        }
    }

    private function people(): void
    {
        $code = fn (string $master, ?string $name) => $name === null || $name === '' ? null : ($this->db()->table('master_records')->where('collection', $master)->where('name', $name)->value('record_key'));
        foreach ($this->list('/personal_data_center') as $e) {
            $t = fn (string $k) => ($e[$k] ?? '') === '' ? null : trim((string) $e[$k]);
            $row = [
                'employee_no' => (string) $e['nik'], 'previous_employee_no' => $t('nik_lama'), 'full_name' => (string) $e['nama'], 'employment_status' => $e['status'] === 'Active' ? 'Active' : 'Inactive',
                'company_code' => (string) $t('kode_perusahaan'), 'department_code' => (string) $t('kode_department'), 'job_title_code' => (string) $t('kode_posisi'), 'job_level_code' => (string) $t('kode_tingkat_jabatan'),
                'employee_type_code' => (string) $t('kode_tipe_karyawan'), 'grade_code' => mb_strtoupper(mb_substr((string) $t('kode_tingkat_jabatan'), 0, 1)) ?: null,
                'physical_location_code' => (string) $t('kode_lokasi_fisik'), 'payroll_location_code' => (string) $t('kode_lokasi_payroll'), 'cost_center_code' => $t('cost_center'),
                'homebase_code' => $code('/lokasi', $t('homebase')), 'point_of_hire_code' => $t('poh'), 'join_date' => $e['tanggal_bergabung'], 'start_date' => $this->date($t('tanggal_awal')),
                'contract_start' => $this->date($t('kontrak_awal')), 'contract_end' => $this->date($t('kontrak_akhir')), 'resign_date' => $this->date($t('tanggal_resign')), 'termination_code' => $t('kode_terminasi'),
                'gender' => in_array($t('jenis_kelamin'), ['Male', 'Female'], true) ? $t('jenis_kelamin') : null, 'birth_date' => $this->date($t('tanggal_lahir')), 'birth_place' => $t('tempat_lahir'),
                'marital_status_code' => $t('kode_status_pernikahan'), 'religion_code' => $t('kode_agama'), 'ethnicity_code' => $t('kode_etnis'), 'nationality_code' => $code('/negara', $t('kewarganegaraan')),
                'blood_type' => $t('golongan_darah'), 'is_foreign_worker' => Nationality::isForeign($code('/negara', $t('kewarganegaraan')), ($e['tenaga_asing'] ?? '') === 'Yes'), 'work_email' => self::emailOrNull($t('email_kantor')), 'personal_email' => self::emailOrNull($t('email_pribadi')),
                'phone_1' => $t('no_telp_1'), 'phone_2' => $t('no_telp_2'), 'home_phone' => $t('no_telp_rumah'), 'id_card_address' => $t('alamat_ktp'), 'domicile_address' => $t('alamat_domisili'), 'postal_code' => $t('kode_pos'),
            ] + $this->details->sealed('tax_number', 'employee:tax_number', $t('npwp')) + $this->legacy('/personal_data_center', $e) + $this->made($e);
            $id = $this->db()->table('employees')->insertGetId($row);
            $this->ids[$e['nik']] = $id;
            $this->employees[$id] = (object) ($row + ['id' => $id]);
            $salary = $this->opening($e);
            if ($salary !== '') {
                $this->db()->table('employees')->where('id', $id)->update(['base_salary_encrypted' => $this->vault->seal(SalaryVault::purpose('employees.base_salary', $id), $salary)]);
            }
            $this->add('employees');
            foreach ($this->in['__x'][$e['nik']] ?? [] as $section => $rows) {
                $this->profile($id, (string) $e['nik'], $section, is_array($rows) ? $rows : []);
            }
        }
        $later = array_diff(array_keys($this->in['__x'] ?? []), array_keys($this->ids));
        if ($later) {
            throw new RuntimeException(count($later).' profiles have no employee. Nothing was changed.');
        }
    }

    /** The salary before the first posted SK that changes the basic salary, or the salary of today. */
    private function opening(array $e): string
    {
        $sk = array_values(array_filter($this->list('/trn_personal_salary'), fn ($r) => (string) $r['nik'] === (string) $e['nik'] && ($r['status'] ?? '') === 'Posted' && (float) ($r['upah_baru'] ?? 0) > 0));
        usort($sk, fn ($a, $b) => [$a['posted_at'] ?? '', $a['__pseq'] ?? 0, $a['id']] <=> [$b['posted_at'] ?? '', $b['__pseq'] ?? 0, $b['id']]);
        $v = $sk && ($sk[0]['upah_lama'] ?? '') !== '' ? $sk[0]['upah_lama'] : ($e['upah'] ?? '');

        return $v === '' || $v === null ? '' : Q::text($v);
    }

    private function profile(int $id, string $no, string $section, array $rows): void
    {
        $to = self::SECTIONS[$section] ?? null;
        foreach (array_values($rows) as $i => $r) {
            if ($to === null) {
                $this->module('profile:'.$section, $no.'|'.($i + 1), [], (array) $r, $id);

                continue;
            }
            $s = config('hris_employee.sections')[$to];
            $get = fn (string $k) => isset($s[$k]) && ($r[$s[$k]] ?? '') !== '' ? (string) $r[$s[$k]] : null;
            $number = isset($s['number']) ? $this->details->sealed('number', 'employee:'.$to, $get('number')) : [];
            $this->db()->table('employee_details')->insert($number + ['employee_id' => $id, 'section' => $to, 'sequence' => $i + 1, 'name' => $get('name') === null ? null : mb_substr($get('name'), 0, 255),
                'type_code' => $get('type') === null ? null : mb_substr($get('type'), 0, 50), 'date_from' => $this->date($get('from')), 'date_to' => $this->date($get('to')), 'is_active' => true,
                'data' => $this->json(array_diff_key($r, isset($s['number']) ? [$s['number'] => 1] : [])), 'created_at' => HrisTime::now()]);
            $this->add('employee details');
        }
    }

    private function transactions(): void
    {
        foreach (config('hris_transactions') as $type => $t) {
            $fields = $this->schema->transaction($type)['fields'];
            $rows = $this->list($type);
            usort($rows, fn ($a, $b) => $a['id'] <=> $b['id']);
            foreach ($rows as $r) {
                $employee = $this->ids[$r['nik']] ?? throw new RuntimeException("$type has an employee that is not in the list. Nothing was changed.");
                $data = [];
                foreach ($fields as $k => $f) {
                    $v = $r[$k] ?? '';
                    $data[$k] = is_array($v) ? $this->json($v) : (in_array($f['type'], ['money', 'num', 'pct'], true) && $v !== '' ? Q::text($v) : (string) $v);
                }
                if (isset($t['period'])) {
                    $data[$t['period']] = substr($data[$t['period']], 0, 7);
                }
                $get = fn (string $k) => isset($t[$k]) && ($data[$t[$k]] ?? '') !== '' ? $data[$t[$k]] : null;
                $items = $type === SalaryService::TYPE ? $this->items($r) : null;
                if ($items !== null) {
                    $own = array_diff_key($items, [config('hris.basic_items')[0] => 1]);
                    ksort($own, SORT_STRING);
                    $data['sk_items'] = $own ? $this->json($own) : '';
                }
                $status = match (true) {
                    in_array($r['status'], ['Open', 'Approved', 'Posted'], true) => $r['status'], default => 'Canceled'
                };
                $period = $get('period');
                $e = $this->employees[$employee];
                $number = $this->first($r, ['no_pcn', 'no_trm', 'nomor_pelanggaran', 'no_award', 'no_surat', 'no_loan', 'nomor']);
                $id = $this->db()->table('transactions')->insertGetId([
                    'type' => $type, 'number' => $number, 'employee_id' => $employee, 'company_code' => $e->company_code, 'location_code' => $e->physical_location_code,
                    'department_code' => $e->department_code, 'job_level_code' => $e->job_level_code, 'transaction_date' => $period !== null ? $period.'-01' : $get('date'),
                    'effective_date' => $this->date($get('effective')), 'effective_to' => $this->date($get('to')), 'period' => $period, 'reason_code' => $get('reason'), 'description' => $get('description'),
                    'status' => $status, 'approved_at' => $this->time($r['approved_at'] ?? null), 'posted_at' => $status === 'Posted' ? $this->time($r['posted_at'] ?? $r['created_at'] ?? null) ?? HrisTime::now() : null,
                    // data from before HRIS cannot be changed; what the users posted here can still be unposted
                    'is_historical' => $status === 'Canceled' || ($status === 'Posted' && in_array($r['created_by'] ?? '', ['Migration', 'System', 'Upload'], true)),
                    'data' => $this->json($this->vault->sealJson($data + ['_source' => $this->private($r, $fields)], SalaryVault::purpose('transactions.data', $employee), ['_source', ...config('hris.salary_fields')])),
                ] + $this->moved($type, $employee, $r) + $this->legacy($type, $r) + $this->made($r));
                $this->lines($id, $employee, $type, $t, $data, $items);
                if ($type === '/employee_loan' && $status === 'Posted') {
                    $this->loan($id, $employee, $r);
                }
                $this->add($type);
            }
        }
    }

    /** What a posted PCN changed. Payroll needs it for the months before its effective date, and Unpost to put it back. */
    private function moved(string $type, int $employee, array $r): array
    {
        if ($type !== '/employee_movement' || ($r['status'] ?? '') !== 'Posted' || ! isset($r['__undo']['e'])) {
            return [];
        }
        $changes = [];
        foreach (self::JOB as $k => $column) {
            if (isset($r['__undo']['e'][$k])) {
                $changes[$column] = array_map(fn ($v) => $v === null ? null : ((string) json_decode($v) === '' ? null : (string) json_decode($v)), $r['__undo']['e'][$k]);
            }
        }
        if (isset($changes['job_level_code'])) {
            $changes['grade_code'] = array_map(fn ($v) => mb_strtoupper(mb_substr((string) $v, 0, 1)) ?: null, $changes['job_level_code']);
        }

        return ['undo_data' => $this->json($this->vault->sealJson(['employee' => $changes], SalaryVault::purpose('transactions.undo_data', $employee), config('hris.salary_fields')))];
    }

    /** What the server does not use, for example who approved it. */
    private function private(array $r, array $fields): array
    {
        return array_diff_key($r, $fields, array_flip(['nik', 'nama', 'name', '__undo']));
    }

    /** @return array<string, string> */
    private function items(array $r): array
    {
        $v = $r['sk_items'] ?? '';
        $v = is_array($v) ? $v : (json_decode((string) $v, true) ?: []);
        unset($v['_nik']);
        $out = array_map(fn ($x) => Q::text($x), $v);

        // a basic of exactly 0 stops the basic salary (a commissioner of the old HRIS paid an honorarium; 12-12-2026)
        $basic = (string) ($r['upah_baru'] ?? '');

        return (float) $basic > 0 || $basic === '0' ? [config('hris.basic_items')[0] => Q::text($basic)] + $out : $out;
    }

    private function lines(int $id, int $employee, string $type, array $t, array $data, ?array $items): void
    {
        $seal = fn (string $v) => $this->vault->seal(SalaryVault::purpose('transaction_lines.amount', $employee), $v);
        $n = 0;
        foreach ($items ?? [] as $code => $amount) {
            $this->db()->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => ++$n, 'item_code' => (string) $code, 'amount_encrypted' => $seal($amount)]);
        }
        if (isset($t['line'])) {
            $get = fn (string $k) => isset($t['line'][$k]) && ($data[$t['line'][$k]] ?? '') !== '' ? $data[$t['line'][$k]] : null;
            $this->db()->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $get('item'), 'amount_encrypted' => $seal((string) $get('amount')),
                'quantity' => $get('quantity'), 'effective_from' => $this->date($get('from')), 'effective_to' => $this->date($get('to'))]);
        }
    }

    private function loan(int $id, int $employee, array $r): void
    {
        $seal = fn (string $c, mixed $v) => ($v ?? '') === '' ? null : $this->vault->seal(SalaryVault::purpose('employee_loans.'.$c, $employee), Q::text($v));
        $monthly = Q::zero($r['amount_per_month'] ?? 0) ? Q::floor(Q::div($r['total'], (int) ($r['tenor'] ?? 0) ?: 1)) : $r['amount_per_month'];
        $this->db()->table('employee_loans')->insert(['transaction_id' => $id, 'employee_id' => $employee, 'loan_type_code' => (string) $r['loan_type'], 'handover_date' => $this->date($r['handover_date'] ?? null),
            'first_installment_period' => substr($r['effective_date'], 0, 7), 'principal_amount_encrypted' => $seal('principal_amount', $r['total']), 'original_tenor' => (int) (($r['tenor_orig'] ?? '') ?: $r['tenor']),
            'tenor' => (int) $r['tenor'], 'installment_amount_encrypted' => $seal('installment_amount', $monthly), 'eliminated_at' => $this->date($r['eliminated'] ?? null),
            'eliminated_amount_encrypted' => ($r['eliminated'] ?? '') === '' ? null : $seal('eliminated_amount', $r['elim_out'] ?? 0), 'elimination_type' => $this->first($r, ['elim_type']), 'elimination_reason' => $this->first($r, ['elim_reason']),
            'created_at' => HrisTime::now()]);
    }

    private function assignments(): void
    {
        $add = function (string $list, string $type, callable $map) {
            foreach ($this->list($list) as $r) {
                $id = $this->ids[$r['nik']] ?? throw new RuntimeException("$list has an employee that is not in the list. Nothing was changed.");
                $v = $map($r, $this->employees[$id]);
                $member = array_key_exists('member_no', $v) ? $this->details->sealed('member_no', 'employee:'.$type, $v['member_no']) : [];
                unset($v['member_no']);
                $this->db()->table('employee_assignments')->insert(array_map(fn ($x) => $x === '' ? null : $x, $v) + $member
                    + ['employee_id' => $id, 'type' => $type, 'is_active' => true] + $this->legacy($list, $r) + $this->made($r));
                $this->add($list);
            }
        };
        $template = array_column($this->list('/pph_template'), 'kode', 'nama');
        $or = fn (mixed $a, string $b) => $this->date(is_string($a) ? $a : null) ?? $b;
        $add('/employee_ptkp', 'PTKP', fn ($r, $e) => ['code' => $r['mapped_ptkp_type'], 'effective_from' => ($r['tahun'] ?? '') !== '' ? $r['tahun'].'-01-01' : $or($r['start_date'] ?? null, $e->join_date)]);
        $add('/employee_kpp', 'KPP', fn ($r, $e) => ['code' => $r['mapped_kpp'], 'effective_from' => $or($r['start_date'] ?? null, $e->join_date)]);
        $add('/employee_template_pph', 'PPH_TEMPLATE', fn ($r, $e) => ['code' => $template[$r['mapped_pph_template']] ?? $r['mapped_pph_template'], 'effective_from' => $or($r['effective_date'] ?? null, $e->join_date)]);
        $add('/employee_template_gaji', 'SALARY_TEMPLATE', fn ($r, $e) => ['code' => $r['template_code'], 'effective_from' => $or($r['effective_date'] ?? null, $e->join_date)]);
        $add('/employee_location_history', 'LOCATION', fn ($r, $e) => ['code' => $r['kode_lokasi_fisik'], 'effective_from' => $or($r['tanggal_mulai'] ?? null, $e->join_date)]);
        $add('/employee_bpjs_kesehatan', 'BPJS_HEALTH', fn ($r, $e) => ['code' => $r['mapped_bpjs_kesehatan_template'] ?? '', 'registration_code' => $r['bu'] ?? '', 'member_no' => $r['member_no'] ?? '',
            'is_member' => ($r['membership'] ?? '') !== 'Inactive', 'reason_code' => $r['reason'] ?? '', 'effective_from' => $or($r['membership_date'] ?? null, $e->join_date), 'effective_to' => $this->date($r['end_of_membership'] ?? null)]);
        $add('/employee_bpjs_tk', 'BPJS_EMPLOYMENT', fn ($r, $e) => ['code' => $r['mapped_bpjs_tk'] ?? '', 'registration_code' => $r['mapped_npp'] ?? $r['npp'] ?? '', 'member_no' => $r['member_no'] ?? '',
            'is_member' => ($r['membership'] ?? '') !== 'Inactive', 'effective_from' => $or($r['membership_date'] ?? null, $e->join_date), 'effective_to' => $this->date($r['end_of_membership'] ?? null)]);
        foreach ($this->list('/employee_bank_account') as $r) {
            $id = $this->ids[$r['nik']];
            $this->db()->table('employee_bank_accounts')->insert($this->details->sealed('account', 'employee:bank_account', $r['no_rekening'] ?? '') + [
                'employee_id' => $id, 'bank_code' => $r['kode_bank'] ?: null, 'account_holder' => $r['nama_rekening'] ?: null, 'account_type' => ($r['tipe_akun'] ?? '') === 'CASH' ? 'CASH' : 'TAB',
                'effective_from' => $or($r['tanggal_efektif'] ?? null, $this->employees[$id]->join_date), 'is_active' => true] + $this->legacy('/employee_bank_account', $r) + $this->made($r));
            $this->add('/employee_bank_account');
        }
    }

    private function payroll(): void
    {
        foreach (['payruns' => 'Salary', 'thr' => 'THR'] as $list => $type) {
            foreach ($this->in[$list] ?? [] as $run) {
                $groups = [];
                foreach ($run['rows'] as $row) {
                    $groups[$type === 'THR' ? (string) ($row['thr_kode'] ?? $row['nama_grup_tunjangan'] ?? '') : ''][] = $row;
                }
                foreach ($groups as $code => $rows) {
                    $posted = count(array_filter($rows, fn ($r) => ($r['is_posted'] ?? '') === 'Yes'));
                    $old = $type === 'THR' || isset($rows[0]['calc']['hist']);
                    $id = $this->db()->table('payroll_runs')->insertGetId(['type' => $type, 'code' => mb_substr((string) $code, 0, 50), 'period' => $run['period'],
                        'status' => match (true) {
                            ($run['status'] ?? '') === 'Paid' => 'Paid', ($run['transfer'] ?? '') !== '' => 'Transferred', $posted === count($rows) => 'Posted', default => 'Processed'
                        }, 'transfer_date' => $this->date($run['transfer'] ?? null), 'payment_date' => $this->date($run['paid'] ?? null), 'engine_version' => $old ? 'before HRIS' : 'port 3100',
                        'is_historical' => $old, 'legacy_table' => $list, 'legacy_id' => $run['period'].'|'.$code, 'created_at' => HrisTime::now()]);
                    foreach ($rows as $row) {
                        $this->result($id, $type, $run['period'], $row);
                    }
                }
            }
        }
    }

    private function result(int $run, string $type, string $period, array $row): void
    {
        $employee = $this->ids[$row['nik']] ?? throw new RuntimeException('A payroll result has no employee. Nothing was changed.');
        $calc = $this->numbers($row['calc'] ?? []);
        $names = array_diff_key($row, array_flip(['calc', 'nik', 'nama', 'is_posted', 'revision']));
        // a second payment of the same run and employee (the old HRIS paid Bonus May 2026 twice; the user, 12-12-2026)
        $revision = max(1, (int) ($row['revision'] ?? 1));
        $totals = $type === 'Salary' ? $calc + ['row' => $names] : ['total' => Q::text($row['upah']), 'pph' => Q::text($row['pph'] ?? 0), 'parts' => $this->numbers($row['parts'] ?? []), 'row' => $this->numbers($names)];
        $posted = ($row['is_posted'] ?? '') === 'Yes';
        $id = $this->db()->table('payroll_results')->insertGetId(['run_id' => $run, 'employee_id' => $employee, 'revision' => $revision, 'status' => $posted ? 'Posted' : 'Processed', 'company_code' => ($row['kode_perusahaan'] ?? '') ?: null,
            'payroll_location_code' => ($row['kode_lokasi_payroll'] ?? '') ?: null, 'department_code' => ($row['kode_department'] ?? '') ?: null,
            'physical_location_code' => ($row['kode_lokasi_fisik'] ?? '') ?: null, 'job_level_code' => ($row['kode_tingkat_jabatan'] ?? '') ?: null, 'employee_type_code' => ($row['kode_tipe_karyawan'] ?? '') ?: null, 'job_title_code' => ($row['kode_posisi'] ?? '') ?: null, 'join_date' => $this->date($row['tanggal_bergabung'] ?? null),
            'resign_date' => $this->date($row['tanggal_resign'] ?? null), 'tax_status_code' => $calc['ptkp'] ?? null, 'tax_category' => $calc['cat'] ?? $row['cat'] ?? null,
            'totals_encrypted' => $this->vault->seal(SalaryVault::purpose('payroll_results.totals', $employee), $this->json($totals)),
            'posted_at' => $posted ? $this->time(($row['tanggal_posting'] ?? '') ?: $period.'-25') : null, 'legacy_table' => strtolower($type), 'legacy_id' => $run.'|'.$row['nik'].($revision > 1 ? '|'.$revision : ''), 'created_at' => HrisTime::now()]);
        $rows = $type === 'Salary' ? [['', $calc['basic'] ?? '0', 'I01'], ...($calc['comp'] ?? [])] : array_map(fn ($p) => ['', $p[1], $p[0]], $totals['parts']);
        $lines = [];
        foreach ($rows as $r) {
            if (! Q::zero($r[1])) {
                $lines[] = ['result_id' => $id, 'line_no' => count($lines) + 1, 'item_code' => mb_substr((string) ($r[2] ?? '') ?: '-', 0, 50), 'kind' => Q::pos($r[1]) ? 'Income' : 'Deduction',
                    'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('payroll_result_lines.amount', $employee), Q::text($r[1]))];
            }
        }
        $this->db()->table('payroll_result_lines')->insert($lines);
        $this->add('payroll results');
        $this->add('payroll lines', count($lines));
    }

    /** Opening balances: the entitlement of a year and what was taken of it. */
    private function leave(): void
    {
        foreach ($this->in['leaveBal'] ?? [] as $i => $b) {
            $id = $this->ids[$b['nik']] ?? throw new RuntimeException('A leave balance has no employee. Nothing was changed.');
            $base = ['employee_id' => $id, 'leave_type_code' => 'Annual Leave', 'entitlement_year' => (int) $b['tahun'], 'expires_on' => $this->date($b['exp'] ?? null), 'description' => mb_substr((string) ($b['note'] ?? ''), 0, 500) ?: null, 'created_at' => HrisTime::now()];
            foreach (['Entitlement' => (string) ($b['ent'] ?? 0), 'Carry' => (string) ($b['carry'] ?? 0), 'Taken' => '-'.($b['taken'] ?? 0)] as $kind => $days) {
                // the carried days are already part of the entitlement on port 3100
                if ($kind === 'Carry' || Q::zero($days)) {
                    continue;
                }
                $this->db()->table('leave_entries')->insert(['kind' => $kind, 'days' => $days, 'legacy_table' => 'leaveBal', 'legacy_id' => $i.'|'.$kind] + $base);
                $this->add('leave entries');
            }
            if (! Q::zero($b['carry'] ?? 0)) {
                $this->module('legacy:leave_carry', (string) $i, [], $b, $id);
            }
        }
    }

    private function rest(): void
    {
        foreach ($this->list('/cnb_exception') as $r) {
            $this->module('/cnb_exception', (string) $r['id'], ['code' => $r['kode_komponen_gaji'], 'type' => $r['tipe'], 'from' => $r['tanggal_awal'], 'to' => $r['tanggal_akhir'] ?? '', 'reason' => $r['alasan'] ?? ''],
                ['amount' => Q::text($r['nominal'] ?? 0)], $this->ids[$r['nik']], ($r['aktif'] ?? '') === 'Inactive' ? 'Inactive' : 'Active');
        }
        foreach ($this->list('/tp_ik_rate') as $r) {
            preg_match('/^(\d{4})-(\d\d)|^(\d{1,2})[-\/](\d{4})$/', (string) $r['bulan'], $m);
            $period = ($m[1] ?? '') !== '' ? $m[1].'-'.$m[2] : $m[4].'-'.str_pad($m[3], 2, '0', STR_PAD_LEFT);
            $this->module('/tp_ik_rate', $r['nik'].'|'.$period, ['period' => $period, 'tp_rate' => Q::text($r['tp_rate'] ?? 0), 'ik_rate' => Q::text($r['ik_rate'] ?? 0)], [], $this->ids[$r['nik']]);
        }
        foreach ($this->list('/tp_rate_annual') as $r) {
            $this->module('/tp_rate_annual', implode('|', [$r['tahun'], $r['scope'] ?? '', $r['scode'] ?? '', $r['ver']]), $this->numbers(array_diff_key($r, array_flip([...self::META, 'status']))), [], null, $r['status']);
        }
        foreach ($this->list('/thr_setup') as $r) {
            $this->module('/thr_setup', (string) $r['kode'], $this->numbers(array_diff_key($r, array_flip([...self::META, 'aktif']))), [], null, ($r['aktif'] ?? '') === 'Inactive' ? 'Inactive' : 'Active');
        }
        foreach (self::SETTINGS as $name) {
            if (! empty($this->in[$name])) {
                $this->module('_setting', $name, [], ['value' => $this->in[$name]]);
            }
        }
        $known = array_merge(self::DONE, self::SETTINGS, $this->schema->collections(), array_keys(config('hris_transactions')));
        foreach (array_diff(array_keys($this->in), $known) as $name) {
            $value = $this->in[$name];
            if ($value === null || $value === [] || $value === '') {
                continue;
            }
            $rows = is_array($value) && array_is_list($value) && is_array($value[0] ?? null) ? $value : [['value' => $value]];
            foreach ($rows as $i => $r) {
                $this->module('legacy:'.$name, (string) ($i + 1), [], (array) $r, $this->ids[$r['nik'] ?? ''] ?? null);
            }
        }
    }

    private function module(string $collection, string $key, array $data, array $private, ?int $employee = null, string $status = 'Active'): void
    {
        $e = $employee === null ? null : $this->employees[$employee];
        $collection = mb_substr($collection, 0, 100);
        $this->db()->table('module_records')->insert($this->modules->columns($collection, $key, $data, $private) + ['collection' => $collection, 'record_key' => $key, 'employee_id' => $employee,
            'company_code' => $e?->company_code, 'location_code' => $e?->physical_location_code, 'department_code' => $e?->department_code, 'job_level_code' => $e?->job_level_code,
            'status' => $status, 'created_at' => HrisTime::now()]);
        $this->add(str_starts_with($collection, 'legacy:') ? 'other lists (encrypted)' : $collection);
    }

    /** Numbers as exact text, at every level. */
    private function numbers(mixed $v): mixed
    {
        return is_array($v) ? array_map($this->numbers(...), $v) : (is_int($v) || is_float($v) ? Q::text($v) : $v);
    }

    private function list(string $name): array
    {
        $v = $this->in[$name] ?? [];

        return is_array($v) && array_is_list($v) ? $v : [];
    }

    private function legacy(string $table, array $r): array
    {
        return ['legacy_table' => $table, 'legacy_id' => isset($r['id']) ? (string) $r['id'] : null];
    }

    private function made(array $r): array
    {
        return ['created_at' => $this->time($r['created_at'] ?? null) ?? HrisTime::now()];
    }

    private function first(array $r, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (($r[$k] ?? '') !== '') {
                return (string) $r[$k];
            }
        }

        return null;
    }

    private function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d\d-\d\d/', $v) ? substr($v, 0, 10) : null;
    }

    /** Port 3100 writes the time of Jakarta. */
    private function time(mixed $v): ?string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d\d-\d\d( \d\d:\d\d)?/', $v, $m)) {
            return null;
        }

        return (new DateTimeImmutable($m[0], new DateTimeZone('Asia/Jakarta')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private function json(mixed $v): string
    {
        return json_encode($v === [] ? (object) [] : $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private function add(string $what, int $n = 1): void
    {
        $this->count[$what] = ($this->count[$what] ?? 0) + $n;
    }

    private function db()
    {
        return DB::connection('hris');
    }

    /** Old data holds the ethnicity code (E006...) in email_kantor: keep only a real email address. */
    private static function emailOrNull($v): ?string
    {
        $v = trim((string) $v);

        return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
    }
}
