<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PPh Template · PPh Items is the only place of the PPh item of a salary item (the user, 15-12-2026): the field "PPh Component
// (1721-A1)" of the Salary Item master is no longer read. A template item without a PPh item number used that field (or 01 for a
// deduction, 03 for income); the number is now written into the template, so no payroll result and no 1721-A1 changes.
// Only items without a number change; a template without a list or with NONE stays as it is.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $items = [];
        foreach ($db->table('master_records')->where('collection', '/komponen_gaji')->where('status', '!=', 'Deleted')->get(['record_key', 'data']) as $r) {
            $items[strtoupper($r->record_key)] = json_decode($r->data, true) ?: [];
        }
        foreach ($db->table('master_records')->where('collection', '/pph_template')->where('status', '!=', 'Deleted')->get(['id', 'data', 'version']) as $t) {
            $data = json_decode($t->data, true) ?: [];
            $v = trim((string) ($data['pph_items'] ?? ''));
            if ($v === '' || strtoupper($v) === 'NONE') {
                continue;
            }
            $changed = false;
            $out = [];
            foreach (preg_split('/[,\s]+/', $v) as $x) {
                [$code, $n] = array_pad(explode(':', $x, 2), 2, '');
                $code = strtoupper(trim($code));
                if ($code === '') {
                    continue;
                }
                if (trim($n) === '') {
                    $i = $items[$code] ?? [];
                    $n = (string) ($i['kode_komponen_pph'] ?? '') ?: (($i['iod'] ?? '') === 'Deduction' ? '01' : '03');
                    $changed = true;
                }
                $out[] = $code.':'.str_pad(trim($n), 2, '0', STR_PAD_LEFT);
            }
            if ($changed) {
                $data['pph_items'] = implode(',', $out);
                $db->table('master_records')->where('id', $t->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $t->version + 1]);
            }
        }
    }

    public function down(): void
    {
        // the numbers stay: they are what the payroll used before
    }
};
