<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class ProcurementYear
{
    public const ALL = 'all';

    public static function current(): int
    {
        return now(config('app.timezone'))->year;
    }

    public static function selected(Request $request, array $legacyFilters = []): int|string
    {
        $year = Validator::make($request->query(), [
            'tahun' => ['sometimes', 'bail', 'required', 'regex:/\A(?:all|[1-9][0-9]{3})\z/'],
        ], ['tahun.regex' => 'Pilih tahun pengadaan yang valid.'])->validate()['tahun'] ?? null;

        if ($year !== null) {
            return $year === self::ALL ? self::ALL : (int) $year;
        }

        // Keep old links to a specific PR or dated report usable after rollover.
        if ($request->anyFilled($legacyFilters) || self::current() < 2027) {
            return self::ALL;
        }

        return self::current();
    }

    public static function apply($query, int|string $year, string $dateColumn, ?string $fallbackColumn = null): void
    {
        if ($year === self::ALL) {
            return;
        }

        $from = "{$year}-01-01";
        $until = $year < 9999 ? ($year + 1).'-01-01' : null;
        self::range($query, $from, $until, $dateColumn, $fallbackColumn);
    }

    public static function range($query, string $from, ?string $until, string $dateColumn, ?string $fallbackColumn = null): void
    {
        $range = static function ($part, string $column) use ($from, $until): void {
            $part->where($column, '>=', $from);
            if ($until !== null) {
                $part->where($column, '<', $until);
            }
        };

        if ($fallbackColumn === null) {
            $range($query, $dateColumn);

            return;
        }

        $query->where(function ($period) use ($range, $dateColumn, $fallbackColumn): void {
            $period->where(fn ($dated) => $range($dated, $dateColumn))
                ->orWhere(function ($undated) use ($range, $dateColumn, $fallbackColumn): void {
                    $undated->whereNull($dateColumn);
                    $range($undated, $fallbackColumn);
                });
        });
    }
}
