<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PCN Type › Company Rule (the user, 17-12-2026): only a PCN type meant for Transfer Company may move the employee to another
// company. The rule has the choices Must change / May change / Must not change. A type without a rule gets Must change when
// its name or code says Transfer Company, else Must not change; the old values No change / Free are renamed to Must not change /
// May change (same meaning). The Rules text of the list follows. Nothing else of a type changes.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db) {
            $n = 0;
            foreach ($db->table('master_records')->where('collection', '/pcn_type')->where('status', '!=', 'Deleted')->orderBy('id')->lockForUpdate()->get(['id', 'data', 'version']) as $r) {
                $d = json_decode((string) $r->data, true);
                if (! is_array($d)) {
                    continue;
                }
                // the rule of that day (later replaced by Required Changes › Company, 2026_12_17_000320)
                $rule = match (trim((string) ($d['r_company'] ?? ''))) {
                    'Must change' => 'Must change',
                    'May change', 'Free' => 'May change',
                    'Must not change', 'No change' => 'Must not change',
                    default => preg_match('/transfer\s*company/i', ($d['nama'] ?? '').' '.($d['kode'] ?? '')) ? 'Must change' : 'Must not change',
                };
                if (($d['r_company'] ?? null) === $rule) {
                    continue;
                }
                $d['r_company'] = $rule;
                $txt = trim((string) ($d['rules_txt'] ?? ''));
                $txt = preg_replace('/\s*·?\s*Company: [A-Za-z ]+?(?=\s*·|$)/u', '', $txt) ?? $txt;
                $txt = trim($txt, " ·");
                $d['rules_txt'] = $txt === '' || $txt === 'Free' ? 'Company: '.$rule : $txt.' · Company: '.$rule;
                $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $r->version + 1]);
                $n++;
            }
            if ($n) {
                echo "  PCN Type Company Rule: {$n} type(s) set\n";
            }
        });
    }

    public function down(): void
    {
        // Must not change / May change mean what No change / Free meant
    }
};
