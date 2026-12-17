<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PCN Type › Data that this type changes (the user, 17-12-2026): ticked = may change in this type, not ticked = locked in the
// PCN form and refused by the server; Company ticked = the company must change. The ticks of the known types (confirmed by
// the user): Lulus Probation = Employment Type; Perpanjangan Kontrak = nothing (only the extension); Promotion / Demotion =
// Job Level, Job Title, Organization, Work Location, Payroll Location (+ Company "with Transfer Company"); Mutasi = Work
// Location, Payroll Location, Organization, Job Title (+ Company "with Transfer Company"); Promotion Acting = Job Title,
// Employment Type; system and inactive history types = everything. A type with its own list already is left alone.
return new class extends Migration
{
    protected $connection = 'hris_owner';

    private const ALL = ['after_company', 'after_location', 'after_payroll_location', 'after_department', 'after', 'after_level', 'after_type'];

    private const MOVE = ['after_location', 'after_payroll_location', 'after_department', 'after'];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $db->transaction(function () use ($db) {
            $done = [];
            foreach ($db->table('master_records')->where('collection', '/pcn_type')->where('status', '!=', 'Deleted')->orderBy('id')->lockForUpdate()->get(['id', 'record_key', 'name', 'status', 'data', 'version']) as $r) {
                $d = json_decode((string) $r->data, true);
                if (! is_array($d) || array_key_exists('may_change', $d)) {
                    continue;
                }
                $list = $this->ticks((string) ($d['nama'] ?? $r->name), ($d['r_system'] ?? '') === 'Yes' || $r->status === 'Inactive');
                if ($list === null) {
                    continue;
                }
                $d['may_change'] = implode(',', $list);
                $db->table('master_records')->where('id', $r->id)->update(['data' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'version' => $r->version + 1]);
                $done[] = $r->record_key;
            }
            if ($done) {
                echo '  PCN Type: Data that this type changes set for '.implode(', ', $done)."\n";
            }
        });
    }

    /** @return list<string>|null the ticks of a known type; null = unknown (kept on the old rules until the user ticks it) */
    private function ticks(string $name, bool $system): ?array
    {
        $n = mb_strtolower(trim($name));
        $company = str_contains($n, 'transfer company') ? ['after_company'] : [];

        return match (true) {
            $system => self::ALL,
            $n === 'lulus probation' => ['after_type'],
            $n === 'perpanjangan kontrak' => [],
            $n === 'promotion acting' => ['after', 'after_type'],
            str_starts_with($n, 'promotion') || str_starts_with($n, 'demotion') => array_merge($company, ['after_level'], self::MOVE),
            str_starts_with($n, 'mutasi') => array_merge($company, self::MOVE),
            default => null,
        };
    }

    public function down(): void
    {
        // the old rules apply again to a type without the list; remove may_change by hand if needed
    }
};
