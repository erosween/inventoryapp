<?php

namespace App\Http\Controllers;

use App\Imports\SuryaTargetImport;
use App\Exports\SuryaStockOnHandExport;
use App\Support\SuryaTapScope;
use App\Support\SuryaStockStatus;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class SuryaStockController extends Controller
{
    private array $clusters = [
        'Dumai Bengkalis' => ['DUMAI', 'BENGKALIS', 'DURI', 'RUPAT', 'SEI PAKNING'],
        'Rokan Hilir' => ['BAGAN BATU', 'BAGAN SIAPI-API', 'UJUNG TANJUNG'],
    ];

    // Stock On Hand. Tampilan ini terpisah dari snapshot per tanggal di sisaStockController.
    public function stock(Request $request)
    {
        // The PV tab covers regular vouchers only.
        $family = strtoupper((string) $request->query('family', 'PV')) === 'SA' ? 'SA' : 'PV';
        $today = now();
        $daysLeft = max(1, collect(range($today->day, $today->daysInMonth))->filter(fn ($day) => ! $today->copy()->day($day)->isWeekend())->count());
        $tapScopes = SuryaTapScope::forUser($request->user(), $request->session()->get('idtap'));
        $selectedTap = trim((string) $request->query('tap'));
        $search = trim((string) $request->query('q'));
        $sfQuery = DB::table('idsf')->where('idsf', 'like', 'SF%')
            ->when($tapScopes !== null, fn ($query) => $query->whereIn('idtap', $tapScopes));
        $taps = (clone $sfQuery)->whereNotNull('idtap')->whereRaw("TRIM(idtap) <> ''")
            ->distinct()->orderBy('idtap')->pluck('idtap');
        $sfQuery->when($selectedTap !== '', fn ($query) => $query->where('idtap', $selectedTap))
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where('idsf', 'like', $like)->orWhere('namasf', 'like', $like)->orWhere('idtap', 'like', $like);
            }));
        $sfRowsQuery = (clone $sfQuery)->select('idsf', 'namasf', 'idtap')->orderBy('idtap')->orderBy('namasf');
        $sfRows = $request->boolean('download')
            ? $sfRowsQuery->get()
            : $sfRowsQuery->paginate((int) $request->query('per_page', 25), ['*'], 'sf_page')->withQueryString();
        $sfCollection = $sfRows instanceof LengthAwarePaginator ? $sfRows->getCollection() : $sfRows;
        $sfIds = $sfCollection->pluck('idsf');
        $targets = DB::table('surya_sf_targets')->whereIn('idsf', $sfIds)->where('product_family', $family)->get()->groupBy('idsf');
        $denoms = DB::table('denom')->where(function ($q) use ($family) {
            if ($family === 'SA') $q->where('product', 'SA')->where('stock_form', 'INJECT');
            else $q->where('product', 'PV')->where('product_variant', 'REGULER')->where('stock_form', 'INJECT')->where('group_name', '!=', 'LAINNYA');
        })->get(['iddenom', 'denom', 'group_name']);
        $denomKeys = $denoms->groupBy(fn ($d) => $family === 'PV' ? strtoupper($d->group_name) : strtoupper(preg_replace('/^SA\s+/i', '', $d->denom)))->map(fn ($rows) => $rows->pluck('iddenom')->values());
        $stock = DB::table('stockawalsf')->whereIn('idsf', $sfIds)->whereIn('iddenom', $denoms->pluck('iddenom'))->get()->groupBy('idsf');
        $sales = \App\Support\SalesSource::legacy()->whereIn('idsf', $sfIds)->whereBetween('tgl', [$today->copy()->startOfMonth(), $today->copy()->endOfDay()])->whereIn('iddenom', $denoms->pluck('iddenom'))->get(['idsf', 'iddenom', 'qty']);
        $mobileSales = \App\Support\SalesSource::mobile()->whereIn(DB::raw('COALESCE(owner_idsf,idsf)'), $sfIds)->where('status', 'approved')->whereBetween('tgl', [$today->copy()->startOfMonth(), $today->copy()->endOfDay()])->whereIn('iddenom', $denoms->pluck('iddenom'))->get([DB::raw('COALESCE(owner_idsf,idsf) AS idsf'), 'iddenom', 'qty']);
        $sales = $sales->concat($mobileSales)->groupBy('idsf');

        $rows = $sfCollection->map(function ($sf) use ($targets, $denomKeys, $stock, $sales, $daysLeft, $family) {
            $targetRows = $targets->get($sf->idsf, collect())->keyBy('validity');
            if ($family === 'PV') {
                $targetRows = $targetRows->sortKeys(SORT_NATURAL);
            }
            $stockRows = $stock->get($sf->idsf, collect())->keyBy('iddenom');
            $salesRows = $sales->get($sf->idsf, collect())->groupBy('iddenom')->map(fn ($r) => $r->sum('qty'));
            $items = $targetRows->map(function ($target, $validity) use ($denomKeys, $stockRows, $salesRows, $daysLeft) {
                $iddenoms = $denomKeys->get($validity, collect());
                $actual = (int) $salesRows->only($iddenoms->all())->sum();
                $daily = (int) ceil(max(0, $target->target_qty - $actual) / $daysLeft);
                $onHand = (int) $stockRows->only($iddenoms->all())->sum('stock');
                return ['validity' => $validity, 'target' => (int) $target->target_qty, 'daily' => $daily, 'actual' => $actual, 'stock' => $onHand, 'recommendation' => max(0, $daily - $onHand)]
                    + SuryaStockStatus::describe($onHand, $daily, (int) $target->target_qty);
            })->values();
            return ['idsf' => $sf->idsf, 'namasf' => $sf->namasf, 'idtap' => $sf->idtap, 'cluster' => $this->clusterFor($sf->idtap), 'items' => $items];
        })->filter(fn ($row) => $row['items']->isNotEmpty());

        if ($request->boolean('download')) {
            $normalizedSearch = mb_strtolower($search);
            $exportRows = $rows->filter(function ($row) use ($normalizedSearch) {
                return $normalizedSearch === '' || str_contains(mb_strtolower(implode(' ', [
                    $row['idsf'], $row['namasf'], $row['idtap'], $row['cluster'],
                ])), $normalizedSearch);
            })->values();

            return Excel::download(
                new SuryaStockOnHandExport($family, $exportRows),
                'surya-stock-on-hand-'.$family.'-'.now()->format('Y-m-d-His').'.xlsx'
            );
        }

        $stockBufferDays = SuryaStockStatus::BUFFER_DAYS;

        return view('surya.stock-on-hand', compact('family', 'rows', 'daysLeft', 'taps', 'selectedTap', 'search', 'stockBufferDays', 'sfRows'));
    }

    public function export(Request $request)
    {
        $request->merge(['download' => true]);

        return $this->stock($request);
    }

    // Input Target. Halaman, upload, dan perubahan target memakai controller ini.
    public function targets()
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $targets = DB::table('surya_sf_targets')->join('idsf', 'idsf.idsf', '=', 'surya_sf_targets.idsf')->select('surya_sf_targets.*', 'idsf.namasf', 'idsf.idtap')->orderBy('idsf.namasf')->orderBy('product_family')->orderBy('validity')->get();
        $sfs = DB::table('idsf')->where('idsf', 'like', 'SF%')->select('idsf', 'namasf', 'idtap')->orderBy('idtap')->orderBy('namasf')->paginate(25)->withQueryString();
        return view('surya.input-target', compact('targets', 'sfs'));
    }

    public function upload(Request $request)
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $request->validate(['target_file' => ['required', 'file', 'mimes:xlsx,xls,csv']]);
        Excel::import(new SuryaTargetImport, $request->file('target_file'));
        return back()->with('success', 'Target berhasil di-upload.');
    }

    public function update(Request $request, int $target)
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $data = $request->validate(['target_qty' => ['required', 'integer', 'min:0']]);
        $query = DB::table('surya_sf_targets')->where('id', $target);
        abort_unless($query->exists(), 404);
        $query->update(['target_qty' => $data['target_qty'], 'updated_at' => now()]);
        return back()->with('success', 'Target diperbarui.');
    }

    private function clusterFor(string $tap): string
    {
        foreach ($this->clusters as $name => $taps) if (in_array($tap, $taps, true)) return $name;
        return '—';
    }
}
