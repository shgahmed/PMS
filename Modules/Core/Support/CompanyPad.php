<?php

namespace Modules\Core\Support;

use App\Models\User;
use Modules\Core\Models\Organization;

/** Company letterhead used on generated PDFs and print pads. */
class CompanyPad
{
    /** @return array{name: string, address: string, phone: string, email: string, tax_id: string, logo_path: string, logo_url: string} */
    public function profile(): array
    {
        $org = Organization::current();
        $name = trim((string) $org->name);
        if ($name === '' || in_array(strtoupper($name), ['CPMS', 'PMS'], true)) {
            $name = 'Elegant Properties';
        }

        $email = trim((string) $org->email);
        if ($email === '') {
            $email = (string) (User::query()->where('is_active', true)->orderBy('id')->value('email') ?? '');
        }

        return [
            'name' => $name,
            'address' => trim((string) $org->address),
            'phone' => trim((string) $org->phone),
            'email' => $email,
            'tax_id' => trim((string) $org->tax_id),
            'logo_path' => $this->logoPath($org->logo),
            'logo_url' => '/images/logo-ep.jpg',
        ];
    }

    private function logoPath(?string $stored): string
    {
        if (is_string($stored) && $stored !== '') {
            $candidates = [
                $stored,
                public_path($stored),
                storage_path('app/public/'.$stored),
                storage_path('app/'.$stored),
            ];
            foreach ($candidates as $path) {
                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return public_path('images/logo-ep.jpg');
    }
}
