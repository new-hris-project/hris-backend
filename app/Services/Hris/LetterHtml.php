<?php

namespace App\Services\Hris;

use App\Http\Controllers\Hris\HrisStop;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * A Word letter format shown on the screen as the letter itself (the user, 05-12-2026): the page size and margins, the fonts,
 * sizes, indents, spacing, tab stops, tables and alignment of the format and of its styles, with its merge fields in their
 * places. Only for looking at it: the format stays the Word file. Text is always escaped; nothing of the file is shown as HTML
 * of its own. Measures are in points (a twip is 1/20 point). The screen places the tabs at the tab stops (data-t, data-h).
 */
class LetterHtml
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /** a merge field in the text, as LetterMerge::fill writes it with marks(): kept whole in one piece of text */
    public const OPEN = "\u{E000}";

    public const CLOSE = "\u{E001}";

    /** a filled value in the preview */
    public const VALUE = "\u{E002}";

    public const END = "\u{E003}";

    private DOMXPath $x;

    /** @var array<string, array{type: string, base: ?string, p: array, r: array, tbl: ?DOMElement}> */
    private array $styles = [];

    private array $defP = [];

    private array $defR = [];

    private ?string $normal = null;

    private array $theme = ['minor' => 'Calibri', 'major' => 'Calibri Light'];

    /** the paragraph properties of the style of the table the text is in */
    private array $tableP = [];

    /** @param string[] $names @return array<string, string> name => the mark of the field, for LetterMerge::fill */
    public static function marks(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $out[$n] = self::OPEN.$n.self::CLOSE;
        }

        return $out;
    }

    /** @param array<string, string> $values @return array<string, string> the values with the marks of a filled value */
    public static function marked(array $values): array
    {
        return array_map(fn ($v) => self::VALUE.$v.self::END, $values);
    }

    /**
     * @param  array<string, string>  $labels  field => what it is, shown on a field
     * @return string the letter as HTML: <div class="lt-doc" data-page="width,height,top,right,bottom,left,tab"> (points) with
     *                its paragraphs and tables; a field is <span class="lt-f" data-f="name">, a blank of the format
     *                <span class="lt-b" data-b="n">, a filled value <mark class="lt-v">, a tab <span class="lt-tab">
     */
    public function render(string $docx, array $labels = []): string
    {
        LetterMerge::guard($docx);
        $in = tempnam(sys_get_temp_dir(), 'lth');
        file_put_contents($in, $docx);
        $zip = new ZipArchive();
        try {
            if ($zip->open($in) !== true || ($xml = $zip->getFromName('word/document.xml')) === false) {
                throw new HrisStop(422, 'FILE', 'This is not a Word file (.docx).');
            }
            $styles = $zip->getFromName('word/styles.xml') ?: '';
            $settings = $zip->getFromName('word/settings.xml') ?: '';
            $theme = $zip->getFromName('word/theme/theme1.xml') ?: '';
            $zip->close();
        } finally {
            @unlink($in);
        }
        $doc = $this->load($xml) ?? throw new HrisStop(422, 'FILE', 'This Word file is damaged.');
        $this->x = new DOMXPath($doc);
        $this->x->registerNamespace('w', self::W);
        $this->readTheme($theme);
        $this->readStyles($styles);
        $tab = 36.0;
        if ($settings !== '' && ($s = $this->load($settings))) {
            $sx = new DOMXPath($s);
            $sx->registerNamespace('w', self::W);
            $v = $sx->query('//w:defaultTabStop')->item(0)?->getAttributeNS(self::W, 'val');
            $tab = $v ? max(1, (int) $v / 20) : $tab;
        }
        $body = $this->x->query('/w:document/w:body')->item(0);
        // the page of the last section: Letter or A4 and its margins (A4 with 2.54 cm when the format says nothing)
        $sz = $this->x->query('/w:document/w:body/w:sectPr/w:pgSz')->item(0);
        $mar = $this->x->query('/w:document/w:body/w:sectPr/w:pgMar')->item(0);
        $tw = fn (?DOMElement $e, string $a, int $d) => $e && $e->getAttributeNS(self::W, $a) !== '' ? (int) $e->getAttributeNS(self::W, $a) / 20 : $d / 20;
        $page = [$tw($sz, 'w', 11906), $tw($sz, 'h', 16838), $tw($mar, 'top', 1440), $tw($mar, 'right', 1440), $tw($mar, 'bottom', 1440), $tw($mar, 'left', 1440), $tab];
        $html = $body ? $this->blocks($body) : '';

        return '<div class="lt-doc" data-page="'.implode(',', array_map(fn ($n) => round($n, 2), $page)).'">'.$this->tokens($html, $labels).'</div>';
    }

    private function load(string $xml): ?DOMDocument
    {
        $d = new DOMDocument();

        return ! LetterMerge::doctype($xml) && @$d->loadXML($xml, LIBXML_NONET) ? $d : null;
    }

    private function readTheme(string $xml): void
    {
        if ($xml === '' || ! ($d = $this->load($xml))) {
            return;
        }
        $tx = new DOMXPath($d);
        $tx->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        foreach (['minor' => 'minorFont', 'major' => 'majorFont'] as $k => $tag) {
            $f = $tx->query('//a:'.$tag.'/a:latin')->item(0)?->getAttribute('typeface');
            if ($f) {
                $this->theme[$k] = $f;
            }
        }
    }

    private function readStyles(string $xml): void
    {
        if ($xml === '' || ! ($d = $this->load($xml))) {
            return;
        }
        $sx = new DOMXPath($d);
        $sx->registerNamespace('w', self::W);
        $this->defP = $this->pProps($sx->query('//w:docDefaults/w:pPrDefault/w:pPr')->item(0), $sx);
        $this->defR = $this->rProps($sx->query('//w:docDefaults/w:rPrDefault/w:rPr')->item(0), $sx);
        foreach ($sx->query('//w:style') as $s) {
            $id = $s->getAttributeNS(self::W, 'styleId');
            $type = $s->getAttributeNS(self::W, 'type');
            if ($type === 'paragraph' && in_array($s->getAttributeNS(self::W, 'default'), ['1', 'true'], true)) {
                $this->normal = $id;
            }
            $this->styles[$id] = ['type' => $type, 'base' => $sx->query('./w:basedOn', $s)->item(0)?->getAttributeNS(self::W, 'val') ?: null,
                'p' => $this->pProps($sx->query('./w:pPr', $s)->item(0), $sx), 'r' => $this->rProps($sx->query('./w:rPr', $s)->item(0), $sx),
                'tbl' => $sx->query('./w:tblPr', $s)->item(0)];
        }
    }

    /** a style with the styles it is based on: [what => properties] from the base to the style */
    private function chain(?string $id, string $what): array
    {
        $out = [];
        for ($i = 0; $id !== null && isset($this->styles[$id]) && $i < 20; $i++) {
            array_unshift($out, $this->styles[$id][$what]);
            $id = $this->styles[$id]['base'];
        }

        return $out;
    }

    private function merge(array ...$all): array
    {
        $out = [];
        foreach ($all as $p) {
            foreach ($p as $k => $v) {
                if ($k === 'tabs') {
                    foreach ($v as $pos => $kind) {
                        if ($kind === 'clear') {
                            unset($out['tabs'][$pos]);
                        } else {
                            $out['tabs'][$pos] = $kind;
                        }
                    }
                } else {
                    $out[$k] = $v;
                }
            }
        }

        return $out;
    }

    private function val(?DOMElement $e, string $a): ?string
    {
        if (! $e || ! $e->hasAttributeNS(self::W, $a)) {
            return null;
        }

        return $e->getAttributeNS(self::W, $a);
    }

    private function pProps(?DOMElement $p, ?DOMXPath $x = null): array
    {
        if (! $p) {
            return [];
        }
        $x ??= $this->x;
        $out = [];
        $ind = $x->query('./w:ind', $p)->item(0);
        foreach (['left' => ['left', 'start'], 'right' => ['right', 'end'], 'hanging' => ['hanging'], 'firstLine' => ['firstLine']] as $k => $as) {
            foreach ($as as $a) {
                if (($v = $this->val($ind, $a)) !== null) {
                    $out[$k] = (int) $v / 20;
                    break;
                }
            }
        }
        if (isset($out['hanging'])) {
            $out['firstLine'] = 0;
        } elseif (isset($out['firstLine'])) {
            $out['hanging'] = 0;
        }
        $sp = $x->query('./w:spacing', $p)->item(0);
        foreach (['before', 'after', 'line'] as $a) {
            if (($v = $this->val($sp, $a)) !== null) {
                $out[$a] = (int) $v;
            }
        }
        if (($v = $this->val($sp, 'lineRule')) !== null) {
            $out['lineRule'] = $v;
        }
        if (($v = $this->val($x->query('./w:jc', $p)->item(0), 'val')) !== null) {
            $out['jc'] = $v;
        }
        foreach ($x->query('./w:tabs/w:tab', $p) as $t) {
            $out['tabs'][(string) ((int) $this->val($t, 'pos') / 20)] = $this->val($t, 'val') ?? 'left';
        }
        if (($v = $this->val($x->query('./w:pStyle', $p)->item(0), 'val')) !== null) {
            $out['style'] = $v;
        }

        return $out;
    }

    private function rProps(?DOMElement $r, ?DOMXPath $x = null): array
    {
        if (! $r) {
            return [];
        }
        $x ??= $this->x;
        $out = [];
        if (($v = $this->val($x->query('./w:sz', $r)->item(0), 'val')) !== null) {
            $out['sz'] = (int) $v / 2;
        }
        foreach (['b', 'i', 'u', 'caps'] as $t) {
            $e = $x->query('./w:'.$t, $r)->item(0);
            if ($e instanceof DOMElement) {
                $out[$t] = ! in_array($this->val($e, 'val'), ['0', 'false', 'none'], true);
            }
        }
        $f = $x->query('./w:rFonts', $r)->item(0);
        if ($f instanceof DOMElement) {
            $font = $this->val($f, 'ascii') ?? $this->val($f, 'hAnsi');
            $theme = $this->val($f, 'asciiTheme') ?? $this->val($f, 'hAnsiTheme');
            if ($font !== null) {
                $out['font'] = $font;
            } elseif ($theme !== null) {
                $out['font'] = str_starts_with($theme, 'major') ? $this->theme['major'] : $this->theme['minor'];
            }
        }
        if (($v = $this->val($x->query('./w:rStyle', $r)->item(0), 'val')) !== null) {
            $out['style'] = $v;
        }

        return $out;
    }

    private function blocks(DOMElement $parent): string
    {
        $out = '';
        foreach ($parent->childNodes as $n) {
            if (! $n instanceof DOMElement || $n->namespaceURI !== self::W) {
                continue;
            }
            if ($n->localName === 'p') {
                $out .= $this->paragraph($n);
            } elseif ($n->localName === 'tbl') {
                $out .= $this->table($n);
            } elseif ($n->localName === 'sdt') {
                foreach ($this->x->query('./w:sdtContent', $n) as $c) {
                    $out .= $this->blocks($c);
                }
            }
        }

        return $out;
    }

    private function font(array $r): string
    {
        $s = [];
        if (isset($r['font'])) {
            $s[] = 'font-family:'.$this->css($r['font']);
        }
        if (isset($r['sz'])) {
            $s[] = 'font-size:'.$r['sz'].'pt';
        }

        return implode(';', $s);
    }

    private function css(string $font): string
    {
        $f = preg_replace('/[^\pL\pN \-]/u', '', $font);
        $generic = preg_match('/times|roman|serif|georgia|cambria|garamond|book/i', $f) && ! preg_match('/sans/i', $f) ? 'serif' : 'sans-serif';

        return "'".$f."',".$generic;
    }

    private function paragraph(DOMElement $p): string
    {
        $own = $this->x->query('./w:pPr', $p)->item(0);
        $direct = $this->pProps($own);
        $style = $direct['style'] ?? $this->normal;
        $pp = $this->merge($this->defP, $this->tableP, ...$this->chain($style, 'p'), ...[$direct]);
        $baseR = $this->merge($this->defR, ...$this->chain($style, 'r'));
        $mark = $this->merge($baseR, $this->rProps($own ? $this->x->query('./w:rPr', $own)->item(0) : null));

        $css = [];
        $jc = $pp['jc'] ?? 'left';
        $css[] = 'text-align:'.match ($jc) { 'center' => 'center', 'right', 'end' => 'right', 'both', 'distribute' => 'justify', default => 'left' };
        $left = $pp['left'] ?? 0;
        $hang = ($pp['hanging'] ?? 0) - ($pp['firstLine'] ?? 0);
        if ($left) {
            $css[] = 'margin-left:'.$left.'pt';
        }
        if ($pp['right'] ?? 0) {
            $css[] = 'margin-right:'.$pp['right'].'pt';
        }
        if ($hang) {
            $css[] = 'text-indent:'.(-$hang).'pt';
        }
        $css[] = 'margin-top:'.(($pp['before'] ?? 0) / 20).'pt';
        $css[] = 'margin-bottom:'.(($pp['after'] ?? 0) / 20).'pt';
        $line = $pp['line'] ?? 240;
        $css[] = 'line-height:'.(($pp['lineRule'] ?? 'auto') === 'auto' ? round($line / 240 * 1.15, 3) : round($line / 20, 2).'pt');
        if ($f = $this->font($mark)) {
            $css[] = $f;
        }
        // the tab stops, and the left indent as a stop of a hanging first line, as Word does
        $stops = array_keys(array_filter($pp['tabs'] ?? [], fn ($k) => $k !== 'clear' && $k !== 'bar'));
        if ($hang > 0 && $left > 0) {
            $stops[] = $left;
        }
        $stops = array_values(array_unique(array_map('floatval', $stops)));
        sort($stops);
        $inner = '';
        foreach ($this->x->query('./w:r|./w:hyperlink/w:r|./w:ins/w:r|./w:smartTag/w:r|./w:sdt/w:sdtContent/w:r|./w:fldSimple/w:r', $p) as $r) {
            $inner .= $this->run($r, $baseR);
        }

        return '<p style="'.implode(';', $css).'"'.($stops ? ' data-t="'.implode(',', $stops).'"' : '').'>'.($inner === '' ? '&nbsp;' : $inner).'</p>';
    }

    private function run(DOMElement $r, array $baseR): string
    {
        $text = '';
        foreach ($r->childNodes as $c) {
            if (! $c instanceof DOMElement) {
                continue;
            }
            $text .= match ($c->localName) {
                't' => htmlspecialchars($c->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                'tab' => '<span class="lt-tab"></span>',
                'br', 'cr' => '<br>',
                default => '',
            };
        }
        if ($text === '') {
            return '';
        }
        $direct = $this->rProps($this->x->query('./w:rPr', $r)->item(0));
        $rp = $this->merge($baseR, ...$this->chain($direct['style'] ?? null, 'r'), ...[$direct]);
        if ($rp['b'] ?? false) {
            $text = '<b>'.$text.'</b>';
        }
        if ($rp['i'] ?? false) {
            $text = '<i>'.$text.'</i>';
        }
        if ($rp['u'] ?? false) {
            $text = '<u>'.$text.'</u>';
        }
        $css = $this->font($rp).(($rp['caps'] ?? false) ? ';text-transform:uppercase' : '');

        return $css !== '' ? '<span style="'.$css.'">'.$text.'</span>' : $text;
    }

    private function table(DOMElement $tbl): string
    {
        $pr = $this->x->query('./w:tblPr', $tbl)->item(0);
        $style = $pr ? $this->val($this->x->query('./w:tblStyle', $pr)->item(0), 'val') : null;
        // borders: of the table, else of its style
        $borders = $pr ? $this->x->query('./w:tblBorders/*', $pr) : null;
        if ((! $borders || ! $borders->length) && $style) {
            foreach (array_reverse(array_keys($this->chainIds($style))) as $id) {
                $t = $this->styles[$id]['tbl'] ?? null;
                if ($t) {
                    $bx = new DOMXPath($t->ownerDocument);
                    $bx->registerNamespace('w', self::W);
                    $borders = $bx->query('./w:tblBorders/*', $t);
                    if ($borders->length) {
                        break;
                    }
                }
            }
        }
        $lined = false;
        foreach ($borders ?? [] as $b) {
            if (in_array($b->localName, ['top', 'insideH', 'insideV', 'left'], true) && ! in_array($b->getAttributeNS(self::W, 'val'), ['none', 'nil', ''], true)) {
                $lined = true;
            }
        }
        $css = [];
        $ind = $pr ? $this->x->query('./w:tblInd', $pr)->item(0) : null;
        if ($ind && $this->val($ind, 'type') !== 'pct' && (int) $this->val($ind, 'w')) {
            $css[] = 'margin-left:'.((int) $this->val($ind, 'w') / 20).'pt';
        }
        $w = $pr ? $this->x->query('./w:tblW', $pr)->item(0) : null;
        if ($w && $this->val($w, 'type') === 'dxa' && (int) $this->val($w, 'w')) {
            $css[] = 'width:'.((int) $this->val($w, 'w') / 20).'pt';
        }
        $keep = $this->tableP;
        $this->tableP = $this->merge($this->tableP, ...$this->chain($style, 'p'));
        $out = '<table class="lt-t'.($lined ? ' lt-tb' : '').'"'.($css ? ' style="'.implode(';', $css).'"' : '').'>';
        foreach ($this->x->query('./w:tr', $tbl) as $tr) {
            $out .= '<tr>';
            foreach ($this->x->query('./w:tc', $tr) as $tc) {
                $span = (int) $this->x->query('./w:tcPr/w:gridSpan', $tc)->item(0)?->getAttributeNS(self::W, 'val');
                $cw = $this->x->query('./w:tcPr/w:tcW', $tc)->item(0);
                $width = $cw && $this->val($cw, 'type') === 'dxa' && (int) $this->val($cw, 'w') ? ' style="width:'.((int) $this->val($cw, 'w') / 20).'pt"' : '';
                $out .= '<td'.($span > 1 ? ' colspan="'.$span.'"' : '').$width.'>'.$this->blocks($tc).'</td>';
            }
            $out .= '</tr>';
        }
        $this->tableP = $keep;

        return $out.'</table>';
    }

    /** @return array<string, true> a style and those it is based on */
    private function chainIds(string $id): array
    {
        $out = [];
        for ($i = 0; isset($this->styles[$id]) && $i < 20; $i++) {
            $out[$id] = true;
            $id = $this->styles[$id]['base'] ?? '';
        }

        return $out;
    }

    /** the marks of LetterMerge::fill into elements, and the merge fields typed in the format into chips */
    private function tokens(string $html, array $labels): string
    {
        $chip = function (string $name) use ($labels) {
            if (preg_match('/^blank_(\d+)$/', $name, $m)) {
                return '<span class="lt-b" data-b="'.$m[1].'"></span>';
            }

            return '<span class="lt-f" data-f="'.htmlspecialchars($name, ENT_QUOTES).'" title="'.htmlspecialchars($labels[$name] ?? $name, ENT_QUOTES).'">'.htmlspecialchars($labels[$name] ?? $name, ENT_QUOTES).'</span>';
        };
        $html = preg_replace_callback('/'.self::OPEN.'([A-Za-z0-9_]+)'.self::CLOSE.'/u', fn ($m) => $chip($m[1]), $html);
        $html = preg_replace_callback('/'.self::VALUE.'(.*?)'.self::END.'/us', fn ($m) => '<mark class="lt-v">'.($m[1] === '' ? '&nbsp;' : $m[1]).'</mark>', $html);

        // a field typed in the format that the process does not know stays as it is written
        return str_replace([self::OPEN, self::CLOSE, self::VALUE, self::END], '', $html);
    }
}
