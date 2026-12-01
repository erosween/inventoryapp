<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class NonDigiposOutletColumns extends OutletColumnFilters
{
    public const LABELS = [
        'outlet_name' => 'Outlet',
        'owner_name' => 'Owner',
        'phone_number' => 'Contact',
        'outlet_address' => 'Alamat',
        'sales_force' => 'SF',
        'idtap' => 'TAP',
        'total_sa' => 'SA',
        'total_pv' => 'PV',
    ];

    public function keys(): array
    {
        return array_keys(self::LABELS);
    }

    public function reportQuery(Builder $base, array $options): Builder
    {
        $ids = (clone $base)->select('v.id_outlet');
        $isSa = "UPPER(TRIM(COALESCE(NULLIF(NULLIF(d.product_group, ''), '0'), d.group_name, ''))) IN ('SA', 'SP') OR UPPER(SUBSTR(m.iddenom, 1, 3)) = 'SA_'";
        $sales = DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->whereIn('m.id_outlet', $ids)
            ->where('m.status', '!=', 'draft_wa')
            ->select('m.id_outlet')
            ->selectRaw("SUM(CASE WHEN $isSa THEN m.qty ELSE 0 END) AS total_sa")
            ->selectRaw("SUM(CASE WHEN $isSa THEN 0 ELSE m.qty END) AS total_pv")
            ->groupBy('m.id_outlet');

        $base->leftJoinSub($sales, 'sales', 'sales.id_outlet', '=', 'v.id_outlet')
            ->selectRaw("COALESCE(NULLIF(sf.namasf, ''), v.idsf) AS sales_force")
            ->selectRaw('COALESCE(sales.total_sa, 0) AS total_sa, COALESCE(sales.total_pv, 0) AS total_pv');

        $query = DB::query()->fromSub($base, 'detail');
        foreach (['columns', 'exclude'] as $mode) {
            foreach ($options[$mode] ?? [] as $column => $values) {
                $expression = DB::raw($this->expression($column));
                $query->whereIn($expression, $values, 'and', $mode === 'exclude');
            }
        }
        return $query;
    }

    public function order($query, array $options)
    {
        return empty($options['sort'])
            ? $query->orderByDesc('visited_at')->orderByDesc('id')
            : parent::order($query, $options);
    }
}
