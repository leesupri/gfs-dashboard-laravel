<?php

namespace App\Models\Kitchen;

use Illuminate\Support\Facades\Schema;

/** Quinos category names over time (tbl_categories: id, code, name), like the other configuration snapshots. */
class CategorySnapshot extends KitchenModel
{
    protected $table = 'kitchen_category_snapshots';

    protected $casts = ['observed_from' => 'datetime', 'observed_to' => 'datetime'];

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_category_snapshots');
    }

    /** @return array<int, string> current category id => name (empty until collected) */
    public static function currentNames(): array
    {
        if (! self::tablesReady()) {
            return [];
        }

        return self::query()->whereNull('observed_to')->orderBy('quinos_category_id')->get(['quinos_category_id', 'name', 'code'])
            ->mapWithKeys(fn ($c) => [(int) $c->quinos_category_id => trim((string) ($c->name ?? $c->code ?? ''))])->all();
    }

    /** "5 · Minuman", or "5" while the name is unknown. */
    public static function label(int $id, array $names): string
    {
        $n = $names[$id] ?? '';

        return $n === '' ? (string) $id : "{$id} · {$n}";
    }
}
