<?php

namespace App\Services\Hris\Recruitment;

use TCPDF;

/**
 * The psikotes report of a candidate as one PDF, laid out as the report of the old recruitment app (UAT 14-12-2026, the user's
 * sample "Psikotes <name>.pdf"): Integrity Check (A4 portrait, the photos taken during each test), PAPI Preference Inventory and
 * Cultural Fit Intelligence Test (A4 landscape). The data are the answers of the portal: scores/papi, scores/cfit and images.
 */
class PsikotesReportPdf
{
    private TCPDF $pdf;

    /** colour of a CFIT aspect, as the portal names it (the Material colours of the old app) */
    private const COLOR = ['blue' => [33, 150, 243], 'green' => [76, 175, 80], 'yellow' => [255, 235, 59], 'red' => [244, 67, 54]];

    /**
     * @param  array<string, mixed>|null  $papi  data of scores/papi
     * @param  array<string, mixed>|null  $cfit  data of scores/cfit
     * @param  array<string, mixed>|null  $images  data of images (per test: image_base64[], time)
     */
    public function build(?array $papi, ?array $cfit, ?array $images, string $title): string
    {
        $pdf = $this->pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->SetCreator('HRIS');
        $pdf->SetTitle($title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $info = $this->info($papi, $cfit);
        $tests = [];
        if ($papi) {
            $tests['PAPI'] = 'PAPI';
        }
        if ($cfit) {
            $tests += ['CFIT1' => 'CFIT 1', 'CFIT2' => 'CFIT 2', 'CFIT3' => 'CFIT 3', 'CFIT4' => 'CFIT 4'];
        }
        if ($tests !== []) {
            $this->integrity($info, $tests, $images ?? []);
        }
        if ($papi && is_array($papi['PAPI_keys'] ?? null)) {
            $this->papi($papi);
        }
        if ($cfit && is_array($cfit['score']['detail'] ?? null)) {
            $this->cfit($info, $cfit['score']);
        }

        return $pdf->Output('', 'S');
    }

    /** @return array<string, string> the candidate as on the header of the report */
    private function info(?array $papi, ?array $cfit): array
    {
        $get = function (string $k) use ($papi, $cfit) {
            foreach ([$cfit, $papi] as $src) {
                if (is_array($src) && isset($src[$k]) && $src[$k] !== '') {
                    return (string) $src[$k];
                }
            }

            return '-';
        };

        return ['name' => $get('nama'), 'date' => $get('date'), 'dob' => $get('dob'), 'age' => $get('age'), 'gender' => $get('gender'),
            'edu' => $get('education_level'), 'marital' => $get('status_pernikahan'), 'position' => $get('posisi'), 'poh' => $get('poh')];
    }

    /** the two columns of name, dates and position under the title (Integrity Check and CFIT) */
    private function header(array $i, float $x, float $y): void
    {
        $rows = [[['Name', $i['name']], null], [['Date of Test', $i['date']], ['Education Level', $i['edu']]],
            [['Date of Birth', $i['dob']], ['Marital Status', $i['marital']]], [['Age', $i['age']], ['Position Applied', $i['position']]],
            [['Gender', $i['gender']], ['Point of Hire', $i['poh']]]];
        foreach ($rows as $n => $row) {
            foreach ($row as $c => $cell) {
                if ($cell === null) {
                    continue;
                }
                $cx = $x + ($c ? 87 : 0);
                $this->text($cx, $y + $n * 6.3, 33, $cell[0], 'B', 9.5);
                $this->text($cx + ($c ? 34.5 : 33), $y + $n * 6.3, $c ? 110 : 52, ': '.$cell[1], '', 9.5, 'L', true);
            }
        }
    }

    private function integrity(array $info, array $tests, array $images): void
    {
        $pdf = $this->pdf;
        $pdf->AddPage('P', 'A4');
        $this->text(0, 12, 210, 'INTEGRITY CHECK', 'B', 18, 'C');
        $this->header($info, 9, 27);
        $keys = array_keys($tests);
        foreach ($keys as $n => $key) {
            $row = intdiv($n, 2);
            $alone = $n === count($keys) - 1 && $n % 2 === 0;
            $x = $alone ? 69 : ($n % 2 ? 118 : 24);
            $y = 72 + $row * 63;
            $this->text($x, $y, 80, $tests[$key], 'B', 12);
            $item = is_array($images[$key] ?? null) ? $images[$key] : [];
            $pics = array_slice(array_values(array_filter((array) ($item['image_base64'] ?? []), 'is_string')), 0, 2);
            for ($k = 0; $k < 2; $k++) {
                $px = $x + $k * 41;
                $bin = isset($pics[$k]) ? base64_decode($pics[$k], true) : false;
                if ($bin !== false && $bin !== '' && @getimagesizefromstring($bin)) {
                    $pdf->Image('@'.$bin, $px, $y + 7, 39, 39, '', '', '', true, 150, '', false, false, 0, 'CM');
                } else {
                    $pdf->SetFillColor(238, 238, 238);
                    $pdf->SetDrawColor(210, 210, 210);
                    $pdf->Rect($px, $y + 7, 39, 39, 'DF');
                    $pdf->SetTextColor(140, 140, 140);
                    $this->text($px, $y + 25, 39, 'No photo', '', 8, 'C');
                    $pdf->SetTextColor(0, 0, 0);
                }
            }
            $time = trim((string) ($item['time'] ?? ''));
            $this->text($x, $y + 48, 85, 'Waktu: '.($time !== '' ? $time : '-'), '', 10);
        }
    }

    private function papi(array $p): void
    {
        $pdf = $this->pdf;
        $pdf->AddPage('L', 'A4');
        $this->text(10, 11, 100, 'PAPI', 'B', 30);
        $this->text(10, 24, 110, 'Preference Inventory', 'B', 19);
        foreach ([['Name', 'nama'], ['Date', 'date'], ['Age', 'age'], ['Gender', 'gender'], ['Education Level', 'education_level']] as $n => [$l, $k]) {
            $y = 37 + $n * 6;
            $this->text(10, $y, 52, $l.' :', 'B', 10.5, 'R');
            $this->text(63, $y, 60, ' '.$this->val($p[$k] ?? null), '', 10.5);
        }
        $this->radar(array_values($p['PAPI_keys']), array_values((array) ($p['PAPI_value'] ?? [])), 60, 140, 41);
        $this->text(5, 198, 60, 'Generated by System', 'I', 5.5);

        // the 20 needs and roles: 10 under each other per column, each column with the bar of its groups
        $items = [];
        foreach ((array) ($p['PAPI_score'] ?? []) as $g) {
            foreach ((array) ($g['detail'] ?? []) as $d) {
                $items[] = ['group' => (string) ($g['group'] ?? ''), 'key' => (string) ($d['kepribadian'] ?? ''), 'value' => $this->val($d['value'] ?? null),
                    'title' => (string) ($d['title'] ?? ''), 'desc' => (string) ($d['deskripsi'] ?? '')];
            }
        }
        $half = (int) ceil(count($items) / 2);
        foreach ([array_slice($items, 0, $half), array_slice($items, $half)] as $c => $col) {
            $this->papiColumn($col, 128 + $c * 82.5, 8, 190);
        }
    }

    private function papiColumn(array $items, float $x, float $top, float $height): void
    {
        if ($items === []) {
            return;
        }
        $pdf = $this->pdf;
        $h = $height / count($items);
        $bar = 6.5;
        $w = 82.5;
        // the bar: one block per run of the same group
        $runs = [];
        foreach ($items as $n => $it) {
            if ($runs && end($runs)['group'] === $it['group']) {
                $runs[array_key_last($runs)]['n']++;
            } else {
                $runs[] = ['group' => $it['group'], 'from' => $n, 'n' => 1];
            }
        }
        $pdf->SetLineWidth(0.25);
        foreach ($runs as $r) {
            $y = $top + $r['from'] * $h;
            $pdf->SetFillColor(95, 122, 138);
            $pdf->SetDrawColor(60, 60, 60);
            $pdf->Rect($x, $y, $bar, $r['n'] * $h, 'DF');
            $chars = preg_split('//u', strtoupper($r['group']), -1, PREG_SPLIT_NO_EMPTY);
            $step = min(2.9, ($r['n'] * $h - 4) / max(1, count($chars)));
            $cy = $y + ($r['n'] * $h - $step * count($chars)) / 2;
            $pdf->SetTextColor(255, 255, 255);
            foreach ($chars as $k => $ch) {
                if ($ch !== ' ') {
                    $this->text($x, $cy + $k * $step, $bar, $ch, 'B', 4.8, 'C');
                }
            }
            $pdf->SetTextColor(0, 0, 0);
        }
        foreach ($items as $n => $it) {
            $y = $top + $n * $h;
            $pdf->SetDrawColor(60, 60, 60);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Rect($x + $bar, $y, $w - $bar, $h, 'D');
            $pdf->SetFillColor(220, 240, 250);
            $pdf->Rect($x + $bar + 11, $y, $w - $bar - 11, 4.2, 'DF');
            $this->text($x + $bar + 11, $y + 0.7, $w - $bar - 11, $it['title'], 'B', 6.8, 'C');
            $this->text($x + $bar, $y + 3.2, 11, $it['key'], 'B', 11, 'C');
            $this->text($x + $bar, $y + 9.6, 11, $it['value'], 'B', 11, 'C');
            $pdf->SetFont('helvetica', 'B', 5.6);
            $pdf->MultiCell($w - $bar - 14, $h - 5.4, $it['desc'], 0, 'L', false, 1, $x + $bar + 12.5, $y + 5.2, true, 0, false, true, $h - 5.4, 'T', true);
        }
    }

    /** the PAPI wheel: rings 1-10, one spoke per need, the values joined in blue */
    private function radar(array $keys, array $values, float $cx, float $cy, float $r): void
    {
        $pdf = $this->pdf;
        $n = count($keys);
        if ($n < 3) {
            return;
        }
        $pt = function (int $i, float $v) use ($n, $cx, $cy, $r) {
            $a = -M_PI / 2 + $i * 2 * M_PI / $n;
            $d = $r * $v / 10;

            return [$cx + $d * cos($a), $cy + $d * sin($a)];
        };
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(40, 40, 40);
        for ($ring = 1; $ring <= 10; $ring++) {
            $poly = [];
            for ($i = 0; $i < $n; $i++) {
                array_push($poly, ...$pt($i, $ring));
            }
            $pdf->Polygon($poly, 'D');
        }
        $pdf->SetLineWidth(0.25);
        for ($i = 0; $i < $n; $i++) {
            [$x, $y] = $pt($i, 10.6);
            $pdf->Line($cx, $cy, $x, $y);
            [$lx, $ly] = $pt($i, 11.6);
            $this->text($lx - 4, $ly - 2.2, 8, (string) $keys[$i], 'B', 10, 'C');
        }
        foreach ([2, 4, 6, 8, 10] as $v) {
            [$x, $y] = $pt(0, $v);
            $this->text($x + 0.6, $y - 2.8, 6, (string) $v, '', 7);
        }
        $pts = [];
        for ($i = 0; $i < $n; $i++) {
            $pts[] = $pt($i, max(0, min(10, (float) ($values[$i] ?? 0))));
        }
        $pdf->SetDrawColor(45, 45, 140);
        $pdf->SetLineWidth(0.3);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $pts[$i];
            [$x2, $y2] = $pts[($i + 1) % $n];
            $pdf->Line($x1, $y1, $x2, $y2);
        }
        $pdf->SetFillColor(30, 30, 120);
        foreach ($pts as [$x, $y]) {
            $pdf->Circle($x, $y, 0.6, 0, 360, 'F');
        }
        $pdf->SetDrawColor(0, 0, 0);
    }

    private function cfit(array $info, array $s): void
    {
        $pdf = $this->pdf;
        $pdf->AddPage('L', 'A4');
        $this->text(9, 10, 200, 'Cultural Fit Intelligence Test', 'B', 20);
        $this->header($info, 9, 24);
        $x = 24;
        $wl = 46;
        $wv = 23;
        $wd = 250 - $wl - $wv;
        $pdf->SetLineWidth(0.3);
        $pdf->SetDrawColor(0, 0, 0);
        // total score, IQ and its class, next to the description of the IQ
        $y = 57.5;
        $rows = [['TOTAL SCORE', $s['total_score'] ?? null], ['IQ', $s['iq'] ?? null], ['IQ Interpretation', $s['klasifikasi'] ?? null]];
        foreach ($rows as $n => [$l, $v]) {
            $ry = $y + $n * 14.3;
            $pdf->Rect($x, $ry, $wl, 10.5, 'D');
            $pdf->Rect($x + $wl, $ry, $wv, 10.5, 'D');
            $this->box($x, $ry, $wl, 10.5, $l, 'B', 7.5, 'C');
            $this->box($x + $wl, $ry, $wv, 10.5, $this->val($v), 'B', 7.5, 'C');
        }
        $pdf->Rect($x + $wl + $wv, $y, $wd, 39.1, 'D');
        $this->box($x + $wl + $wv + 2.5, $y, $wd - 5, 39.1, (string) ($s['deskripsi'] ?? ''), '', 7.5, 'L');
        // the four aspects, the score coloured as the portal says
        foreach (array_values((array) $s['detail']) as $n => $d) {
            $ry = 100.5 + $n * 24.6;
            $rgb = self::COLOR[$d['color'] ?? ''] ?? [255, 255, 255];
            $pdf->Rect($x, $ry, $wl + $wv + $wd, 21, 'D');
            $pdf->SetFillColor(...$rgb);
            $pdf->Rect($x + $wl, $ry, $wv, 21, 'DF');
            $pdf->Line($x + $wl + $wv, $ry, $x + $wl + $wv, $ry + 21);
            $this->box($x + 2, $ry, $wl - 4, 21, (string) ($d['title'] ?? ''), 'B', 7.5, 'C');
            $this->box($x + $wl, $ry, $wv, 21, $this->val($d['value'] ?? null), 'B', 7.5, 'C');
            $this->box($x + $wl + $wv + 2.5, $ry, $wd - 5, 21, (string) ($d['deskripsi'] ?? ''), '', 7.5, 'L');
        }
        $this->text(5, 198, 60, 'Generated by System', 'I', 5.5);
    }

    private function val(mixed $v): string
    {
        return $v === null || $v === '' ? '-' : (string) $v;
    }

    private function text(float $x, float $y, float $w, string $s, string $style, float $size, string $align = 'L', bool $fit = false): void
    {
        $this->pdf->SetFont('helvetica', $style, $size);
        $this->pdf->SetXY($x, $y);
        $this->pdf->Cell($w, $size * 0.45, $s, 0, 0, $align, false, '', $fit ? 1 : 0);
    }

    /** text in the middle (top to bottom) of a box */
    private function box(float $x, float $y, float $w, float $h, string $s, string $style, float $size, string $align): void
    {
        $this->pdf->SetFont('helvetica', $style, $size);
        $this->pdf->MultiCell($w, $h, $s, 0, $align, false, 1, $x, $y, true, 0, false, true, $h, 'M', true);
    }
}
