<?php

namespace Tests\Feature\Hris;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Schedule Leave & Absence, leave requests of ESS (the user, 10-12-2026): HRIS lists the requests of the employees of the scope
 * and asks ESS on behalf of the employee HR picks, with the service key; ESS (faked here) runs its own leave code.
 * Rights of the menu /leave_schedule: the menu shows them, Add sends, Edit cancels.
 */
class LeaveRequestTest extends HrisTestCase
{
    private const ESS = 'http://ess.test/api';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hris_bridge.ess_api_url' => self::ESS, 'hris_bridge.service_key' => 'k-test-leave']);
        $this->person('L1');
        $this->person('L2', '2026-01-31');
    }

    private function fakeEss(array $create = ['success' => true, 'message' => 'Leave has been created'], int $status = 200): void
    {
        Http::fake([
            self::ESS.'/hris/leave_type' => Http::response(['success' => true, 'data' => [['kode' => 'ACT004', 'nama' => 'Cuti', 'kategori' => 'cuti', 'is_plafon_cuti' => 1, 'max_day' => '12']]]),
            self::ESS.'/hris/leave_summary' => Http::response(['success' => true, 'data' => ['remainder' => 12, 'amount' => 12, 'borrow_left' => 3, 'periods' => []]]),
            self::ESS.'/hris/get_holiday' => Http::response(['success' => true, 'data' => [['date' => '2026-12-25', 'deskripsi' => 'Natal']]]),
            self::ESS.'/hris/approver' => Http::response(['success' => false, 'message' => 'Superior not set'], 400),
            self::ESS.'/hris/get_trn_leave' => Http::response(['success' => true, 'data' => [['id' => '7', 'type' => 'cuti', 'image' => ['/srv/storage/cuti/2026/12/a.jpg']]]]),
            self::ESS.'/hris/getFile*' => Http::response(['success' => true, 'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==']),
            self::ESS.'/hris/create_leave' => Http::response($create, $status),
            self::ESS.'/hris/cancel_leave' => Http::response(['success' => true, 'message' => 'Successfully canceled leave']),
        ]);
    }

    public function test_the_page_of_one_employee_comes_from_ess_with_the_service_key(): void
    {
        $this->fakeEss();
        $this->account('lv', $this->group('LV', 'Ordinary', ['/leave_schedule' => []]));
        $this->signIn('lv')->assertOk();

        $this->api('GET', 'leave-request/employees?search=L')->assertOk()->assertJsonPath('data.0.nik', 'L1')->assertJsonCount(1, 'data');
        $r = $this->api('GET', 'leave-request/L1')->assertOk();
        $r->assertJsonPath('data.employee.nik', 'L1')->assertJsonPath('data.types.0.kode', 'ACT004')->assertJsonPath('data.summary.remainder', 12)
            ->assertJsonPath('data.approver', null)->assertJsonPath('data.errors.approver', 'Superior not set')
            ->assertJsonPath('data.can.add', false)->assertJsonPath('data.can.cancel', false);
        Http::assertSent(fn (HttpRequest $q) => $q->hasHeader('X-Service-Key', 'k-test-leave') && $q->hasHeader('X-Nik', 'L1') && str_ends_with($q->url(), '/hris/leave_type'));

        // without Add or Edit: refused before ESS is asked, and written in the audit
        $this->api('POST', 'leave-request/L1', ['kode_activity' => 'ACT004', 'date' => ['2026-12-21'], 'reason' => 'x'])->assertStatus(403);
        $this->api('POST', 'leave-request/L1/cancel', ['id' => '7', 'kode_activity' => 'ACT004', 'type' => 'cuti', 'reason' => 'x'])->assertStatus(403);
        Http::assertNotSent(fn (HttpRequest $q) => str_contains($q->url(), 'create_leave') || str_contains($q->url(), 'cancel_leave'));
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Access')->where('result', 'Denied')->where('route', '/leave_schedule')->exists());

        // an Inactive employee or one outside HRIS cannot be asked for
        $this->api('GET', 'leave-request/L2')->assertStatus(422)->assertJsonPath('code', 'NOT_ACTIVE');
        $this->api('GET', 'leave-request/NOPE')->assertStatus(404);
    }

    public function test_add_sends_the_request_of_the_mobile_app_and_a_refusal_of_ess_comes_back(): void
    {
        $this->fakeEss();
        $this->account('lva', $this->group('LA', 'Ordinary', ['/leave_schedule' => ['Add', 'Edit']]));
        $this->signIn('lva')->assertOk();

        $this->api('POST', 'leave-request/L1', ['kode_activity' => 'ACT004', 'date' => ['2026-12-22', '2026-12-21'], 'reason' => ' Family trip ', 'image' => []])
            ->assertOk()->assertJsonPath('data.message', 'Leave has been created');
        Http::assertSent(fn (HttpRequest $q) => str_ends_with($q->url(), '/hris/create_leave') && $q->method() === 'POST' && $q->hasHeader('X-Nik', 'L1')
            && $q['kode_activity'] === 'ACT004' && $q['date'] === ['2026-12-22', '2026-12-21'] && $q['reason'] === 'Family trip');
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('action', 'Add')->where('route', '/leave_schedule')->where('record', 'like', 'L1 %')->exists());

        // the shape is checked in HRIS: no reason, a date that is not a date
        $this->api('POST', 'leave-request/L1', ['kode_activity' => 'ACT004', 'date' => ['21-12-2026'], 'reason' => ''])->assertStatus(422);

        $this->api('POST', 'leave-request/L1/cancel', ['id' => '7', 'kode_activity' => 'ACT004', 'type' => 'cuti', 'reason' => 'Plan changed'])
            ->assertOk()->assertJsonPath('data.message', 'Successfully canceled leave');
        Http::assertSent(fn (HttpRequest $q) => str_ends_with($q->url(), '/hris/cancel_leave') && $q->method() === 'PATCH' && $q['id'] === '7' && $q['type'] === 'cuti');

        // an attachment of the employee's own requests only
        $this->api('GET', 'leave-request/L1/file?path='.urlencode('/srv/storage/cuti/2026/12/a.jpg'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->api('GET', 'leave-request/L1/file?path='.urlencode('/etc/passwd'))->assertStatus(404);
    }

    public function test_the_list_holds_the_requests_of_the_employees_of_the_scope(): void
    {
        Http::fake([self::ESS.'/hris/leave_list' => Http::response(['success' => true, 'data' => [
            ['id' => '5', 'nik' => 'L1', 'type' => 'cuti', 'status' => 'Approved', 'date' => ['2026-12-21']],
            ['id' => '9', 'nik' => 'L2', 'type' => 'izin', 'status' => 'Pending', 'date' => ['2026-12-22']],
        ]])]);
        $t = DB::connection('hris')->table('transactions')->insertGetId(['type' => '/leave_schedule', 'number' => 'LV/2026/0901', 'employee_id' => DB::connection('hris')->table('employees')->where('employee_no', 'L1')->value('id'),
            'status' => 'Posted', 'transaction_date' => '2026-12-21', 'data' => '{}', 'created_at' => now()]);
        DB::connection('hris')->table('ess_links')->insert(['source' => 'trn_cuti', 'source_id' => 5, 'part' => 1, 'transaction_id' => $t, 'state' => 'posted', 'created_at' => now()]);
        // the same id in the other ESS table is another request
        DB::connection('hris')->table('ess_links')->insert(['source' => 'trn_cuti', 'source_id' => 9, 'part' => 1, 'transaction_id' => $t, 'state' => 'posted', 'created_at' => now()]);

        $this->account('lvl', $this->group('LL', 'Ordinary', []));
        $this->signIn('lvl')->assertOk();
        $this->api('GET', 'leave-request?from=2026-12-01&to=2026-12-31')->assertStatus(403);

        $this->account('lvm', $this->group('LM', 'Ordinary', ['/leave_schedule' => ['Add']]));
        $this->signIn('lvm')->assertOk();
        $r = $this->api('GET', 'leave-request?from=2026-12-01&to=2026-12-31')->assertOk();
        $r->assertJsonPath('data.rows.0.nama', 'Person L1')->assertJsonPath('data.rows.0.hris', ['LV/2026/0901'])
            ->assertJsonPath('data.rows.1.nik', 'L2')->assertJsonPath('data.rows.1.employment_status', 'Inactive')->assertJsonPath('data.rows.1.hris', [])
            ->assertJsonPath('data.can.add', true)->assertJsonPath('data.can.cancel', false);
        // the server route of ESS: the key, no employee, and the employees of the user's scope
        Http::assertSent(fn (HttpRequest $q) => str_ends_with($q->url(), '/hris/leave_list') && $q->hasHeader('X-Service-Key', 'k-test-leave') && ! $q->hasHeader('X-Nik')
            && in_array('L1', $q['nik'], true) && $q['from'] === '2026-12-01' && $q['to'] === '2026-12-31');

        $this->api('GET', 'leave-request?from=2026-01-01&to=2027-06-30')->assertStatus(422)->assertJsonPath('code', 'RANGE');
    }

    public function test_a_refusal_of_ess_keeps_its_message_and_code(): void
    {
        $this->fakeEss(['success' => false, 'message' => 'Unpaid leave approval has not been set', 'code' => 'unpaid_leave_approval_not_set'], 400);
        $this->account('lvb', $this->group('LB', 'Ordinary', ['/leave_schedule' => ['Add']]));
        $this->signIn('lvb')->assertOk();

        $this->api('POST', 'leave-request/L1', ['kode_activity' => 'ACT015', 'date' => ['2026-12-21'], 'reason' => 'Urusan keluarga'])
            ->assertStatus(422)->assertJsonPath('code', 'unpaid_leave_approval_not_set')->assertJsonPath('message', 'Unpaid leave approval has not been set');
    }

    public function test_without_the_ess_address_it_says_what_to_set(): void
    {
        config(['hris_bridge.ess_api_url' => '']);
        $this->account('lvc', $this->group('LC', 'Ordinary', ['/leave_schedule' => []]));
        $this->signIn('lvc')->assertOk();

        $this->api('GET', 'leave-request/L1')->assertStatus(503)->assertJsonPath('code', 'ESS_NOT_SET');
    }

    public function test_a_key_ess_refuses_is_not_taken_for_an_unknown_employee(): void
    {
        $this->account('lvd', $this->group('LD', 'Ordinary', ['/leave_schedule' => []]));
        $this->signIn('lvd')->assertOk();

        // HrisOnBehalf: another key = the 404 of an unknown route; an unknown employee = 404 with data []
        Http::fake([self::ESS.'/*' => Http::response(['success' => false, 'message' => 'Ops.. Not Found', 'code' => 404], 404)]);
        $this->api('GET', 'leave-request/L1')->assertStatus(502)->assertJsonPath('code', 'ESS_KEY');
    }

    public function test_an_employee_ess_does_not_know_cannot_request_leave_there(): void
    {
        $this->account('lve', $this->group('LE', 'Ordinary', ['/leave_schedule' => []]));
        $this->signIn('lve')->assertOk();

        Http::fake([self::ESS.'/*' => Http::response(['success' => false, 'data' => [], 'message' => 'Employee not found'], 404)]);
        $this->api('GET', 'leave-request/L1')->assertStatus(422)->assertJsonPath('code', 'NOT_IN_ESS');
    }
}
