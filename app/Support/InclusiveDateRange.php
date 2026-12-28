<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Inclusive start-to-end date filtering.
 * A start date keeps rows on or after that day; an end date keeps rows on or before that day.
 */
final class InclusiveDateRange
{
    public static function apply(
        EloquentBuilder|QueryBuilder $query,
        string $column,
        mixed $from,
        mixed $to,
        bool $dateTime = false
    ): EloquentBuilder|QueryBuilder {
        if (filled($from)) {
            $query->where($column, '>=', $dateTime ? Carbon::parse($from)->startOfDay() : $from);
        }

        if (filled($to)) {
            $query->where($column, '<=', $dateTime ? Carbon::parse($to)->endOfDay() : $to);
        }

        return $query;
    }
}
