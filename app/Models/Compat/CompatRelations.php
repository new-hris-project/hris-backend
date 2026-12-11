<?php

namespace App\Models\Compat;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use LogicException;

/**
 * full-api: whereHas on a relation to a Compat model (hris_api) from a model in another database (ess_*_api,
 * talent_development_api) would join across databases. whereHrisHas / orWhereHrisHas / whereHrisDoesntHave ask the
 * hris side first (the keys that match the filter) and filter the parent with whereIn on its own column. A nested
 * relation ("kota.provinsi") runs the rest as a normal whereHas inside hris_api.
 */
class CompatRelations
{
    private static bool $done = false;

    public static function register(): void
    {
        if (self::$done) {
            return;
        }
        self::$done = true;
        Builder::macro('whereHrisHas', fn (string $relation, ?Closure $filter = null) => CompatRelations::apply($this, $relation, $filter, 'and', false));
        Builder::macro('orWhereHrisHas', fn (string $relation, ?Closure $filter = null) => CompatRelations::apply($this, $relation, $filter, 'or', false));
        Builder::macro('whereHrisDoesntHave', fn (string $relation, ?Closure $filter = null) => CompatRelations::apply($this, $relation, $filter, 'and', true));
    }

    public static function apply(Builder $query, string $relation, ?Closure $filter, string $boolean, bool $not): Builder
    {
        [$first, $rest] = array_pad(explode('.', $relation, 2), 2, null);
        $rel = $query->getModel()->{$first}();
        $related = $rel->getRelated()->newQuery();
        if ($rest !== null) {
            $related->whereHas($rest, $filter);
        } elseif ($filter) {
            $filter($related);
        }
        if ($rel instanceof BelongsTo) {
            $column = $rel->getQualifiedForeignKeyName();
            $keys = $related->pluck($rel->getOwnerKeyName());
        } elseif ($rel instanceof HasOneOrMany) {
            $column = $rel->getQualifiedParentKeyName();
            $keys = $related->pluck($rel->getForeignKeyName());
        } else {
            throw new LogicException("whereHrisHas does not know the relation $relation");
        }
        $keys = $keys->filter(fn ($k) => $k !== null && $k !== '')->unique()->values()->all();

        return $query->whereIn($column, $keys, $boolean, $not);
    }
}
