<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Modules\Core\Support\AccountCatalog;
use Modules\Core\Support\Auditable;

class Account extends Model
{
    use Auditable;

    protected $table = 'core_accounts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'is_active' => 'boolean'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    public function isDebitNormal(): bool
    {
        return AccountCatalog::isDebitNormal($this->type);
    }

    /**
     * The program's own accounts, created the first time they are needed (so nothing has to be seeded).
     *
     * @param  list<string>  $keys
     * @return Collection<string, Account> keyed by system_key
     */
    public static function system(array $keys): Collection
    {
        $have = static::query()->whereIn('system_key', $keys)->get()->keyBy('system_key');

        foreach (array_diff($keys, $have->keys()->all()) as $key) {
            $def = AccountCatalog::SYSTEM[$key] ?? throw new \InvalidArgumentException("Unknown system account [$key].");
            $code = $def['code'];
            while (static::query()->where('code', $code)->exists()) {   // the accountant already used this number: take the next free one
                $code = (string) ((int) $code + 1);
            }
            $have[$key] = static::create([
                'code' => $code, 'name' => $def['name'], 'name_bn' => $def['name_bn'], 'type' => $def['type'], 'group' => $def['group'],
                'system_key' => $key, 'is_system' => true,
            ]);
        }

        return $have;
    }

    public static function sys(string $key): self
    {
        return static::system([$key])[$key];
    }

    /** One expense account per expense category (made on first use). */
    public static function forCategory(?ExpenseCategory $category): self
    {
        if (! $category) {
            return static::sys('exp_misc');
        }

        $existing = static::query()->where('expense_category_id', $category->id)->first();
        if ($existing) {
            return $existing;
        }

        $code = '5'.str_pad((string) $category->id, 3, '0', STR_PAD_LEFT);
        while (static::query()->where('code', $code)->exists()) {
            $code = (string) ((int) $code + 1);
        }

        return static::create([
            'code' => $code, 'name' => $category->name, 'name_bn' => $category->name_bn, 'type' => 'expense', 'group' => 'Operating expenses',
            'expense_category_id' => $category->id, 'is_system' => true,
        ]);
    }
}
