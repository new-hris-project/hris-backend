<?php

/**
 * Compares the full-api databases of this server with the structure files 10-*.sql ... 70-*.sql of this folder.
 * Read only: it changes nothing. For every missing column it prints the ALTER TABLE to run by hand.
 *
 *   APP_ENV=hrisapi php database/full-api/check-structure.php [name ...] [--suffix=_api]
 *   (PowerShell: $env:APP_ENV='hrisapi'; ..\tools\php\php.exe database\full-api\check-structure.php ess_master)
 *
 * It connects as DB_USERNAME of the .env, so it sees only the databases that account may read. Without a name it checks the four
 * databases HRIS reads: ess_master, ess_transaction, talent_development, talent_recruitment (add hr_access or psikotes by name).
 */

use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// MySQL 8 leaves out the display width of whole numbers (int(11) = int); spaces and quotes may differ too
function plainType(string $type): string
{
    $type = preg_replace('/\b(tinyint|smallint|mediumint|int|bigint|year)\(\d+\)/', '$1', strtolower($type));

    return preg_replace('/\s*,\s*/', ',', trim($type));
}

$suffix = '_api';
$names = [];
foreach (array_slice($argv, 1) as $arg) {
    str_starts_with($arg, '--suffix=') ? $suffix = substr($arg, 9) : $names[] = $arg;
}
$wanted = $names ?: ['ess_master', 'ess_transaction', 'talent_development', 'talent_recruitment'];
$problems = 0;

foreach ($wanted as $name) {
    $file = glob(__DIR__."/[0-9][0-9]-$name.sql")[0] ?? null;
    if (! $file) {
        echo "$name: no structure file\n";
        $problems++;

        continue;
    }
    $db = $name.$suffix;
    $sql = str_replace("\r\n", "\n", file_get_contents($file));
    preg_match_all('/^CREATE TABLE IF NOT EXISTS `([^`]+)` \(\n(.*?)\n\) ENGINE=/ms', $sql, $tables, PREG_SET_ORDER);
    preg_match_all('/^CREATE FUNCTION IF NOT EXISTS `([^`]+)`/m', $sql, $functions);

    $have = $collation = [];
    foreach (DB::select('SELECT table_name AS t, column_name AS c, column_type AS y, collation_name AS o FROM information_schema.columns WHERE table_schema = ?', [$db]) as $row) {
        $have[strtolower($row->t)][strtolower($row->c)] = $row->y;
        if ($row->o !== null && ! in_array($row->o, ['utf8mb4_general_ci', 'utf8mb4_bin'], true)) {
            $collation[$row->t] = $row->o;
        }
    }
    $routines = array_map(fn ($r) => strtolower($r->n), DB::select('SELECT routine_name AS n FROM information_schema.routines WHERE routine_schema = ?', [$db]));

    $missing = $alter = $differ = [];
    foreach ($tables as [, $table, $body]) {
        if (! isset($have[strtolower($table)])) {
            $missing[] = $table;

            continue;
        }
        $after = ' FIRST';
        foreach (explode("\n", $body) as $line) {
            if (! preg_match('/^\s*`([^`]+)` ((?:enum\(.*?\'\)|[a-z]+(?:\([\d,]+\))?)(?: unsigned)?)/', $line, $m)) {
                continue; // keys and constraints
            }
            $now = $have[strtolower($table)][strtolower($m[1])] ?? null;
            if ($now === null) {
                $alter[] = "ALTER TABLE `$db`.`$table` ADD COLUMN ".rtrim(trim($line), ',').$after.';';
            } elseif (plainType($now) !== plainType($m[2])) {
                $differ[] = "$table.$m[1]: here $now, expected $m[2]";
            }
            $after = " AFTER `$m[1]`";
        }
    }
    $noFunction = array_values(array_filter($functions[1], fn ($f) => ! in_array(strtolower($f), $routines, true)));

    echo "\n== $db: ".count($tables).' tables expected, '.count($have)." found\n";
    foreach (['Missing tables (run '.basename($file).')' => $missing, 'Missing functions (run '.basename($file).')' => $noFunction,
        'Missing columns (run these)' => $alter, 'Different types (look at them first)' => $differ,
        'Other collation than utf8mb4_general_ci (foreign keys may be refused)' => array_map(fn ($t, $o) => "$t: $o", array_keys($collation), $collation)] as $title => $list) {
        if ($list) {
            $problems += count($list);
            echo "$title: ".count($list)."\n  ".implode("\n  ", $list)."\n";
        }
    }
}

echo $problems ? "\n$problems difference(s) found. Nothing was changed.\n" : "\nOK: the structure is complete.\n";
exit($problems ? 1 : 0);
