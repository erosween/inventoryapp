<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SuryaBiometricReport
{
    public function periodsQuery(Carbon $cutoff, ?array $ids = null)
    {
        $start = $cutoff->copy()->startOfMonth();
        $previous = $start->copy()->subMonth();
        $previousEnd = $previous->copy()->endOfMonth();
        $comparableEnd = \App\Support\OutletReportPeriod::previousEnd($cutoff);
        $latest = DB::table('surya_biometrik')
            ->where('metric_date', '<=', $cutoff->toDateString())
            ->max('metric_date');

        if ($latest === null) {
            return DB::table('surya_biometrik')->whereRaw('1 = 0')->select('id_outlet')
                ->selectRaw('0 AS bio_fm1, 0 AS bio_m1, 0 AS bio_mtd');
        }

        $snapshot = DB::table('surya_biometrik')->where('metric_date', $latest);
        $hasSnapshot = (clone $snapshot)
            ->where(fn ($query) => $query->where('bio_fm1', '>', 0)->orWhere('bio_m1', '>', 0))
            ->exists();

        if ($hasSnapshot) {
            return $snapshot->when($ids !== null, fn ($query) => $query->whereIn('id_outlet', $ids))
                ->select('id_outlet')
                ->selectRaw('SUM(bio_fm1) AS bio_fm1')
                ->selectRaw('SUM(bio_m1) AS bio_m1')
                ->selectRaw('SUM(bio_m) AS bio_mtd')
                ->groupBy('id_outlet');
        }

        $daily = DB::table('surya_biometrik')
            ->whereBetween('metric_date', [$previous->toDateString(), $cutoff->toDateString()]);
        if ($ids !== null) {
            $daily->whereIn('id_outlet', $ids);
        }

        return $daily->select('id_outlet')
            ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_fm1', [$previous->toDateString(), $previousEnd->toDateString()])
            ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_m1', [$previous->toDateString(), $comparableEnd->toDateString()])
            ->selectRaw('SUM(CASE WHEN metric_date BETWEEN ? AND ? THEN bio_m ELSE 0 END) AS bio_mtd', [$start->toDateString(), $cutoff->toDateString()])
            ->groupBy('id_outlet');
    }

    public function periods(Carbon $cutoff, array $ids): Collection
    {
        return $this->periodsQuery($cutoff, $ids)->get()->keyBy(fn ($row) => (string) $row->id_outlet);
    }
}
