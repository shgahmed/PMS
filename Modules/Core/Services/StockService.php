<?php

namespace Modules\Core\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Building;
use Modules\Core\Models\Item;
use Modules\Core\Models\StockBalance;
use Modules\Core\Models\StockDoc;
use Modules\Core\Models\StockMovement;
use Modules\Core\Models\Store;

/**
 * Stock keeping: receipts, issues, transfers, adjustments and stock counts.
 *
 * Every change goes through move(), which locks the balance row, refuses to go below zero, keeps a
 * weighted-average cost and writes a ledger row. Nothing is ever edited afterwards; a mistake is fixed
 * with an adjustment, so the history always explains the balance.
 */
class StockService
{
    public function __construct(private readonly NumberSeries $numbers) {}

    /**
     * Goods in from a supplier.
     *
     * @param  array{store_id: int, date: string, vendor_id?: ?int, reference?: ?string, notes?: ?string, lines: list<array{item_id: int, qty: float|int|string, unit_cost: float|int|string}>}  $data
     */
    public function receive(array $data, User $user): StockDoc
    {
        return DB::transaction(function () use ($data, $user) {
            $store = $this->store((int) $data['store_id'], $user);
            $doc = $this->newDoc('receipt', $store, $data, $user, ['vendor_id' => $data['vendor_id'] ?? null, 'purchase_order_id' => $data['purchase_order_id'] ?? null, 'reference' => $data['reference'] ?? null]);

            foreach (array_values($data['lines']) as $i => $line) {
                $qty = $this->qty($line['qty'], "lines.$i.qty", positive: true);
                $cost = round(max(0, (float) ($line['unit_cost'] ?? 0)), 4);
                $item = $this->item((int) $line['item_id'], "lines.$i.item_id");

                $this->move($doc, $store, $item, $qty, $cost, $i);
                $item->update(['unit_cost' => $cost]);   // remember the latest purchase price
            }

            return $this->finish($doc);
        });
    }

    /**
     * Goods used up (cleaning stock to a building, spare parts to a job ...).
     *
     * @param  array{store_id: int, date: string, building_id?: ?int, purpose?: ?string, notes?: ?string, lines: list<array{item_id: int, qty: float|int|string}>}  $data
     */
    public function issue(array $data, User $user): StockDoc
    {
        return DB::transaction(function () use ($data, $user) {
            $store = $this->store((int) $data['store_id'], $user);

            $buildingId = $data['building_id'] ?? $store->building_id;
            if (! $buildingId) {
                throw ValidationException::withMessages(['building_id' => 'Choose the building the stock was used in.']);
            }
            if (! Building::query()->visibleTo($user)->whereKey($buildingId)->exists()) {
                throw ValidationException::withMessages(['building_id' => 'You cannot use stock for this building.']);
            }

            $doc = $this->newDoc('issue', $store, $data, $user, ['building_id' => $buildingId, 'purpose' => $data['purpose'] ?? null]);

            foreach (array_values($data['lines']) as $i => $line) {
                $this->move($doc, $store, $this->item((int) $line['item_id'], "lines.$i.item_id"), -$this->qty($line['qty'], "lines.$i.qty", positive: true), null, $i);
            }

            return $this->finish($doc);
        });
    }

    /**
     * Move goods from one store to another at the cost they were held at.
     *
     * @param  array{store_id: int, to_store_id: int, date: string, notes?: ?string, lines: list<array{item_id: int, qty: float|int|string}>}  $data
     */
    public function transfer(array $data, User $user): StockDoc
    {
        return DB::transaction(function () use ($data, $user) {
            $from = $this->store((int) $data['store_id'], $user);
            $to = $this->store((int) $data['to_store_id'], $user, field: 'to_store_id');

            if ($from->id === $to->id) {
                throw ValidationException::withMessages(['to_store_id' => 'Choose a different store to transfer to.']);
            }

            $doc = $this->newDoc('transfer', $from, $data, $user, ['to_store_id' => $to->id]);

            foreach (array_values($data['lines']) as $i => $line) {
                $item = $this->item((int) $line['item_id'], "lines.$i.item_id");
                $qty = $this->qty($line['qty'], "lines.$i.qty", positive: true);

                $cost = $this->move($doc, $from, $item, -$qty, null, $i);
                $this->move($doc, $to, $item, $qty, $cost, $i);
            }

            return $this->finish($doc);
        });
    }

    /**
     * Correct the stock: positive qty adds, negative removes. A reason is mandatory.
     *
     * @param  array{store_id: int, date: string, purpose: string, notes?: ?string, lines: list<array{item_id: int, qty: float|int|string}>}  $data
     */
    public function adjust(array $data, User $user): StockDoc
    {
        return DB::transaction(function () use ($data, $user) {
            $store = $this->store((int) $data['store_id'], $user);

            if (trim((string) ($data['purpose'] ?? '')) === '') {
                throw ValidationException::withMessages(['purpose' => 'Write the reason for this adjustment.']);
            }

            $doc = $this->newDoc('adjustment', $store, $data, $user, ['purpose' => $data['purpose']]);

            foreach (array_values($data['lines']) as $i => $line) {
                $this->move($doc, $store, $this->item((int) $line['item_id'], "lines.$i.item_id", mustBeActive: false), $this->qty($line['qty'], "lines.$i.qty", positive: false), null, $i);
            }

            return $this->finish($doc);
        });
    }

    /**
     * Physical stock count: compares what was counted with the books and posts only the differences.
     *
     * @param  array{store_id: int, date: string, notes?: ?string, counts: list<array{item_id: int, counted: float|int|string}>}  $data
     * @return ?StockDoc null when everything matched
     */
    public function count(array $data, User $user): ?StockDoc
    {
        return DB::transaction(function () use ($data, $user) {
            $store = $this->store((int) $data['store_id'], $user);

            $lines = [];
            foreach (array_values($data['counts']) as $row) {
                if (($row['counted'] ?? '') === '' || $row['counted'] === null) {
                    continue;   // not counted today
                }

                $counted = round((float) $row['counted'], 3);
                $system = (float) (StockBalance::query()->where('store_id', $store->id)->where('item_id', $row['item_id'])->lockForUpdate()->value('qty') ?? 0);
                $diff = round($counted - $system, 3);

                if ($counted < 0) {
                    throw ValidationException::withMessages(['counts' => 'A counted quantity cannot be negative.']);
                }
                if ($diff !== 0.0) {
                    $lines[] = ['item_id' => $row['item_id'], 'qty' => $diff];
                }
            }

            if ($lines === []) {
                return null;
            }

            return $this->adjust([
                'store_id' => $store->id,
                'date' => $data['date'],
                'purpose' => 'Stock count',
                'notes' => $data['notes'] ?? null,
                'lines' => $lines,
            ], $user);
        });
    }

    // ----------------------------------------------------------------------------------------

    private function store(int $id, User $user, string $field = 'store_id'): Store
    {
        $store = Store::query()->visibleTo($user)->whereKey($id)->first();

        if (! $store || ! $store->is_active) {
            throw ValidationException::withMessages([$field => 'Choose an active store you have access to.']);
        }

        return $store;
    }

    private function item(int $id, string $field, bool $mustBeActive = true): Item
    {
        $item = Item::find($id);

        if (! $item || ($mustBeActive && ! $item->is_active)) {
            throw ValidationException::withMessages([$field => 'Choose an active item.']);
        }

        return $item;
    }

    private function qty(mixed $value, string $field, bool $positive): float
    {
        $qty = round((float) $value, 3);

        if ($qty === 0.0 || ($positive && $qty < 0)) {
            throw ValidationException::withMessages([$field => $positive ? 'Quantity must be more than zero.' : 'Quantity cannot be zero.']);
        }

        return $qty;
    }

    /** @param  array<string, mixed>  $extra */
    private function newDoc(string $type, Store $store, array $data, User $user, array $extra = []): StockDoc
    {
        if (empty($data['lines'])) {
            throw ValidationException::withMessages(['lines' => 'Add at least one item.']);
        }

        $date = \Illuminate\Support\Carbon::parse($data['date']);

        return StockDoc::create([
            'doc_no' => $this->numbers->next("stock_$type", $date),
            'type' => $type,
            'date' => $date->toDateString(),
            'store_id' => $store->id,
            'notes' => $data['notes'] ?? null,
            'created_by' => $user->id,
        ] + $extra);
    }

    /** Totals the document once all lines are in. */
    private function finish(StockDoc $doc): StockDoc
    {
        $total = $doc->lines()->get()->sum(fn ($l) => round(abs((float) $l->qty) * (float) $l->unit_cost, 2));
        $doc->update(['total_value' => $total]);

        return $doc->refresh();
    }

    /**
     * Change one balance by a signed quantity. Returns the unit cost used.
     * Receipts bring their own cost; everything else uses the running average.
     */
    private function move(StockDoc $doc, Store $store, Item $item, float $qty, ?float $unitCost, int $lineNo): float
    {
        $balance = StockBalance::query()->where('store_id', $store->id)->where('item_id', $item->id)->lockForUpdate()->first()
            ?? StockBalance::create(['store_id' => $store->id, 'item_id' => $item->id, 'qty' => 0, 'avg_cost' => 0]);

        $onHand = round((float) $balance->qty, 3);
        $avg = (float) $balance->avg_cost;
        $newQty = round($onHand + $qty, 3);

        if ($newQty < 0) {
            throw ValidationException::withMessages(["lines.$lineNo.qty" => "Only $onHand {$item->unit} of {$item->name} in {$store->name}."]);
        }

        if ($qty > 0) {
            $cost = $unitCost ?? ($avg > 0 ? $avg : (float) $item->unit_cost);
            $newAvg = $onHand > 0 ? round((($onHand * $avg) + ($qty * $cost)) / $newQty, 4) : $cost;
        } else {
            $cost = $avg;
            $newAvg = $avg;
        }

        $balance->update(['qty' => $newQty, 'avg_cost' => $newAvg]);

        // Transfers write two ledger rows per line but one document line (the outgoing leg).
        // Only adjustments keep the sign; the document type says whether the others went in or out.
        if ($doc->type !== 'transfer' || $qty < 0) {
            $doc->lines()->create(['item_id' => $item->id, 'qty' => $doc->type === 'adjustment' ? $qty : abs($qty), 'unit_cost' => $cost]);
        }

        StockMovement::create([
            'store_id' => $store->id,
            'item_id' => $item->id,
            'doc_id' => $doc->id,
            'date' => $doc->date,
            'qty' => $qty,
            'unit_cost' => $cost,
            'balance_after' => $newQty,
        ]);

        return $cost;
    }
}
