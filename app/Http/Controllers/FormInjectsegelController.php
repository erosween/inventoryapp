<?php

namespace App\Http\Controllers;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use App\Support\InjectProductConfig;
use App\Support\DenomGrouping;

class FormInjectsegelController extends Controller
{
    public function index(Request $request)
    {
        $idtap = session('idtap');
        $category = $request->query('category', 'SEGEL');
        $config = $this->categoryConfig($category);

        $denom = DenomGrouping::destinations(DB::table('denom'), $config['source_id'])->get(['iddenom', 'denom']);

        if($idtap == 'SBP_DUMAI'){

            $data = DB::table('kodetap')
                    ->select('*')
                    ->get();
        }else{
            $data = DB::table('kodetap')
                    ->select('*')
                    ->where('idtap',$idtap)
                    ->get();

        }

        return view('form/forminject', compact('data', 'idtap', 'denom', 'category', 'config'));

    }

    // Konversi stok sumber menjadi denom hasil inject. Pencatatan mutasi dan perubahan saldo dilakukan
    // dalam transaksi database.
    public function injectProses(Request $request)
    {
        $items = $request->input('items');
        if (! is_array($items)) {
            $items = [[
                'iddenom' => $request->input('iddenom'),
                'qty' => $request->input('qty'),
                'sn' => $request->input('sn'),
            ]];
        }

        $payload = [
            'idtap' => $request->input('idtap'),
            'tgl' => $request->input('tgl'),
            'category' => $request->input('category', 'SEGEL'),
            'items' => array_values($items),
        ];
        $payload['items'] = array_map(function (array $item): array {
            $start = trim((string) ($item['sn_awal'] ?? ''));
            $end = trim((string) ($item['sn_akhir'] ?? ''));
            $legacy = trim((string) ($item['sn'] ?? ''));
            if ($start === '' && $legacy !== '') {
                [$start, $end] = array_pad(preg_split('/\s*-\s*/', $legacy, 2), 2, '');
            }
            $item['sn_awal'] = $start;
            $item['sn_akhir'] = $end !== '' ? $end : $start;
            $item['sn'] = $start !== '' && $item['sn_akhir'] !== $start ? $start.' - '.$item['sn_akhir'] : $start;
            return $item;
        }, $payload['items']);
        $config = $this->categoryConfig($payload['category']);
        Validator::make($payload, [
            'idtap' => ['required', 'string', 'exists:kodetap,idtap'],
            'tgl' => ['required', 'date', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.iddenom' => ['required', 'string'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
            'items.*.sn_awal' => ['required', 'string', 'max:100'],
            'items.*.sn_akhir' => ['required', 'string', 'max:100'],
        ], [
            'items.required' => 'Tambahkan minimal satu denom.',
            'items.*.iddenom.required' => 'Denom wajib dipilih.',
            'items.*.qty.min' => 'Quantity minimal 1.',
            'items.*.sn_awal.required' => 'SN awal wajib diisi pada setiap denom.',
            'items.*.sn_akhir.required' => 'SN akhir wajib diisi pada setiap denom.',
        ])->validate();

        $sessionTap = (string) session('idtap');
        if ($sessionTap !== 'SBP_DUMAI' && $payload['idtap'] !== $sessionTap) {
            abort(403, 'TAP tidak sesuai dengan akses pengguna.');
        }

        $allowedDenoms = DenomGrouping::destinations(DB::table('denom'), $config['source_id'])
            ->pluck('iddenom')->map(fn ($id) => (string) $id)->flip();

        foreach ($payload['items'] as $item) {
            if (! $allowedDenoms->has((string) $item['iddenom'])) {
                throw ValidationException::withMessages([
                'items' => 'Terdapat denom yang tidak valid untuk kategori Inject Product yang dipilih.',
                ]);
            }
        }

        DB::transaction(function () use ($payload, $config) {
            $idtap = $payload['idtap'];
            $totalQty = collect($payload['items'])->sum(fn ($item) => (int) $item['qty']);
            $stokSegel = DB::table('stockawaltap')
                ->where('idtap', $idtap)
                ->where('iddenom', $config['source_id'])
                ->lockForUpdate()
                ->value('stock');

            if ($stokSegel === null) {
                throw ValidationException::withMessages(['items' => 'Stok sumber inject TAP tidak ditemukan.']);
            }
            if ((int) $stokSegel < $totalQty) {
                throw ValidationException::withMessages([
                    'items' => "Total quantity ({$totalQty}) melebihi stok Segel tersedia ({$stokSegel}).",
                ]);
            }

            $totalsByDenom = collect($payload['items'])
                ->groupBy('iddenom')
                ->map(fn ($rows) => $rows->sum(fn ($row) => (int) $row['qty']));
            $existingDestinations = DB::table('stockawaltap')
                ->where('idtap', $idtap)
                ->whereIn('iddenom', $totalsByDenom->keys())
                ->lockForUpdate()
                ->pluck('iddenom');
            if ($existingDestinations->count() !== $totalsByDenom->count()) {
                throw ValidationException::withMessages([
                    'items' => 'Salah satu stok denom tujuan belum tersedia pada TAP.',
                ]);
            }

            DB::table('injectvf')->insert(collect($payload['items'])->map(fn ($item) => [
                'idtap' => $idtap,
                'iddenom' => $item['iddenom'],
                'qty' => (int) $item['qty'],
                'sn' => $item['sn'],
                'tgl' => $payload['tgl'],
                'kategori' => $config['source_id'],
            ])->all());

            DB::table('stockawaltap')
                ->where('idtap', $idtap)
                ->where('iddenom', $config['source_id'])
                ->decrement('stock', $totalQty);

            foreach ($totalsByDenom as $iddenom => $qty) {
                DB::table('stockawaltap')
                    ->where('idtap', $idtap)
                    ->where('iddenom', $iddenom)
                    ->increment('stock', $qty);
            }
        });

        return redirect('injectvf')->with('status', count($payload['items']) . ' denom berhasil di-inject dan stok diperbarui.');
    }

    private function categoryConfig(string $category): array
    {
        return InjectProductConfig::for($category);
    }


public function getStockSegelTap(Request $request)
{
    $request->validate([
        'idtap' => 'required'
    ]);

    $stock = DB::table('stockawaltap')
        ->where('idtap', $request->idtap)
        ->where('iddenom', $request->input('category', 'SEGEL'))
        ->value('stock');

    return response()->json([
        'stock' => (int) ($stock ?? 0)
    ]);
}
}
