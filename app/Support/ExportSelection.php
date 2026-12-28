<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ExportSelection
{
    /**
     * Keep only the rows whose ids were selected in the table.
     * An empty ids list means export every row that already matched the filters.
     *
     * @param  iterable<mixed>  $rows
     */
    public static function constrain(iterable $rows, Request $request): Collection
    {
        $collection = collect($rows);
        $ids = self::ids($request);

        if ($ids === []) {
            return $collection->values();
        }

        return $collection
            ->filter(function ($row) use ($ids) {
                $id = data_get($row, 'id');
                return $id !== null && in_array((string) $id, $ids, true);
            })
            ->values();
    }

    /**
     * @return list<string>
     */
    public static function ids(Request $request): array
    {
        $ids = $request->input('ids', []);

        if (is_string($ids)) {
            $ids = preg_split('/\s*,\s*/', $ids) ?: [];
        }

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($id) => $id === null || $id === '' ? null : (string) $id,
            $ids
        )));
    }
}
