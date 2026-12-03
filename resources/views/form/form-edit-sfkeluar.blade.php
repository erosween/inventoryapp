{{--
    Edit transaksi SF Keluar yang sudah tersimpan. Perhitungan ulang saldo ada di SfkeluarController.
--}}@extends('layout.layout')

@section('content')
    <div class="main-panel form-premium-page">
        <div class="content">
            <div class="page-inner">

                {{-- Page Header --}}
                <div class="page-header">
                    <h4 class="page-title">Edit Stok Keluar SF</h4>
                </div>

                <div class="row">
                    <div class="col-xl-7 col-lg-8 col-md-11">

                        <div class="card shadow-sm">
                            <div class="card-header">
                                <strong>Form Edit</strong>
                                <div class="text-muted small">
                                    Perubahan data stok keluar Sales Force #{{ $edit->idkeluar }}
                                </div>
                            </div>

                            <form action="{{ url('sf-keluar/update/' . $edit->idkeluar) }}" method="POST" id="mainForm">
                                @csrf

                                <div class="card-body">
                                    <div class="row">

                                        {{-- Tanggal --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Tanggal</label>
                                                <input type="date" id="date" name="tgl" class="form-control"
                                                    value="{{ old('tgl', date('Y-m-d', strtotime($edit->tgl))) }}"
                                                    max="{{ now('Asia/Jakarta')->addDays(2)->toDateString() }}" required>
                                            </div>
                                        </div>

                                        {{-- TAP --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>TAP</label>
                                                <select name="idtap" id="kategoritap" class="form-control select2"
                                                    required>
                                                    <option></option>
                                                    @foreach ($data as $row)
                                                        <option value="{{ $row->idtap }}"
                                                            {{ $edit->idtap == $row->idtap ? 'selected' : '' }}>
                                                            {{ $row->idtap }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>

                                        {{-- SF --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Sales Force</label>
                                                <select name="idsf" id="idsf" class="form-control select2" required>
                                                    <option value="{{ $edit->idsf }}" selected>
                                                        {{ $selectedSf->namasf ?? $edit->idsf }}
                                                    </option>
                                                </select>
                                            </div>
                                        </div>

                                        {{-- ID Outlet --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>ID Outlet <span class="text-danger">*</span></label>
                                                <select name="id_outlet" id="id_outlet" class="form-control" required>
                                                    @if($edit->id_outlet)
                                                        <option value="{{ $edit->id_outlet }}" selected>{{ $edit->id_outlet }}</option>
                                                    @endif
                                                </select>
                                            </div>
                                        </div>

                                        {{-- Denom --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Denom</label>
                                                <select name="iddenom" id="iddenom" class="form-control select2" required>
                                                    <option></option>
                                                    @foreach ($denom as $row)
                                                        <option value="{{ $row->iddenom }}"
                                                            {{ $edit->iddenom == $row->iddenom ? 'selected' : '' }}>
                                                            {{ $row->denom }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>

                                        {{-- Quantity --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Quantity</label>
                                                <input type="number" name="qty" id="qty" class="form-control"
                                                    value="{{ old('qty', $edit->qty) }}" min="1" required>
                                                @error('qty')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                                            </div>
                                        </div>

                                        @php
                                            $legacySerialParts = explode('-', (string) ($edit->tambahanket ?? ''), 2);
                                            $legacySerialInNote = empty($edit->sn_awal) && empty($edit->sn_akhir) && count($legacySerialParts) === 2;
                                            $serialStartValue = $edit->sn_awal ?? (count($legacySerialParts) === 2 ? trim($legacySerialParts[0]) : '');
                                            $serialEndValue = $edit->sn_akhir ?? (count($legacySerialParts) === 2 ? trim($legacySerialParts[1]) : '');
                                        @endphp
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>SN Awal</label>
                                                <input type="text" name="sn_awal" class="form-control" value="{{ old('sn_awal', $serialStartValue) }}" maxlength="24">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>SN Akhir</label>
                                                <input type="text" name="sn_akhir" class="form-control" value="{{ old('sn_akhir', $serialEndValue) }}" maxlength="24">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Catatan</label>
                                                <input type="text" name="tambahanket" id="tambahanket"
                                                    value="{{ old('tambahanket', $legacySerialInNote ? '' : $edit->tambahanket) }}" class="form-control"
                                                    placeholder="Catatan (opsional)">
                                            </div>
                                        </div>

                                        {{-- Stok --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Stok Tersedia (Termasuk Qty Ini)</label>
                                                <input type="text" id="stok_info" class="form-control mb-1" readonly>
                                                <div class="text-danger small d-none" id="stok_warning"
                                                    style="font-weight: 600;">
                                                    <i class="fas fa-exclamation-triangle mr-1"></i> Quantity melebihi stok
                                                    tersedia
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>


                                {{-- FOOTER --}}
                                <div class="card-footer d-flex justify-content-end gap-2">
                                    <a href="{{ url('sf-keluar') }}" class="btn btn-light">Batal</a>
                                    <button type="submit" id="submitBtn" class="btn btn-primary">
                                        Simpan Perubahan
                                    </button>
                                </div>
                            </form>
                        </div>

                    </div>
                </div>

            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {

            let currentStock = 0;
            let sfStockData = {};
            const originalIdSf = "{{ $edit->idsf }}";
            const originalIdDenom = "{{ $edit->iddenom }}";
            const originalQty = parseInt("{{ $edit->qty }}") || 0;
            const originalIdOutlet = @json($edit->id_outlet ?? '');

            /* ================= SELECT2 ================= */
            $('.select2').each(function() {
                $(this).select2({
                    placeholder: 'Pilih / Cari…',
                    allowClear: true,
                    width: '100%',
                    dropdownParent: $(this).closest('.card-body')
                });
            });

            $('#id_outlet').select2({
                placeholder: 'Pilih / Cari outlet',
                allowClear: true,
                width: '100%',
                dropdownParent: $('#id_outlet').closest('.card-body'),
                ajax: {
                    url: '{{ route('ajax.get-outlets-keluar') }}',
                    type: 'POST',
                    delay: 250,
                    data: params => ({
                        idtap: $('#kategoritap').val(),
                        q: params.term || '',
                        _token: '{{ csrf_token() }}'
                    }),
                    processResults: data => ({
                        results: data.map(item => ({
                            id: item.id_outlet,
                            text: `${item.nama_outlet || item.id_outlet} (${item.id_outlet})`
                        }))
                    }),
                    cache: true
                }
            });

            let syncingDsOutlet = false;
            function syncDirectSalesOutletSelection() {
                const $sf = $('#idsf');
                const $outlet = $('#id_outlet');
                const idsf = String($sf.val() || '');
                const sfName = String($sf.find('option:selected').text() || '').trim();
                const hadSpecialOption = $outlet.find('option[data-special-salesforce-outlet="true"]').length > 0;

                $outlet.find('option[data-special-salesforce-outlet="true"]').remove();

                if (!idsf || !/^(?:DS|CS)\s*-/i.test(sfName)) {
                    if (hadSpecialOption) {
                        syncingDsOutlet = true;
                        $outlet.val('').trigger('change');
                        syncingDsOutlet = false;
                    }
                    return;
                }

                const option = new Option(`${idsf} · ${sfName}`, idsf, true, true);
                option.dataset.specialSalesforceOutlet = 'true';
                $outlet.append(option);
                syncingDsOutlet = true;
                $outlet.val(idsf).trigger('change');
                syncingDsOutlet = false;
            }

            $('#id_outlet').on('change', function() {
                const idsf = String($('#idsf').val() || '');
                const sfName = String($('#idsf option:selected').text() || '').trim();
                if (!syncingDsOutlet && idsf && /^(?:DS|CS)\s*-/i.test(sfName) && String($(this).val() || '') !== idsf) {
                    syncDirectSalesOutletSelection();
                }
            });

            /* ================= INITIAL LOAD SF LIST ================= */
            const initialTap = $('#kategoritap').val();
            if (initialTap) {
                $.post('{{ route('ajax.get-sf-keluar') }}', {
                    idtap: initialTap,
                    _token: '{{ csrf_token() }}'
                }).done(res => {
                    let options = '<option value=""></option>';
                    res.forEach(item => {
                        options += `<option value="${item.idsf}">${item.namasf}</option>`;
                    });
                    $('#idsf').html(options).val(originalIdSf).trigger('change');
                });
            }

            /* ================= TAP → SF ================= */
            $('#kategoritap').on('change', function() {
                const idtap = $(this).val();
                const $sf = $('#idsf');

                $('#id_outlet').val(null).trigger('change');

                $sf.prop('disabled', true).empty().trigger('change');

                if (!idtap) return;

                $.post('{{ route('ajax.get-sf-keluar') }}', {
                        idtap: idtap,
                        _token: '{{ csrf_token() }}'
                    })
                    .done(res => {
                        let options = '<option value=""></option>';
                        res.forEach(item => {
                            options += `<option value="${item.idsf}">${item.namasf}</option>`;
                        });
                        $sf.html(options)
                            .prop('disabled', false)
                            .trigger('change');
                    });
            });

            /* ================= RESET SAAT SF GANTI ================= */
            $('#idsf').on('change', function() {
                const idsf = $(this).val();

                syncDirectSalesOutletSelection();

                sfStockData = {}; // Clear cache

                if (!idsf) return;

                $.post('{{ route('ajax.get-all-stock') }}', {
                        idsf: idsf,
                        _token: '{{ csrf_token() }}'
                    })
                    .done(res => {
                        sfStockData = res;
                        $('#iddenom').trigger('change');
                    });
            });

            /* ================= DENOM → LOAD STOK ================= */
            $('#iddenom').on('change', function() {
                const iddenom = $(this).val();
                const idsf = $('#idsf').val();

                if (!iddenom) {
                    currentStock = 0;
                    return;
                }

                let dbStock = parseInt(sfStockData[iddenom]) || 0;
                
                if (iddenom === originalIdDenom && idsf === originalIdSf) {
                    currentStock = dbStock + originalQty;
                } else {
                    currentStock = dbStock;
                }

                if (currentStock <= 0) {
                    $('#stok_info').val('Stok habis');
                } else {
                    $('#stok_info').val(currentStock + ' pcs');
                }
                
                validateQty();
            });

            /* ================= VALIDASI QTY ================= */
            $('#qty').on('input', validateQty);

            function validateQty() {
                const qty = parseInt($('#qty').val()) || 0;

                if (qty > currentStock) {
                    $('#qty').addClass('is-invalid');
                    $('#stok_warning').removeClass('d-none');
                    $('#submitBtn').prop('disabled', true);
                } else {
                    $('#qty').removeClass('is-invalid');
                    $('#stok_warning').addClass('d-none');
                    $('#submitBtn').prop('disabled', false);
                }
            }

            /* ================= ANTI DOUBLE SUBMIT ================= */
            let submitting = false;
            $('#mainForm').on('submit', function() {
                if (submitting) return false;
                submitting = true;

                $('#submitBtn')
                    .prop('disabled', true)
                    .text('Menyimpan...');
            });

        });
    </script>
@endpush
