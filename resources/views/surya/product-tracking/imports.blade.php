@extends('surya.layouts.workspace')

@section('title', $kind==='warehouse'?'Warehouse Digipos':'Upload Digipos')
@section('active-page', $kind==='warehouse'?'product-tracking-warehouse':'product-tracking-upload')
@section('description', $kind==='warehouse'?'Impor snapshot warehouse untuk pencocokan serial.':'Upload ST Digipos dan SO PV/SA untuk pencocokan SN Stock Outlet.')
@section('content-class', 'pt-page')

@push('styles')<link rel="stylesheet" href="{{ asset('css/surya-product-tracking.css') }}?v={{ filemtime(public_path('css/surya-product-tracking.css')) }}">@endpush

@section('content')
    <section class="pt-card">
        @if(in_array($kind, ['scan','so-pv','so-sa','sales-stock'], true))
            <nav class="pt-sold-tabs mb-3" aria-label="Jenis upload">
                <a class="{{ $kind==='scan'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'scan']) }}">ST Digipos</a>
                <a class="{{ $kind==='so-sa'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'so-sa']) }}">SO SA</a>
                <a class="{{ $kind==='so-pv'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'so-pv']) }}">SO PV</a>
                <a class="{{ $kind==='sales-stock'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'sales-stock']) }}">Stok SN Sales</a>
            </nav>
        @endif
        @if($kind==='sales-stock')
            @include('surya.product-tracking.sales-stock-upload')
        @else
        <h2>{{ $kind==='warehouse'?'Upload Warehouse Digipos':($kind==='scan'?'Upload ST Digipos':'Upload SO '.strtoupper(substr($kind,3))) }}</h2>
        <p class="pt-subtitle">Pilih file CSV. {{ str_starts_with($kind, 'so-') ? 'Kolom wajib hanya tanggal SO dan SN; outlet dicocokkan otomatis dari transaksi ST Surya.' : 'Setelah header terbaca, petakan kolom sesuai data transaksi.' }}</p>
        @if(in_array($kind, ['scan','so-pv','so-sa'], true))
            <div class="pt-alert info d-flex align-items-center justify-content-between pt-upload-info">
                <span>Upload tidak memeriksa duplikat otomatis. Jika perlu, periksa duplikat yang sudah tercatat secara terpisah.</span>
                <a class="pt-button" href="{{ route('surya.product-tracking.imports.duplicates', ['kind' => $kind]) }}"><i class="fas fa-magnifying-glass"></i> Cek Duplikat</a>
            </div>
        @endif
        @if(str_starts_with($kind, 'so-'))<div class="pt-alert info">Format file: <strong>tanggal SO | SN</strong>. Tanggal SO diisi pada setiap baris; outlet dicari otomatis dari ST Surya.</div>@endif
        @if(!auth()->user()?->isSuperAdmin())<div class="pt-muted">Upload hanya tersedia untuk Admin.</div>@else
        <form method="post" action="{{ route('surya.product-tracking.imports.stage') }}" enctype="multipart/form-data" class="pt-grid pt-upload-form" data-loading-message="Membaca header dan menyiapkan pratinjau file…" data-loading-label="Membaca…">
            @csrf<input type="hidden" name="kind" value="{{ $kind }}">
            <div class="pt-field pt-upload-file-field"><label for="pt-file">{{ $kind==='scan'?'File ST Digipos':(str_starts_with($kind,'so-')?'File SO '.strtoupper(substr($kind,3)):'File Digipos') }}</label><div class="pt-file-control"><input class="pt-file-input" id="pt-file" type="file" name="file" accept=".csv,.txt" required><label class="pt-file-action" for="pt-file">Pilih file</label><span class="pt-file-name pt-muted" id="pt-file-name">Belum ada file dipilih</span></div><small class="pt-file-hint">CSV · Maksimal 100 MB · Header pada baris pertama</small></div>
            <div class="pt-field pt-upload-submit"><button class="pt-button primary" type="submit"><i class="fas fa-upload"></i><span>Baca Header</span></button><span class="pt-loading-status" role="status" aria-live="polite" hidden></span></div>
        </form>@endif
        @endif
    </section>

    @if($kind==='sales-stock')
        <section class="pt-card">
            <div class="pt-result-head"><div><h2>Riwayat Upload Stok SN Sales</h2><span class="pt-muted">10 upload per halaman.</span></div></div>
            <div class="pt-table-wrap" role="region" tabindex="0" aria-label="Riwayat upload stok SN Sales"><table class="pt-table"><thead><tr><th>Waktu Upload (WIB)</th><th>File</th><th>Jumlah Baris</th><th>Diunggah Oleh</th></tr></thead><tbody>
                @forelse($uploads as $upload)<tr><td>{{ \Carbon\Carbon::parse($upload->created_at, 'Asia/Jakarta')->setTimezone('Asia/Jakarta')->format('d M Y H:i') }} WIB</td><td>{{ $upload->filename }}</td><td>{{ number_format($upload->row_count) }}</td><td>{{ $upload->username }}</td></tr>@empty<tr><td colspan="4" class="pt-empty">Belum ada stok SN Sales yang diunggah.</td></tr>@endforelse
            </tbody></table></div>
            @if($uploads->hasPages())
                <nav class="pt-pagination d-flex align-items-center justify-content-between" aria-label="Navigasi riwayat upload stok SN Sales">
                    <span class="pt-muted">10 upload per halaman · Halaman {{ $uploads->currentPage() }}</span>
                    <div class="d-flex align-items-center pt-pagination-actions">
                        @if($uploads->onFirstPage())<span class="pt-button" aria-disabled="true">Sebelumnya</span>@else<a class="pt-button" href="{{ $uploads->previousPageUrl() }}">Sebelumnya</a>@endif
                        @if($uploads->hasMorePages())<a class="pt-button" href="{{ $uploads->nextPageUrl() }}">Berikutnya</a>@else<span class="pt-button" aria-disabled="true">Berikutnya</span>@endif
                    </div>
                </nav>
            @endif
        </section>
    @endif
    @if($kind==='scan')
        <section class="pt-card">
            <nav class="pt-sold-tabs" aria-label="Periode ringkasan upload"><a class="{{ $period==='daily'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'scan','period'=>'daily']) }}">Harian</a><a class="{{ $period==='monthly'?'active':'' }}" href="{{ route('surya.product-tracking.imports',['kind'=>'scan','period'=>'monthly']) }}">Bulanan</a></nav>
            <h2>Total SN berhasil diupload per {{ $period==='monthly'?'bulan':'tanggal' }}</h2>
            <p class="pt-subtitle">File baru mengikuti pola pv_dumai_… / sa_dumai_… untuk DUMAI BENGKALIS dan pv_rohil_… / sa_rohil_… untuk ROKAN HILIR. File lama diklasifikasikan dari panjang SN (12 digit PV; 15 digit SA, atau 16 jika nol depannya masih ada) dan cluster dari TAP outlet berdasarkan ID outlet.</p>
            <div class="pt-table-wrap" role="region" tabindex="0" aria-label="Total SN berhasil diupload">
                <table class="pt-table">
                    <thead><tr><th>Tanggal Scan</th><th>DUMAI BENGKALIS · PV</th><th>DUMAI BENGKALIS · SA</th><th>ROKAN HILIR · PV</th><th>ROKAN HILIR · SA</th><th>Total PV</th><th>Total SA</th><th>Total All</th></tr></thead>
                    <tbody>
                        @forelse($dailyTotals as $total)
                            <tr>
                                <td>{{ $period==='monthly' ? \Carbon\Carbon::parse($total->scan_date)->locale('id')->translatedFormat('F Y') : \Carbon\Carbon::parse($total->scan_date)->format('j M Y') }}</td>
                                <td>{{ number_format($total->dumai_bengkalis_pv_qty) }}</td>
                                <td>{{ number_format($total->dumai_bengkalis_sa_qty) }}</td>
                                <td>{{ number_format($total->rokan_hilir_pv_qty) }}</td>
                                <td>{{ number_format($total->rokan_hilir_sa_qty) }}</td>
                                <td>{{ number_format($total->total_pv_qty) }}</td>
                                <td>{{ number_format($total->total_sa_qty) }}</td>
                                <td><strong>{{ number_format($total->total_qty) }}</strong></td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="pt-empty">Belum ada SN yang berhasil diupload.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if($dailyTotals->hasPages())
                <nav class="pt-pagination d-flex align-items-center justify-content-between" aria-label="Navigasi halaman total SN">
                    <span class="pt-muted">10 tanggal per halaman · Halaman {{ $dailyTotals->currentPage() }}</span>
                    <div class="d-flex align-items-center pt-pagination-actions">
                        @if($dailyTotals->onFirstPage())<span class="pt-button" aria-disabled="true">Sebelumnya</span>@else<a class="pt-button" href="{{ $dailyTotals->previousPageUrl() }}">Sebelumnya</a>@endif
                        <span class="pt-muted">Halaman {{ $dailyTotals->currentPage() }}</span>
                        @if($dailyTotals->hasMorePages())<a class="pt-button" href="{{ $dailyTotals->nextPageUrl() }}">Berikutnya</a>@else<span class="pt-button" aria-disabled="true">Berikutnya</span>@endif
                    </div>
                </nav>
            @endif
        </section>
    @endif
    @if($pending->isNotEmpty())<section class="pt-card"><h2>Upload menunggu pemetaan</h2><div class="pt-table-wrap"><table class="pt-table"><thead><tr><th>File</th><th>Tanggal</th><th>Diunggah (WIB)</th><th>Aksi</th></tr></thead><tbody>@foreach($pending as $item)<tr><td>{{ $item->filename }}</td><td>{{ $item->scan_date?:'—' }}</td><td>{{ \Carbon\Carbon::parse($item->created_at, 'Asia/Jakarta')->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</td><td><a class="pt-button" href="{{ route('surya.product-tracking.mapping',$item->id) }}">Petakan Kolom</a></td></tr>@endforeach</tbody></table></div></section>@endif

    @if($kind!=='sales-stock')<section class="pt-card"><div class="pt-result-head"><div><h2>Riwayat Upload</h2><span class="pt-muted">{{ str_starts_with($kind,'so-')?'Riwayat SN SO yang dipakai menghitung redeem Stock Outlet.':($kind==='warehouse'?'Warehouse terbaru yang selesai diimpor menjadi sumber pencocokan aktif.':'Riwayat ST Digipos yang dipakai mencocokkan SN outlet.') }}</span></div></div>
        <div class="pt-table-wrap"><table class="pt-table"><thead><tr><th>Waktu Upload (WIB)</th><th>File</th><th>{{ str_starts_with($kind,'so-')?'Tanggal SO':'Tanggal Scan' }}</th><th>Baris</th><th>Status</th></tr></thead><tbody>
        @forelse($uploads as $item)<tr><td>{{ \Carbon\Carbon::parse($item->created_at, 'Asia/Jakarta')->setTimezone('Asia/Jakarta')->format('d/m/Y H:i') }} WIB</td><td>{{ $item->filename }}</td><td>{{ $item->scan_date?:'—' }}</td><td>{{ number_format($item->row_count) }}</td><td>@if($item->status==='complete')<span class="pt-chip good">Selesai</span>@else<span class="pt-chip bad">Duplikat · tidak dihitung</span>@endif</td></tr>@empty<tr><td colspan="5" class="pt-empty">Belum ada file {{ str_starts_with($kind,'so-')?'SO':'ST Digipos' }}.</td></tr>@endforelse
        </tbody></table></div>
        @if($uploads->hasPages())
            <nav class="pt-pagination d-flex align-items-center justify-content-between" aria-label="Navigasi riwayat upload">
                <span class="pt-muted">10 upload per halaman · Halaman {{ $uploads->currentPage() }}</span>
                <div class="d-flex align-items-center pt-pagination-actions">
                    @if($uploads->onFirstPage())<span class="pt-button" aria-disabled="true">Sebelumnya</span>@else<a class="pt-button" href="{{ $uploads->previousPageUrl() }}">Sebelumnya</a>@endif
                    @if($uploads->hasMorePages())<a class="pt-button" href="{{ $uploads->nextPageUrl() }}">Berikutnya</a>@else<span class="pt-button" aria-disabled="true">Berikutnya</span>@endif
                </div>
            </nav>
        @endif
    </section>
    @endif
    @if(auth()->user()?->isSuperAdmin())
        @push('scripts')
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const input = document.getElementById('pt-file');
                const name = document.getElementById('pt-file-name');
                input?.addEventListener('change', () => {
                    const file = input.files?.[0];
                    name.textContent = file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} MB` : 'Belum ada file dipilih';
                });
                document.querySelectorAll('form.pt-upload-form[data-loading-message]').forEach((form) => {
                    form.addEventListener('submit', () => {
                        if (form.dataset.submitting === 'true') return;
                        if (!['scan','so-pv','so-sa','sales-stock'].includes(form.querySelector('[name="kind"]')?.value)) return;
                        form.dataset.submitting = 'true';
                        form.setAttribute('aria-busy', 'true');
                        const button = form.querySelector('button[type="submit"]');
                        const status = form.querySelector('.pt-loading-status');
                        if (button) {
                            button.disabled = true;
                            button.innerHTML = `<span class="pt-spinner" aria-hidden="true"></span><span>${form.dataset.loadingLabel}</span>`;
                        }
                        if (status) {
                            status.textContent = form.dataset.loadingMessage;
                            status.hidden = false;
                        }
                    });
                });
                const stockInput = document.getElementById('sales-stock-file');
                const stockName = document.getElementById('sales-stock-file-name');
                stockInput?.addEventListener('change', () => {
                    const file = stockInput.files?.[0];
                    stockName.textContent = file ? `${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} MB` : 'Belum ada file dipilih';
                });
            });
        </script>
        @endpush
    @endif
@endsection
