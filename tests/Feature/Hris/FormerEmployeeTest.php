<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Mantan Pegawai, findings A4-22..A4-26 (17-12-2026). All people are made up. */
class FormerEmployeeTest extends HrisTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['/perusahaan' => 'O01', '/department' => 'D1', '/posisi' => 'J1', '/tingkat_jabatan' => 'C2', '/lokasi' => 'KP01', '/tipe_karyawan' => 'PMN'] as $c => $k) {
            DB::connection('hris')->table('master_records')->updateOrInsert(['collection' => $c, 'record_key' => $k], ['name' => 'Name '.$k, 'status' => 'Active', 'data' => '{}', 'created_at' => HrisTime::now()]);
        }
        $this->person('L1', '2026-10-31');
        $this->person('A1');
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function entry(string $no, string $period, string $amount, array $more = [])
    {
        return $this->api('POST', 'transactions', ['type' => '/mantan_pegawai', 'employee_no' => $no, 'request_id' => (string) Str::uuid(),
            'data' => $more + ['periode' => $period, 'tanggal' => $period.'-15', 'upah' => $amount, 'deskripsi' => 'Bonus']]);
    }

    public function test_the_salary_item_is_not_needed_and_the_tax_object_is_filled_by_the_server(): void
    {
        // A4-24: no salary item; A4-23: a typed tax object is replaced by the code of a former employee
        $id = $this->entry('L1', '2026-12', '10000000', ['kode_objek' => '21-100-01'])->assertStatus(201)->json('data.id');
        $saved = $this->api('GET', "transactions/$id")->assertOk()->json('data');
        $this->assertSame('21-100-11', $saved['data']['kode_objek']);
        $this->assertSame('', (string) ($saved['data']['kode_komponen_gaji'] ?? ''));
        // A4-22: an employee who did not leave, or a period not after the resign month, is refused on the server too
        $this->entry('A1', '2026-12', '10000000')->assertStatus(422)->assertJsonPath('errors.employee_no.0', 'Mantan Pegawai is only for an employee who left. This employee has no resign date.');
        $this->entry('L1', '2026-10', '10000000')->assertStatus(422)->assertJsonPath('errors.employee_no.0', fn ($m) => str_contains($m, 'after the resign month'));
    }

    public function test_edit_delete_and_unapprove_follow_the_other_transactions(): void
    {
        // A4-25: an Open entry can be edited and deleted; an approved one unapproved
        $id = $this->entry('L1', '2026-12', '10000000')->assertStatus(201)->json('data.id');
        $this->api('PUT', "transactions/$id", ['version' => 1, 'data' => ['periode' => '2026-12', 'tanggal' => '2026-12-16', 'upah' => '12000000', 'deskripsi' => 'Bonus']])->assertOk()
            ->assertJsonPath('data.data.upah', '12000000')->assertJsonPath('data.data.kode_objek', '21-100-11');
        $this->api('POST', "transactions/$id/approve", ['version' => 2])->assertOk();
        $this->api('POST', "transactions/$id/unapprove", ['version' => 3, 'reason' => 'Amount'])->assertOk();
        $this->api('POST', "transactions/$id/delete", ['version' => 4])->assertOk();
        $this->assertSame('Deleted', DB::connection('hris')->table('transactions')->where('id', $id)->value('status'));
    }

    public function test_profile_and_the_list_by_period_with_tax(): void
    {
        // A4-23: the form shows the KPP, PTKP and NPWP and the tax object
        $p = $this->api('GET', 'payroll/former/profile?employee_no=L1')->assertOk()->json('data');
        $this->assertSame(['L1', '2026-10-31', '21-100-11'], [$p['employee_no'], $p['resign_date'], $p['object_code']]);
        $this->assertArrayHasKey('kpp', $p);
        $this->assertArrayHasKey('ptkp', $p);
        $this->assertArrayHasKey('npwp', $p);
        // A4-26: the list of a period range, with the PPh 21 of each entry (the same as the Tax button)
        $nov = $this->entry('L1', '2026-11', '10000000')->assertStatus(201)->json('data.id');
        $this->entry('L1', '2027-01', '20000000')->assertStatus(201);
        $rows = $this->api('GET', 'payroll/former/list?from=2026-11&to=2026-12')->assertOk()->json('data.rows');
        $this->assertSame([['2026-11', '10000000', $this->api('GET', "payroll/former/$nov")->json('data.pph'), 'Open', '21-100-11']],
            array_map(fn ($r) => [$r['period'], $r['bruto'], $r['pph'], $r['status'], $r['object_code']], $rows));
        $this->assertCount(2, $this->api('GET', 'payroll/former/list?from=2026-11&to=2027-01')->assertOk()->json('data.rows'));
        $this->api('GET', 'payroll/former/list?from=2027-01&to=2026-11')->assertStatus(422);
    }
}
