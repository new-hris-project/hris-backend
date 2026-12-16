<?php

use App\Services\Hris\Payroll\WageType;
use App\Services\Hris\HrisTime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Wage Type (the user, 16-12-2026): the types of pay are a setup master, never fixed names. Our case: Upah, Non Upah and
// Insentif Kinerja are paid in the Monthly Salary (tax Regular), THR and Bonus in THR & Bonus (tax Irregular); each type is paid
// on its own. This migration:
// - adds the master /wage_type with the five types of our case (UPAH, NU, IK, THR, BONUS);
// - writes the code of the type into the Salary Item (field type): Upah -> UPAH, Non Upah -> NU, I30 Insentif Kinerja -> IK; the items
//   of THR & Bonus (the user, 16-12-2026): T01/T03/T04 and I57 -> THR, B01-B09, I24 and I73 -> BONUS (no result or record of
//   2026 has I24/I57/I73, checked 16-12-2026; in a Salary run an item of THR & Bonus counts as Upah, as before);
// - the payment part of a payment becomes the code of the type (Upah -> UPAH, Non Upah -> NU; only the label, no amount changes);
// - payroll_run_parts keeps, per run and type (other than the main type, which uses the run itself), the transfer and payment
//   dates and the items of the type when the month was paid. Every Salary month that is migrated or has a payment keeps the
//   items as they were (UPAH and NU, IK inside NU), so it shows the same numbers; the Non Upah dates of the run are copied there.
//   A month without any payment (December 2026, Posted) pays IK on its own (the user, 16-12-2026).
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $s = Schema::connection($this->connection);
        $db = DB::connection($this->connection);
        $now = HrisTime::now();

        $s->create('payroll_run_parts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('run_id');
            $t->string('wage_type', 20);
            $t->date('transfer_date')->nullable();
            $t->date('payment_date')->nullable();
            // the codes of the income items of the type when the month was first paid (null = the Salary Item master of today)
            $t->json('items')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('created_at', 3)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('updated_at', 3)->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unique(['run_id', 'wage_type']);
            $t->foreign('run_id')->references('id')->on('payroll_runs');
        });
        $db->statement("ALTER TABLE payroll_payments MODIFY part VARCHAR(20) NOT NULL DEFAULT 'All'");

        $db->transaction(function () use ($db, $now) {
            // 1. the master
            $have = $db->table('master_records')->where('collection', '/wage_type')->pluck('record_key')->map(fn ($x) => strtoupper($x))->all();
            foreach (WageType::SEED as $t) {
                if (! in_array($t['kode'], $have, true)) {
                    $db->table('master_records')->insert(['collection' => '/wage_type', 'record_key' => $t['kode'], 'name' => $t['nama'], 'status' => 'Active',
                        'data' => json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => 1, 'created_at' => $now]);
                }
            }

            // 2. the Salary Items; the Non Upah income items of before are the items of NU in the months that exist now
            $map = ['UPAH' => 'UPAH', 'NON UPAH' => 'NU'];
            $items = ['I30' => 'IK', 'I57' => 'THR', 'I24' => 'BONUS', 'I73' => 'BONUS'];
            $count = [];
            $nonWage = [];
            foreach ($db->table('master_records')->where('collection', '/komponen_gaji')->get(['id', 'record_key', 'status', 'data', 'version']) as $r) {
                $d = json_decode((string) $r->data, true) ?: [];
                $old = strtoupper(trim((string) ($d['type'] ?? '')));
                if ($old === 'NON UPAH' && ($d['iod'] ?? '') !== 'Deduction' && $r->status !== 'Deleted') {
                    $nonWage[] = (string) $r->record_key;
                }
                $key = strtoupper((string) $r->record_key);
            $new = $items[$key] ?? (($d['sistem'] ?? '') === 'THR' ? (str_starts_with($key, 'B') ? 'BONUS' : 'THR') : ($map[$old] ?? null));
                if ($new !== null && ($d['type'] ?? null) !== $new) {
                    $d['type'] = $new;
                    $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $r->version + 1]);
                }
                $k = ($new ?? ($d['type'] ?? '')) ?: '(none)';
                $count[$k] = ($count[$k] ?? 0) + 1;
            }
            sort($nonWage);

            // 3. the payment parts: the label becomes the code (no amount changes)
            $db->table('payroll_payments')->where('part', 'Upah')->update(['part' => 'UPAH']);
            $db->table('payroll_payments')->where('part', 'Non Upah')->update(['part' => 'NU']);

            // 4. every Salary month that is migrated or has a payment keeps its two parts as they were: NU with the Non Upah items of before
            $runs = $db->table('payroll_runs')->where('type', 'Salary')->where(fn ($q) => $q->where('is_historical', true)
                ->orWhereExists(fn ($x) => $x->from('payroll_payments')->whereColumn('payroll_payments.run_id', 'payroll_runs.id')))->get(['id', 'nu_transfer_date', 'nu_payment_date']);
            foreach ($runs as $run) {
                $db->table('payroll_run_parts')->insertOrIgnore(['run_id' => $run->id, 'wage_type' => 'NU', 'transfer_date' => $run->nu_transfer_date,
                    'payment_date' => $run->nu_payment_date, 'items' => json_encode($nonWage), 'created_at' => $now]);
            }
            if ($count !== [] || $runs->isNotEmpty()) {
                ksort($count);
                echo '  wage type of the salary items: '.implode(', ', array_map(fn ($k, $n) => "$k $n", array_keys($count), $count)).'; '.$runs->count()." Salary month(s) keep Upah / Non Upah\n";
            }
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);
        $db->table('payroll_payments')->where('part', 'UPAH')->update(['part' => 'Upah']);
        $db->table('payroll_payments')->where('part', 'NU')->update(['part' => 'Non Upah']);
        $db->statement("ALTER TABLE payroll_payments MODIFY part ENUM('All','Upah','Non Upah') NOT NULL DEFAULT 'All'");
        foreach ($db->table('master_records')->where('collection', '/komponen_gaji')->get(['id', 'data']) as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            if (in_array($d['type'] ?? '', ['UPAH', 'NU', 'IK', 'THR', 'BONUS'], true)) {
                $d['type'] = in_array($d['type'], ['NU', 'IK'], true) ? 'Non Upah' : 'Upah';
                $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
        }
        $db->table('master_records')->where('collection', '/wage_type')->delete();
        Schema::connection($this->connection)->dropIfExists('payroll_run_parts');
    }
};
