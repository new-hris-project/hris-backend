<?php

namespace Tests\Feature\Hris;

use Illuminate\Support\Facades\Http;

/** UAT B6 (14-12-2026): Attendance Report › Save to Excel reads every page of the filter with a larger page (limit, at most 1000). */
class TimeAttendanceExportTest extends HrisTestCase
{
    public function test_the_limit_sets_the_page_size_and_has_a_maximum(): void
    {
        config(['hris_bridge.ess_api_url' => 'http://ess.test/api', 'hris_bridge.service_key' => 'k-test-time']);
        Http::fake(['http://ess.test/api/*' => Http::response('down', 500)]);
        foreach (['T1', 'T2', 'T3'] as $no) {
            $this->person($no);
        }
        $this->account('admin1', $this->group('ADM', 'Administrator'));
        $this->signIn('admin1')->assertOk();
        $q = 'time/attendance?from=2026-12-01&to=2026-12-10';

        // the screen: 100 rows a page = 10 employees of 10 days, so all 3 on one page
        $this->api('GET', $q)->assertOk()->assertJsonPath('data.pages', 1)->assertJsonPath('data.employees', 3)->assertJsonCount(30, 'data.rows');
        // the export with 20 rows a page: 2 employees a page, 2 pages, together every day once
        $a = $this->api('GET', $q.'&limit=20&page=1')->assertOk()->assertJsonPath('data.pages', 2)->assertJsonCount(20, 'data.rows');
        $b = $this->api('GET', $q.'&limit=20&page=2')->assertOk()->assertJsonCount(10, 'data.rows');
        $keys = array_map(fn ($r) => $r['employee_no'].'|'.$r['date'], array_merge($a->json('data.rows'), $b->json('data.rows')));
        $this->assertCount(30, array_unique($keys));
        // one status: the limit is the number of days a page
        $this->api('GET', $q.'&status=ABSENT&limit=7')->assertOk()->assertJsonPath('data.pages', (int) ceil($this->api('GET', $q.'&status=ABSENT&limit=1000')->json('data.total') / 7));
        // more than 1000 a page is refused
        $this->api('GET', $q.'&limit=1001')->assertStatus(422);
        $this->api('GET', $q.'&limit=0')->assertStatus(422);
    }
}
