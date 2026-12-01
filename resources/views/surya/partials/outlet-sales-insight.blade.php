{{-- Outlet aktif per wilayah. Rate memakai jumlah outlet terjadwal PJP sebagai penyebut. --}}
<div class="outlet-insight-meta">
    <strong>{{ $insight['mode'] === 'transactions' ? 'Transaksi' : 'Outlet Aktif' }}</strong>
    <span>Semua metrik: FM-1 bulan penuh · M-1 dan MTD mengikuti cutoff {{ $insight['cutoff']->format('d M Y') }}</span>
    @if($insight['nonPjp'] ?? false)<span>Non-PJP · CVM FM-1 &gt; 0 · Rate terhadap jumlah outlet dalam daftar.</span>@endif
    @if($insight['mode'] === 'active')<span>Ambang aktif: @unless($insight['nonPjp'] ?? false)PV 40 · SA 5 · @endunless CVM 11 · Sub-CVM 5 · Biometrik 1</span>@else<span>Nilai = total transaksi pada periode.</span>@endif
    @foreach($insight['updates'] as $label => $date)<span>{{ $label }} update: {{ $date ? \Carbon\Carbon::parse($date)->translatedFormat('d M Y') : '—' }}</span>@endforeach
    <span>{{ number_format($insight['outletCount']) }} outlet sesuai filter</span>
    @if(!empty($insight['consignmentColumns']))<span>Titip Jual terkini · {{ $insight['mode'] === 'transactions' ? 'Qty serial' : 'Jumlah outlet dengan saldo' }}</span>@endif
</div>
@foreach(array_filter(['tap'=>'Summary per TAP','sf'=>($insight['nonPjp'] ?? false) ? null : 'Ringkasan Sales Force','district'=>'Summary per Kecamatan']) as $type=>$title)
    @php
        $rows = match ($type) {
            'tap' => array_merge($insight['tapRows'], $insight['clusters']),
            'sf' => $insight['sfRows'],
            default => $insight['districtRows'],
        };
        $partitions = collect($rows)->groupBy('partition');
        $partitions->push([$insight['grand'] + ['grand' => true]]);
        $areaLabel = match ($type) {'tap' => 'TAP', 'sf' => 'Sales Force', default => 'Kecamatan'};
    @endphp
    <details class="outlet-insight-panel" data-summary-section="{{ $type }}">
        <summary>{{ $title }}<span>{{ $type === 'tap' ? count($insight['tapRows']) : count($rows) }} {{ $type === 'sf' ? 'baris SF' : 'wilayah' }}</span></summary>
        <div class="outlet-insight-scroll {{ $type === 'district' ? 'district' : '' }}" tabindex="0" aria-label="{{ $title }}">
            <table>
                <thead>
                    <tr>
                        <th class="insight-area" rowspan="2"><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="area">{{ $areaLabel }} <span aria-hidden="true">↕</span></button></th>
                        <th class="insight-pjp" rowspan="2"><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="pjp">{{ ($insight['nonPjp'] ?? false) ? 'Outlet' : 'PJP' }} <span aria-hidden="true">↕</span></button></th>
                        @foreach($insight['groups'] as $group)<th colspan="6" class="insight-block">{{ $group['label'] }}</th>@endforeach
                        @if(!empty($insight['consignmentColumns']))<th colspan="{{ count($insight['consignmentColumns']) }}" class="insight-block" scope="colgroup">Titip Jual</th>@endif
                    </tr>
                    <tr>@foreach($insight['groups'] as $metric=>$_)<th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_fm1">FM-1 <span aria-hidden="true">↕</span></button></th><th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_m1">M-1 <span aria-hidden="true">↕</span></button></th><th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_mtd">MTD <span aria-hidden="true">↕</span></button></th><th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_mom">MoM <span aria-hidden="true">↕</span></button></th><th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_mom_pct">%MoM <span aria-hidden="true">↕</span></button></th><th><button type="button" class="insight-sort" style="all:unset!important;display:inline-flex!important;align-items:center;gap:5px;margin:0!important;padding:0!important;border:0!important;background:transparent!important;box-shadow:none!important;color:inherit!important;font:inherit!important;cursor:pointer" data-sort-key="{{ $metric }}_rate">Rate <span aria-hidden="true">↕</span></button></th>@endforeach
                        @foreach($insight['consignmentColumns'] ?? [] as $column => $label)
                            <th scope="col"><button type="button" class="insight-sort" data-sort-key="{{ $column }}">{{ $label }} <span aria-hidden="true">↕</span></button></th>
                        @endforeach
                    </tr>
                </thead>
                @foreach($partitions as $partition => $partitionRows)
                <tbody>
                    @if($partition)
                        <tr class="insight-divider"><th class="insight-area" scope="rowgroup">{{ $type === 'sf' ? 'TAP · ' : 'Cluster · ' }}{{ $partition }}</th><td colspan="{{ 1 + 6 * count($insight['groups']) + count($insight['consignmentColumns'] ?? []) }}"></td></tr>
                    @endif
                    @foreach($partitionRows as $row)
                        @php $rowClass = !empty($row['grand']) ? 'insight-grand' : (!empty($row['cluster']) ? 'insight-cluster' : ''); @endphp
                        <tr class="{{ $rowClass }}">
                            <th class="insight-area" data-sort-value="{{ $row['area'] }}">@if(!empty($row['cluster']))<small>CLUSTER</small>{{ strtoupper($row['area']) }}@else{{ $row['area'] }}@endif</th>
                            <td class="insight-pjp" data-sort-value="{{ $row['pjp'] }}">{{ number_format($row['pjp']) }}</td>
                            @foreach($insight['groups'] as $metric=>$group)
                                @php
                                    $fm1 = $row['values'][$metric]['fm1'];
                                    $m1 = $row['values'][$metric]['m1'];
                                    $mtd = $row['values'][$metric]['mtd'];
                                    $mom = $mtd - $m1;
                                    $momPct = $m1 > 0 ? (($mtd / $m1) - 1) * 100 : null;
                                    $rate = $row['pjp'] > 0 ? ($mtd / $row['pjp']) * 100 : null;
                                @endphp
                                <td data-sort-value="{{ $fm1 }}">{{ number_format($fm1) }}</td><td data-sort-value="{{ $m1 }}">{{ number_format($m1) }}</td><td data-sort-value="{{ $mtd }}">{{ number_format($mtd) }}</td>
                                <td class="{{ $mom > 0 ? 'positive' : ($mom < 0 ? 'negative' : '') }}" data-sort-value="{{ $mom }}">{{ $mom > 0 ? '+' : '' }}{{ number_format($mom) }}</td>
                                <td class="{{ $momPct !== null ? ($momPct > 0 ? 'positive' : ($momPct < 0 ? 'negative' : '')) : '' }}" data-sort-value="{{ $momPct ?? '' }}">{{ $momPct === null ? '–' : (($momPct > 0 ? '+' : '').number_format($momPct, 1).'%') }}</td>
                                <td data-sort-value="{{ $rate ?? '' }}">{{ $rate === null ? '–' : number_format($rate, 1).'%' }}</td>
                            @endforeach
                            @foreach($insight['consignmentColumns'] ?? [] as $column => $label)
                                @php($value = $row['consignment'][$column] ?? 0)
                                <td data-sort-value="{{ $value }}">{{ number_format($value) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @endforeach
            </table>
        </div>
    </details>
@endforeach
