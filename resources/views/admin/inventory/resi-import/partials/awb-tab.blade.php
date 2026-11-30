{{-- Tab "Input Resi": pesanan aktif yang belum punya no resi (mis. pesanan instan), diisi setelah QC. --}}
<div class="card">
    <div class="card-header border-0 pt-6">
        <div class="card-title flex-column align-items-start">
            <div class="fw-bold">Pesanan Menunggu No Resi</div>
            <div class="text-muted fs-7 fw-normal mt-1">
                Pesanan aktif yang diimpor tanpa no resi. Isi no resi setelah QC selesai; data SKU, QC, stok, dan picking list tidak berubah.
            </div>
        </div>
        <div class="card-toolbar">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <input type="text" class="form-control form-control-solid w-225px" id="awb_filter_search" placeholder="Cari ID Pesanan / SKU / Kurir / Toko" />
                <select class="form-select form-select-solid w-175px" id="awb_filter_qc">
                    <option value="qc_done" selected>Sudah QC</option>
                    <option value="qc_pending">Belum QC</option>
                    <option value="">Semua</option>
                </select>
                <select class="form-select form-select-solid w-175px" id="awb_filter_store">
                    <option value="">Semua Toko</option>
                    @foreach(($stores ?? []) as $store)
                        <option value="{{ $store->id }}">{{ $store->name }}</option>
                    @endforeach
                    <option value="none">Tanpa Toko</option>
                </select>
                <button type="button" class="btn btn-light" id="awb_refresh">Refresh</button>
                @if($canUpdate)
                    <button type="button" class="btn btn-light-primary" id="awb_bulk_btn">Upload Resi Massal</button>
                @endif
            </div>
        </div>
    </div>
    <div class="card-body py-6">
        <div class="d-flex flex-wrap align-items-center gap-6 mb-4">
            <div class="fw-bold">Sudah QC, menunggu resi: <span class="text-warning" id="awb_count_qc_done">0</span></div>
            <div class="fw-bold">Belum QC: <span id="awb_count_qc_pending">0</span></div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle table-row-dashed fs-6 gy-4" id="awb_table" style="width:100%">
                <thead>
                    <tr class="text-start text-gray-400 fw-bolder fs-7 text-uppercase gs-0">
                        <th>No</th>
                        <th>ID Pesanan</th>
                        <th>Kurir</th>
                        <th>Toko</th>
                        <th>SKU</th>
                        <th>Tgl Upload</th>
                        <th>Status QC</th>
                        <th class="text-end">Aksi</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

@if($canUpdate)
<div class="modal fade" id="modal_awb_single" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered mw-500px">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="fw-bolder">Input No Resi</h2>
                <div class="btn btn-icon btn-sm btn-active-icon-primary" data-bs-dismiss="modal">
                    <span class="svg-icon svg-icon-1">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">
                            <rect opacity="0.5" x="6" y="17.3137" width="16" height="2" rx="1" transform="rotate(-45 6 17.3137)" fill="black" />
                            <rect x="7.41422" y="6" width="16" height="2" rx="1" transform="rotate(45 7.41422 6)" fill="black" />
                        </svg>
                    </span>
                </div>
            </div>
            <form class="modal-body mx-5 my-5" id="form_awb_single" autocomplete="off">
                <div class="bg-light rounded p-4 mb-6">
                    <div class="text-muted fs-7">ID Pesanan</div>
                    <div class="fw-bold fs-5 text-break" id="awb_single_id">-</div>
                    <div class="text-muted fs-7 mt-2" id="awb_single_meta">-</div>
                    <div class="text-gray-700 fs-7 mt-1 text-break" id="awb_single_sku">-</div>
                </div>
                <div class="notice d-none bg-light-warning rounded border-warning border border-dashed p-3 mb-5 fs-7" id="awb_single_warning">
                    Pesanan ini <strong>belum selesai QC</strong>. No resi tetap bisa diisi.
                </div>
                <label class="required fs-6 fw-bold form-label mb-2" for="awb_single_input">No Resi</label>
                <input type="text" class="form-control form-control-solid" id="awb_single_input" maxlength="100" placeholder="Scan atau ketik no resi" />
                <div class="invalid-feedback d-block" id="awb_single_error"></div>
                <div class="text-end mt-8">
                    <button type="button" class="btn btn-light me-3" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary" id="awb_single_submit">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="modal_awb_bulk" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered mw-650px">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="fw-bolder">Upload Resi Massal</h2>
                <div class="btn btn-icon btn-sm btn-active-icon-primary" data-bs-dismiss="modal">
                    <span class="svg-icon svg-icon-1">
                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">
                            <rect opacity="0.5" x="6" y="17.3137" width="16" height="2" rx="1" transform="rotate(-45 6 17.3137)" fill="black" />
                            <rect x="7.41422" y="6" width="16" height="2" rx="1" transform="rotate(45 7.41422 6)" fill="black" />
                        </svg>
                    </span>
                </div>
            </div>
            <div class="modal-body px-10 py-8">
                <p class="fw-semibold mb-2">File Excel cukup berisi kolom:</p>
                <ul class="ms-5 mb-3">
                    <li><strong>ID Pesanan</strong></li>
                    <li><strong>No Resi</strong> (atau <strong>AWB/No. Tracking</strong>)</li>
                </ul>
                <p class="text-muted fs-7 mb-4">
                    Packing list dari marketplace yang AWB-nya sudah terisi juga bisa langsung diunggah. Baris tanpa no resi dilewati.
                    Hanya pesanan yang no resinya masih kosong yang diisi; no resi yang sudah ada tidak diubah.
                </p>
                <div class="mb-8">
                    <a href="#" class="btn btn-sm btn-light-success" id="awb_template_link">Download Daftar Pesanan Menunggu Resi</a>
                    <div class="form-text">Berisi pesanan sesuai filter tab (status QC dan toko). Isi kolom No Resi lalu unggah kembali.</div>
                </div>
                <label class="required d-block fs-6 fw-bold form-label mb-2" for="awb_bulk_file">File Excel</label>
                <input type="file" class="form-control form-control-solid" id="awb_bulk_file" accept=".xlsx,.xls" />
                <div class="invalid-feedback d-block" id="awb_bulk_error"></div>
                <div class="d-none mt-6" id="awb_bulk_result">
                    <div class="fw-bold mb-2" id="awb_bulk_summary"></div>
                    <div class="table-responsive mh-250px overflow-auto d-none" id="awb_bulk_errors_wrap">
                        <table class="table table-row-dashed table-sm align-middle fs-7 mb-0">
                            <thead>
                                <tr class="text-gray-500 fw-bold text-uppercase">
                                    <th>Baris</th>
                                    <th>ID Pesanan</th>
                                    <th>No Resi</th>
                                    <th>Alasan</th>
                                </tr>
                            </thead>
                            <tbody id="awb_bulk_errors"></tbody>
                        </table>
                    </div>
                </div>
                <div class="text-end mt-8">
                    <button type="button" class="btn btn-light me-3" data-bs-dismiss="modal">Tutup</button>
                    <button type="button" class="btn btn-primary" id="awb_bulk_submit">Upload</button>
                </div>
            </div>
        </div>
    </div>
</div>
@endif

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', () => {
        const awbDataUrl = '{{ route('admin.inventory.resi-import.awb.data') }}';
        const awbTemplateUrl = '{{ route('admin.inventory.resi-import.awb.template') }}';
        const awbImportUrl = '{{ route('admin.inventory.resi-import.awb.import') }}';
        const awbUpdateUrl = '{{ route('admin.inventory.resi-import.awb.update', ['resi' => '__RESI__']) }}';
        const awbCanUpdate = @json((bool) $canUpdate);
        const awbCsrf = '{{ csrf_token() }}';

        const tableEl = $('#awb_table');
        const tabBtn = document.getElementById('resi_tab_awb_btn');
        const tabCountEl = document.getElementById('awb_tab_count');
        const searchEl = document.getElementById('awb_filter_search');
        const qcEl = document.getElementById('awb_filter_qc');
        const storeEl = document.getElementById('awb_filter_store');
        const countDoneEl = document.getElementById('awb_count_qc_done');
        const countPendingEl = document.getElementById('awb_count_qc_pending');
        const singleModalEl = document.getElementById('modal_awb_single');
        const singleModal = singleModalEl ? new bootstrap.Modal(singleModalEl) : null;
        const singleInput = document.getElementById('awb_single_input');
        const singleError = document.getElementById('awb_single_error');
        const singleSubmit = document.getElementById('awb_single_submit');
        const bulkModalEl = document.getElementById('modal_awb_bulk');
        const bulkModal = bulkModalEl ? new bootstrap.Modal(bulkModalEl) : null;
        const bulkFile = document.getElementById('awb_bulk_file');
        const bulkError = document.getElementById('awb_bulk_error');
        const bulkSubmit = document.getElementById('awb_bulk_submit');
        let dt = null;
        let tabShown = false;
        let current = null;

        const esc = (value) => String(value ?? '')
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');

        const qcBadge = (row) => {
            if (row.qc_status === 'qc_done') {
                const at = row.qc_completed_at ? `<div class="text-muted fs-8 mt-1">${esc(row.qc_completed_at)}</div>` : '';
                return `<span class="badge badge-light-success">Sudah QC</span>${at}`;
            }
            if (row.qc_status === 'qc_progress') return '<span class="badge badge-light-primary">Sedang QC</span>';
            return '<span class="badge badge-light-secondary">Belum QC</span>';
        };

        const setCounts = (counts) => {
            if (!counts) return;
            const done = Number(counts.qc_done || 0);
            if (countDoneEl) countDoneEl.textContent = done;
            if (countPendingEl) countPendingEl.textContent = Number(counts.qc_pending || 0);
            if (tabCountEl) {
                tabCountEl.textContent = done;
                tabCountEl.classList.toggle('d-none', done === 0);
            }
        };

        const params = () => ({
            q: searchEl?.value || '',
            qc_status: qcEl?.value || '',
            store_id: storeEl?.value || '',
        });

        // Tab badge: how many QC'd orders still wait for a tracking number.
        const refreshCount = async () => {
            try {
                const res = await fetch(`${awbDataUrl}?length=1&qc_status=qc_done`, { headers: { 'Accept': 'application/json' } });
                if (res.ok) setCounts((await res.json())?.counts);
            } catch (e) { /* badge only */ }
        };

        const initTable = () => {
            if (dt || !tableEl.length || !$.fn.DataTable) return;
            dt = tableEl.DataTable({
                processing: true,
                serverSide: true,
                dom: 'rtip',
                ordering: false,
                pageLength: 25,
                ajax: {
                    url: awbDataUrl,
                    dataSrc: 'data',
                    data: (p) => Object.assign(p, params()),
                },
                columns: [
                    { data: null, render: (d, t, r, meta) => meta.row + meta.settings._iDisplayStart + 1 },
                    { data: 'id_pesanan', render: (d) => `<span class="fw-bold text-break">${esc(d)}</span>` },
                    { data: 'kurir', render: (d) => esc(d) },
                    { data: 'toko', render: (d) => `<span class="badge badge-light-info">${esc(d || '-')}</span>` },
                    { data: 'sku', render: (d) => `<span class="fs-7">${esc(d)}</span>` },
                    { data: 'tanggal_upload', render: (d) => esc(d) },
                    { data: null, render: (d, t, row) => qcBadge(row) },
                    { data: null, className: 'text-end', render: (d, t, row) => awbCanUpdate
                        ? `<button type="button" class="btn btn-sm btn-primary btn-awb-input" data-id="${row.id}">Input Resi</button>`
                        : '<span class="text-muted">-</span>' },
                ],
                language: {
                    emptyTable: 'Tidak ada pesanan yang menunggu no resi',
                    processing: 'Memuat...',
                },
            });
            tableEl.on('xhr.dt', () => setCounts(dt?.ajax?.json?.()?.counts));
        };

        const reload = () => {
            if (dt) dt.ajax.reload(null, false);
            else refreshCount();
        };

        tabBtn?.addEventListener('shown.bs.tab', () => {
            if (!tabShown) {
                tabShown = true;
                initTable();
            } else {
                reload();
            }
            dt?.columns?.adjust();
        });
        document.addEventListener('resi-import:changed', reload);
        document.getElementById('awb_refresh')?.addEventListener('click', reload);
        qcEl?.addEventListener('change', reload);
        storeEl?.addEventListener('change', reload);
        searchEl?.addEventListener('keyup', (e) => { if (e.key === 'Enter') reload(); });
        refreshCount();

        tableEl.on('click', '.btn-awb-input', function () {
            const row = dt?.row($(this).closest('tr')).data();
            if (!row || !singleModal) return;
            current = row;
            document.getElementById('awb_single_id').textContent = row.id_pesanan || '-';
            document.getElementById('awb_single_meta').textContent = `${row.toko || '-'} · ${row.kurir || '-'} · upload ${row.tanggal_upload || '-'}`;
            document.getElementById('awb_single_sku').textContent = row.sku || '-';
            document.getElementById('awb_single_warning').classList.toggle('d-none', row.qc_status === 'qc_done');
            singleInput.value = '';
            singleError.textContent = '';
            singleModal.show();
        });
        singleModalEl?.addEventListener('shown.bs.modal', () => singleInput?.focus());

        document.getElementById('form_awb_single')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (!current) return;
            const noResi = (singleInput.value || '').trim();
            singleError.textContent = '';
            if (!noResi) {
                singleError.textContent = 'No resi wajib diisi.';
                return;
            }
            singleSubmit.disabled = true;
            try {
                const body = new FormData();
                body.append('no_resi', noResi);
                const res = await fetch(awbUpdateUrl.replace('__RESI__', encodeURIComponent(current.id)), {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': awbCsrf, 'Accept': 'application/json' },
                    body,
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) {
                    singleError.textContent = json?.errors?.no_resi?.[0] || json?.message || 'Gagal menyimpan no resi.';
                    singleInput.select();
                    return;
                }
                singleModal.hide();
                if (typeof toastr !== 'undefined') toastr.success(json.message || 'No resi tersimpan.');
                else if (typeof Swal !== 'undefined') Swal.fire({ icon: 'success', text: json.message, timer: 1500, showConfirmButton: false });
                reload();
            } catch (err) {
                singleError.textContent = 'Gagal menyimpan no resi.';
            } finally {
                singleSubmit.disabled = false;
            }
        });

        document.getElementById('awb_bulk_btn')?.addEventListener('click', () => {
            if (bulkFile) bulkFile.value = '';
            if (bulkError) bulkError.textContent = '';
            document.getElementById('awb_bulk_result')?.classList.add('d-none');
            bulkModal?.show();
        });

        document.getElementById('awb_template_link')?.addEventListener('click', (e) => {
            e.preventDefault();
            const qs = new URLSearchParams({ qc_status: qcEl?.value || '', store_id: storeEl?.value || '' });
            window.location.href = `${awbTemplateUrl}?${qs.toString()}`;
        });

        bulkSubmit?.addEventListener('click', async () => {
            const file = bulkFile?.files?.[0];
            bulkError.textContent = '';
            if (!file) {
                bulkError.textContent = 'Pilih file Excel terlebih dahulu.';
                return;
            }
            bulkSubmit.disabled = true;
            bulkSubmit.textContent = 'Memproses...';
            try {
                const body = new FormData();
                body.append('file', file);
                const res = await fetch(awbImportUrl, {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': awbCsrf, 'Accept': 'application/json' },
                    body,
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) {
                    bulkError.textContent = json?.errors?.file?.[0] || json?.message || 'Gagal upload resi.';
                    return;
                }
                const errors = Array.isArray(json.errors) ? json.errors : [];
                document.getElementById('awb_bulk_result').classList.remove('d-none');
                const summaryEl = document.getElementById('awb_bulk_summary');
                summaryEl.textContent = json.message || '';
                summaryEl.className = `fw-bold mb-2 ${errors.length ? 'text-warning' : 'text-success'}`;
                document.getElementById('awb_bulk_errors_wrap').classList.toggle('d-none', !errors.length);
                document.getElementById('awb_bulk_errors').innerHTML = errors.map((row) => `
                    <tr>
                        <td>${esc(row.row)}</td>
                        <td class="text-break">${esc(row.id_pesanan || '-')}</td>
                        <td class="text-break">${esc(row.no_resi || '-')}</td>
                        <td>${esc(row.message)}</td>
                    </tr>`).join('');
                if (bulkFile) bulkFile.value = '';
                reload();
            } catch (err) {
                bulkError.textContent = 'Gagal upload resi.';
            } finally {
                bulkSubmit.disabled = false;
                bulkSubmit.textContent = 'Upload';
            }
        });
    });
</script>
@endpush
