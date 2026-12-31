<?php

namespace Modules\Core\Support;

use Illuminate\Support\Carbon;

/**
 * Makes an .xlsx file (a real Excel workbook) from tables, with no outside library.
 * A sheet is: name, title, optional note, columns [{key, label, type}], rows, optional totals.
 * Column types: text | money | int | percent | date.
 */
class XlsxWriter
{
    // cell styles: index into cellXfs of styles.xml
    private const S_TITLE = 1;

    private const S_HEAD = 2;

    private const S_MONEY = 3;

    private const S_INT = 4;

    private const S_PERCENT = 5;

    private const S_DATE = 6;

    private const S_TOTAL_TEXT = 7;

    private const S_TOTAL_MONEY = 8;

    private const S_TOTAL_INT = 9;

    private const S_TOTAL_PERCENT = 10;

    private const S_NOTE = 11;

    /**
     * A plain workbook whose first row is the column names, ready to fill in Excel and import again.
     *
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    public function table(string $sheet, array $headers, array $rows): string
    {
        $columns = array_map(fn ($h) => ['key' => $h, 'label' => $h, 'type' => 'text'], $headers);
        $mapped = [];
        foreach ($rows as $row) {
            $mapped[] = array_combine($headers, array_pad(array_values($row), count($headers), ''));
        }

        return $this->build([[
            'name' => $sheet,
            'title' => '',
            'plain' => true,
            'columns' => $columns,
            'rows' => $mapped,
        ]]);
    }

    /**
     * @param  list<array{name: string, title: string, note?: ?string, plain?: bool, columns: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals?: ?array<string, mixed>}>  $sheets
     */
    public function build(array $sheets): string
    {
        $zip = new ZipWriter;
        $count = count($sheets);

        $types = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $workbook = '';
        $rels = '';
        $names = [];
        $parts = [];

        foreach ($sheets as $i => $sheet) {
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbook .= '<sheet name="'.$this->esc($this->sheetName($sheet['name'], $names)).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
            $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
            $parts['xl/worksheets/sheet'.$n.'.xml'] = $this->sheet($sheet);
        }
        $rels .= '<Relationship Id="rId'.($count + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $zip->add('[Content_Types].xml', $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'.$types.'</Types>');
        $zip->add('_rels/.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->add('xl/workbook.xml', $head.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$workbook.'</sheets></workbook>');
        $zip->add('xl/_rels/workbook.xml.rels', $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
        $zip->add('xl/styles.xml', $head.$this->styles());
        foreach ($parts as $path => $xml) {   // the package description first, the sheets after it (the order Excel itself writes)
            $zip->add($path, $xml);
        }

        return $zip->bytes();
    }

    private function styles(): string
    {
        $xf = fn (int $numFmt, int $font, int $fill, bool $align = false) => '<xf numFmtId="'.$numFmt.'" fontId="'.$font.'" fillId="'.$fill.'" borderId="0" xfId="0"'
            .($numFmt ? ' applyNumberFormat="1"' : '').($font ? ' applyFont="1"' : '').($fill ? ' applyFill="1"' : '').($align ? ' applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>' : '/>');

        // fonts: 0 normal, 1 bold, 2 bold big, 3 grey small | fills: 0 none, 1 gray125 (required), 2 light grey | numFmts: 164 money, 165 percent, 166 date
        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="3"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="0.0%"/><numFmt numFmtId="166" formatCode="yyyy\-mm\-dd"/></numFmts>'
            .'<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF666666"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE7E6E6"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="12">'
            .$xf(0, 0, 0)            // 0 normal
            .$xf(0, 2, 0)            // 1 title
            .$xf(0, 1, 2, true)      // 2 header
            .$xf(164, 0, 0)          // 3 money
            .$xf(1, 0, 0)            // 4 int (format "0")
            .$xf(165, 0, 0)          // 5 percent
            .$xf(166, 0, 0)          // 6 date
            .$xf(0, 1, 0)            // 7 total text
            .$xf(164, 1, 0)          // 8 total money
            .$xf(1, 1, 0)            // 9 total int
            .$xf(165, 1, 0)          // 10 total percent
            .$xf(0, 3, 0)            // 11 note
            .'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    /** @param array<string, mixed> $sheet */
    private function sheet(array $sheet): string
    {
        $cols = $sheet['columns'];
        $widths = array_map(fn ($c) => mb_strlen((string) $c['label']) + 2, $cols);
        $rowsXml = '';
        $r = 1;

        if (empty($sheet['plain'])) {
            $rowsXml .= '<row r="'.$r.'">'.$this->text('A', $r, (string) $sheet['title'], self::S_TITLE).'</row>';
            $r++;
            if (! empty($sheet['note'])) {
                $rowsXml .= '<row r="'.$r.'">'.$this->text('A', $r, (string) $sheet['note'], self::S_NOTE).'</row>';
                $r++;
            }
            $r++;   // a blank row
        }

        $headRow = $r;
        $cells = '';
        foreach ($cols as $i => $c) {
            $cells .= $this->text($this->letter($i), $r, (string) $c['label'], self::S_HEAD);
        }
        $rowsXml .= '<row r="'.$r.'">'.$cells.'</row>';
        $r++;

        foreach ($sheet['rows'] as $row) {
            $cells = '';
            foreach ($cols as $i => $c) {
                $value = $row[$c['key']] ?? null;
                $widths[$i] = max($widths[$i], mb_strlen((string) $value) + 2);
                $cells .= $this->cell($this->letter($i), $r, $c['type'], $value, false);
            }
            $rowsXml .= '<row r="'.$r.'">'.$cells.'</row>';
            $r++;
        }

        if (! empty($sheet['totals'])) {
            $cells = '';
            foreach ($cols as $i => $c) {
                $value = $sheet['totals'][$c['key']] ?? ($i === 0 ? __('reports.total') : null);
                $cells .= $this->cell($this->letter($i), $r, $i === 0 && ! isset($sheet['totals'][$c['key']]) ? 'text' : $c['type'], $value, true);
            }
            $rowsXml .= '<row r="'.$r.'">'.$cells.'</row>';
        }

        $colXml = '';
        foreach ($widths as $i => $w) {
            $colXml .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.min(50, max(10, $w)).'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="'.$headRow.'" topLeftCell="A'.($headRow + 1).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<cols>'.$colXml.'</cols><sheetData>'.$rowsXml.'</sheetData></worksheet>';
    }

    private function cell(string $col, int $row, string $type, mixed $value, bool $total): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        switch ($type) {
            case 'money':
            case 'decimal':
            case 'int':
            case 'percent':
                if (! is_numeric($value)) {
                    return $this->text($col, $row, (string) $value, $total ? self::S_TOTAL_TEXT : 0);
                }
                $style = ['decimal' => $total ? self::S_TOTAL_MONEY : self::S_MONEY, 'money' => $total ? self::S_TOTAL_MONEY : self::S_MONEY, 'int' => $total ? self::S_TOTAL_INT : self::S_INT, 'percent' => $total ? self::S_TOTAL_PERCENT : self::S_PERCENT][$type];
                $number = $type === 'percent' ? (float) $value / 100 : $value;

                return '<c r="'.$col.$row.'" s="'.$style.'"><v>'.$this->number($number).'</v></c>';

            case 'date':
                try {
                    $serial = Carbon::parse((string) $value)->startOfDay()->diffInDays(Carbon::create(1899, 12, 30)->startOfDay(), true);
                } catch (\Throwable) {
                    return $this->text($col, $row, (string) $value, 0);
                }

                return '<c r="'.$col.$row.'" s="'.self::S_DATE.'"><v>'.(int) $serial.'</v></c>';

            default:
                return $this->text($col, $row, (string) $value, $total ? self::S_TOTAL_TEXT : 0);
        }
    }

    private function text(string $col, int $row, string $text, int $style): string
    {
        return '<c r="'.$col.$row.'" t="inlineStr"'.($style ? ' s="'.$style.'"' : '').'><is><t xml:space="preserve">'.$this->esc($text).'</t></is></c>';
    }

    private function number(int|float|string $n): string
    {
        if (is_string($n)) {
            return rtrim(rtrim(number_format((float) $n, 6, '.', ''), '0'), '.') ?: '0';
        }

        return rtrim(rtrim(number_format($n, 8, '.', ''), '0'), '.') ?: '0';
    }

    private function esc(string $s): string
    {
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';

        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function letter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    /** @param list<string> $taken */
    private function sheetName(string $name, array &$taken): string
    {
        $base = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name) ?? '') ?: 'Sheet', 0, 28);
        $out = $base;
        for ($n = 2; in_array(mb_strtolower($out), $taken, true); $n++) {
            $out = $base.' '.$n;
        }
        $taken[] = mb_strtolower($out);

        return $out;
    }
}