<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use TCPDF;

/**
 * Mantan Pegawai (the user, 12-12-2026): the PPh 21 of a payment to a former employee (Pasal 17 x the bruto of the tax period,
 * PMK 168/2023 Pasal 16(6)) and its BP 21 as a PDF, in the parts of the Coretax BP 21. The entries themselves are transactions
 * of the type /mantan_pegawai (TransactionController: save, approve, post, cancel, upload).
 */
class FormerEmployeeController extends HrisController
{
    private const MENU = '/mantan_pegawai';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SalaryVault $vault, private SensitiveData $sensitive)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** Process of the entry form: the tax of an amount before it is saved (the posted entries of the period come first). */
    public function preview(Request $request)
    {
        $v = $request->validate(['employee_no' => ['required', 'string', 'max:30'], 'periode' => ['required', 'date_format:Y-m'], 'upah' => ['required', 'numeric', 'min:0', 'max:999999999999999']]);
        $this->allow($request, self::MENU, [self::MENU]);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'Employee not found or not in your data scope.');
        if (! $e->resign_date || $e->resign_date >= $v['periode'].'-01') {
            throw \Illuminate\Validation\ValidationException::withMessages(['employee_no' => [$e->resign_date ? 'Mantan Pegawai is for a payment after the resign month: this employee left on '.date('d-m-Y', strtotime((string) $e->resign_date)).'.'
                : 'Mantan Pegawai is only for an employee who left. This employee has no resign date.']]);
        }

        return $this->ok($this->tax((int) $e->id, $v['periode'], (string) $v['upah'], null));
    }

    /** The tax of a saved entry. */
    public function show(Request $request, int $id)
    {
        [$t, $data] = $this->entry($request, $id);

        return $this->ok($this->tax((int) $t->employee_id, (string) $t->period, (string) ($data['upah'] ?? '0'), $t->status === 'Posted' ? (int) $t->id : null)
            + ['number' => $t->number, 'status' => $t->status]);
    }

    /** The BP 21 of an entry. Not posted yet = DRAFT on the page. */
    public function pdf(Request $request, int $id)
    {
        [$t, $data] = $this->entry($request, $id);
        $e = $this->db()->table('employees')->where('id', $t->employee_id)->first();
        $tax = $this->tax((int) $t->employee_id, (string) $t->period, (string) ($data['upah'] ?? '0'), $t->status === 'Posted' ? (int) $t->id : null);
        $html = $this->html($t, $data, $e, $tax, $this->collector($e, (string) $t->company_code));
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->SetCreator('HRIS');
        $pdf->SetTitle('BP21 '.($t->number ?: '#'.$t->id));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 12, 15);
        $pdf->SetFont('helvetica', '', 8.5);
        $pdf->AddPage();
        $pdf->writeHTML($html, true, false, true, false, '');
        if ($t->status !== 'Posted') {
            $pdf->SetFont('helvetica', 'B', 60);
            $pdf->SetTextColor(220, 220, 220);
            $pdf->StartTransform();
            $pdf->Rotate(35, 105, 150);
            $pdf->Text(45, 140, 'DRAFT');
            $pdf->StopTransform();
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Print', 'route' => self::MENU, 'record' => (string) ($t->number ?: '#'.$t->id), 'detail' => 'BP 21 PDF'], $this->user($request)));

        return response($pdf->Output('', 'S'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="BP21-'.preg_replace('/[^A-Za-z0-9-]/', '-', (string) ($t->number ?: $t->id)).'.pdf"',
            'Cache-Control' => 'no-store']);
    }

    /**
     * The BP 21 of a tax period (the e-Bupot BP 21 report): the posted Mantan Pegawai entries and the posted THR / Bonus paid as a
     * Mantan Pegawai, with the KPP of the withholder, so the screen can make the file per NPWP.
     */
    public function report(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $this->allow($request, '/bupot_bp21', ['/bupot_bp21']);
        $p = $v['period'];
        $me = $this->user($request);
        $out = [];
        $entries = $this->scope->transactions($me)->where('transactions.type', self::MENU)->where('transactions.status', 'Posted')->where('transactions.period', $p)
            ->orderBy('transactions.id')->get(['transactions.*', 'employees.employee_no', 'employees.full_name']);
        $results = $this->db()->table('payroll_results as r')->join('payroll_runs as u', 'u.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('u.type', 'THR')->where('u.period', $p)->where('r.status', 'Posted')->whereIn('e.id', $this->scope->employees($me)->select('employees.id'))
            ->get(['r.*', 'u.code as run_code', 'e.employee_no', 'e.full_name']);
        $ids = array_values(array_unique(array_merge($entries->pluck('employee_id')->all(), $results->pluck('employee_id')->all())));
        $data = $ids ? app(PayrollData::class)->load(array_map('intval', $ids), substr($p, 0, 4)) : null;
        $who = fn (int $id) => $this->db()->table('employees')->where('id', $id)->first();
        foreach ($entries as $t) {
            $d = $this->vault->openJson(json_decode((string) ($t->data ?? '{}'), true) ?: [], SalaryVault::purpose('transactions.data', (int) $t->employee_id));
            $m = $data->formerTax((int) $t->employee_id, $p, (string) ($d['upah'] ?? '0'), (int) $t->id);
            $out[] = $this->line($who((int) $t->employee_id), (string) $t->company_code, ['source' => 'Mantan Pegawai', 'document' => (string) $t->number, 'date' => (string) ($d['tanggal'] ?? $t->transaction_date),
                'object_code' => (string) ($d['kode_objek'] ?? ''), 'bruto' => Q::text(Q::round($m['bruto'])), 'pph' => Q::text(Q::round($m['tax'])), 'rate' => Q::text($m['rate'])]);
        }
        foreach ($results as $r) {
            $t = json_decode((string) $this->vault->open(SalaryVault::purpose('payroll_results.totals', $r->employee_id), $r->totals_encrypted), true) ?: [];
            if (! isset($t['mantan'])) {
                continue;
            }
            $out[] = $this->line($who((int) $r->employee_id), (string) $r->company_code, ['source' => 'THR / Bonus', 'document' => trim($r->run_code.' '.$p), 'date' => $p.'-'.date('t', strtotime($p.'-01')),
                'object_code' => '', 'bruto' => Q::text(Q::round($t['mantan']['bruto'])), 'pph' => Q::text(Q::round($t['pph'])), 'rate' => Q::text(Q::round($t['mantan']['rate'], 2))]);
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Report', 'route' => '/bupot_bp21', 'record' => $p, 'detail' => count($out).' row(s)'], $me));

        return $this->ok(['period' => $p, 'rows' => $out]);
    }

    /** One row of the BP 21 report: the receiver (NPWP or NIK), the withholder (KPP, NPWP, ID TKU) and the amounts. */
    private function line(object $e, string $company, array $x): array
    {
        $c = $this->collector($e, $company);

        return ['employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'tin' => $this->taxId($e), 'company_code' => $company, 'kpp' => $c['kpp'], 'npwp' => $c['npwp'], 'id_tku' => $c['nitku']] + $x;
    }

    private function entry(Request $request, int $id): array
    {
        $this->allow($request, self::MENU, [self::MENU]);
        $t = $this->scope->transactions($this->user($request))->where('transactions.type', self::MENU)->where('transactions.id', $id)->select('transactions.*')->first()
            ?? throw new HrisStop(404, 'NOT_FOUND', 'Entry not found or not in your data scope.');
        $data = $this->vault->openJson(json_decode((string) ($t->data ?? '{}'), true) ?: [], SalaryVault::purpose('transactions.data', (int) $t->employee_id));

        return [$t, $data];
    }

    /** @return array<string, string> */
    private function tax(int $employee, string $period, string $amount, ?int $before): array
    {
        $data = app(PayrollData::class)->load([$employee], substr($period, 0, 4));
        $m = $data->formerTax($employee, $period, $amount, $before);
        $txt = fn ($v) => Q::text(Q::round($v));

        return ['periode' => $period, 'bruto' => $txt($m['bruto']), 'earlier' => $txt($m['earlier']), 'total' => $txt($m['total']), 'pkp' => $txt($m['total']),
            'pph' => $txt($m['tax']), 'rate' => Q::text($m['rate']), 'thp' => $txt(Q::sub($m['bruto'], $m['tax']))];
    }

    /** The withholder: company, KPP and NPWP of the KPP of the employee at the resign date. */
    private function collector(object $e, string $company): array
    {
        $at = (string) ($e->resign_date ?: date('Y-m-d'));
        $kpp = (string) $this->db()->table('employee_assignments')->where('employee_id', $e->id)->where('type', 'KPP')->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $at))->orderByDesc('effective_from')->orderByDesc('id')->value('code');
        $npwp = $coretax = $kppName = '';
        foreach ($this->db()->table('master_records')->where('collection', '/npwp_perusahaan')->where('status', 'Active')->orderBy('record_key')->get(['data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            if ((string) ($d['kode_kpp'] ?? '') !== $kpp) {
                continue;
            }
            $open = fn (string $k) => isset($d[$k]['encrypted']) ? (string) $this->sensitive->open('master:/npwp_perusahaan:'.$k, $d[$k]['encrypted']) : (string) (is_string($d[$k] ?? null) ? $d[$k] : '');
            [$npwp, $coretax, $kppName] = [$open('npwp'), $open('npwp_coretax'), (string) ($d['nama_kpp'] ?? '')];
            break;
        }
        $name = (string) ($this->db()->table('master_records')->where('collection', '/perusahaan')->where('record_key', $company)->value('name') ?: $company);
        $digits = preg_replace('/\D/', '', $coretax ?: $npwp);

        return ['name' => $name, 'kpp' => $kpp, 'kpp_name' => $kppName, 'npwp' => substr($digits, 0, 16), 'nitku' => strlen($digits) >= 22 ? substr($digits, 0, 22) : ''];
    }

    /** NPWP (16 digits; an old 15-digit one gets a 0 first) or else the NIK of the KTP. */
    private function taxId(object $e): string
    {
        $npwp = preg_replace('/\D/', '', (string) ($e->tax_number_encrypted ? $this->sensitive->open('employee:tax_number', $e->tax_number_encrypted) : ''));
        if (strlen($npwp) === 15) {
            return '0'.$npwp;
        }
        if (strlen($npwp) === 16) {
            return $npwp;
        }
        foreach ($this->db()->table('employee_details')->where('employee_id', $e->id)->where('section', 'id_card')->where('is_active', true)->orderBy('sequence')->get(['number_encrypted']) as $d) {
            $no = preg_replace('/\D/', '', (string) ($d->number_encrypted ? $this->sensitive->open('employee:id_card', $d->number_encrypted) : ''));
            if (strlen($no) === 16) {
                return $no;
            }
        }

        return $npwp;
    }

    private function html(object $t, array $data, object $e, array $tax, array $c): string
    {
        $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $n = fn ($v) => number_format((float) $v, 0, ',', '.');
        $npwp = $this->taxId($e);
        $masa = substr((string) $t->period, 5, 2).'-'.substr((string) $t->period, 0, 4);
        $date = date('d-m-Y', strtotime((string) ($data['tanggal'] ?? $t->transaction_date)));
        $row = fn (string $k, string $label, string $value) => '<tr><td width="8%">'.$k.'</td><td width="32%">'.$label.'</td><td width="60%">: '.$value.'</td></tr>';
        $box = 'border="1" cellpadding="4"';

        return '<table cellpadding="3"><tr><td width="70%"><b style="font-size:11px">BUKTI PEMOTONGAN PAJAK PENGHASILAN PASAL 21<br>YANG TIDAK BERSIFAT FINAL (BP21)</b></td>'
            .'<td width="30%" align="right">NOMOR<br><b>'.$h($t->number ?: '-').'</b></td></tr></table><br>'
            .'<b>A. IDENTITAS WAJIB PAJAK YANG DIPOTONG</b><table cellpadding="2">'
            .$row('A.1', 'NPWP / NIK', $h($npwp ?: '-')).$row('A.2', 'NAMA', $h($e->full_name)).$row('A.3', 'NITKU', $h($npwp ? $npwp.'000000' : '-'))
            .$row('', 'Status', 'Mantan Pegawai (berhenti '.$h($e->resign_date ? date('d-m-Y', strtotime((string) $e->resign_date)) : '-').')').'</table><br>'
            .'<b>B. PAJAK PENGHASILAN YANG DIPOTONG</b><table cellpadding="2">'
            .$row('B.1', 'MASA PAJAK (mm-yyyy)', $h($masa)).$row('B.2', 'SIFAT PEMOTONGAN', 'Tidak Final').$row('B.3', 'STATUS BUKTI PEMOTONGAN', 'Normal').'</table>'
            .'<table '.$box.'><tr style="background-color:#eeeeee"><td width="13%"><b>B.4 KODE OBJEK PAJAK</b></td><td width="27%"><b>B.5 OBJEK PAJAK</b></td><td width="17%" align="right"><b>B.6 PENGHASILAN BRUTO (Rp)</b></td>'
            .'<td width="10%" align="right"><b>B.7 DPP (%)</b></td><td width="13%" align="right"><b>B.8 TARIF (%)</b></td><td width="20%" align="right"><b>B.9 PPh DIPOTONG (Rp)</b></td></tr>'
            .'<tr><td>'.$h($data['kode_objek'] ?? '').'</td><td>Penghasilan Mantan Pegawai (jasa produksi, tantiem, bonus, atau imbalan lain yang bersifat tidak teratur)</td>'
            .'<td align="right">'.$n($tax['bruto']).'</td><td align="right">100</td><td align="right">'.$h(rtrim(rtrim($tax['rate'], '0'), '.')).'</td><td align="right">'.$n($tax['pph']).'</td></tr></table>'
            .'<table cellpadding="2">'.$row('B.10', 'DASAR PEMOTONGAN', 'Tarif Pasal 17 ayat (1) huruf a UU PPh x penghasilan bruto (PMK 168/2023 Pasal 16 ayat (6))')
            .($tax['earlier'] !== '0' ? $row('', 'Bruto masa ini sebelumnya', 'Rp '.$n($tax['earlier'])) : '')
            .$row('B.11', 'DOKUMEN DASAR', $h(($data['deskripsi'] ?? '') ?: 'Bukti pembayaran').' tanggal '.$h($date)).$row('B.12', 'FASILITAS', 'Tanpa Fasilitas').'</table><br>'
            .'<b>C. IDENTITAS PEMOTONG</b><table cellpadding="2">'
            .$row('C.1', 'NPWP / NIK', $h($c['npwp'] ?: '-')).$row('C.2', 'NITKU', $h($c['nitku'] ?: '-')).$row('C.3', 'NAMA PEMOTONG', $h($c['name']))
            .$row('', 'KPP', $h(trim($c['kpp'].' '.$c['kpp_name']) ?: '-')).$row('C.4', 'TANGGAL', $h($date)).$row('C.5', 'NAMA PENANDATANGAN', '').'</table><br>'
            .'<table cellpadding="2"><tr><td><b>C.6</b> Dengan ini saya menyatakan bahwa Bukti Pemotongan PPh Pasal 21 telah saya isi dengan benar dan telah saya tandatangani secara elektronik.</td></tr></table>';
    }
}
