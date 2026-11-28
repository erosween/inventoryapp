@extends('surya.layouts.workspace')

@section('title', 'UI Component Showcase')
@section('active-page', '')
@section('description', 'Baseline visual internal untuk komponen enterprise SURYA.')
@section('content-class', 'surya-ui-showcase')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/surya-ui-showcase.css') }}?v={{ filemtime(public_path('css/surya-ui-showcase.css')) }}">
@endpush

@section('content')
    <div class="showcase-intro" role="note">
        <strong>Development-only baseline.</strong>
        Halaman ini hanya dapat dibuka oleh super admin dan digunakan untuk regression visual komponen shared.
    </div>

    <div class="showcase-grid">
        <section class="showcase-card" aria-labelledby="showcase-buttons">
            <header><h2 id="showcase-buttons">Button system</h2><p>Hierarki aksi, ukuran, state, dan touch target.</p></header>
            <div class="showcase-row">
                <button type="button" class="surya-button primary">Primary action</button>
                <button type="button" class="surya-button secondary">Secondary</button>
                <button type="button" class="surya-button tertiary">Tertiary</button>
                <button type="button" class="surya-button destructive">Hapus data</button>
                <button type="button" class="surya-button icon-only" aria-label="Pengaturan" title="Pengaturan"><i class="fas fa-sliders" aria-hidden="true"></i></button>
            </div>
            <div class="showcase-row">
                <button type="button" class="surya-button primary small">Small</button>
                <button type="button" class="surya-button primary" disabled>Disabled</button>
                <button type="button" class="surya-button primary" aria-busy="true"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Memuat…</button>
            </div>
        </section>

        <section class="showcase-card" aria-labelledby="showcase-form">
            <header><h2 id="showcase-form">Form &amp; filter toolbar</h2><p>Label, input, select, validation, dan alignment.</p></header>
            <form class="showcase-toolbar" onsubmit="return false">
                <label>Periode <input type="month" value="2026-11"></label>
                <label>Wilayah <select><option>Semua wilayah</option><option>Dumai Bengkalis</option></select></label>
                <label class="showcase-search">Cari outlet <input type="search" placeholder="Nama atau kode outlet"></label>
                <button type="submit" class="surya-button primary">Terapkan</button>
            </form>
            <p class="showcase-help">Status: <span class="showcase-badge success">Filter aktif</span> <span class="showcase-badge warning">2 pengecualian</span></p>
        </section>

        <section class="showcase-card showcase-wide" aria-labelledby="showcase-table">
            <header><h2 id="showcase-table">Enterprise table</h2><p>Header, alignment numerik, status, subtotal, dan grand total.</p></header>
            <div class="showcase-table-wrap" role="region" tabindex="0" aria-label="Contoh tabel komponen SURYA, geser untuk kolom lainnya">
                <table class="surya-report-table">
                    <caption class="sr-only">Contoh tabel transaksi untuk baseline komponen</caption>
                    <thead><tr><th scope="col">Outlet</th><th scope="col">Wilayah</th><th scope="col" class="numeric">Qty</th><th scope="col" class="numeric">Revenue</th><th scope="col">Status</th><th scope="col">Aksi</th></tr></thead>
                    <tbody>
                        <tr><td><strong>OUT-001 · Dumai Center</strong><small>Last update: 2 jam lalu</small></td><td>Dumai</td><td class="numeric">1,240</td><td class="numeric">Rp 128.450.000</td><td><span class="showcase-badge success">Aman</span></td><td><button type="button" class="surya-button tertiary small">Detail</button></td></tr>
                        <tr><td><strong>OUT-017 · Bengkalis</strong><small>Last update: kemarin</small></td><td>Bengkalis</td><td class="numeric">0</td><td class="numeric">Rp 0</td><td><span class="showcase-badge warning">Perlu cek</span></td><td><button type="button" class="surya-button tertiary small">Detail</button></td></tr>
                        <tr class="subtotal"><th scope="row" colspan="2">Subtotal Dumai</th><td class="numeric">1,240</td><td class="numeric">Rp 128.450.000</td><td colspan="2"></td></tr>
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="2">Grand total</th><td class="numeric">1,240</td><td class="numeric">Rp 128.450.000</td><td colspan="2"></td></tr></tfoot>
                </table>
            </div>
        </section>

        <section class="showcase-card" aria-labelledby="showcase-states">
            <header><h2 id="showcase-states">Data states</h2><p>State harus jelas tanpa bergantung pada warna saja.</p></header>
            <div class="showcase-state error" role="alert"><strong>Gagal memuat data.</strong><span>Coba lagi atau periksa filter.</span><button type="button" class="surya-button secondary small">Coba lagi</button></div>
            <div class="showcase-state empty"><strong>Belum ada data</strong><span>Ubah periode atau filter untuk melihat hasil.</span></div>
        </section>

        <section class="showcase-card" aria-labelledby="showcase-accessibility">
            <header><h2 id="showcase-accessibility">Accessibility contract</h2><p>Checklist minimum untuk regression review.</p></header>
            <ul class="showcase-checklist"><li>Focus-visible terlihat dan tidak tertutup overflow.</li><li>Header tabel memakai scope dan angka rata kanan.</li><li>Icon-only button memiliki accessible name.</li><li>Loading, empty, dan error memiliki status yang jelas.</li></ul>
        </section>
    </div>
@endsection
