<?php

namespace Modules\Core\Support;

/** A zip file made in memory (entries are stored, not compressed - enough for the small files of a spreadsheet). */
class ZipWriter
{
    /** @var list<array{name: string, crc: int, size: int, offset: int}> */
    private array $entries = [];

    private string $body = '';

    private int $time;

    private int $date;

    public function __construct(?\DateTimeInterface $at = null)
    {
        $at ??= new \DateTimeImmutable;
        $this->time = ((int) $at->format('G') << 11) | ((int) $at->format('i') << 5) | intdiv((int) $at->format('s'), 2);
        $this->date = (((max(1980, (int) $at->format('Y')) - 1980) << 9) | ((int) $at->format('n') << 5) | (int) $at->format('j'));
    }

    public function add(string $name, string $content): void
    {
        $crc = crc32($content);
        $size = strlen($content);

        $this->entries[] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => strlen($this->body)];
        $this->body .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $this->time, $this->date, $crc, $size, $size, strlen($name), 0).$name.$content;
    }

    public function bytes(): string
    {
        $central = '';
        foreach ($this->entries as $e) {
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $this->time, $this->date, $e['crc'], $e['size'], $e['size'], strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']).$e['name'];
        }

        return $this->body.$central.pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->entries), count($this->entries), strlen($central), strlen($this->body), 0);
    }
}