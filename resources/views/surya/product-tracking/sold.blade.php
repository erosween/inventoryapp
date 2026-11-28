@extends('surya.layouts.workspace')

@section('title', 'Validasi ST')
@section('active-page', 'product-tracking-sold')
@section('description', 'Validasi SN SF Mobile dan form web SF Keluar terhadap ST Digipos.')
@section('content-class', 'pt-page')

@push('styles')<link rel="stylesheet" href="{{ asset('css/surya-product-tracking.css') }}?v={{ filemtime(public_path('css/surya-product-tracking.css')) }}"><link rel="stylesheet" href="{{ asset('css/surya-outlet-columns.css') }}?v={{ filemtime(public_path('css/surya-outlet-columns.css')) }}"><link rel="stylesheet" href="{{ asset('vendor/flatpickr/flatpickr.min.css') }}"><link rel="stylesheet" href="{{ asset('css/surya-outlet-date.css') }}?v={{ filemtime(public_path('css/surya-outlet-date.css')) }}">@endpush

@section('content')
    <section class="pt-card pt-sold-intro">
        <div class="pt-sold-intro-copy">
            <span class="pt-sold-icon"><i class="fas fa-code-compare"></i></span>
            <div><h2>Ringkasan Validasi ST · {{ $activeTab === 'progress' ? 'SN Progress' : 'SN Approve' }}</h2><p class="pt-subtitle mb-0">Validasi menggabungkan SN SF Mobile dan input form web SF Keluar yang memiliki ID outlet.</p></div>
        </div>
        <div class="pt-sold-stats" aria-label="Ringkasan validasi">
            <div><strong>{{ number_format($summary->matched_outlets) }}</strong><span>outlet sesuai</span></div>
            <div><strong>{{ number_format($summary->mismatch_outlets) }}</strong><span>outlet perlu dicek</span></div>
            <div><strong>{{ number_format($summary->matched_qty) }}</strong><span>qty SN cocok</span></div>
            <div><strong>{{ number_format($summary->mismatch_qty) }}</strong><span>qty SN belum cocok</span></div>
        </div>
    </section>

    <nav class="pt-sold-tabs" aria-label="Kategori SN">
        <a class="{{ $activeTab === 'progress' ? 'active' : '' }}" href="{{ route('surya.product-tracking.sold', array_merge(request()->query(), ['tab' => 'progress'])) }}"><i class="fas fa-hourglass-half"></i> SN Progress</a>
        <a class="{{ $activeTab === 'approve' ? 'active' : '' }}" href="{{ route('surya.product-tracking.sold', array_merge(request()->query(), ['tab' => 'approve'])) }}"><i class="fas fa-circle-check"></i> SN Approve</a>
    </nav>

    <form method="get" action="{{ route('surya.product-tracking.sold') }}" class="pt-card pt-grid pt-sold-filter">
        <div class="pt-field pt-date-field"><label for="sold-date">Tanggal ST</label><div class="pt-date-control"><input id="sold-date" class="pt-date-input" type="date" name="date" value="{{ $filters['date'] }}" max="{{ now('Asia/Jakarta')->toDateString() }}"><span class="pt-date-icon" aria-hidden="true"><i class="far fa-calendar-alt"></i></span></div></div>
        <div class="pt-field"><label for="sold-tap">TAP</label><select id="sold-tap" name="tap"><option value="">Semua TAP</option>@foreach($taps as $tap)<option value="{{ $tap }}" @selected($filters['tap']===$tap)>{{ $tap }}</option>@endforeach</select></div>
        <div class="pt-field"><label for="sold-sf">Sales Force</label><select id="sold-sf" name="sf"><option value="">Semua Sales Force</option>@foreach($sfs as $sf)<option value="{{ $sf->idsf }}" @selected($filters['sf']===$sf->idsf)>{{ $sf->namasf ?: $sf->idsf }}</option>@endforeach</select></div>
        <input type="hidden" name="tab" value="{{ $activeTab }}">
        <div class="pt-sold-actions"><button class="pt-button pt-apply-filter" type="submit"><i class="fas fa-filter"></i><span>Terapkan filter</span></button><button class="pt-button primary" type="submit" formaction="{{ route('surya.product-tracking.sold.download') }}" @disabled($summary->serial_count === 0)><i class="fas fa-download"></i> Download detail CSV</button><span class="pt-loading-status" role="status" aria-live="polite" hidden></span></div>
    </form>
    @error('download')<div class="pt-alert error">{{ $message }}</div>@enderror
    @if(!$hasScanUploads)<div class="pt-alert error">Belum ada upload ST Digipos pada tanggal ini. Qty ditampilkan sebagai belum cocok sampai file scan diunggah.</div>@endif

    @if($summary->serial_count > 0)
        @php
            $mismatchRate = $summary->outlet_count > 0 ? round(($summary->mismatch_outlets / $summary->outlet_count) * 100, 1) : 0;
            $topTap = collect($tapSummaries)->sortByDesc('mismatch_outlets')->first();
            $topTapShare = $summary->mismatch_outlets > 0 && $topTap ? round(($topTap->mismatch_outlets / $summary->mismatch_outlets) * 100, 1) : 0;
            $worstArea = collect($kecamatanSummaries)->filter(fn($row) => (int) $row->outlet_count > 0)->sortByDesc(fn($row) => ((int) $row->mismatch_outlets / (int) $row->outlet_count))->first();
            $worstAreaRate = $worstArea ? round(($worstArea->mismatch_outlets / $worstArea->outlet_count) * 100, 1) : 0;
        @endphp
        <section class="pt-card pt-decision-summary" aria-labelledby="pt-decision-title">
            <div class="pt-decision-heading"><div><p class="pt-eyebrow">Prioritas cek</p><h2 id="pt-decision-title">Mulai dari mismatch terbesar</h2></div><span class="pt-decision-period">{{ $filters['date'] }}</span></div>
            <div class="pt-decision-grid">
                <article><span class="pt-decision-index">01</span><div><strong>{{ number_format($summary->mismatch_qty) }} qty SN belum cocok</strong><p>{{ number_format($summary->mismatch_outlets) }} dari {{ number_format($summary->outlet_count) }} outlet ({{ $mismatchRate }}%). Tindakan: buka daftar outlet perlu dicek.</p></div></article>
                @if($topTap)<article><span class="pt-decision-index">02</span><div><strong>{{ $topTap->label }} menanggung {{ number_format($topTap->mismatch_outlets) }} outlet mismatch</strong><p>{{ $topTapShare }}% dari mismatch outlet. Tindakan: prioritaskan validasi TAP ini.</p></div></article>@endif
                @if($worstArea)<article><span class="pt-decision-index">03</span><div><strong>{{ $worstArea->label }} memiliki mismatch {{ $worstAreaRate }}%</strong><p>{{ number_format($worstArea->mismatch_outlets) }} dari {{ number_format($worstArea->outlet_count) }} outlet. Tindakan: cek area ini setelah TAP prioritas.</p></div></article>@endif
            </div>
        </section>
    @endif

    @if($summary->serial_count > 0)
        @if(empty($summaryTarget['summary_status']))
        @foreach([['Ringkasan per TAP', $tapSummaries], ['Ringkasan per Sales Force', $sfSummaries], ['Ringkasan per Kecamatan', $kecamatanSummaries]] as [$heading, $groups])
            @php($summaryLevel = str_contains($heading, 'TAP') ? 'tap' : (str_contains($heading, 'Kecamatan') ? 'kecamatan' : 'sf'))
            <section id="summary-{{ $summaryLevel }}" class="pt-card pt-summary-section">
                <div class="pt-summary-section-head"><h2>{{ $heading }}</h2><button type="button" class="pt-button pt-copy-summary" data-copy-summary="{{ $summaryLevel }}" aria-label="Salin PNG {{ $heading }}"><i class="far fa-copy" aria-hidden="true"></i><span>Copy PNG</span></button></div>
                @php($summaryColumns = [$summaryLevel => ['tap' => 'TAP', 'sf' => 'Sales Force', 'kecamatan' => 'Kecamatan'][$summaryLevel]])
                @if($summaryLevel === 'sf') @php($summaryColumns['tap'] = 'TAP') @endif
                @if($summaryLevel === 'kecamatan') @php($summaryColumns['cluster'] = 'CLUSTER') @endif
                @php($summaryColumns += ['outlet_count' => 'Total outlet', 'matched_outlets' => 'Outlet sesuai', 'mismatch_outlets' => 'Outlet perlu dicek', 'qty' => 'Total Qty', 'matched_qty' => 'Qty SN cocok', 'mismatch_qty' => 'Qty SN belum cocok'])
                <div class="pt-table-wrap" role="region" tabindex="0" aria-label="Ringkasan penjualan product tracking"><table class="pt-table pt-summary-table" data-summary-level="{{ $summaryLevel }}" data-summary-label="{{ $heading }}">
                    <thead><tr>
                        @foreach($summaryColumns as $column => $label)
                            @php($isSummarySorted = ($summaryTableOptions['summary_table'] ?? '') === $summaryLevel && ($summaryTableOptions['summary_sort'] ?? '') === $column)
                            @if(in_array($column, ['mismatch_digipos_qty', 'mismatch_non_digipos_qty'], true))<th>{{ $label }}</th>@else
                                <th><div class="tf-column-heading"><span>{{ $label }}@if($isSummarySorted)<i class="fas fa-arrow-{{ ($summaryTableOptions['summary_direction'] ?? 'asc') === 'desc' ? 'down' : 'up' }} tf-sort-indicator"></i>@endif</span><button type="button" class="tf-column-filter {{ array_key_exists($column, $summaryTableOptions["summary_{$summaryLevel}_columns"] ?? []) || array_key_exists($column, $summaryTableOptions["summary_{$summaryLevel}_exclude"] ?? []) ? 'is-active' : '' }}" data-column="{{ $column }}" data-label="{{ $label }}" data-summary-table="{{ $summaryLevel }}" data-selection="{{ json_encode($summaryTableOptions["summary_{$summaryLevel}_columns"] ?? new \stdClass()) }}" data-excluded="{{ json_encode($summaryTableOptions["summary_{$summaryLevel}_exclude"] ?? new \stdClass()) }}" aria-label="Filter dan urutkan {{ $label }}" aria-expanded="false"><i class="fas fa-filter"></i></button></div></th>
                            @endif
                        @endforeach
                    </tr></thead>
                    <tbody>
                    @foreach($groups as $group)
                        @php($groupKey = $group->key ?? '__NULL__')
                        @php($matchedUrl = route('surya.product-tracking.sold', array_merge(request()->query(), ['summary_level' => $summaryLevel, 'summary_key' => $groupKey, 'summary_status' => 'matched'])) )
                        @php($mismatchUrl = route('surya.product-tracking.sold', array_merge(request()->query(), ['summary_level' => $summaryLevel, 'summary_key' => $groupKey, 'summary_status' => 'mismatch'])) )
                        <tr><td>{{ $group->label }}</td>@if($summaryLevel === 'sf')<td>{{ $group->tap ?: 'Tanpa TAP' }}</td>@elseif($summaryLevel === 'kecamatan')<td>{{ $group->cluster }}</td>@endif<td>{{ number_format($group->outlet_count) }}</td><td><a class="pt-summary-link is-good" href="{{ $matchedUrl }}" aria-label="Lihat {{ $group->matched_outlets }} outlet sesuai untuk {{ $group->label }}">{{ number_format($group->matched_outlets) }}</a></td><td><a class="pt-summary-link {{ $group->mismatch_outlets ? 'is-bad' : 'is-good' }}" href="{{ $mismatchUrl }}" aria-label="Lihat {{ $group->mismatch_outlets }} outlet perlu dicek untuk {{ $group->label }}">{{ number_format($group->mismatch_outlets) }}</a></td><td>{{ number_format($group->qty) }}</td><td>{{ number_format($group->matched_qty) }}</td><td><span class="pt-mismatch-total">{{ number_format($group->mismatch_qty) }}</span><span class="pt-mismatch-breakdown"><span>ST: {{ number_format($group->mismatch_digipos_qty) }}</span><span>Non ST: {{ number_format($group->mismatch_non_digipos_qty) }}</span></span></td></tr>
                    @endforeach
                    @if($summaryLevel === 'tap')
                        @foreach($clusterSummaries as $clusterSummary)
                            <tr class="pt-cluster-summary-row {{ $clusterSummary->label === 'Grand Total' ? 'pt-grand-total-row' : '' }}"><td><strong>{{ $clusterSummary->label }}</strong></td><td>{{ number_format($clusterSummary->outlet_count) }}</td><td>{{ number_format($clusterSummary->matched_outlets) }}</td><td>{{ number_format($clusterSummary->mismatch_outlets) }}</td><td>{{ number_format($clusterSummary->qty) }}</td><td>{{ number_format($clusterSummary->matched_qty) }}</td><td><span class="pt-mismatch-total">{{ number_format($clusterSummary->mismatch_qty) }}</span><span class="pt-mismatch-breakdown"><span>ST: {{ number_format($clusterSummary->mismatch_digipos_qty) }}</span><span>Non ST: {{ number_format($clusterSummary->mismatch_non_digipos_qty) }}</span></span></td></tr>
                        @endforeach
                    @endif
                    </tbody>
                </table></div>
                <div class="pt-summary-mobile-tools" aria-label="Filter dan urutkan ringkasan">
                    @foreach($summaryColumns as $column => $label)
                        @if(!in_array($column, ['mismatch_digipos_qty', 'mismatch_non_digipos_qty'], true))<button type="button" class="tf-column-filter {{ array_key_exists($column, $summaryTableOptions["summary_{$summaryLevel}_columns"] ?? []) || array_key_exists($column, $summaryTableOptions["summary_{$summaryLevel}_exclude"] ?? []) ? 'is-active' : '' }}" data-column="{{ $column }}" data-label="{{ $label }}" data-summary-table="{{ $summaryLevel }}" data-selection="{{ json_encode($summaryTableOptions["summary_{$summaryLevel}_columns"] ?? new \stdClass()) }}" data-excluded="{{ json_encode($summaryTableOptions["summary_{$summaryLevel}_exclude"] ?? new \stdClass()) }}"><span>{{ $label }}</span><i class="fas fa-filter"></i></button>@endif
                    @endforeach
                </div>
                <div class="pt-summary-mobile">
                    @forelse($groups as $group)
                        @php($groupKey = $group->key ?? '__NULL__')
                        @php($matchedUrl = route('surya.product-tracking.sold', array_merge(request()->query(), ['summary_level' => $summaryLevel, 'summary_key' => $groupKey, 'summary_status' => 'matched'])) )
                        @php($mismatchUrl = route('surya.product-tracking.sold', array_merge(request()->query(), ['summary_level' => $summaryLevel, 'summary_key' => $groupKey, 'summary_status' => 'mismatch'])) )
                        <article class="pt-summary-mobile-card">
                            <h3>{{ $group->label }}</h3>
                            @if($summaryLevel === 'sf')<div><span>TAP</span><strong>{{ $group->tap ?: 'Tanpa TAP' }}</strong></div>@endif
                            @if($summaryLevel === 'kecamatan')<div><span>Cluster</span><strong>{{ $group->cluster }}</strong></div>@endif
                            <div><span>Total outlet</span><strong>{{ number_format($group->outlet_count) }}</strong></div>
                            <div><span>Outlet sesuai</span><a class="pt-chip good pt-summary-link" href="{{ $matchedUrl }}">{{ number_format($group->matched_outlets) }}</a></div>
                            <div><span>Outlet perlu dicek</span><a class="pt-chip {{ $group->mismatch_outlets ? 'bad' : 'good' }} pt-summary-link" href="{{ $mismatchUrl }}">{{ number_format($group->mismatch_outlets) }}</a></div>
                            <div><span>Total Qty</span><strong>{{ number_format($group->qty) }}</strong></div>
                            <div><span>Qty SN cocok</span><strong>{{ number_format($group->matched_qty) }}</strong></div>
                            <div><span>Qty SN belum cocok</span><strong class="pt-mismatch-mobile"><span>{{ number_format($group->mismatch_qty) }}</span><small>ST: {{ number_format($group->mismatch_digipos_qty) }}<br>Non ST: {{ number_format($group->mismatch_non_digipos_qty) }}</small></strong></div>
                        </article>
                    @empty
                        <p class="pt-empty mb-0">Tidak ada ringkasan yang cocok dengan filter kolom ini.</p>
                    @endforelse
                    @if($summaryLevel === 'tap')
                        @foreach($clusterSummaries as $clusterSummary)
                            <article class="pt-summary-mobile-card pt-cluster-summary-row {{ $clusterSummary->label === 'Grand Total' ? 'pt-grand-total-row' : '' }}"><h3>{{ $clusterSummary->label }}</h3><div><span>Total outlet</span><strong>{{ number_format($clusterSummary->outlet_count) }}</strong></div><div><span>Outlet sesuai</span><strong>{{ number_format($clusterSummary->matched_outlets) }}</strong></div><div><span>Outlet perlu dicek</span><strong>{{ number_format($clusterSummary->mismatch_outlets) }}</strong></div><div><span>Total Qty</span><strong>{{ number_format($clusterSummary->qty) }}</strong></div><div><span>Qty SN cocok</span><strong>{{ number_format($clusterSummary->matched_qty) }}</strong></div><div><span>Qty SN belum cocok</span><strong class="pt-mismatch-mobile"><span>{{ number_format($clusterSummary->mismatch_qty) }}</span><small>ST: {{ number_format($clusterSummary->mismatch_digipos_qty) }}<br>Non ST: {{ number_format($clusterSummary->mismatch_non_digipos_qty) }}</small></strong></div></article>
                        @endforeach
                    @endif
                </div>
            </section>
        @endforeach
        @endif

        <section id="sold-outlet-results" class="pt-card">
            <div class="pt-result-head"><div><h2>{{ ($summaryTarget['summary_status'] ?? '') === 'matched' ? 'Outlet sesuai' : (($summaryTarget['summary_status'] ?? '') === 'mismatch' ? 'Outlet perlu dicek' : 'Rincian per outlet') }}</h2><span class="pt-muted">{{ number_format($outlets->total()) }} outlet{{ !empty($summaryTarget['summary_status']) ? ($summaryTarget['summary_status'] === 'matched' ? ' sesuai' : ' perlu dicek') : '' }}{{ !empty($summaryTarget['summary_key']) && $summaryTarget['summary_key'] !== '__NULL__' ? ' · '.$summaryTarget['summary_key'] : '' }} · bandingkan qty input SN dengan SN Digipos yang cocok di outlet yang sama.</span></div><div class="pt-result-actions"><button type="button" class="pt-button pt-copy-summary" data-copy-summary="outlet" aria-label="Salin ringkasan outlet"><i class="far fa-copy" aria-hidden="true"></i><span>Copy PNG</span></button>@if(!empty($summaryTarget['summary_status']))<a class="pt-button" href="{{ route('surya.product-tracking.sold', request()->except(['summary_level','summary_key','summary_status','page'])) }}">Kembali</a>@endif</div></div>
            <div class="pt-table-wrap" role="region" tabindex="0" aria-label="Detail penjualan product tracking"><table class="pt-table detail-table">
                <thead><tr>
                    <th><div class="tf-column-heading"><span>Waktu Visit (WIB)@if(($tableOptions['sort'] ?? '') === 'visit_at')<i class="fas fa-arrow-{{ ($tableOptions['direction'] ?? 'asc') === 'desc' ? 'down' : 'up' }} tf-sort-indicator"></i>@endif</span><button type="button" class="tf-column-filter {{ array_key_exists('visit_at', $tableOptions['columns'] ?? []) || array_key_exists('visit_at', $tableOptions['exclude'] ?? []) ? 'is-active' : '' }}" data-column="visit_at" data-label="Waktu Visit (WIB)" aria-label="Filter dan urutkan Waktu Visit" aria-expanded="false"><i class="fas fa-filter"></i></button></div></th>
                    @foreach(['nama_outlet' => 'Outlet', 'id_outlet' => 'ID Outlet', 'kecamatan' => 'Kecamatan', 'tap' => 'TAP', 'namasf' => 'Sales Force', 'kategori_outlet' => 'Kategori Outlet', 'qty' => 'Total Qty', 'matched_qty' => 'Qty SN cocok', 'mismatch_qty' => 'Qty SN belum cocok', 'status' => 'Status'] as $column => $label)
                            <th><div class="tf-column-heading"><span>{{ $label }}@if(($tableOptions['sort'] ?? '') === $column)<i class="fas fa-arrow-{{ ($tableOptions['direction'] ?? 'asc') === 'desc' ? 'down' : 'up' }} tf-sort-indicator"></i>@endif</span><button type="button" class="tf-column-filter {{ array_key_exists($column, $tableOptions['columns'] ?? []) || array_key_exists($column, $tableOptions['exclude'] ?? []) ? 'is-active' : '' }}" data-column="{{ $column }}" data-label="{{ $label }}" aria-label="Filter dan urutkan {{ $label }}" aria-expanded="false"><i class="fas fa-filter"></i></button></div></th>
                    @endforeach
                    <th>SN</th>
                </tr></thead>
                <tbody>
                    @forelse($outlets as $outlet)
                    <tr class="{{ (int) $outlet->mismatch_qty === 0 ? 'pt-row-matched' : 'pt-row-mismatch' }}"><td>{{ $outlet->visit_at_display ?: '—' }}</td><td>{{ $outlet->nama_outlet ?: 'Nama outlet tidak tersedia' }}</td><td>{{ $outlet->id_outlet }}</td><td>{{ $outlet->kecamatan ?: '–' }}</td><td>{{ $outlet->tap }}</td><td>{{ $outlet->namasf ?: '—' }}</td><td>{{ $outlet->kategori_outlet ?: 'Reguler' }}</td><td>{{ number_format($outlet->qty) }}</td><td>{{ number_format($outlet->matched_qty) }}</td><td><span class="pt-mismatch-total">{{ number_format($outlet->mismatch_qty) }}</span><span class="pt-mismatch-breakdown"><span>ST: {{ number_format($outlet->mismatch_digipos_qty) }}</span><span>Non ST: {{ number_format($outlet->mismatch_non_digipos_qty) }}</span></span></td><td>@if((int) $outlet->mismatch_qty === 0)<span class="pt-chip good">Sesuai</span>@else<span class="pt-chip bad">Perlu dicek</span>@endif</td><td><button type="button" class="pt-button pt-view-outlet-sn" data-id-outlet="{{ $outlet->id_outlet }}" data-mismatch-qty="{{ $outlet->mismatch_qty }}" data-st-qty="{{ $outlet->mismatch_digipos_qty }}" data-non-st-qty="{{ $outlet->mismatch_non_digipos_qty }}" aria-expanded="false"><i class="fas fa-barcode"></i> Lihat SN</button></td></tr>
                    <tr class="pt-outlet-sn-row" hidden><td colspan="12"><div class="pt-outlet-sn-panel" data-outlet-sn-panel><span class="pt-muted">Klik “Lihat SN” untuk memuat data.</span></div></td></tr>
                @empty
                    <tr><td colspan="12" class="pt-empty">Tidak ada outlet untuk pilihan status ini pada filter tanggal dan transaksi yang dipilih.</td></tr>
                @endforelse
                </tbody>
            </table></div>
            <div class="pt-outlet-mobile-list">
                @forelse($outlets as $outlet)
                    <article class="pt-outlet-mobile-card">
                        <div class="pt-outlet-mobile-head"><div><h3>{{ $outlet->nama_outlet ?: 'Nama outlet tidak tersedia' }}</h3><span>{{ $outlet->id_outlet }} · {{ $outlet->tap }}</span></div>@if((int) $outlet->mismatch_qty === 0)<span class="pt-chip good">Sesuai</span>@else<span class="pt-chip bad">Perlu dicek</span>@endif</div>
                        <dl><div><dt>Waktu Visit (WIB)</dt><dd>{{ $outlet->visit_at_display ?: '—' }}</dd></div><div><dt>Kecamatan</dt><dd>{{ $outlet->kecamatan ?: '–' }}</dd></div><div><dt>Sales Force</dt><dd>{{ $outlet->namasf ?: '—' }}</dd></div><div><dt>Kategori Outlet</dt><dd>{{ $outlet->kategori_outlet ?: 'Reguler' }}</dd></div><div><dt>Total Qty</dt><dd>{{ number_format($outlet->qty) }}</dd></div><div><dt>Qty SN cocok</dt><dd>{{ number_format($outlet->matched_qty) }}</dd></div><div><dt>Qty SN belum cocok</dt><dd class="pt-mismatch-mobile"><span>{{ number_format($outlet->mismatch_qty) }}</span><small>ST: {{ number_format($outlet->mismatch_digipos_qty) }}<br>Non ST: {{ number_format($outlet->mismatch_non_digipos_qty) }}</small></dd></div></dl>
                        <button type="button" class="pt-button pt-view-outlet-sn" data-id-outlet="{{ $outlet->id_outlet }}" data-mismatch-qty="{{ $outlet->mismatch_qty }}" data-st-qty="{{ $outlet->mismatch_digipos_qty }}" data-non-st-qty="{{ $outlet->mismatch_non_digipos_qty }}" aria-expanded="false"><i class="fas fa-barcode"></i> Lihat SN</button>
                        <div class="pt-outlet-sn-panel pt-outlet-mobile-sn-panel" data-outlet-sn-panel hidden><span class="pt-muted">Klik “Lihat SN” untuk memuat data.</span></div>
                    </article>
                @empty
                    <p class="pt-empty mb-0">Tidak ada outlet untuk pilihan status ini pada filter tanggal dan transaksi yang dipilih.</p>
                @endforelse
            </div>
            <nav class="pt-outlet-pagination" aria-label="Pagination rincian outlet">
                <span class="pt-outlet-pagination-summary">Menampilkan {{ number_format($outlets->firstItem() ?? 0) }}–{{ number_format($outlets->lastItem() ?? 0) }} dari {{ number_format($outlets->total()) }} outlet</span>
                <div class="pt-outlet-pagination-controls">
                    @if($outlets->onFirstPage())<span class="pt-page-button disabled" aria-disabled="true">‹ Sebelumnya</span>@else<a class="pt-page-button" href="{{ $outlets->previousPageUrl() }}#sold-outlet-results">‹ Sebelumnya</a>@endif
                    <span class="pt-page-count">Halaman {{ $outlets->currentPage() }} dari {{ max(1, $outlets->lastPage()) }}</span>
                    @if($outlets->hasMorePages())<a class="pt-page-button primary" href="{{ $outlets->nextPageUrl() }}#sold-outlet-results">Berikutnya ›</a>@else<span class="pt-page-button disabled" aria-disabled="true">Berikutnya ›</span>@endif
                </div>
            </nav>
        </section>
    @else
        <section class="pt-card"><p class="pt-empty mb-0">Belum ada input SN dari SF Mobile atau form web SF Keluar ber-ID outlet pada filter ini.</p></section>
    @endif
    <div id="tf-column-menu" class="tf-column-menu" role="dialog" aria-labelledby="tf-column-title" hidden data-standalone="true" data-preserve-outlet-position="true" data-values-url="{{ route('surya.product-tracking.sold.filter-values') }}" data-selection="{{ json_encode($tableOptions['columns'] ?? new \stdClass()) }}" data-excluded="{{ json_encode($tableOptions['exclude'] ?? new \stdClass()) }}">
        <div class="tf-column-menu-body"><div class="tf-column-menu-heading"><strong id="tf-column-title">Filter kolom</strong><button type="button" data-filter-close aria-label="Tutup filter">×</button></div>
            <div class="tf-sort-menu"><button type="button" data-sort-direction="asc"><i class="fas fa-arrow-up"></i> Smallest to Largest</button><button type="button" data-sort-direction="desc"><i class="fas fa-arrow-down"></i> Largest to Smallest</button><button type="button" data-sort-clear>Urutan default</button></div>
            <input class="input" type="search" data-filter-search placeholder="Cari nilai…" aria-label="Cari nilai filter"><div class="tf-column-menu-tools"><button type="button" data-filter-all>Pilih semua</button><button type="button" data-filter-none>Kosongkan pilihan</button></div><div data-filter-values class="tf-column-values"></div><p data-filter-message role="status" aria-live="polite"></p><button type="button" data-filter-more hidden>Muat lainnya</button>
        </div><div class="tf-column-menu-actions"><button type="button" class="btn btn-secondary" data-filter-reset>Hapus filter</button><button type="button" class="btn" data-filter-apply>Terapkan</button></div>
    </div>
    <script src="{{ asset('js/vendor/html2canvas.min.js') }}?v=1.4.1" defer></script>
    <script src="{{ asset('js/surya-taskforce-columns.js') }}?v={{ filemtime(public_path('js/surya-taskforce-columns.js')) }}" defer></script>
    <script src="{{ asset('vendor/flatpickr/flatpickr.min.js') }}" defer></script>
    <script src="{{ asset('vendor/flatpickr/id.js') }}" defer></script>
    <script src="{{ asset('js/surya-sold-date.js') }}?v={{ filemtime(public_path('js/surya-sold-date.js')) }}" defer></script>
    <script>
    history.scrollRestoration = 'manual';
    window.addEventListener('pageshow', () => {
        const rawState = sessionStorage.getItem('surya-sold-outlet-scroll');
        if (!rawState) return;
        sessionStorage.removeItem('surya-sold-outlet-scroll');
        try {
            const state = JSON.parse(rawState);
            if (state.href !== location.pathname + location.search) return;
            const restore = () => {
                window.scrollTo(state.x || 0, state.y || 0);
                const wrap = document.querySelector('#sold-outlet-results > .pt-table-wrap');
                if (wrap) { wrap.scrollLeft = state.left || 0; wrap.scrollTop = state.top || 0; }
            };
            requestAnimationFrame(() => { restore(); requestAnimationFrame(restore); });
        } catch { sessionStorage.removeItem('surya-sold-outlet-scroll'); }
    });
    const updateSoldPinnedColumns = () => {
        document.querySelectorAll('#sold-outlet-results .detail-table').forEach(table => {
            const headers = [...table.tHead?.rows[0]?.cells || []];
            const frozenColumnCount = Math.min(3, headers.length);
            const leftOffsets = headers.map((_, index) => headers
                .slice(0, index)
                .reduce((offset, header) => offset + header.getBoundingClientRect().width, 0));
            [...table.rows].forEach(row => [...row.cells].forEach((cell, index) => {
                if (cell.colSpan > 1 || index >= frozenColumnCount) return;
                cell.style.setProperty('--pt-sticky-left', `${leftOffsets[index]}px`);
                cell.classList.add('pt-sticky-left-cell');
                if (row.parentElement.tagName === 'THEAD') cell.classList.add('pt-sticky-left-head');
            }));
        });
    };
    updateSoldPinnedColumns();
    window.addEventListener('resize', updateSoldPinnedColumns, {passive:true});
    if (window.ResizeObserver) {
        const soldTableResizeObserver = new ResizeObserver(updateSoldPinnedColumns);
        document.querySelectorAll('#sold-outlet-results .detail-table').forEach(table => soldTableResizeObserver.observe(table));
    }
    document.addEventListener('click', async (event) => {
        const summaryCopyButton = event.target.closest('.pt-copy-summary');
        if (summaryCopyButton) {
            const isOutletSummary = summaryCopyButton.dataset.copySummary === 'outlet';
            const section = summaryCopyButton.closest(isOutletSummary ? '#sold-outlet-results' : '.pt-summary-section');
            const table = section?.querySelector(isOutletSummary ? '.detail-table' : '.pt-summary-table');
            if (!table) return;
            if (typeof window.html2canvas !== 'function') {
                summaryCopyButton.setAttribute('aria-label', 'Fitur PNG belum siap. Muat ulang halaman.');
                return;
            }
            const buttonLabel = summaryCopyButton.querySelector('span');
            const originalLabel = buttonLabel?.textContent || 'Copy PNG';
            summaryCopyButton.disabled = true;
            if (buttonLabel) buttonLabel.textContent = 'Membuat PNG…';
            const exportCard = document.createElement('section');
            exportCard.className = 'pt-summary-export';
            const title = document.createElement('h2');
            title.textContent = isOutletSummary ? (section.querySelector('h2')?.textContent || 'Ringkasan per Outlet') : table.dataset.summaryLabel;
            const subtitle = document.createElement('p');
            const activeTab = document.querySelector('.pt-sold-tabs a.active')?.textContent.trim();
            subtitle.textContent = `${activeTab ? `${activeTab} · ` : ''}${new Intl.DateTimeFormat('id-ID', {day:'numeric', month:'long', year:'numeric'}).format(new Date(`${document.querySelector('#sold-date')?.value || new Date().toISOString().slice(0,10)}T00:00:00`))}`;
            const tableClone = table.cloneNode(true);
            tableClone.querySelectorAll('.tf-column-filter, .tf-sort-indicator, .pt-view-outlet-sn').forEach(element => element.remove());
            tableClone.querySelectorAll('.pt-outlet-sn-row').forEach(row => row.remove());
            tableClone.querySelectorAll('.pt-sticky-left-cell').forEach(cell => { cell.classList.remove('pt-sticky-left-cell', 'pt-sticky-left-head'); cell.style.removeProperty('--pt-sticky-left'); });
            const exportWidth = Math.max(table.scrollWidth, table.offsetWidth, 900);
            tableClone.style.width = `${exportWidth}px`;
            tableClone.style.minWidth = `${exportWidth}px`;
            const exportWrap = document.createElement('div');
            exportWrap.className = 'pt-summary-export-table';
            exportWrap.style.width = `${exportWidth}px`;
            exportWrap.append(tableClone);
            exportCard.append(title, subtitle, exportWrap);
            Object.assign(exportCard.style, {position:'fixed', left:'-100000px', top:'0', width:`${exportWidth + 48}px`, zIndex:'-1'});
            document.body.append(exportCard);
            try {
                const canvas = await window.html2canvas(exportCard, {backgroundColor:'#f3f5f9', scale:Math.min(window.devicePixelRatio || 1, 2), useCORS:true, logging:false});
                const png = await new Promise((resolve, reject) => canvas.toBlob(blob => blob ? resolve(blob) : reject(new Error('PNG tidak dapat dibuat.')), 'image/png'));
                if (navigator.clipboard?.write && window.ClipboardItem && window.isSecureContext) {
                    await navigator.clipboard.write([new ClipboardItem({'image/png':png})]);
                } else {
                    const link = document.createElement('a');
                    link.download = `validasi-st-${summaryCopyButton.dataset.copySummary}-${document.querySelector('#sold-date')?.value || 'ringkasan'}.png`;
                    link.href = URL.createObjectURL(png);
                    link.click();
                    window.setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                }
                summaryCopyButton.classList.add('is-copied');
                if (buttonLabel) buttonLabel.textContent = navigator.clipboard?.write && window.ClipboardItem && window.isSecureContext ? 'PNG tersalin' : 'PNG diunduh';
                window.setTimeout(() => { summaryCopyButton.classList.remove('is-copied'); if (buttonLabel) buttonLabel.textContent = originalLabel; }, 2200);
            } catch (error) {
                summaryCopyButton.setAttribute('aria-label', error.name === 'NotAllowedError' ? 'Clipboard ditolak browser; coba lagi untuk mengunduh PNG.' : 'Gagal membuat PNG ringkasan.');
                if (buttonLabel) buttonLabel.textContent = 'Gagal, coba lagi';
            } finally {
                exportCard.remove();
                summaryCopyButton.disabled = false;
            }
            return;
        }
        const rangeHistoryButton = event.target.closest('.pt-range-digipos');
        if (rangeHistoryButton) {
            const cell = rangeHistoryButton.closest('td');
            const details = cell.querySelector('.pt-range-digipos-results');
            if (details) {
                details.hidden = !details.hidden;
                rangeHistoryButton.textContent = details.hidden ? 'Cek DigiPOS' : 'Tutup riwayat';
                return;
            }
            rangeHistoryButton.disabled = true;
            rangeHistoryButton.textContent = 'Memuat…';
            const params = new URLSearchParams({id_outlet: rangeHistoryButton.dataset.idOutlet, start: rangeHistoryButton.dataset.start, end: rangeHistoryButton.dataset.end, date: @json($filters['date']), tab: @json($activeTab)});
            if (@json($filters['tap'])) params.set('tap', @json($filters['tap']));
            if (@json($filters['sf'])) params.set('sf', @json($filters['sf']));
            try {
                const response = await fetch(@json(route('surya.product-tracking.sold.outlet-range-digipos')) + '?' + params.toString(), {headers: {'Accept': 'application/json'}});
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'Riwayat DigiPOS gagal dimuat.');
                rangeHistoryButton.textContent = 'Tutup riwayat';
                const result = document.createElement('div'); result.className = 'pt-range-digipos-results';
                if (!data.rows.length) result.textContent = 'Belum ditemukan di ST DigiPOS.';
                for (const match of data.rows) {
                    const line = document.createElement('div');
                    const formattedDate = new Intl.DateTimeFormat('id-ID', {day: '2-digit', month: 'short', year: 'numeric'}).format(new Date(`${match.date}T00:00:00`));
                    line.textContent = `${formattedDate} · ${match.outlet} (${match.id_outlet}) · ${match.product} · ${new Intl.NumberFormat('id-ID').format(match.qty)} SN`;
                    result.append(line);
                }
                cell.append(result);
            } catch (error) {
                rangeHistoryButton.textContent = 'Coba lagi';
                rangeHistoryButton.title = error.message || 'Riwayat DigiPOS gagal dimuat.';
            } finally { rangeHistoryButton.disabled = false; }
            return;
        }
        const button = event.target.closest('.pt-view-outlet-sn');
        const moreButton = event.target.closest('.pt-load-more-outlet-sn');
        if (!button && !moreButton) return;
        const mobileCard = button?.closest('.pt-outlet-mobile-card');
        const detailRow = button ? button.closest('tr')?.nextElementSibling : moreButton.closest('.pt-outlet-sn-panel')?.closest('tr');
        const panel = mobileCard?.querySelector('[data-outlet-sn-panel]') || detailRow?.querySelector('[data-outlet-sn-panel]') || moreButton?.closest('[data-outlet-sn-panel]');
        if (!panel) return;
        const buttonOriginal = button?.innerHTML;
        if (button) {
            const isOpen = mobileCard ? !panel.hidden : !detailRow.hidden;
            if (isOpen) { if (mobileCard) panel.hidden = true; else detailRow.hidden = true; button.setAttribute('aria-expanded', 'false'); return; }
            if (mobileCard) panel.hidden = false; else detailRow.hidden = false;
            button.setAttribute('aria-expanded', 'true');
            if (panel.dataset.loaded === 'true') return;
            button.disabled = true;
            button.classList.add('is-loading');
            button.innerHTML = '<span class="pt-spinner" aria-hidden="true"></span><span>Memuat SN…</span>';
        }
        const page = moreButton ? Number(panel.dataset.nextPage || 2) : 1;
        if (moreButton) { moreButton.disabled = true; moreButton.innerHTML = '<span class="pt-spinner" aria-hidden="true"></span> Memuat…'; }
        else panel.innerHTML = '<span class="pt-spinner" aria-hidden="true"></span> Memuat SN…';
        const outletId = button?.dataset.idOutlet || panel.dataset.idOutlet;
        panel.dataset.idOutlet = outletId;
        const params = new URLSearchParams({id_outlet: outletId, date: @json($filters['date']), tab: @json($activeTab), page: String(page)});
        params.set('match_type', @json(($summaryTarget['summary_status'] ?? '') === 'matched' ? 'matched' : 'mismatch'));
        if (@json($filters['tap'])) params.set('tap', @json($filters['tap']));
        if (@json($filters['sf'])) params.set('sf', @json($filters['sf']));
        try {
            const response = await fetch(@json(route('surya.product-tracking.sold.outlet-serials')) + '?' + params.toString(), {headers: {'Accept': 'application/json'}});
            if (!response.ok) throw new Error('Gagal memuat SN outlet.');
            const data = await response.json();
            let tableWrap = panel.querySelector('.pt-outlet-sn-table-wrap');
            let table = tableWrap?.querySelector('.pt-outlet-sn-table');
            if (!table) { table = document.createElement('table'); table.className = 'pt-outlet-sn-table'; table.innerHTML = '<thead><tr><th>Denom / PV</th><th>SN awal</th><th>SN akhir</th><th>Qty</th><th>Status</th><th>Riwayat ST DigiPOS</th></tr></thead><tbody></tbody>'; }
            if (!tableWrap) { tableWrap = document.createElement('div'); tableWrap.className = 'pt-outlet-sn-table-wrap'; tableWrap.append(table); }
            const tbody = table.querySelector('tbody');
            for (const item of data.rows) {
                const row = document.createElement('tr');
                for (const [index, value] of [item.denom, item.start, item.end, new Intl.NumberFormat('id-ID').format(item.qty)].entries()) { const cell = document.createElement('td'); if (index === 1 || index === 2) { const copy = document.createElement('button'); copy.type = 'button'; copy.className = 'pt-copy-sn'; copy.dataset.copySn = value; copy.setAttribute('aria-label', `Salin SN ${value}`); copy.textContent = value; cell.append(copy); } else cell.textContent = value; row.append(cell); }
                const statusCell = document.createElement('td'); const statusChip = document.createElement('span'); statusChip.className = `pt-chip ${item.coverage === 'ST' ? 'good' : 'bad'}`; statusChip.textContent = item.coverage || '—'; statusCell.append(statusChip); row.append(statusCell);
                const historyCell = document.createElement('td');
                if (item.coverage === 'ST') {
                    const historyButton = document.createElement('button'); historyButton.type = 'button'; historyButton.className = 'pt-button pt-range-digipos'; historyButton.dataset.idOutlet = outletId; historyButton.dataset.start = item.start; historyButton.dataset.end = item.end; historyButton.textContent = 'Cek DigiPOS';
                    historyCell.append(historyButton);
                } else {
                    historyCell.textContent = '—';
                    historyCell.className = 'pt-muted';
                    historyCell.title = 'Rentang Non ST tidak memiliki riwayat ST DigiPOS.';
                }
                row.append(historyCell);
                tbody.append(row);
            }
            if (!data.rows.length && page === 1) panel.textContent = @json(($summaryTarget['summary_status'] ?? '') === 'matched' ? 'Tidak ada SN cocok untuk outlet ini.' : 'Tidak ada SN yang belum cocok untuk outlet ini.');
            else if (data.rows.length) {
                if (!panel.querySelector('.pt-outlet-sn-description')) {
                    const description = document.createElement('p'); description.className = 'pt-muted pt-outlet-sn-description'; description.textContent = @json(($summaryTarget['summary_status'] ?? '') === 'matched') ? 'Daftar SN yang cocok di outlet ini.' : `SN belum cocok: ${new Intl.NumberFormat('id-ID').format(Number(button?.dataset.mismatchQty || 0))} · ST: ${new Intl.NumberFormat('id-ID').format(Number(button?.dataset.stQty || 0))} · Non ST: ${new Intl.NumberFormat('id-ID').format(Number(button?.dataset.nonStQty || 0))}`;
                    panel.replaceChildren(description, tableWrap);
                } else if (!tableWrap.isConnected) panel.append(tableWrap);
                panel.querySelector('.pt-load-more-outlet-sn')?.remove();
                if (data.has_more) { const loadMore = document.createElement('button'); loadMore.type = 'button'; loadMore.className = 'pt-button pt-load-more-outlet-sn'; loadMore.textContent = 'Muat 50 rentang berikutnya'; panel.append(loadMore); panel.dataset.nextPage = String(page + 1); }
            }
            panel.dataset.loaded = 'true';
        } catch (error) { if (moreButton) { moreButton.disabled = false; moreButton.textContent = 'Coba muat lagi'; } else panel.textContent = error.message || 'Gagal memuat SN outlet.'; }
        finally { if (button) { button.disabled = false; button.classList.remove('is-loading'); button.innerHTML = buttonOriginal; } }
    });
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('.pt-copy-sn');
        if (!button) return;
        const sn = button.dataset.copySn;
        try {
            if (navigator.clipboard && window.isSecureContext) await navigator.clipboard.writeText(sn);
            else {
                const helper = document.createElement('textarea'); helper.value = sn; helper.setAttribute('readonly', ''); helper.style.position = 'fixed'; helper.style.opacity = '0'; document.body.append(helper); helper.select();
                const copied = document.execCommand('copy'); helper.remove(); if (!copied) throw new Error('copy-failed');
            }
            button.classList.add('is-copied'); button.setAttribute('aria-label', `SN ${sn} tersalin`); button.dataset.originalText ||= button.textContent; button.textContent = 'Tersalin ✓';
            window.setTimeout(() => { button.textContent = button.dataset.originalText; button.classList.remove('is-copied'); button.setAttribute('aria-label', `Salin SN ${sn}`); }, 1400);
        } catch { button.setAttribute('aria-label', `Gagal menyalin SN ${sn}`); }
    });
    document.addEventListener('click', (event) => {
        const link = event.target.closest('.pt-page a[href]');
        if (!link || link.target === '_blank' || link.hasAttribute('download') || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const target = new URL(link.href, location.href);
        if (target.origin !== location.origin || link.classList.contains('pt-navigating')) return;
        link.classList.add('pt-navigating');
        link.setAttribute('aria-busy', 'true');
        const spinner = document.createElement('span'); spinner.className = 'pt-spinner pt-link-spinner'; spinner.setAttribute('aria-hidden', 'true');
        link.prepend(spinner);
    });
    </script>
    <script>
    document.querySelector('.pt-sold-filter')?.addEventListener('submit', (event) => {
        const button = event.submitter;
        const form = event.currentTarget;
        if (button?.formAction?.includes('/download')) {
            const original = button.innerHTML;
            button.disabled = true;
            button.innerHTML = '<span class="pt-spinner" aria-hidden="true"></span> Menyiapkan CSV…';
            window.setTimeout(() => { button.disabled = false; button.innerHTML = original; }, 4000);
            return;
        }
        if (!button?.classList.contains('pt-apply-filter')) return;
        if (form.dataset.submitting === 'true') { event.preventDefault(); return; }
        form.dataset.submitting = 'true';
        form.setAttribute('aria-busy', 'true');
        button.disabled = true;
        button.innerHTML = '<span class="pt-spinner" aria-hidden="true"></span><span>Memfilter…</span>';
        const status = form.querySelector('.pt-loading-status');
        if (status) { status.textContent = 'Sedang memuat ringkasan dan rincian SN untuk filter ini.'; status.hidden = false; }
    });
    </script>
    @if(!empty($summaryTarget['summary_status']))<script>requestAnimationFrame(() => document.getElementById('sold-outlet-results')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));</script>@endif
@endsection
