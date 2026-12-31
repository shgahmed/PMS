<?php

namespace Modules\Rental\Support;

use Modules\Core\Support\CompanyPad;
use Modules\Rental\Models\Bill;

/** Rent bill and invoice list on the company letter pad. */
class BillPdf
{
    private const PAGE_W = 595;

    private const PAGE_H = 842;

    /** Status => [watermark text, PDF colour]. */
    private const WATERMARKS = [
        'draft' => ['DRAFT', '0.40 0.43 0.48'],
        'issued' => ['ISSUED', '0.11 0.31 0.75'],
        'partial' => ['PARTIALLY PAID', '0.80 0.47 0.02'],
        'paid' => ['PAID', '0.12 0.48 0.28'],
        'cancelled' => ['CANCELLED', '0.30 0.30 0.33'],
        'overdue' => ['OVERDUE', '0.80 0.11 0.11'],
    ];

    /** Helvetica-Bold advance widths (per 1000 em) for the watermark letters. */
    private const BOLD_WIDTHS = [
        ' ' => 278, 'A' => 722, 'C' => 722, 'D' => 722, 'E' => 667, 'F' => 611, 'I' => 278, 'L' => 611,
        'N' => 722, 'O' => 778, 'P' => 667, 'R' => 722, 'S' => 667, 'T' => 611, 'U' => 722, 'V' => 667, 'Y' => 667,
    ];

    public function __construct(private readonly CompanyPad $pad) {}

    private function status(Bill $bill): string
    {
        return $bill->isOverdue() ? 'overdue' : (string) $bill->status;
    }

    public function render(Bill $bill): string
    {
        $bill->loadMissing(['tenant', 'unit', 'building', 'items']);
        $status = $this->status($bill);

        $lines = [
            ['Bill', $bill->bill_no ?: 'Draft #'.$bill->id],
            ['Tenant', $bill->tenant?->name ?? ''],
            ['Building', $bill->building?->name ?? ''],
            ['Unit', $bill->unit?->unit_no ?? ''],
            ['Month', $bill->isAdvance() ? 'Advance · '.$bill->billing_month : (string) $bill->billing_month],
            ['Due date', $bill->due_date->toDateString()],
            ['Status', ucfirst(strtolower(self::WATERMARKS[$status][0] ?? $status))],
        ];

        $rows = [];
        foreach ($bill->items as $item) {
            $rows[] = [$this->plain($item->description), number_format((float) $item->amount, 2)];
        }

        $totals = [];
        if ((float) $bill->discount > 0) {
            $totals[] = ['Discount', number_format((float) $bill->discount, 2)];
        }
        $totals[] = ['Total', number_format((float) $bill->total, 2)];
        $totals[] = ['Paid', number_format((float) $bill->paid_amount, 2)];
        $totals[] = ['Balance', number_format((float) $bill->balance, 2)];

        return $this->document($bill->isAdvance() ? 'Advance bill' : 'Rent bill', $lines, $rows, $totals, $status);
    }

    /** @param iterable<int, Bill> $bills */
    public function renderList(iterable $bills, string $month): string
    {
        $rows = [];
        $statuses = [];
        foreach ($bills as $bill) {
            $status = $this->status($bill);
            $statuses[$status] = true;
            $rows[] = [
                $this->plain(($bill->bill_no ?: '#'.$bill->id).'  '.($bill->tenant?->name ?? ''), 50),
                $bill->billing_month.'   '.number_format((float) $bill->total, 2),
                $status,
            ];
        }
        if ($rows === []) {
            $rows[] = ['No invoices.', ''];
        }

        // One page-wide watermark only fits a list whose invoices all share a status.
        $shared = count($statuses) === 1 ? (string) array_key_first($statuses) : null;

        return $this->document('Invoices '.$month, [], $rows, [], $shared);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $meta
     * @param  list<array{0: string, 1: string, 2?: string}>  $rows
     * @param  list<array{0: string, 1: string}>  $totals
     */
    private function document(string $title, array $meta, array $rows, array $totals, ?string $watermark = null): string
    {
        if (! isset(self::WATERMARKS[$watermark ?? ''])) {
            $watermark = null;
        }
        $profile = $this->pad->profile();
        $logo = $this->logo($profile['logo_path']);
        $pages = [];
        $queue = [];
        foreach ($meta as $pair) {
            $queue[] = ['meta', $pair[0], $pair[1]];
        }
        if ($meta !== [] && $rows !== []) {
            $queue[] = ['gap', '', ''];
        }
        foreach ($rows as $pair) {
            $queue[] = isset($pair[2]) ? ['invoice', $pair[0], $pair[1], $pair[2]] : ['row', $pair[0], $pair[1]];
        }
        if ($totals !== []) {
            $queue[] = ['gap', '', ''];
            foreach ($totals as $pair) {
                $queue[] = ['total', $pair[0], $pair[1]];
            }
        }

        $index = 0;
        $pageNo = 1;
        do {
            [$content, $index] = $this->page($profile, $title, $queue, $index, $pageNo, $logo !== null, $watermark);
            $pages[] = $content;
            $pageNo++;
        } while ($index < count($queue));

        return $this->assemble($pages, $logo, $watermark !== null);
    }

    /**
     * @param  array{name: string, address: string, phone: string, email: string, tax_id: string, logo_path: string, logo_url: string}  $profile
     * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $queue
     * @return array{0: string, 1: int}
     */
    private function page(array $profile, string $title, array $queue, int $index, int $pageNo, bool $hasLogo, ?string $watermark): array
    {
        $content = "0.608 0.110 0.180 rg\n0 812 595 30 re f\n";
        $content .= "1 1 1 rg\nBT\n/F2 11 Tf\n40 822 Td\n(".$this->escape($this->plain($profile['name'], 70)).") Tj\nET\n";
        $content .= "0 0 0 rg\n";

        $textX = 40;
        if ($hasLogo) {
            $content .= "q\n78 0 0 56 40 742 cm\n/Im1 Do\nQ\n";
            $textX = 132;
        }

        $y = 786;
        $content .= $this->text($textX, $y, $profile['name'], 16, true);
        $y -= 16;
        $content .= $this->text($textX, $y, 'Address: '.($profile['address'] !== '' ? $profile['address'] : '-'), 9, false);
        $y -= 13;
        $contact = trim(($profile['phone'] !== '' ? 'Phone: '.$profile['phone'] : '').($profile['phone'] !== '' && $profile['email'] !== '' ? '   ' : '').($profile['email'] !== '' ? 'Email: '.$profile['email'] : ''));
        $content .= $this->text($textX, $y, $contact !== '' ? $contact : 'Contact: -', 9, false);
        if ($profile['tax_id'] !== '') {
            $y -= 13;
            $content .= $this->text($textX, $y, 'Tax ID: '.$profile['tax_id'], 9, false);
        }

        $content .= "0.608 0.110 0.180 RG\n1.4 w\n40 724 m 555 724 l S\n0 0 0 rg\n";
        $content .= $this->text(40, 704, $title, 13, true);

        $y = 682;
        while ($index < count($queue) && $y >= 64) {
            [$kind, $left, $right] = $queue[$index];
            if ($kind === 'gap') {
                $y -= 10;
                $index++;
                continue;
            }
            if ($kind === 'meta' || $kind === 'total') {
                $content .= $this->text(40, $y, $left.':', 10, $kind === 'total');
                $content .= $this->text(150, $y, $right, 10, $kind === 'total');
            } elseif ($kind === 'invoice') {
                $status = $queue[$index][3] ?? '';
                [$label, $color] = self::WATERMARKS[$status] ?? [strtoupper($status), '0 0 0'];
                $content .= $this->text(40, $y, $left, 10, false);
                $content .= "{$color} rg\n".$this->text(330, $y, $label, 9, true)."0 0 0 rg\n";
                $content .= $this->text(440, $y, $right, 10, false);
            } else {
                $content .= $this->text(40, $y, $left, 10, false);
                if ($right !== '') {
                    $content .= $this->text(400, $y, $right, 10, false);
                }
            }
            $y -= 15;
            $index++;
        }

        $footer = $profile['name'];
        if ($profile['phone'] !== '') {
            $footer .= '  |  '.$profile['phone'];
        }
        if ($profile['email'] !== '') {
            $footer .= '  |  '.$profile['email'];
        }
        $content .= "0.608 0.110 0.180 RG\n0.8 w\n40 42 m 555 42 l S\n0 0 0 rg\n";
        $content .= $this->text(40, 28, $footer, 8, false);
        $content .= $this->text(500, 28, 'Page '.$pageNo, 8, false);

        if ($watermark !== null) {
            $content .= $this->watermark($watermark);
        }

        return [$content, $index];
    }

    /** @param list<string> $pages @param array{width: int, height: int, data: string}|null $logo */
    private function assemble(array $pages, ?array $logo, bool $hasWatermark = false): string
    {
        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R >>';

        $pageIds = [];
        $nextId = 3;
        foreach ($pages as $_) {
            $pageIds[] = $nextId;
            $nextId += 2;
        }
        $fontRegular = $nextId++;
        $fontBold = $nextId++;
        $stateId = $hasWatermark ? $nextId++ : null;
        $imageId = $logo ? $nextId : null;

        $kids = implode(' ', array_map(fn ($id) => $id.' 0 R', $pageIds));
        $objects[] = '<< /Type /Pages /Kids ['.$kids.'] /Count '.count($pages).' >>';

        $xobject = $imageId ? ' /XObject << /Im1 '.$imageId.' 0 R >>' : '';
        $ext = $stateId ? ' /ExtGState << /GS1 '.$stateId.' 0 R >>' : '';
        foreach ($pages as $i => $content) {
            $pageId = $pageIds[$i];
            $contentId = $pageId + 1;
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::PAGE_W.' '.self::PAGE_H.'] /Contents '.$contentId.' 0 R /Resources << /Font << /F1 '.$fontRegular.' 0 R /F2 '.$fontBold.' 0 R >>'.$ext.$xobject.' >> >>';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n{$content}endstream";
        }

        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        if ($stateId) {
            $objects[] = '<< /Type /ExtGState /ca 0.22 /CA 0.22 >>';
        }
        if ($logo) {
            $objects[] = '<< /Type /XObject /Subtype /Image /Width '.$logo['width'].' /Height '.$logo['height'].' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($logo['data'])." >>\nstream\n".$logo['data']."\nendstream";
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= 'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xref}\n%%EOF";

        return $pdf;
    }

    /** @return array{width: int, height: int, data: string}|null */
    private function logo(string $path): ?array
    {
        if (! is_file($path) || ! function_exists('imagecreatefromjpeg')) {
            return null;
        }

        $image = @imagecreatefromjpeg($path);
        if ($image === false) {
            $raw = @file_get_contents($path);
            $info = @getimagesize($path);
            if ($raw === false || $info === false || ($info['mime'] ?? '') !== 'image/jpeg') {
                return null;
            }

            return ['width' => $info[0], 'height' => $info[1], 'data' => $raw];
        }

        $width = imagesx($image);
        $height = imagesy($image);
        ob_start();
        imagejpeg($image, null, 86);
        $data = (string) ob_get_clean();
        imagedestroy($image);
        if ($data === '') {
            return null;
        }

        return ['width' => $width, 'height' => $height, 'data' => $data];
    }

    /** Status text across the middle of the page at 45 degrees, shrunk to fit longer words. */
    private function watermark(string $status): string
    {
        [$label, $color] = self::WATERMARKS[$status];

        $em = array_sum(array_map(fn ($ch) => self::BOLD_WIDTHS[$ch] ?? 722, str_split($label))) / 1000;
        $size = (int) min(86, floor(560 / $em));
        $half = $em * $size / 2;
        $rise = $size * 0.36; // half the cap height
        $c = 0.7071;
        $x = round(self::PAGE_W / 2 - $half * $c + $rise * $c, 2);
        $y = round(380 - $half * $c - $rise * $c, 2);

        return "q\n/GS1 gs\n{$color} rg\nBT\n/F2 {$size} Tf\n0.7071 0.7071 -0.7071 0.7071 {$x} {$y} Tm\n({$label}) Tj\nET\nQ\n";
    }

    private function text(float $x, float $y, string $text, int $size, bool $bold): string
    {
        $font = $bold ? 'F2' : 'F1';
        $safe = $this->escape($this->plain($text, 92));

        return "BT\n/{$font} {$size} Tf\n{$x} {$y} Td\n({$safe}) Tj\nET\n";
    }

    private function plain(string $text, int $max = 92): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        $text = trim($text);

        return strlen($text) > $max ? substr($text, 0, $max - 1).'.' : $text;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
