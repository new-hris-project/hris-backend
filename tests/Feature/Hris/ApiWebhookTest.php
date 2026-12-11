<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\Api\Webhooks;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** API v1 webhooks (docs/KONTRAK-API-FULL-API.md part 6). Only sample data; no real server is called. */
class ApiWebhookTest extends HrisTestCase
{
    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hris_api.webhooks' => true, 'hris_api.webhook_hosts' => ['hooks.test']]);
        $db = DB::connection('hris_owner');
        foreach (['webhook_deliveries', 'webhook_watch', 'webhook_subscriptions', 'api_clients'] as $t) {
            $db->table($t)->delete();
        }
        $db->table('employees')->where('employee_no', 'like', '99000000%')->delete();
        $db->table('master_records')->where('record_key', 'like', 'ZZ%')->delete();
        $then = now()->subHour()->format('Y-m-d H:i:s');
        $db->table('employees')->insert(['employee_no' => '9900000001', 'full_name' => 'SAMPLE ONE', 'employment_status' => 'Active', 'company_code' => 'ZZC1',
            'department_code' => 'ZZD', 'job_title_code' => 'ZZJ', 'job_level_code' => 'ZZL1', 'employee_type_code' => 'ZZT', 'physical_location_code' => 'ZZLOC',
            'payroll_location_code' => 'ZZLOC', 'join_date' => '2020-01-01', 'created_at' => $then, 'updated_at' => $then]);
        Artisan::call('hris:api-client', ['name' => 'api-ess']);
        Artisan::call('hris:api-webhook', ['name' => 'api-ess', '--url' => 'https://hooks.test/hris']);
        preg_match('/Signing secret \(shown once.*\): (\S+)/', Artisan::output(), $m);
        $this->secret = $m[1] ?? '';
    }

    public function test_a_host_must_be_allowed(): void
    {
        $this->assertSame(1, Artisan::call('hris:api-webhook', ['name' => 'api-ess', '--url' => 'https://other.example/hris']));
        $this->assertFalse(Webhooks::hostAllowed('https://user@hooks.test/x'));
        $this->assertFalse(Webhooks::hostAllowed('ftp://hooks.test/x'));
        $this->assertTrue(Webhooks::hostAllowed('https://HOOKS.test/x'));
    }

    public function test_events_are_found_signed_and_sent(): void
    {
        $hooks = app(Webhooks::class);
        // the first scan only remembers what is there
        $this->assertSame(0, array_sum($hooks->scan()));
        DB::connection('hris_owner')->table('employees')->where('employee_no', '9900000001')
            ->update(['resign_date' => now()->subDays(2)->toDateString(), 'updated_at' => now()->format('Y-m-d H:i:s')]);
        $now = now()->format('Y-m-d H:i:s');
        DB::connection('hris_owner')->table('master_records')->insert(['collection' => '/negara', 'record_key' => 'ZZN', 'name' => 'SAMPLE', 'status' => 'Active',
            'data' => '{}', 'created_at' => $now, 'updated_at' => now()->addSecond()->format('Y-m-d H:i:s')]);
        $found = $hooks->scan();
        $this->assertSame([1, 1, 1], [$found['employee.deactivated'], $found['employee.changed'], $found['master.changed']]);
        // nothing new on the next scan
        $this->assertSame(0, array_sum($hooks->scan()));
        // a posted New Employee: employee.created only (api-users-new makes the login), not employee.changed
        $row = (array) DB::connection('hris_owner')->table('employees')->where('employee_no', '9900000001')->first();
        unset($row['id']);
        DB::connection('hris_owner')->table('employees')->insert(['employee_no' => '9900000002', 'resign_date' => null, 'updated_at' => now()->addSeconds(2)->format('Y-m-d H:i:s')] + $row);
        $new = $hooks->scan();
        $this->assertSame([1, 0], [$new['employee.created'], $new['employee.changed']]);
        DB::connection('hris_owner')->table('webhook_deliveries')->where('event', 'employee.created')->delete();

        Http::fake(['hooks.test/*' => Http::response('', 204)]);
        $this->assertSame(['sent' => 3, 'retry' => 0, 'failed' => 0], $hooks->send());
        Http::assertSentCount(3);
        Http::assertSent(function (Sent $r) {
            $body = json_decode($r->body(), true);

            return $r->header('X-HRIS-Signature')[0] === 'sha256='.hash_hmac('sha256', $r->body(), $this->secret)
                && $r->header('X-HRIS-Delivery')[0] === $body['id'] && $r->header('X-HRIS-Event')[0] === $body['event']
                && ($body['data'] === ['employee_no' => '9900000001'] || $body['data'] === ['name' => 'countries']);
        });
    }

    public function test_a_failed_delivery_is_tried_again_and_then_given_up(): void
    {
        app(Webhooks::class)->emit('employee.changed', ['employee_no' => '9900000001']);
        Http::fake(['hooks.test/*' => Http::response('', 500)]);
        $this->assertSame(['sent' => 0, 'retry' => 1, 'failed' => 0], app(Webhooks::class)->send());
        $d = DB::connection('hris')->table('webhook_deliveries')->first();
        $this->assertSame([1, 500, 'Pending'], [(int) $d->attempts, (int) $d->last_status, $d->status]);
        $this->assertGreaterThan(now()->format('Y-m-d H:i:s'), $d->next_attempt_at);
        // not due yet
        $this->assertSame(0, array_sum(app(Webhooks::class)->send()));
        DB::connection('hris_owner')->table('webhook_deliveries')->update(['attempts' => 5, 'next_attempt_at' => now()->subMinute()->format('Y-m-d H:i:s')]);
        $this->assertSame(['sent' => 0, 'retry' => 0, 'failed' => 1], app(Webhooks::class)->send());
        $this->assertSame('Failed', DB::connection('hris')->table('webhook_deliveries')->value('status'));
    }

    public function test_only_the_events_of_the_subscription_are_made(): void
    {
        Artisan::call('hris:api-webhook', ['name' => 'api-ess', '--events' => 'master.changed']);
        $this->assertSame(0, app(Webhooks::class)->emit('employee.changed', ['employee_no' => '9900000001']));
        $this->assertSame(1, app(Webhooks::class)->emit('master.changed', ['name' => 'countries']));
        $this->assertStringNotContainsString('whs_', (string) DB::connection('hris')->table('webhook_subscriptions')->value('secret_encrypted'));
    }
}
