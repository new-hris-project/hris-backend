<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Letter Templates (the user, 05-12-2026): a Word file (.docx) with merge fields such as {{full_name}} is filled with the data
 * of HRIS, as a mail merge. The format is only the format; the data always comes from HRIS. Word often splits a typed field
 * over several pieces of text, so the fields are looked for in the whole text of each paragraph.
 */
class LetterMerge
{
    /** the processes a template is made for, and the transactions that print it */
    public const PROCESSES = [
        'PCN' => '/employee_movement',
        'Contract Extension' => '/employee_movement',
        'Probation' => '/employee_movement',
        'Termination' => '/employee_termination',
        'Warning Letter / Violation' => '/trn_pelanggaran',
        'Salary Change' => '/trn_personal_salary',
        'New Hire' => '/new_employee',
    ];

    /** the short names of the sources */
    public const SOURCES = ['PCN' => '/employee_movement', 'Termination' => '/employee_termination', 'Violation' => '/trn_pelanggaran',
        'Salary Change' => '/trn_personal_salary', 'New Hire' => '/new_employee', 'Employee Data' => self::EMPLOYEE];

    /**
     * Where the data of a letter comes from: name => kind of transaction, or the employee.
     * Every transaction of HRIS may be a source (the user, 05-12-2026: "disemua module"), by its title.
     */
    public static function sources(): array
    {
        $out = self::SOURCES;
        foreach (app(SchemaService::class)->transactions() as $type => $t) {
            $out[(string) $t['title']] = $type;
        }

        return $out + ['New Employee' => '/new_employee'];
    }

    /** @return array<string, string> the fields of one kind of transaction: the ones above, else the fields of its form */
    public static function special(?string $type): array
    {
        if ($type === null) {
            return [];
        }
        if (isset(self::SPECIAL[$type])) {
            return self::SPECIAL[$type];
        }
        $out = [];
        foreach ((app(SchemaService::class)->transaction($type)['fields'] ?? []) as $k => $f) {
            if (($f['type'] ?? '') !== 'items') {
                $out[$k] = ucfirst(str_replace('_', ' ', $k)).match ($f['type'] ?? '') { 'ref' => ' (name)', 'date' => ' (date)', 'money' => ' (amount)', default => '' };
            }
        }

        return $out;
    }

    /** a letter printed from the data of the employee (Surat Keterangan Kerja and the like), not from a transaction */
    public const EMPLOYEE = 'employee';

    /**
     * Every process: the ones above, then every other transaction of HRIS by its title and the Employee Data (the user,
     * 05-12-2026: letters in every module; one process holds as many formats as needed, e.g. SK Mutasi, SK Promosi, SK Demosi
     * under PCN). @return array<string, string> name => kind of transaction or EMPLOYEE
     */
    public static function processes(): array
    {
        $out = self::PROCESSES;
        foreach (self::sources() as $name => $type) {
            if (! in_array($type, $out, true)) {
                $out[$name] = $type;
            }
        }

        return $out;
    }

    /** field => what it is; the fields of every letter */
    public const COMMON = [
        'employee_no' => 'Employee No',
        'full_name' => 'Full name',
        'company' => 'Company',
        'organization' => 'Organization (department)',
        'job_title' => 'Job title',
        'job_level' => 'Job level',
        'employee_type' => 'Employee type',
        'location' => 'Physical location',
        'join_date' => 'Join date',
        'transaction_no' => 'Number of the transaction',
        'effective_date' => 'Effective date',
        'description' => 'Description of the transaction',
        'letter_date' => 'Date of printing',
        'printed_by' => 'Name of the user who prints',
    ];

    /** the fields of one kind of transaction */
    public const SPECIAL = [
        '/employee_movement' => [
            'pcn_type' => 'PCN type',
            'old_company' => 'Company before', 'new_company' => 'Company after',
            'old_organization' => 'Organization before', 'new_organization' => 'Organization after',
            'old_job_title' => 'Job title before', 'new_job_title' => 'Job title after',
            'old_job_level' => 'Job level before', 'new_job_level' => 'Job level after',
            'old_employee_type' => 'Employee type before', 'new_employee_type' => 'Employee type after',
            'old_location' => 'Location before', 'new_location' => 'Location after',
            'location_start_date' => 'Start date at the physical location',
            'contract_start' => 'Contract start', 'contract_end' => 'Contract end', 'contract_months' => 'Contract months',
            'acting_months' => 'Acting months', 'acting_end' => 'Acting end',
            // Remunerasi of an SK Mutasi (the user, 05-12-2026): the basic salary of the Salary Change saved with the PCN; empty without the right to open Salary Changes
            'old_salary' => 'Basic salary before (Salary Change of the PCN)', 'new_salary' => 'Basic salary after (Salary Change of the PCN)',
        ],
        '/employee_termination' => [
            'termination_reason' => 'Termination reason',
            'submission_date' => 'Date of the request',
            'last_working_date' => 'Last working date',
        ],
        '/trn_pelanggaran' => [
            'warning_level' => 'Warning level (SP)',
            'violation' => 'Violation',
            'warning_date' => 'Warning date',
            'valid_from' => 'Valid from',
            'valid_to' => 'Valid until',
        ],
        '/trn_personal_salary' => [
            'new_salary' => 'New basic salary',
        ],
        '/new_employee' => [
            'start_date' => 'Start date',
            'contract_start' => 'Contract start',
            'contract_end' => 'Contract end',
            'point_of_hire' => 'Point of hire',
        ],
        self::EMPLOYEE => [
            'birth_place' => 'Place of birth',
            'birth_date' => 'Date of birth',
            'resign_date' => 'Resign date (empty while working)',
            'years_of_service' => 'Years of service (e.g. 5 years 3 months)',
            'employment_status' => 'Employment status (Active / Inactive)',
        ],
    ];

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const PARTS = '#^word/(document|header\d*|footer\d*|footnotes|endnotes)\.xml$#';

    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MONTHS = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    /** @return array<string, string> the fields a template of this process may use */
    public static function fields(string $process): array
    {
        $type = self::processes()[$process] ?? null;

        return self::COMMON + self::special($type);
    }

    /** The list shown on the screen: every process with its fields. */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::processes() as $process => $type) {
            $out[] = ['process' => $process, 'printed_from' => $type, 'common' => self::COMMON, 'special' => self::special($type)];
        }

        return $out;
    }

    /** Checks an uploaded format. @return string[] the merge fields it uses */
    public function check(string $content, string $process): array
    {
        if ($content === '' || strlen($content) > self::MAX_BYTES) {
            throw new HrisStop(422, 'FILE', 'Choose a Word file (.docx) of at most 5 MB.');
        }
        $used = [];
        $this->each($content, function (DOMDocument $doc) use (&$used) {
            foreach ($this->paragraphs($doc) as $nodes) {
                preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', implode('', array_map(fn ($n) => $n->textContent, $nodes)), $m);
                array_push($used, ...$m[1]);
            }

            return false;
        });
        $used = array_values(array_unique($used));
        $unknown = array_diff($used, array_keys(self::fields($process)));
        if ($unknown) {
            throw new HrisStop(422, 'FIELDS', 'These merge fields are not known for '.$process.': {{'.implode('}}, {{', $unknown).'}}. See the list of merge fields.');
        }

        return $used;
    }

    /** @param array<string, string> $values @return string the filled .docx */
    public function fill(string $content, array $values): string
    {
        return $this->each($content, function (DOMDocument $doc) use ($values) {
            $changed = false;
            foreach ($this->paragraphs($doc) as $nodes) {
                $changed = $this->paragraph($nodes, $values) || $changed;
            }

            return $changed;
        });
    }

    /** dd Month yyyy, as Indonesian letters write a date */
    public static function date(?string $d): string
    {
        if ($d === null || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) {
            return '';
        }

        return (int) $m[3].' '.self::MONTHS[(int) $m[2] - 1].' '.$m[1];
    }

    public static function money(?string $v): string
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return '';
        }
        $parts = explode('.', number_format((float) $v, 2, '.', ''));

        return number_format((float) $parts[0], 0, ',', '.').($parts[1] !== '00' ? ','.$parts[1] : '');
    }

    /**
     * Opens the text parts of the Word file one by one; a part is written back when $work says it changed something.
     * @return string the new file
     */
    public function each(string $content, callable $work): string
    {
        self::guard($content);
        $in = tempnam(sys_get_temp_dir(), 'ltr');
        file_put_contents($in, $content);
        $zip = new ZipArchive();
        try {
            if ($zip->open($in) !== true || $zip->locateName('word/document.xml') === false) {
                throw new HrisStop(422, 'FILE', 'This is not a Word file (.docx). Save the format in Word as .docx and upload it again.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! preg_match(self::PARTS, $stat['name'])) {
                    continue;
                }
                if ($stat['size'] > 4 * self::MAX_BYTES) {
                    throw new HrisStop(422, 'FILE', 'This Word file is too large.');
                }
                $doc = new DOMDocument();
                $xml = $zip->getFromIndex($i);
                if ($xml === false || self::doctype($xml) || ! @$doc->loadXML($xml, LIBXML_NONET)) {
                    throw new HrisStop(422, 'FILE', 'This Word file is damaged.');
                }
                if ($work($doc)) {
                    $zip->addFromString($stat['name'], $doc->saveXML());
                }
            }
            $zip->close();

            return (string) file_get_contents($in);
        } finally {
            @unlink($in);
        }
    }

    /**
     * A Word file is a zip: before anything is unpacked, the file, the number of its parts and their unpacked size must be
     * small, so a "zip bomb" cannot use up the memory or the processor of the server (pen test 13-12-2026).
     */
    public static function guard(string $content): void
    {
        if ($content === '' || strlen($content) > 4 * self::MAX_BYTES) {
            throw new HrisStop(422, 'FILE', 'This Word file is too large.');
        }
        $in = tempnam(sys_get_temp_dir(), 'ltg');
        file_put_contents($in, $content);
        $zip = new ZipArchive();
        try {
            if ($zip->open($in) !== true) {
                throw new HrisStop(422, 'FILE', 'This is not a Word file (.docx). Save the format in Word as .docx and upload it again.');
            }
            $total = 0;
            if ($zip->numFiles > 1000) {
                throw new HrisStop(422, 'FILE', 'This Word file has too many parts.');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $size = (int) ($zip->statIndex($i)['size'] ?? 0);
                $total += $size;
                if ($size > 4 * self::MAX_BYTES || $total > 12 * self::MAX_BYTES) {
                    throw new HrisStop(422, 'FILE', 'This Word file is too large.');
                }
            }
            $zip->close();
        } finally {
            @unlink($in);
        }
    }

    /** a part of a Word file never has a DOCTYPE; one with it is refused (no entities) */
    public static function doctype(string $xml): bool
    {
        return stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false;
    }

    /** @return DOMElement[][] the text pieces of each paragraph, a paragraph in a text box apart from the one around it */
    private function paragraphs(DOMDocument $doc): array
    {
        $x = new DOMXPath($doc);
        $x->registerNamespace('w', self::W);
        $out = [];
        foreach ($x->query('//w:t') as $t) {
            $p = $t->parentNode;
            while ($p && ! ($p instanceof DOMElement && $p->namespaceURI === self::W && $p->localName === 'p')) {
                $p = $p->parentNode;
            }
            if (! $p) {
                continue;
            }
            $id = spl_object_id($p);
            $out[$id][] = $t;
        }

        return array_values($out);
    }

    /** Replaces the fields of one paragraph, the last first, so the places of the earlier ones stay right. */
    private function paragraph(array $nodes, array $values): bool
    {
        $texts = array_map(fn ($n) => $n->textContent, $nodes);
        $all = implode('', $texts);
        if (! str_contains($all, '{{') || ! preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $all, $m, PREG_OFFSET_CAPTURE)) {
            return false;
        }
        $starts = [];
        $at = 0;
        foreach ($texts as $i => $t) {
            $starts[$i] = $at;
            $at += strlen($t);
        }
        $nodeAt = function (int $offset) use ($starts): int {
            $found = 0;
            foreach ($starts as $i => $s) {
                if ($s <= $offset) {
                    $found = $i;
                }
            }

            return $found;
        };
        for ($k = count($m[0]) - 1; $k >= 0; $k--) {
            [$whole, $from] = $m[0][$k];
            $to = $from + strlen($whole);
            $value = (string) ($values[$m[1][$k][0]] ?? '');
            // the piece where the field starts gets the value; the other pieces lose their part of the field
            $a = $nodeAt($from);
            $b = $nodeAt($to - 1);
            $before = substr($texts[$a], 0, $from - $starts[$a]);
            $after = substr($texts[$b], $to - $starts[$b]);
            if ($a === $b) {
                $texts[$a] = $before.$value.$after;
            } else {
                $texts[$a] = $before.$value;
                for ($i = $a + 1; $i < $b; $i++) {
                    $texts[$i] = '';
                }
                $texts[$b] = $after;
            }
        }
        foreach ($nodes as $i => $n) {
            if ($n->textContent !== $texts[$i]) {
                $n->textContent = $texts[$i];
                $n->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            }
        }

        return true;
    }
}
