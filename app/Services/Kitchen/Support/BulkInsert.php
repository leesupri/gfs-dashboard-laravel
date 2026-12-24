<?php

namespace App\Services\Kitchen\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Phase 6C.2D: new kitchen records written in chunks instead of one INSERT per record
 * (docs/kitchen-operations/phase6c2d-implementation.md, Part 1).
 *
 * A record is prepared exactly as Eloquent create() would store it: fill() (so an attribute that is not a column of
 * the table is dropped, as create() drops it), the model's casts, and the created/updated timestamps. Records are
 * inserted in their order, in chunks of consecutive records that have the same columns, so their ids come out in the
 * same order as one create() after another. A plain INSERT: a record that already exists breaks the unique index and
 * fails the cycle's transaction. Nothing is ignored and nothing is overwritten.
 */
final class BulkInsert
{
    /** @return int the chunk size from config (kitchen.collector.write_chunk), at least 1 */
    public static function chunk(): int
    {
        return max(1, (int) config('kitchen.collector.write_chunk', 250));
    }

    /**
     * An unsaved model filled as create() would fill it.
     *
     * @template T of Model
     * @param class-string<T> $class
     * @return T
     */
    public static function prepare(string $class, array $attributes): Model
    {
        $model = new $class();
        $model->fill($attributes);
        if ($model->usesTimestamps()) {
            $model->updateTimestamps();
        }

        return $model;
    }

    /**
     * Insert prepared models. With $key (a unique column), the new ids are read back and set on the models, which
     * then behave as saved models; without it the models stay unsaved (the caller does not use them again).
     *
     * @param list<Model> $models all of one class, unsaved
     */
    public static function insert(array $models, ?string $key = null, ?int $chunk = null): void
    {
        if ($models === []) {
            return;
        }
        $chunk ??= self::chunk();
        $run = [];
        $columns = null;
        foreach ($models as $model) {
            $attributes = $model->getAttributes();
            ksort($attributes);
            $cols = implode(',', array_keys($attributes));
            if ($run !== [] && ($cols !== $columns || count($run) >= $chunk)) {
                self::write($run, $key);
                $run = [];
            }
            $columns = $cols;
            $run[] = [$model, $attributes];
        }
        self::write($run, $key);
    }

    /** @param list<array{0: Model, 1: array<string, mixed>}> $run */
    private static function write(array $run, ?string $key): void
    {
        if ($run === []) {
            return;
        }
        $first = $run[0][0];
        $first->newQuery()->toBase()->insert(array_map(static fn ($r) => $r[1], $run));
        if ($key === null) {
            return;
        }
        $ids = $first->newQuery()->toBase()->whereIn($key, array_map(static fn ($r) => $r[1][$key], $run))
            ->pluck($first->getKeyName(), $key);
        foreach ($run as [$model, $attributes]) {
            $id = $ids[$attributes[$key]] ?? null;
            if ($id === null) {
                throw new \RuntimeException('Bulk insert: the new ' . class_basename($model) . ' ' . $key . ' ' . $attributes[$key] . ' was not found after insert.');
            }
            $model->setAttribute($model->getKeyName(), (int) $id);
            $model->exists = true;
            $model->wasRecentlyCreated = true;
            $model->syncOriginal();
        }
    }
}
