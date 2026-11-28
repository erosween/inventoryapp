{{--
    Laporan kegiatan lapangan untuk SURYA Web. Inputnya berasal dari alur laporan SURYA Mobile.
--}}@extends('surya.layouts.workspace')
@section('title', 'Laporan Lapangan')
@section('active-page', 'field-reports')
@section('description', 'Pantau konsinyasi SA, survei kompetitor, dan kondisi jaringan outlet.')
@section('content')
<section class="surya-card">
    <form class="surya-report-filters" method="get">
        <label for="report-type">Jenis laporan</label>
        <select id="report-type" name="type" onchange="this.form.submit()">
            <option value="consignment" @selected($type === 'consignment')>Konsinyasi SA</option>
            <option value="survey" @selected($type === 'survey')>Survei Kompetitor</option>
            <option value="network" @selected($type === 'network')>Jaringan</option>
        </select>
    </form>
    <div class="surya-report-mobile-list" aria-label="Ringkasan laporan lapangan mobile">
        @forelse($rows as $row)
            <article class="surya-report-mobile-card"><header><strong>{{ $row->nama_outlet ?? $row->id_outlet }}</strong><span>{{ $row->namasf ?? $row->idsf }} · {{ \Carbon\Carbon::parse($row->reported_at)->format('d M Y H:i') }}</span></header><dl><div><dt>Detail</dt><dd>@if($type === 'consignment'){{ $row->serial_number }} · {{ $row->status }}@elseif($type === 'survey'){{ $row->operator }} · {{ $row->product ?: '—' }} · Rp {{ number_format($row->price ?? 0, 0) }}@else{{ $row->operator }} · Sinyal: {{ $row->signal_status }} · Data: {{ $row->data_status ?: '—' }}@endif</dd></div><div><dt>Catatan</dt><dd>{{ $row->notes ?: '—' }}</dd></div></dl></article>
        @empty <p class="surya-table-empty">Belum ada data.</p> @endforelse
    </div>
    <div class="surya-report-scroll" role="region" tabindex="0" aria-label="Daftar field report"><table class="surya-report-table">
        <thead><tr><th scope="col">Waktu</th><th scope="col">Outlet</th><th scope="col">SF</th><th scope="col">Detail</th><th scope="col">Catatan</th></tr></thead>
        <tbody>
        @forelse($rows as $row)
        <tr>
            <td>{{ \Carbon\Carbon::parse($row->reported_at)->format('d M Y H:i') }}</td>
            <td>{{ $row->nama_outlet ?? $row->id_outlet }}</td><td>{{ $row->namasf ?? $row->idsf }}</td>
            <td>@if($type === 'consignment'){{ $row->serial_number }} · {{ $row->status }}@elseif($type === 'survey'){{ $row->operator }} · {{ $row->product ?: '—' }} · Rp {{ number_format($row->price ?? 0, 0) }}@else{{ $row->operator }} · Sinyal: {{ $row->signal_status }} · Data: {{ $row->data_status ?: '—' }}@endif</td>
            <td>{{ $row->notes ?: '—' }}</td>
        </tr>
        @empty<tr><td colspan="5" class="surya-table-empty">Belum ada data.</td></tr>@endforelse
        </tbody>
    </table></div>
    @include('surya.partials.pagination', ['paginator' => $rows])
</section>
@endsection
