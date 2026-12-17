<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Events\ChequeBounced;
use Modules\Core\Models\Cheque;
use Modules\Core\Support\Money;

/**
 * The cheque register. It follows each cheque from "in hand" to "through the bank" (or back). The money itself is booked
 * when it is received or paid (rent receipt, expense); here we only keep track and, when a cheque bounces, take the receipt back.
 */
class ChequeService
{
    public function create(array $data, User $by): Cheque
    {
        return Cheque::create([
            'direction' => $data['direction'], 'cheque_no' => $data['cheque_no'] ?? null, 'bank_name' => $data['bank_name'] ?? null,
            'party_name' => $data['party_name'], 'amount' => Money::fmt(Money::cents($data['amount'])), 'cheque_date' => $data['cheque_date'],
            'building_id' => $data['building_id'] ?? null, 'note' => $data['note'] ?? null,
            'source_type' => $data['source_type'] ?? null, 'source_id' => $data['source_id'] ?? null, 'created_by' => $by->id,
        ]);
    }

    public function update(Cheque $cheque, array $data): Cheque
    {
        $cheque = $cheque->fresh();
        if ($cheque->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Only a cheque that has not moved yet can be edited.']);
        }
        if ($cheque->source_type) {
            // what a receipt says about its cheque is not changed here
            $data = collect($data)->only(['bank_name', 'cheque_no', 'note', 'cheque_date'])->all();
        }
        if (isset($data['amount'])) {
            $data['amount'] = Money::fmt(Money::cents($data['amount']));
        }
        $cheque->update($data);

        return $cheque;
    }

    /** Handed to the bank. Received cheques only. */
    public function deposit(Cheque $cheque, ?int $bankAccountId, string $date): Cheque
    {
        return $this->move($cheque, function (Cheque $c) use ($bankAccountId, $date) {
            if ($c->direction !== 'received' || $c->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Only a received cheque that is still in hand can be deposited.']);
            }
            $c->update(['status' => 'deposited', 'status_date' => $this->day($date), 'bank_account_id' => $bankAccountId]);
        });
    }

    public function clear(Cheque $cheque, string $date): Cheque
    {
        return $this->move($cheque, function (Cheque $c) use ($date) {
            if (! $c->isLive()) {
                throw ValidationException::withMessages(['status' => 'This cheque is already finished.']);
            }
            // an issued cheque is never "deposited" by us, a received one has to be handed to the bank first
            if ($c->direction === 'received' && $c->status !== 'deposited') {
                throw ValidationException::withMessages(['status' => 'Deposit the cheque first.']);
            }
            $c->update(['status' => 'cleared', 'status_date' => $this->day($date)]);
        });
    }

    /** Came back unpaid. A received cheque takes its receipt with it (by event); an issued one only changes the register. */
    public function bounce(Cheque $cheque, string $date, ?string $reason, User $by): Cheque
    {
        $done = $this->move($cheque, function (Cheque $c) use ($date, $reason) {
            if (! $c->isLive()) {
                throw ValidationException::withMessages(['status' => 'This cheque is already finished.']);
            }
            $c->update(['status' => 'bounced', 'status_date' => $this->day($date), 'note' => $reason ? trim(($c->note ? $c->note.' | ' : '').'Bounced: '.$reason) : $c->note]);
        }, afterCommit: fn (Cheque $c) => $c->direction === 'received' ? event(new ChequeBounced($c, $by, $reason)) : null);

        return $done;
    }

    public function cancel(Cheque $cheque, ?string $reason): Cheque
    {
        return $this->move($cheque, function (Cheque $c) use ($reason) {
            if ($c->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'Only a cheque that has not moved yet can be cancelled.']);
            }
            $c->update(['status' => 'cancelled', 'status_date' => today(), 'note' => $reason ? trim(($c->note ? $c->note.' | ' : '').'Cancelled: '.$reason) : $c->note]);
        });
    }

    private function move(Cheque $cheque, callable $change, ?callable $afterCommit = null): Cheque
    {
        return DB::transaction(function () use ($cheque, $change, $afterCommit) {
            $locked = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);
            $change($locked);
            if ($afterCommit) {
                $afterCommit($locked);
            }

            return $locked->fresh();
        });
    }

    private function day(string $date): string
    {
        $d = Carbon::parse($date)->startOfDay();
        if ($d->gt(today())) {
            throw ValidationException::withMessages(['date' => 'That day has not come yet.']);
        }

        return $d->toDateString();
    }
}