<?php

namespace Tests\Unit;

use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Tax;
use PHPUnit\Framework\TestCase;

/** The yearly PPh 21 follows the user's sheets "PPh - Check", "PPh - Pajak Mix" and "PPh Meninggal dunia" (12-12-2026) */
class TaxIrregularTest extends TestCase
{
    private function tax(string $status, int $ptkp): Tax
    {
        $layers = [['pendapatan_mulai' => 0, 'pendapatan_akhir' => 60000000, 'persentase' => 5], ['pendapatan_mulai' => 60000001, 'pendapatan_akhir' => 250000000, 'persentase' => 15],
            ['pendapatan_mulai' => 250000001, 'pendapatan_akhir' => 500000000, 'persentase' => 25], ['pendapatan_mulai' => 500000001, 'pendapatan_akhir' => 5000000000, 'persentase' => 30],
            ['pendapatan_mulai' => 5000000001, 'pendapatan_akhir' => 0, 'persentase' => 35]];

        return new Tax([], $layers, [['jenis_ptkp' => $status, 'ptkp' => $ptkp]], ['persentase' => 5, 'maximum_biaya' => 500000], [], []);
    }

    public function test_gross_up_months_then_netto_months(): void
    {
        // sheet "PPh - Check (Metode 1-6 Grossup, 7-12 Netto)": all income 206,288,902 without the allowance, netto income 94,483,465 of which
        // a bonus of 5,242,465; pension 3,129,498 of which 1,575,000 in the netto months
        $y = $this->tax('K/2', 63000000)->grossUpYear('206288902', '94483465', '3129498', '1575000', 12, 'K/2', 'December', 0, 0, '5242465');
        $this->assertSame('14502700', (string) $y['X']);   // 02 Tunjangan PPh = 15,512,850 - 1,010,150
        $this->assertSame('1010150', (string) $y['tC']);   // the netto column
        $this->assertSame('16299300', (string) $y['tax']); // the Mix column
    }

    public function test_mix_items_take_the_allowance_from_the_gross_up_income_alone(): void
    {
        // sheet "PPh - Pajak Mix - Untuk karyawan dengan salary component mix" (Revise THR): June to December, K/1, gross-up income
        // 248,416,130 without the allowance (AM24 272,786,780 less AM17), pension 3,815,574 (AM26), job cost 3,500,000 (AM25)
        $y = $this->tax('K/1', 63000000)->grossUpYear('248416130', '0', '3815574', '0', 7, 'K/1', 'December', 0, 0, 0, true);
        $this->assertSame('24370650', (string) $y['X']);         // AM17 = AM41
        $this->assertSame('202471000', (string) $y['F']['pkp']); // AM34
        $this->assertSame('24370650', (string) $y['tax']);       // AN41 = AN44
        // with a netto part next to it the allowance stays the PPh of the gross-up part alone; the Mix column taxes all income
        $z = $this->tax('K/1', 63000000)->grossUpYear('300000000', '51583870', '3815574', '0', 7, 'K/1', 'December', 0, 0, 0, true);
        $this->assertSame('24370650', (string) $z['X']);
        $this->assertSame(1, Q::cmp($z['tax'], $z['X']));
    }

    public function test_a_death_makes_all_neto_a_year(): void
    {
        // sheet "PPh Meninggal dunia": April to December, TK/0, bruto 88,320,143 (THR 6,558,904 included), pension 2,104,345
        $months = array_fill(0, 8, ['bruto' => 0, 'iur' => 0, 'ter' => 0]);
        $months[] = ['bruto' => '88320143', 'iur' => '2104345', 'ter' => 0];
        $f = $this->tax('TK/0', 54000000)->yearly($months, 9, 'TK/0', 'Death');
        $this->assertSame('4416007', (string) $f['bj']);       // 4,416,007.15, not rounded in the sum
        $this->assertSame('109066388', (string) $f['netoTax']); // 81,799,790.85 / 9 x 12
        $this->assertSame('55066000', (string) $f['pkp']);
        $this->assertSame('2753300', (string) $f['taxDue']);
    }

    public function test_a_death_makes_a_year_by_the_months_worked_and_adds_the_previous_neto_as_it_is(): void
    {
        // sheet "Pajak Mix - 20260327 - Meninggal dunia", column AO corrected (15-12-2026): AO32 = AO30 + AO31 + AO30 / (B4-B3+1) x (12-(B4-B3+1)),
        // so January to March is neto / 3 x 12, not neto + neto / 12 x 10 (13 months); the neto of the previous employer (AO31) is not made a year
        $months = [['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 10000000, 'iur' => 0, 'ter' => 0]];
        $f = $this->tax('TK/0', 54000000)->yearly($months, 3, 'TK/0', 'Death', '5000000');
        $this->assertSame('119000000', (string) $f['netoTax']); // (30,000,000 - 1,500,000) / 3 x 12 + 5,000,000
        $this->assertSame('65000000', (string) $f['pkp']);
    }

    public function test_the_gross_up_of_a_year_takes_the_larger_exact_allowance(): void
    {
        // the user's sheet "ini.xlsx" (15-12-2026), "Revise THR" column AM (Gross Up), as Proint: K/1, January to December, income 3,756,224,152
        // without the allowance, pension 32,405,658. Both 1,497,209,450 (PKP 5,152,027,000) and 1,497,209,800 (PKP 5,152,028,000) are exact;
        // the larger one is taken
        $y = $this->tax('K/1', 63000000)->grossUpYear('3756224152', '0', '32405658', '0', 12, 'K/1', 'December');
        $this->assertSame('1497209800', (string) $y['X']);        // AM17 = AM41
        $this->assertSame('5152028000', (string) $y['F']['pkp']); // AM34
        $this->assertSame('1497209800', (string) $y['F']['tax']);
    }

    public function test_the_gross_up_of_a_year_with_one_exact_allowance(): void
    {
        // "ini.xlsx", "Existing THR" column AM: K/0, January to December, income 1,158,895,980 without the allowance, pension 20,874,000
        $y = $this->tax('K/0', 58500000)->grossUpYear('1158895980', '0', '20874000', '0', 12, 'K/0', 'December');
        $this->assertSame('380080600', (string) $y['X']);         // AM17 = AM41
        $this->assertSame('1453602000', (string) $y['F']['pkp']); // AM34
    }

    public function test_a_resign_is_not_made_a_year(): void
    {
        $months = [['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 20000000, 'iur' => 0, 'ter' => 0]];
        $f = $this->tax('TK/0', 54000000)->yearly($months, 2, 'TK/0', 'Resign');
        $this->assertSame('29000000', (string) $f['netoTax']);
    }
}
