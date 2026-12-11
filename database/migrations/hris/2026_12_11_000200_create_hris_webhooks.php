<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// full-api webhooks (docs/KONTRAK-API-FULL-API.md part 6). webhook_subscriptions is read only for the application account
// (php artisan hris:api-webhook writes it as owner); the secret is sealed with the data key, because HRIS signs with it.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $s = Schema::connection($this->connection);
        $s->create('webhook_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->string('client_name', 50)->unique();
            $t->string('url', 500);
            $t->text('events'); // JSON list
            $t->text('secret_encrypted');
            $t->boolean('active')->default(true);
            $t->dateTime('created_at', 3);
            $t->dateTime('updated_at', 3);
        });
        $s->create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->char('delivery_id', 36)->unique();
            $t->string('client_name', 50);
            $t->string('event', 50);
            $t->longText('body');
            $t->string('status', 10); // Pending, Sent, Failed
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at', 3);
            $t->unsignedSmallInteger('last_status')->nullable();
            $t->string('last_error', 200)->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('updated_at', 3);
            $t->index(['status', 'next_attempt_at'], 'webhook_deliveries_due');
        });
        // what the scan saw last time (login state per employee, payroll run status, last change time)
        $s->create('webhook_watch', function (Blueprint $t) {
            $t->string('watch_key', 150)->primary();
            $t->string('value', 100);
            $t->dateTime('updated_at', 3);
        });
    }

    public function down(): void
    {
        $s = Schema::connection($this->connection);
        foreach (['webhook_watch', 'webhook_deliveries', 'webhook_subscriptions'] as $t) {
            $s->dropIfExists($t);
        }
    }
};
