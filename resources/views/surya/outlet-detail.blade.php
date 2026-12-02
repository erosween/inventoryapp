{{--
    Detail Outlet Digipos dan Non-Digipos. Profil, metrik, ringkasan, dan ekspor terhubung ke
    MonitaDumaiController.
--}}<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><title>RS Fundamental · SURYA</title>

<link rel="stylesheet" href="{{ asset('css/surya-outlet.css') }}?v={{ filemtime(public_path('css/surya-outlet.css')) }}">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
    @include('surya.partials.assets')
<link rel="stylesheet" href="{{ asset('css/surya-outlet-columns.css') }}?v={{ filemtime(public_path('css/surya-outlet-columns.css')) }}">
<link rel="stylesheet" href="{{ asset('vendor/flatpickr/flatpickr.min.css') }}">
<link rel="stylesheet" href="{{ asset('css/surya-outlet-date.css') }}?v={{ filemtime(public_path('css/surya-outlet-date.css')) }}">
<script src="{{ asset('vendor/flatpickr/flatpickr.min.js') }}" defer></script>
<script src="{{ asset('vendor/flatpickr/id.js') }}" defer></script>
<script src="{{ asset('js/surya-outlet-date.js') }}?v={{ filemtime(public_path('js/surya-outlet-date.js')) }}" defer></script>
</head>
<body><div class="shell" id="app-shell" data-surya-workspace>
@include('surya.partials.sidebar', ['activePage' => 'outlet-detail'])

<div class="main surya-workspace-main">
    @include('surya.partials.header')
    <main class="content surya-content">
        @include('surya.partials.page-heading', ['title' => 'RS Fundamental', 'description' => $activeTab !== 'non-digipos' ? ($nonPjp ? 'Outlet Digipos UNMAPPING dengan CVM FM-1 > 0.' : 'Penjualan dan transaksi outlet Digipos.') : 'Visit dan transaksi outlet non-Digipos.'])
        <div class="outlet-summary"><span class="count">{{ number_format($nonPjp ? $outlets->total() : ($activeTab === 'digipos' ? $outletCount : $nonDigiposCount)) }} outlet</span>@if($activeTab === 'digipos')<span>Cutoff ST SA/PV: <strong>{{ $salesCutoffDate }}</strong></span>@endif</div>
        <nav class="outlet-tabs" aria-label="Jenis outlet">
            @foreach(['digipos' => ['Outlet Digipos', $outletCount], 'digipos-non-pjp' => ['Digipos Non-PJP', $nonPjp ? $outlets->total() : null], 'non-digipos' => ['Outlet Non-Digipos', $nonDigiposCount]] as $tab => [$label, $count])
                <a class="outlet-tab {{ $activeTab === $tab ? 'active' : '' }}" @if($activeTab === $tab) aria-current="page" @endif href="{{ route('surya.outlet-detail', array_merge($activeTab === $tab ? request()->query() : request()->except(['columns', 'exclude', 'sort', 'direction', 'page']), ['tab' => $tab])) }}"><i class="fas fa-store" aria-hidden="true"></i> {{ $label }} @if($count !== null)<span>{{ number_format($count) }}</span>@endif</a>
            @endforeach
        </nav>
        @if($activeTab !== 'non-digipos')
        <form class="filters outlet-filter-form" method="get" action="{{ route('surya.outlet-detail') }}">
            <input type="hidden" name="tab" value="{{ $activeTab }}">
            <input type="hidden" name="mode" value="{{ request('mode') === 'transactions' ? 'transactions' : 'active' }}">
            @include('surya.partials.outlet-date-filter')
            @unless($nonPjp)
            <a class="surya-excel-action btn" href="{{ route('surya.outlet-detail.export', array_merge(request()->except(['page', 'per_page']), ['sales_cutoff' => $salesCutoffValue])) }}" aria-label="Export Excel" title="Export Excel"><i class="fas fa-file-excel" aria-hidden="true"></i></a>
            @endunless
        </form>
        @endif
        @if($activeTab !== 'non-digipos')<p class="outlet-metrics-note">Periode laporan: <strong>{{ $salesCutoffDate }}</strong> · Setiap sumber memakai tanggal update terakhir yang tersedia sampai periode terpilih · —: belum tersedia.</p>@endif
        @if($activeTab !== 'non-digipos')
        <section id="outlet-sales-summary" class="outlet-insight" data-summary-owner="{{ auth()->id() }}" data-summary-url="{{ route('surya.outlet-detail.sales-summary') }}" data-summary-download-url="{{ route('surya.outlet-detail.sales-summary.download') }}">
            @php $summaryMode = request('mode') === 'transactions' ? 'transactions' : 'active'; @endphp
            <header class="outlet-insight-heading"><div><h2>Ringkasan RS Fundamental</h2><p>Rekap per TAP dan kecamatan berdasarkan periode bulan yang dipilih.</p></div><div class="outlet-insight-actions"><div class="insight-mode-switch" role="tablist" aria-label="Mode ringkasan"><a class="{{ $summaryMode === 'active' ? 'active' : '' }}" role="tab" aria-selected="{{ $summaryMode === 'active' ? 'true' : 'false' }}" href="{{ route('surya.outlet-detail', array_merge(request()->query(), ['mode'=>'active'])) }}">Outlet Aktif</a><a class="{{ $summaryMode === 'transactions' ? 'active' : '' }}" role="tab" aria-selected="{{ $summaryMode === 'transactions' ? 'true' : 'false' }}" href="{{ route('surya.outlet-detail', array_merge(request()->query(), ['mode'=>'transactions'])) }}">Transaksi</a></div><a class="insight-download" data-summary-download href="{{ route('surya.outlet-detail.sales-summary.download', request()->query()) }}" aria-label="Download Excel" title="Download Excel"><i class="fas fa-file-excel" aria-hidden="true"></i></a></div></header>
            <p data-summary-status role="status" aria-live="polite">Memuat ringkasan {{ $summaryMode === 'transactions' ? 'transaksi' : 'outlet aktif' }}…</p><div data-summary-content></div>
        </section>
        @endif
        <link rel="stylesheet" href="{{ asset('css/surya-outlet-insight.css') }}?v={{ filemtime(public_path('css/surya-outlet-insight.css')) }}">
        <script src="{{ asset('js/surya-outlet-insight.js') }}?v={{ filemtime(public_path('js/surya-outlet-insight.js')) }}" defer></script>
        @php
            $groups = ['st_sa' => ['label' => 'ST SA', 'class' => 'sales'], 'st_pv' => ['label' => 'ST PV', 'class' => 'sales'], 'cvm' => ['label' => 'CVM', 'class' => 'upload'], 'super_seru' => ['label' => 'Super Seru', 'class' => 'upload'], 'comsak' => ['label' => 'Comsak', 'class' => 'upload'], 'hot_promo' => ['label' => 'Hot Promo', 'class' => 'upload'], 'insak' => ['label' => 'Insak', 'class' => 'upload'], 'renewal_byu' => ['label' => 'RENEWAL BYU', 'class' => 'upload'], 'biometrik' => ['label' => 'Biometrik', 'class' => 'upload']];
            if ($nonPjp) unset($groups['st_sa'], $groups['st_pv']);
            $consignmentColumns = $nonPjp ? [] : \App\Services\OutletConsignmentQuantities::COLUMNS;
            $periods = ['fm1' => 'FM1', 'm1' => 'M1', 'mtd' => 'MTD', 'gap' => 'Gap MoM', 'mom_pct' => '%MoM'];
            $paginator = $activeTab !== 'non-digipos' ? $outlets : $nonDigiposOutlets;
            $pageStart = max(1, $paginator->currentPage() - 2); $pageEnd = min($paginator->lastPage(), $paginator->currentPage() + 2);
        @endphp
        @if($activeTab !== 'non-digipos')
        <div class="outlet-mobile-list" aria-label="Ringkasan outlet mobile">
        @forelse($outlets as $outlet)
            <article class="outlet-mobile-card"><div class="outlet-mobile-card-head"><div><strong>{{ $outlet->nama_outlet ?: 'Outlet tanpa nama' }}</strong><span>{{ $outlet->id_outlet }} · {{ $outlet->kecamatan ?: 'Kecamatan belum tersedia' }}</span></div>@if($canEditOutlet)<button class="outlet-profile-link" type="button" data-outlet-id="{{ $outlet->id_outlet }}">Edit</button>@endif</div><dl class="outlet-mobile-facts"><div><dt>TAP / SF</dt><dd>{{ $outlet->tap ?: '–' }} / {{ $outlet->sf ?: '–' }}</dd></div><div><dt>PJP</dt><dd>{{ $outlet->pjp ?: '–' }}</dd></div>@if($nonPjp)<div><dt>CVM FM-1</dt><dd>{{ number_format($outlet->cvm_fm1 ?? 0) }}</dd></div><div><dt>CVM MTD</dt><dd>{{ number_format($outlet->cvm_mtd ?? 0) }}</dd></div>@else<div><dt>ST SA MTD</dt><dd>{{ $outlet->st_sa_mtd === null ? '–' : number_format($outlet->st_sa_mtd,0) }}</dd></div><div><dt>ST PV MTD</dt><dd>{{ $outlet->st_pv_mtd === null ? '–' : number_format($outlet->st_pv_mtd,0) }}</dd></div><div><dt>Gap SA / PV</dt><dd>{{ $outlet->st_sa_gap === null ? '–' : number_format($outlet->st_sa_gap,0) }} / {{ $outlet->st_pv_gap === null ? '–' : number_format($outlet->st_pv_gap,0) }}</dd></div>@endif</dl></article>
        @empty <div class="table-empty">{{ $nonPjp ? 'Outlet Non-PJP dengan CVM FM-1 > 0 tidak ditemukan.' : 'Outlet PJP tidak ditemukan.' }}</div> @endforelse
        </div>
        <div class="card"><div class="table-wrap"><table class="detail-table outlet-table-v2" style="width:{{ 34 + 130 + 230 + (5 * 160) + (count($groups) * 5 * 100) + (count($consignmentColumns) * 116) }}px">
        <colgroup><col style="width:34px"><col style="width:130px"><col style="width:230px"><col span="5" style="width:160px"><col span="{{ count($groups) * 5 }}" style="width:100px">@if($consignmentColumns)<col span="{{ count($consignmentColumns) }}" style="width:116px">@endif</colgroup>
        <thead><tr><th class="freeze-number" rowspan="2">No</th><th class="freeze-id" rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'id_outlet','label'=>'ID Outlet'])</th><th class="freeze-name" rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'nama_outlet','label'=>'Nama Outlet'])</th><th rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'kecamatan','label'=>'Kecamatan'])</th><th rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'sf','label'=>'SF'])</th><th rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'tap','label'=>'TAP'])</th><th rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'pjp','label'=>'Hari PJP'])</th><th rowspan="2">@include('surya.partials.outlet-column-heading',['column'=>'kategori_outlet','label'=>'Kategori Outlet'])</th>@foreach($groups as $group)<th class="group" colspan="5">{{ $group['label'] }}</th>@endforeach
        @if($consignmentColumns)<th class="group" colspan="{{ count($consignmentColumns) }}" title="Posisi titip jual terkini">Titip Jual</th>@endif</tr><tr>@foreach($groups as $key=>$group)@foreach($periods as $period=>$label)<th>@include('surya.partials.outlet-column-heading',['column'=>$key.'_'.$period,'label'=>$label,'filterLabel'=>$group['label'].' '.$label])</th>@endforeach @endforeach
        @foreach($consignmentColumns as $column => $label)
            <th>@include('surya.partials.outlet-column-heading', ['column' => $column, 'label' => $label, 'filterLabel' => 'Titip Jual '.$label])</th>
        @endforeach
        </tr></thead><tbody>
        @forelse($outlets as $outlet)
        <tr>
            <td class="freeze-number">{{ $outlets->firstItem() + $loop->index }}</td>
            <td class="freeze-id">@if($canEditOutlet)<button class="outlet-profile-link" type="button" data-outlet-id="{{ $outlet->id_outlet }}">{{ $outlet->id_outlet }}</button>@else{{ $outlet->id_outlet }}@endif</td>
            <td class="freeze-name">{{ $outlet->nama_outlet ?: '–' }}</td>
            <td>{{ $outlet->kecamatan ?: '–' }}</td><td>{{ $outlet->sf ?: '–' }}</td><td>{{ $outlet->tap ?: '–' }}</td><td>{{ $outlet->pjp ?: '–' }}</td><td>{{ $outlet->kategori_outlet ?? 'Reguler' }}</td>
            @foreach($groups as $key => $group)@foreach($periods as $period => $label)@php $value=$outlet->{$key.'_'.$period};$isPercent=$period==='mom_pct'; @endphp<td class="metric {{ $loop->first ? 'group-start' : '' }} {{ $group['class'] }} {{ $isPercent && $value !== null ? ($value >= 0 ? 'positive' : 'negative') : '' }} {{ $value === null ? 'blank' : '' }}">{{ $value === null ? '–' : ($isPercent ? ($value > 0 ? '+' : '').number_format($value,1).'%' : number_format($value,0)) }}</td>@endforeach @endforeach
            @foreach($consignmentColumns as $column => $label)
                <td class="metric {{ $loop->first ? 'group-start' : '' }} {{ str_ends_with($column, '_all') ? 'sales' : '' }}">{{ number_format($outlet->{$column} ?? 0) }}</td>
            @endforeach
        </tr>
        @empty<tr><td class="table-empty" colspan="{{ 8 + count($groups) * 5 + count($consignmentColumns) }}">{{ $nonPjp ? 'Outlet Non-PJP dengan CVM FM-1 > 0 tidak ditemukan.' : 'Outlet PJP tidak ditemukan.' }}</td></tr>@endforelse
        </tbody></table></div>
        @else
        <div class="card"><div class="table-wrap"><table class="non-digipos-table"><thead><tr>@foreach(\App\Services\NonDigiposOutletColumns::LABELS as $column => $label)<th scope="col">@include('surya.partials.outlet-column-heading', compact('column', 'label'))</th>@endforeach</tr></thead><tbody>@forelse($nonDigiposOutlets as $outlet)<tr><td><strong>{{ $outlet->outlet_name ?: '–' }}</strong></td><td>{{ $outlet->owner_name ?: '–' }}</td><td>{{ $outlet->phone_number ?: '–' }}</td><td class="product-summary">{{ $outlet->outlet_address ?: '–' }}</td><td><strong>{{ $outlet->sales_force }}</strong></td><td>{{ $outlet->idtap ?: '–' }}</td><td class="number sales">{{ number_format($outlet->total_sa) }}</td><td class="number sales">{{ number_format($outlet->total_pv) }}</td></tr>@empty<tr><td class="table-empty" colspan="8">Outlet non-Digipos tidak ditemukan.</td></tr>@endforelse</tbody></table></div>
        @endif
        <div class="table-footer"><form class="page-size" method="get"><span>Tampilkan</span><select name="per_page" onchange="this.form.submit()">@foreach([10,25,50,100] as $size)<option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>@endforeach</select><input type="hidden" name="tab" value="{{ $activeTab }}"><input type="hidden" name="q" value="{{ $search }}"><input type="hidden" name="tap" value="{{ $selectedTap }}"><input type="hidden" name="sales_cutoff" value="{{ $salesCutoffValue }}"></form><div class="table-info">Menampilkan {{ $paginator->firstItem() ?? 0 }}–{{ $paginator->lastItem() ?? 0 }} dari {{ number_format($paginator->total()) }} outlet</div>@if($paginator->lastPage()>1)<nav class="pagination"><a class="page-link {{ $paginator->onFirstPage()?'disabled':'' }}" href="{{ $paginator->previousPageUrl()?:'#' }}">‹</a>@if($pageStart>1)<a class="page-link" href="{{ $paginator->url(1) }}">1</a>@if($pageStart>2)<span class="page-gap">…</span>@endif @endif @for($page=$pageStart;$page<=$pageEnd;$page++)<a class="page-link {{ $page===$paginator->currentPage()?'active':'' }}" href="{{ $paginator->url($page) }}">{{ $page }}</a>@endfor @if($pageEnd<$paginator->lastPage())@if($pageEnd<$paginator->lastPage()-1)<span class="page-gap">…</span>@endif<a class="page-link" href="{{ $paginator->url($paginator->lastPage()) }}">{{ $paginator->lastPage() }}</a>@endif<a class="page-link {{ $paginator->hasMorePages()?'':'disabled' }}" href="{{ $paginator->nextPageUrl()?:'#' }}">›</a></nav>@endif</div></div>
    </main>
</div></div>
@if($canEditOutlet)<div class="modal-backdrop" id="profile-modal" aria-hidden="true"><div class="profile-modal"><div class="modal-head"><div><h3>Profil Outlet</h3><p id="profile-subtitle">Memuat data outlet...</p></div><button class="modal-close" type="button" data-profile-close><i class="fas fa-xmark"></i></button></div><div class="profile-summary"><div><small>ID Outlet</small><strong id="profile-id">–</strong></div><div><small>TAP</small><strong id="profile-tap">–</strong></div><div><small>Nama Outlet</small><strong id="profile-name">–</strong></div><div><small>Kecamatan</small><strong id="profile-kecamatan">–</strong></div></div><form id="profile-form"><div class="form-grid"><div class="field"><label for="profile-sf">Sales Force</label><select class="input" id="profile-sf" required></select></div><div class="field"><label for="profile-pjp">Hari PJP</label><select class="input" id="profile-pjp" required></select></div></div><div class="modal-message" id="profile-message"></div><div class="modal-actions"><button class="btn btn-secondary" type="button" data-profile-close>Batal</button><button class="btn" id="profile-save" type="submit">Simpan Perubahan</button></div></form></div></div>@endif
<div id="tf-column-menu" class="tf-column-menu" role="dialog" aria-labelledby="tf-column-title" hidden data-outlet-search="{{ $search }}" data-values-url="{{ route('surya.outlet-detail.filter-values') }}" data-selection="{{ json_encode(request('columns',new \stdClass())) }}" data-excluded="{{ json_encode(request('exclude',new \stdClass())) }}">
<div class="tf-column-menu-body"><div class="tf-column-menu-heading"><strong id="tf-column-title">Filter kolom</strong><button type="button" data-filter-close aria-label="Tutup filter">×</button></div>
<div class="tf-sort-menu"><button type="button" data-sort-direction="asc"><i class="fas fa-arrow-up"></i> Smallest to Largest</button><button type="button" data-sort-direction="desc"><i class="fas fa-arrow-down"></i> Largest to Smallest</button><button type="button" data-sort-clear>Urutan nama outlet</button></div>
<input class="input" type="search" data-filter-search placeholder="Cari nilai…" aria-label="Cari nilai filter">
<div class="tf-column-menu-tools"><button type="button" data-filter-all>Pilih semua</button><button type="button" data-filter-none>Kosongkan pilihan</button></div>
<div data-filter-values class="tf-column-values"></div><p data-filter-message role="status" aria-live="polite"></p><button type="button" data-filter-more hidden>Muat lainnya</button>
</div><div class="tf-column-menu-actions"><button type="button" class="btn btn-secondary" data-filter-reset>Hapus filter</button><button type="button" class="btn" data-filter-apply>Terapkan</button></div></div>
<script src="{{ asset('js/surya-outlet-columns.js') }}?v={{ filemtime(public_path('js/surya-outlet-columns.js')) }}" defer></script>
<script src="{{ asset('js/surya-taskforce-columns.js') }}?v={{ filemtime(public_path('js/surya-taskforce-columns.js')) }}" defer></script>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
const canEditOutlet=@json($canEditOutlet);if(canEditOutlet){const modal=document.getElementById('profile-modal'),form=document.getElementById('profile-form'),message=document.getElementById('profile-message'),save=document.getElementById('profile-save'),profileUrl=@json(route('surya.outlet-detail.profile',['idOutlet'=>'__ID__'])),updateUrl=@json(route('surya.outlet-detail.profile.update',['idOutlet'=>'__ID__'])),outletContent=document.querySelector('.surya-content');let activeId='';const closeModal=()=>{modal.classList.remove('open');modal.setAttribute('aria-hidden','true')};document.querySelectorAll('[data-profile-close]').forEach(button=>button.onclick=closeModal);modal.addEventListener('click',event=>{if(event.target===modal)closeModal()});outletContent?.addEventListener('click',async event=>{const button=event.target.closest('button.outlet-profile-link[data-outlet-id]');if(!button)return;const id=button.dataset.outletId;activeId=id;save.disabled=true;message.textContent='';modal.classList.add('open');modal.setAttribute('aria-hidden','false');document.getElementById('profile-subtitle').textContent='Memuat data outlet...';try{const response=await fetch(profileUrl.replace('__ID__',encodeURIComponent(id)),{headers:{Accept:'application/json'}});if(!response.ok)throw new Error('Profil outlet gagal dimuat.');const data=await response.json(),outlet=data.outlet;if(activeId!==id)return;document.getElementById('profile-id').textContent=outlet.id_outlet;document.getElementById('profile-tap').textContent=outlet.tap||'–';document.getElementById('profile-name').textContent=outlet.nama_outlet||'–';document.getElementById('profile-kecamatan').textContent=outlet.kecamatan||'–';document.getElementById('profile-subtitle').textContent='Ubah mapping Sales Force dan hari PJP.';const sf=document.getElementById('profile-sf');sf.innerHTML='<option value="UNMAPPING">UNMAPPING</option>';data.sales.forEach(item=>sf.add(new Option(`${item.namasf} (${item.idsf})`,item.namasf)));sf.value=outlet.sf||'UNMAPPING';const pjp=document.getElementById('profile-pjp');pjp.innerHTML='';data.days.forEach(day=>pjp.add(new Option(day,day)));pjp.value=outlet.pjp||'UNMAPPING';save.disabled=false}catch(error){if(activeId===id)message.textContent=error.message}});form.addEventListener('submit',async event=>{event.preventDefault();if(save.disabled)return;message.textContent='';save.disabled=true;try{const response=await fetch(updateUrl.replace('__ID__',encodeURIComponent(activeId)),{method:'PUT',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':@json(csrf_token())},body:JSON.stringify({sf:document.getElementById('profile-sf').value,pjp:document.getElementById('profile-pjp').value})});const data=await response.json();if(!response.ok)throw new Error(Object.values(data.errors||{}).flat()[0]||data.message||'Perubahan gagal disimpan.');window.location.reload()}catch(error){message.textContent=error.message;save.disabled=false}})}
</script>
<script>
(() => {
    const scrollKey = 'surya-rs-fundamental-scroll';
    const saveScroll = () => {
        sessionStorage.setItem(scrollKey, JSON.stringify({ x: window.scrollX, y: window.scrollY }));
    };
    const restoreScroll = () => {
        try {
            const state = JSON.parse(sessionStorage.getItem(scrollKey) || 'null');
            if (!state) return;
            sessionStorage.removeItem(scrollKey);
            requestAnimationFrame(() => requestAnimationFrame(() => window.scrollTo({ left: state.x || 0, top: state.y || 0, behavior: 'instant' })));
        } catch (_) { sessionStorage.removeItem(scrollKey); }
    };
    if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
    window.addEventListener('pageshow', restoreScroll, { once: true });
    document.addEventListener('click', (event) => {
        const link = event.target.closest('.outlet-filter-form a, .pagination a, .page-size a');
        if (link && !event.defaultPrevented && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) saveScroll();
    }, true);
    document.addEventListener('submit', (event) => {
        if (event.target.matches('.outlet-filter-form, .page-size')) saveScroll();
    }, true);
    const content = document.querySelector('.surya-content');
    if (!content) return;
    let tabRequest;
    const loadOutletTab = async (link) => {
        if (link.dataset.loading === 'true') return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        tabRequest?.abort();
        const controller = new AbortController();
        tabRequest = controller;
        link.dataset.loading = 'true';
        content.setAttribute('aria-busy', 'true');
        const previousScroll = window.scrollY;
        try {
            const response = await fetch(url, { signal: controller.signal, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' } });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const html = await response.text();
            const nextDocument = new DOMParser().parseFromString(html, 'text/html');
            const next = nextDocument.querySelector('.surya-content');
            if (!next) throw new Error('Konten Detail Outlet tidak ditemukan.');
            if (controller.signal.aborted) return;
            const nextMenu = nextDocument.getElementById('tf-column-menu');
            const previousTabs = content.querySelector('.outlet-tabs');
            const nextTabs = next.querySelector('.outlet-tabs');
            if (previousTabs?.dataset.tabIndicatorReady && nextTabs) {
                for (const dimension of ['left', 'top', 'width', 'height']) {
                    const property = '--surya-tab-' + dimension;
                    nextTabs.style.setProperty(property, previousTabs.style.getPropertyValue(property));
                }
                nextTabs.dataset.tabIndicatorReady = 'true';
            }
            document.getElementById('tf-column-menu')?.remove();
            content.replaceChildren(...next.childNodes);
            if (nextMenu) document.body.append(nextMenu);
            history.pushState({ outletTab: url.searchParams.get('tab') }, '', url);
            window.scrollTo({ top: previousScroll, behavior: 'instant' });
            // Resolve the old indicator geometry before the shared shell moves it.
            nextTabs?.getBoundingClientRect();
            window.dispatchEvent(new Event('surya:outlet-tab-loaded'));
        } catch (error) {
            if (controller.signal.aborted) return;
            console.error('Gagal memuat tab Detail Outlet', error);
            window.location.assign(url);
        } finally {
            delete link.dataset.loading;
            if (tabRequest === controller) content.removeAttribute('aria-busy');
        }
    };
    document.addEventListener('click', (event) => {
        const link = event.target.closest('.outlet-tabs .outlet-tab, .insight-mode-switch a');
        if (!link || event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loadOutletTab(link);
    });
    window.addEventListener('popstate', () => window.location.reload());
})();
</script></body></html>
