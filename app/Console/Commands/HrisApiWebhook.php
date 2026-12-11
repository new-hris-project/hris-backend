<?php

namespace App\Console\Commands;

use App\Services\Hris\Api\Webhooks;
use App\Services\Hris\SensitiveData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** The webhook address of an application (docs/KONTRAK-API-FULL-API.md part 6). A new secret is shown once. */
class HrisApiWebhook extends Command
{
    protected $signature = 'hris:api-webhook {name : the application, as in hris:api-client}
        {--url= : the address that receives the POST}
        {--events= : comma separated; default all}
        {--rotate-secret : a new signing secret}
        {--disable : stop sending}';

    protected $description = 'Sets the webhook address, events and signing secret of an application';

    public function handle(SensitiveData $sensitive): int
    {
        $db = DB::connection('hris_owner');
        $name = (string) $this->argument('name');
        $row = $db->table('webhook_subscriptions')->where('client_name', $name)->first();
        $now = now()->format('Y-m-d H:i:s.v');
        if ($this->option('disable')) {
            $n = $db->table('webhook_subscriptions')->where('client_name', $name)->update(['active' => false, 'updated_at' => $now]);
            $this->info($n ? "$name: webhooks stopped." : "$name: not found.");

            return $n ? self::SUCCESS : self::FAILURE;
        }
        if (! $db->table('api_clients')->where('name', $name)->exists()) {
            $this->error('Make the key first: php artisan hris:api-client '.$name);

            return self::FAILURE;
        }
        $url = (string) ($this->option('url') ?? $row?->url ?? '');
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! Webhooks::hostAllowed($url)) {
            $this->error('Give --url with http(s) and a host listed in HRIS_WEBHOOK_HOSTS.');

            return self::FAILURE;
        }
        $events = $this->option('events') !== null ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('events')))))
            : ($row ? json_decode($row->events, true) : Webhooks::EVENTS);
        if ($events === [] || array_diff($events, Webhooks::EVENTS)) {
            $this->error('Events: '.implode(', ', Webhooks::EVENTS));

            return self::FAILURE;
        }
        $secret = null;
        $values = ['url' => $url, 'events' => json_encode($events), 'active' => true, 'updated_at' => $now];
        if (! $row || $this->option('rotate-secret')) {
            $secret = 'whs_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $values['secret_encrypted'] = $sensitive->seal('webhook:'.$name, $secret)['encrypted'];
        }
        $row ? $db->table('webhook_subscriptions')->where('id', $row->id)->update($values)
            : $db->table('webhook_subscriptions')->insert($values + ['client_name' => $name, 'created_at' => $now]);
        $this->info("$name: ".implode(', ', $events).'.');
        if ($secret) {
            $this->line('Signing secret (shown once, put it in the .env of the application): '.$secret);
        }

        return self::SUCCESS;
    }
}
