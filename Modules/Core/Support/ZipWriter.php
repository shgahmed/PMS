<?php

namespace Modules\Core\Support;

/** A zip file made in memory, or straight into a file for larger bundles (entries are stored, not compressed). */
class ZipWriter
{
    /** @var list<array{name: string, crc: int, size: int, offset: int}> */
    private array $entries = [];

    private string $body = '';

    private int $offset = 0;

    private int $time;

    private int $date;

    /** @var resource|null */
    private $sink = null;

    public function __construct(?\DateTimeInterface $at = null)
    {
        $at ??= new \DateTimeImmutable;
        $this->time = ((int) $at->format('G') << 11) | ((int) $at->format('i') << 5) | intdiv((int) $at->format('s'), 2);
        $this->date = (((max(1980, (int) $at->format('Y')) - 1980) << 9) | ((int) $at->format('n') << 5) | (int) $at->format('j'));
    }

    /** A zip written to disk as entries are added. Call finish() when done. */
    public static function toFile(string $path): self
    {
        $zip = new self;
        $zip->sink = fopen($path, 'wb');

        return $zip;
    }

    public function add(string $name, string $content): void
    {
        $crc = crc32($content);
        $size = strlen($content);

        $this->write($this->header($name, $crc, $size).$content);
    }

    public function addFile(string $name, string $path): void
    {
        if ($this->sink === null) {
            $this->add($name, (string) file_get_contents($path));

            return;
        }

        $this->write($this->header($name, (int) hexdec(hash_file('crc32b', $path)), (int) filesize($path)));
        $in = fopen($path, 'rb');
        stream_copy_to_stream($in, $this->sink);
        fclose($in);
    }

    public function bytes(): string
    {
        return $this->body.$this->directory();
    }

    public function finish(): void
    {
        $this->write($this->directory());
        fclose($this->sink);
        $this->sink = null;
    }

    private function header(string $name, int $crc, int $size): string
    {
        $this->entries[] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $this->offset];
        $this->offset += 30 + strlen($name) + $size;

        return pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $this->time, $this->date, $crc, $size, $size, strlen($name), 0).$name;
    }

    private function write(string $bytes): void
    {
        if ($this->sink === null) {
            $this->body .= $bytes;
        } else {
            fwrite($this->sink, $bytes);
        }
    }

    private function directory(): string
    {
        $central = '';
        foreach ($this->entries as $e) {
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $this->time, $this->date, $e['crc'], $e['size'], $e['size'], strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']).$e['name'];
        }

        return $central.pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->entries), count($this->entries), strlen($central), $this->offset, 0);
    }
}
