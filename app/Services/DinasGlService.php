<?php

namespace App\Services;

use App\Mail\GuaranteeLetterMail;
use App\Models\Compat\BiodataModel;
use App\Models\Compat\PerusahaanModel;
use App\Models\Compat\PosisiModel;
use App\Models\TrnDinasBookingEventModel;
use App\Models\TrnDinasBookingRoundModel;
use App\Models\TrnDinasHotelModel;
use App\Models\TrnDinasNewModel;
use App\Support\FileStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use TCPDF;
use Throwable;

/**
 * Guarantee Letter of a partner hotel (the user, 15-12-2026): Office Management previews it and sends it to the hotel by email. Format:
 * sheet "GL" of the ticket purchase workbook of Office Management. The signer is the signed-in user, with a signature of their own.
 * The letterhead is the one of the trip's company (Recruitment > Configuration > Letterhead).
 */
class DinasGlService
{
    public const EVENT = 'gl_sent';

    public const SIGNATURE_MAX = 1048576;

    /** The choices of the letter. The default follows the number of nights, as in the workbook. */
    public const LAUNDRY = ['company' => 'Company Charge', 'personal' => 'Personal Charge'];

    private const MONTHS = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    private const NUMBERS = ['Nol', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

    public function refuse_unless_partner(TrnDinasHotelModel $row): void
    {
        if (! DinasBookingService::partner_hotel($row)) {
            throw DinasRefusal::key('gl_partner_only');
        }
    }

    /** Letters already sent for the current booking round, oldest first. */
    public function sent(TrnDinasHotelModel $row): array
    {
        return $row->id_current_booking_round
            ? TrnDinasBookingEventModel::where('id_round', $row->id_current_booking_round)->where('tipe', self::EVENT)->orderBy('id')->get()->all() : [];
    }

    /** 'reschedule' = a letter with the new dates, 'book' = the first one, 'resend' = again for a hotel that is already booked by letter. */
    public function mode(TrnDinasHotelModel $row): string
    {
        $request = (new DinasRescheduleService())->active($row);
        if ($request && $request->status === 'booking') {
            return 'reschedule';
        }

        return $row->booking_at && $this->guests($row)->contains(fn ($link) => $link->issued_at !== null) ? 'resend' : 'book';
    }

    /** What the form starts with. */
    public function form(TrnDinasHotelModel $row, TrnDinasNewModel $trip, string $nik): array
    {
        $sent = $this->sent($row);
        $last = $sent === [] ? [] : (end($sent)->snapshot['gl'] ?? []);
        $me = BiodataModel::where('nik', $nik)->first();
        [$in, $out] = $this->stay($row);
        $nights = (int) Carbon::parse($in)->diffInDays(Carbon::parse($out));
        $letterhead = $this->letterhead($trip->kode_perusahaan);

        return [
            'mode' => $this->mode($row),
            'sent_count' => count($sent),
            'no_gl' => $row->no_gl,
            'nama_hotel' => $row->hotel?->nama,
            'email' => $last['email'] ?? (string) ($row->hotel?->email ?? ''),
            'check_in' => $in,
            'check_out' => $out,
            'tamu' => $this->guest_names($row),
            'nama' => $me?->nama,
            'jabatan' => $me?->kode_posisi ? PosisiModel::where('kode', $me->kode_posisi)->value('nama') : null,
            'kode_perusahaan' => $trip->kode_perusahaan,
            'nama_perusahaan' => $this->company_name($trip->kode_perusahaan),
            'no_telp' => (string) ($last['no_telp'] ?? $me?->no_telp_02 ?? ''),
            'no_hp' => (string) ($last['no_hp'] ?? $me?->no_telp_01 ?? ''),
            'laundry' => $last['laundry'] ?? ($nights < 3 ? 'personal' : 'company'),
            'catatan' => (string) ($last['catatan'] ?? ''),
            'kop_surat' => $letterhead !== null,
            'tanda_tangan' => ($image = $this->signature($nik)) === null ? null : 'data:'.finfo_buffer(finfo_open(), $image, FILEINFO_MIME_TYPE).';base64,'.base64_encode($image),
        ];
    }

    /** Checks the text of the form. $sending also needs the hotel's email and the phone number the hotel calls. */
    public function input(array $input, bool $sending): array
    {
        $out = [];
        foreach (['email' => 500, 'no_telp' => 50, 'no_hp' => 50, 'laundry' => 20, 'catatan' => 500] as $key => $max) {
            $value = $input[$key] ?? '';
            if (! is_string($value) || mb_strlen(trim($value)) > $max) {
                throw DinasRefusal::key('gl_input_invalid', ['field' => $key], ['field' => $key]);
            }
            $out[$key] = trim($value);
        }
        if (! isset(self::LAUNDRY[$out['laundry']])) {
            throw DinasRefusal::key('gl_input_invalid', ['field' => 'laundry'], ['field' => 'laundry']);
        }
        if ($sending) {
            $list = array_values(array_unique(self::addresses($out['email'])));
            if ($list === [] || array_filter($list, fn ($a) => ! filter_var($a, FILTER_VALIDATE_EMAIL))) {
                throw DinasRefusal::key('gl_email_invalid', [], ['field' => 'email']);
            }
            $out['email'] = implode(', ', $list);
            if ($out['no_hp'] === '') {
                throw DinasRefusal::key('gl_phone_required', [], ['field' => 'no_hp']);
            }
        }

        return $out;
    }

    /** @return array<int, string> the addresses of "a@x.com, b@y.com" */
    public static function addresses(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $text) ?: []), fn ($a) => $a !== ''));
    }

    /** Checks an uploaded signature (data URI or base64, PNG / JPG up to 1 MB). Null when nothing was uploaded. */
    public function uploaded_signature(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $image = is_string($value) ? base64_decode((string) preg_replace('/^data:[^;]+;base64,/', '', $value), true) : false;
        if (! $image || strlen($image) > self::SIGNATURE_MAX || ! in_array(finfo_buffer(finfo_open(), $image, FILEINFO_MIME_TYPE), ['image/png', 'image/jpeg'], true)
            || ! @getimagesizefromstring($image)) {
            throw DinasRefusal::key('gl_signature_invalid', [], ['field' => 'tanda_tangan']);
        }

        return $image;
    }

    /** The signature this user signed with last time. */
    public function signature(string $nik): ?string
    {
        $file = FileStorage::path($this->signature_path($nik));

        return $nik !== '' && is_file($file) ? (file_get_contents($file) ?: null) : null;
    }

    public function keep_signature(string $nik, string $image): void
    {
        $file = FileStorage::path($this->signature_path($nik));
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0770, true);
        }
        file_put_contents($file, $image);
    }

    private function signature_path(string $nik): string
    {
        return 'dinas_gl_signature/'.preg_replace('/[^A-Za-z0-9_\-]+/', '_', $nik);
    }

    /** The letterhead of a company, null when HR did not fill it in. */
    public function letterhead(?string $company): ?array
    {
        $data = DB::connection('hris')->table('master_records')->where('collection', '/kop_surat')->where('record_key', (string) $company)
            ->where('status', 'Active')->value('data');

        return $data === null ? null : (array) json_decode($data, true);
    }

    private function company_name(?string $company): string
    {
        return (string) (PerusahaanModel::where('kode', (string) $company)->value('nama') ?? $company);
    }

    /** Guests still on the trip. */
    public function guests(TrnDinasHotelModel $row)
    {
        return $row->passengers()->whereHas('passenger', fn ($q) => $q->whereNull('canceled_at'))->with('passenger')->orderBy('id')->get();
    }

    /** @return array<int, string> */
    private function guest_names(TrnDinasHotelModel $row): array
    {
        $guests = $this->guests($row);
        $names = BiodataModel::whereIn('nik', $guests->pluck('passenger.nik')->filter()->all())->pluck('nama', 'nik');

        return $guests->map(fn ($link) => (string) ($link->passenger->passenger_type === 'employee' ? ($names[$link->passenger->nik] ?? $link->passenger->nik) : $link->passenger->guest_name))
            ->filter()->values()->all();
    }

    /** [check in, check out]: the new dates while a reschedule is being booked. */
    private function stay(TrnDinasHotelModel $row): array
    {
        $request = (new DinasRescheduleService())->active($row);
        $new = $request && $request->status === 'booking' ? $request->requested_values : [];

        return [substr((string) ($new['check_in'] ?? $row->check_in), 0, 10), substr((string) ($new['check_out'] ?? $row->check_out), 0, 10)];
    }

    /**
     * Who pays the laundry: what the last Guarantee Letter says, else the rule of the nights (3 or more = company).
     *
     * @param  iterable<TrnDinasHotelModel|null>  $rows
     * @return array<int, string> hotel row id => "Company Charge" / "Personal Charge"
     */
    public function laundry_labels(iterable $rows): array
    {
        $rows = collect($rows)->filter()->keyBy('id');
        $chosen = TrnDinasBookingEventModel::whereIn('id_round', $rows->pluck('id_current_booking_round')->filter()->all())->where('tipe', self::EVENT)
            ->orderBy('id')->get(['id', 'id_round', 'snapshot'])->mapWithKeys(fn ($event) => [$event->id_round => $event->snapshot['gl']['laundry'] ?? '']);

        return $rows->map(fn ($row) => self::LAUNDRY[$chosen[$row->id_current_booking_round] ?? '']
            ?? self::LAUNDRY[$row->check_in && $row->check_out && Carbon::parse($row->check_in)->diffInDays(Carbon::parse($row->check_out)) >= 3 ? 'company' : 'personal'])->all();
    }

    /** Everything the letter prints. $gl = the checked form. $no_gl null = preview before the number exists. */
    public function letter(TrnDinasHotelModel $row, TrnDinasNewModel $trip, string $nik, array $gl, ?string $no_gl, int $revision, ?string $signature): array
    {
        $letterhead = $this->letterhead($trip->kode_perusahaan);
        if ($letterhead === null) {
            throw DinasRefusal::key('gl_letterhead_missing', ['company' => $this->company_name($trip->kode_perusahaan)]);
        }
        $form = $this->form($row, $trip, $nik);
        if ($form['tamu'] === []) {
            throw DinasRefusal::key('gl_needs_guest');
        }
        $stars = (string) ($row->hotel?->stars?->nama ?? '');
        $rooms = $row->rooms()->with('room_type')->orderBy('id')->get()->map(fn ($room) => trim($room->room_type?->nama.', '.((int) $room->smoking_room === 1 ? 'Smoking' : 'Non Smoking')
            .((int) ($room->breakfast_included ?? $row->breakfast_requested) === 1 ? ' (Include Breakfast)' : ''), ', '))->countBy();

        return $gl + [
            'kop' => $letterhead, 'perusahaan' => $form['nama_perusahaan'], 'no_gl' => $no_gl, 'revisi' => $revision,
            'hotel' => (string) $form['nama_hotel'], 'bintang' => $stars === '' ? '' : (preg_match('/^\d/', $stars) ? 'Bintang '.$stars : $stars),
            'nama' => (string) $form['nama'], 'jabatan' => (string) $form['jabatan'], 'tamu' => $form['tamu'], 'check_in' => $form['check_in'], 'check_out' => $form['check_out'],
            'jumlah' => $rooms->sum(), 'kamar' => $rooms->map(fn ($n, $text) => ($rooms->count() > 1 ? $n.' x ' : '').$text)->values()->all(), 'signature' => $signature,
        ];
    }

    /** The letter as a PDF (binary). */
    public function pdf(array $d, bool $preview): string
    {
        $pdf = new class('P', 'mm', 'A4', true, 'UTF-8') extends TCPDF
        {
            public function __construct(...$args)
            {
                parent::__construct(...$args);
                $this->tcpdflink = false; // no "Powered by" line on a letter to a hotel
            }
        };
        $pdf->SetCreator('HRIS');
        $pdf->SetTitle('Guarantee Letter Hotel'.($d['no_gl'] ? ' '.$d['no_gl'] : ''));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(22, 14, 22);
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->AddPage();
        if ($preview) {
            $pdf->StartTransform();
            $pdf->SetAlpha(0.12);
            $pdf->SetFont('helvetica', 'B', 80);
            $pdf->Rotate(45, 105, 150);
            $pdf->Text(45, 135, 'PREVIEW');
            $pdf->StopTransform();
            $pdf->SetAlpha(1);
            $pdf->SetXY(22, 14);
        }
        $this->head($pdf, $d);

        $line = function (string $label, string $value) use ($pdf) {
            $pdf->MultiCell(34, 5.4, $label, 0, 'L', false, 0);
            $pdf->MultiCell(4, 5.4, ':', 0, 'L', false, 0);
            $pdf->MultiCell(0, 5.4, $value === '' ? '-' : $value, 0, 'L', false, 1);
        };
        $text = function (string $value, string $style = '') use ($pdf) {
            $pdf->SetFont('helvetica', $style, 10);
            $pdf->MultiCell(0, 5.2, $value, 0, 'L', false, 1);
            $pdf->SetFont('helvetica', '', 10);
        };
        $pdf->SetFont('helvetica', '', 10);
        $line('Nomor', ($d['no_gl'] ?? '(dibuat saat dikirim)').($d['revisi'] > 0 ? '  (Revisi '.$d['revisi'].')' : ''));
        $line('Perihal', 'Guarantee Letter Hotel');
        $pdf->Ln(4);
        $text('Kepada Yth,');
        $text($d['hotel'], 'B');
        if ($d['bintang'] !== '') {
            $text($d['bintang']);
        }
        $text('Bagian Reservasi');
        $pdf->Ln(4);
        $text('Dengan ini saya,');
        $line('Nama', $d['nama']);
        $line('Perusahaan', $d['perusahaan']);
        $line('Nomor Telp', $d['no_telp']);
        $line('Nomor HP', $d['no_hp']);
        $pdf->Ln(3);
        $text('Mengajukan permohonan untuk menyediakan kamar dengan detail sbb :');
        $line('Jumlah', $d['jumlah'].' ('.self::spell((int) $d['jumlah']).')');
        $line('Tipe Room', implode("\n", $d['kamar']));
        $line('Nama Tamu', count($d['tamu']) === 1 ? $d['tamu'][0] : implode("\n", array_map(fn ($i, $n) => ($i + 1).'. '.$n, array_keys($d['tamu']), $d['tamu'])));
        $line('Check In', self::date($d['check_in']));
        $line('Check Out', self::date($d['check_out']));
        $line('Laundry', self::LAUNDRY[$d['laundry']]);
        $line('Notes', $d['catatan']);
        $pdf->Ln(4);
        $pdf->MultiCell(0, 5.2, 'Ini adalah surat garansi resmi yang berlaku untuk jaminan tagihan invoice yang akan dibebankan sesuai dengan pesanan diatas. Apabila terdapat pertanyaan mengenai GL ini, silahkan menghubungi saya'
            .($d['no_hp'] !== '' ? ' di '.$d['no_hp'] : '').' an '.$d['nama'].'. Demikian disampaikan atas perhatian dan kerjasamanya diucapkan terima kasih.', 0, 'L', false, 1);
        $pdf->Ln(5);
        if ($pdf->GetY() > 222) {
            $pdf->AddPage();
        }
        $city = trim((string) ($d['kop']['kota_alamat_1'] ?? ''));
        $text(($city === '' ? '' : $city.', ').self::date(Carbon::today()->toDateString()));
        $text('Hormat Kami,');
        if ($d['signature'] !== null && ($png = self::png($d['signature']))) {
            $pdf->Image('@'.$png, 22, $pdf->GetY() + 1, 42, 22, 'PNG', '', '', false, 300, '', false, false, 0, 'LM');
        }
        $pdf->SetY($pdf->GetY() + 25);
        $text($d['nama'], 'BU');
        if ($d['jabatan'] !== '') {
            $text($d['jabatan']);
        }
        $pdf->Ln(4);
        $pdf->SetFont('helvetica', 'I', 9);
        $pdf->MultiCell(0, 5, 'Notes : Invoice mohon kirimkan ke alamat '.($city === '' ? '' : $city.' ').'kami di kop surat.', 0, 'L', false, 1);

        return $pdf->Output('', 'S');
    }

    private function head(TCPDF $pdf, array $d): void
    {
        $kop = $d['kop'];
        $x = 22;
        $logo = preg_match('/^data:image\/[^;]+;base64,(.+)$/s', (string) ($kop['logo'] ?? ''), $m) ? self::png((string) base64_decode($m[1])) : null;
        if ($logo) {
            $pdf->Image('@'.$logo, 22, 13, 26, 20, 'PNG', '', '', false, 300, '', false, false, 0, 'LM');
            $x = 52;
        }
        $pdf->SetXY($x, 13);
        $pdf->SetFont('helvetica', 'B', 13);
        $pdf->MultiCell(188 - $x, 7, $d['perusahaan'], 0, 'L', false, 1, $x);
        $pdf->SetFont('helvetica', '', 8.5);
        foreach (($kop['show_alamat_di_kop'] ?? 'Yes') === 'No' ? [] : [1, 2] as $i) {
            if (trim((string) ($kop['alamat_'.$i] ?? '')) !== '') {
                $city = trim((string) ($kop['kota_alamat_'.$i] ?? ''));
                $pdf->MultiCell(188 - $x, 4, ($city === '' ? '' : $city.' : ').trim((string) $kop['alamat_'.$i]), 0, 'L', false, 1, $x);
            }
        }
        $y = max($pdf->GetY() + 2, 36);
        $pdf->Line(22, $y, 188, $y);
        $pdf->SetXY(22, $y + 5);
    }

    /** TCPDF reads PNG / JPG only, the letterhead logo may be WebP; transparency is put on white. */
    private static function png(string $image): ?string
    {
        $from = @imagecreatefromstring($image);
        if (! $from) {
            return null;
        }
        $to = imagecreatetruecolor(imagesx($from), imagesy($from));
        imagefill($to, 0, 0, (int) imagecolorallocate($to, 255, 255, 255));
        imagecopy($to, $from, 0, 0, 0, 0, imagesx($from), imagesy($from));
        ob_start();
        imagepng($to);

        return ob_get_clean() ?: null;
    }

    public static function date(string $ymd): string
    {
        $date = Carbon::parse($ymd);

        return $date->day.' '.self::MONTHS[$date->month].' '.$date->year;
    }

    /** 1 = Satu … 99 = Sembilan Puluh Sembilan. */
    public static function spell(int $n): string
    {
        return match (true) {
            $n < 12 => self::NUMBERS[max($n, 0)],
            $n < 20 => self::NUMBERS[$n - 10].' Belas',
            $n < 100 => trim(self::NUMBERS[intdiv($n, 10)].' Puluh '.($n % 10 ? self::NUMBERS[$n % 10] : '')),
            default => (string) $n,
        };
    }

    /** Keeps what was sent on the booking history. */
    public function record(TrnDinasHotelModel $row, TrnDinasBookingRoundModel $round, array $gl, string $path, string $mode, string $by): void
    {
        $rounds = new DinasBookingRoundService();
        $rounds->event($row, $round, self::EVENT, $by, snapshot: $rounds->snapshot($row) + ['gl' => $gl + ['mode' => $mode, 'no_gl' => $round->no_gl, 'file_path' => $path]]);
    }

    /** Emails the letter to the hotel. The hotel answers to the sender. A failure is a refusal, so nothing is booked. */
    public function send(array $letter, string $path, string $nik): void
    {
        $me = BiodataModel::where('nik', $nik)->first();
        $mail = new GuaranteeLetterMail($letter, [
            'Nama tamu' => implode(', ', $letter['tamu']), 'Check in' => self::date($letter['check_in']), 'Check out' => self::date($letter['check_out']),
            'Jumlah kamar' => $letter['jumlah'].' ('.implode('; ', $letter['kamar']).')',
        ], FileStorage::path($path));
        $reply = trim((string) ($me?->email_kantor ?: ''));
        if (filter_var($reply, FILTER_VALIDATE_EMAIL)) {
            $mail->replyTo($reply, $letter['nama']);
        }
        try {
            Mail::to(self::addresses($letter['email']))->send($mail);
        } catch (Throwable $e) {
            Log::error('Guarantee Letter email failed', ['no_gl' => $letter['no_gl'], 'error' => $e->getMessage()]);
            throw DinasRefusal::key('gl_email_failed');
        }
    }
}
