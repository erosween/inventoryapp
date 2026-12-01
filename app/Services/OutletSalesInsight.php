<?php

namespace App\Services;

use App\Support\OutletReportPeriod;
use App\Support\SuryaTransactions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class OutletSalesInsight
{
    public const GROUPS = [
        'st_sa' => ['label' => 'ST SA', 'threshold' => 5],
        'st_pv' => ['label' => 'ST PV', 'threshold' => 40],
        'cvm' => ['label' => 'CVM', 'threshold' => 11],
        'super_seru' => ['label' => 'Super Seru', 'threshold' => 5],
        'comsak' => ['label' => 'Comsak', 'threshold' => 5],
        'hot_promo' => ['label' => 'Hot Promo', 'threshold' => 5],
        'insak' => ['label' => 'Insak', 'threshold' => 5],
        'renewal_byu' => ['label' => 'Renewal BYU', 'threshold' => 5],
        'biometrik' => ['label' => 'Biometrik', 'threshold' => 1],
    ];

    private const TAP_ORDER = [
        'DUMAI', 'DURI', 'BENGKALIS', 'RUPAT', 'SEI PAKNING',
        'BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG',
    ];
    public const CONSIGNMENT_COLUMNS = [
        'titip_sa_all' => 'SA All',
        'titip_sa_simpati' => 'SA Simpati',
        'titip_sa_byu' => 'SA BYU',
        'titip_pv_all' => 'PV All',
        'titip_pv_reg' => 'PV Reguler',
        'titip_pv_byu' => 'PV BYU',
    ];
    private const CLUSTERS = [
        'Dumai Bengkalis' => ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING'],
        'Rokan Hilir' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
    ];

    public function data($outlets, Carbon $cutoff, string $mode = 'active', bool $nonPjp = false): array
    {
        $outlets = $outlets->keyBy(fn ($outlet) => (string) $outlet->id_outlet);
        $monthStart = $cutoff->copy()->startOfMonth();
        $previousStart = $monthStart->copy()->subMonth();
        $previousFullEnd = $previousStart->copy()->endOfMonth();
        $previousEnd = OutletReportPeriod::previousEnd($cutoff);
        $ids = $outlets->keys()->all();
        $activity = [];

        if (!$nonPjp) {
            $nota = app(OutletNotaSales::class);
            $salesPeriods = [
                'fm1' => $nota->totals($previousStart, $previousFullEnd, $ids, true)->get()->keyBy(fn ($row) => (string) $row->id_outlet),
                'm1' => $nota->totals($previousStart, $previousEnd, $ids, true)->get()->keyBy(fn ($row) => (string) $row->id_outlet),
                'mtd' => $nota->totals($monthStart, $cutoff, $ids)->get()->keyBy(fn ($row) => (string) $row->id_outlet),
            ];
            foreach ($salesPeriods as $period => $rows) {
                foreach ($rows as $id => $row) {
                    $activity[(string) $id]['st_sa'][$period] = (int) $row->sa;
                    $activity[(string) $id]['st_pv'][$period] = (int) $row->pv;
                }
            }
        }

        // CVM follows the latest uploaded CVM date within the selected month.
        // This keeps MTD and the comparable M-1 cutoff aligned with the file
        // update (e.g. 29 Nov => M-1 through 29 Oct), while FM-1 remains full.
        $cvmCutoff = app(OutletCvmReport::class)->outletPeriodCutoff($cutoff);
        $cvmRows = app(OutletCvmReport::class)
            ->outletPeriodsQuery($cvmCutoff, ['cvm', 'super_seru', 'comsak', 'hot_promo', 'insak', 'byu'], $nonPjp)
            ->whereIn('sales.id_outlet', $ids)
            ->get();
        foreach ($cvmRows as $row) {
            foreach (['fm1', 'm1', 'mtd'] as $period) {
                foreach (['cvm', 'super_seru', 'comsak', 'hot_promo', 'insak'] as $metric) {
                    $activity[(string) $row->id_outlet][$metric][$period] = (int) ($row->{$metric.'_'.$period} ?? 0);
                }
                $activity[(string) $row->id_outlet]['renewal_byu'][$period] = (int) ($row->{'byu_'.$period} ?? 0);
            }
        }

        if ($ids !== []) {
            $biometrikRows = app(SuryaBiometricReport::class)->periods($cutoff, $ids);
            foreach ($biometrikRows as $id => $bio) {
                $activity[(string) $id]['biometrik'] = [
                    'fm1' => (int) ($bio->bio_fm1 ?? 0),
                    'm1' => (int) ($bio->bio_m1 ?? 0),
                    'mtd' => (int) ($bio->bio_mtd ?? 0),
                ];
            }
        }

        $consignmentColumns = $nonPjp ? [] : self::CONSIGNMENT_COLUMNS;
        if ($consignmentColumns && $ids !== []) {
            $query = app(OutletConsignmentQuantities::class)->query();
            foreach ($query?->whereIn('consignment.id_outlet', $ids)->get() ?? [] as $row) {
                foreach ($consignmentColumns as $column => $label) {
                    $quantity = (int) $row->{$column};
                    $activity[(string) $row->id_outlet]['consignment'][$column] =
                        $mode === 'transactions' ? $quantity : (int) ($quantity > 0);
                }
            }
        }

        $tapRows = $this->aggregate($outlets, $activity, 'tap', $mode, $nonPjp);
        $districtRows = $this->aggregate($outlets, $activity, 'kecamatan', $mode, $nonPjp);
        $sfRows = $nonPjp ? [] : $this->aggregate($outlets, $activity, 'sf', $mode, false);
        $grand = $this->sumRows($tapRows, 'Grand Total');
        $clusters = [];
        foreach (self::CLUSTERS as $name => $members) {
            $rows = array_values(array_filter($tapRows, fn ($row) => in_array(mb_strtoupper($row['area']), $members, true)));
            if ($rows !== []) $clusters[] = $this->sumRows($rows, $name) + ['cluster' => true];
        }

        $stUpdates = collect(['surya_outlet_sales_history', 'surya_outlet_nota_backfill'])
            ->filter(fn ($table) => DB::getSchemaBuilder()->hasTable($table))
            ->map(fn ($table) => DB::table($table)->where('transaction_date', '<=', $cutoff->toDateString())->max('transaction_date'))
            ->filter()->sort()->last();
        $updates = [
            'ST SA / PV' => $stUpdates,
            'CVM / Sub-CVM' => DB::table('surya_outlet_cvm')->where('transaction_date', '<=', $cutoff->toDateString())->max('transaction_date'),
            'Biometrik' => DB::table('surya_biometrik')->where('metric_date', '<=', $cutoff->toDateString())->max('metric_date'),
        ];
        $groups = self::GROUPS;
        if ($nonPjp) {
            unset($groups['st_sa'], $groups['st_pv'], $updates['ST SA / PV']);
        }
        return compact('cutoff', 'cvmCutoff', 'previousEnd', 'tapRows', 'sfRows', 'districtRows', 'grand', 'clusters', 'mode', 'updates', 'groups', 'nonPjp', 'consignmentColumns')
            + ['outletCount' => $outlets->count()];
    }

    private function aggregate($outlets, array $activity, string $areaColumn, string $mode, bool $nonPjp): array
    {
        $groups = [];
        $clusterByTap = [];
        foreach (self::CLUSTERS as $cluster => $taps) {
            $clusterByTap += array_fill_keys($taps, $cluster);
        }
        foreach ($outlets as $id => $outlet) {
            $area = trim((string) ($outlet->{$areaColumn} ?? '')) ?: 'Belum dipetakan';
            $tap = mb_strtoupper(trim((string) $outlet->tap));
            $partition = match ($areaColumn) {
                'sf' => $tap ?: 'TAP belum dipetakan',
                'kecamatan' => $clusterByTap[$tap] ?? 'Cluster belum dipetakan',
                default => '',
            };
            $key = $partition.'|'.mb_strtoupper($area);
            $groups[$key] ??= [
                'area' => $area,
                'partition' => $partition,
                'pjp' => 0,
                'consignment' => [],
                'values' => array_fill_keys(array_keys(self::GROUPS), ['fm1' => 0, 'm1' => 0, 'mtd' => 0]),
            ];
            $pjp = trim((string) ($outlet->pjp ?? ''));
            if ($nonPjp || ($pjp !== '' && mb_strtoupper($pjp) !== 'UNMAPPING')) $groups[$key]['pjp']++;
            foreach ($activity[(string) $id]['consignment'] ?? [] as $column => $value) {
                $groups[$key]['consignment'][$column] = ($groups[$key]['consignment'][$column] ?? 0) + $value;
            }
            foreach (self::GROUPS as $metric => $config) {
                foreach (['fm1', 'm1', 'mtd'] as $period) {
                    $amount = (int) ($activity[(string) $id][$metric][$period] ?? 0);
                    $groups[$key]['values'][$metric][$period] += $mode === 'transactions'
                        ? $amount
                        : (int) ($amount >= $config['threshold']);
                }
            }
        }

        $rows = array_values($groups);
        if ($areaColumn === 'tap') {
            usort($rows, fn ($a, $b) => $this->tapRank($a['area']) <=> $this->tapRank($b['area']) ?: strnatcasecmp($a['area'], $b['area']));
        } else {
            usort($rows, fn ($a, $b) =>
                ($areaColumn === 'sf' ? $this->tapRank($a['partition']) <=> $this->tapRank($b['partition']) : 0)
                ?: strnatcasecmp($a['partition'], $b['partition']) ?: strnatcasecmp($a['area'], $b['area']));
        }
        return $rows;
    }

    private function tapRank(string $tap): int
    {
        $rank = array_search(mb_strtoupper(trim($tap)), self::TAP_ORDER, true);
        return $rank === false ? count(self::TAP_ORDER) : $rank;
    }

    private function sumRows(array $rows, string $name): array
    {
        $total = [
            'area' => $name,
            'pjp' => 0,
            'consignment' => [],
            'values' => array_fill_keys(array_keys(self::GROUPS), ['fm1' => 0, 'm1' => 0, 'mtd' => 0]),
        ];
        foreach ($rows as $row) {
            $total['pjp'] += $row['pjp'];
            foreach ($row['consignment'] ?? [] as $column => $value) {
                $total['consignment'][$column] = ($total['consignment'][$column] ?? 0) + $value;
            }
            foreach (self::GROUPS as $metric => $_) {
                foreach (['fm1', 'm1', 'mtd'] as $period) $total['values'][$metric][$period] += $row['values'][$metric][$period];
            }
        }
        return $total;
    }
}
