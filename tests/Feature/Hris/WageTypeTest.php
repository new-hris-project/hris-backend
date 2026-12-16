<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\WageType;
use Illuminate\Support\Facades\DB;

/**
 * Wage Type (the user, 16-12-2026): a setup master with the process, the tax category, the payment order and the default payment
 * day of each type; every salary item takes one type of the process it is paid in. Our case: UPAH, NU, IK (Monthly Salary, Regular)
 * and THR, BONUS (THR & Bonus, Irregular).
 */
class WageTypeTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::connection('hris')->table('master_records')->insert(['collection' => '/group_komponen_gaji', 'record_key' => 'FIN', 'name' => 'Fixed', 'status' => 'Active', 'data' => json_encode(['kode' => 'FIN', 'nama' => 'Fixed']), 'created_at' => HrisTime::now()]);
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function item(array $data, ?array $old = null)
    {
        $data += ['nama' => 'Item', 'iod' => 'Income', 'metode' => 'Editable', 'kode_grup_komponen_gaji' => 'FIN'];
        if ($old === null) {
            return $this->api('POST', 'masters', ['collection' => '/komponen_gaji', 'data' => $data]);
        }

        return $this->api('PUT', 'masters/'.$old['id'], ['version' => $old['version'], 'status' => 'Active', 'data' => $data]);
    }

    private function type(array $data, string $status = 'Active', ?array $old = null)
    {
        return $old === null ? $this->api('POST', 'masters', ['collection' => '/wage_type', 'status' => $status, 'data' => $data])
            : $this->api('PUT', 'masters/'.$old['id'], ['version' => $old['version'], 'status' => $status, 'data' => $data]);
    }

    public function test_the_master_has_the_five_types_and_its_own_rules(): void
    {
        $this->assertSame(['UPAH', 'NU', 'IK'], array_column(WageType::forProcess('Monthly Salary'), 'code'));
        $this->assertSame(['THR', 'BONUS'], array_column(WageType::forProcess('THR & Bonus'), 'code'));
        $this->assertSame(['Regular', 'Irregular', 25, 'Same month', 1, 'Next month'], [WageType::all()['IK']['tax_category'], WageType::all()['BONUS']['tax_category'],
            WageType::all()['UPAH']['pay_day'], WageType::all()['UPAH']['pay_month'], WageType::all()['NU']['pay_day'], WageType::all()['NU']['pay_month']]);
        $this->assertTrue(WageType::isMain('UPAH'));
        $this->assertFalse(WageType::isMain('NU'));
        $this->assertTrue(WageType::isMain('THR'));
        $this->assertSame('NU', WageType::code('Non Upah'));

        // the tax category follows the process; the payment order is a whole number, once per process; the payment day 1-31
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Monthly Salary', 'tax_category' => 'Irregular', 'urutan' => '4'])->assertStatus(422)->assertJsonValidationErrors('tax_category');
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Monthly Salary', 'tax_category' => 'Regular', 'urutan' => '2'])->assertStatus(422)->assertJsonValidationErrors('urutan');
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Monthly Salary', 'tax_category' => 'Regular', 'urutan' => '4', 'pay_day' => '32'])->assertStatus(422)->assertJsonValidationErrors('pay_day');
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Free text', 'tax_category' => 'Regular', 'urutan' => '4'])->assertStatus(422)->assertJsonValidationErrors('proses');
        $svc = $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Monthly Salary', 'tax_category' => 'Regular', 'urutan' => '4', 'pay_day' => '5', 'pay_month' => 'Next month'])->assertStatus(201)->json('data');
        WageType::forget();
        $this->assertSame(['UPAH', 'NU', 'IK', 'SVC'], array_column(WageType::forProcess('Monthly Salary'), 'code'));

        // a type in use by an active salary item stays active and keeps its process; an unused one may change
        $this->item(['kode' => 'I80', 'type' => 'SVC'])->assertStatus(201);
        $svc = DB::connection('hris')->table('master_records')->where('id', $svc['id'])->first(['id', 'version']);
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'Monthly Salary', 'tax_category' => 'Regular', 'urutan' => '4'], 'Inactive', (array) $svc)
            ->assertStatus(422)->assertJsonPath('errors.proses.0', '1 active salary item(s) use this wage type (I80): give them another wage type first.');
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge', 'proses' => 'THR & Bonus', 'tax_category' => 'Irregular', 'urutan' => '3'], 'Active', (array) $svc)->assertStatus(422);
        $this->type(['kode' => 'SVC', 'nama' => 'Service Charge 2', 'proses' => 'Monthly Salary', 'tax_category' => 'Regular', 'urutan' => '5'], 'Active', (array) $svc)->assertOk();
    }

    public function test_a_salary_item_takes_a_type_of_the_process_it_is_paid_in(): void
    {
        // the name of before the master is taken and saved as the code
        $this->item(['kode' => 'I81', 'type' => 'Non Upah'])->assertStatus(201)->assertJsonPath('data.data.type', 'NU');
        $this->item(['kode' => 'I82', 'type' => 'XX'])->assertStatus(422)->assertJsonValidationErrors('type');
        // an item calculated by THR is THR & Bonus; an item of another module of the monthly salary is Monthly Salary
        $this->item(['kode' => 'T01', 'sistem' => 'THR', 'type' => 'UPAH'])->assertStatus(422)->assertJsonPath('errors.type.0', 'This item is paid in THR & Bonus: choose a wage type of THR & Bonus.');
        $this->item(['kode' => 'T01', 'sistem' => 'THR', 'type' => 'THR'])->assertStatus(201);
        $this->item(['kode' => 'D04', 'iod' => 'Deduction', 'sistem' => 'PPh 21', 'type' => 'BONUS'])->assertStatus(422);
        // an Editable item may be either (I57 THR, I24 Bonus; the user 16-12-2026)
        $this->item(['kode' => 'I57', 'type' => 'THR'])->assertStatus(201);
        $this->item(['kode' => 'I30', 'type' => 'IK'])->assertStatus(201);
        WageType::forget();
        $this->assertSame(['NU', 'THR', 'THR', 'IK', null], [WageType::of('I81'), WageType::of('T01'), WageType::of('I57'), WageType::of('I30'), WageType::of('ZZ')]);
        // Non Upah and IK are not the main type (the rules that read "Non Upah" before: THR tax base, PCN schedule, slip); THR items are
        $this->assertSame([false, false, true, true], [WageType::isMain('I81'), WageType::isMain('I30'), WageType::isMain('T01'), WageType::isMain('ZZ')]);
        $this->assertTrue(WageType::isMainValue('Upah'));
        $this->assertFalse(WageType::isMainValue('Non Upah'));
        // Rekap & Detail Upah / Non Upah read the codes as before: Upah = the main type and THR & Bonus types, Non Upah = NU and IK
        $kind = new \ReflectionMethod(\App\Services\Hris\WageReport::class, 'kind');
        $this->assertSame(['Upah', 'Non Upah', 'Non Upah', 'Upah', 'Upah', 'Non Upah', '', 'XX'], array_map(fn ($v) => $kind->invoke(null, $v), ['UPAH', 'NU', 'IK', 'THR', 'BONUS', 'Non Upah', '', 'XX']));
    }
}
