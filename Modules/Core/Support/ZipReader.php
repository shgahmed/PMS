<?php

namespace Modules\Core\Support;

use InvalidArgumentException;

/** Reads a zip archive without the zip extension. Supports stored and deflated entries. */
class ZipReader
{
    /** @return array<string, string> file name => contents */
    public static function files(string $path): array
    {
        $zip = (string) file_get_contents($path);
        if (! str_starts_with($zip, "PK\x03\x04")) {
            throw new InvalidArgumentException('The Excel file could not be opened.');
        }

        $eocd = strrpos($zip, "PK\x05\x06");
        if ($eocd === false) {
            throw new InvalidArgumentException('The Excel file could not be opened.');
        }

        $end = unpack('vdisk/vcd/ventries/vtotal/Vsize/Voffset/vcomment', substr($zip, $eocd + 4, 18));
        $out = [];
        $p = $end['offset'];

        for ($i = 0; $i < $end['total']; $i++) {
            $h = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voffset', substr($zip, $p, 46));
            if (($h['sig'] ?? 0) !== 0x02014b50) {
                throw new InvalidArgumentException('The Excel file could not be opened.');
            }
            $name = substr($zip, $p + 46, $h['nlen']);
            $local = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($zip, $h['offset'], 30));
            $data = substr($zip, $h['offset'] + 30 + $local['nlen'] + $local['elen'], $h['csize']);
            if ($h['method'] === 8) {
                $data = gzinflate($data);
                if ($data === false) {
                    throw new InvalidArgumentException('The Excel file could not be opened.');
                }
            } elseif ($h['method'] !== 0) {
                throw new InvalidArgumentException('The Excel file uses an unsupported compression.');
            }
            $out[$name] = $data;
            $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        }

        return $out;
    }
}
