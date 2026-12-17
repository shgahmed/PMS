<?php

namespace Modules\Core\Support;

use InvalidArgumentException;

/**
 * Reads a spreadsheet that was saved as CSV (Excel: File > Save As > "CSV UTF-8").
 * Copes with a BOM, old Windows encodings and comma / semicolon / tab separators.
 */
class CsvReader
{
    /**
     * @param  array<string, string>  $aliases  other names people use for a column => our column name
     * @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>}
     */
    public static function read(string $path, array $aliases = [], int $maxRows = 2000): array
    {
        $raw = (string) file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        if (! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');   // an old Excel "CSV" file
        }

        $first = strtok($raw, "\n") ?: '';
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $raw);
        rewind($stream);

        $headers = null;
        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;   // blank line
            }
            if ($headers === null) {
                $headers = array_map(fn ($h) => self::header((string) $h, $aliases), $cells);

                continue;
            }
            if (count($rows) >= $maxRows) {
                throw new InvalidArgumentException('Too many rows. Import at most '.$maxRows.' rows at a time.');
            }
            $values = [];
            foreach ($headers as $i => $h) {
                if ($h !== '') {
                    $values[$h] = trim((string) ($cells[$i] ?? ''));
                }
            }
            $rows[] = ['line' => $line, 'values' => $values];
        }
        fclose($stream);

        return ['headers' => array_values(array_filter($headers ?? [])), 'rows' => $rows];
    }

    /** "Unit No." -> unit_no, then the alias table. @param  array<string, string>  $aliases */
    public static function header(string $h, array $aliases = []): string
    {
        $h = strtolower(trim($h));
        $h = preg_replace('/[^a-z0-9]+/', '_', $h);
        $h = trim((string) $h, '_');

        return $aliases[$h] ?? $h;
    }
}