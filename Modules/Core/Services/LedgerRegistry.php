<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\LedgerPoster;

/**
 * Which business records feed the books. A module registers its own records here (see the service providers);
 * from then on every save or delete of such a record keeps the ledger in step.
 */
class LedgerRegistry
{
    /** @var array<string, array{model: class-string<Model>, poster: class-string<LedgerPoster>}> */
    private array $sources = [];

    /** @var list<callable(): list<array{key: string, label: string, books: int, records: int}>> */
    private array $checks = [];

    public function register(string $type, string $model, string $poster): void
    {
        $this->sources[$type] = ['model' => $model, 'poster' => $poster];

        $model::saved(fn (Model $m) => $this->sync($type, $m));
        $model::deleted(fn (Model $m) => $this->forget($type, $m));
    }

    /**
     * When a record is saved, the records that depend on it are looked at again
     * (a reversed payment changes what its allocations mean).
     *
     * @param  callable(Model): iterable<Model>  $children
     */
    public function dependent(string $parentModel, string $childType, callable $children): void
    {
        $parentModel::saved(function (Model $parent) use ($childType, $children) {
            foreach ($children($parent) as $child) {
                $this->sync($childType, $child);
            }
        });
    }

    /** @return array<string, array{model: class-string<Model>, poster: class-string<LedgerPoster>}> */
    public function sources(): array
    {
        return $this->sources;
    }

    public function sync(string $type, Model $record): void
    {
        $ledger = app(LedgerService::class);
        if (! $ledger->enabled() || ! isset($this->sources[$type])) {
            return;
        }

        /** @var LedgerPoster $poster */
        $poster = app($this->sources[$type]['poster']);
        $ledger->sync($type, (int) $record->getKey(), $poster->entry($record));
    }

    public function forget(string $type, Model $record): void
    {
        $ledger = app(LedgerService::class);
        if (! $ledger->enabled()) {
            return;
        }
        // a soft-deleted record that is still there is simply "not in the books" through its poster; a hard delete has nothing left to ask
        if (method_exists($record, 'trashed') && $record->trashed()) {
            $this->sync($type, $record);

            return;
        }
        $ledger->sync($type, (int) $record->getKey(), null);
    }

    /**
     * A check compares a total in the books with the same total in the module's own records.
     *
     * @param  callable(): list<array{key: string, label: string, books: int, records: int}>  $check
     */
    public function addCheck(callable $check): void
    {
        $this->checks[] = $check;
    }

    /** @return list<array{key: string, label: string, books: int, records: int}> */
    public function checks(): array
    {
        return collect($this->checks)->flatMap(fn ($c) => $c())->values()->all();
    }
}
