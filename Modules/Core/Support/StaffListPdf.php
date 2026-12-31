<?php

namespace Modules\Core\Support;

/** Saved staff list on the Elegant Properties letter pad. */
class StaffListPdf
{
    private const PAGE_W = 842;

    private const PAGE_H = 595;

    public function __construct(private readonly CompanyPad $pad) {}

    /**
     * @param  list<array{code: string, name: string, department: string, designation: string, building: string, phone: string, nid: string, joined_on: string, status: string, salary: string}>  $rows
     * @param  list<string>  $filters
     */
    public function render(array $rows, array $filters, bool $showSalary): string
    {
        $profile = $this->pad->profile();
        $logo = $this->logo($profile['logo_path']);
        $pages = [];
        $index = 0;
        $pageNo = 1;
        $total = count($rows);

        do {
            [$content, $index] = $this->page($profile, $rows, $filters, $index, $pageNo, $total, $logo !== null, $showSalary);
            $pages[] = $content;
            $pageNo++;
        } while ($index < max(1, $total));

        return $this->assemble($pages, $logo);
    }

    /**
     * @param  array{name: string, address: string, phone: string, email: string, tax_id: string, logo_path: string, logo_url: string}  $profile
     * @param  list<array{code: string, name: string, department: string, designation: string, building: string, phone: string, nid: string, joined_on: string, status: string, salary: string}>  $rows
     * @param  list<string>  $filters
     * @return array{0: string, 1: int}
     */
    private function page(array $profile, array $rows, array $filters, int $index, int $pageNo, int $total, bool $hasLogo, bool $showSalary): array
    {
        $content = "0.608 0.110 0.180 rg\n0 565 842 30 re f\n";
        $content .= "1 1 1 rg\nBT\n/F2 11 Tf\n36 575 Td\n(".$this->escape($this->plain($profile['name'], 80)).") Tj\nET\n";
        $content .= "0 0 0 rg\n";

        $textX = 36;
        if ($hasLogo) {
            $content .= "q\n64 0 0 46 36 508 cm\n/Im1 Do\nQ\n";
            $textX = 112;
        }

        $y = 548;
        $content .= $this->text($textX, $y, $profile['name'], 15, true, 70);
        $y -= 14;
        $content .= $this->text($textX, $y, 'Address: '.($profile['address'] !== '' ? $profile['address'] : '-'), 8, false, 90);
        $y -= 12;
        $contact = trim(($profile['phone'] !== '' ? 'Phone: '.$profile['phone'] : '').($profile['phone'] !== '' && $profile['email'] !== '' ? '   ' : '').($profile['email'] !== '' ? 'Email: '.$profile['email'] : ''));
        $content .= $this->text($textX, $y, $contact !== '' ? $contact : 'Contact: -', 8, false, 90);
        if ($profile['tax_id'] !== '') {
            $y -= 12;
            $content .= $this->text($textX, $y, 'Tax ID: '.$profile['tax_id'], 8, false, 90);
        }

        $content .= "0.608 0.110 0.180 RG\n1.4 w\n36 496 m 806 496 l S\n0 0 0 rg\n";
        $content .= $this->text(36, 478, 'Saved staff', 12, true, 40);
        $content .= $this->text(620, 478, $total.' staff', 9, false, 20);

        $y = 460;
        if ($filters !== []) {
            $content .= $this->text(36, $y, implode('   |   ', $filters), 8, false, 130);
            $y -= 16;
        }

        $heads = $showSalary
            ? [[36, 'Staff ID'], [92, 'Name'], [188, 'Department'], [268, 'Designation'], [352, 'Building'], [448, 'Phone'], [516, 'NID'], [584, 'Joined'], [650, 'Status'], [730, 'Salary']]
            : [[36, 'Staff ID'], [100, 'Name'], [210, 'Department'], [300, 'Designation'], [400, 'Building'], [500, 'Phone'], [580, 'NID'], [660, 'Joined'], [740, 'Status']];
        $content .= "0.608 0.110 0.180 rg\n36 ".($y - 4).' 770 16 re f\n1 1 1 rg'."\n";
        foreach ($heads as [$x, $label]) {
            $content .= $this->text($x, $y, $label, 8, true, 18);
        }
        $content .= "0 0 0 rg\n";
        $y -= 18;

        if ($total === 0) {
            $content .= $this->text(36, $y, 'No staff matched this search.', 9, false, 40);
            $index = 1;
        }

        while ($index < $total && $y >= 52) {
            $row = $rows[$index];
            if ($showSalary) {
                $content .= $this->text(36, $y, $row['code'], 8, false, 9);
                $content .= $this->text(92, $y, $row['name'], 8, false, 15);
                $content .= $this->text(188, $y, $row['department'], 8, false, 12);
                $content .= $this->text(268, $y, $row['designation'], 8, false, 13);
                $content .= $this->text(352, $y, $row['building'], 8, false, 14);
                $content .= $this->text(448, $y, $row['phone'], 8, false, 11);
                $content .= $this->text(516, $y, $row['nid'], 8, false, 10);
                $content .= $this->text(584, $y, $row['joined_on'], 8, false, 10);
                $content .= $this->text(650, $y, $row['status'], 8, false, 10);
                $content .= $this->text(730, $y, $row['salary'], 8, false, 10);
            } else {
                $content .= $this->text(36, $y, $row['code'], 8, false, 10);
                $content .= $this->text(100, $y, $row['name'], 8, false, 16);
                $content .= $this->text(210, $y, $row['department'], 8, false, 14);
                $content .= $this->text(300, $y, $row['designation'], 8, false, 15);
                $content .= $this->text(400, $y, $row['building'], 8, false, 15);
                $content .= $this->text(500, $y, $row['phone'], 8, false, 12);
                $content .= $this->text(580, $y, $row['nid'], 8, false, 12);
                $content .= $this->text(660, $y, $row['joined_on'], 8, false, 10);
                $content .= $this->text(740, $y, $row['status'], 8, false, 10);
            }
            $y -= 14;
            $index++;
        }

        $footer = $profile['name'];
        if ($profile['phone'] !== '') {
            $footer .= '  |  '.$profile['phone'];
        }
        if ($profile['email'] !== '') {
            $footer .= '  |  '.$profile['email'];
        }
        $content .= "0.608 0.110 0.180 RG\n0.8 w\n36 32 m 806 32 l S\n0 0 0 rg\n";
        $content .= $this->text(36, 18, $footer, 8, false, 90);
        $content .= $this->text(760, 18, 'Page '.$pageNo, 8, false, 12);

        return [$content, $index];
    }

    /** @param list<string> $pages @param array{width: int, height: int, data: string}|null $logo */
    private function assemble(array $pages, ?array $logo): string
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
        $imageId = $logo ? $nextId : null;

        $kids = implode(' ', array_map(fn ($id) => $id.' 0 R', $pageIds));
        $objects[] = '<< /Type /Pages /Kids ['.$kids.'] /Count '.count($pages).' >>';

        $xobject = $imageId ? ' /XObject << /Im1 '.$imageId.' 0 R >>' : '';
        foreach ($pages as $i => $content) {
            $pageId = $pageIds[$i];
            $contentId = $pageId + 1;
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::PAGE_W.' '.self::PAGE_H.'] /Contents '.$contentId.' 0 R /Resources << /Font << /F1 '.$fontRegular.' 0 R /F2 '.$fontBold.' 0 R >>'.$xobject.' >> >>';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n{$content}endstream";
        }

        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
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

    private function text(float $x, float $y, string $text, int $size, bool $bold, int $max): string
    {
        $font = $bold ? 'F2' : 'F1';
        $safe = $this->escape($this->plain($text, $max));

        return "BT\n/{$font} {$size} Tf\n{$x} {$y} Td\n({$safe}) Tj\nET\n";
    }

    private function plain(string $text, int $max): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        $text = trim($text);

        return strlen($text) > $max ? substr($text, 0, max(1, $max - 1)).'.' : $text;
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
