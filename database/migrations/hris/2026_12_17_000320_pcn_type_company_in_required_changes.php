<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PCN Type simplified (the user, 17-12-2026): no Company Rule and no Must Not Change any more. Required Changes › Company
// ticked = the company must change (the types for Transfer Company); not ticked = the company may not change. A type whose
// Company Rule was Must change gets Company in its Required Changes; r_company and r_nochange stay in the data, unread.
// The Rules text of the list says "Company must change" or "Company stays".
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
                $req = array_values(array_filter(array_map('trim', explode(',', (string) ($d['req_changes'] ?? ''))), fn ($x) => $x !== ''));
                if (trim((string) ($d['r_company'] ?? '')) === 'Must change' && ! in_array('after_company', $req, true)) {
                    array_unshift($req, 'after_company');
                }
                $txt = trim((string) ($d['rules_txt'] ?? ''));
                $txt = trim(preg_replace('/\s*·?\s*Company:? [A-Za-z ]+?(?=\s*·|$)/u', '', $txt) ?? $txt, ' ·');
                $co = in_array('after_company', $req, true) ? 'Company must change' : 'Company stays';
                $txt = $txt === '' || $txt === 'Free' ? $co : $txt.' · '.$co;
                if (implode(',', $req) === (string) ($d['req_changes'] ?? '') && $txt === (string) ($d['rules_txt'] ?? '')) {
                    continue;
                }
                $d['req_changes'] = implode(',', $req);
                $d['rules_txt'] = $txt;
                $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $r->version + 1]);
                $n++;
            }
            if ($n) {
                echo "  PCN Type: Company in Required Changes, {$n} type(s) updated\n";
            }
        });
    }

    public function down(): void
    {
        // r_company is kept in the data
    }
};
