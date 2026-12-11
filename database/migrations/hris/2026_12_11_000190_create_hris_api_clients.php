<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// full-api (API v1, docs/KONTRAK-API-FULL-API.md): one key per application, kept as a hash; every call is logged without data.
// api_clients is read only for the application account (php artisan hris:api-client writes it as owner); api_call_logs is add only.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $s = Schema::connection($this->connection);
        $s->create('api_clients', function (Blueprint $t) {
            $t->id();
            $t->string('name', 50)->unique();
            $t->char('key_hash', 64)->unique();
            $t->text('scopes'); // JSON list
            $t->unsignedInteger('rate_per_minute');
            $t->boolean('active')->default(true);
            $t->dateTime('created_at', 3);
            $t->dateTime('updated_at', 3);
        });
        $s->create('api_call_logs', function (Blueprint $t) {
            $t->id();
            $t->string('client_name', 50);
            $t->string('method', 10);
            $t->string('route', 150);
            $t->unsignedSmallInteger('status');
            $t->unsignedInteger('duration_ms');
            $t->dateTime('created_at', 3);
            $t->index(['client_name', 'created_at'], 'api_call_logs_client_time');
        });
    }

    public function down(): void
    {
        $s = Schema::connection($this->connection);
        $s->dropIfExists('api_call_logs');
        $s->dropIfExists('api_clients');
    }
};
