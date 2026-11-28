<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use App\Support\StockProduct;
use Maatwebsite\Excel\Facades\Excel;

class HomeController extends Controller
{
    // Permintaan halaman penuh dan refresh kartu masuk dari route yang sama. Header X-Surya-Card
    // menentukan respons yang dibutuhkan.
    public function index(Request $request)
    {
        $request->validate(['mom_date'=>['nullable','date_format:Y-m-d']]);
        $momOnly = $request->header('X-Surya-Card') === 'mom';
        $chartOnly = $request->header('X-Surya-Card') === 'distribution-sales';
        $fullHistorical = $request->header('X-Surya-Card','full') === 'full' && $request->filled('mom_date');
        $baseRequest = clone $request;
        if ($fullHistorical) $baseRequest->query->remove('mom_date');
        $data = $this->cachedDashboardData($baseRequest);
        if ($request->boolean('sales_download')) {
            return Excel::download(
                new \App\Exports\MonthlySalesWorkbookExport($data),
                'penjualan-'.$data['salesPeriod'].'-'.$data['salesYear'].'-'.$data['salesProductFilter'].'.xlsx'
            );
        }
        if ($fullHistorical) {
            $momRequest = clone $request;
            $momRequest->headers->set('X-Surya-Card','mom');
            $data['momCardData'] = $this->cachedDashboardData($momRequest);
        }

        if ($chartOnly) return response()->json($data);
        if ($request->header('X-Surya-Card') === 'validity-mom') return view('surya.partials.validity-mom',['validityMom'=>$data]);
        return view($momOnly ? 'surya.partials.mom-sales-card' : 'home', $data);
    }

    // Cache dipisah berdasarkan cakupan TAP, kartu yang diminta, dan parameter filter.
    private function cachedDashboardData(Request $request): array
    {
        $query=$request->query();ksort($query);
        $scope=strtoupper(trim((string)session('idtap')));
        $key='home-dashboard:v26:'.sha1($scope.'|'.$request->header('X-Surya-Card','full').'|'.http_build_query($query));
        if (app()->environment('testing')) {
            return $this->dashboardData($request);
        }

        // Dashboard data contains large chart matrices. Storing the raw array in
        // FileStore produced multi-megabyte blobs and slow PHP unserialization on
        // every cache hit. Keep the same data and TTL, but compress the payload.
        $payload = Cache::get($key);
        if (! is_string($payload)) {
            // Prevent a cache stampede when the dashboard payload expires: only
            // one request performs the expensive aggregate build while others
            // reuse the compressed result.
            $payload = Cache::lock($key.':build-lock', 90)->block(8, function () use ($key, $request) {
                return Cache::remember(
                    $key,
                    now()->addMinutes(15),
                    fn () => gzcompress(serialize($this->dashboardData($request)), 1)
                );
            });
        }
        $decoded = is_string($payload) ? @gzuncompress($payload) : false;
        $data = is_string($decoded) ? @unserialize($decoded) : false;

        return is_array($data) ? $data : $this->dashboardData($request);
    }

    private function dashboardData(Request $request): array
    {
        /* ================= MODE ================= */
        $mode = $request->query('mode', 'daily');
        $idtap = session('idtap');

        $applyFilter = function ($q, $col = 'idtap') use ($idtap) {
            if ($idtap === 'CLUSTER_DUMAI') {
                $q->whereIn($col, ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING']);
            } elseif ($idtap === 'CLUSTER_ROHIL') {
                $q->whereIn($col, ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG']);
            } elseif (! in_array($idtap, ['SBP_DUMAI', 'ALL TAP'], true)) {
                $q->where($col, $idtap);
            }
        };

        /* ================= DETECT CURRENT DATE IN SYSTEM ================= */
        // MAX over a UNION materializes every historical sales row first.
        $latestRecord = max(
            DB::table('keluarsf')->max('tgl'),
            DB::table('mobile_penjualan')->where('status', 'approved')->max('tgl')
        );
        $currentDate = $latestRecord ? Carbon::parse($latestRecord) : now();

        /* ================= FAIR MOM CUTOFF: ALL PV, ALL TAP ================= */
        // Cutoff adalah input terakhir paling awal antar-TAP dari sfkeluar + mobile approved.
        $momCutoffQuery = $this->combinedSalesQuery($currentDate->copy()->startOfMonth(), $currentDate->copy()->endOfMonth())
            ->whereYear('tgl', $currentDate->year)
            ->whereMonth('tgl', $currentDate->month)
            ->whereIn('combined_sales.iddenom', function ($productQuery) {
                $productQuery->select('product_denom.iddenom')
                    ->from('denom as product_denom')
                    ->whereRaw("product_denom.product = 'PV'");
            })
            ->selectRaw('idtap, MAX(tgl) AS last_input')
            ->groupBy('idtap');
        $applyFilter($momCutoffQuery);
        $momCutoffDates = $momCutoffQuery->pluck('last_input');
        $fairCutoffThisMonth = $momCutoffDates->isEmpty()
            ? $currentDate->copy()
            : Carbon::parse($momCutoffDates->min());

        $request->validate(['mom_date' => ['nullable','date_format:Y-m-d','before_or_equal:'.$fairCutoffThisMonth->toDateString()]]);
        // Default stays on the fair cutoff; an explicit card date may select any earlier month.
        $momSelectedDate = $request->filled('mom_date')
            ? Carbon::parse($request->query('mom_date'))->endOfDay()
            : $fairCutoffThisMonth->copy()->endOfDay();
        $momStartThisMonth = $momSelectedDate->copy()->startOfMonth();
        $momStartPrevMonth = $momSelectedDate->copy()->subMonthNoOverflow()->startOfMonth();
        $momEndPrevMonthFull = $momStartPrevMonth->copy()->endOfMonth();
        $isMomMonthEnd = $momSelectedDate->day === $momSelectedDate->daysInMonth;
        $momEndPrevMonthPartial = $isMomMonthEnd
            ? $momEndPrevMonthFull->copy()
            : $momStartPrevMonth->copy()
                ->day(min($momSelectedDate->day, $momEndPrevMonthFull->day))
                ->endOfDay();
        $validityMom = null;
        if (in_array($request->header('X-Surya-Card','full'), ['full','validity-mom'], true)) {
            $latestValidityMonth = $fairCutoffThisMonth->format('Y-m');
            $period = $request->validate([
                'validity_month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.$latestValidityMonth],
            ])['validity_month'] ?? $latestValidityMonth;
            $validityCutoff = $period === $latestValidityMonth
                ? $fairCutoffThisMonth->copy()->endOfDay()
                : Carbon::createFromFormat('!Y-m', $period)->endOfMonth();
            $validityPrevious = $validityCutoff->copy()->subMonthNoOverflow();
            if ($validityCutoff->isLastOfMonth()) {
                $validityPrevious->endOfMonth();
            }
            $validityMom = app(\App\Services\ValidityMom::class)->data($request, $validityCutoff, $validityPrevious, $applyFilter);
            $validityMom['latestMonth'] = $latestValidityMonth;
            if ($request->header('X-Surya-Card') === 'validity-mom') return $validityMom;
        }
        $momStartM2Month = $momSelectedDate->copy()->subMonthsNoOverflow(2)->startOfMonth();
        $momEndM2MonthFull = $momStartM2Month->copy()->endOfMonth();
        $momEndM2MonthPartial = $isMomMonthEnd
            ? $momEndM2MonthFull->copy()
            : $momStartM2Month->copy()
                ->day(min($momSelectedDate->day, $momEndM2MonthFull->day))
                ->endOfDay();

        $startThisMonth = $currentDate->copy()->startOfMonth();
        $endThisMonth = $currentDate->copy(); // Dipakai untuk akumulasi total (Sales Bulan Ini, Pie, dll)

        /* ================= FAIR GLOBAL CUTOFF (MoM 16 vs 16) ================= */
        $cutoffDay = $fairCutoffThisMonth->day;

        /* ================= PREV MONTH TIME RANGE (M-1) ================= */
        $startPrevMonth = $currentDate->copy()->subMonth()->startOfMonth();
        $endPrevMonthFull = $currentDate->copy()->subMonth()->endOfMonth();
        $endPrevMonthPartial = $startPrevMonth->copy()->addDays($cutoffDay - 1);

        /* ================= TWO MONTHS AGO TIME RANGE (M-2) ================= */
        $startM2Month = $currentDate->copy()->subMonths(2)->startOfMonth();
        $endM2MonthFull = $currentDate->copy()->subMonths(2)->endOfMonth();
        $endM2MonthPartial = $startM2Month->copy()->addDays($cutoffDay - 1);

        /* ================= TAP ACTIVITY ================= */
        $tapMasuk = DB::table('masuksf')
            ->selectRaw('idtap, MAX(tgl) AS last_masuk')
            ->groupBy('idtap');
        $applyFilter($tapMasuk);
        $tapMasuk = $tapMasuk->pluck('last_masuk', 'idtap');

        [$legacyActivity, $mobileActivity] = $this->salesSources();
        foreach ([$legacyActivity, $mobileActivity] as $activity) {
            $activity->select('idtap')->selectRaw('MAX(tgl) AS tgl')->groupBy('idtap');
        }
        $tapKeluar = DB::query()->fromSub($legacyActivity->unionAll($mobileActivity), 'sales_activity')
            ->selectRaw('idtap, MAX(tgl) AS last_keluar')
            ->groupBy('idtap');
        $applyFilter($tapKeluar);
        $tapKeluar = $tapKeluar->pluck('last_keluar', 'idtap');

        // Sumber dan cakupannya sama dengan $tapKeluar, jadi tidak perlu scan UNION
        // penjualan sekali lagi hanya untuk mengambil daftar TAP.
        $tapList = $tapKeluar->keys()->sort()->values();

        /* ================= KPI ================= */
        $qSalesBulanIni = $this->combinedSalesQuery($startThisMonth, $fairCutoffThisMonth->copy()->endOfDay())->whereBetween('tgl', [$startThisMonth, $fairCutoffThisMonth->copy()->endOfDay()]);
        $applyFilter($qSalesBulanIni);
        $salesBulanIni = $qSalesBulanIni->sum('qty');

        $qSalesPrev = $this->combinedSalesQuery($startPrevMonth, $endPrevMonthPartial)->whereBetween('tgl', [$startPrevMonth, $endPrevMonthPartial]);
        $applyFilter($qSalesPrev);
        $salesPrev = $qSalesPrev->sum('qty');

        $mom = $salesPrev > 0
            ? (($salesBulanIni - $salesPrev) / $salesPrev) * 100
            : 0;

        /* ================= CLUSTER SUMMARY ================= */
        $clusterMap = [
            'dumai_bengkalis' => ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING'],
            'rokan_hilir' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
        ];

        /* ================= MoM PER SF ================= */
        $buildMomSfSource = function (string $table) use (
            $applyFilter, $momStartThisMonth, $momSelectedDate,
            $momStartPrevMonth, $momEndPrevMonthPartial,
            $momStartM2Month, $momEndM2MonthPartial
        ) {
            $sfColumn = $table === 'mobile_penjualan'
                ? DB::raw('COALESCE(owner_idsf, idsf)')
                : 'idsf';
            $sfSelect = $table === 'mobile_penjualan'
                ? 'COALESCE(owner_idsf, idsf) AS idsf'
                : 'idsf';
            $query = DB::table($table)
                ->whereBetween('tgl', [$momStartM2Month, $momSelectedDate])
                ->selectRaw("{$sfSelect},
                    SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS curr_qty,
                    SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_qty,
                    SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS m2_qty", [
                    $momStartThisMonth, $momSelectedDate,
                    $momStartPrevMonth, $momEndPrevMonthPartial,
                    $momStartM2Month, $momEndM2MonthPartial,
                ])
                ->groupBy($sfColumn);
            if ($table === 'mobile_penjualan') {
                $query->where('status', 'approved');
            }
            if ($table === 'mobile_penjualan') \App\Support\SalesSource::excludePostedMobile($query);
            $applyFilter($query);

            return $query->get()->keyBy('idsf');
        };

        $legacyMomSf = $buildMomSfSource('keluarsf');
        $mobileMomSf = $buildMomSfSource('mobile_penjualan');
        $sfRoster = DB::table('idsf')->select('idtap', 'idsf', 'namasf');
        $applyFilter($sfRoster);
        $momSf = $sfRoster->get()
            ->map(function ($r) use ($legacyMomSf, $mobileMomSf) {
                $legacy = $legacyMomSf->get($r->idsf);
                $mobile = $mobileMomSf->get($r->idsf);
                $r->curr_qty = (int) ($legacy->curr_qty ?? 0) + (int) ($mobile->curr_qty ?? 0);
                $r->prev_qty = (int) ($legacy->prev_qty ?? 0) + (int) ($mobile->prev_qty ?? 0);
                $r->m2_qty = (int) ($legacy->m2_qty ?? 0) + (int) ($mobile->m2_qty ?? 0);
                $r->mom = $r->prev_qty > 0
                    ? (($r->curr_qty - $r->prev_qty) / $r->prev_qty) * 100
                    : 0;
                $r->mom_m2 = $r->m2_qty > 0
                    ? (($r->curr_qty - $r->m2_qty) / $r->m2_qty) * 100
                    : 0;
                return $r;
            });

        /* ================= TOP SF ================= */
        $topGrowth = $momSf
            ->filter(fn($r) => Str::startsWith($r->idsf, 'SF') && $r->mom > 0)
            ->sortByDesc('mom')
            ->take(5)
            ->values();

        $topDrop = $momSf
            ->filter(fn($r) => Str::startsWith($r->idsf, 'SF') && $r->mom < 0)
            ->sortBy('mom')
            ->take(5)
            ->values();

        /* ================= COLLAPSE SELURUH PETUGAS BY TAP ================= */
        $sfByTap = $momSf
            ->groupBy('idtap')
            ->map(function ($rows) {
                $isUnmapped = fn ($sf) => preg_match('/^N\/A(?:\s|$)/i', trim((string) $sf->namasf)) === 1;
                $unmapped = $rows->filter($isUnmapped);
                $displayRows = $rows->reject($isUnmapped)
                    ->map(function ($sf) {
                        $sf->idsfs = [$sf->idsf];
                        return $sf;
                    });

                if ($unmapped->isNotEmpty()) {
                    $displayRows->push((object) [
                        'namasf' => 'N/A',
                        'idsfs' => $unmapped->pluck('idsf')->values()->all(),
                    ]);
                }

                return $displayRows->sortBy('namasf')->values();
            });

        /* ================= NEW: MATRIX TAHUNAN PER TAP ================= */
        $selectedYear = (int) $request->query('year', date('Y'));
        if ($selectedYear < 2023 || $selectedYear > (int) date('Y')) {
            $selectedYear = (int) date('Y');
        }
        $salesYear = (int) $request->query('sales_year', date('Y'));
        if ($salesYear < 2023 || $salesYear > (int) date('Y')) {
            $salesYear = (int) date('Y');
        }
        $salesView = $request->query('sales_view') === 'chart' ? 'chart' : 'table';
        $salesPeriod = $request->query('sales_period') === 'annual' ? 'annual' : 'monthly';
        $productFilterOptions = ['pv_all', 'pv_reg', 'pv_byu', 'sa_all', 'sa_simpati', 'sa_byu'];
        $distributionSalesProduct = (string) $request->query('distribution_sales_product', 'pv_all');
        if (!in_array($distributionSalesProduct, $productFilterOptions, true)) $distributionSalesProduct = 'pv_all';
        $distributionClusters = [
            'dumai_bengkalis' => ['label' => 'Dumai & Bengkalis', 'taps' => ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING']],
            'rokan_hilir' => ['label' => 'Rokan Hilir', 'taps' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG']],
        ];
        $userTapScope = strtoupper(trim((string) $idtap));
        $allowedDistributionTaps = DB::table('idsf')->whereNotNull('idtap')->distinct()->orderBy('idtap')->pluck('idtap')
            ->map(fn ($tap) => strtoupper(trim((string) $tap)))->filter()->unique()->values();
        if ($userTapScope === 'CLUSTER_DUMAI') {
            $allowedDistributionTaps = $allowedDistributionTaps->intersect($distributionClusters['dumai_bengkalis']['taps'])->values();
        } elseif ($userTapScope === 'CLUSTER_ROHIL') {
            $allowedDistributionTaps = $allowedDistributionTaps->intersect($distributionClusters['rokan_hilir']['taps'])->values();
        } elseif (! in_array($userTapScope, ['SBP_DUMAI', 'ALL TAP'], true)) {
            $allowedDistributionTaps = $allowedDistributionTaps->contains($userTapScope) ? collect([$userTapScope]) : collect();
        }
        $allowedDistributionClusters = collect($distributionClusters)->filter(fn ($cluster) => collect($cluster['taps'])->intersect($allowedDistributionTaps)->isNotEmpty());
        $distributionSalesCluster = (string) $request->query('distribution_sales_cluster', 'all');
        if (! in_array($userTapScope, ['SBP_DUMAI', 'ALL TAP'], true)) {
            $distributionSalesCluster = $userTapScope === 'CLUSTER_ROHIL' ? 'rokan_hilir' : ($userTapScope === 'CLUSTER_DUMAI' ? 'dumai_bengkalis' : 'all');
        } elseif ($distributionSalesCluster !== 'all' && ! $allowedDistributionClusters->has($distributionSalesCluster)) {
            $distributionSalesCluster = 'all';
        }
        $distributionSalesTaps = $allowedDistributionTaps;
        if ($distributionSalesCluster !== 'all') {
            $distributionSalesTaps = $distributionSalesTaps->intersect($distributionClusters[$distributionSalesCluster]['taps'])->values();
        }
        $distributionSalesTap = strtoupper(trim((string) $request->query('distribution_sales_tap', 'all')));
        if ($distributionSalesTap !== 'all' && ! $distributionSalesTaps->contains($distributionSalesTap)) $distributionSalesTap = 'all';
        $momProductFilter = strtolower((string) $request->query('mom_product', 'pv_all'));
        if (!in_array($momProductFilter, $productFilterOptions, true)) $momProductFilter = 'pv_all';
        $salesProductFilter = strtolower((string) $request->query('sales_product', 'pv_all'));
        $injectProductFilter = strtolower((string) $request->query('inject_product', 'pv_all'));
        // Legacy value "all" must remain ALL PV, never an unfiltered sales table.
        if ($salesProductFilter === 'all') $salesProductFilter = 'pv_all';
        if ($injectProductFilter === 'all') $injectProductFilter = 'pv_all';
        if (!in_array($salesProductFilter, $productFilterOptions, true)) $salesProductFilter = 'pv_all';
        if (!in_array($injectProductFilter, $productFilterOptions, true)) $injectProductFilter = 'pv_all';

        $applyProductFilter = function ($query, string $table, string $filter) {
            \App\Support\DenomGrouping::filterTransactions($query, $table, $filter);
        };

        $chartKind = $request->header('X-Surya-Card');
        $pieSales = collect();
        $pieDenoms = collect();
        if ($chartKind !== 'mom') {
            if (! str_starts_with((string) $chartKind, 'distribution-') || $chartKind === 'distribution-sales') {
                $denomQuery = $this->combinedSalesQuery($momStartThisMonth, $momSelectedDate)
                    ->join('denom as distribution_denom', 'combined_sales.iddenom', '=', 'distribution_denom.iddenom')
                    ->whereBetween('combined_sales.tgl', [$momStartThisMonth, $momSelectedDate])
                    ->selectRaw('distribution_denom.iddenom, distribution_denom.group_name, distribution_denom.denom AS denom_name, SUM(combined_sales.qty) AS total')
                    ->groupBy('distribution_denom.iddenom', 'distribution_denom.group_name', 'distribution_denom.denom')
                    ->orderByDesc('total')->orderBy('distribution_denom.denom');
                $applyFilter($denomQuery, 'combined_sales.idtap');
                if ($distributionSalesCluster !== 'all') {
                    $denomQuery->whereIn('combined_sales.idtap', $distributionClusters[$distributionSalesCluster]['taps']);
                }
                if ($distributionSalesTap !== 'all') {
                    $denomQuery->where('combined_sales.idtap', $distributionSalesTap);
                }
                $applyProductFilter($denomQuery, 'combined_sales', $distributionSalesProduct);
                $denomRows = $denomQuery->get();
                $pieDenoms = $denomRows->sortByDesc('total')->take(10)->values();
                $pieSales = $denomRows->groupBy('group_name')
                    ->map(fn ($rows, $label) => (object) ['group_name' => $label, 'total' => $rows->sum('total')])
                    ->sortByDesc('total')->values();
            }
            if ($chartKind === 'distribution-sales') {
                return [
                    'labels' => $pieSales->pluck('group_name'),
                    'values' => $pieSales->pluck('total'),
                    'denom_labels' => $pieDenoms->pluck('denom_name'),
                    'denom_values' => $pieDenoms->pluck('total'),
                    'cutoff' => $momSelectedDate->toDateString(),
                    'cluster' => $distributionSalesCluster,
                    'tap' => $distributionSalesTap,
                ];
            }
        }

        // Use the exact historical balance and visible denominations from Stock Gudang.
        $stockSnapshot = app(sisaStockController::class)->data(new Request([
            'date' => $momSelectedDate->toDateString(), 'mode' => 'all',
        ]), true);
        $stockDenoms = $stockSnapshot['denoms'];
        $matchesStockProduct = static function ($denom, string $filter): bool {
            $isSa = StockProduct::isSa($denom);
            $isByu = $denom->product_variant === 'BYU';
            $isSaByu = $denom->product_variant === 'BYU';
            return match ($filter) {
                'pv_all' => !$isSa,
                'pv_reg' => !$isSa && $denom->product_variant === 'REGULER',
                'pv_byu' => !$isSa && $isByu,
                'sa_all' => $isSa,
                'sa_simpati' => $isSa && !$isSaByu,
                'sa_byu' => $isSa && $isSaByu,
                default => false,
            };
        };
        $selectedStockDenoms = $stockDenoms->filter(fn ($d) => $matchesStockProduct($d, $momProductFilter));
        $stockGudangByTap = $stockSnapshot['rows']->mapWithKeys(function ($row) use ($selectedStockDenoms) {
            return [$row['idtap'] => $selectedStockDenoms->sum(fn ($d) => (int) ($row[$d->iddenom] ?? 0))];
        });
        $stockTotals = ['pv_segel'=>0, 'pv_inject'=>0, 'sa_segel'=>0, 'sa_inject'=>0];
        foreach ($stockDenoms as $denom) {
            $family = StockProduct::isSa($denom) ? 'sa' : 'pv';
            $sealed = StockProduct::isSealed($denom);
            $stockTotals[$family.'_'.($sealed ? 'segel' : 'inject')] += $stockSnapshot['rows']->sum(fn ($row) => (int) ($row[$denom->iddenom] ?? 0));
        }
        $stokSegel = $stockTotals['pv_segel'];
        $stokInject = $stockTotals['pv_inject'];
        $stokSaSegel = $stockTotals['sa_segel'];
        $stokSaInject = $stockTotals['sa_inject'];

        $qMomTapSales = $this->combinedSalesQuery($momStartPrevMonth, $momSelectedDate)
            ->whereBetween('tgl', [$momStartPrevMonth, $momSelectedDate])
            ->selectRaw('idtap,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS curr_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_partial_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_full_qty', [
                $momStartThisMonth, $momSelectedDate,
                $momStartPrevMonth, $momEndPrevMonthPartial,
                $momStartPrevMonth, $momEndPrevMonthFull,
            ])
            ->groupBy('idtap');
        $applyFilter($qMomTapSales);
        $qMomSelectedProduct = clone $qMomTapSales;
        $applyProductFilter($qMomTapSales, 'combined_sales', 'pv_all');
        $momTapSales = $qMomTapSales->get()->map(function ($row) {
            $row->mom = $row->prev_partial_qty > 0
                ? (($row->curr_qty - $row->prev_partial_qty) / $row->prev_partial_qty) * 100
                : 0;
            return $row;
        });
        // Satu sumber angka untuk card PV, tabel per-TAP, dan Grand Total MoM.
        $salesBulanIniPv = (int) $momTapSales->sum('curr_qty');
        $momPvPrevious = (int) $momTapSales->sum('prev_partial_qty');
        $momPv = $momPvPrevious > 0
            ? (($salesBulanIniPv - $momPvPrevious) / $momPvPrevious) * 100
            : 0;

        $salesBulanIniSa = 0;
        $momSaPrevious = 0;
        if ($request->header('X-Surya-Card') !== 'mom') {
            $saSales = $this->combinedSalesQuery($momStartPrevMonth, $momSelectedDate);
            $applyFilter($saSales);
            $applyProductFilter($saSales, 'combined_sales', 'sa_all');
            $saTotals = $saSales->selectRaw(
                'SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS current_qty,
                 SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS previous_qty',
                [$momStartThisMonth, $momSelectedDate, $momStartPrevMonth, $momEndPrevMonthPartial]
            )->first();
            $salesBulanIniSa = (int) $saTotals->current_qty;
            $momSaPrevious = (int) $saTotals->previous_qty;
        }
        $momSa = $momSaPrevious > 0 ? (($salesBulanIniSa - $momSaPrevious) / $momSaPrevious) * 100 : 0;

        $momClusterSales = [];
        $momClusterSalesRows = [];
        foreach ($clusterMap as $key => $taps) {
            $clusterSales = $momTapSales->whereIn('idtap', $taps);
            $currQty = (int) $clusterSales->sum('curr_qty');
            $prevQty = (int) $clusterSales->sum('prev_partial_qty');
            $prevFullQty = (int) $clusterSales->sum('prev_full_qty');
            $momClusterSales[$key] = $prevQty > 0
                ? (($currQty - $prevQty) / $prevQty) * 100
                : 0;
            $momClusterSalesRows[$key] = (object) [
                'curr_qty' => $currQty,
                'prev_partial_qty' => $prevQty,
                'prev_full_qty' => $prevFullQty,
                'mom' => $momClusterSales[$key],
            ];
        }

        // Use the same MoM dataset as the existing cards; rank by absolute gap.
        $salesExceptions = $momTapSales
            ->map(function ($row) {
                $row->gap = (int) $row->curr_qty - (int) $row->prev_partial_qty;
                return $row;
            })
            ->filter(fn ($row) => $row->gap < 0)
            ->sortBy('gap')
            ->take(5)
            ->values()
            ->map(fn ($row) => [
                'label' => (string) $row->idtap,
                'gap' => (int) $row->gap,
                'current' => (int) $row->curr_qty,
                'previous' => (int) $row->prev_partial_qty,
                'mom' => $row->prev_partial_qty > 0
                    ? (($row->curr_qty - $row->prev_partial_qty) / $row->prev_partial_qty) * 100
                    : null,
            ])->all();

        $dashboardDataMeta = [
            'sales_source' => 'keluarsf + mobile_penjualan approved',
            'scope' => strtoupper(trim((string) session('idtap'))),
            'unit' => 'unit',
            'cutoff' => $fairCutoffThisMonth->toDateString(),
        ];
        $applyProductFilter($qMomSelectedProduct, 'combined_sales', $momProductFilter);
        $momProductRows = $momProductFilter === 'pv_all' ? $momTapSales : $qMomSelectedProduct->get()->map(function ($row) {
            $row->mom = $row->prev_partial_qty > 0 ? (($row->curr_qty - $row->prev_partial_qty) / $row->prev_partial_qty) * 100 : 0;
            return $row;
        });
        $momProductClusters = [];
        foreach ($clusterMap as $key => $taps) {
            $rows = $momProductRows->whereIn('idtap', $taps);
            $curr = (int) $rows->sum('curr_qty');
            $prev = (int) $rows->sum('prev_partial_qty');
            $momProductClusters[$key] = (object) [
                'curr_qty' => $curr, 'prev_partial_qty' => $prev,
                'prev_full_qty' => (int) $rows->sum('prev_full_qty'),
                'mom' => $prev > 0 ? (($curr - $prev) / $prev) * 100 : 0,
            ];
        }
        $momSfQuery = $this->combinedSalesQuery($momStartPrevMonth, $momSelectedDate)
            ->whereBetween('tgl', [$momStartPrevMonth, $momSelectedDate])
            ->selectRaw('idsf, SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS curr_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_full_qty', [
                $momStartThisMonth, $momSelectedDate, $momStartPrevMonth, $momEndPrevMonthPartial,
                $momStartPrevMonth, $momEndPrevMonthFull,
            ])->groupBy('idsf');
        $applyFilter($momSfQuery);
        $applyProductFilter($momSfQuery, 'combined_sales', $momProductFilter);
        $momSfTotals = $momSfQuery->get()->keyBy('idsf');
        $sfStocks = $stockSnapshot['sf_rows']->mapWithKeys(function ($row) use ($selectedStockDenoms) {
            return [$row['idsf'] => $selectedStockDenoms->sum(fn ($d) => (int) ($row[$d->iddenom] ?? 0))];
        });
        $momProductSfByTap = $momSf->map(function ($sf) use ($momSfTotals, $sfStocks, $momSelectedDate) {
            $row = clone $sf;
            $totals = $momSfTotals->get($sf->idsf);
            $row->curr_qty = (int) ($totals->curr_qty ?? 0);
            $row->prev_qty = (int) ($totals->prev_qty ?? 0);
            $row->prev_full_qty = (int) ($totals->prev_full_qty ?? 0);
            $row->daily_st = $row->curr_qty / max(1, $momSelectedDate->day);
            $row->stock_qty = (float) ($sfStocks[$sf->idsf] ?? 0);
            $row->stock_days = $row->daily_st > 0 ? $row->stock_qty / $row->daily_st : null;
            $row->mom = $row->prev_qty > 0 ? (($row->curr_qty - $row->prev_qty) / $row->prev_qty) * 100 : 0;
            return $row;
        })->groupBy('idtap');

        $annualCutoff = $request->query('sales_annual_cutoff', 'full');
        if ($annualCutoff !== 'full' && (! ctype_digit((string) $annualCutoff) || (int) $annualCutoff < 1 || (int) $annualCutoff > 12)) {
            $annualCutoff = 'full';
        }
        // Product changes only need the MoM card: skip annual, matrix, validity,
        // inject and chart datasets that are otherwise computed below.
        if ($request->header('X-Surya-Card') === 'mom') {
            return compact('momProductFilter', 'momProductRows', 'momProductClusters',
                'momProductSfByTap', 'stockGudangByTap', 'momSelectedDate',
                'momEndPrevMonthPartial', 'fairCutoffThisMonth', 'salesProductFilter',
                'injectProductFilter', 'selectedYear', 'salesYear', 'salesView',
                'salesPeriod', 'annualCutoff', 'mode');
        }
        if ($salesPeriod === 'annual') {
            $salesYear = (int) date('Y');
        }

        $salesStart = Carbon::create($salesYear, 1, 1)->startOfDay();
        $salesEnd = $salesYear === $currentDate->year
            ? $momSelectedDate
            : $salesStart->copy()->endOfYear();
        [$legacyMonthly, $mobileMonthly] = $this->salesSources($salesStart, $salesEnd);
        foreach ([$legacyMonthly, $mobileMonthly] as $monthly) {
            $applyProductFilter($monthly, $monthly->from, $salesProductFilter);
            $monthly->select('idtap', 'iddenom')
                ->selectRaw('MONTH(tgl) AS bulan, SUM(qty) AS total')
                ->groupBy('idtap', 'iddenom', DB::raw('MONTH(tgl)'));
        }
        $monthlyTotals = DB::query()->fromSub($legacyMonthly->unionAll($mobileMonthly), 'monthly_sales')
            ->select('idtap', 'iddenom', 'bulan')->selectRaw('SUM(total) AS total')
            ->groupBy('idtap', 'iddenom', 'bulan')->get();

        $matrixSales = array_fill_keys($tapList->all(), array_fill(1, 12, 0));
        foreach ($monthlyTotals as $row) {
            $matrixSales[$row->idtap][$row->bulan] += $row->total;
        }
        // ALL PV bulan berjalan harus identik dengan dataset MoM bawah (cutoff yang sama).
        if ($salesProductFilter === 'pv_all' && $salesYear === $currentDate->year) {
            foreach ($tapList as $tap) {
                $momRow = $momTapSales->firstWhere('idtap', $tap);
                $matrixSales[$tap][$currentDate->month] = (int) ($momRow->curr_qty ?? 0);
            }
        }

        // Add a fair MTD comparison for the month immediately before the active
        // MTD month (e.g. Oct 1–23 vs Sep 1–23 while November is in progress).
        $previousMtdMonth = $momSelectedDate->copy()->subMonthNoOverflow();
        $previousMtdBaseMonth = $previousMtdMonth->copy()->subMonthNoOverflow();
        $previousMtdMonthStart = $previousMtdMonth->copy()->startOfMonth();
        $previousMtdMonthEnd = $previousMtdMonthStart->copy()
            ->day(min($momSelectedDate->day, $previousMtdMonth->daysInMonth))
            ->endOfDay();
        $previousMtdBaseStart = $previousMtdBaseMonth->copy()->startOfMonth();
        $previousMtdBaseEnd = $previousMtdBaseStart->copy()
            ->day(min($momSelectedDate->day, $previousMtdBaseMonth->daysInMonth))
            ->endOfDay();
        $previousMtdComparisonQuery = $this->combinedSalesQuery($previousMtdBaseStart, $previousMtdMonthEnd)
            ->whereBetween('tgl', [$previousMtdBaseStart, $previousMtdMonthEnd])
            ->selectRaw('idtap, idsf,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS current_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS previous_qty', [
                $previousMtdMonthStart, $previousMtdMonthEnd,
                $previousMtdBaseStart, $previousMtdBaseEnd,
            ])
            ->groupBy('idtap', 'idsf');
        $applyFilter($previousMtdComparisonQuery);
        $applyProductFilter($previousMtdComparisonQuery, 'combined_sales', $salesProductFilter);
        $previousMtdComparisonByTap = [];
        $previousMtdComparisonBySf = [];
        foreach ($previousMtdComparisonQuery->get() as $row) {
            $previousMtdComparisonByTap[$row->idtap]['current'] = ($previousMtdComparisonByTap[$row->idtap]['current'] ?? 0) + (int) $row->current_qty;
            $previousMtdComparisonByTap[$row->idtap]['previous'] = ($previousMtdComparisonByTap[$row->idtap]['previous'] ?? 0) + (int) $row->previous_qty;
            $previousMtdComparisonBySf[$row->idtap][$row->idsf] = [
                'current' => (int) $row->current_qty,
                'previous' => (int) $row->previous_qty,
            ];
        }

        /* ================= SALES TAHUNAN PER TAP ================= */
        $annualSales = [];
        $annualCurrentYtdSales = [];
        $annualPeriodComparisons = [];
        $annualComparisonMonth = null;
        $annualComparisonDate = null;
        if ($salesPeriod === 'annual') {
            $annualSalesData = DB::table('keluarsf')
                ->selectRaw('idtap, YEAR(tgl) as tahun, SUM(qty) as total')
                ->whereBetween(DB::raw('YEAR(tgl)'), [2024, $salesYear])
                ->groupBy('idtap', DB::raw('YEAR(tgl)'));
            if ($annualCutoff !== 'full') {
                $annualSalesData->whereMonth('tgl', '<=', (int) $annualCutoff);
            }
            $applyFilter($annualSalesData);
            $applyProductFilter($annualSalesData, 'keluarsf', $salesProductFilter);

            $annualSales = [];
            foreach ($tapList as $tap) {
                $annualSales[$tap] = [];
            }
            foreach ($annualSalesData->get() as $row) {
                $annualSales[$row->idtap][(int) $row->tahun] = (int) $row->total;
            }

            /*
             * Fair cutoff: ambil tanggal input terakhir masing-masing TAP, lalu pilih
             * yang paling rendah. Contoh 7 TAP tanggal 18 dan 1 TAP tanggal 17 => 17.
             */
            $annualComparisonYear = (int) date('Y');
            $annualComparisonMonth = $annualCutoff === 'full'
                ? (int) $currentDate->month
                : (int) $annualCutoff;
            $annualTapLatestDates = DB::table('keluarsf')
                ->selectRaw('idtap, MAX(tgl) AS last_input')
                ->whereYear('tgl', $annualComparisonYear)
                ->whereMonth('tgl', $annualComparisonMonth)
                ->groupBy('idtap');
            $applyFilter($annualTapLatestDates);
            $applyProductFilter($annualTapLatestDates, 'keluarsf', $salesProductFilter);
            $annualLowestLatestDate = $annualTapLatestDates->pluck('last_input')->filter()->min();
            $annualComparisonDate = $annualLowestLatestDate
                ? Carbon::parse($annualLowestLatestDate)->endOfDay()
                : Carbon::create($annualComparisonYear, $annualComparisonMonth, 1)->endOfMonth()->endOfDay();
            $annualComparisonDay = (int) $annualComparisonDate->day;

            /* YTD setiap tahun memakai bulan dan hari cutoff yang sama. */
            $annualCurrentYtdSales = [];
            foreach ($tapList as $tap) {
                $annualCurrentYtdSales[$tap] = [];
            }
            $annualCurrentYtdQuery = DB::table('keluarsf')
                ->selectRaw('idtap, YEAR(tgl) as tahun, SUM(qty) as total')
                ->whereBetween(DB::raw('YEAR(tgl)'), [2024, $annualComparisonYear])
                ->where(function ($query) use ($annualComparisonMonth, $annualComparisonDay) {
                    $query->whereMonth('tgl', '<', $annualComparisonMonth)
                        ->orWhere(function ($monthQuery) use ($annualComparisonMonth, $annualComparisonDay) {
                            $monthQuery->whereMonth('tgl', $annualComparisonMonth)
                                ->whereDay('tgl', '<=', $annualComparisonDay);
                        });
                })
                ->groupBy('idtap', DB::raw('YEAR(tgl)'));
            $applyFilter($annualCurrentYtdQuery);
            $applyProductFilter($annualCurrentYtdQuery, 'keluarsf', $salesProductFilter);
            foreach ($annualCurrentYtdQuery->get() as $row) {
                $annualCurrentYtdSales[$row->idtap][(int) $row->tahun] = (int) $row->total;
            }

            $annualPeriodComparisons = [];
            if ($annualComparisonMonth >= 1) {
                $comparisonMonth = $annualComparisonMonth;
                $comparisonYear = $annualComparisonYear;
                $previousComparisonDate = Carbon::create($comparisonYear, $comparisonMonth, 1)->subMonth();
                $currentPeriodStart = Carbon::create($comparisonYear, $comparisonMonth, 1)->startOfDay();
                $currentPeriodEnd = $annualComparisonDate->copy();
                $previousYearStart = $currentPeriodStart->copy()->subYear();
                $previousYearEnd = $previousYearStart->copy()
                    ->day(min($annualComparisonDay, $previousYearStart->daysInMonth))
                    ->endOfDay();
                $previousMonthStart = $previousComparisonDate->copy()->startOfMonth();
                $previousMonthEnd = $previousMonthStart->copy()
                    ->day(min($annualComparisonDay, $previousMonthStart->daysInMonth))
                    ->endOfDay();
                $comparisonQuery = DB::table('keluarsf')
                    ->whereBetween('tgl', [$previousYearStart, $currentPeriodEnd])
                    ->selectRaw('idtap,
                        SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS current_month,
                        SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS previous_year_month,
                        SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS previous_month', [
                        $currentPeriodStart, $currentPeriodEnd,
                        $previousYearStart, $previousYearEnd,
                        $previousMonthStart, $previousMonthEnd,
                    ])
                    ->groupBy('idtap');
                $applyFilter($comparisonQuery);
                $applyProductFilter($comparisonQuery, 'keluarsf', $salesProductFilter);
                foreach ($comparisonQuery->get() as $row) {
                    $annualPeriodComparisons[$row->idtap] = [
                        'current_month' => (int) $row->current_month,
                        'previous_year_month' => (int) $row->previous_year_month,
                        'previous_month' => (int) $row->previous_month,
                    ];
                }
            }
        }

        /* ================= NEW: PREV YEAR DECEMBER FOR JAN MoM ================= */
        $prevDecSalesData = DB::table('keluarsf')
            ->selectRaw('idtap, SUM(qty) as total')
            ->whereBetween('tgl', [Carbon::create($salesYear - 1, 12, 1)->startOfDay(), Carbon::create($salesYear - 1, 12, 31)->endOfDay()])
            ->groupBy('idtap');
        $applyFilter($prevDecSalesData);
        $applyProductFilter($prevDecSalesData, 'keluarsf', $salesProductFilter);
        $prevDecSales = $prevDecSalesData->pluck('total', 'idtap');

        $prevDecInjectData = DB::table('injectvf')
            ->selectRaw('idtap, SUM(qty) as total')
            ->whereBetween('tgl', [Carbon::create($selectedYear - 1, 12, 1)->startOfDay(), Carbon::create($selectedYear - 1, 12, 31)->endOfDay()])
            ->groupBy('idtap');
        $applyFilter($prevDecInjectData);
        $applyProductFilter($prevDecInjectData, 'injectvf', $injectProductFilter);
        $prevDecInject = $prevDecInjectData->pluck('total', 'idtap');

        /* ================= NEW: MoM INJECT PER TAP (FAIR CUTOFF) ================= */
        $qMomTapInject = DB::table('injectvf')
            ->whereBetween('tgl', [$startPrevMonth, $fairCutoffThisMonth])
            ->selectRaw("
                idtap,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS curr_qty,
                SUM(CASE WHEN tgl BETWEEN ? AND ? THEN qty ELSE 0 END) AS prev_partial_qty
            ", [
                $startThisMonth,
                $fairCutoffThisMonth,
                $startPrevMonth,
                $endPrevMonthPartial
            ])
            ->groupBy('idtap')
            ->orderBy('idtap');
        $applyFilter($qMomTapInject);
        $applyProductFilter($qMomTapInject, 'injectvf', $injectProductFilter);
        $momTapInjectRows = $qMomTapInject->get();
        $momTapInject = $momTapInjectRows
            ->mapWithKeys(function ($r) {
                $mom = $r->prev_partial_qty > 0
                    ? (($r->curr_qty - $r->prev_partial_qty) / $r->prev_partial_qty) * 100
                    : 0;
                return [$r->idtap => $mom];
            });

        /* ================= NEW: MATRIX TAHUNAN INJECT PV PER TAP ================= */
        $qMatrixInjectData = DB::table('injectvf')
            ->selectRaw('idtap, MONTH(tgl) as bulan, SUM(qty) as total')
            ->whereBetween('tgl', [Carbon::create($selectedYear, 1, 1)->startOfDay(), Carbon::create($selectedYear, 12, 31)->endOfDay()])
            ->groupBy('idtap', DB::raw('MONTH(tgl)'));
        $applyFilter($qMatrixInjectData);
        $applyProductFilter($qMatrixInjectData, 'injectvf', $injectProductFilter);
        $matrixInjectData = $qMatrixInjectData->get();

        $matrixInject = [];
        foreach ($tapList as $tap) {
            $matrixInject[$tap] = array_fill(1, 12, 0); // isi 0 untuk 12 bln
        }
        foreach ($matrixInjectData as $row) {
            $matrixInject[$row->idtap][$row->bulan] = $row->total;
        }

        /* ================= NEW: MATRIX TAHUNAN PER SF ================= */
        // Detail SF uses the same posted + unposted-mobile sources and cutoff as TAP totals.
        $qMatrixSalesSfData = $this->combinedSalesQuery($salesStart, $salesEnd)
            ->selectRaw('idtap, idsf, MONTH(tgl) as bulan, SUM(qty) as total')
            ->groupBy('idtap', 'idsf', DB::raw('MONTH(tgl)'));
        $applyProductFilter($qMatrixSalesSfData, 'combined_sales', $salesProductFilter);
        $matrixSalesSfResults = $qMatrixSalesSfData->get();

        $matrixSalesSf = [];
        foreach ($matrixSalesSfResults as $row) {
            $matrixSalesSf[$row->idtap][$row->idsf][$row->bulan] = (int) $row->total;
        }

        /* ================= NEW: VALIDITY MATRIX FOR HEATMAP EXPANSION ================= */
        $validityGroups = ['SEGEL', 'UNLIMITED 6 JAM', 'UNLIMITED 12 JAM', 'UNLIMITED 24 JAM', 'UNLIMITED 48 JAM', '1 HARI', '2 HARI', '3 HARI', '5 HARI', '7 HARI', '14 HARI', '28 HARI', '30 HARI', 'VOICE'];

        $fetchValidityMatrix = function ($data, $table, $year, $productFilter) use ($validityGroups, $applyFilter, $applyProductFilter) {
            $isSa = str_starts_with($productFilter, 'sa_');
            $detailColumn = $isSa ? 'denom.denom' : 'denom.group_name';
            $data->join('denom', $table . '.iddenom', '=', 'denom.iddenom')
                ->selectRaw("{$table}.idtap, {$detailColumn} as detail_label, MONTH({$table}.tgl) as bulan, SUM({$table}.qty) as total")
                ->whereBetween($table . '.tgl', [Carbon::create($year, 1, 1)->startOfDay(), Carbon::create($year, 12, 31)->endOfDay()])
                ->groupBy($table . '.idtap', $detailColumn, DB::raw("MONTH({$table}.tgl)"));
            if (! $isSa) {
                $data->whereIn('denom.group_name', $validityGroups);
            }
            $applyFilter($data, $table . '.idtap');
            $applyProductFilter($data, $table, $productFilter);
            $matrix = [];
            $groups = [];
            foreach ($data->get() as $row) {
                $matrix[$row->idtap][$row->detail_label][$row->bulan] = $row->total;
                $groups[$row->detail_label] = $row->detail_label;
            }
            if ($isSa) {
                natcasesort($groups);
            }
            return [$matrix, $isSa ? array_values($groups) : $validityGroups, $isSa ? 'Denom' : 'Validity Group'];
        };

        $salesByDenom = $monthlyTotals->groupBy('iddenom');
        $isSa = str_starts_with($salesProductFilter, 'sa_');
        $labelColumn = $isSa ? 'denom' : 'group_name';
        $denomLabels = DB::table('denom')->whereIn('iddenom', $salesByDenom->keys())
            ->get(['iddenom', $labelColumn]);
        $validityMatrixSales = [];
        $salesDetailGroups = [];
        foreach ($denomLabels as $denom) {
            $label = $denom->{$labelColumn};
            if (! $isSa && ! in_array($label, $validityGroups, true)) {
                continue;
            }
            foreach ($salesByDenom[$denom->iddenom] ?? [] as $row) {
                $previousTotal = $validityMatrixSales[$row->idtap][$label][$row->bulan] ?? 0;
                $validityMatrixSales[$row->idtap][$label][$row->bulan] = $previousTotal + $row->total;
                $salesDetailGroups[$label] = $label;
            }
        }
        natcasesort($salesDetailGroups);
        $salesDetailGroups = $isSa ? array_values($salesDetailGroups) : $validityGroups;
        $salesDetailHeading = $isSa ? 'Denom' : 'Validity Group';
        [$validityMatrixInject, $injectDetailGroups, $injectDetailHeading] = $fetchValidityMatrix(DB::table('injectvf'), 'injectvf', $selectedYear, $injectProductFilter);


        /* ================= NEW: MoM INJECT SUMMARY (CLUSTER & GT) ================= */
        $momClusterInject = [];
        foreach ($clusterMap as $key => $taps) {
            $clusterInject = $momTapInjectRows->whereIn('idtap', $taps);
            $curr = (int) $clusterInject->sum('curr_qty');
            $prev = (int) $clusterInject->sum('prev_partial_qty');
            $momClusterInject[$key] = $prev > 0 ? (($curr - $prev) / $prev) * 100 : 0;
        }
        $currGTInjectVal = (int) $momTapInjectRows->sum('curr_qty');
        $prevGTInjectVal = (int) $momTapInjectRows->sum('prev_partial_qty');
        $momGTInject = $prevGTInjectVal > 0 ? (($currGTInjectVal - $prevGTInjectVal) / $prevGTInjectVal) * 100 : 0;


        return compact(
            'stokSaSegel', 'stokSaInject',
            'distributionSalesProduct',
            'distributionSalesCluster',
            'distributionSalesTap',
            'allowedDistributionClusters',
            'distributionSalesTaps',
            'momProductFilter', 'momProductRows', 'momProductClusters', 'momProductSfByTap',
            'mode',
            'selectedYear',
            'salesYear',
            'salesView',
            'salesPeriod',
            'salesProductFilter',
            'injectProductFilter',
            'momTapSales',
            'momClusterSales',
            'momClusterSalesRows',
            'annualSales',
            'annualCurrentYtdSales',
            'annualComparisonMonth',
            'annualComparisonDate',
            'annualCutoff',
            'annualPeriodComparisons',
            'matrixSales',
            'previousMtdMonth',
            'previousMtdComparisonByTap',
            'previousMtdComparisonBySf',
            'matrixInject',
            'matrixSalesSf',
            'validityMatrixSales',
            'validityMatrixInject',
            'validityGroups',
            'salesDetailGroups', 'salesDetailHeading', 'injectDetailGroups', 'injectDetailHeading',
            'pieSales',
            'pieDenoms',
            'stokSegel',
            'stokInject',
            'salesBulanIni',
            'salesBulanIniPv',
            'salesBulanIniSa',
            'momPv',
            'momSa',
            'momPvPrevious',
            'momSaPrevious',
            'stockGudangByTap',
            'mom',
            'validityMom',
            'momSf',
            'topGrowth',
            'topDrop',
            'sfByTap',
            'tapMasuk',
            'tapKeluar',
            'tapList',
            'prevDecSales',
            'prevDecInject',
            'momTapInject',
            'currentDate',
            'cutoffDay',
            'fairCutoffThisMonth',
            'momSelectedDate',
            'momEndPrevMonthPartial',
            'momClusterInject',
            'momGTInject',
            'salesExceptions',
            'dashboardDataMeta'
        );
    }

    /**
     * Unified sales source for legacy SF stock-outs and approved Surya sales.
     */
    private function combinedSalesQuery($start = null, $end = null)
    {
        [$stockOut, $surya] = $this->salesSources($start, $end);
        $stockOut->select('tgl', 'idtap', 'idsf', 'iddenom', 'qty');
        $surya->select('tgl', 'idtap', DB::raw('COALESCE(owner_idsf, idsf) AS idsf'), 'iddenom', 'qty');

        return DB::query()->fromSub($stockOut->unionAll($surya), 'combined_sales');
    }

    // Sumber penjualan gabungan mengikuti SalesSource. Cakupan TAP dan tanggal dipasang sebelum UNION
    // agar agregasi membaca baris yang relevan.
    private function salesSources($start = null, $end = null): array
    {
        $stockOut = \App\Support\SalesSource::legacy();
        $surya = \App\Support\SalesSource::mobile();

        foreach ([$stockOut, $surya] as $source) {
            if ($start !== null && $end !== null) $source->whereBetween('tgl', [$start, $end]);
            $scope = session('idtap');
            if ($scope === 'CLUSTER_DUMAI') {
                $source->whereIn('idtap', ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING']);
            } elseif ($scope === 'CLUSTER_ROHIL') {
                $source->whereIn('idtap', ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG']);
            } elseif (!in_array($scope, ['SBP_DUMAI', 'ALL TAP'], true)) {
                $source->where('idtap', $scope);
            }
        }

        return [$stockOut, $surya];
    }
}
