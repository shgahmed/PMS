<?php

namespace Modules\Core\Support;

use InvalidArgumentException;

/** Reads the first sheet of an .xlsx workbook into the same shape as CsvReader. */
class XlsxReader
{
    /**
     * @param  array<string, string>  $aliases
     * @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>}
     */
    public static function read(string $path, array $aliases = [], int $maxRows = 2000): array
    {
        $files = ZipReader::files($path);
        $sheet = self::firstSheet($files);
        $strings = self::sharedStrings($files);

        if ($sheet === '') {
            throw new InvalidArgumentException('The Excel file has no sheet.');
        }

        $xml = @simplexml_load_string($sheet);
        if ($xml === false) {
            throw new InvalidArgumentException('The Excel sheet could not be read.');
        }

        $grid = [];
        foreach ($xml->sheetData->row as $row) {
            $line = (int) ($row['r'] ?: 0);
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                if (! preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) {
                    continue;
                }
                $grid[$line][self::columnIndex($m[1])] = self::cellValue($cell, $strings);
            }
        }

        ksort($grid);
        $headers = null;
        $rows = [];
        foreach ($grid as $line => $cells) {
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if ($headers === null) {
                $headers = [];
                $width = $cells === [] ? 0 : max(array_keys($cells)) + 1;
                for ($i = 0; $i < $width; $i++) {
                    $name = strtolower(trim((string) ($cells[$i] ?? '')));
                    $name = str_replace([' ', '-'], '_', $name);
                    $headers[] = $aliases[$name] ?? $name;
                }
                $headers = array_values(array_filter($headers, fn ($h) => $h !== ''));
                continue;
            }
            if (count($rows) >= $maxRows) {
                throw new InvalidArgumentException("The file has more than {$maxRows} rows.");
            }
            $values = [];
            foreach ($headers as $i => $header) {
                $values[$header] = trim((string) ($cells[$i] ?? ''));
            }
            $rows[] = ['line' => $line, 'values' => $values];
        }

        if ($headers === null) {
            throw new InvalidArgumentException('The file has no header row.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /** @param  array<string, string>  $files */
    private static function firstSheet(array $files): string
    {
        $workbook = $files['xl/workbook.xml'] ?? false;
        $rels = $files['xl/_rels/workbook.xml.rels'] ?? false;
        if ($workbook !== false && $rels !== false) {
            $book = @simplexml_load_string($workbook);
            $relXml = @simplexml_load_string($rels);
            $rid = $book ? (string) ($book->sheets->sheet[0]['id'] ?? '') : '';
            if ($rid === '' && $book) {
                $rid = (string) ($book->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '');
            }
            if ($relXml && $rid !== '') {
                foreach ($relXml->Relationship as $rel) {
                    if ((string) $rel['Id'] === $rid) {
                        $target = (string) $rel['Target'];
                        $target = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                        return $files[$target] ?? '';
                    }
                }
            }
        }

        return $files['xl/worksheets/sheet1.xml'] ?? '';
    }

    /**
     * @param  array<string, string>  $files
     * @return list<string>
     */
    private static function sharedStrings(array $files): array
    {
        $xml = $files['xl/sharedStrings.xml'] ?? false;
        if ($xml === false) {
            return [];
        }
        $doc = @simplexml_load_string($xml);
        if ($doc === false) {
            return [];
        }
        $out = [];
        foreach ($doc->si as $si) {
            $text = '';
            if (isset($si->t)) {
                $text .= (string) $si->t;
            }
            foreach ($si->r as $run) {
                $text .= (string) $run->t;
            }
            $out[] = $text;
        }

        return $out;
    }

    /** @param  list<string>  $strings */
    private static function cellValue(\SimpleXMLElement $cell, array $strings): string
    {
        $type = (string) $cell['t'];
        if ($type === 's') {
            return $strings[(int) $cell->v] ?? '';
        }
        if ($type === 'inlineStr') {
            return (string) ($cell->is->t ?? '');
        }
        if ($type === 'b') {
            return ((string) $cell->v) === '1' ? '1' : '0';
        }

        return trim((string) ($cell->v ?? ''));
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }
}
