<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Expense;
use Modules\Core\Models\Vendor;
use Modules\Core\Models\VendorBill;
use Modules\Core\Support\Money;

class VendorBillService
{
    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $user): VendorBill
    {
        $vendor = Vendor::find((int) $data['vendor_id']);
        if (! $vendor || ! $vendor->is_active) {
            throw ValidationException::withMessages(['vendor_id' => 'Choose an active vendor.']);
        }

        return VendorBill::create($this->fields($data) + ['vendor_id' => $vendor->id, 'status' => 'open', 'created_by' => $user->id]);
    }

    /**
     * Once something is paid (or waits for approval) against the bill, its vendor and building are fixed
     * and the amount cannot fall below what was already promised.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(VendorBill $bill, array $data): VendorBill
    {
        return DB::transaction(function () use ($bill, $data) {
            $bill = VendorBill::lockForUpdate()->findOrFail($bill->id);
            $this->requireOpen($bill);

            $promised = Money::cents($bill->amount) - $bill->remainingCents();
            if ($promised > 0) {
                if ((int) $data['vendor_id'] !== $bill->vendor_id || (int) ($data['building_id'] ?? 0) !== (int) $bill->building_id) {
                    throw ValidationException::withMessages(['vendor_id' => 'Payments were already made against this bill, so its vendor and building cannot change.']);
                }
                if (Money::cents($data['amount']) < $promised) {
                    throw ValidationException::withMessages(['amount' => 'The amount cannot be less than what is already paid or waiting for approval ('.Money::fmt($promised).').']);
                }
            } else {
                $vendor = Vendor::find((int) $data['vendor_id']);
                if (! $vendor || (! $vendor->is_active && $vendor->id !== $bill->vendor_id)) {
                    throw ValidationException::withMessages(['vendor_id' => 'Choose an active vendor.']);
                }
                $bill->vendor_id = $vendor->id;
            }

            $bill->update($this->fields($data));

            return $bill->refresh();
        });
    }

    /** A bill with payments (even pending ones) must be left alone: cancel the payments first. */
    public function cancel(VendorBill $bill, string $reason): VendorBill
    {
        return DB::transaction(function () use ($bill, $reason) {
            $bill = VendorBill::lockForUpdate()->findOrFail($bill->id);
            $this->requireOpen($bill);

            if (Expense::query()->where('vendor_bill_id', $bill->id)->whereIn('status', ['approved', 'pending'])->exists()) {
                throw ValidationException::withMessages(['status' => 'Payments exist for this bill. Cancel or reject them first.']);
            }

            $bill->update(['status' => 'cancelled', 'cancel_reason' => $reason]);

            return $bill;
        });
    }

    private function requireOpen(VendorBill $bill): void
    {
        if ($bill->status !== 'open') {
            throw ValidationException::withMessages(['status' => 'This bill is cancelled.']);
        }
    }

    /** @return array<string, mixed> */
    private function fields(array $data): array
    {
        return [
            'building_id' => $data['building_id'] ?? null,
            'bill_no' => $data['bill_no'] ?? null,
            'bill_date' => $data['bill_date'],
            'due_date' => $data['due_date'] ?? null,
            'amount' => $data['amount'],
            'description' => $data['description'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }
}
