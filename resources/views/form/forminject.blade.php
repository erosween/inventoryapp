{{--
    Input inject dari stok sumber. Pilihan produk dan validasi penyimpanan ada di
    FormInjectsegelController.
--}}@extends('layout.layout')

@section('content')
    <div class="main-panel form-premium-page">
        <div class="content">
            <div class="page-inner">

                {{-- Header --}}
                <div class="page-header">
                        <h4 class="page-title">Input Inject {{ $config['label'] }}</h4>
                    <div class="text-muted">
                        Inject VF akan mengurangi stok segel TAP
                    </div>
                </div>

                <div class="row">
                    <div class="col-xl-7 col-lg-8 col-md-11">

                        <div class="card shadow-sm">
                            <div class="card-header">
                                <strong>Form Inject {{ $config['label'] }}</strong>
                                <div class="text-muted small">
                                    Pastikan qty sesuai stok segel TAP
                                </div>
                            </div>

                            <form action="{{ url('form/forminject') }}" method="POST" id="formInject">
                                @csrf
                                <input type="hidden" name="category" value="{{ $category }}">

                                <div class="card-body">
                                    <div class="row">

                                        {{-- Tanggal --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>Tanggal</label>
                                                <input type="date" name="tgl" id="date" class="form-control"
                                                    value="{{ old('tgl', date('Y-m-d')) }}"
                                                    max="{{ date('Y-m-d') }}" required>
                                            </div>
                                        </div>

                                        {{-- TAP --}}
                                        <div class="col-md-6">
                                            <div class="form-group mb-1">
                                                <label>TAP</label>
                                                <select name="idtap" class="form-control select2" required>
                                                    <option></option>
                                                    @foreach ($data as $row)
                                                        <option value="{{ $row->idtap }}" {{ old('idtap') === $row->idtap ? 'selected' : '' }}>{{ $row->idtap }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>

                                        {{-- Stok TAP --}}
                                        <div class="col-md-12">
                                            <div class="form-group mb-1">
                                        <label>Stok {{ $config['label'] }} TAP</label>
                                                <input type="text" id="stok_segel_info" class="form-control mb-1" readonly>
                                                <div class="text-danger small d-none" id="stok_warning" style="font-weight: 600;">
                                                    <i class="fas fa-exclamation-triangle mr-1"></i>
                                                    <span>Total quantity melebihi stok TAP</span>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="col-md-12" id="bulk-entry">
                                            <div class="d-flex justify-content-between align-items-center mt-3 mb-2">
                                                <div>
                                                    <strong>Daftar Denom</strong>
                                                    <div class="text-muted small">Total quantity: <strong id="bulk-total-qty">0</strong></div>
                                                </div>
                                                <button type="button" class="btn btn-sm btn-outline-primary" id="add-bulk-row">
                                                    <i class="fas fa-plus mr-1"></i> Tambah Denom
                                                </button>
                                            </div>
                                            <div class="table-responsive">
                                                <table class="table table-sm table-bordered">
                                                    <thead>
                                                        <tr>
                                                            <th>Denom Inject</th>
                                                            <th width="130">Qty</th>
                                                            <th colspan="2">Serial</th>
                                                            <th width="50"></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="bulk-rows"></tbody>
                                                </table>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="card-footer d-flex justify-content-end gap-2">
                                    <a href="{{ url('injectvf') }}" class="btn btn-light">
                                        Kembali
                                    </a>
                                    <button type="submit" class="btn btn-primary" id="submitBtn">
                                        Simpan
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
            let currentSegelStock = 0;
            let stockLoaded = false;
            let bulkIndex = 0;
            const bulkDenoms = @json($denom->map(fn ($d) => ['id' => $d->iddenom, 'name' => $d->denom])->values());

            function escapeHtml(value) {
                return $('<div>').text(value ?? '').html();
            }

            $('.select2').each(function() {
                $(this).select2({
                    placeholder: 'Pilih / Cari…',
                    allowClear: true,
                    width: '100%',
                    dropdownParent: $(this).closest('.card-body')
                });
            });

            $(document).on('select2:open', () => {
                setTimeout(function() {
                    document.querySelector('.select2-search__field')?.focus();
                }, 50);
            });

            function addBulkRow(item = {}) {
                const index = bulkIndex++;
                const options = bulkDenoms.map(denom => {
                    const selected = String(item.iddenom || '') === String(denom.id) ? ' selected' : '';
                    return `<option value="${escapeHtml(denom.id)}"${selected}>${escapeHtml(denom.name)}</option>`;
                }).join('');
                const row = $(`
                    <tr>
                        <td>
                            <select name="items[${index}][iddenom]" class="form-control form-control-sm bulk-denom" required>
                                <option value="">Pilih / cari denom</option>${options}
                            </select>
                        </td>
                        <td>
                            <span class="bulk-qty-view">—</span>
                            <input type="hidden" name="items[${index}][qty]" class="bulk-qty" value="${escapeHtml(item.qty || '')}">
                            <input type="number" name="items[${index}][manual_qty]" class="form-control form-control-sm bulk-manual-qty d-none" min="1" max="2000000" placeholder="Qty pecah" disabled>
                        </td>
                        <td colspan="2"><input type="hidden" name="items[${index}][serial_mode]" class="bulk-serial-mode" value="range">
                            <div class="btn-group btn-group-sm mb-1 serial-mode-choices"><button type="button" class="btn btn-outline-primary active" data-mode="range">Massal</button><button type="button" class="btn btn-outline-primary" data-mode="broken">SN Pecah</button></div>
                            <div class="serial-range d-flex align-items-center"><input type="text" name="items[${index}][sn_awal]" class="form-control form-control-sm bulk-sn-start" value="${escapeHtml(item.sn_awal || item.sn || '')}" placeholder="SN awal"><span class="px-1">–</span><input type="text" name="items[${index}][sn_akhir]" class="form-control form-control-sm bulk-sn-end" value="${escapeHtml(item.sn_akhir || item.sn_awal || item.sn || '')}" placeholder="SN akhir"></div>
                        </td>
                        <td><button type="button" class="btn btn-sm btn-link text-danger remove-bulk-row" aria-label="Hapus denom">×</button></td>
                    </tr>
                `);
                $('#bulk-rows').append(row);
                row.find('.bulk-denom').select2({
                    placeholder: 'Pilih / cari denom',
                    allowClear: true,
                    width: '100%',
                    dropdownParent: $(document.body)
                });
                validateBulkQty();
            }

            function serialQty(start, end) {
                if (!/^\d+$/.test(start) || !/^\d+$/.test(end) || start.length !== end.length || end < start) return 0;
                const n = BigInt(end) - BigInt(start) + 1n;
                return n > 0n && n <= 2000000n ? Number(n) : 0;
            }
            function updateSerialQty() {
                $('#bulk-rows tr').each(function() {
                    const row = $(this), mode = row.find('.bulk-serial-mode').val();
                    const qty = mode === 'broken' ? (parseInt(row.find('.bulk-manual-qty').val(), 10) || 0) : serialQty(String(row.find('.bulk-sn-start').val() || '').trim(), String(row.find('.bulk-sn-end').val() || '').trim());
                    row.find('.bulk-qty').val(qty || '');
                    row.find('.bulk-qty-view').text(qty ? qty.toLocaleString('id-ID') : '—');
                });
            }
            function bulkTotalQty() {
                updateSerialQty();
                let total = 0;
                $('.bulk-qty').each(function() {
                    total += parseInt($(this).val(), 10) || 0;
                });
                return total;
            }

            function validateBulkQty() {
                const total = bulkTotalQty();
                const invalid = !stockLoaded || currentSegelStock <= 0 || total > currentSegelStock;
                $('#bulk-total-qty').text(total.toLocaleString('id-ID'));
                $('.bulk-qty').toggleClass('is-invalid', stockLoaded && total > currentSegelStock);
                $('#stok_warning').toggleClass('d-none', !invalid);
                $('#stok_warning span').text(
                    !stockLoaded ? 'Pilih TAP untuk memuat stok Segel' :
                    currentSegelStock <= 0 ? 'Stok Segel TAP habis' :
                    `Total quantity (${total.toLocaleString('id-ID')}) melebihi stok tersedia (${currentSegelStock.toLocaleString('id-ID')})`
                );
                $('#submitBtn').prop('disabled', invalid || !$('#bulk-rows tr').length);
                return !invalid;
            }

            function loadSegelStock() {
                const idtap = $('select[name="idtap"]').val();
                stockLoaded = false;
                currentSegelStock = 0;
                if (!idtap) {
                    $('#stok_segel_info').val('Pilih TAP terlebih dahulu');
                    validateBulkQty();
                    return;
                }

                $('#stok_segel_info').val('Loading...');
                validateBulkQty();

                    $.post('{{ route('ajax.get-stock-segel-tap') }}', {
                        idtap,
                        category: '{{ $category }}'
                    })
                    .done(res => {
                        currentSegelStock = parseInt(res.stock) || 0;
                        stockLoaded = true;
                        $('#stok_segel_info').val(currentSegelStock > 0
                            ? currentSegelStock.toLocaleString('id-ID') + ' pcs'
                            : 'Stok segel habis');
                        validateBulkQty();
                    })
                    .fail(() => {
                        $('#stok_segel_info').val('Gagal memuat stok');
                        validateBulkQty();
                    });
            }

            $('select[name="idtap"]').on('change', loadSegelStock);
            $('#add-bulk-row').on('click', () => addBulkRow());
            $('#bulk-rows').on('input change', '.bulk-qty, .bulk-sn-start, .bulk-sn-end, .bulk-manual-qty', validateBulkQty)
                .on('click', '.serial-mode-choices button', function() {
                    const row = $(this).closest('tr'), mode = $(this).data('mode');
                    row.find('.bulk-serial-mode').val(mode);
                    row.find('.serial-mode-choices button').removeClass('active');
                    $(this).addClass('active');
                    row.find('.serial-range').toggleClass('d-none', mode === 'broken');
                    row.find('.bulk-sn-start, .bulk-sn-end').prop('disabled', mode === 'broken').prop('required', mode !== 'broken');
                    row.find('.bulk-manual-qty').toggleClass('d-none', mode !== 'broken').prop('disabled', mode !== 'broken').prop('required', mode === 'broken');
                    validateBulkQty();
                })
                .on('click', '.remove-bulk-row', function() {
                    if ($('#bulk-rows tr').length > 1) {
                        $(this).closest('tr').remove();
                        validateBulkQty();
                    }
                });

            const oldItems = @json(old('items', []));
            if (oldItems.length) {
                oldItems.forEach(addBulkRow);
            } else {
                addBulkRow();
            }
            const oldTap = @json(old('idtap'));
            if (oldTap) {
                $('select[name="idtap"]').val(oldTap).trigger('change');
            } else {
                validateBulkQty();
            }

            $('#formInject').on('submit', function(event) {
                if (!validateBulkQty()) {
                    event.preventDefault();
                    Swal.fire({
                        icon: 'error',
                        title: 'Stok Tidak Cukup',
                        text: 'Total quantity seluruh denom tidak boleh melebihi stok Segel TAP.'
                    });
                    return false;
                }
            });
        });
    </script>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const inputDate = document.getElementById('date');
            const today = new Date();
            const monthAgo = new Date(today);
            monthAgo.setMonth(today.getMonth() - 1);

            inputDate.max = today.toISOString().split('T')[0];
            inputDate.min = monthAgo.toISOString().split('T')[0];
        });
    </script>
@endpush
