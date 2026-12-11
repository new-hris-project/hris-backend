<?php

/**
 * full-api: writes the structure scripts (10-*.sql ... 70-*.sql; the number only sets the order) of the databases that are not built by Laravel migrations,
 * from the structure of the old databases. Structure only: no row is read.
 *
 * Usage (from hris-backend):
 *   php database/full-api/generate-structure.php <mariadb-dump> <defaults-extra-file> <port>
 * The source server is only read (mariadb-dump --no-data). The scripts are committed; this generator is kept to show how
 * they were made and to make them again from another snapshot.
 *
 * Rules (KONTRAK / CLAUDE.md section 2):
 * - one script per target database; no CREATE DATABASE / USE (build-structure.ps1 picks the name);
 * - tables moved from hr_master_2026 into ess_transaction and hr_access are added to those scripts;
 * - a foreign key is kept only when the table it points to is in the same target database; every other one is dropped and
 *   listed in fk-dropped.tsv (column values stay; the owner app checks them through the HRIS API);
 * - utf8mb4 everywhere: *_bin stays binary (utf8mb4_bin), every other collation becomes utf8mb4_general_ci;
 * - no AUTO_INCREMENT start value (the data step sets it); DEFINER = CURRENT_USER for routines and triggers.
 */

if ($argc < 4) {
    fwrite(STDERR, "Usage: php generate-structure.php <mariadb-dump> <defaults-extra-file> <port>\n");
    exit(2);
}
[, $dumpBin, $cnf, $port] = $argv;
$out = __DIR__;

/** target => [ [source schema, include tables (null = all), exclude patterns] , ... ] */
$targets = [
    '10-ess_master' => [['ess_master', null, []]],
    '20-ess_transaction' => [
        ['ess_transaction', null, []],
        ['hr_master_2026', ['notification', 'notification_recipient', 'notification_target', 'approval_email_token'], []],
    ],
    '30-hr_access' => [
        ['hr_access', null, []],
        ['hr_master_2026', ['users', 'personal_access_token', 'personal_access_token_details'], []],
    ],
    '50-talent_recruitment' => [['talent_recruitment', null, ['/^mst_talent_request_rule$/']]],
    '60-talent_development' => [['talent_development', null, ['/^roles_00_/', '/^trn_inspection_/', '/^trn_knowledge_/', '/^trn_memo_/', '/^trn_notes_/']]],
    '70-psikotes' => [['psikotes', null, []]],
];

function dump(string $bin, string $cnf, string $port, array $args): string
{
    $cmd = escapeshellarg($bin).' '.escapeshellarg('--defaults-extra-file='.$cnf).' -h127.0.0.1 -P'.(int) $port
        .' --skip-comments --compact --skip-tz-utc '.implode(' ', array_map('escapeshellarg', $args));
    $res = shell_exec($cmd.' 2>&1');
    if (! is_string($res) || preg_match('/^mariadb-dump: /m', $res)) {
        fwrite(STDERR, "mariadb-dump failed:\n".$res);
        exit(1);
    }

    return $res;
}

function collation(string $c): string
{
    return str_ends_with($c, '_bin') ? 'utf8mb4_bin' : 'utf8mb4_general_ci';
}

function charsets(string $sql): string
{
    $sql = preg_replace_callback('/CHARACTER SET (\w+) COLLATE (\w+)/', fn ($m) => 'CHARACTER SET utf8mb4 COLLATE '.collation($m[2]), $sql);
    $sql = preg_replace('/CHARACTER SET (?!utf8mb4\b)\w+/', 'CHARACTER SET utf8mb4', $sql);
    $sql = preg_replace_callback('/ COLLATE (\w+)/', fn ($m) => ' COLLATE '.collation($m[1]), $sql);
    $sql = preg_replace_callback('/DEFAULT CHARSET=(\w+)( COLLATE=(\w+))?/', fn ($m) => 'DEFAULT CHARSET=utf8mb4 COLLATE='.collation($m[3] ?? 'x'), $sql);
    $sql = preg_replace('/CHARSET (?!utf8mb4\b)\w+/', 'CHARSET utf8mb4', $sql);

    return $sql;
}

$dropped = ["target\ttable\tconstraint\tcolumns\treferences\n"];
$summary = [];
foreach ($targets as $file => $sources) {
    // the tables of this target, to decide which foreign keys stay
    $tables = [];
    foreach ($sources as [$schema, $only, $exclude]) {
        $list = dump($dumpBin, $cnf, $port, ['--no-data', '--skip-triggers', $schema]);
        preg_match_all('/^CREATE TABLE `([^`]+)`/m', $list, $m);
        foreach ($m[1] as $t) {
            if ($only !== null && ! in_array($t, $only, true)) {
                continue;
            }
            foreach ($exclude as $re) {
                if (preg_match($re, $t)) {
                    continue 2;
                }
            }
            $tables[$t] = $schema;
        }
    }
    ksort($tables);

    $body = '';
    $fkKept = 0;
    $fkDropped = 0;
    foreach ($sources as [$schema]) {
        $mine = array_keys(array_filter($tables, fn ($s) => $s === $schema));
        if (! $mine) {
            continue;
        }
        $ddl = dump($dumpBin, $cnf, $port, array_merge(['--no-data', '--triggers', '--skip-add-drop-table', $schema], $mine));
        foreach (preg_split('/(?<=;)\n/', $ddl) as $stmt) {
            if (! preg_match('/^CREATE TABLE `([^`]+)`/m', $stmt, $tm)) {
                // keep triggers only; session lines of --compact are left out
                if (preg_match('/CREATE .*TRIGGER/s', $stmt)) {
                    $body .= trim($stmt)."\n\n";
                }
                continue;
            }
            $table = $tm[1];
            $lines = explode("\n", trim($stmt));
            $keep = [];
            foreach ($lines as $line) {
                if (preg_match('/^\s*CONSTRAINT `([^`]+)` FOREIGN KEY \(([^)]+)\) REFERENCES (?:`([^`]+)`\.)?`([^`]+)`/', $line, $fk)) {
                    $refSchema = $fk[3] !== '' ? $fk[3] : $schema;
                    if (isset($tables[$fk[4]]) && $tables[$fk[4]] === $refSchema) {
                        $keep[] = preg_replace('/REFERENCES `[^`]+`\.`/', 'REFERENCES `', $line);
                        $fkKept++;
                    } else {
                        $dropped[] = substr($file, 3)."\t$table\t$fk[1]\t".str_replace('`', '', $fk[2])."\t$refSchema.$fk[4]\n";
                        $fkDropped++;
                    }
                    continue;
                }
                $keep[] = $line;
            }
            // the line before the closing ") ENGINE" must not end with a comma
            for ($i = count($keep) - 1; $i > 0; $i--) {
                if (str_starts_with($keep[$i], ')')) {
                    $keep[$i - 1] = rtrim($keep[$i - 1], ',');
                    break;
                }
            }
            $sql = implode("\n", $keep);
            $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
            $body .= charsets($sql)."\n\n";
        }
    }

    // functions and procedures of the main source only
    $routines = dump($dumpBin, $cnf, $port, ['--no-data', '--no-create-info', '--skip-triggers', '--routines', $sources[0][0]]);
    $routines = trim(preg_replace('/^\/\*!\d+ SET [^\n]*\*\/;\n?/m', '', $routines));
    if ($routines !== '') {
        $body .= charsets($routines)."\n";
    }
    $body = preg_replace('/DEFINER=`[^`]*`@`[^`]*`/', 'DEFINER=CURRENT_USER', $body);

    $head = "-- full-api structure: $file (generated by generate-structure.php; structure only, no data)\n"
        ."-- Run with build-structure.ps1. Foreign keys to tables outside this database are left out: see fk-dropped.tsv.\n"
        ."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
    file_put_contents("$out/$file.sql", $head.$body."SET FOREIGN_KEY_CHECKS = 1;\n");
    $summary[] = sprintf("%-24s tables=%d fk_kept=%d fk_dropped=%d", $file, count($tables), $fkKept, $fkDropped);
}
file_put_contents("$out/fk-dropped.tsv", implode('', $dropped));
echo implode("\n", $summary)."\n";
