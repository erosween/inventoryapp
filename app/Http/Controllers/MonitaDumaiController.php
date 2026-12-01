<?php

namespace App\Http\Controllers;

use App\Exports\SuryaOutletWorkbookExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\LazyCollection;
use App\Services\OptimizedImageStorage;
use App\Services\SuryaOutletCoordinates;
use App\Support\DenomGrouping;
use App\Support\SuryaTapScope;
use Carbon\Carbon;

class MonitaDumaiController extends Controller
{
    private const BRANDING_INSIGHT_START = '2026-10-01';

    // Peta Outlet dan Detail Visit berbagi halaman Monita Dumai. Data panel dibangun sesuai panel aktif.
    public function index(Request $request)
    {
        $startedAt = microtime(true);
        $showLeaderDashboard = $this->hasSuryaAccess($request);

        if (!$showLeaderDashboard) {
            return redirect('/');
        }

        $visitDate = $request->date('visit_date')?->toDateString() ?? now()->toDateString();
        $loadedPanel = $request->input('panel') === 'visit-detail' ? 'visit-detail' : 'outlet';
        // The map loads its own fresh approval/GPS metadata via /surya/outlets.
        // Do not build sales reports and receipt/photo lists behind a hidden tab.
        if ($loadedPanel === 'visit-detail') {
            $this->approveExpiredVisitCoordinates();
            $dashboard = $this->buildLeaderDashboard($visitDate);
        } else {
            $dashboard = [];
        }
        $dashboard['loadedPanel'] = $loadedPanel;

        $response = response()
            ->view('monitadumai.index', array_merge(
                compact('dashboard', 'showLeaderDashboard', 'visitDate'),
                ['clusterCoverage' => $dashboard['clusterCoverage']['groups'] ?? [], 'summary' => $dashboard['summary'] ?? []]
            ))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');

        if ($loadedPanel === 'visit-detail') {
            $response->header('Server-Timing', 'surya-visit-detail;dur='.round((microtime(true) - $startedAt) * 1000));
        }

        return $response;
    }

    private function approveExpiredVisitCoordinates(): void
    {
        app(SuryaOutletCoordinates::class)->approveExpiredVisits($this->suryaTapScopes());
    }

    public function metricsUploadForm(Request $request)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);

        return view('monitadumai.metrics-upload');
    }

    // Editor profil Digipos mengubah SF dan PJP di appsdumais. Pilihan SF mengikuti TAP outlet.
    public function outletProfile(string $idOutlet)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);

        $outlet = DB::table('appsdumais')
            ->where('id_outlet', $idOutlet)
            ->first(['id_outlet', 'nama_outlet', 'kecamatan', 'tap', 'sf', 'pjp']);
        abort_unless($outlet, 404);

        return response()->json([
            'outlet' => $outlet,
            'sales' => DB::table('idsf')->where('idtap', $outlet->tap)
                ->orderBy('namasf')->get(['idsf', 'namasf']),
            'days' => ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu', 'UNMAPPING'],
        ]);
    }

    public function updateOutletProfile(Request $request, string $idOutlet)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);

        $outlet = DB::table('appsdumais')->where('id_outlet', $idOutlet)->first();
        abort_unless($outlet, 404);
        $validated = $request->validate([
            'sf' => ['required', 'string', 'max:150'],
            'pjp' => ['required', 'in:Senin,Selasa,Rabu,Kamis,Jumat,Sabtu,Minggu,UNMAPPING'],
        ]);
        $validSales = strtoupper($validated['sf']) === 'UNMAPPING'
            || DB::table('idsf')->where('idtap', $outlet->tap)->where('namasf', $validated['sf'])->exists();
        if (! $validSales) {
            return back()->withErrors(['sf' => 'Sales Force tidak terdaftar pada TAP outlet tersebut.'])->withInput();
        }

        DB::table('appsdumais')->where('id_outlet', $idOutlet)->update([
            'sf' => $validated['sf'],
            'pjp' => $validated['pjp'],
        ]);

        return response()->json(['message' => "Profil outlet {$idOutlet} berhasil diperbarui."]);
    }

    // Detail Outlet memuat halaman pertama sesuai tab dan filter. Endpoint outletDetailData juga
    // menyediakan data Digipos untuk pembaruan tabel.
    public function outletDetail(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);

        $tapScopes = $this->suryaTapScopes();
        $taps = DB::table('appsdumais')
            ->whereNotNull('tap')
            ->whereNotNull('pjp')
            ->whereRaw("TRIM(pjp) <> ''")
            ->whereRaw("UPPER(TRIM(pjp)) <> 'UNMAPPING'")
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
            ->distinct()
            ->orderBy('tap')
            ->pluck('tap');
        $activeTab = match ($request->input('tab')) {
            'non-digipos' => 'non-digipos',
            'digipos-non-pjp' => 'digipos-non-pjp',
            default => 'digipos',
        };
        $nonPjp = $activeTab === 'digipos-non-pjp';
        $selectedTap = trim((string) $request->input('tap'));
        $selectedPjp = trim((string) $request->input('pjp'));
        $selectedSf = trim((string) $request->input('sf'));
        $pjpDays = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
        $sfs = DB::table('appsdumais')->whereNotNull('sf')->whereRaw("TRIM(sf) <> ''")->whereRaw("UPPER(TRIM(sf)) <> 'UNMAPPING'")
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
            ->when($selectedTap !== '', fn ($query) => $query->where('tap', $selectedTap))
            ->distinct()->orderBy('sf')->pluck('sf');
        $outletCountKey = 'surya-outlet-detail-count-v1-'.hash('sha256', json_encode([
            $tapScopes, $selectedTap, $selectedPjp, $selectedSf,
        ]));
        $outletCount = Cache::remember($outletCountKey, 30, fn () =>
            $this->outletDetailBaseQuery($tapScopes, $selectedTap, '', $selectedPjp, $selectedSf)->count()
        );
        $nonDigiposCountKey = 'surya-outlet-detail-nondigipos-count-v1-'.hash('sha256', json_encode($tapScopes));
        $nonDigiposCount = Cache::remember($nonDigiposCountKey, 30, function () use ($tapScopes) {
            return DB::table('surya_visits')->where('visit_type', 'non_digipos')
                ->when($tapScopes !== null, fn ($query) => $query->whereIn('idtap', $tapScopes))
                ->distinct()->count('id_outlet');
        });
        $search = trim((string) $request->input('q'));
        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }

        $canEditOutlet = $this->isSuryaAdminSuper();
        $salesCutoff = $this->outletSalesCutoff($request);
        $salesCutoffDate = $salesCutoff->translatedFormat('d M Y');
        $cvmCutoffDate = app(\App\Services\OutletCvmReport::class)->outletPeriodCutoff($salesCutoff)->translatedFormat('d M Y');
        $salesCutoffValue = $salesCutoff->toDateString();
        $salesCutoffMax = now('Asia/Jakarta')->toDateString();
        $outlets = null;
        $nonDigiposOutlets = null;
        if ($activeTab !== 'non-digipos') {
            $filterService = app(\App\Services\OutletColumnFilters::class);
            $options = $filterService->options($request);
            $base = $this->outletDetailBaseQuery($tapScopes, $selectedTap, $search, $selectedPjp, $selectedSf, $nonPjp ? $salesCutoff : null);
            if ($nonPjp && empty($options['sort'])) {
                $options['sort'] = 'cvm_fm1';
                $options['direction'] = 'desc';
            }
            $outlets = $filterService->order($filterService->query($base, $salesCutoff, $options, null, $nonPjp), $options)->paginate($perPage)->withQueryString();
            $outlets->setCollection($this->hydrateOutletDetailPage($outlets->getCollection(), $salesCutoff, $nonPjp));
        } else {
            $columns = app(\App\Services\NonDigiposOutletColumns::class);
            $options = $columns->options($request);
            $base = $this->nonDigiposOutletBaseQuery($tapScopes, $selectedTap, $search);
            $nonDigiposOutlets = $columns->order($columns->reportQuery($base, $options), $options)
                ->paginate($perPage)->withQueryString();
        }

        return response()->view('surya.outlet-detail', compact(
            'taps', 'outletCount', 'canEditOutlet', 'salesCutoffDate', 'cvmCutoffDate', 'salesCutoffValue',
            'salesCutoffMax', 'outlets', 'nonDigiposOutlets', 'selectedTap', 'search', 'perPage',
            'activeTab', 'nonPjp', 'nonDigiposCount', 'pjpDays', 'sfs', 'selectedPjp', 'selectedSf'
        ))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function outletDetailData(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);
        $startedAt = microtime(true);

        try {
            $tapScopes = $this->suryaTapScopes();
            $selectedTap = trim((string) $request->input('tap'));
            $selectedPjp = trim((string) $request->input('pjp'));
            $selectedSf = trim((string) $request->input('sf'));
            $searchInput = $request->input('search', []);
            $search = trim((string) (is_array($searchInput) ? ($searchInput['value'] ?? '') : $searchInput));
            $base = $this->outletDetailBaseQuery($tapScopes, $selectedTap, $search, $selectedPjp, $selectedSf);
            $recordsTotalKey = 'surya-outlet-detail-ajax-total-v1-'.hash('sha256', json_encode([
                $tapScopes, $selectedPjp, $selectedSf,
            ]));
            $recordsTotal = Cache::remember($recordsTotalKey, now()->addSeconds(30), fn () =>
                $this->outletDetailBaseQuery($tapScopes, '', '', $selectedPjp, $selectedSf)->count()
            );
            $recordsFiltered = (clone $base)->count();

            $length = min(100, max(10, (int) $request->input('length', 25)));
            $start = max(0, (int) $request->input('start', 0));
            $rows = (clone $base)
                ->select('outlet.id_outlet', 'outlet.nama_outlet', 'outlet.kecamatan', 'outlet.sf', 'outlet.tap', 'outlet.pjp', 'outlet.kategori_outlet')
                ->orderBy('outlet.nama_outlet')
                ->offset($start)
                ->limit($length)
                ->get();

            try {
                $rows = $this->hydrateOutletDetailPage($rows, $this->outletSalesCutoff($request));
            } catch (\Throwable $e) {
                logger()->error('Detail Outlet hydration failed', ['exception' => $e]);
            }

            return response()->json([
                'draw' => (int) $request->input('draw', 1),
                'recordsTotal' => $recordsTotal,
                'recordsFiltered' => $recordsFiltered,
                'data' => $rows,
            ])->header('Server-Timing', 'outlet-detail;dur='.round((microtime(true) - $startedAt) * 1000));
        } catch (\Throwable $e) {
            logger()->error('Detail Outlet Ajax failed', ['exception' => $e]);

            return response()->json([
                'draw' => (int) $request->input('draw', 1),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
            ])->header('Server-Timing', 'outlet-detail;dur='.round((microtime(true) - $startedAt) * 1000));
        }
    }

    public function outletSalesSummary(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request),403);
        $service=app(\App\Services\OutletColumnFilters::class);
        $options=$service->options($request);unset($options['sort'],$options['direction']);
        $cutoff=$this->outletSalesCutoff($request);
        $nonPjp = $request->input('tab') === 'digipos-non-pjp';
        $base=$this->outletDetailBaseQuery($this->suryaTapScopes(),trim((string)$request->input('tap')),trim((string)$request->input('q')),trim((string)$request->input('pjp')),trim((string)$request->input('sf')), $nonPjp ? $cutoff : null);
        $mode = $request->input('mode') === 'transactions' ? 'transactions' : 'active';
        if ($request->routeIs('surya.outlet-detail.sales-summary.download')) {
            $outlets=$service->query($base,$cutoff,$options,null,$nonPjp)->select('id_outlet','tap','kecamatan','pjp','sf')->get();
            $insight=app(\App\Services\OutletSalesInsight::class)->data($outlets,$cutoff,$mode,$nonPjp);
            return \Maatwebsite\Excel\Facades\Excel::download(
                new \App\Exports\OutletSalesInsightExport($insight),
                ($nonPjp ? 'Digipos_Non_PJP_' : 'Outlet_Aktif_PV_').$cutoff->format('Y-m-d').'.xlsx'
            );
        }
        $cacheKey='surya:outlet-sales-summary:v6:'.hash('sha256',json_encode([
            'user'=>(int) $request->user()->id,
            'scope'=>$this->suryaTapScopes(),
            'query'=>$request->query(),
            'mode'=>$mode,
            'cutoff'=>$cutoff->toDateString(),
        ],JSON_THROW_ON_ERROR));
        $html=Cache::remember($cacheKey,now()->addSeconds(60),function () use ($service,$base,$cutoff,$options,$mode,$nonPjp) {
            $outlets=$service->query($base,$cutoff,$options,null,$nonPjp)->select('id_outlet','tap','kecamatan','pjp','sf')->get();
            $insight=app(\App\Services\OutletSalesInsight::class)->data($outlets,$cutoff,$mode,$nonPjp);
            return view('surya.partials.outlet-sales-insight',compact('insight'))->render();
        });
        return response($html)->header('Cache-Control','private, max-age=60');
    }

    public function outletColumnValues(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);
        $request->validate(['column'=>'required|string','q'=>'nullable|string|max:150','value_page'=>'nullable|integer|min:1|max:10000']);
        $nonDigipos = $request->input('tab') === 'non-digipos';
        $service = $nonDigipos
            ? app(\App\Services\NonDigiposOutletColumns::class)
            : app(\App\Services\OutletColumnFilters::class);
        $key=$request->input('column');$service->check($key);$options=$service->options($request);
        unset($options['columns'][$key],$options['exclude'][$key],$options['sort']);
        $scope = $this->suryaTapScopes();
        $tap = trim((string) $request->input('tap'));
        $search = trim((string) $request->input('outlet_q'));
        if ($nonDigipos) {
            $q = $service->reportQuery($this->nonDigiposOutletBaseQuery($scope, $tap, $search), $options);
        } else {
            $cutoff = $this->outletSalesCutoff($request);
            $base = $this->outletDetailBaseQuery($scope, $tap, $search, trim((string) $request->input('pjp')), trim((string) $request->input('sf')), $request->input('tab') === 'digipos-non-pjp' ? $cutoff : null);
            $q = $service->query($base, $cutoff, $options, $key, $request->input('tab') === 'digipos-non-pjp');
        }
        $expr=$service->expression($key);
        if($request->filled('q'))$q->whereRaw($expr.' LIKE ?', ['%'.$request->input('q').'%']);
        $values=$q->selectRaw($expr.' AS value')->distinct()->orderBy('value')->offset((max(1,(int)$request->input('value_page',1))-1)*100)->limit(101)->pluck('value');
        return response()->json(['values'=>$values->take(100)->values(),'has_more'=>$values->count()>100]);
    }

    public function outletDetailExport(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);

        $tapScopes = $this->suryaTapScopes();
        $selectedTap = trim((string) $request->input('tap'));
        $selectedPjp = trim((string) $request->input('pjp'));
        $selectedSf = trim((string) $request->input('sf'));
        $search = trim((string) $request->input('q'));
        $salesCutoff = $this->outletSalesCutoff($request);
        $filterService = app(\App\Services\OutletColumnFilters::class);
        $options = $filterService->options($request);
        $base = $this->outletDetailBaseQuery($tapScopes, $selectedTap, $search, $selectedPjp, $selectedSf);
        $filteredQuery = $filterService->order($filterService->query($base, $salesCutoff, $options), $options);
        $rows = LazyCollection::make(function () use ($filteredQuery, $salesCutoff) {
            foreach ($filteredQuery->cursor()->chunk(100) as $chunk) {
                foreach ($this->hydrateOutletDetailPage(collect($chunk), $salesCutoff) as $row) {
                    yield $row;
                }
            }
        });

        $nonDigiposQuery = $this->nonDigiposOutletBaseQuery($tapScopes, $selectedTap, $search)
            ->orderByDesc('v.visited_at');
        $nonDigiposRows = LazyCollection::make(function () use ($nonDigiposQuery) {
            foreach ($nonDigiposQuery->cursor()->chunk(100) as $chunk) {
                foreach ($this->hydrateNonDigiposOutlets(collect($chunk)) as $row) {
                    yield $row;
                }
            }
        });

        $filename = 'surya-detail-outlet-'.now()->format('Y-m-d-His').'.xlsx';
        $path = storage_path('app/exports/'.$filename);
        \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));

        try {
            app(\App\Exports\SuryaOutletStreamingWorkbook::class)->write($rows, $nonDigiposRows, $path);
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        }

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    private function nonDigiposOutletBaseQuery(?array $tapScopes, string $selectedTap = '', string $search = '')
    {
        $latestVisits = DB::table('surya_visits')
            ->selectRaw('id_outlet, MAX(id) as id')
            ->where('visit_type', 'non_digipos')
            ->groupBy('id_outlet');

        return DB::table('surya_visits as v')
            ->joinSub($latestVisits, 'latest_visit', 'latest_visit.id', '=', 'v.id')
            ->leftJoin('idsf as sf', 'sf.idsf', '=', 'v.idsf')
            ->leftJoin('idsf as owner_sf', 'owner_sf.idsf', '=', 'v.stock_owner_idsf')
            ->where('v.visit_type', 'non_digipos')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('v.idtap', $tapScopes))
            ->when($selectedTap !== '', fn ($query) => $query->where('v.idtap', $selectedTap))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($filter) use ($search) {
                    foreach (['v.id_outlet', 'v.outlet_name', 'v.owner_name', 'v.phone_number', 'v.outlet_address', 'v.idsf', 'sf.namasf', 'v.idtap'] as $column) {
                        $filter->orWhere($column, 'like', "%{$search}%");
                    }
                });
            })
            ->select('v.id', 'v.visited_at', 'v.id_outlet', 'v.outlet_name', 'v.owner_name', 'v.phone_number', 'v.outlet_address', 'v.idtap', 'v.idsf', 'sf.namasf', 'v.stock_owner_idsf', 'owner_sf.namasf as stock_owner_name');
    }

    private function hydrateNonDigiposOutlets($rows)
    {
        $ids = $rows->pluck('id_outlet')->filter()->map(fn ($id) => (string) $id)->unique()->values();
        $sales = $ids->isEmpty() ? collect() : DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->whereIn('m.id_outlet', $ids)
            ->where('m.status', '!=', 'draft_wa')
            ->get(['m.id_outlet', 'm.iddenom', 'm.qty', 'd.product_group', 'd.group_name'])
            ->groupBy(fn ($row) => (string) $row->id_outlet);

        return $rows->transform(function ($row) use ($sales) {
            $items = $sales->get((string) $row->id_outlet, collect());
            $row->total_sa = (int) $items->filter(function ($item) {
                $group = strtoupper(trim((string) ($item->product_group ?: $item->group_name)));
                return in_array($group, ['SA', 'SP'], true) || str_starts_with(strtoupper((string) $item->iddenom), 'SA_');
            })->sum('qty');
            $row->total_pv = (int) $items->reject(function ($item) {
                $group = strtoupper(trim((string) ($item->product_group ?: $item->group_name)));
                return in_array($group, ['SA', 'SP'], true) || str_starts_with(strtoupper((string) $item->iddenom), 'SA_');
            })->sum('qty');

            return $row;
        });
    }

    // Detail Outlet shares SA/PV and CVM transaction sources with Transaksi Outlet.
    // Biometrik remains sourced from the dedicated uploaded metric table.
    protected function hydrateOutletDetailPage($rows, Carbon $cutoff, bool $nonPjp = false)
    {
        $pageIds = $rows->pluck('id_outlet')->map(fn ($id) => (string) $id);
        $cutoff = $cutoff->copy()->startOfDay();
        $monthStart = $cutoff->copy()->startOfMonth();
        $previousMonthStart = $monthStart->copy()->subMonth();
        $previousMonthEnd = $previousMonthStart->copy()->endOfMonth();
        $previousComparableEnd = \App\Support\OutletReportPeriod::previousEnd($cutoff);
        $nota = app(\App\Services\OutletNotaSales::class);
        $ids = $pageIds->all();
        $current = $nonPjp ? collect() : $nota->totals($monthStart, $cutoff, $ids)->get()->keyBy(fn ($row) => (string)$row->id_outlet);
        $fullPrevious = $nonPjp ? collect() : $nota->totals($previousMonthStart, $previousMonthEnd, $ids, true)->get()->keyBy(fn ($row) => (string)$row->id_outlet);
        $partialPrevious = $nonPjp ? collect() : $nota->totals($previousMonthStart, $previousComparableEnd, $ids, true)->get()->keyBy(fn ($row) => (string)$row->id_outlet);
        // All RS Fundamental metrics follow the selected report cutoff. If no
        // CVM/Sub-CVM upload exists through that date, the MTD value is zero.
        $cvmCutoff = app(\App\Services\OutletCvmReport::class)->outletPeriodCutoff($cutoff);
        $cvmMetrics = $this->safeOutletDetailSource('surya_outlet_cvm', function () use ($pageIds, $cvmCutoff, $nonPjp) {
            return app(\App\Services\OutletCvmReport::class)
                ->outletPeriodsQuery($cvmCutoff, ['cvm', 'super_seru', 'comsak', 'hot_promo', 'insak', 'byu'], $nonPjp)
                ->whereIn('sales.id_outlet', $pageIds)
                ->get()
                ->keyBy(fn ($row) => (string) $row->id_outlet);
        });
        $uploadedMetrics = $this->safeOutletDetailSource('surya_biometrik', function () use ($pageIds, $cutoff) {
            return app(\App\Services\SuryaBiometricReport::class)->periods($cutoff, $pageIds->all());
        });

        $consignmentQuery = !$nonPjp && $pageIds->isNotEmpty() ? app(\App\Services\OutletConsignmentQuantities::class)->query() : null;
        $consignments = $consignmentQuery?->whereIn('consignment.id_outlet', $pageIds)->get()->keyBy('id_outlet') ?? collect();

        return $rows->transform(function ($row) use ($current, $fullPrevious, $partialPrevious, $cvmMetrics, $uploadedMetrics, $consignments, $monthStart) {
            $id = (string) $row->id_outlet;
            $sale = $current->get($id);
            $full = $fullPrevious->get($id);
            $partial = $partialPrevious->get($id);
            $cvm = $cvmMetrics->get($id);
            $bioMetric = $uploadedMetrics->get($id);
            $consignment = $consignments->get($id);
            foreach (array_keys(\App\Services\OutletConsignmentQuantities::COLUMNS) as $column) {
                $row->{$column} = (int) ($consignment->{$column} ?? 0);
            }
            foreach (['st_sa' => 'sa', 'st_pv' => 'pv'] as $stock => $historyColumn) {
                $fm1 = (int) ($full->{$historyColumn} ?? 0);
                $m1 = (int) ($partial->{$historyColumn} ?? 0);
                $mtd = (int) ($sale->{$historyColumn} ?? 0);
                $row->{$stock . '_fm1'} = $fm1;
                $row->{$stock . '_m1'} = $m1;
                $row->{$stock . '_mtd'} = $mtd;
                $row->{$stock . '_gap'} = $mtd - $m1;
                $row->{$stock . '_mom_pct'} = $m1 === 0 ? null : (($mtd / $m1) - 1) * 100;
            }
            foreach (['cvm' => 'cvm', 'super_seru' => 'super_seru', 'comsak' => 'comsak', 'hot_promo' => 'hot_promo', 'insak' => 'insak', 'renewal_byu' => 'byu'] as $alias => $column) {
                $fm1 = $cvm?->{$column.'_fm1'} === null ? null : (int) $cvm->{$column.'_fm1'};
                $m1 = $cvm?->{$column.'_m1'} === null ? null : (int) $cvm->{$column.'_m1'};
                $mtd = $cvm?->{$column.'_mtd'} === null ? null : (int) $cvm->{$column.'_mtd'};
                $row->{$alias . '_fm1'} = $fm1;
                $row->{$alias . '_m1'} = $m1;
                $row->{$alias . '_mtd'} = $mtd;
                $row->{$alias . '_gap'} = $mtd === null || $m1 === null ? null : $mtd - $m1;
                $row->{$alias . '_mom_pct'} = $m1 === null || $m1 === 0 || $mtd === null ? null : (($mtd / $m1) - 1) * 100;
            }
            if ($bioMetric === null) {
                foreach (['fm1','m1','mtd','gap'] as $period) $row->{'biometrik_'.$period} = 0;
                $row->biometrik_mom_pct = null;
            } else {
                $fm1 = (int) ($bioMetric->bio_fm1 ?? 0);
                $m1 = (int) ($bioMetric->bio_m1 ?? 0);
                $mtd = (int) ($bioMetric->bio_mtd ?? 0);
                $row->biometrik_fm1 = $fm1;
                $row->biometrik_m1 = $m1;
                $row->biometrik_mtd = $mtd;
                $row->biometrik_gap = $mtd - $m1;
                $row->biometrik_mom_pct = $m1 === 0 ? null : (($mtd / $m1) - 1) * 100;
            }

            return $row;
        });
    }

    private function safeOutletDetailSource(string $source, callable $query)
    {
        try {
            return $query();
        } catch (\Throwable $e) {
            logger()->error('Detail Outlet metric source failed', [
                'source' => $source,
                'exception' => $e,
            ]);

            return collect();
        }
    }

    protected function outletSalesCutoff(Request $request): Carbon
    {
        $month = trim((string) $request->input('period_month'));
        if ($month !== '') {
            try {
                $selected = Carbon::createFromFormat('!Y-m', $month, 'Asia/Jakarta')->endOfMonth();
                $today = now('Asia/Jakarta')->startOfDay();
                return $selected->greaterThan($today) ? $today : $selected;
            } catch (\Throwable $e) {
                // Fall through to legacy daily cutoff handling.
            }
        }
        $value = trim((string) $request->input('sales_cutoff'));
        if ($value === '') {
            return \App\Support\OutletSalesCutoff::latest();
        }

        try {
            $selected = Carbon::createFromFormat('!Y-m-d', $value, 'Asia/Jakarta');
        } catch (\Throwable $e) {
            return \App\Support\OutletSalesCutoff::latest();
        }

        $today = now('Asia/Jakarta')->startOfDay();

        return ! $selected || $selected->greaterThan($today) ? $today : $selected;
    }

    protected function outletDetailBaseQuery(?array $tapScopes, string $selectedTap = '', string $search = '', string $selectedPjp = '', string $selectedSf = '', ?Carbon $nonPjpCutoff = null)
    {
        return DB::table('appsdumais as outlet')
            ->when($nonPjpCutoff !== null, function ($query) use ($nonPjpCutoff) {
                $previous = $nonPjpCutoff->copy()->startOfMonth()->subMonth();
                $eligible = DB::table('surya_outlet_cvm')->select('id_outlet')
                    ->whereBetween('transaction_date', [$previous->toDateString(), $previous->copy()->endOfMonth()->toDateString()])
                    ->groupBy('id_outlet')->havingRaw('SUM(cvm) > 0');
                $idType = DB::getDriverName() === 'sqlite' ? 'TEXT' : 'CHAR';
                $query->whereRaw("UPPER(TRIM(outlet.pjp)) = 'UNMAPPING'")
                    ->whereIn(DB::raw("CAST(outlet.id_outlet AS $idType)"), $eligible);
            }, fn ($query) => $query->whereNotNull('outlet.pjp')
                ->whereRaw("TRIM(outlet.pjp) <> ''")->whereRaw("UPPER(TRIM(outlet.pjp)) <> 'UNMAPPING'"))
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('outlet.tap', $tapScopes))
            ->when($selectedTap !== '', fn ($query) => $query->where('outlet.tap', $selectedTap))
            ->when($nonPjpCutoff === null && $selectedPjp !== '', fn ($query) => $query->where('outlet.pjp', $selectedPjp))
            ->when($selectedSf !== '', fn ($query) => $query->where('outlet.sf', $selectedSf))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($filter) use ($search) {
                    $filter->where('outlet.id_outlet', 'like', "%{$search}%")
                        ->orWhere('outlet.nama_outlet', 'like', "%{$search}%")
                        ->orWhere('outlet.kecamatan', 'like', "%{$search}%")
                        ->orWhere('outlet.sf', 'like', "%{$search}%")
                        ->orWhere('outlet.tap', 'like', "%{$search}%")
                        ->orWhere('outlet.pjp', 'like', "%{$search}%");
                });
            });
    }

    // Upload CSV metrik. Klien bertahap memanggil metricsUploadProcess, sedangkan submit biasa menunggu
    // batch selesai.
    public function metricsUpload(Request $request, \App\Services\SuryaMetricsImport $importer)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);
        $request->validate([
            'metrics_file' => ['required', 'file', 'mimes:csv,txt', 'extensions:csv', 'max:20480'],
        ]);
        try {
            if ($request->boolean('staged') && $request->expectsJson()) {
                return response()->json($importer->start($request->file('metrics_file'), (int) auth()->id()), 201);
            }
            $state = $importer->start($request->file('metrics_file'), (int) auth()->id());
            do {
                $state = $importer->advance($state['id'], (int) auth()->id(), $state['next_row']);
            } while ($state['status'] === 'processing');
            return back()->with('success', "Upload berhasil: {$state['imported']} baris diproses. Data terbaru sudah digunakan.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            $message = 'File gagal diproses. Pastikan format dan isi file benar, lalu coba kembali.';
            if ($request->expectsJson()) return response()->json(['message' => $message], 422);
            return back()->withErrors(['metrics_file' => $message]);
        }
    }

    public function metricsUploadProcess(Request $request, string $upload, \App\Services\SuryaMetricsImport $importer)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);
        $request->validate(['next_row' => ['nullable', 'integer', 'min:2'], 'cancel' => ['nullable', 'boolean']]);
        try {
            return response()->json($importer->advance(
                $upload, (int) auth()->id(), $request->filled('next_row') ? (int) $request->input('next_row') : null,
                $request->boolean('cancel')
            ));
        } catch (\Illuminate\Validation\ValidationException | \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'Batch belum berhasil diselesaikan. Klik Lanjutkan untuk mencoba kembali dari progres terakhir.'], 500);
        }
    }

    // Unduhan Detail Visit membaca rentang tanggal dari request dan mengikuti cakupan TAP pengguna.
    public function exportVisits(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);
        set_time_limit(0);

        $today = now('Asia/Jakarta')->toDateString();
        $dates = $request->validate([
            'date_from' => ['nullable', 'required_with:date_to', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);
        $startDate = $dates['date_from'] ?? now('Asia/Jakarta')->startOfMonth()->toDateString();
        $endDate = $dates['date_to'] ?? $today;
        $tapScopes = $this->suryaTapScopes();
        $visitSelects = [
            'v.visited_at', 'v.checkout_at', 'v.id_outlet', 'v.idtap', 'v.idsf',
            'v.latitude as visit_latitude', 'v.longitude as visit_longitude',
            'v.distance_meters', 'v.gps_status', 'v.checkout_reason',
        ];
        if (Schema::hasColumn('surya_visits', 'branding_dominance')) {
            $visitSelects[] = 'v.branding_dominance';
            $visitSelects[] = 'v.branding_quality';
        }

        $rows = DB::table('surya_visits as v')
            ->leftJoin('appsdumais as o', 'o.id_outlet', '=', 'v.id_outlet')
            ->leftJoin('idsf as s', 's.idsf', '=', 'v.idsf')
            ->whereBetween('v.visited_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('v.idtap', $tapScopes))
            ->orderBy('v.idtap')
            ->orderBy('s.namasf')
            ->orderBy('v.visited_at')
            ->select(array_merge($visitSelects, [
                'o.nama_outlet', 'o.latitude as outlet_latitude', 'o.longitude as outlet_longitude',
                'o.pjp', 's.namasf',
            ]))
            ->cursor()
            ->map(function ($row) {
                $distance = app(SuryaOutletCoordinates::class)->coordinateDistance(
                    $row->visit_latitude,
                    $row->visit_longitude,
                    $row->outlet_latitude,
                    $row->outlet_longitude,
                );
                $distance = $distance === null ? null : round($distance, 1);

                return [
                    Carbon::parse($row->visited_at)->format('d/m/Y'),
                    Carbon::parse($row->visited_at)->format('H:i:s'),
                    $row->checkout_at ? Carbon::parse($row->checkout_at)->format('H:i:s') : null,
                    $row->idsf,
                    $row->namasf ?: $row->idsf,
                    $row->idtap,
                    $this->clusterForTap((string) $row->idtap),
                    $row->id_outlet,
                    $row->nama_outlet ?: $row->id_outlet,
                    $row->pjp,
                    $row->outlet_latitude,
                    $row->outlet_longitude,
                    $row->visit_latitude,
                    $row->visit_longitude,
                    $distance,
                    $distance === null ? 'BELUM ADA KOORDINAT DIGIPOS' : ($distance <= SuryaOutletCoordinates::DIGIPOS_MATCH_TOLERANCE_METERS ? 'SESUAI' : 'TIDAK SESUAI'),
                    strtoupper(str_replace('_', ' ', (string) $row->gps_status)),
                    $row->checkout_reason,
                    $row->branding_dominance ?? null,
                    $row->branding_quality ?? null,
                ];
            });

        $latestNonDigiposVisits = DB::table('surya_visits')
            ->selectRaw('MAX(id) as id')
            ->where('visit_type', 'non_digipos')
            ->groupBy('id_outlet');
        $nonDigiposOutlets = DB::table('surya_visits as sv')
            ->joinSub($latestNonDigiposVisits, 'latest_visit', 'latest_visit.id', '=', 'sv.id')
            ->select('sv.id_outlet', 'sv.outlet_name');

        $sales = DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->leftJoin('idsf as s', 's.idsf', '=', 'm.idsf')
            ->leftJoin('idsf as owner', 'owner.idsf', '=', DB::raw('COALESCE(m.owner_idsf, m.idsf)'))
            ->leftJoin('appsdumais as o', 'o.id_outlet', '=', 'm.id_outlet')
            ->leftJoinSub($nonDigiposOutlets, 'non_digipos', 'non_digipos.id_outlet', '=', 'm.id_outlet')
            ->whereBetween('m.tgl', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('m.idtap', $tapScopes))
            ->orderBy('m.idtap')->orderBy('s.namasf')->orderBy('o.nama_outlet')->orderBy('d.denom')
            ->select([
                'm.tgl', 'm.idsf', 's.namasf', 'm.owner_idsf', 'owner.namasf as owner_namasf', 'm.idtap', 'm.id_outlet',
                DB::raw('COALESCE(o.nama_outlet, non_digipos.outlet_name) as nama_outlet'),
                'm.iddenom', 'd.denom', 'd.kategori_inject', 'm.qty',
                DB::raw('COALESCE(m.unit_price, d.harga_jual, 0) as unit_price'),
                DB::raw('(m.qty * COALESCE(m.unit_price, d.harga_jual, 0)) as total'),
                'm.status',
            ])->cursor()->map(fn ($row) => [
                Carbon::parse($row->tgl)->format('d/m/Y'), $row->owner_idsf ?: $row->idsf, $row->owner_namasf ?: ($row->namasf ?: $row->idsf),
                (($row->idsf !== ($row->owner_idsf ?: $row->idsf)) ? ($row->namasf ?: $row->idsf) : ''),
                $row->idtap, $row->id_outlet, $row->nama_outlet ?: $row->id_outlet,
                $row->denom ?: $row->iddenom, $row->kategori_inject ?: '—', (int) $row->qty,
                (float) $row->unit_price, (float) $row->total, strtoupper((string) $row->status),
            ]);

        $adminSales = DB::table('keluarsf as k')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'k.iddenom')
            ->leftJoin('idsf as s', 's.idsf', '=', 'k.idsf')
            ->whereBetween('k.tgl', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('k.idtap', $tapScopes))
            ->orderBy('k.tgl')->orderBy('k.idtap')->orderBy('s.namasf')
            ->orderByRaw("CASE WHEN UPPER(COALESCE(d.product, '')) = 'SA' OR UPPER(COALESCE(d.kategori_inject, '')) = 'SA' OR UPPER(COALESCE(d.group_name, '')) = 'SA' OR UPPER(COALESCE(d.product_group, '')) IN ('SA', 'SP') OR UPPER(k.iddenom) LIKE 'SP%' THEN 0 ELSE 1 END")
            ->orderBy('d.denom')
            ->select([
                'k.tgl', 'k.idtap', 'k.idsf', 'k.id_outlet', 'k.iddenom', 's.namasf', 'k.tambahanket',
                'd.denom', 'd.kategori_inject', 'd.group_name', 'd.product_group', 'd.product', 'd.product_variant', 'k.qty',
            ])
            ->cursor()->map(function ($row) {
                $grouping = DenomGrouping::infer($row);
                if (in_array(strtoupper(trim((string) $row->product)), ['SA', 'PV'], true)) {
                    $grouping['product'] = strtoupper(trim((string) $row->product));
                }
                if (in_array(strtoupper(trim((string) $row->product_variant)), ['REGULER', 'SIMPATI', 'BYU', 'ROAMAX'], true)) {
                    $grouping['product_variant'] = strtoupper(trim((string) $row->product_variant));
                }
                $subProduct = match ($grouping['product'].'|'.$grouping['product_variant']) {
                    'SA|SIMPATI' => 'SA SIMPATI',
                    'SA|BYU' => 'SA BYU',
                    'PV|REGULER' => 'PV REGULER',
                    'PV|BYU' => 'PV BYU',
                    default => $grouping['product'].' '.$grouping['product_variant'],
                };

                return [
                    Carbon::parse($row->tgl)->format('d/m/Y'),
                    $row->idtap,
                    $row->idsf,
                    $row->namasf ?: $row->idsf,
                    $row->id_outlet,
                    $row->denom ?: $row->iddenom,
                    $grouping['product'],
                    $subProduct,
                    $grouping['product'] === 'PV' ? ($row->group_name ?: null) : null,
                    (int) $row->qty,
                    $row->tambahanket,
                ];
            });

        $consignments = DB::table('surya_sa_consignment_numbers as c')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'c.iddenom')
            ->leftJoin('idsf as s', 's.idsf', '=', 'c.idsf')
            ->leftJoin('appsdumais as o', 'o.id_outlet', '=', 'c.id_outlet')
            ->whereBetween('c.reported_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('c.idtap', $tapScopes))
            ->orderBy('c.reported_at')->orderBy('c.idtap')->orderBy('o.nama_outlet')
            ->select(['c.reported_at', 'c.idtap', 'c.idsf', 's.namasf', 'c.id_outlet', 'o.nama_outlet', 'c.iddenom', 'd.denom', 'c.serial_number', 'c.status', 'c.notes'])
            ->cursor()
            ->map(fn ($row) => [
                Carbon::parse($row->reported_at)->format('d/m/Y H:i:s'),
                $row->idtap,
                $row->idsf,
                $row->namasf ?: $row->idsf,
                $row->id_outlet,
                $row->nama_outlet ?: $row->id_outlet,
                $row->denom ?: ($row->iddenom ?: '—'),
                $row->serial_number,
                strtoupper((string) $row->status),
                $row->notes,
                'POSISI TERKINI',
                '—',
                $row->id_outlet,
            ]);

        $currentConsignmentDenoms = DB::table('surya_sa_consignment_numbers')
            ->select('serial_number')
            ->selectRaw('MAX(iddenom) as iddenom')
            ->groupBy('serial_number');

        $consignmentMovements = DB::table('surya_sa_consignment_movements as h')
            ->leftJoinSub($currentConsignmentDenoms, 'current_c', 'current_c.serial_number', '=', 'h.serial_number')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'current_c.iddenom')
            ->leftJoin('appsdumais as from_o', 'from_o.id_outlet', '=', 'h.from_id_outlet')
            ->leftJoin('appsdumais as to_o', 'to_o.id_outlet', '=', 'h.to_id_outlet')
            ->leftJoin('idsf as s', 's.idsf', '=', 'h.idsf')
            ->whereBetween('h.moved_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('h.idtap', $tapScopes))
            ->orderBy('h.moved_at')
            ->select(['h.moved_at', 'h.serial_number', 'h.from_id_outlet', 'from_o.nama_outlet as from_name', 'h.to_id_outlet', 'to_o.nama_outlet as to_name', 'h.idtap', 'h.idsf', 's.namasf', 'h.receipt_id', 'current_c.iddenom', 'd.denom'])
            ->cursor()
            ->map(fn ($row) => [
                Carbon::parse($row->moved_at)->format('d/m/Y H:i:s'), $row->idtap, $row->idsf,
                $row->namasf ?: $row->idsf, $row->to_id_outlet, $row->to_name ?: $row->to_id_outlet,
                $row->denom ?: ($row->iddenom ?: '—'), $row->serial_number, 'MIGRATED', 'Perpindahan konsinyasi', 'RIWAYAT MIGRASI',
                $row->from_id_outlet ?: '—', $row->to_id_outlet,
            ]);

        $consignments = $consignments->merge($consignmentMovements);

        $path = tempnam(storage_path('app'), 'surya-visits-');
        if ($path === false) {
            throw new \RuntimeException('Tidak dapat menyiapkan file ekspor.');
        }

        try {
            app(\App\Exports\SuryaVisitStreamingWorkbook::class)->write($rows, $sales, $adminSales, $consignments, $path);
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        }

        return response()->download($path, "surya-penjualan-{$startDate}-sampai-{$endDate}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function showLeaderLogin()
    {
        return redirect('/');
    }

    public function leaderLogin(Request $request)
    {
        return redirect('/');
    }

    public function leaderLogout(Request $request)
    {
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        $request->session()->flush();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $response = redirect()->route('/')->with('success', 'Akses SURYA ditutup.');
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function hasSuryaAccess(Request $request): bool
    {
        if (! Auth::check()) {
            return false;
        }

        $username = strtolower(trim((string) Auth::user()->username));

        return Auth::user()->isSuperAdmin()
            || in_array($username, ['gm', 'gm_cluster', 'branch_dumai', 'admin_cluster', 'cluster_dumai', 'cluster_rohil'], true)
            || str_starts_with($username, 'asmen_');
    }

    private function isSuryaAdminSuper(): bool
    {
        return Auth::user()?->isSuperAdmin() ?? false;
    }

    // Dataset panel Detail Visit. Rekap visit, outlet Non-Digipos, dan approval dirakit di bagian ini.
    private function buildLeaderDashboard(string $visitDate): array
    {
        $tapScopes = $this->suryaTapScopes();
        // Modul performa lama sengaja tidak dibaca lagi. Dashboard SURYA saat ini
        // hanya memakai master outlet, visit, dan transaksi dari SURYA Mobile.
        return [
            'summary' => $this->mobileSalesSummary($visitDate, $tapScopes),
            'areas' => [],
            'tapRows' => [],
            'riskTaps' => [],
            'growthTaps' => [],
            'leaderActions' => [],
            'outletPoints' => [],
            'clusterCoverage' => ['groups' => []],
            'coveragePoints' => [],
            'competitionPoints' => [],
            'monitoringUpdateDate' => null,
            'visitDetails' => $this->buildVisitDetails($visitDate, $tapScopes),
            'nonDigiposVisitDetails' => $this->buildNonDigiposVisitDetails($visitDate, $tapScopes),
            'approvalVisits' => $this->buildApprovalVisits($visitDate, $tapScopes),
            'visitDate' => $visitDate,
        ];
    }

    private function mobileSalesSummary(string $visitDate, ?array $tapScopes): array
    {
        $rows = DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->whereDate('m.tgl', $visitDate)
            ->where('m.status', 'approved')
            ->when($tapScopes !== null, fn ($q) => $q->whereIn('m.idtap', $tapScopes))
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) IN ('SA', 'SP') THEN m.qty ELSE 0 END), 0) AS st_sa")
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) = 'PV' THEN m.qty ELSE 0 END), 0) AS st_pv")
            ->first();

        return ['st_sa' => (int) ($rows->st_sa ?? 0), 'st_pv' => (int) ($rows->st_pv ?? 0), 'trx_cvm' => 0];
    }

    private function currentMonthSalesByOutlet(?array $tapScopes, $outletIds = null): array
    {
        $cutoff = now('Asia/Jakarta')->subDay();
        $monthStart = $cutoff->copy()->startOfMonth()->toDateString();
        $cutoffDate = $cutoff->toDateString();
        $ids = $outletIds ? collect($outletIds)->map(fn ($id) => (string) $id)->all() : null;

        $legacy = \App\Support\SalesSource::legacy('k')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'k.iddenom')
            ->whereBetween('k.tgl', [$monthStart, $cutoffDate])
            ->when($tapScopes !== null, fn ($q) => $q->whereIn('k.idtap', $tapScopes))
            ->when($ids !== null, fn ($q) => $q->whereIn('k.id_outlet', $ids))
            ->groupBy('k.id_outlet')
            ->select('k.id_outlet')
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) IN ('SA', 'SP') THEN k.qty ELSE 0 END), 0) AS m_stsa")
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) = 'PV' THEN k.qty ELSE 0 END), 0) AS m_stpv")
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);

        $approved = \App\Support\SalesSource::mobile('m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->where('m.status', 'approved')
            ->whereBetween('m.tgl', [$monthStart, $cutoffDate])
            ->when($tapScopes !== null, fn ($q) => $q->whereIn('m.idtap', $tapScopes))
            ->when($ids !== null, fn ($q) => $q->whereIn('m.id_outlet', $ids))
            ->groupBy('m.id_outlet')
            ->select('m.id_outlet')
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) IN ('SA', 'SP') THEN m.qty ELSE 0 END), 0) AS m_stsa")
            ->selectRaw("COALESCE(SUM(CASE WHEN UPPER(COALESCE(d.product_group, 'PV')) = 'PV' THEN m.qty ELSE 0 END), 0) AS m_stpv")
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);

        $rows = $legacy->union($approved)->map(function ($row, $id) use ($legacy, $approved) {
            return (object) [
                'id_outlet' => $id,
                'm_stsa' => (int) ($legacy->get($id)->m_stsa ?? 0) + (int) ($approved->get($id)->m_stsa ?? 0),
                'm_stpv' => (int) ($legacy->get($id)->m_stpv ?? 0) + (int) ($approved->get($id)->m_stpv ?? 0),
            ];
        });

        return $rows->all();
    }

    private function buildVisitDetails(string $visitDate, ?array $tapScopes = null): array
    {
        $dayStart = Carbon::parse($visitDate, 'Asia/Jakarta')->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $actualRows = DB::table('surya_visits')
            ->where('visited_at', '>=', $dayStart->toDateTimeString())
            ->where('visited_at', '<', $dayEnd->toDateTimeString())
            ->where('visit_type', '!=', 'non_digipos')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('idtap', $tapScopes))
            ->orderBy('visited_at')
            ->get(['id', 'visited_at', 'checkout_at', 'idsf', 'idtap', 'id_outlet', 'gps_status', 'checkout_reason', 'photo_front_path']);

        $salesRows = DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->where('m.tgl', '>=', $dayStart->toDateTimeString())
            ->where('m.tgl', '<', $dayEnd->toDateTimeString())
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('m.idtap', $tapScopes))
            ->whereIn('m.status', ['pending', 'approved'])
            ->get([
                // Rekap SURYA mengikuti petugas yang benar-benar melakukan
                // visit/input. owner_idsf hanya menentukan stok dan grouping
                // approval mobile, bukan pemilik aktivitas lapangan.
                'm.idsf',
                'm.owner_idsf',
                'm.id_outlet',
                'm.qty',
                'm.iddenom',
                'd.denom',
                'd.group_name',
            ]);

        $consignmentRows = DB::table('surya_sa_consignment_numbers')
            ->where('reported_at', '>=', $dayStart->toDateTimeString())
            ->where('reported_at', '<', $dayEnd->toDateTimeString())
            ->where('status', 'consigned')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('idtap', $tapScopes))
            ->get(['idsf', 'id_outlet', 'serial_number']);

        $activeSfIds = $actualRows->pluck('idsf')
            ->merge($salesRows->pluck('idsf'))
            ->merge($consignmentRows->pluck('idsf'))
            ->filter()
            ->unique()
            ->values();

        if ($activeSfIds->isEmpty()) {
            return [];
        }

        $actualBySf = $actualRows->groupBy('idsf');
        $salesBySf = $salesRows->groupBy('idsf');
        $consignmentBySf = $consignmentRows->groupBy('idsf');
        $outletMaster = DB::table('appsdumais')
            ->whereIn('id_outlet', $actualRows->pluck('id_outlet')->filter()->unique()->all())
            ->get(['id_outlet', 'nama_outlet', 'pjp'])
            ->keyBy('id_outlet');

        $pjpDay = [
            'Sunday' => 'Minggu', 'Monday' => 'Senin', 'Tuesday' => 'Selasa',
            'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat',
            'Saturday' => 'Sabtu',
        ][Carbon::parse($visitDate)->format('l')];

        $pjpCountsBySalesForce = DB::table('appsdumais')
            ->whereRaw('UPPER(TRIM(pjp)) = ?', [mb_strtoupper($pjpDay)])
            ->whereNotNull('sf')
            ->get(['sf'])
            ->countBy(fn ($outlet) => mb_strtoupper(trim((string) $outlet->sf)));

        return DB::table('idsf')
            ->whereIn('idsf', $activeSfIds)
            ->orderBy('idtap')
            ->orderBy('namasf')
            ->get(['idsf', 'namasf', 'idtap'])
            ->map(function ($sf) use ($actualBySf, $salesBySf, $consignmentBySf, $outletMaster, $pjpDay, $pjpCountsBySalesForce) {
                $actual = $actualBySf->get($sf->idsf, collect());
                $sales = $salesBySf->get($sf->idsf, collect());
                $consignments = $consignmentBySf->get($sf->idsf, collect());
                $effectiveOutlets = $sales->pluck('id_outlet')
                    ->merge($consignments->pluck('id_outlet'))
                    ->filter()
                    ->unique();

                $saSales = $sales->filter(function ($row) {
                    $group = strtoupper(trim((string) ($row->group_name ?? '')));
                    $id = strtoupper((string) ($row->iddenom ?? ''));

                    return $group === 'SA' || str_starts_with($id, 'SA_');
                })->sum(fn ($row) => (int) $row->qty);

                $pvSales = $sales->reject(function ($row) {
                    $group = strtoupper(trim((string) ($row->group_name ?? '')));
                    $id = strtoupper((string) ($row->iddenom ?? ''));

                    return $group === 'SA' || str_starts_with($id, 'SA_');
                })->sum(fn ($row) => (int) $row->qty);

                $salesByOutlet = $sales->groupBy('id_outlet');
                $consignmentByOutlet = $consignments->groupBy('id_outlet');
                $actualDetails = $actual->groupBy('id_outlet')->map(function ($visits, $idOutlet) use ($outletMaster, $pjpDay, $salesByOutlet, $consignmentByOutlet) {
                    $visit = $visits->sortByDesc('visited_at')->first();
                    $master = $outletMaster->get($idOutlet);
                    $outletSales = $salesByOutlet->get($idOutlet, collect());
                    $outletConsignments = $consignmentByOutlet->get($idOutlet, collect());
                    $saItems = $outletSales->filter(function ($row) {
                        $group = strtoupper(trim((string) ($row->group_name ?? '')));
                        $id = strtoupper((string) ($row->iddenom ?? ''));

                        return $group === 'SA' || str_starts_with($id, 'SA_');
                    });
                    $pvItems = $outletSales->reject(function ($row) {
                        $group = strtoupper(trim((string) ($row->group_name ?? '')));
                        $id = strtoupper((string) ($row->iddenom ?? ''));

                        return $group === 'SA' || str_starts_with($id, 'SA_');
                    });
                    $sa = $saItems->sum(fn ($row) => (int) $row->qty);
                    $pv = $pvItems->sum(fn ($row) => (int) $row->qty);
                    $durationMinutes = $visit->checkout_at
                        ? max(0, Carbon::parse($visit->visited_at)->diffInMinutes(Carbon::parse($visit->checkout_at)))
                        : null;

                    return [
                        'id_outlet' => (string) $idOutlet,
                        'outlet_name' => $master->nama_outlet ?? (string) $idOutlet,
                        'visited_at' => $visit->visited_at,
                        'checkout_at' => $visit->checkout_at,
                        'duration_minutes' => $durationMinutes,
                        'gps_status' => $visit->gps_status,
                        'checkout_reason' => $visit->checkout_reason,
                        'total_pv' => $pv,
                        'total_sa' => $sa,
                        'consignment_qty' => $outletConsignments->count(),
                        'pv_items' => $pvItems->map(fn ($row) => ['name' => $row->denom ?: $row->iddenom, 'qty' => (int) $row->qty])->values()->all(),
                        'sa_items' => $saItems->map(fn ($row) => ['name' => $row->denom ?: $row->iddenom, 'qty' => (int) $row->qty])->values()->all(),
                        'consignment_numbers' => $outletConsignments->pluck('serial_number')->filter()->values()->all(),
                        'is_pjp' => strcasecmp(trim((string) ($master->pjp ?? '')), $pjpDay) === 0,
                        'effective' => $outletSales->isNotEmpty() || $outletConsignments->isNotEmpty(),
                        'front_thumbnail_url' => $this->visitPhotoUrl($visit->photo_front_path, true),
                        'front_photo_url' => $this->visitPhotoUrl($visit->photo_front_path),
                    ];
                })->values()->all();

                $nonPjp = collect($actualDetails)->where('is_pjp', false)->count();
                $nonBuying = collect($actualDetails)->where('effective', false)->count();
                // Actual Call mencakup semua outlet yang dikunjungi, termasuk Extra Call.
                // Persentase PJP tetap memakai kunjungan yang sesuai jadwal saja.
                $actualCall = count($actualDetails);
                $pjpActualCall = collect($actualDetails)->where('is_pjp', true)->count();
                $pjpTotal = (int) $pjpCountsBySalesForce->get(mb_strtoupper(trim((string) $sf->namasf)), 0);

                return [
                    'sfcode' => $sf->idsf,
                    'name' => $sf->namasf,
                    'tap' => $sf->idtap,
                    'cluster' => $this->clusterForTap((string) $sf->idtap),
                    'pjp_total' => $pjpTotal,
                    'actual_call' => $actualCall,
                    'pjp_actual_call' => $pjpActualCall,
                    'visit_percentage' => $pjpTotal > 0 ? round(($actualCall / $pjpTotal) * 100, 1) : 0,
                    'effective_call' => $effectiveOutlets->count(),
                    'non_pjp' => $nonPjp,
                    'non_buying' => $nonBuying,
                    'total_pv' => $pvSales,
                    'total_sa' => $saSales,
                    'outlets' => $actualDetails,
                ];
            })
            ->values()
            ->all();
    }

    private function buildNonDigiposVisitDetails(string $visitDate, ?array $tapScopes = null): array
    {
        $approvalSelects = [
            'v.id', 'v.id_outlet', 'v.idtap', 'v.idsf', 'v.visited_at', 'v.gps_status',
            'v.distance_meters', 'v.photo_front_path', 'v.photo_inside_path', 'v.notes',
        ];
        if (Schema::hasColumn('surya_visits', 'branding_dominance')) {
            $approvalSelects[] = 'v.branding_dominance';
            $approvalSelects[] = 'v.branding_quality';
        }

        $dayStart = Carbon::parse($visitDate, 'Asia/Jakarta')->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $visits = DB::table('surya_visits as v')
            ->leftJoin('idsf as sf', 'sf.idsf', '=', 'v.idsf')
            ->leftJoin('idsf as owner_sf', 'owner_sf.idsf', '=', 'v.stock_owner_idsf')
            ->where('v.visited_at', '>=', $dayStart->toDateTimeString())
            ->where('v.visited_at', '<', $dayEnd->toDateTimeString())
            ->where('v.visit_type', 'non_digipos')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('v.idtap', $tapScopes))
            ->orderByDesc('v.visited_at')
            ->get([
                'v.id', 'v.visited_at', 'v.checkout_at', 'v.id_outlet', 'v.outlet_name', 'v.owner_name',
                'v.phone_number', 'v.outlet_address', 'v.idtap', 'v.idsf', 'sf.namasf',
                'v.stock_owner_idsf', 'owner_sf.namasf as stock_owner_name', 'v.gps_status',
            ]);

        if ($visits->isEmpty()) {
            return [];
        }

        $sales = DB::table('mobile_penjualan as m')
            ->leftJoin('denom as d', 'd.iddenom', '=', 'm.iddenom')
            ->where('m.tgl', '>=', $dayStart->toDateTimeString())
            ->where('m.tgl', '<', $dayEnd->toDateTimeString())
            ->whereIn('m.id_outlet', $visits->pluck('id_outlet')->unique())
            ->whereIn('m.status', ['pending', 'approved'])
            ->get(['m.id_outlet', 'm.qty', 'm.iddenom', 'm.status', 'd.denom', 'd.product_group', 'd.group_name'])
            ->groupBy(fn ($row) => (string) $row->id_outlet);

        return $visits->map(function ($visit) use ($sales) {
            $items = $sales->get((string) $visit->id_outlet, collect());
            $saItems = $items->filter(function ($item) {
                $group = strtoupper(trim((string) ($item->product_group ?: $item->group_name)));
                return in_array($group, ['SA', 'SP'], true) || str_starts_with(strtoupper((string) $item->iddenom), 'SA_');
            });
            $pvItems = $items->reject(function ($item) {
                $group = strtoupper(trim((string) ($item->product_group ?: $item->group_name)));
                return in_array($group, ['SA', 'SP'], true) || str_starts_with(strtoupper((string) $item->iddenom), 'SA_');
            });

            return [
                'id' => $visit->id,
                'visited_at' => $visit->visited_at,
                'checkout_at' => $visit->checkout_at,
                'id_outlet' => $visit->id_outlet,
                'outlet_name' => $visit->outlet_name ?: $visit->id_outlet,
                'owner_name' => $visit->owner_name,
                'phone_number' => $visit->phone_number,
                'outlet_address' => $visit->outlet_address,
                'idsf' => $visit->idsf,
                'sf_name' => $visit->namasf ?: $visit->idsf,
                'stock_owner' => $visit->stock_owner_name ?: ($visit->stock_owner_idsf ?: '—'),
                'tap' => $visit->idtap,
                'gps_status' => strtoupper(str_replace('_', ' ', (string) $visit->gps_status)),
                'total_sa' => (int) $saItems->sum('qty'),
                'total_pv' => (int) $pvItems->sum('qty'),
                'total_qty' => (int) $items->sum('qty'),
                'products' => $items->groupBy('iddenom')->map(function ($rows) {
                    $first = $rows->first();
                    return ['name' => $first->denom ?: $first->iddenom, 'qty' => (int) $rows->sum('qty')];
                })->values()->all(),
            ];
        })->values()->all();
    }

    private function buildApprovalVisits(string $visitDate, ?array $tapScopes = null): array
    {
        $dayStart = Carbon::parse($visitDate, 'Asia/Jakarta')->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $approvalSelects = [
            'v.id', 'v.id_outlet', 'v.idtap', 'v.idsf', 'v.visited_at', 'v.gps_status',
            'v.distance_meters', 'v.latitude as visit_latitude', 'v.longitude as visit_longitude',
            'v.photo_front_path', 'v.photo_inside_path', 'v.notes',
        ];
        if (Schema::hasColumn('surya_visits', 'branding_dominance')) {
            $approvalSelects[] = 'v.branding_dominance';
            $approvalSelects[] = 'v.branding_quality';
        }

        $visits = DB::table('surya_visits as v')
            ->leftJoin('appsdumais as o', 'o.id_outlet', '=', 'v.id_outlet')
            ->leftJoin('idsf as s', 's.idsf', '=', 'v.idsf')
            ->where('v.visited_at', '>=', $dayStart->toDateTimeString())
            ->where('v.visited_at', '<', $dayEnd->toDateTimeString())
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('v.idtap', $tapScopes))
            ->orderByRaw("CASE WHEN v.gps_status = 'pending_admin' THEN 0 ELSE 1 END")
            ->orderByDesc('v.visited_at')
            ->get(array_merge($approvalSelects, [
                'o.nama_outlet', 'o.latitude as digipos_latitude', 'o.longitude as digipos_longitude', 's.namasf',
            ]));

        $receiptPhotos = collect();
        if (Schema::hasColumn('mobile_sales_receipts', 'receipt_photo_path') && $visits->isNotEmpty()) {
            $receiptPhotos = DB::table('mobile_sales_receipts')
                ->where('tgl', '>=', $dayStart->toDateTimeString())
                ->where('tgl', '<', $dayEnd->toDateTimeString())
                ->whereIn('id_outlet', $visits->pluck('id_outlet')->filter()->unique()->all())
                ->whereNotNull('receipt_photo_path')
                ->orderBy('id')
                ->get(['id', 'id_outlet', 'idsf', 'tgl', 'receipt_photo_path'])
                ->groupBy(fn ($receipt) => implode('|', [
                    (string) $receipt->id_outlet,
                    (string) $receipt->idsf,
                    Carbon::parse($receipt->tgl)->toDateString(),
                ]));
        }

        return $visits
            ->map(function ($visit) {
                $distanceToDigipos = app(SuryaOutletCoordinates::class)->coordinateDistance(
                    $visit->visit_latitude,
                    $visit->visit_longitude,
                    $visit->digipos_latitude,
                    $visit->digipos_longitude,
                );
                $visit->digipos_distance_meters = $distanceToDigipos === null ? null : round($distanceToDigipos, 1);
                $visit->digipos_match = $distanceToDigipos === null
                    ? null
                    : $distanceToDigipos <= SuryaOutletCoordinates::DIGIPOS_MATCH_TOLERANCE_METERS;
                $visit->front_photo_url = $this->visitPhotoUrl($visit->photo_front_path);
                $visit->front_thumbnail_url = $this->visitPhotoUrl($visit->photo_front_path, true);
                $visit->inside_photo_url = $this->visitPhotoUrl($visit->photo_inside_path);
                $visit->inside_thumbnail_url = $this->visitPhotoUrl($visit->photo_inside_path, true);

                return $visit;
            })
            ->map(function ($visit) use ($receiptPhotos) {
                $key = implode('|', [
                    (string) $visit->id_outlet,
                    (string) $visit->idsf,
                    Carbon::parse($visit->visited_at)->toDateString(),
                ]);
                $visit->receipt_photos = $receiptPhotos->get($key, collect())
                    ->map(fn ($receipt) => [
                        'id' => (int) $receipt->id,
                        'url' => $this->visitPhotoUrl($receipt->receipt_photo_path),
                        'thumbnail_url' => $this->visitPhotoUrl($receipt->receipt_photo_path, true),
                    ])
                    ->filter(fn ($photo) => $photo['url'] !== null)
                    ->values()
                    ->all();

                return $visit;
            })
            ->all();
    }

    /** Return null for unrestricted users, otherwise the exact tap list allowed in SURYA. */
    protected function suryaTapScopes(): ?array
    {
        return SuryaTapScope::forUser(Auth::user(), session('idtap'));
    }

    private function visitPhotoUrl(?string $path, bool $thumbnail = false): ?string
    {
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        if ($thumbnail) {
            $thumbnailPath = OptimizedImageStorage::thumbnailPathFor($path);
            if (Storage::disk('public')->exists($thumbnailPath)) {
                $path = $thumbnailPath;
            }
        }

        return '/storage/'.ltrim($path, '/');
    }

    private function clusterForTap(string $tap): string
    {
        $tap = strtoupper(trim($tap));

        return in_array($tap, ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING'], true)
            ? 'DUMAI BENGKALIS'
            : (in_array($tap, ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'], true)
                ? 'ROKAN HILIR'
                : '-');
    }

    private function buildPvMonitoring(): array
    {
        return $this->buildPerformanceMonitoring([
            'segments' => [
                ['key' => 'reg_1d', 'label' => 'REG 1D', 'short_label' => '1D', 'category' => 'reg', 'm1' => 'pvreg_1d_m1', 'mtd' => 'pvreg_1d_m'],
                ['key' => 'reg_2d', 'label' => 'REG 2D', 'short_label' => '2D', 'category' => 'reg', 'm1' => 'pvreg_2d_m1', 'mtd' => 'pvreg_2d_m'],
                ['key' => 'reg_3d', 'label' => 'REG 3D', 'short_label' => '3D', 'category' => 'reg', 'm1' => 'pvreg_3d_m1', 'mtd' => 'pvreg_3d_m'],
                ['key' => 'reg_5d', 'label' => 'REG 5D', 'short_label' => '5D', 'category' => 'reg', 'm1' => 'pvreg_5d_m1', 'mtd' => 'pvreg_5d_m'],
                ['key' => 'reg_7d', 'label' => 'REG 7D', 'short_label' => '7D', 'category' => 'reg', 'm1' => 'pvreg_7d_m1', 'mtd' => 'pvreg_7d_m'],
                ['key' => 'reg_28d', 'label' => 'REG 28D', 'short_label' => '28D', 'category' => 'reg', 'm1' => 'pvreg_28d_m1', 'mtd' => 'pvreg_28d_m'],
                ['key' => 'reg_30d', 'label' => 'REG 30D', 'short_label' => '30D', 'category' => 'reg', 'm1' => 'pvreg_30d_m1', 'mtd' => 'pvreg_30d_m'],
                ['key' => 'byu_1d', 'label' => 'BYU 1D', 'short_label' => '1D', 'category' => 'byu', 'm1' => 'pvbyu_1d_m1', 'mtd' => 'pvbyu_1d_m'],
                ['key' => 'byu_2d', 'label' => 'BYU 2D', 'short_label' => '2D', 'category' => 'byu', 'm1' => 'pvbyu_2d_m1', 'mtd' => 'pvbyu_2d_m'],
                ['key' => 'byu_3d', 'label' => 'BYU 3D', 'short_label' => '3D', 'category' => 'byu', 'm1' => 'pvbyu_3d_m1', 'mtd' => 'pvbyu_3d_m'],
                ['key' => 'byu_5d', 'label' => 'BYU 5D', 'short_label' => '5D', 'category' => 'byu', 'm1' => 'pvbyu_5d_m1', 'mtd' => 'pvbyu_5d_m'],
                ['key' => 'byu_7d', 'label' => 'BYU 7D', 'short_label' => '7D', 'category' => 'byu', 'm1' => 'pvbyu_7d_m1', 'mtd' => 'pvbyu_7d_m'],
                ['key' => 'byu_14d', 'label' => 'BYU 14D', 'short_label' => '14D', 'category' => 'byu', 'm1' => 'pvbyu_14d_m1', 'mtd' => 'pvbyu_14d_m'],
                ['key' => 'byu_30d', 'label' => 'BYU 30D', 'short_label' => '30D', 'category' => 'byu', 'm1' => 'pvbyu_30d_m1', 'mtd' => 'pvbyu_30d_m'],
            ],
            'categories' => [
                ['key' => 'all', 'label' => 'ALL'],
                ['key' => 'reg', 'label' => 'REG'],
                ['key' => 'byu', 'label' => 'BYU'],
            ],
            'total_columns' => [
                'reg' => ['m1' => 'total_pvreg_m1', 'mtd' => 'total_pvreg_m'],
                'byu' => ['m1' => 'total_pvbyu_m1', 'mtd' => 'total_pvbyu_m'],
            ],
        ]);
    }

    private function buildSaMonitoring(): array
    {
        return $this->buildPerformanceMonitoring([
            'segments' => [
                ['key' => 'sa', 'label' => 'SA', 'short_label' => 'SA', 'category' => 'sa', 'm1' => 'sp_simpati_m1', 'mtd' => 'sp_simpati_m'],
                ['key' => 'byu', 'label' => 'BYU', 'short_label' => 'BYU', 'category' => 'byu', 'm1' => 'sp_byu_m1', 'mtd' => 'sp_byu_m'],
            ],
            'categories' => [
                ['key' => 'all', 'label' => 'ALL'],
            ],
            'total_columns' => [
                'all' => ['m1' => 'total_sp_m1', 'mtd' => 'total_sp_m'],
                'sa' => ['m1' => 'sp_simpati_m1', 'mtd' => 'sp_simpati_m'],
                'byu' => ['m1' => 'sp_byu_m1', 'mtd' => 'sp_byu_m'],
            ],
        ]);
    }

    private function buildCvmMonitoring(): array
    {
        return $this->buildPerformanceMonitoring([
            'segments' => [
                ['key' => 'cvm', 'label' => 'CVM', 'short_label' => 'CVM', 'category' => 'cvm', 'm1' => 'cvm_m1', 'mtd' => 'cvm_m'],
                ['key' => 'comsak', 'label' => 'COMSAK', 'short_label' => 'COMSAK', 'category' => 'comsak', 'm1' => 'comsak_m1', 'mtd' => 'comsak_m'],
                ['key' => 'insak', 'label' => 'INSAK', 'short_label' => 'INSAK', 'category' => 'insak', 'm1' => 'insak_m1', 'mtd' => 'insak_m'],
                ['key' => 'super_seru', 'label' => 'SUPER SERU', 'short_label' => 'SUPER SERU', 'category' => 'super_seru', 'm1' => 'ss_m1', 'mtd' => 'ss_m'],
                ['key' => 'hot_promo', 'label' => 'HOT PROMO', 'short_label' => 'HOT PROMO', 'category' => 'hot_promo', 'm1' => 'hot_promo_m1', 'mtd' => 'hot_promo_m'],
            ],
            'categories' => [
                ['key' => 'all', 'label' => 'ALL'],
            ],
        ]);
    }

    private function buildPerformanceMonitoring(array $config): array
    {
        $tableColumns = collect(DB::getSchemaBuilder()->getColumnListing('outlet_performance'))->flip();
        $segments = collect($config['segments'] ?? [])
            ->filter(fn ($column) => $tableColumns->has($column['m1']) && $tableColumns->has($column['mtd']))
            ->map(fn ($column) => array_merge($column, [
                'm1_alias' => $column['key'] . '_m1',
                'mtd_alias' => $column['key'] . '_mtd',
            ]))
            ->values();
        $validities = $segments->pluck('key')->values();
        $validityHeaders = $segments
            ->mapWithKeys(fn ($column) => [
                $column['key'] => [
                    'label' => $column['label'],
                    'short_label' => $column['short_label'],
                    'category' => $column['category'],
                ],
            ])
            ->all();
        $categories = collect($config['categories'] ?? [])
            ->map(function ($category) use ($segments) {
                $validities = $category['validities'] ?? (
                    $category['key'] === 'all'
                        ? $segments->pluck('key')->values()->all()
                        : $segments->where('category', $category['key'])->pluck('key')->values()->all()
                );

                return array_merge($category, ['validities' => $validities]);
            })
            ->filter(fn ($category) => !empty($category['validities']))
            ->values();
        $totalColumns = collect($config['total_columns'] ?? [])
            ->filter(fn ($columns) => $tableColumns->has($columns['m1']) && $tableColumns->has($columns['mtd']))
            ->map(fn ($columns, $key) => [
                'key' => $key,
                'm1' => $columns['m1'],
                'mtd' => $columns['mtd'],
                'm1_alias' => $key . '_total_m1',
                'mtd_alias' => $key . '_total_mtd',
            ]);
        $selectColumns = $segments
            ->flatMap(fn ($column) => [
                "COALESCE(op.`{$column['m1']}`, 0) as `{$column['m1_alias']}`",
                "COALESCE(op.`{$column['mtd']}`, 0) as `{$column['mtd_alias']}`",
            ])
            ->concat($totalColumns->flatMap(fn ($column) => [
                "COALESCE(op.`{$column['m1']}`, 0) as `{$column['m1_alias']}`",
                "COALESCE(op.`{$column['mtd']}`, 0) as `{$column['mtd_alias']}`",
            ]))
            ->implode(', ');

        if ($segments->isEmpty() || $categories->isEmpty() || $selectColumns === '') {
            return [
                'categories' => [],
                'categoryValidities' => [],
                'validityHeaders' => [],
                'validities' => [],
                'rows' => [],
                'clusterSummary' => [],
                'period' => ['m1' => 'Outlet performance M-1', 'mtd' => 'Outlet performance MTD'],
            ];
        }

        $rows = DB::table('outlet_performance as op')
            ->join('appsdumais as a', 'a.id_outlet', '=', 'op.id_outlet')
            ->whereNotNull('a.sf')
            ->where('a.sf', '!=', '')
            ->where('a.sf', '!=', 'UNMAPPING')
            ->select('a.id_outlet', 'a.tap', 'a.sf as namasf', 'a.kecamatan')
            ->selectRaw($selectColumns)
            ->get();

        $latestUpdate = DB::table('outlet_performance')
            ->whereNotNull('tgl_update')
            ->where('tgl_update', '!=', '')
            ->max('tgl_update');
        $latestUpdateText = null;
        if ($latestUpdate) {
            try {
                $latestUpdateText = \Carbon\Carbon::parse($latestUpdate)->format('d M Y');
            } catch (\Throwable $e) {
                $latestUpdateText = (string) $latestUpdate;
            }
        }

        $calculateMom = fn ($mtd, $m1) => $m1 > 0 ? round((($mtd - $m1) / $m1) * 100, 1) : ($mtd > 0 ? 100 : 0);
        $clusterGroups = collect([
            'dumai_bengkalis' => [
                'label' => 'Dumai Bengkalis',
                'order' => 1,
                'taps' => ['DUMAI', 'DURI', 'BENGKALIS', 'RUPAT', 'SEI PAKNING'],
            ],
            'rokan_hilir' => [
                'label' => 'Rokan Hilir',
                'order' => 2,
                'taps' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
            ],
        ]);
        $tapClusterMap = $clusterGroups
            ->flatMap(fn ($group) => collect($group['taps'])->mapWithKeys(fn ($tap, $tapIndex) => [
                $tap => ['label' => $group['label'], 'order' => $group['order'], 'tap_order' => $tapIndex + 1],
            ]));
        $clusterForTap = fn ($tap) => $tapClusterMap->get(strtoupper(trim((string) $tap)), [
            'label' => 'Cluster Lain',
            'order' => 99,
            'tap_order' => 999,
        ]);

        $makeValues = function ($items) use ($segments, $categories, $totalColumns, $calculateMom) {
            $values = [];
            foreach ($categories as $category) {
                foreach ($segments as $column) {
                    $values[$category['key']][$column['key']] = ['m1' => 0, 'mtd' => 0, 'mom' => 0];
                }
            }

            foreach ($segments as $column) {
                $m1 = (int) $items->sum($column['m1_alias']);
                $mtd = (int) $items->sum($column['mtd_alias']);
                $categoryKeys = collect(['all', $column['category']])
                    ->unique()
                    ->filter(fn ($categoryKey) => $categories->contains('key', $categoryKey));

                foreach ($categoryKeys as $categoryKey) {
                    $values[$categoryKey][$column['key']] = [
                        'm1' => $m1,
                        'mtd' => $mtd,
                        'mom' => $calculateMom($mtd, $m1),
                    ];
                }
            }

            $categoryTotal = function (string $categoryKey, string $period) use ($items, $values, $categories, $totalColumns) {
                $totalColumn = $totalColumns->firstWhere('key', $categoryKey);
                if ($totalColumn) {
                    return (int) $items->sum($period === 'm1' ? $totalColumn['m1_alias'] : $totalColumn['mtd_alias']);
                }

                $category = $categories->firstWhere('key', $categoryKey);
                return (int) collect($category['validities'] ?? [])->sum(fn ($validity) => $values[$categoryKey][$validity][$period] ?? 0);
            };

            foreach ($categories as $category) {
                if ($category['key'] === 'all' && !$totalColumns->has('all')) {
                    $sourceCategories = collect($segments)->pluck('category')->unique()->values();
                    if ($sourceCategories->every(fn ($categoryKey) => $categories->contains('key', $categoryKey))) {
                        $totalM1 = (int) $sourceCategories->sum(fn ($categoryKey) => $categoryTotal($categoryKey, 'm1'));
                        $totalMtd = (int) $sourceCategories->sum(fn ($categoryKey) => $categoryTotal($categoryKey, 'mtd'));
                    } else {
                        $totalM1 = $categoryTotal($category['key'], 'm1');
                        $totalMtd = $categoryTotal($category['key'], 'mtd');
                    }
                } else {
                    $totalM1 = $categoryTotal($category['key'], 'm1');
                    $totalMtd = $categoryTotal($category['key'], 'mtd');
                }

                $values[$category['key']]['grand_total'] = [
                    'm1' => $totalM1,
                    'mtd' => $totalMtd,
                    'mom' => $calculateMom($totalMtd, $totalM1),
                ];
            }

            return $values;
        };

        $sfRows = $rows->groupBy(fn ($row) => strtoupper(trim((string) $row->tap)) . '|' . strtoupper(trim((string) $row->namasf)))->map(function ($items) use ($makeValues, $clusterForTap) {
            $first = $items->first();
            $district = $items
                ->whereNotNull('kecamatan')
                ->where('kecamatan', '!=', '')
                ->countBy('kecamatan')
                ->sortDesc()
                ->keys()
                ->first();
            $cluster = $clusterForTap($first->tap);

            return [
                'dimension' => 'sf',
                'row_type' => 'detail',
                'name' => $first->namasf ?: 'SF BELUM ADA',
                'tap' => $first->tap ?: 'TAP BELUM ADA',
                'district' => $district ?: 'Belum termapping',
                'cluster' => $cluster['label'],
                'cluster_order' => $cluster['order'],
                'tap_order' => $cluster['tap_order'],
                'values' => $makeValues($items),
            ];
        })->sortBy(fn ($row) => sprintf('%02d|%03d|%s', $row['cluster_order'], $row['tap_order'], $row['name']))->values();

        $sumValues = function ($items) use ($validities, $categories, $calculateMom) {
            $values = [];

            foreach ($categories as $category) {
                foreach ($validities as $validity) {
                    $m1 = (int) $items->sum(fn ($row) => $row['values'][$category['key']][$validity]['m1'] ?? 0);
                    $mtd = (int) $items->sum(fn ($row) => $row['values'][$category['key']][$validity]['mtd'] ?? 0);
                    $values[$category['key']][$validity] = ['m1' => $m1, 'mtd' => $mtd, 'mom' => $calculateMom($mtd, $m1)];
                }

                $totalM1 = (int) $items->sum(fn ($row) => $row['values'][$category['key']]['grand_total']['m1'] ?? 0);
                $totalMtd = (int) $items->sum(fn ($row) => $row['values'][$category['key']]['grand_total']['mtd'] ?? 0);
                $values[$category['key']]['grand_total'] = ['m1' => $totalM1, 'mtd' => $totalMtd, 'mom' => $calculateMom($totalMtd, $totalM1)];
            }

            return $values;
        };

        $districtRows = $sfRows->groupBy(fn ($row) => $row['tap'] . '|' . $row['district'])->map(function ($items) use ($sumValues) {
            $first = $items->first();

            return [
                'dimension' => 'kecamatan',
                'row_type' => 'detail',
                'name' => $first['district'],
                'tap' => $first['tap'],
                'cluster' => $first['cluster'],
                'cluster_order' => $first['cluster_order'],
                'tap_order' => $first['tap_order'],
                'values' => $sumValues($items),
            ];
        })->sortBy(fn ($row) => sprintf('%02d|%03d|%s', $row['cluster_order'], $row['tap_order'], $row['name']))->values();

        $tapRows = $sfRows->groupBy('tap')->map(function ($items, $tap) use ($sumValues) {
            $first = $items->first();

            return [
                'dimension' => 'tap',
                'row_type' => 'group',
                'name' => $tap,
                'tap' => $tap,
                'cluster' => $first['cluster'],
                'cluster_order' => $first['cluster_order'],
                'tap_order' => $first['tap_order'],
                'values' => $sumValues($items),
            ];
        })->sortBy(fn ($row) => sprintf('%02d|%03d|%s', $row['cluster_order'], $row['tap_order'], $row['name']))->values();

        $sfByTap = $sfRows->groupBy('tap');
        $tapDisplayRows = collect();
        $tapRows->each(function ($tapRow) use ($sfByTap, $tapDisplayRows) {
            $tapDisplayRows->push($tapRow);
            $sfByTap->get($tapRow['tap'], collect())
                ->sortBy('name')
                ->each(function ($sfRow) use ($tapDisplayRows, $tapRow) {
                    $tapDisplayRows->push(array_merge($sfRow, [
                        'dimension' => 'tap',
                        'row_type' => 'child',
                        'parent_tap' => $tapRow['tap'],
                        'district' => null,
                    ]));
                });
        });

        $clusterSummary = $clusterGroups->map(function ($group) use ($sfRows, $sumValues) {
            $tapSet = collect($group['taps'])->map(fn ($tap) => strtoupper($tap))->flip();
            $items = $sfRows
                ->filter(fn ($row) => $tapSet->has(strtoupper((string) $row['tap'])))
                ->values();

            return [
                'label' => $group['label'],
                'sf_count' => $items->count(),
                'tap_count' => $items->pluck('tap')->unique()->count(),
                'values' => $sumValues($items),
            ];
        })->values()->all();

        return [
            'categories' => $categories
                ->map(fn ($category) => ['key' => $category['key'], 'label' => $category['label']])
                ->values()
                ->all(),
            'categoryValidities' => $categories
                ->mapWithKeys(fn ($category) => [$category['key'] => $category['validities']])
                ->all(),
            'validityHeaders' => $validityHeaders,
            'validities' => $validities->all(),
            'rows' => $tapDisplayRows->concat($districtRows)->concat($sfRows)->values()->all(),
            'clusterSummary' => $clusterSummary,
            'period' => ['m1' => 'Outlet performance M-1', 'mtd' => $latestUpdateText ? 'Update ' . $latestUpdateText : 'Outlet performance MTD'],
        ];
    }

    private function leaderMonitoringUpdateDate(): ?string
    {
        $latestDate = DB::table('appsdumais')
            ->whereNotNull('tgl_pack')
            ->where('tgl_pack', '!=', '')
            ->max('tgl_pack');

        if (!$latestDate) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($latestDate)->format('d-M');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function leaderCompetitionPoints(): array
    {
        if (!DB::getSchemaBuilder()->hasTable('peta_kompetisi')) {
            return [];
        }

        $operators = [
            ['key' => 'tsel', 'label' => 'TSEL', 'mtd' => 'tsel_mtd', 'mom' => 'tsel_mom', 'color' => '#e30613'],
            ['key' => 'isat', 'label' => 'ISAT', 'mtd' => 'isat_mtd', 'mom' => 'isat_mom', 'color' => '#f5c400'],
            ['key' => 'xl', 'label' => 'XL', 'mtd' => 'xl_mtd', 'mom' => 'xl_mom', 'color' => '#0057ff'],
            ['key' => 'tri', 'label' => '3', 'mtd' => '3_mtd', 'mom' => '3_mom', 'color' => '#111827'],
            ['key' => 'axis', 'label' => 'AXIS', 'mtd' => 'axis_mtd', 'mom' => 'axis_mom', 'color' => '#6f2c91'],
            ['key' => 'sfren', 'label' => 'SFREN', 'mtd' => 'sfren_mtd', 'mom' => 'sfren_mom', 'color' => '#ff4b8b'],
            ['key' => 'istri', 'label' => 'ISAT+3', 'mtd' => 'istri_mtd', 'mom' => 'istri_mom', 'color' => '#f97316'],
            ['key' => 'xlsf', 'label' => 'XL+SF', 'mtd' => 'xlsf_mtd', 'mom' => 'xlsf_mom', 'color' => '#00a7e1'],
        ];
        $competitionColumns = collect(DB::getSchemaBuilder()->getColumnListing('peta_kompetisi'))->flip();
        $operators = collect($operators)
            ->filter(fn ($operator) => $competitionColumns->has($operator['mtd']))
            ->map(fn ($operator) => array_merge($operator, [
                'mom' => $competitionColumns->has($operator['mom']) ? $operator['mom'] : null,
            ]))
            ->values()
            ->all();

        if (empty($operators)) {
            return [];
        }

        $competitionRows = DB::table('peta_kompetisi')
            ->orderBy('cluster')
            ->orderBy('tap')
            ->orderBy('kecamatan')
            ->get();

        if ($competitionRows->isEmpty()) {
            return [];
        }

        $outletCoordinates = app(SuryaOutletCoordinates::class)->outlets()
            ->whereIn('tap', $competitionRows->pluck('tap')->filter()->unique()->values()->all())
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('latitude', '!=', '')
            ->where('longitude', '!=', '')
            ->whereNotNull('sf')
            ->where('sf', '!=', '')
            ->where('sf', '!=', 'UNMAPPING')
            ->whereBetween(DB::raw('CAST(latitude AS DECIMAL(12,8))'), [0, 3])
            ->whereBetween(DB::raw('CAST(longitude AS DECIMAL(12,8))'), [100, 102.5])
            ->whereNotNull('kecamatan')
            ->where('kecamatan', '!=', '')
            ->select('kecamatan', 'tap', 'latitude', 'longitude')
            ->get()
            ->groupBy(fn ($row) => $this->competitionCenterKey((string) $row->kecamatan, (string) $row->tap));

        return $competitionRows
            ->map(function ($row) use ($operators, $outletCoordinates) {
                $values = collect($operators)->map(function ($operator) use ($row) {
                    return [
                        'key' => $operator['key'],
                        'label' => $operator['label'],
                        'color' => $operator['color'],
                        'share' => $this->parsePercentValue($row->{$operator['mtd']} ?? 0),
                        'mom' => $this->parsePercentValue($operator['mom'] ? ($row->{$operator['mom']} ?? 0) : 0),
                    ];
                })->values();

                $winner = $values->sortByDesc('share')->first();
                $coordinateRows = $outletCoordinates->get($this->competitionCenterKey((string) $row->kecamatan, (string) $row->tap), collect());
                $points = $coordinateRows
                    ->map(fn ($point) => [
                        'lat' => (float) $point->latitude,
                        'lng' => (float) $point->longitude,
                    ])
                    ->filter(fn ($point) => $point['lat'] && $point['lng'])
                    ->values();

                if ($points->isEmpty()) {
                    return null;
                }

                $latitude = $points->avg('lat');
                $longitude = $points->avg('lng');

                return [
                    'kecamatan' => $row->kecamatan,
                    'tap' => $row->tap,
                    'cluster' => $row->cluster,
                    'latitude' => (float) $latitude,
                    'longitude' => (float) $longitude,
                    'outlet_count' => $points->count(),
                    'winner_key' => $winner['key'],
                    'winner_operator' => $winner['label'],
                    'winner_share' => round($winner['share'], 2),
                    'winner_mom' => round($winner['mom'], 2),
                    'winner_color' => $winner['color'],
                    'operators' => $values->sortByDesc('share')->values()->all(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function parsePercentValue($value): float
    {
        $raw = trim((string) ($value ?? '0'));
        $hasPercent = str_contains($raw, '%');
        $number = (float) str_replace(['%', ',', ' '], ['', '.', ''], $raw);

        if (!$hasPercent && abs($number) <= 1) {
            return $number * 100;
        }

        return $number;
    }

    private function calculateMomPercentage($current, $previous): float
    {
        $current = (float) ($current ?? 0);
        $previous = (float) ($previous ?? 0);

        if ($previous <= 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return (($current - $previous) / $previous) * 100;
    }

    private function formatMomPercentage($current, $previous): string
    {
        return number_format($this->calculateMomPercentage($current, $previous), 1, '.', '') . '%';
    }

    private function decorateOutletDetailPerformance($row)
    {
        if (!$row) {
            return $row;
        }

        foreach (['digipos', 'cvm', 'comsak', 'hot', 'insak', 'digital', 'voice', 'renewal', 'super', 'hyper', 'sosa', 'sopv'] as $module) {
            $mtd = 'm_' . $module;
            $m1 = 'm1_' . $module;
            $mom = 'mom_' . $module;

            if (property_exists($row, $mtd) && property_exists($row, $m1)) {
                $row->{$mom} = $this->formatMomPercentage($row->{$mtd}, $row->{$m1});
            }
        }

        $row->mom_stsa = $this->formatMomPercentage($row->m_stsa ?? 0, $row->m1_stsa ?? 0);
        $row->mom_stpv = $this->formatMomPercentage($row->m_stpv ?? 0, $row->m1_stpv ?? 0);

        return $row;
    }

    private function decoratePvPerformance($row)
    {
        if (!$row) {
            return $row;
        }

        $validityColumns = [
            '1d' => 'pvreg_1d',
            '2d' => 'pvreg_2d',
            '3d' => 'pvreg_3d',
            '5d' => 'pvreg_5d',
            '7d' => 'pvreg_7d',
            '28d' => 'pvreg_28d',
            '30d' => 'pvreg_30d',
        ];

        foreach ($validityColumns as $label => $prefix) {
            $m1 = (int) ($row->{$prefix . '_m1'} ?? 0);
            $mtd = (int) ($row->{$prefix . '_m'} ?? 0);

            $row->{$label . '_m1'} = $m1;
            $row->{$label . '_m'} = $mtd;
            $row->{$label . '_mom'} = $this->formatMomPercentage($mtd, $m1);
        }

        $row->total_m1 = (int) ($row->total_pvreg_m1 ?? 0);
        $row->total_m = (int) ($row->total_pvreg_m ?? 0);
        $row->total_mom = $this->formatMomPercentage($row->total_m, $row->total_m1);

        return $row;
    }

    private function normalizeDistrictName(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name)) ?: '';
    }

    private function competitionCenterKey(string $district, string $tap): string
    {
        return $this->normalizeDistrictName($district) . '|' . $this->normalizeDistrictName($tap);
    }

    private function leaderCoveragePoints(): array
    {
        $clusterGroups = [
            'dumai_bengkalis' => ['DUMAI', 'DURI', 'BENGKALIS', 'RUPAT', 'SEI PAKNING'],
            'rokan_hilir' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
        ];

        $tapGroupMap = collect($clusterGroups)
            ->flatMap(fn ($taps, $key) => collect($taps)->mapWithKeys(fn ($tap) => [$tap => $key]));

        $outlets = DB::table('appsdumais')
            ->whereIn('tap', $tapGroupMap->keys()->all())
            ->whereNotNull('sf')
            ->where('sf', '!=', '')
            ->where('sf', '!=', 'UNMAPPING')
            ->select('id_outlet', 'tap', 'kecamatan', 'sf', 'm_cvm', 'm1_cvm')
            ->get();

        $performance = $outlets->isEmpty()
            ? collect()
            : DB::table('outlet_performance')
                ->whereIn('id_outlet', $outlets->pluck('id_outlet'))
                ->select('id_outlet', 'total_sp_m', 'total_sp_m1')
                ->selectRaw('COALESCE(total_pvreg_m, 0) as total_m, COALESCE(total_pvreg_m1, 0) as total_m1')
                ->get()
                ->keyBy('id_outlet');

        return $outlets->map(function ($outlet) use ($performance, $tapGroupMap) {
            $perf = $performance->get($outlet->id_outlet);

            return [
                'group' => $tapGroupMap->get($outlet->tap),
                'tap' => $outlet->tap ?: 'TAP BELUM ADA',
                'kecamatan' => $outlet->kecamatan ?: 'KECAMATAN BELUM ADA',
                'sf' => $outlet->sf ?: 'SF BELUM ADA',
                'st_sa' => (int) ($perf->total_sp_m ?? 0),
                'st_sa_m1' => (int) ($perf->total_sp_m1 ?? 0),
                'st_pv' => (int) ($perf->total_m ?? 0),
                'st_pv_m1' => (int) ($perf->total_m1 ?? 0),
                'trx_cvm' => (int) ($outlet->m_cvm ?? 0),
                'trx_cvm_m1' => (int) ($outlet->m1_cvm ?? 0),
            ];
        })->filter(fn ($point) => !empty($point['group']))->values()->all();
    }

    private function leaderClusterCoverage(array $thresholds): array
    {
        $clusterGroups = [
            'dumai_bengkalis' => [
                'label' => 'Dumai Bengkalis',
                'taps' => ['DUMAI', 'DURI', 'BENGKALIS', 'RUPAT', 'SEI PAKNING'],
            ],
            'rokan_hilir' => [
                'label' => 'Rokan Hilir',
                'taps' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
            ],
        ];

        $tapGroupMap = collect($clusterGroups)
            ->flatMap(fn ($group, $key) => collect($group['taps'])->mapWithKeys(fn ($tap) => [$tap => $key]));

        $outlets = DB::table('appsdumais')
            ->whereIn('tap', $tapGroupMap->keys()->all())
            ->whereNotNull('sf')
            ->where('sf', '!=', '')
            ->where('sf', '!=', 'UNMAPPING')
            ->select('id_outlet', 'tap', 'm_cvm')
            ->get();

        $performance = $outlets->isEmpty()
            ? collect()
            : DB::table('outlet_performance')
                ->whereIn('id_outlet', $outlets->pluck('id_outlet'))
                ->select('id_outlet', 'total_sp_m')
                ->selectRaw('COALESCE(total_pvreg_m, 0) as total_m')
                ->get()
                ->keyBy('id_outlet');

        $coverage = collect($clusterGroups)->mapWithKeys(function ($group, $key) {
            return [$key => [
                'label' => $group['label'],
                'pjp' => 0,
                'sa' => 0,
                'pv' => 0,
                'cvm' => 0,
            ]];
        })->all();

        foreach ($outlets as $outlet) {
            $groupKey = $tapGroupMap->get($outlet->tap);
            if (!$groupKey) continue;

            $perf = $performance->get($outlet->id_outlet);
            $coverage[$groupKey]['pjp']++;
            $coverage[$groupKey]['sa'] += (int) ($perf->total_sp_m ?? 0) >= $thresholds['sa'] ? 1 : 0;
            $coverage[$groupKey]['pv'] += (int) ($perf->total_m ?? 0) >= $thresholds['pv'] ? 1 : 0;
            $coverage[$groupKey]['cvm'] += (int) ($outlet->m_cvm ?? 0) >= $thresholds['cvm'] ? 1 : 0;
        }

        return [
            'thresholds' => $thresholds,
            'groups' => array_values($coverage),
        ];
    }

    private function aggregateTapPerformance(string $tap): array
    {
        $currentExpr = $this->appsdumaiTransactionExpression('m_');
        $previousExpr = $this->appsdumaiTransactionExpression('m1_');
        $outletQuery = DB::table('appsdumais')->where('tap', $tap);

        $base = (clone $outletQuery)
            ->selectRaw("
                COUNT(*) as outlets,
                SUM(CASE WHEN sf IS NULL OR sf = '' OR sf = 'UNMAPPING' THEN 1 ELSE 0 END) as unmapped_outlets,
                AVG(NULLIF(latitude, '')) as avg_latitude,
                AVG(NULLIF(longitude, '')) as avg_longitude,
                SUM($currentExpr) as trx_m,
                SUM($previousExpr) as trx_m1,
                SUM(COALESCE(m_cvm, 0)) as trx_cvm
            ")
            ->first();

        $outletIds = (clone $outletQuery)->pluck('id_outlet');
        $performance = $outletIds->isEmpty()
            ? null
            : DB::table('outlet_performance')
                ->whereIn('id_outlet', $outletIds)
                ->selectRaw('
                    SUM(COALESCE(total_sp_m, 0)) as st_sa,
                    SUM(COALESCE(total_sp_m1, 0)) as st_sa_m1,
                    SUM(COALESCE(total_pvreg_m, 0)) as st_pv,
                    SUM(COALESCE(total_pvreg_m1, 0)) as st_pv_m1
                ')
                ->first();

        $appProductiveIds = (clone $outletQuery)
            ->whereRaw("$currentExpr > 0")
            ->pluck('id_outlet');

        $performanceProductiveIds = $outletIds->isEmpty()
            ? collect()
            : DB::table('outlet_performance')
                ->whereIn('id_outlet', $outletIds)
                ->whereRaw('COALESCE(total_sp_m, 0) + COALESCE(total_pvreg_m, 0) > 0')
                ->pluck('id_outlet');

        $productiveOutlets = $appProductiveIds
            ->merge($performanceProductiveIds)
            ->unique()
            ->count();

        $stSa = (int) ($performance->st_sa ?? 0);
        $stPv = (int) ($performance->st_pv ?? 0);
        $trxM = (int) ($base->trx_m ?? 0);
        $trxCvm = (int) ($base->trx_cvm ?? 0);
        $current = $stSa + $stPv + $trxM;
        $previous = (int) ($performance->st_sa_m1 ?? 0) + (int) ($performance->st_pv_m1 ?? 0) + (int) ($base->trx_m1 ?? 0);
        $outlets = (int) ($base->outlets ?? 0);
        $productivity = $outlets > 0 ? ($productiveOutlets / $outlets) * 100 : 0;
        $mom = $previous > 0 ? (($current - $previous) / $previous) * 100 : 0;

        return [
            'tap' => $tap,
            'outlets' => $outlets,
            'unmapped_outlets' => (int) ($base->unmapped_outlets ?? 0),
            'productive_outlets' => $productiveOutlets,
            'productivity' => round($productivity, 1),
            'st_sa' => $stSa,
            'st_pv' => $stPv,
            'trx_m' => $trxM,
            'trx_cvm' => $trxCvm,
            'current' => $current,
            'previous' => $previous,
            'mom' => round($mom, 1),
            'latitude' => $base->avg_latitude ? (float) $base->avg_latitude : null,
            'longitude' => $base->avg_longitude ? (float) $base->avg_longitude : null,
        ];
    }

    private function appsdumaiTransactionExpression(string $prefix): string
    {
        $columns = ['digipos', 'cvm', 'comsak', 'hot', 'insak', 'digital', 'voice', 'renewal', 'super', 'hyper'];

        return collect($columns)
            ->map(fn ($column) => 'COALESCE(' . $prefix . $column . ', 0)')
            ->implode(' + ');
    }

    private function leaderOutletPoints(array $areaTaps): array
    {
        $tapAreaMap = collect($areaTaps)
            ->flatMap(fn ($taps, $area) => collect($taps)->mapWithKeys(fn ($tap) => [$tap => $area]));

        $currentExpr = $this->appsdumaiTransactionExpression('m_');
        $previousExpr = $this->appsdumaiTransactionExpression('m1_');
        $taps = $tapAreaMap->keys()->all();

        $outlets = app(SuryaOutletCoordinates::class)->outlets()
            ->whereIn('tap', $taps)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('latitude', '!=', '')
            ->where('longitude', '!=', '')
            ->whereNotNull('sf')
            ->where('sf', '!=', '')
            ->where('sf', '!=', 'UNMAPPING')
            ->select(
                'id_outlet',
                'nama_outlet',
                'tap',
                'kecamatan',
                'sf',
                'latitude',
                'longitude',
                'm_cvm',
                'm1_cvm'
            )
            ->selectRaw("($currentExpr) as trx_m")
            ->selectRaw("($previousExpr) as trx_m1")
            ->orderByDesc('trx_m')
            ->limit(1000)
            ->get();

        $performance = $outlets->isEmpty()
            ? collect()
            : DB::table('outlet_performance')
                ->whereIn('id_outlet', $outlets->pluck('id_outlet'))
                ->select('id_outlet', 'total_sp_m', 'total_sp_m1')
                ->selectRaw('COALESCE(total_pvreg_m, 0) as total_m, COALESCE(total_pvreg_m1, 0) as total_m1')
                ->get()
                ->keyBy('id_outlet');

        return $outlets->map(function ($outlet) use ($performance, $tapAreaMap) {
            $perf = $performance->get($outlet->id_outlet);
            $stSa = (int) ($perf->total_sp_m ?? 0);
            $stSaM1 = (int) ($perf->total_sp_m1 ?? 0);
            $stPv = (int) ($perf->total_m ?? 0);
            $stPvM1 = (int) ($perf->total_m1 ?? 0);
            $trx = (int) ($outlet->trx_m ?? 0);
            $trxM1 = (int) ($outlet->trx_m1 ?? 0);
            $trxCvm = (int) ($outlet->m_cvm ?? 0);
            $trxCvmM1 = (int) ($outlet->m1_cvm ?? 0);
            $current = $stSa + $stPv + $trx;

            return [
                'id_outlet' => $outlet->id_outlet,
                'nama_outlet' => $outlet->nama_outlet,
                'tap' => $outlet->tap,
                'kecamatan' => $outlet->kecamatan ?: 'KECAMATAN BELUM ADA',
                'area' => $tapAreaMap->get($outlet->tap, 'Area lain'),
                'sf' => $outlet->sf ?: 'UNMAPPING',
                'latitude' => (float) $outlet->latitude,
                'longitude' => (float) $outlet->longitude,
                'trx_m' => $trx,
                'trx_m1' => $trxM1,
                'trx_cvm' => $trxCvm,
                'trx_cvm_m1' => $trxCvmM1,
                'st_sa' => $stSa,
                'st_sa_m1' => $stSaM1,
                'st_pv' => $stPv,
                'st_pv_m1' => $stPvM1,
                'current' => $current,
                'status' => $current > 0 ? 'hot' : 'cold',
            ];
        })->values()->all();
    }

    private function areaRiskLabel(float $mom, float $productivity): string
    {
        if ($mom < -15 || $productivity < 35) return 'Prioritas';
        if ($mom < 0 || $productivity < 50) return 'Pantau';
        return 'Aman';
    }

    private function leaderActions($riskTaps, $areas): array
    {
        $topRisk = $riskTaps->first();
        $lowestArea = $areas->sortBy('productivity')->first();

        return [
            [
                'title' => 'Recovery TAP prioritas',
                'body' => $topRisk
                    ? 'Fokuskan kunjungan leader ke ' . $topRisk['tap'] . ' karena produktivitas ' . $topRisk['productivity'] . '% dan MoM ' . $topRisk['mom'] . '%.'
                    : 'Semua TAP terlihat stabil, lanjutkan monitoring harian.',
                'tone' => 'danger',
            ],
            [
                'title' => 'Aktivasi outlet tidur',
                'body' => $lowestArea
                    ? $lowestArea['name'] . ' punya produktivitas outlet ' . $lowestArea['productivity'] . '%. Dorong sampling, retensi, dan follow-up outlet tanpa transaksi.'
                    : 'Data area belum cukup untuk menentukan outlet tidur.',
                'tone' => 'warning',
            ],
            [
                'title' => 'Jaga momentum SA dan PV',
                'body' => 'Bandingkan ST SA, ST PV, dan transaksi appsdumais di tiap TAP sebelum briefing pagi agar CTA sales lebih tajam.',
                'tone' => 'success',
            ],
        ];
    }

    // Endpoint Peta Outlet. Pencarian dan daftar outlet di bawah memakai cakupan akses SURYA.
    public function search(Request $request)
    {
        if (!$this->hasSuryaAccess($request)) {
            return response()->json(['message' => 'Akses dashboard diperlukan.'], 403);
        }

        $keyword = $request->input('keyword');
        $tapScopes = $this->suryaTapScopes();
        $outletIds = DB::table('appsdumais')
            ->when($tapScopes !== null, fn ($q) => $q->whereIn('tap', $tapScopes))
            ->where(function ($query) use ($keyword) {
                $query->where('appsdumais.id_outlet', $keyword)
                    ->orWhere('appsdumais.nama_outlet', 'like', '%' . $keyword . '%');
            })
            ->pluck('id_outlet')->map(fn ($id) => (string) $id)->all();
        $coordinateService = app(SuryaOutletCoordinates::class);
        $data = $coordinateService->outlets('appsdumais', null, $tapScopes, $outletIds)
            ->when($tapScopes !== null, fn ($q) => $q->whereIn('tap', $tapScopes))
            ->where(function ($query) use ($keyword) {
                $query->where('appsdumais.id_outlet', $keyword)
                    ->orWhere('appsdumais.nama_outlet', 'like', '%' . $keyword . '%');
            })
            ->select('appsdumais.*')
            ->get();
        $data = $coordinateService->withVisitState($data)
            ->filter(fn ($outlet) => $coordinateService->isInSuryaCounties($outlet->latitude, $outlet->longitude))
            ->values();
        if ($data->isEmpty()) {
            return response()->json([])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
                ->header('Pragma', 'no-cache');
        }
        $outletIds = $data->pluck('id_outlet')->map(fn ($id) => (string) $id)->all();
        $salesCutoff = \App\Support\OutletSalesCutoff::latest();
        $currentStart = $salesCutoff->copy()->startOfMonth();
        $previousStart = $salesCutoff->copy()->startOfMonth()->subMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();
        $previousComparableEnd = \App\Support\OutletReportPeriod::previousEnd($salesCutoff);
        $notaSales = app(\App\Services\OutletNotaSales::class);
        $currentByOutlet = $notaSales->totals($currentStart, $salesCutoff, $outletIds)
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);
        $fullPreviousByOutlet = $notaSales->totals($previousStart, $previousEnd, $outletIds, true)
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);
        $partialPreviousByOutlet = $notaSales->totals($previousStart, $previousComparableEnd, $outletIds, true)
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);
        $cvmMetricsByOutlet = app(\App\Services\OutletCvmReport::class)
            ->outletPeriodsQuery($salesCutoff, ['cvm', 'super_seru', 'hot_promo', 'comsak', 'digital'])
            ->whereIn('sales.id_outlet', $outletIds)
            ->get()->keyBy(fn ($row) => (string) $row->id_outlet);
        $metricRowsByOutlet = \App\Support\SuryaTransactions::query()
            ->whereIn('id_outlet', $outletIds)
            ->where('metric_date', '<=', $salesCutoff->toDateString())
            ->orderByDesc('metric_date')
            ->get()
            ->groupBy(fn ($row) => (string) $row->id_outlet);
        $biometricByOutlet = app(\App\Services\SuryaBiometricReport::class)->periods($salesCutoff, $outletIds);
        $data = $data->map(function ($row) use ($currentByOutlet, $fullPreviousByOutlet, $partialPreviousByOutlet, $cvmMetricsByOutlet, $metricRowsByOutlet, $biometricByOutlet, $salesCutoff, $currentStart) {
                $metricRows = $metricRowsByOutlet->get((string) $row->id_outlet, collect());
                $cvmTransactions = $cvmMetricsByOutlet->get((string) $row->id_outlet);
                $metric = function (string $name) use ($metricRows) {
                    return $metricRows->first(function ($candidate) use ($name) {
                        $uploaded = array_filter(explode(',', (string) ($candidate->uploaded_metrics ?? '')));

                        return $uploaded === [] || in_array($name, $uploaded, true);
                    });
                };
                $bio = $biometricByOutlet->get((string) $row->id_outlet);
                // Map detail follows the same CVM transaction rows as Transaksi Outlet.
                $row->fm1_digipos = (int) ($cvmTransactions->cvm_fm1 ?? 0); $row->m1_digipos = (int) ($cvmTransactions->cvm_m1 ?? 0); $row->m_digipos = (int) ($cvmTransactions->cvm_mtd ?? 0);
                $row->m_cvm = $row->m_digipos;
                $row->fm1_super = (int) ($cvmTransactions->super_seru_fm1 ?? 0); $row->m1_super = (int) ($cvmTransactions->super_seru_m1 ?? 0); $row->m_super = (int) ($cvmTransactions->super_seru_mtd ?? 0);
                $row->fm1_hot = (int) ($cvmTransactions->hot_promo_fm1 ?? 0); $row->m1_hot = (int) ($cvmTransactions->hot_promo_m1 ?? 0); $row->m_hot = (int) ($cvmTransactions->hot_promo_mtd ?? 0);
                $row->fm1_comsak = (int) ($cvmTransactions->comsak_fm1 ?? 0); $row->m1_comsak = (int) ($cvmTransactions->comsak_m1 ?? 0); $row->m_comsak = (int) ($cvmTransactions->comsak_mtd ?? 0);
                $row->fm1_bio = (int) ($bio->bio_fm1 ?? 0); $row->m1_bio = (int) ($bio->bio_m1 ?? 0); $row->m_bio = (int) ($bio->bio_mtd ?? 0);
                $row->fm1_digital = (int) ($cvmTransactions->digital_fm1 ?? 0); $row->m1_digital = (int) ($cvmTransactions->digital_m1 ?? 0); $row->m_digital = (int) ($cvmTransactions->digital_mtd ?? 0);
                $row->mom_digipos = $this->metricMom($row->m_digipos, $row->m1_digipos);
                $row->mom_super = $this->metricMom($row->m_super, $row->m1_super);
                $row->mom_hot = $this->metricMom($row->m_hot, $row->m1_hot);
                $row->mom_comsak = $this->metricMom($row->m_comsak, $row->m1_comsak);
                $row->mom_bio = $this->metricMom($row->m_bio, $row->m1_bio);
                $row->tgl_pack = $cvmTransactions->source_updated_at ?? null;
                $row->tgl_bio = DB::table('surya_biometrik')->where('metric_date', '<=', $salesCutoff->toDateString())->max('metric_date');
                $sales = $currentByOutlet->get((string) $row->id_outlet);
                $salesFm1 = $fullPreviousByOutlet->get((string) $row->id_outlet);
                $salesM1 = $partialPreviousByOutlet->get((string) $row->id_outlet);
                $row->fm1_stsa = (int) ($salesFm1->sa ?? 0);
                $row->m1_stsa = (int) ($salesM1->sa ?? 0);
                $row->m_stsa = (int) ($sales->sa ?? 0);
                $row->fm1_stpv = (int) ($salesFm1->pv ?? 0);
                $row->m1_stpv = (int) ($salesM1->pv ?? 0);
                $row->m_stpv = (int) ($sales->pv ?? 0);
                $row->mom_stsa = $this->metricMom($row->m_stsa, $row->m1_stsa);
                $row->mom_stpv = $this->metricMom($row->m_stpv, $row->m1_stpv);
                // Detail Outlet reports sales through one shared cutoff date;
                // use that same date for both product groups in the map profile.
                $row->tgl_sa = $salesCutoff->toDateString();
                $row->tgl_pv = $salesCutoff->toDateString();
                return $this->decorateOutletVisitPhoto($row);
            });

        return response()->json($data)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    private function metricMom(int $mtd, int $m1): ?float
    {
        return $m1 === 0 ? null : round((($mtd / $m1) - 1) * 100, 1);
    }

    public function suggest(Request $request)
    {
        if (!$this->hasSuryaAccess($request)) {
            return response()->json(['message' => 'Akses dashboard diperlukan.'], 403);
        }

        $keyword = $request->input('keyword');
        $tapScopes = $this->suryaTapScopes();
        $data = DB::table('appsdumais')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
            ->where(function ($query) use ($keyword) {
                $query->where('nama_outlet', 'like', '%' . $keyword . '%')
                    ->orWhere('id_outlet', 'like', '%' . $keyword . '%');
            })
            ->select('id_outlet', 'nama_outlet', 'sf', 'tap')
            ->limit(10)
            ->get();

        return response()->json($data);
    }

    public function outlets(Request $request)
    {
        $started = microtime(true);
        if (!$this->hasSuryaAccess($request)) {
            return response()->json(['message' => 'Akses dashboard diperlukan.'], 403);
        }

        $tapScopes = $this->suryaTapScopes();
        $mapCacheKey = 'surya:outlets-map:v1:'.sha1(json_encode($tapScopes));
        $outlets = Cache::remember($mapCacheKey, now()->addSeconds(20), function () use ($tapScopes) {
            $coordinateService = app(SuryaOutletCoordinates::class);
            // Restrict candidates to the service-area bounding box in SQL before
            // looking up visit coordinates. Exact membership is still checked
            // against the official county polygons below.
            $outlets = DB::table('appsdumais')
                ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
                ->where('sf', '!=', 'UNMAPPING')
                ->whereNotNull('latitude')->whereNotNull('longitude')
                ->whereRaw("TRIM(latitude) <> ''")->whereRaw("TRIM(longitude) <> ''")
                ->whereBetween(DB::raw('CAST(latitude AS DECIMAL(12,8))'), [SuryaOutletCoordinates::MAP_COVERAGE['latitude'][0], SuryaOutletCoordinates::MAP_COVERAGE['latitude'][1]])
                ->whereBetween(DB::raw('CAST(longitude AS DECIMAL(12,8))'), [SuryaOutletCoordinates::MAP_COVERAGE['longitude'][0], SuryaOutletCoordinates::MAP_COVERAGE['longitude'][1]])
                ->where(fn ($query) => $query->where('latitude', '!=', 0)->orWhere('longitude', '!=', 0))
                ->select('id_outlet', 'nama_outlet', 'sf', 'tap', 'latitude', 'longitude')
                ->selectRaw("'master' as coordinate_source, latitude as digipos_latitude, longitude as digipos_longitude")
                ->get();

            $outlets = $outlets->filter(fn ($outlet) => $coordinateService->isInSuryaCounties($outlet->latitude, $outlet->longitude))->values();
            $outletIds = $outlets->pluck('id_outlet')->map(fn ($id) => (string) $id)->all();
            $trustedVisitCoordinates = $outletIds === []
                ? collect()
                : $coordinateService->latestVisits($outletIds)->get()->keyBy('coordinate_outlet_id');
            $outlets = $outlets->map(function ($outlet) use ($coordinateService, $trustedVisitCoordinates) {
                $visit = $trustedVisitCoordinates->get((string) $outlet->id_outlet);
                $visitIsInSuryaCounties = $visit
                    && $coordinateService->isInSuryaCounties($visit->visit_latitude, $visit->visit_longitude);

                // A visit may only move a map marker when it remains in the same
                // service area. Otherwise keep the verified master point so the
                // marker cannot jump outside Bengkalis, Dumai, or Rokan Hilir.
                if ($visit && $visitIsInSuryaCounties) {
                    $outlet->latitude = $visit->visit_latitude;
                    $outlet->longitude = $visit->visit_longitude;
                    $outlet->coordinate_source = 'visit';
                    $outlet->latest_visit_latitude = $visit->visit_latitude;
                    $outlet->latest_visit_longitude = $visit->visit_longitude;
                    $outlet->latest_visit_at = $visit->coordinate_visited_at;
                    $outlet->latest_visit_status = $visit->coordinate_gps_status;
                    $outlet->map_visit_state = 'unverified';
                    $distance = $coordinateService->coordinateDistance(
                        $visit->visit_latitude,
                        $visit->visit_longitude,
                        $outlet->digipos_latitude,
                        $outlet->digipos_longitude,
                    );
                    $outlet->visit_digipos_distance_meters = $distance === null ? null : round($distance, 1);
                    $outlet->visit_digipos_match = $distance === null ? null : $distance <= SuryaOutletCoordinates::DIGIPOS_MATCH_TOLERANCE_METERS;
                }

                return array_filter(get_object_vars($outlet), fn ($value) => $value !== null);
            })->filter()->values();

            return $outlets->all();
        });

        return response()->json($outlets)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Server-Timing', 'outlets;dur='.round((microtime(true) - $started) * 1000));
    }

    private function onlyPjpOutlets($query, string $prefix = ''): void
    {
        $query->whereRaw("UPPER(TRIM({$prefix}pjp)) IN (?, ?, ?, ?, ?, ?, ?)", [
            'SENIN', 'SELASA', 'RABU', 'KAMIS', 'JUMAT', 'SABTU', 'MINGGU',
        ])->whereRaw("UPPER(TRIM({$prefix}sf)) NOT IN ('', 'UNMAPPING')");
    }

    public function updateOutletBranding(Request $request, string $outlet)
    {
        abort_unless($this->isSuryaAdminSuper(), 403);
        $data = $request->validate([
            'branding_dominance' => 'required|in:Tsel,Indosat-Tri,XL-Smart,No Branding',
            'branding_quality' => 'nullable|required_unless:branding_dominance,No Branding|in:Bagus,Kurang Bagus,Tidak Bagus',
        ]);
        $scopes = $this->suryaTapScopes();
        $eligible = DB::table('appsdumais')->where('id_outlet', $outlet)
            ->when($scopes !== null, fn ($query) => $query->whereIn('tap', $scopes))
            ->tap(fn ($query) => $this->onlyPjpOutlets($query))->exists();
        abort_unless($eligible, 404);

        DB::table('surya_outlet_branding_overrides')->upsert([[
            'id_outlet' => $outlet,
            'branding_dominance' => $data['branding_dominance'],
            'branding_quality' => $data['branding_dominance'] === 'No Branding' ? null : $data['branding_quality'],
            'updated_by' => Auth::id(),
            'updated_at' => now(),
        ]], ['id_outlet'], ['branding_dominance', 'branding_quality', 'updated_by', 'updated_at']);

        return response()->noContent();
    }

    public function outletInsights(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);
        $request->validate([
            'from' => 'required|date_format:Y-m-d|before_or_equal:today',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from|before_or_equal:today',
        ]);

        $scopes = $this->suryaTapScopes();
        $coordinates = app(SuryaOutletCoordinates::class);
        $hasCategory = Schema::hasColumn('appsdumais', 'kategori_outlet');
        $outlets = $coordinates->outlets('o', ['id_outlet', 'nama_outlet', 'sf', 'tap', 'kecamatan', 'pjp', ...($hasCategory ? ['kategori_outlet'] : [])], $scopes)
            ->when($scopes !== null, fn ($query) => $query->whereIn('o.tap', $scopes))
            ->tap(fn ($query) => $this->onlyPjpOutlets($query, 'o.'))
            ->select('o.id_outlet', 'o.nama_outlet', 'o.sf', 'o.tap', 'o.kecamatan', 'o.latitude', 'o.longitude')
            ->addSelect($hasCategory ? 'o.kategori_outlet' : DB::raw('NULL AS kategori_outlet'))
            ->get()->unique('id_outlet')
            ->filter(fn ($outlet) => $coordinates->isInSuryaCounties($outlet->latitude, $outlet->longitude))
            ->values();
        $ids = $outlets->pluck('id_outlet')->all();
        $end = Carbon::parse($request->input('to'))->addDay()->toDateString();
        $visits = DB::table('surya_visits')->whereIn('id_outlet', $ids)
            ->where('visited_at', '>=', $request->input('from'))->where('visited_at', '<', $end)
            ->whereIn('gps_status', ['valid', 'approved', 'pending_admin'])
            ->selectRaw("id_outlet, MAX(CASE WHEN gps_status IN ('valid', 'approved') THEN 1 ELSE 0 END) as approved")
            ->groupBy('id_outlet')->pluck('approved', 'id_outlet');
        $brands = $coordinates->latestVisitRecords($ids, true, now()->addDay()->toDateString(), self::BRANDING_INSIGHT_START)
            ->get(['id_outlet', 'branding_dominance', 'branding_quality', 'visited_at'])->keyBy('id_outlet');

        $overrides = Schema::hasTable('surya_outlet_branding_overrides')
            ? DB::table('surya_outlet_branding_overrides')->whereIn('id_outlet', $ids)->get()->keyBy('id_outlet')
            : collect();
        $effectiveBrands = $brands->replace($overrides->filter(
            fn ($override, $id) => ! $brands->has($id) || $override->updated_at >= $brands[$id]->visited_at
        ));
        $priorityIds = $effectiveBrands->filter(fn ($brand) => $brand->branding_dominance === 'No Branding'
            || ($brand->branding_dominance === 'Tsel' && in_array($brand->branding_quality, ['Kurang Bagus', 'Tidak Bagus'], true)))
            ->keys()->all();
        $salesByOutlet = [];
        if ($priorityIds !== []) {
            $nota = app(\App\Services\OutletNotaSales::class);
            $lastDay = Carbon::parse($request->input('to'));
            for ($start = Carbon::parse($request->input('from')); $start <= $lastDay; $start = $start->copy()->addMonthNoOverflow()->startOfMonth()) {
                $monthEnd = min($start->copy()->endOfMonth(), $lastDay);
                foreach ($nota->totals($start, $monthEnd, $priorityIds)->get() as $sale) {
                    $salesByOutlet[$sale->id_outlet]['pv'] = ($salesByOutlet[$sale->id_outlet]['pv'] ?? 0) + (int) $sale->pv;
                    $salesByOutlet[$sale->id_outlet]['sa'] = ($salesByOutlet[$sale->id_outlet]['sa'] ?? 0) + (int) $sale->sa;
                }
            }
        }

        return response()->json($outlets->map(function ($outlet) use ($visits, $brands, $effectiveBrands, $salesByOutlet) {
            $id = $outlet->id_outlet;
            $brand = $effectiveBrands->get($id);
            $outlet->insight_visit = $visits->has($id) ? ($visits[$id] ? 'visited' : 'pending') : 'unvisited';
            $outlet->sales = $salesByOutlet[$id] ?? null;
            $outlet->cluster = $this->clusterForTap((string) $outlet->tap);
            $outlet->has_front_photo = $brands->has($id);
            $dominance = $brand->branding_dominance ?? null;
            $outlet->branding_dominance = in_array($dominance, ['Tsel', 'Indosat-Tri', 'XL-Smart', 'No Branding'], true) ? $dominance : null;
            $outlet->branding_quality = $brand->branding_quality ?? null;
            $lat = $outlet->latitude;
            $lng = $outlet->longitude;
            $outlet->valid_coordinates = is_numeric($lat) && is_numeric($lng)
                && abs($lat) <= 90 && abs($lng) <= 180 && ((float) $lat !== 0.0 || (float) $lng !== 0.0);


            return $outlet;
        }))->header('Cache-Control', 'no-store');
    }

    public function outletBrandingPhotos(Request $request)
    {
        abort_unless($this->hasSuryaAccess($request), 403);
        $validated = $request->validate([
            'cutoff' => 'nullable|date_format:Y-m-d|before_or_equal:today',
            'insight' => 'sometimes|boolean',
            'outlets' => ['required', 'array', 'min:1', 'max:100'],
            'outlets.*' => ['required', 'string', 'regex:/^[0-9]{1,20}$/'],
        ]);
        $scopes = $this->suryaTapScopes();
        $ids = DB::table('appsdumais')->whereIn('id_outlet', $validated['outlets'])
            ->when($scopes !== null, fn ($query) => $query->whereIn('tap', $scopes))
            ->when($request->boolean('insight') || isset($validated['cutoff']), fn ($query) => $this->onlyPjpOutlets($query),
                fn ($query) => $query->where('sf', '!=', 'UNMAPPING'))->pluck('id_outlet')->map(fn ($id) => (string) $id)->all();
        $photos = [];
        // Only the current dialog page is requested. Keep file checks and photo
        // metadata out of the initial all-outlets map payload.
        $insight = $request->boolean('insight');
        $before = $insight ? now()->addDay()->toDateString()
            : (isset($validated['cutoff']) ? Carbon::parse($validated['cutoff'])->addDay()->toDateString() : null);
        foreach (app(SuryaOutletCoordinates::class)->latestVisitRecords($ids, true, $before, $insight ? self::BRANDING_INSIGHT_START : null)
            ->get(['id_outlet', 'photo_front_path', 'visited_at']) as $visit) {
            $url = $this->visitPhotoUrl($visit->photo_front_path);
            if ($url === null) continue;
            $photos[(string) $visit->id_outlet] = [
                'url' => $url,
                'thumbnail_url' => $this->visitPhotoUrl($visit->photo_front_path, true),
                'visited_at' => $visit->visited_at,
            ];
        }
        return response()->json(['photos' => $photos])->header('Cache-Control', 'no-store');
    }

    public function nearby(Request $request)
    {
        if (!$this->hasSuryaAccess($request)) {
            return response()->json(['message' => 'Akses dashboard diperlukan.'], 403);
        }

        $tapScopes = $this->suryaTapScopes();
        $lat = $request->input('latitude');
        $long = $request->input('longitude');
        $radius = $request->input('radius', 0.3);

        if (!$lat || !$long) {
            return response()->json(['error' => 'Latitude and longitude are required'], 400);
        }

        // Optimization: Bounding Box filter to use indices and reduce candidate set
        // 1 degree of latitude is approximately 111 km
        $lat_delta = $radius / 111.0;
        // 1 degree of longitude is approximately 111 km * cos(latitude)
        $lon_delta = $radius / (111.0 * cos(deg2rad($lat)));

        // Haversine formula to find outlets within preferred radius
        $data = app(SuryaOutletCoordinates::class)->outlets()
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
            ->whereBetween('latitude', [$lat - $lat_delta, $lat + $lat_delta])
            ->whereBetween('longitude', [$long - $lon_delta, $long + $lon_delta])
            ->select('appsdumais.*')
            ->selectRaw(
                '( 6371 * acos( cos( radians(?) ) * cos( radians( latitude ) ) * cos( radians( longitude ) - radians(?) ) + sin( radians(?) ) * sin( radians( latitude ) ) ) ) AS distance',
                [$lat, $long, $lat]
            )
            ->where('sf', '!=', 'UNMAPPING')
            ->having('distance', '<=', $radius)
            ->orderBy('distance')
            ->limit(50)
            ->get()
            ->map(fn ($row) => $this->decorateOutletVisitPhoto($row));

        return response()->json($data);
    }

    public function performance(Request $request)
    {
        if (!$this->hasSuryaAccess($request)) {
            return response()->json(['message' => 'Akses dashboard diperlukan.'], 403);
        }

        $id_outlet = $request->input('id_outlet');
        $tapScopes = $this->suryaTapScopes();
        $canViewOutlet = DB::table('appsdumais')
            ->where('id_outlet', $id_outlet)
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('tap', $tapScopes))
            ->exists();
        if (! $canViewOutlet) {
            return response()->json(['message' => 'Outlet tidak tersedia untuk cluster ini.'], 404);
        }

        $data = DB::table('outlet_performance')
            ->where('id_outlet', $id_outlet)
            ->first();

        return response()->json($this->decoratePvPerformance($data));
    }

    private function decorateOutletVisitPhoto(object $outlet): object
    {
        if (! isset($outlet->photo_front_path)) {
            $photoColumns = ['photo_front_path', 'visited_at'];
            if (Schema::hasColumn('surya_visits', 'branding_dominance')) {
                $photoColumns[] = 'branding_dominance';
                $photoColumns[] = 'branding_quality';
            }
            $latestPhoto = DB::table('surya_visits')
                ->where('id_outlet', $outlet->id_outlet)
                ->whereNotNull('photo_front_path')
                ->orderByDesc('visited_at')
                ->orderByDesc('id')
                ->first($photoColumns);
            $outlet->photo_front_path = $latestPhoto->photo_front_path ?? null;
            $outlet->front_photo_visited_at = $latestPhoto->visited_at ?? null;
            $outlet->branding_dominance = $latestPhoto->branding_dominance ?? null;
            $outlet->branding_quality = $latestPhoto->branding_quality ?? null;
        }

        $path = $outlet->photo_front_path;
        $outlet->front_photo_url = null;
        $outlet->front_thumbnail_url = null;
        $outlet->receipt_photo_url = null;
        $outlet->receipt_thumbnail_url = null;
        $outlet->receipt_photo_date = null;
        $outlet->receipt_photos = [];

        if ($path && Storage::disk('public')->exists($path)) {
            $thumbnailPath = OptimizedImageStorage::thumbnailPathFor($path);
            $outlet->front_photo_url = '/storage/'.ltrim($path, '/');
            $outlet->front_thumbnail_url = Storage::disk('public')->exists($thumbnailPath)
                ? '/storage/'.ltrim($thumbnailPath, '/')
                : $outlet->front_photo_url;
        }

        $latestReceiptDate = DB::table('mobile_sales_receipts')
            ->where('id_outlet', $outlet->id_outlet)
            ->whereNotNull('receipt_photo_path')
            ->orderByDesc('tgl')
            ->orderByDesc('id')
            ->value('tgl');
        $latestReceipts = $latestReceiptDate
            ? DB::table('mobile_sales_receipts')
                ->where('id_outlet', $outlet->id_outlet)
                ->whereDate('tgl', Carbon::parse($latestReceiptDate)->toDateString())
                ->whereNotNull('receipt_photo_path')
                ->orderBy('id')
                ->get(['id', 'receipt_photo_path', 'tgl'])
            : collect();

        foreach ($latestReceipts as $receipt) {
            if (! Storage::disk('public')->exists($receipt->receipt_photo_path)) continue;
            $receiptPath = $receipt->receipt_photo_path;
            $photo = [
                'id' => (int) $receipt->id,
                'url' => '/storage/'.ltrim($receiptPath, '/'),
                'thumbnail_url' => $this->visitPhotoUrl($receiptPath, true),
                'date' => $receipt->tgl,
            ];
            $outlet->receipt_photos[] = $photo;
            $outlet->receipt_photo_url = $photo['url'];
            $outlet->receipt_thumbnail_url = $photo['thumbnail_url'];
            $outlet->receipt_photo_date = $photo['date'];
        }

        return $outlet;
    }
}
