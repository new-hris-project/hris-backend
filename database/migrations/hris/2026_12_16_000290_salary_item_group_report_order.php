<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Report Order of the Salary Item Groups (the user, 16-12-2026): the columns of Recap / Detail per wage type follow the
// order of "Rekap Payroll.xlsx" (Rekap Upah: income then deductions; Rekap NU). Only a group without a Report Order gets
// one; an order saved by a user stays. Groups that are not in the Excel keep no order and come after, by code.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    private const ORDER = ['FIN', 'BPJ', 'ITA', 'JAM', 'RPL', 'OIN', 'OIP', 'OSL', 'OTP', 'OVT', 'BNS', 'BPS', 'DTA', 'JSD', 'KOP', 'ODE', 'PER', 'PTS',
        'I08', 'I10', 'I1101', 'I13', 'I14', 'I15', 'I1701', 'I21', 'I26', 'I27', 'I28', 'I29', 'I34', 'I35', 'I36', 'I32', 'I54', 'I61', 'I77', 'I78', 'I79'];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db) {
            foreach ($db->table('master_records')->where('collection', '/group_komponen_gaji')->where('status', '!=', 'Deleted')->get(['id', 'record_key', 'data', 'version']) as $g) {
                $at = array_search((string) $g->record_key, self::ORDER, true);
                $d = json_decode((string) $g->data, true);
                if ($at === false || ! is_array($d) || (string) ($d['rpt_order'] ?? '') !== '') {
                    continue;
                }
                $d['rpt_order'] = (string) (($at + 1) * 10);
                $db->table('master_records')->where('id', $g->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $g->version + 1]);
            }
        });
    }

    public function down(): void
    {
        // the order stays: it only orders the columns of the reports
    }
};
