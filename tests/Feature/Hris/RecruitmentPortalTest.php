<?php

namespace Tests\Feature\Hris;

use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The recruitment screens of HRIS reach the HR endpoints of the candidate portal only through HRIS (the user, 05-12-2026). */
class RecruitmentPortalTest extends HrisTestCase
{
    private const SALT = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hris_portal.url' => 'http://portal.test', 'hris_portal.key' => 'internal-key', 'hris_portal.salt' => self::SALT]);
    }

    /** an answer encrypted as the portal does */
    private function sealed(array $data): string
    {
        $iv = random_bytes(16);

        return openssl_encrypt(json_encode($data), 'aes-256-cbc', self::SALT, 0, $iv).base64_encode($iv);
    }

    public function test_the_portal_is_called_for_the_nik_of_the_user_with_the_rights_of_the_menu(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true, 'data' => [['id' => 7]]]))]);
        $this->account('rec1', $this->group('REC', 'Ordinary', ['/recruitment_process' => []]), ['employee_no' => 'E001']);
        $this->account('nonik', $this->group('REC2', 'Ordinary', ['/recruitment_process' => []]));
        $this->account('other', $this->group('OTH', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E002']);

        $this->signIn('rec1')->assertOk();
        $this->api('GET', 'recruitment-portal/candidates?page=2&nik=HACK')->assertOk()->assertJsonPath('data.0.id', 7);
        Http::assertSent(fn (Sent $r) => $r->url() === 'http://portal.test/api/candidates?page=2&nik=HACK' && $r->header('X-Nik') === ['E001']
            && $r->header('X-Internal-Key') === ['internal-key']);

        // reading only: no button, so no change
        $this->api('POST', 'recruitment-portal/candidates', ['x' => 1])->assertStatus(403);
        // not a known address, a second path, a strange part
        $this->api('GET', 'recruitment-portal/nothing-here')->assertStatus(404);
        $this->api('GET', 'recruitment-portal/candidates/..%2Fx')->assertStatus(404);
        $this->api('GET', 'recruitment-portal/candidates/../x')->assertStatus(404);
        $this->api('GET', 'recruitment-portal/candidates/.x')->assertStatus(404);
        Http::assertSentCount(1);


        // a candidate is found by e-mail address
        $this->account('db', $this->group('CDB', 'Ordinary', ['/recruitment_candidate_database' => []]), ['employee_no' => 'E003']);
        $this->signIn('db')->assertOk();
        $this->api('GET', 'recruitment-portal/candidate-database/rina.sari+cv@mail.co.id')->assertOk();
        Http::assertSent(fn (Sent $r) => $r->url() === 'http://portal.test/api/candidate-database/rina.sari%2Bcv%40mail.co.id' || $r->url() === 'http://portal.test/api/candidate-database/rina.sari+cv@mail.co.id');

        $this->signIn('other')->assertOk();
        $this->api('GET', 'recruitment-portal/candidates')->assertStatus(403);
        $this->signIn('nonik')->assertOk();
        $this->api('GET', 'recruitment-portal/candidates')->assertStatus(422);
    }

    public function test_a_file_of_the_portal_comes_back_as_a_download_and_an_upload_goes_on_as_multipart(): void
    {
        Http::fake(['portal.test/api/candidates/CAND1/cv' => Http::response('%PDF-1.4 cv', 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="cv rina.pdf"']),
            'portal.test/api/document-administrations/*' => Http::response($this->sealed(['success' => true, 'data' => ['id' => 9]]))]);
        $this->account('rec1', $this->group('REC', 'Ordinary', ['/recruitment_process' => ['Add', 'Edit']]), ['employee_no' => 'E001']);
        $this->signIn('rec1')->assertOk();

        $r = $this->api('GET', 'recruitment-portal/candidates/CAND1/cv')->assertOk();
        $this->assertSame('%PDF-1.4 cv', $r->getContent());
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename="cv rina.pdf"', (string) $r->headers->get('Content-Disposition'));

        $this->api('POST', 'recruitment-portal/document-administrations/CAND1', ['kode_dokumen' => 'KTP', '_files' => ['file' => ['name' => '../ktp.pdf', 'content' => base64_encode('%PDF ktp')]]])
            ->assertOk()->assertJsonPath('data.id', 9);
        $this->api('POST', 'recruitment-portal/document-administrations/CAND1', ['_files' => ['file' => ['name' => 'x.pdf', 'content' => '***']]])->assertStatus(422);
        $this->api('PUT', 'recruitment-portal/document-administrations/CAND1', ['_files' => ['file' => ['name' => 'y.pdf', 'content' => base64_encode('%PDF y')]]])->assertOk();
        Http::assertSent(fn (Sent $r) => $r->method() === 'POST' && $r->isMultipart() && collect($r->data())->contains(fn ($p) => $p['name'] === '_method' && $p['contents'] === 'PUT'));
        Http::assertSent(fn (Sent $r) => $r->method() === 'POST' && str_contains($r->url(), 'document-administrations/CAND1') && $r->isMultipart()
            && collect($r->data())->contains(fn ($p) => $p['name'] === 'kode_dokumen' && $p['contents'] === 'KTP')
            && collect($r->data())->contains(fn ($p) => $p['name'] === 'file' && $p['filename'] === 'ktp.pdf' && $p['contents'] === '%PDF ktp')
            && ! collect($r->data())->contains(fn ($p) => str_starts_with($p['name'], '_files')));
    }

    public function test_a_change_is_in_the_audit_and_a_fault_of_the_portal_shows_no_details(): void
    {
        Http::fake(['portal.test/api/interviews' => Http::response($this->sealed(['success' => true])),
            'portal.test/api/mcus' => Http::response('SQLSTATE secret details', 500)]);
        // scheduling an interview is the old right schedule_interview: the Edit button of Recruitment Process
        $this->account('rec1', $this->group('REC', 'Ordinary', ['/recruitment_process' => ['Add', 'Edit']]), ['employee_no' => 'E001']);
        $this->signIn('rec1')->assertOk();

        $this->api('POST', 'recruitment-portal/interviews', ['candidate' => 3])->assertOk()->assertJsonPath('success', true);
        Http::assertSent(fn (Sent $r) => $r->method() === 'POST' && $r['candidate'] === 3);
        $this->assertTrue(DB::connection('hris')->table('audit_logs')->where('route', '/recruitment_process')->whereIn('action', ['Add', 'Edit'])->exists());

        $r = $this->api('POST', 'recruitment-portal/mcus', [])->assertStatus(502);
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
    }

    public function test_an_action_with_its_own_button_needs_that_button(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true]))]);
        $this->account('add', $this->group('A', 'Ordinary', ['/recruitment_employee_request' => ['Add', 'Edit']]), ['employee_no' => 'E001']);
        $this->account('od', $this->group('B', 'Ordinary', ['/recruitment_employee_request' => ['Approve']]), ['employee_no' => 'E002']);
        $this->account('rec', $this->group('R', 'Ordinary', ['/recruitment_process' => []]), ['employee_no' => 'E9']);
        $this->signIn('add')->assertOk();
        $this->api('POST', 'recruitment-portal/talent-requests/PTK2026120001/od-verify')->assertStatus(403);
        $this->api('PUT', 'recruitment-portal/talent-requests/PTK2026120001/recruiter', ['nik_recruiter' => 'E9'])->assertOk();
        // posting the vacancy is the Post button of Employee Request (old key post_vacancy); editing it is Edit of Job Vacancy
        $this->api('POST', 'recruitment-portal/talent-requests/PTK2026120001/vacancy')->assertStatus(403);
        $this->api('PUT', 'recruitment-portal/talent-requests/PTK2026120001/vacancy')->assertStatus(403);
        $this->signIn('od')->assertOk();
        $this->api('POST', 'recruitment-portal/talent-requests/PTK2026120001/od-verify', ['catatan' => 'ok'])->assertOk();
        Http::assertSent(fn (Sent $r) => str_ends_with($r->url(), '/api/talent-requests/PTK2026120001/od-verify'));
    }

    public function test_the_profile_of_a_candidate_is_edited_from_the_personal_data_center_or_the_process(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true]))]);
        $this->account('pdc', $this->group('PDC', 'Ordinary', ['/recruitment_candidate_personal_data_center' => ['Edit']]), ['employee_no' => 'E001']);
        $this->account('see', $this->group('SEE', 'Ordinary', ['/recruitment_candidate_personal_data_center' => []]), ['employee_no' => 'E002']);
        $this->account('proc', $this->group('PRC', 'Ordinary', ['/recruitment_process' => ['Edit']]), ['employee_no' => 'E003']);
        foreach (['pdc', 'proc'] as $who) {
            $this->signIn($who)->assertOk();
            $this->api('PUT', 'recruitment-portal/candidates/CAND1', ['nama_depan' => 'Rina'])->assertOk();
            $this->api('PUT', 'recruitment-portal/candidates/CAND1/detail', ['jenis_kelamin' => 'P'])->assertOk();
            $this->api('POST', 'recruitment-portal/candidates/CAND1/families', ['nama' => 'Ayah'])->assertOk();
            $this->api('DELETE', 'recruitment-portal/candidates/CAND1/references/4')->assertOk();
            $this->api('PUT', 'recruitment-portal/document-administrations/1/documents/2/data', ['data' => ['no_kk' => '1']])->assertOk();
        }
        $this->signIn('see')->assertOk();
        $this->api('GET', 'recruitment-portal/candidates/CAND1/detail')->assertOk();
        $this->api('PUT', 'recruitment-portal/candidates/CAND1/detail', ['jenis_kelamin' => 'P'])->assertStatus(403);
        $this->api('PUT', 'recruitment-portal/candidates/CAND1/trainings/2', ['subjek' => 'x'])->assertStatus(403);
        $this->api('PUT', 'recruitment-portal/document-administrations/1/documents/2/data', ['data' => ['no_kk' => '1']])->assertStatus(403);
        // the CPDC right does not reach the steps of the process
        $this->signIn('pdc')->assertOk();
        $this->api('POST', 'recruitment-portal/candidates/CAND1/steps/screening/result', ['hasil' => 'passed'])->assertStatus(403);
    }

    public function test_the_actions_of_a_step_need_the_buttons_of_the_old_rights(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true]))]);
        $this->account('post', $this->group('PST', 'Ordinary', ['/recruitment_process' => ['Post']]), ['employee_no' => 'E001']);
        $this->account('edit', $this->group('EDT', 'Ordinary', ['/recruitment_process' => ['Edit']]), ['employee_no' => 'E002']);
        $this->signIn('post')->assertOk();
        $this->api('POST', 'recruitment-portal/candidates/C1/steps/screening/result', ['hasil' => 'passed'])->assertOk();
        $this->api('PUT', 'recruitment-portal/candidates/C1/screening-notes', ['catatan_screening' => 'ok ok ok ok'])->assertOk();
        $this->api('POST', 'recruitment-portal/candidates/C1/forms/application_form/review', ['keputusan' => 'confirmed'])->assertStatus(403);
        $this->api('POST', 'recruitment-portal/mcus/4/result', ['hasil' => 'fit'])->assertStatus(403);
        $this->signIn('edit')->assertOk();
        $this->api('POST', 'recruitment-portal/candidates/C1/steps/screening/result', ['hasil' => 'passed'])->assertStatus(403);
        $this->api('POST', 'recruitment-portal/candidates/C1/forms/application_form/review', ['keputusan' => 'confirmed'])->assertOk();
        $this->api('POST', 'recruitment-portal/mcus/4/result', ['hasil' => 'fit'])->assertOk();
        $this->api('POST', 'recruitment-portal/mcus/4/cancel')->assertStatus(403);
        $this->api('POST', 'recruitment-portal/candidates/manual', ['nama_depan' => 'x'])->assertStatus(403);
    }

    public function test_the_recruiter_list_of_hris_and_assigning_through_the_portal(): void
    {
        $ptk = $this->group('PTK', 'Ordinary', ['/recruitment_employee_request' => ['Edit']]);
        $this->account('hr', $ptk, ['employee_no' => 'E001', 'name' => 'Head HR']);
        $this->account('rec', $this->group('REC', 'Ordinary', ['/recruitment_process' => []]), ['employee_no' => 'E002', 'name' => 'Rina Recruiter']);
        $this->account('rec2', $this->group('REC2', 'Ordinary', ['/recruitment_process' => []]), ['name' => 'No Number']);
        $this->account('pay', $this->group('PAY', 'Ordinary', ['/agama' => []]), ['employee_no' => 'E003', 'name' => 'Payroll']);
        $this->signIn('hr')->assertOk();
        $this->api('GET', 'recruitment-recruiters')->assertOk()->assertJsonPath('data', [['nik' => 'E002', 'nama' => 'Rina Recruiter']]);
        $this->api('GET', 'recruitment-recruiters?search=zzz')->assertOk()->assertJsonPath('data', []);
        // assigning one: the list of Assign Recruiter comes from the structure (portal, the user 10-12-2026), so HRIS forwards the
        // choice and the portal checks it
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true]))]);
        $this->api('PUT', 'recruitment-portal/talent-requests/PTK1/recruiter', ['nik_recruiter' => 'E003'])->assertOk();
        Http::assertSentCount(1);
        $this->signIn('pay')->assertOk();
        $this->api('GET', 'recruitment-recruiters')->assertStatus(403);
    }

    public function test_the_signer_of_a_letter_is_a_member_of_the_group_with_the_button(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true]))]);
        $this->account('rec', $this->group('REC', 'Ordinary', ['/recruitment_process' => ['Edit', 'Post']]), ['employee_no' => 'E001', 'name' => 'Rina']);
        $this->account('mgr', $this->group('MGR', 'Ordinary', ['/recruitment_process' => ['Approve']]), ['employee_no' => 'E002', 'name' => 'Manager']);
        $this->account('vp1', $vp = $this->group('VP', 'Ordinary', ['/recruitment_cnb_approval' => ['Approve']]), ['employee_no' => 'E003', 'name' => 'VP Satu']);
        $this->account('vp2', $vp, ['employee_no' => 'E004', 'name' => 'VP Dua']);
        $this->signIn('rec')->assertOk();
        $this->api('GET', 'recruitment-signers/mcu')->assertOk()->assertJsonPath('data', [['nik' => 'E002', 'nama' => 'Manager']]);
        $this->api('GET', 'recruitment-signers/contract')->assertOk()->assertJsonCount(2, 'data');
        // one member: HRIS fills the signer in; someone else is refused before the portal is called
        $this->api('POST', 'recruitment-portal/mcus/4/letter')->assertOk();
        Http::assertSent(fn (Sent $r) => str_ends_with($r->url(), '/api/mcus/4/letter') && ($r->data()['nik_penandatangan'] ?? null) === 'E002');
        $this->api('POST', 'recruitment-portal/mcus/4/letter', ['nik_penandatangan' => 'E001'])->assertStatus(422)->assertJsonPath('code', 'NOT_SIGNER');
        // several members: the user's pick goes on, nothing is filled in without one
        $this->api('POST', 'recruitment-portal/onboardings/2/letter', ['nomor_spk' => 'X', 'nik_penandatangan' => 'E004'])->assertOk();
        Http::assertSent(fn (Sent $r) => str_ends_with($r->url(), '/api/onboardings/2/letter') && ($r->data()['nik_penandatangan'] ?? null) === 'E004');
        $this->api('POST', 'recruitment-portal/onboardings/pkwtt', [])->assertOk();
        Http::assertSent(fn (Sent $r) => str_ends_with($r->url(), '/api/onboardings/pkwtt') && ! isset($r->data()['nik_penandatangan']));
    }

    public function test_the_rights_of_the_user_go_to_the_portal_as_the_keys_of_the_old_app(): void
    {
        Http::fake(['portal.test/*' => Http::response($this->sealed(['success' => true, 'data' => []]))]);
        $this->account('mgr', $this->group('MGR', 'Ordinary', ['/recruitment_process' => ['Approve', 'Post'], '/recruitment_employee_request' => ['Post']]), ['employee_no' => 'E001']);
        $this->signIn('mgr')->assertOk();
        $keys = $this->api('GET', 'auth/me')->assertOk()->json('data.rec_keys');
        foreach (['recruitment_process.view', 'recruitment_process.view_all', 'recruitment_employee_request.view_all', 'recruitment_job_vacancy.view_all', 'recruitment_candidate_personal_data_center.view_all', 'recruitment_process.pass_step', 'recruitment_employee_request.post_vacancy'] as $k) {
            $this->assertContains($k, $keys);
        }
        $this->assertNotContains('recruitment_process.create', $keys);
        $this->assertNotContains('recruitment_employee_request.od_verify', $keys);

        $this->api('GET', 'recruitment-portal/candidates')->assertOk();
        Http::assertSent(fn (Sent $r) => in_array('recruitment_process.view_all', explode(',', $r->header('X-Hris-Keys')[0] ?? ''), true));
        // a master is read from any recruitment menu (dropdowns), but changed only on its own menu
        $this->api('GET', 'recruitment-portal/alasan/dropdown?kategori=umum')->assertOk();
        $this->api('POST', 'recruitment-portal/alasan', ['nama' => 'x'])->assertStatus(403);
        $this->account('set', $this->group('SET', 'Ordinary', ['/recruitment_config/rejection_reason' => ['Add']]), ['employee_no' => 'E002']);
        $this->signIn('set')->assertOk();
        $this->api('POST', 'recruitment-portal/alasan', ['nama' => 'x'])->assertOk();
        $this->api('PUT', 'recruitment-portal/alasan/A1', ['nama' => 'x'])->assertStatus(403);
    }

    public function test_without_the_settings_the_portal_is_off(): void
    {
        config(['hris_portal.key' => '']);
        $this->account('rec1', $this->group('REC', 'Ordinary', ['/recruitment_process' => []]), ['employee_no' => 'E001']);
        $this->signIn('rec1')->assertOk();
        $this->api('GET', 'recruitment-portal/candidates')->assertStatus(503);
    }
    public function test_payroll_downloads_a_contract_letter_with_the_download_right_only(): void
    {
        Http::fake(['portal.test/api/onboardings/5/letter/pdf' => Http::response('%PDF-1.4 pkwt', 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="PKWT_X.pdf"']),
            'portal.test/*' => Http::response($this->sealed(['success' => true, 'data' => []]))]);
        $this->account('pay', $this->group('PAY', 'Ordinary', ['/recruitment_contract_letter' => ['Export']]), ['employee_no' => 'E001']);
        $this->account('see', $this->group('SEE', 'Ordinary', ['/recruitment_contract_letter' => []]), ['employee_no' => 'E002']);
        $this->signIn('pay')->assertOk();
        $this->api('GET', 'recruitment-portal/contract-letters')->assertOk();
        $this->assertSame('%PDF-1.4 pkwt', $this->api('GET', 'recruitment-portal/onboardings/5/letter/pdf')->assertOk()->getContent());
        // the right covers the letter, not the rest of the onboarding
        $this->api('GET', 'recruitment-portal/onboardings/5')->assertStatus(403);
        $this->signIn('see')->assertOk();
        $this->api('GET', 'recruitment-portal/contract-letters')->assertOk();
        $this->api('GET', 'recruitment-portal/onboardings/5/letter/pdf')->assertStatus(403);
    }
}
