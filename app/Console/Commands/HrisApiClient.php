<?php

namespace App\Console\Commands;

use App\Services\Hris\Api\ApiClients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The keys of API v1, one per application (docs/KONTRAK-API-FULL-API.md part 9). A new or rotated key is shown once;
 * HRIS keeps only its hash. Put it in the .env of that application.
 */
class HrisApiClient extends Command
{
    protected $signature = 'hris:api-client {name : api-users-new, api-ess, portal, psikotes, web-career or another name}
        {--scopes= : comma separated rights; default the preset of the name}
        {--rate= : requests per minute}
        {--rotate : give the application a new key (the old one stops at once)}
        {--disable : stop the key}
        {--list : show the applications and their rights}';

    protected $description = 'Creates, rotates or stops the API v1 key of an application';

    public function handle(): int
    {
        $db = DB::connection('hris_owner');
        if ($this->option('list')) {
            $this->table(['name', 'active', 'rate/min', 'scopes'], $db->table('api_clients')->orderBy('name')->get()
                ->map(fn ($c) => [$c->name, $c->active ? 'yes' : 'no', $c->rate_per_minute, implode(', ', json_decode($c->scopes, true) ?: [])])->all());

            return self::SUCCESS;
        }
        $name = (string) $this->argument('name');
        if (! preg_match('/^[a-z][a-z0-9-]{1,49}$/', $name)) {
            $this->error('The name may have lower case letters, digits and dashes.');

            return self::FAILURE;
        }
        $row = $db->table('api_clients')->where('name', $name)->first();
        $now = now()->format('Y-m-d H:i:s.v');
        if ($this->option('disable')) {
            $n = $db->table('api_clients')->where('name', $name)->update(['active' => false, 'updated_at' => $now]);
            $this->info($n ? "$name: stopped." : "$name: not found.");

            return $n ? self::SUCCESS : self::FAILURE;
        }
        [$scopes, $rate] = ApiClients::PRESETS[$name] ?? [[], 600];
        if ($this->option('scopes') !== null) {
            $scopes = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('scopes')))));
        } elseif ($row) {
            $scopes = json_decode($row->scopes, true) ?: [];
        }
        $rate = $this->option('rate') !== null ? (int) $this->option('rate') : ($row ? (int) $row->rate_per_minute : $rate);
        if ($scopes === [] || $rate < 1) {
            $this->error('Give --scopes and --rate for an application without a preset.');

            return self::FAILURE;
        }
        $key = null;
        $values = ['scopes' => json_encode($scopes), 'rate_per_minute' => $rate, 'active' => true, 'updated_at' => $now];
        if (! $row || $this->option('rotate')) {
            $key = 'hk_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $values['key_hash'] = ApiClients::hash($key);
        }
        $row ? $db->table('api_clients')->where('id', $row->id)->update($values)
            : $db->table('api_clients')->insert($values + ['name' => $name, 'created_at' => $now]);
        $this->info("$name: ".implode(', ', $scopes)."; $rate per minute.");
        if ($key) {
            $this->line('Key (shown once, put it in the .env of the application): '.$key);
        }

        return self::SUCCESS;
    }
}
