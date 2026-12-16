<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\AuditService;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MasterTest extends HrisTestCase
{
    private function admin(): void
    {
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
    }

    private function add(string $collection, array $data, array $more = [])
    {
        return $this->api('POST', 'masters', $more + ['collection' => $collection, 'data' => $data]);
    }

    private function raw(string $collection, string $key, array $data, array $more = []): int
    {
        return DB::connection('hris')->table('master_records')->insertGetId($more + ['collection' => $collection, 'record_key' => $key,
            'name' => $data['nama'] ?? null, 'data' => json_encode($data), 'created_at' => HrisTime::now()]);
    }

    public function test_numbers_are_encrypted_bound_to_their_purpose_and_comparable(): void
    {
        $s = app(SensitiveData::class);
        $a = $s->seal('employees.tax', '01.234.567.8-901.000');
        $b = $s->seal('employees.tax', '012345678901000');
        $this->assertNotSame($a['encrypted'], $b['encrypted']);
        $this->assertSame($a['hash'], $b['hash']);
        $this->assertSame('1000', $a['last4']);
        $this->assertStringNotContainsString('0123', json_encode($a));
        $this->assertSame('01.234.567.8-901.000', $s->open('employees.tax', $a['encrypted']));
        $this->assertNotSame($a['hash'], $s->hash('bank', '012345678901000'));
        $this->assertNull($s->seal('x', '123456')['last4']);
        $this->assertSame(['encrypted' => null, 'hash' => null, 'last4' => null], $s->seal('x', ' '));
        $raw = base64_decode(substr($a['encrypted'], 3));
        $raw[30] = $raw[30] ^ "\x01";
        foreach ([['bank', $a['encrypted']], ['employees.tax', 'v1:'.base64_encode($raw)], ['employees.tax', 'abc']] as [$purpose, $value]) {
            try {
                $s->open($purpose, $value);
                $this->fail('a changed or moved value was opened');
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString('0123', $e->getMessage());
            }
        }
        config(['hris.data_key' => base64_encode('too short')]);
        $this->expectException(RuntimeException::class);
        $s->seal('x', '1234567');
    }

    public function test_every_list_in_the_schema_is_complete(): void
    {
        $schema = app(SchemaService::class);
        $types = ['text', 'area', 'date', 'email', 'num', 'money', 'pct', 'bool', 'sel', 'ref', 'refs', 'emp', 'json', 'image'];
        foreach ($schema->collections() as $name) {
            $c = $schema->collection($name);
            $this->assertNotEmpty($c['menus']['open'], $name);
            $this->assertNotEmpty($c['menus']['edit'], $name);
            foreach ($c['key'] as $k) {
                $this->assertArrayHasKey($k, $c['fields'], "$name key");
            }
            foreach ($c['fields'] as $k => $f) {
                $this->assertContains($f['type'], $types, "$name.$k");
                if (in_array($f['type'], ['ref', 'refs'], true)) {
                    $this->assertCount(1, $schema->collection($f['ref'])['key'] ?? [], "$name.$k");
                }
                if (isset($f['options_from'])) {
                    $this->assertNotNull($schema->collection($f['options_from']), "$name.$k");
                }
            }
        }
    }

    public function test_records_are_added_checked_and_kept_in_one_form(): void
    {
        $this->admin();
        $this->add('/negara', ['kode' => 'INA', 'nama' => 'Indonesia'])->assertStatus(201)->assertJsonPath('data.record_key', 'INA');
        $this->add('/negara', ['kode' => 'ina', 'nama' => 'Again'])->assertStatus(409)->assertJson(['code' => 'DUPLICATE']);
        $this->add('/negara', ['kode' => 'X', 'nama' => ''])->assertStatus(422)->assertJsonPath('errors.nama.0', 'This field is required.');
        $this->add('/negara', ['kode' => 'X|Y', 'nama' => 'X'])->assertStatus(422);
        $this->add('/negara', ['kode' => 'X', 'nama' => 'X', 'other' => '1'])->assertStatus(422)->assertJsonPath('errors.other.0', 'This field is not known.');
        $this->add('/negara', ['kode' => 'X', 'nama' => ['a']])->assertStatus(422);
        $this->add('/users', ['kode' => 'X'])->assertStatus(404);
        $p = $this->add('/provinsi', ['kode_negara' => 'ina', 'kode' => 'BALI', 'nama' => 'Bali'])->assertStatus(201);
        $this->assertNotEmpty($p->json('data.created_at'));
        $p->assertJsonPath('data.data.kode_negara', 'INA')->assertJsonPath('data.parent_key', 'INA');
        $this->add('/provinsi', ['kode_negara' => 'ZZ', 'kode' => 'Q', 'nama' => 'Q'])->assertStatus(422)->assertJsonPath('errors.kode_negara.0', 'This code is not found or not active.');
        $this->assertSame(2, DB::connection('hris')->table('master_records')->where('collection', '!=', '/wage_type')->count());
        $this->assertSame(2, $this->audit('Add', 'Success'));
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }

    public function test_money_dates_and_effective_dates(): void
    {
        $this->admin();
        $this->raw('/kota', 'CT1', ['kode' => 'CT1', 'nama' => 'Kota']);
        $u = fn (array $x) => $this->add('/umr', $x + ['kode_kota' => 'CT1', 'start_date' => '2026-01-01', 'upah' => '04500000.50']);
        $u([])->assertStatus(201)->assertJsonPath('data.data.upah', '4500000.5')->assertJsonPath('data.effective_from', '2026-01-01')->assertJsonPath('data.record_key', 'CT1|2026-01-01');
        $u([])->assertStatus(409);
        foreach ([['upah' => '-1'], ['upah' => '1.234'], ['upah' => '1e9'], ['upah' => '1,5'], ['start_date' => '2026-02-30'], ['start_date' => '01-01-2026'], ['start_date' => '']] as $bad) {
            $u($bad + ['start_date' => '2027-01-01'])->assertStatus(422);
        }
        $u(['start_date' => '2027-01-01', 'upah' => 5000000])->assertStatus(201)->assertJsonPath('data.data.upah', '5000000');
    }

    public function test_an_update_keeps_the_key_old_values_and_import_fields_and_needs_the_version(): void
    {
        $this->admin();
        $this->raw('/negara', 'OLD', ['kode' => 'OLD', 'nama' => 'Old'], ['status' => 'Inactive']);
        $id = $this->raw('/provinsi', 'P1', ['kode' => 'P1', 'nama' => 'One', 'kode_negara' => 'OLD', 'extra_field' => 'kept']);
        $put = fn (array $data, int $version = 1, string $status = 'Active') => $this->api('PUT', "masters/$id", ['version' => $version, 'status' => $status, 'data' => $data]);
        $put(['nama' => 'Two'])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.data.kode_negara', 'OLD')->assertJsonPath('data.data.extra_field', 'kept')->assertJsonPath('data.name', 'Two');
        $put(['nama' => 'Three'])->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        $put(['kode' => 'P2'], 2)->assertStatus(422);
        $put(['nama' => ''], 2)->assertStatus(422);
        $put(['extra_field' => 'changed'], 2)->assertStatus(422);
        $put([], 2, 'Inactive')->assertOk()->assertJsonPath('data.status', 'Inactive');
        $this->api('DELETE', "masters/$id")->assertStatus(405);
        $this->assertSame(2, $this->audit('Edit', 'Success'));
    }

    public function test_an_organization_cannot_be_below_itself(): void
    {
        $this->admin();
        foreach (['A' => null, 'B' => 'A', 'C' => 'B'] as $k => $p) {
            $ids[$k] = $this->raw('/department', $k, ['kode' => $k, 'nama' => $k, 'kode_tipe_organisasi' => 'T', 'kode_org_level' => '1', 'parent_code' => $p ?? ''], ['parent_key' => $p]);
        }
        $put = fn (string $k, string $parent) => $this->api('PUT', 'masters/'.$ids[$k], ['version' => 1, 'status' => 'Active', 'data' => ['parent_code' => $parent]]);
        $put('A', 'C')->assertStatus(422)->assertJsonPath('errors.parent_code.0', 'A record cannot be below itself.');
        $put('A', 'a')->assertStatus(422);
        $put('C', 'A')->assertOk()->assertJsonPath('data.parent_key', 'A');
    }

    public function test_protected_numbers_are_masked_and_showing_one_is_in_the_audit(): void
    {
        $this->admin();
        $this->raw('/kpp', 'K1', ['kode' => 'K1', 'nama' => 'KPP']);
        $body = ['kode_kpp' => 'K1', 'id_npwp' => 'N1', 'npwp' => '012345678901234', 'registration_date' => '2020-01-01', 'nik_penganggung_jawab' => 'x', 'nama_penganggung_jawab' => 'Test Person'];
        $r = $this->add('/npwp_perusahaan', $body)->assertStatus(201)->assertJsonPath('data.data.npwp', '••••1234');
        $id = $r->json('data.id');
        $this->api('PUT', "masters/$id", ['version' => 1, 'status' => 'Active', 'data' => ['nama_penganggung_jawab' => 'Other Person']])->assertOk()->assertJsonPath('data.data.npwp', '••••1234');
        // whole on the screen (decision of the user, 03-12-2026), never in the database or the audit
        $this->assertStringContainsString('012345678901234', $this->api('GET', 'masters?collection=/npwp_perusahaan')->assertOk()->getContent());
        $text = json_encode(DB::connection('hris')->table('master_records')->get()).json_encode(DB::connection('hris')->table('audit_logs')->get());
        $this->assertStringNotContainsString('012345678901234', $text);
        $this->api('POST', "masters/$id/reveal", ['field' => 'npwp'])->assertOk()->assertJsonPath('data.value', '012345678901234');
        $this->api('POST', "masters/$id/reveal", ['field' => 'kode_kpp'])->assertStatus(422);
        $this->assertSame(1, $this->audit('Show Number', 'Success'));
        $this->assertStringNotContainsString('012345678901234', json_encode(DB::connection('hris')->table('audit_logs')->get()));
        $this->api('PUT', "masters/$id", ['version' => 2, 'status' => 'Active', 'data' => ['npwp' => '']])->assertStatus(422);
    }

    public function test_menus_buttons_and_lookups_are_checked_on_the_server(): void
    {
        $id = $this->raw('/kota', 'CT1', ['kode' => 'CT1', 'nama' => 'Kota Satu', 'kode_provinsi' => 'P', 'hidden' => 'x']);
        $this->raw('/kota', 'CT2', ['kode' => 'CT2', 'nama' => '100% Kota'], ['status' => 'Inactive']);
        $this->account('viewer', $this->group('V', 'Ordinary', ['/kota' => ['Export']]));
        $this->account('other', $this->group('O', 'Ordinary', ['/negara' => ['Add']]));
        $this->signIn('viewer');
        $this->api('GET', 'masters?collection=/kota')->assertOk()->assertJsonPath('data.total', 2);
        $this->api('GET', 'masters?collection=/kota&search=100%25')->assertOk()->assertJsonPath('data.total', 1);
        $this->api('GET', 'masters?collection=/kota&search=%25')->assertOk()->assertJsonPath('data.total', 1);
        $this->api('GET', 'masters/collections')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.buttons', []);
        $this->add('/kota', ['kode' => 'CT3', 'nama' => 'x'])->assertStatus(403)->assertJson(['code' => 'NO_ACCESS']);
        $this->api('PUT', "masters/$id", ['version' => 1, 'status' => 'Inactive', 'data' => []])->assertStatus(403);
        $this->signIn('other');
        $this->api('GET', 'masters?collection=/kota')->assertStatus(403);
        $this->add('/negara', ['kode' => 'INA', 'nama' => 'Indonesia'])->assertStatus(201);
        $this->api('GET', 'masters/lookup?collection=/kota')->assertOk()->assertExactJson(['success' => true, 'data' => [['record_key' => 'CT1', 'name' => 'Kota Satu', 'parent_key' => null]]]);
        $this->api('GET', 'masters/lookup?collection=/npwp_perusahaan')->assertStatus(403);
        $this->assertSame(4, $this->audit('Access', 'Denied'));
        $this->assertSame('Active', DB::connection('hris')->table('master_records')->where('id', $id)->value('status'));
    }

    public function test_a_user_with_selected_companies_only_sees_and_changes_those(): void
    {
        $schema = app(SchemaService::class);
        $name = collect($schema->collections())->first(fn ($n) => $schema->collection($n)['company']);
        $this->assertNotNull($name, 'a list with a company');
        $c = $schema->collection($name);
        $mine = $this->raw($name, 'R1', ['kode_perusahaan' => 'O01']);
        $theirs = $this->raw($name, 'R2', ['kode_perusahaan' => 'J26']);
        $all = $this->raw($name, 'R3', ['kode_perusahaan' => '']);
        $g = $this->group('G', 'Ordinary', [$c['menus']['edit'][0] => ['Edit']], ['member_rule' => '{"trustee":"Selected"}']);
        DB::connection('hris')->table('access_group_companies')->insert(['group_id' => $g, 'company_code' => 'O01']);
        $this->account('u1', $g);
        $this->account('u0', $this->group('G0', 'Ordinary', [$c['menus']['open'][0] => []], ['member_rule' => '{"trustee":"Selected"}']));
        $this->signIn('u1');
        $ids = fn () => collect($this->api('GET', 'masters?collection='.urlencode($name))->assertOk()->json('data.rows'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$mine, $all], $ids());
        foreach ([$theirs, $all] as $id) {
            $this->api('PUT', "masters/$id", ['version' => 1, 'status' => 'Inactive', 'data' => []])->assertStatus(403);
        }
        $this->signIn('u0');
        $this->assertSame([$all], $ids());
    }

    public function test_the_tables_keep_one_source_per_row(): void
    {
        $db = DB::connection('hris');
        $e = $db->table('employees')->insertGetId(['employee_no' => 'T1', 'full_name' => 'Test Person', 'employment_status' => 'Active', 'company_code' => 'O01', 'department_code' => 'D',
            'job_title_code' => 'J', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'L', 'payroll_location_code' => 'L',
            'join_date' => '2026-01-01', 'created_at' => HrisTime::now(), 'legacy_table' => 'a', 'legacy_id' => '1']);
        $t = fn (array $x) => $db->table('transactions')->insertGetId($x + ['type' => '/employee_loan', 'employee_id' => $e, 'transaction_date' => '2026-01-01', 'data' => '{}', 'created_at' => HrisTime::now()]);
        $t(['number' => 'LN/1', 'request_id' => '11111111-1111-1111-1111-111111111111']);
        foreach ([['number' => 'LN/1'], ['number' => 'LN/2', 'request_id' => '11111111-1111-1111-1111-111111111111'], ['employee_id' => 999999], ['status' => 'Wrong']] as $bad) {
            try {
                $t($bad);
                $this->fail('saved: '.json_encode($bad));
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_record_never_used_is_deleted_and_a_used_one_is_not(): void
    {
        // what can be added can be deleted, unless it was used; a deleted code can be added again (the user, 05-12-2026)
        $this->admin();
        $ina = $this->add('/negara', ['kode' => 'INA', 'nama' => 'Indonesia'])->json('data');
        $bali = $this->add('/provinsi', ['kode_negara' => 'INA', 'kode' => 'BALI', 'nama' => 'Bali'])->json('data');
        $del = fn (array $r) => $this->api('POST', "masters/{$r['id']}/delete", ['version' => $r['version']]);
        $del($ina)->assertStatus(409)->assertJson(['code' => 'USED']);
        $del(['version' => 9] + $bali)->assertStatus(409)->assertJson(['code' => 'CHANGED']);
        $del($bali)->assertOk()->assertJsonPath('data.status', 'Deleted');
        $this->api('GET', 'masters?collection='.urlencode('/provinsi'))->assertOk()->assertJsonPath('data.total', 0);
        $this->add('/provinsi', ['kode_negara' => 'INA', 'kode' => 'BALI', 'nama' => 'Bali'])->assertStatus(201);
        $this->assertSame(1, $this->audit('Delete', 'Success'));

        // a religion an employee has is used
        $isl = $this->add('/agama', ['kode' => 'ISL', 'nama' => 'Islam'])->json('data');
        DB::connection('hris')->table('employees')->insert(['employee_no' => 'E1', 'full_name' => 'Person E1', 'employment_status' => 'Active', 'religion_code' => 'ISL', 'company_code' => 'O01',
            'department_code' => 'D1', 'job_title_code' => 'J1', 'job_level_code' => 'C1', 'employee_type_code' => 'PMN', 'physical_location_code' => 'KP01', 'payroll_location_code' => 'KP01',
            'join_date' => '2020-01-15', 'created_at' => HrisTime::now()]);
        $del($isl)->assertStatus(409)->assertJson(['code' => 'USED']);
        $this->assertNull(app(AuditService::class)->verify()['problem']);
    }
}
