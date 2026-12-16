<?php

namespace App\Services\Hris;

use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use TCPDF;
use Throwable;

/**
 * Send Payslip to e-mail (menu Salary Slip, the user, 10-12-2026): one PDF per employee with the Wage slip and the THR slip of
 * the month (posted only), sent to the PERSONAL e-mail. The PDF is locked with a password: the birth date (ddmmyyyy) and the
 * last 2 digits of the employee ID (e.g. 19021986 + 12). Every send is written to module_records (/payslip_email): Sent or
 * Failed with the reason, shown in the tab "Send Failed". The lines follow the screen: no employer part, no zero, no item with
 * "Show on Salary Slip" = No, the Wage slip without the Non Upah items. Locally (3300) the mailer is "log": nothing leaves the PC.
 */
class PayslipEmail
{
    public const LOG = '/payslip_email';

    private ?array $items = null;

    public function __construct(private PayrollService $payroll, private ModuleStore $modules)
    {
    }

    /** @return array{status: string, reason: string} */
    public function send(object $employee, string $period, object $user): array
    {
        $reason = null;
        $email = trim((string) ($employee->personal_email ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $reason = $email === '' ? 'No personal email' : 'The personal email is not valid';
        } elseif (! $employee->birth_date || ! preg_match('/^\d{4}-\d\d-\d\d/', (string) $employee->birth_date)) {
            $reason = 'No birth date (needed for the password)';
        }
        $slips = $reason === null ? array_filter([$this->slip($employee, $period, 'Salary'), $this->slip($employee, $period, 'THR')]) : [];
        if ($reason === null && $slips === []) {
            $reason = 'No posted payroll in this month';
        }
        if ($reason === null) {
            try {
                $pdf = $this->pdf($slips, $period, self::password($employee));
                $label = self::month($period);
                Mail::send([], [], function ($m) use ($email, $pdf, $label, $employee, $period) {
                    $m->to($email)->subject('Payslip '.$label)
                        ->html('<p>Dear '.e($employee->full_name).',</p><p>Attached is your payslip of '.e($label).'. The file is protected with a password: your birth date (ddmmyyyy) followed by the last 2 digits of your employee ID.</p><p>This e-mail is sent by HRIS. Please do not reply.</p>')
                        ->attachData($pdf, 'Payslip_'.$employee->employee_no.'_'.$period.'.pdf', ['mime' => 'application/pdf']);
                });
            } catch (Throwable $e) {
                report($e);
                $reason = 'The e-mail could not be sent: '.mb_substr($e->getMessage(), 0, 150);
            }
        }
        $this->log($employee, $period, $reason === null ? 'Sent' : 'Failed', $reason ?? '', $email, $user);

        return ['status' => $reason === null ? 'Sent' : 'Failed', 'reason' => $reason ?? ''];
    }

    /** ddmmyyyy of the birth date + the last 2 digits of the employee ID */
    public static function password(object $employee): string
    {
        $b = (string) $employee->birth_date;

        return substr($b, 8, 2).substr($b, 5, 2).substr($b, 0, 4).substr((string) $employee->employee_no, -2);
    }

    public static function month(string $period): string
    {
        return date('F Y', strtotime($period.'-01'));
    }

    /** One slip (Salary = Wage, THR) of the newest posted result of the month, or null. */
    private function slip(object $employee, string $period, string $type): ?array
    {
        $r = DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee->id)
            ->where('p.type', $type)->where('p.period', $period)->where('r.status', 'Posted')->orderByDesc('r.posted_at')->orderByDesc('r.id')->first(['r.*']);
        if (! $r) {
            return null;
        }
        $items = $this->items();
        $inc = $ded = [];
        foreach (PayrollService::slip($type, $this->payroll->totals($r)) as [$code, $kind, $amount]) {
            $it = $items[$code] ?? [];
            if ($kind === 'Employer' || Q::zero($amount) || ($it['tampil_slip'] ?? '') === 'No' || ($type === 'Salary' && ! \App\Services\Hris\Payroll\WageType::isMainValue((string) ($it['type'] ?? '')))) {
                continue;
            }
            $side = $kind === 'Income' ? 'inc' : 'ded';
            $name = (string) ($it['nama'] ?? ($code === 'D04' ? 'PPh 21' : $code));
            ${$side}[$name] = Q::add(${$side}[$name] ?? 0, $amount);
        }
        $ti = Q::add(0, ...array_values($inc));
        $td = Q::add(0, ...array_values($ded));

        return ['kind' => $type === 'THR' ? 'THR / BONUS' : 'WAGE', 'company' => $this->name('/perusahaan', (string) $r->company_code), 'employee' => $employee,
            'organization' => $this->name('/department', (string) $r->department_code), 'ptkp' => (string) ($r->tax_status_code ?? ''),
            'inc' => $inc, 'ded' => $ded, 'ti' => $ti, 'td' => $td, 'thp' => Q::sub($ti, $td)];
    }

    private function pdf(array $slips, string $period, string $password): string
    {
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->SetCreator('HRIS');
        $pdf->SetTitle('Payslip '.self::month($period));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetFont('helvetica', '', 9);
        // AES-256; the owner password is random, so nobody can lift the protection
        $pdf->SetProtection(['modify', 'copy', 'annot-forms', 'fill-forms', 'extract', 'assemble'], $password, bin2hex(random_bytes(16)), 3);
        foreach ($slips as $s) {
            $pdf->AddPage();
            $pdf->writeHTML($this->html($s, $period), true, false, true, false, '');
        }

        return $pdf->Output('', 'S');
    }

    private function html(array $s, string $period): string
    {
        $n = fn ($v) => number_format((float) Q::text(Q::round($v)), 0, '.', ',');
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $inc = array_keys($s['inc']);
        $ded = array_keys($s['ded']);
        $rows = '';
        for ($i = 0, $max = max(count($inc), count($ded)) + 1; $i < $max; $i++) {
            $a = $i < count($inc) ? [$inc[$i], $n($s['inc'][$inc[$i]])] : ($i === count($inc) ? ['<b>Total Income</b>', '<b>'.$n($s['ti']).'</b>'] : ['', '']);
            $b = $i < count($ded) ? [$ded[$i], $n($s['ded'][$ded[$i]])] : ($i === count($ded) ? ['<b>Total Deduction</b>', '<b>'.$n($s['td']).'</b>'] : ['', '']);
            $esc = fn ($x) => str_starts_with($x, '<b>') ? $x : $e($x);
            $rows .= '<tr><td width="30%">'.$esc($a[0]).'</td><td width="18%" align="right">'.$esc($a[1]).'</td><td width="4%"></td><td width="30%">'.$esc($b[0]).'</td><td width="18%" align="right">'.$esc($b[1]).'</td></tr>';
        }
        $emp = $s['employee'];

        return '<table cellpadding="2"><tr><td width="40%"><b>'.$e($s['company']).'</b></td><td width="20%" align="center"><b>SLIP</b><br>'.$e($s['kind']).'</td><td width="40%" align="right">'.$e(self::month($period)).'</td></tr></table><br><br>'
            .'<table cellpadding="2"><tr><td width="22%">Employee ID</td><td width="3%">:</td><td width="75%">'.$e($emp->employee_no).'</td></tr><tr><td>Employee Name</td><td>:</td><td>'.$e($emp->full_name).'</td></tr>'
            .'<tr><td>Organization</td><td>:</td><td>'.$e($s['organization']).'</td></tr><tr><td>Tax Status</td><td>:</td><td>'.$e($s['ptkp']).'</td></tr></table><hr>'
            .'<table cellpadding="3"><tr><th colspan="2" align="center"><b>Income</b></th><th></th><th colspan="2" align="center"><b>Deduction</b></th></tr>'.$rows.'</table><hr>'
            .'<table cellpadding="3"><tr><td width="50%"><b>TAKE HOME PAY</b></td><td width="50%" align="right"><b>IDR '.$n($s['thp']).'</b></td></tr></table><hr>'
            .'<p align="center" style="font-size:8pt">*This Salary Slip is computer generated and does not require the Registrar\'s signature or the Company\'s stamp<br>Generated by the system (HRIS) on '.$e(date('d M Y H:i', strtotime(HrisTime::now()))).'</p>';
    }

    private function items(): array
    {
        return $this->items ??= DB::connection('hris')->table('master_records')->where('collection', '/komponen_gaji')->pluck('data', 'record_key')
            ->map(fn ($d) => json_decode((string) $d, true) ?: [])->all();
    }

    private function name(string $collection, string $code): string
    {
        return $code === '' ? '' : (string) (DB::connection('hris')->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('name') ?: $code);
    }

    private function log(object $employee, string $period, string $status, string $reason, string $email, object $user): void
    {
        $now = HrisTime::now();
        $key = $period.'|'.$employee->employee_no.'|'.bin2hex(random_bytes(4));
        // the address is kept masked; the full address stays in the employee data
        $masked = $email === '' ? '' : preg_replace('/^(.).*(@.*)$/', '$1***$2', $email);
        DB::connection('hris')->table('module_records')->insert(['collection' => self::LOG, 'record_key' => $key, 'employee_id' => $employee->id,
            'company_code' => $employee->company_code, 'location_code' => $employee->physical_location_code, 'department_code' => $employee->department_code,
            'job_level_code' => $employee->job_level_code, 'record_date' => $period.'-01', 'status' => $status, 'version' => 1, 'created_at' => $now, 'created_by' => $user->id]
            + $this->modules->columns(self::LOG, $key, ['period' => $period, 'reason' => $reason, 'email' => $masked, 'sent_at' => $now]));
    }
}
