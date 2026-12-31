<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class GeneralRegistrationNumber
{
    // The caller holds a transaction. The existing unique index protects concurrent inserts.
    public static function next(int $year): string
    {
        $prefix = "REG-UMUM/{$year}/";
        $last = DB::table('ppbj')
            ->where('general_registration_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(general_registration_number) DESC')
            ->orderByDesc('general_registration_number')
            ->lockForUpdate()
            ->value('general_registration_number');

        $sequence = $last && preg_match('/\/(\d+)$/', $last, $matches)
            ? (int) $matches[1] + 1
            : 1;

        return self::format($year, $sequence);
    }

    public static function format(int $year, int $sequence): string
    {
        return sprintf('REG-UMUM/%d/%03d', $year, $sequence);
    }
}
