<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * full-api (the user, 11-12-2026): HRIS reads and writes its own database only; nothing connects to the old databases any more
 * (hr_master_2026, hr_transaksi_2026, payroll_2026, the ESS, access and talent databases of the old app, or their prod_ / src_
 * copies on this server). Two locks, besides the database account that holds rights on hris_api only:
 *  - every connection that points elsewhere than an *_api database of this server is taken out of the config, so calling it fails;
 *  - a query that names an old database (schema.table) is refused before it runs.
 */
class NoLegacyDatabases
{
    /** a schema name of the old app (or a copy of it) used as schema.table */
    public const OLD_SCHEMA = '/(?<![\w$])`?(prod_\w+|src_\w+|hr_master_\d{4}|hr_transaksi_\d{4}|payroll_\d{4}|hr_master|hr_transaksi|payroll|ess_master|ess_transaction|hr_access|talent_development|talent_recruitment|psikotes|hris_local|hris_full)`?\s*\.\s*[`\w]/i';

    public static function on(): bool
    {
        return config('app.env') === 'hrisapi';
    }

    /** removes every connection that does not lead to an *_api database on the HRIS server; gives their names */
    public static function lockConnections(): array
    {
        $removed = [];
        $port = (string) config('database.connections.hris.port');
        foreach ((array) config('database.connections') as $name => $c) {
            $db = (string) ($c['database'] ?? '');
            $ok = in_array($c['driver'] ?? '', ['mysql', 'mariadb'], true) && preg_match('/^[a-z0-9_]+_api$/', $db)
                && (string) ($c['port'] ?? '') === $port;
            if (! $ok) {
                config(["database.connections.$name" => null]);
                $removed[] = $name;
            }
        }
        // the bridge read the users and superiors of the old access database: off (it already falls back when it cannot read)
        if (in_array(config('hris_bridge.users_connection'), $removed, true)) {
            config(['hris_bridge.users_connection' => null]);
        }
        if (! in_array(config('database.default'), ['hris', 'mysql', 'mariadb'], true) || config('database.connections.'.config('database.default')) === null) {
            config(['database.default' => 'hris']);
        }

        return $removed;
    }

    public static function refuseOldQueries(): void
    {
        $guard = function (string $sql) {
            if (preg_match(self::OLD_SCHEMA, $sql, $m)) {
                throw new RuntimeException('Blocked: full-api does not read the old database '.$m[1].'.');
            }
        };
        // on every connection left (DB::beforeExecuting alone reaches the default one only); a connection opens lazily
        foreach (array_keys(array_filter((array) config('database.connections'))) as $name) {
            DB::connection($name)->beforeExecuting($guard);
        }
    }
}
