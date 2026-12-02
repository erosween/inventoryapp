{{--
    Upload Transaksi SURYA. Endpoint upload dan pemrosesan batch utama ada di MonitaDumaiController.
--}}<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><title>Upload TRX · SURYA</title>
@include('surya.partials.assets')
<link rel="stylesheet" href="{{ asset('css/surya-upload.css') }}?v={{ filemtime(public_path('css/surya-upload.css')) }}">
</head>
<body class="surya-upload-page"><div class="shell" id="app-shell" data-surya-workspace>
@include('surya.partials.sidebar', ['activePage' => 'transaction-upload'])
<div class="main surya-workspace-main">@include('surya.partials.header')<main class="content surya-content">
@include('surya.partials.page-heading', ['title' => 'Upload TRX'])
@if(session('success'))<div class="upload-alert" role="status"><i class="fa fa-check-circle" aria-hidden="true"></i> {{ session('success') }}</div>@endif
@if($errors->any())<div class="field-error" role="alert" tabindex="-1" id="upload-errors">Upload belum berhasil: {{ $errors->first() }}</div><script>document.getElementById('upload-errors').focus();</script>@endif
<div class="upload-grid">
<section class="upload-card" aria-labelledby="trx-title">
<header class="upload-card-header"><span class="upload-icon"><i class="fa fa-chart-column" aria-hidden="true"></i></span><h2 id="trx-title">Biometrik</h2><span class="upload-format">CSV</span></header>
<form class="drop" id="metrics-upload-form" method="POST" action="{{ route('surya.transaction-upload.store') }}" data-process-url="{{ route('surya.transaction-upload.process', ['upload' => '__UPLOAD__']) }}" data-owner="{{ auth()->id() }}" enctype="multipart/form-data">
@csrf
<label class="file-label" for="metrics-file">File transaksi</label>
<input class="file-input" id="metrics-file" type="file" name="metrics_file" accept=".csv,text/csv" aria-describedby="trx-file-hint" required>
<p class="upload-hint" id="trx-file-hint">Nama file: cvm.csv atau biometrik.csv · CSV UTF-8 · Maks. 20 MB · Format tanggal: YYYY-MM-DD, DD/MM/YYYY, atau DD-MMM-YYYY (contoh: 20-Nov-2026)</p>
@error('metrics_file')<div class="field-error" role="alert">{{ $message }}</div>@enderror
<div class="metrics-import-progress" hidden>
<div class="metrics-import-heading"><strong data-import-label>Menyiapkan upload</strong><span data-import-percent>0%</span></div>
<progress max="100" value="0" aria-label="Progres upload transaksi"></progress>
<p data-import-status role="status" aria-live="polite"></p>
</div>
<p class="field-error" data-import-error role="alert" hidden></p>
<div class="metrics-import-actions">
<button class="btn" type="submit"><i class="fa fa-upload" aria-hidden="true"></i><span data-import-button>Upload</span></button>
<button class="btn metrics-import-resume" type="button" data-import-resume hidden>Lanjutkan Upload</button>
<button class="btn metrics-import-resume" type="button" data-import-change hidden>Pilih File Lain</button>
</div>
</form></section>
<section class="upload-card upload-card-cvm" aria-labelledby="outlet-cvm-title">
<header class="upload-card-header">
    <span class="upload-icon"><i class="fa fa-chart-column" aria-hidden="true"></i></span>
    <h2 id="outlet-cvm-title">Transaksi Outlet CVM</h2>
    <span class="upload-format">CSV</span>
</header>
@foreach(['cvm' => 'CVM', 'sub-cvm' => 'Sub CVM'] as $kind => $label)
    <form class="drop upload-cvm-form" data-simple-upload method="POST" action="{{ route('surya.outlet-cvm.upload', $kind) }}" enctype="multipart/form-data">
        @csrf
        <label class="file-label" for="outlet-{{ $kind }}-file">File {{ $label }}</label>
        <input class="file-input" id="outlet-{{ $kind }}-file" type="file" name="cvm_file" accept=".csv,text/csv" aria-describedby="outlet-{{ $kind }}-hint" required>
        <p class="upload-hint" id="outlet-{{ $kind }}-hint">
            Kolom wajib: tanggal, id outlet, {{ str_replace('_', ' ', implode(', ', \App\Services\OutletCvmImport::FILE_COLUMNS[$kind])) }}.
            CSV UTF-8 · Maks. 20 MB.
        </p>
        <div class="metrics-import-actions">
            <button class="btn" type="submit"><i class="fa fa-upload" aria-hidden="true"></i> Upload {{ $label }}</button>
        </div>
        <p class="upload-hint" role="status" data-simple-status hidden></p>
    </form>
@endforeach
</section>
<section class="upload-card" aria-labelledby="taskforce-title">
<header class="upload-card-header"><span class="upload-icon"><i class="fa fa-bullseye" aria-hidden="true"></i></span><h2 id="taskforce-title">Taskforce</h2><span class="upload-format">Excel / CSV</span></header>
<form class="drop" id="taskforce-upload-form" data-simple-upload method="POST" action="{{ route('surya.taskforce.upload') }}" enctype="multipart/form-data">
@csrf
<div class="upload-fields">
<div><label class="file-label" for="taskforce-month">Bulan</label><input class="upload-input" id="taskforce-month" name="taskforce_month" type="month" value="{{ old('taskforce_month',now('Asia/Jakarta')->format('Y-m')) }}" required>
@error('taskforce_month')<div class="field-error" role="alert">{{ $message }}</div>@enderror</div>
<div><label class="file-label" for="taskforce-file">File taskforce</label><input class="file-input" id="taskforce-file" type="file" name="taskforce_file" accept=".xlsx,.xls,.csv" required>
@error('taskforce_file')<div class="field-error" role="alert">{{ $message }}</div>@enderror</div>
</div>
<p class="upload-hint">Excel / CSV · Maks. 5 MB</p>
<div class="metrics-import-actions"><button class="btn" type="submit"><i class="fa fa-upload" aria-hidden="true"></i> Upload</button><a class="surya-excel-action btn metrics-import-resume" href="{{ route('surya.taskforce.template') }}" aria-label="Unduh template" title="Unduh template"><i class="fas fa-file-excel" aria-hidden="true"></i></a></div>
<p class="upload-hint" role="status" data-simple-status hidden></p>
</form></section>
<section class="upload-card" aria-labelledby="outletlist-title">
<header class="upload-card-header"><span class="upload-icon"><i class="fa fa-store" aria-hidden="true"></i></span><h2 id="outletlist-title">Outletlist</h2><span class="upload-format">CSV</span></header>
<form class="drop" id="outletlist-upload-form" data-simple-upload method="POST" action="{{ route('surya.outletlist.upload') }}" enctype="multipart/form-data">
@csrf
<label class="file-label" for="outletlist-file">File outletlist</label><input class="file-input" id="outletlist-file" type="file" name="outletlist_file" accept=".csv,text/csv" aria-describedby="outletlist-hint" required>
<p class="upload-hint" id="outletlist-hint">CSV UTF-8 · Maks. 20 MB · Template mencakup kategori Top 20 TAP dan freq. Outlet yang tidak ada di file menjadi Reguler dan UNMAPPING. Koordinat check-in tetap tersimpan.</p>
@error('outletlist_file')<div class="field-error" role="alert">{{ $message }}</div>@enderror
<div class="metrics-import-actions"><button class="btn" type="submit"><i class="fa fa-upload" aria-hidden="true"></i> Upload Outletlist</button><a class="surya-excel-action btn metrics-import-resume" href="{{ route('surya.outletlist.template') }}" aria-label="Unduh template" title="Unduh template"><i class="fas fa-file-excel" aria-hidden="true"></i></a></div>
<p class="upload-hint" role="status" data-simple-status hidden></p>
</form></section>
<section class="upload-card" aria-labelledby="ngrs-title">
<header class="upload-card-header"><span class="upload-icon"><i class="fa fa-signal" aria-hidden="true"></i></span><h2 id="ngrs-title">NGRS</h2><span class="upload-format">CSV</span></header>
<form class="drop" data-simple-upload method="POST" action="{{ route('surya.ngrs.upload') }}" enctype="multipart/form-data">@csrf
<label class="file-label" for="ngrs-file">File transaksi NGRS</label><input class="file-input" id="ngrs-file" type="file" name="ngrs_file" accept=".csv,text/csv" required>
<p class="upload-hint">CSV UTF-8 · Maks. 20 MB / 150.000 baris · Tanggal DD/MM/YYYY atau YYYY-MM-DD. Upload mengganti bulan dalam file. Infiltrasi: INF DB / INF RH.</p>
@error('ngrs_file')<div class="field-error" role="alert">{{ $message }}</div>@enderror
<div class="metrics-import-actions"><button class="btn" type="submit"><i class="fa fa-upload" aria-hidden="true"></i> Upload NGRS</button><a class="btn metrics-import-resume" href="{{ route('surya.ngrs.template') }}">Template</a></div><p class="upload-hint" data-simple-status role="status" hidden></p>
</form></section>
</div></main></div></div>
<script src="{{ asset('js/surya-metrics-upload.js') }}?v={{ filemtime(public_path('js/surya-metrics-upload.js')) }}" defer></script>
<script src="{{ asset('js/surya-simple-upload.js') }}?v={{ filemtime(public_path('js/surya-simple-upload.js')) }}" defer></script>
</body></html>
