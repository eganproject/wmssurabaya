<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ResiTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\ResiImport;
use App\Models\Item;
use App\Models\Kurir;
use App\Models\PackerResiScan;
use App\Models\PackerScanException;
use App\Models\PackerScanOut;
use App\Models\PickingList;
use App\Models\PickingListException;
use App\Models\QcScanResi;
use App\Models\QcTransitItem;
use App\Models\Resi;
use App\Models\ResiDetail;
use App\Models\ResiImportBatch;
use App\Models\ResiImportBatchItem;
use App\Models\StockMutation;
use App\Models\Store;
use App\Support\ResiStoreFilter;
use App\Support\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ResiImportController extends Controller
{
    public function index(Request $request)
    {
        $today = now()->toDateString();
        $filterDate = trim((string) $request->input('date', ''));
        if ($filterDate === '') {
            $filterDate = $today;
        }
        $search = trim((string) $request->input('q', ''));
        $status = $this->normalizeStatusFilter($request->input('status'));

        $storeFilter = ResiStoreFilter::normalize($request->input('store_id'));
        $baseQuery = Resi::query()->whereDate('tanggal_upload', $filterDate);
        $this->applySearch($baseQuery, $search);
        $this->applyStatusFilter($baseQuery, $status);
        ResiStoreFilter::apply($baseQuery, $storeFilter);

        $summaryOrders = (clone $baseQuery)->count();
        $summarySkus = ResiDetail::whereIn('resi_id', (clone $baseQuery)->select('id'))->count();
        $summaryBuyerNotes = (clone $baseQuery)
            ->whereNotNull('catatan_pembeli')
            ->where('catatan_pembeli', '<>', '')
            ->count();

        return view('admin.inventory.resi-import.index', [
            'importUrl' => route('admin.inventory.resi-import.import'),
            'templateUrl' => route('admin.inventory.resi-import.template'),
            'dataUrl' => route('admin.inventory.resi-import.data'),
            'buyerNotesUrl' => route('admin.inventory.resi-import.buyer-notes'),
            'batchesUrl' => route('admin.inventory.resi-import.batches'),
            'batchDetailUrl' => route('admin.inventory.resi-import.batches.show', ['batch' => '__BATCH__']),
            'batchDeleteUrl' => route('admin.inventory.resi-import.batches.destroy', ['batch' => '__BATCH__']),
            'resiDeleteUrl' => route('admin.inventory.resi-import.resis.destroy', ['resi' => '__RESI__']),
            'filterDate' => $filterDate,
            'filterSearch' => $search,
            'filterStatus' => $status,
            'filterStore' => $storeFilter ?? '',
            'stores' => ResiStoreFilter::options(),
            'today' => $today,
            'summaryOrders' => $summaryOrders,
            'summarySkus' => $summarySkus,
            'summaryBuyerNotes' => $summaryBuyerNotes,
        ]);
    }

    public function data(Request $request)
    {
        $today = now()->toDateString();
        $filterDate = trim((string) $request->input('date', ''));
        if ($filterDate === '') {
            $filterDate = $today;
        }
        $search = trim((string) $request->input('q', ''));
        $status = $this->normalizeStatusFilter($request->input('status'));

        $storeFilter = ResiStoreFilter::normalize($request->input('store_id'));
        $filterQuery = Resi::query()->whereDate('tanggal_upload', $filterDate);
        $this->applySearch($filterQuery, $search);
        $this->applyStatusFilter($filterQuery, $status);
        ResiStoreFilter::apply($filterQuery, $storeFilter);

        $recordsTotal = Resi::whereDate('tanggal_upload', $filterDate)->count();
        $summaryOrders = (clone $filterQuery)->count();
        $summarySkus = ResiDetail::whereIn('resi_id', (clone $filterQuery)->select('id'))->count();
        $summaryBuyerNotes = (clone $filterQuery)
            ->whereNotNull('catatan_pembeli')
            ->where('catatan_pembeli', '<>', '')
            ->count();

        $query = Resi::query()
            ->select(['id', 'id_pesanan', 'no_resi', 'tanggal_pesanan', 'kurir_id', 'store_id', 'catatan_pembeli', 'status'])
            ->selectSub(function ($sub) {
                $sub->from('packer_scan_outs')
                    ->selectRaw('count(1)')
                    ->whereColumn('packer_scan_outs.resi_id', 'resis.id');
            }, 'scan_out_count')
            ->selectSub(function ($sub) {
                $sub->from('qc_scan_resis')
                    ->selectRaw('count(1)')
                    ->whereColumn('qc_scan_resis.resi_id', 'resis.id');
            }, 'qc_scan_count')
            ->selectSub(function ($sub) {
                $sub->from('packer_resi_scans')
                    ->selectRaw('count(1)')
                    ->whereColumn('packer_resi_scans.resi_id', 'resis.id');
            }, 'packer_scan_count')
            ->with(['details' => function ($q) {
                $q->select(['id', 'resi_id', 'sku', 'qty']);
            }, 'kurir', 'store'])
            ->whereDate('tanggal_upload', $filterDate)
            ->orderByDesc('id');

        $this->applySearch($query, $search);
        $this->applyStatusFilter($query, $status);
        ResiStoreFilter::apply($query, $storeFilter);

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length > 0) {
            $query->skip($start)->take($length);
        }

        $data = $query->get()->map(function ($row) {
            $skuItems = $row->details
                ? $row->details->groupBy('sku')->map(function ($items, $sku) {
                    $total = $items->sum('qty');
                    return $sku.' ('.$total.')';
                })->values()->implode(', ')
                : '-';
            $skuList = $skuItems !== '' ? $skuItems : '-';
            $tanggalOrder = $row->tanggal_pesanan?->format('Y-m-d') ?? $row->tanggal_pesanan ?? '-';
            $hasScanOut = (int) ($row->scan_out_count ?? 0) > 0;
            $hasQcScan = (int) ($row->qc_scan_count ?? 0) > 0;
            $hasPackerScan = (int) ($row->packer_scan_count ?? 0) > 0;
            $processStatus = $hasScanOut
                ? 'scan_out'
                : ($hasPackerScan ? 'packer_scan' : ($hasQcScan ? 'qc_scan' : 'not_scanned'));
            $processLabel = match ($processStatus) {
                'scan_out' => 'Sudah Scan Out',
                'packer_scan' => 'Sudah Scan Packer',
                'qc_scan' => 'Sudah QC Scan',
                default => 'Belum QC Scan',
            };
            $canDelete = ! $hasScanOut && ! $hasQcScan && ! $hasPackerScan;
            return [
                'id' => $row->id,
                'no_resi' => $row->no_resi ?? '-',
                'id_pesanan' => $row->id_pesanan ?? '-',
                'kurir' => $row->kurir?->name ?? '-',
                'toko' => ResiStoreFilter::label($row->store),
                'sku' => $skuList,
                'tanggal_pesanan' => $tanggalOrder,
                'catatan_pembeli' => $row->catatan_pembeli ?? '',
                'has_catatan_pembeli' => trim((string) ($row->catatan_pembeli ?? '')) !== '',
                'status' => $row->status ?? 'active',
                'process_status' => $processStatus,
                'process_status_label' => $processLabel,
                'has_qc_scan' => $hasQcScan,
                'has_packer_scan' => $hasPackerScan,
                'has_scan_out' => $hasScanOut,
                'can_delete' => $canDelete,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $summaryOrders,
            'data' => $data,
            'summary' => [
                'orders' => $summaryOrders,
                'skus' => $summarySkus,
                'buyer_notes' => $summaryBuyerNotes,
            ],
        ]);
    }

    public function buyerNotes(Request $request)
    {
        $today = now()->toDateString();
        $filterDate = trim((string) $request->input('date', ''));
        if ($filterDate === '') {
            $filterDate = $today;
        }
        $search = trim((string) $request->input('q', ''));
        $status = $this->normalizeStatusFilter($request->input('status'));

        $query = Resi::query()
            ->select(['id', 'id_pesanan', 'no_resi', 'tanggal_pesanan', 'kurir_id', 'store_id', 'catatan_pembeli', 'status'])
            ->with(['kurir', 'store'])
            ->whereDate('tanggal_upload', $filterDate)
            ->whereNotNull('catatan_pembeli')
            ->where('catatan_pembeli', '<>', '')
            ->orderByDesc('id');

        $this->applySearch($query, $search);
        $this->applyStatusFilter($query, $status);
        ResiStoreFilter::apply($query, ResiStoreFilter::normalize($request->input('store_id')));

        $rows = $query->get()->map(function ($row) {
            return [
                'id' => $row->id,
                'no_resi' => $row->no_resi ?? '-',
                'id_pesanan' => $row->id_pesanan ?? '-',
                'kurir' => $row->kurir?->name ?? '-',
                'toko' => ResiStoreFilter::label($row->store),
                'tanggal_pesanan' => $row->tanggal_pesanan?->format('Y-m-d') ?? $row->tanggal_pesanan ?? '-',
                'status' => $row->status ?? 'active',
                'catatan_pembeli' => $row->catatan_pembeli ?? '',
            ];
        });

        return response()->json([
            'date' => $filterDate,
            'status' => $status,
            'count' => $rows->count(),
            'data' => $rows,
        ]);
    }

    public function summary(Request $request)
    {
        $today = now()->toDateString();
        $filterDate = trim((string) $request->input('date', ''));
        if ($filterDate === '') {
            $filterDate = $today;
        }
        $status = $this->normalizeStatusFilter($request->input('status'));

        $baseQuery = DB::table('resi_details as rd')
            ->join('resis as r', 'r.id', '=', 'rd.resi_id')
            ->whereDate('r.tanggal_upload', $filterDate);

        if ($status !== '') {
            $baseQuery->where('r.status', $status);
        }
        ResiStoreFilter::apply($baseQuery, ResiStoreFilter::normalize($request->input('store_id')), 'r.store_id');

        $rows = (clone $baseQuery)
            ->select('rd.sku', DB::raw('SUM(rd.qty) as qty'))
            ->groupBy('rd.sku')
            ->orderByDesc('qty')
            ->get();

        $totalSku = $rows->count();
        $totalQty = (int) $rows->sum('qty');

        $data = $rows->map(function ($row) {
            return [
                'sku' => $row->sku ?? '-',
                'qty' => (int) ($row->qty ?? 0),
            ];
        });

        return response()->json([
            'date' => $filterDate,
            'status' => $status,
            'summary' => [
                'total_sku' => $totalSku,
                'total_qty' => $totalQty,
            ],
            'data' => $data,
        ]);
    }

    public function batches(Request $request)
    {
        $today = now()->toDateString();
        $page = max(1, (int) $request->input('page', 1));
        $perPage = (int) $request->input('per_page', 10);
        $perPage = min(max($perPage, 5), 50);

        $paginator = ResiImportBatch::query()
            ->with('uploader:id,name')
            ->with('items')
            ->withCount('items')
            ->whereDate('uploaded_at', $today)
            ->orderByDesc('uploaded_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $rows = $paginator->getCollection()
            ->map(function ($batch) {
                $resiIds = $batch->items
                    ->pluck('resi_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $deleteBlockers = $this->batchDeleteBlockers($batch, $resiIds);

                return [
                    'id' => $batch->id,
                    'batch_code' => $batch->batch_code,
                    'file_name' => $batch->file_name,
                    'note' => $batch->note,
                    'uploaded_by' => $batch->uploader?->name ?? '-',
                    'uploaded_at' => $batch->uploaded_at?->format('Y-m-d H:i'),
                    'total_resis' => (int) $batch->total_resis,
                    'total_details' => (int) $batch->total_details,
                    'items_count' => (int) ($batch->items_count ?? 0),
                    'status' => $batch->status,
                    'deleted_at' => $batch->deleted_at?->format('Y-m-d H:i'),
                    'delete_reason' => $batch->delete_reason,
                    'can_delete' => ($batch->status ?? 'active') !== 'deleted' && empty($deleteBlockers),
                    'delete_blocked_count' => count($deleteBlockers),
                ];
            });

        return response()->json([
            'date' => $today,
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function showBatch(ResiImportBatch $batch)
    {
        $rows = ResiImportBatchItem::query()
            ->where('resi_import_batch_id', $batch->id)
            ->orderBy('id')
            ->get()
            ->map(function ($item) {
                $snapshot = $item->snapshot ?? [];
                return [
                    'id' => $item->id,
                    'resi_id' => $item->resi_id,
                    'id_pesanan' => $item->id_pesanan,
                    'no_resi' => $item->no_resi,
                    'action' => $item->action,
                    'deleted' => $item->resi_id ? ! Resi::whereKey($item->resi_id)->exists() : true,
                    'kurir' => $snapshot['kurir'] ?? '-',
                    'toko' => $snapshot['toko'] ?? '-',
                    'tanggal_pesanan' => $snapshot['tanggal_pesanan'] ?? '-',
                    'items' => $snapshot['items'] ?? [],
                ];
            });

        return response()->json([
            'batch' => [
                'id' => $batch->id,
                'batch_code' => $batch->batch_code,
                'file_name' => $batch->file_name,
                'note' => $batch->note,
                'status' => $batch->status,
                'uploaded_at' => $batch->uploaded_at?->format('Y-m-d H:i'),
                'total_resis' => (int) $batch->total_resis,
                'total_details' => (int) $batch->total_details,
            ],
            'data' => $rows,
        ]);
    }

    public function import(Request $request)
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $defaultStoreId = isset($validated['store_id']) ? (int) $validated['store_id'] : null;

        $import = new ResiImport();
        DB::beginTransaction();
        try {
            Excel::import($import, $request->file('file'));
            $groups = $import->groups ?? [];
            if (empty($groups)) {
                throw ValidationException::withMessages([
                    'file' => 'Tidak ada data valid untuk diimport',
                ]);
            }

            $createdResi = 0;
            $createdDetails = 0;
            $today = now()->toDateString();
            $defaultKurirId = $this->resolveDefaultKurirId();
            [$storeIdsByName, $createdStores] = $this->resolveStoreIds($groups);
            $batch = ResiImportBatch::create([
                'batch_code' => $this->generateBatchCode(),
                'file_name' => $request->file('file')->getClientOriginalName(),
                'note' => trim((string) ($validated['note'] ?? '')) ?: null,
                'uploaded_by' => auth()->id(),
                'uploaded_at' => now(),
                'status' => 'active',
            ]);

            foreach ($groups as $group) {
                $existing = Resi::where('id_pesanan', $group['id_pesanan'])
                    ->lockForUpdate()
                    ->first();
                $action = $existing ? 'updated' : 'created';
                if ($existing && ($existing->status ?? 'active') === 'canceled') {
                    throw ValidationException::withMessages([
                        'file' => 'ID Pesanan '.$group['id_pesanan'].' sudah dibatalkan. Aktifkan kembali resi tersebut sebelum import ulang.',
                    ]);
                }

                $oldTanggalUpload = $existing?->tanggal_upload?->format('Y-m-d');
                $oldDetails = $existing
                    ? ResiDetail::where('resi_id', $existing->id)->get(['sku', 'qty'])
                    : collect();

                $tanggalPesanan = $this->parseTanggalPesanan($group['tanggal_pesanan'] ?? null);
                if ($tanggalPesanan === null) {
                    throw ValidationException::withMessages([
                        'file' => 'Format tanggal_pembuatan tidak valid untuk ID Pesanan: '.$group['id_pesanan'],
                    ]);
                }

                $payload = [
                    'tanggal_pesanan' => $tanggalPesanan,
                    'tanggal_upload' => $today,
                    'uploader_id' => auth()->id(),
                ];
                if (array_key_exists('catatan_pembeli', $group)) {
                    $payload['catatan_pembeli'] = $group['catatan_pembeli'] ?? null;
                }
                $kurirId = $this->resolveKurirId($group['kurir'] ?? null, $defaultKurirId);
                if ($kurirId) {
                    $payload['kurir_id'] = $kurirId;
                }
                // Toko from the file wins over the toko picked in the form; with neither, an
                // existing resi keeps its toko.
                $tokoName = trim((string) ($group['toko'] ?? ''));
                $storeId = $tokoName !== '' ? $storeIdsByName[mb_strtolower($tokoName)] : $defaultStoreId;
                if ($storeId) {
                    $payload['store_id'] = $storeId;
                }
                $noResi = isset($group['no_resi']) ? trim((string) $group['no_resi']) : '';
                if ($noResi !== '') {
                    $payload['no_resi'] = $noResi;
                }

                $resi = Resi::updateOrCreate(
                    ['id_pesanan' => $group['id_pesanan']],
                    $payload
                );
                $createdResi++;

                ResiDetail::where('resi_id', $resi->id)->delete();
                foreach ($group['items'] as $row) {
                    ResiDetail::create([
                        'resi_id' => $resi->id,
                        'sku' => $row['sku'],
                        'qty' => (int) $row['qty'],
                    ]);
                    $createdDetails++;
                }

                ResiImportBatchItem::create([
                    'resi_import_batch_id' => $batch->id,
                    'resi_id' => $resi->id,
                    'id_pesanan' => $resi->id_pesanan,
                    'no_resi' => $resi->no_resi,
                    'action' => $action,
                    'snapshot' => [
                        'id_pesanan' => $resi->id_pesanan,
                        'no_resi' => $resi->no_resi,
                        'kurir' => $resi->kurir?->name,
                        'toko' => $resi->store?->name,
                        'tanggal_pesanan' => $resi->tanggal_pesanan?->format('Y-m-d'),
                        'tanggal_upload' => $today,
                        'items' => collect($group['items'])->map(fn ($row) => [
                            'sku' => $row['sku'],
                            'qty' => (int) $row['qty'],
                        ])->values()->all(),
                    ],
                ]);

                if ($existing && $oldTanggalUpload) {
                    $this->adjustPickingList($oldTanggalUpload, $oldDetails, -1);
                }
                $this->adjustPickingList($today, $group['items'], 1);
            }

            $batch->update([
                'total_resis' => $createdResi,
                'total_details' => $createdDetails,
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Import resi berhasil'.($createdStores
                    ? '. Toko baru dibuat: '.implode(', ', $createdStores)
                    : ''),
                'created_stores' => $createdStores,
                'resis' => $createdResi,
                'details' => $createdDetails,
                'batch_code' => $batch->batch_code,
            ]);
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal import resi',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function template()
    {
        return Excel::download(
            new ResiTemplateExport(),
            'template-import-resi.xlsx'
        );
    }

    public function destroyBatch(Request $request, ResiImportBatch $batch)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (($batch->status ?? 'active') === 'deleted') {
            return response()->json([
                'message' => 'Batch import ini sudah dihapus sebelumnya.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $batch->load('items');
            $resiIds = $batch->items
                ->pluck('resi_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $blockers = $this->batchDeleteBlockers($batch, $resiIds);
            if (!empty($blockers)) {
                DB::rollBack();
                return response()->json([
                    'message' => 'Batch import tidak bisa dihapus karena ada resi yang sudah diproses atau merupakan update data lama.',
                    'detail' => 'Hapus batch hanya diizinkan untuk resi baru yang belum masuk QC scan, scan packer, atau scan out.',
                    'blocked_count' => count($blockers),
                    'blockers' => $blockers,
                ], 422);
            }

            $resis = Resi::query()
                ->whereIn('id', $resiIds)
                ->with(['details'])
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $deletedResis = 0;
            $deletedDetails = 0;

            foreach ($resis as $resi) {
                $details = $resi->details;
                $deletedDetails += $details->count();

                if (($resi->status ?? 'active') !== 'canceled' && $details->isNotEmpty()) {
                    $listDate = $resi->tanggal_upload?->format('Y-m-d') ?? now()->toDateString();
                    $this->adjustPickingList($listDate, $details, -1);
                }

                $resi->delete();
                $deletedResis++;
            }

            $batch->status = 'deleted';
            $batch->deleted_at = now();
            $batch->deleted_by = auth()->id();
            $batch->delete_reason = $validated['reason'] ?? null;
            $batch->save();

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menghapus batch import resi.',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Batch import berhasil dihapus tanpa mengganggu data proses.',
            'detail' => 'Semua resi pada batch ini belum pernah masuk QC scan, scan packer, atau scan out. Resi dan detail SKU sudah dihapus dari database, dan picking list sudah disesuaikan.',
            'batch_code' => $batch->batch_code,
            'deleted_resis' => $deletedResis,
            'deleted_details' => $deletedDetails,
        ]);
    }

    public function destroyResi(Request $request, Resi $resi)
    {
        $hasPackerScan = PackerResiScan::where('resi_id', $resi->id)->exists();
        $hasScanOut = PackerScanOut::where('resi_id', $resi->id)->exists();
        $hasQcScan = QcScanResi::where('resi_id', $resi->id)->exists();

        if ($hasScanOut || $hasPackerScan || $hasQcScan) {
            return response()->json([
                'message' => 'Resi sudah diproses, tidak bisa dihapus.',
                'detail' => 'Hapus resi hanya diizinkan untuk resi yang belum masuk QC scan, scan packer, atau scan out.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $resi->load('details');
            $details = $resi->details;
            $deletedDetails = $details->count();

            if (($resi->status ?? 'active') !== 'canceled' && $details->isNotEmpty()) {
                $listDate = $resi->tanggal_upload?->format('Y-m-d') ?? now()->toDateString();
                $this->adjustPickingList($listDate, $details, -1);
            }

            $payload = [
                'id_pesanan' => $resi->id_pesanan,
                'no_resi' => $resi->no_resi,
                'deleted_details' => $deletedDetails,
            ];

            $resi->delete();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal menghapus resi.',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Resi berhasil dihapus.',
            'detail' => 'Resi belum terproses sudah dihapus dari database, dan picking list sudah disesuaikan bila diperlukan.',
            ...$payload,
        ]);
    }

    public function cancel(Request $request)
    {
        $validated = $this->validateResiActionRequest($request, true);
        $resi = $this->findResiForAction($validated);
        if (!$resi) {
            return response()->json([
                'message' => 'Resi tidak ditemukan.',
            ], 404);
        }

        if (($resi->status ?? 'active') === 'canceled') {
            return response()->json([
                'message' => 'Resi sudah dibatalkan sebelumnya.',
            ]);
        }

        DB::beginTransaction();
        try {
            $resi = Resi::whereKey($resi->id)->lockForUpdate()->firstOrFail();
            $details = ResiDetail::where('resi_id', $resi->id)->get(['sku', 'qty']);
            $rollbackSummary = $this->rollbackProcessedResiForCancel($resi, $details);

            $resi->status = 'canceled';
            $resi->canceled_at = now();
            $resi->canceled_by = auth()->id();
            $resi->cancel_reason = $validated['reason'] ?? null;
            $resi->uncanceled_at = null;
            $resi->uncanceled_by = null;
            $resi->save();

            $listDate = $resi->tanggal_upload?->format('Y-m-d') ?? now()->toDateString();
            if ($details->isNotEmpty()) {
                $this->adjustPickingList($listDate, $details, -1);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal membatalkan resi.',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Resi berhasil dibatalkan.',
            'detail' => $this->cancelRollbackDetail($rollbackSummary ?? []),
            'rollback' => $rollbackSummary ?? [],
        ]);
    }

    public function uncancel(Request $request)
    {
        $validated = $this->validateResiActionRequest($request, false);
        $resi = $this->findResiForAction($validated);
        if (!$resi) {
            return response()->json([
                'message' => 'Resi tidak ditemukan.',
            ], 404);
        }

        if (($resi->status ?? 'active') !== 'canceled') {
            return response()->json([
                'message' => 'Resi tidak dalam status cancel.',
            ], 422);
        }

        $hasPackerScan = PackerResiScan::where('resi_id', $resi->id)->exists();
        $hasScanOut = PackerScanOut::where('resi_id', $resi->id)->exists();
        $hasQcScan = QcScanResi::where('resi_id', $resi->id)->exists();
        if ($hasScanOut || $hasPackerScan || $hasQcScan) {
            return response()->json([
                'message' => 'Resi sudah memiliki proses lanjutan, batal cancel tidak diizinkan.',
            ], 422);
        }

        $details = ResiDetail::where('resi_id', $resi->id)->get(['sku', 'qty']);
        if ($details->isEmpty()) {
            return response()->json([
                'message' => 'Detail resi tidak ditemukan, batal cancel tidak dapat diproses.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            $resi->status = 'active';
            $resi->uncanceled_at = now();
            $resi->uncanceled_by = auth()->id();
            $resi->save();

            $listDate = $resi->tanggal_upload?->format('Y-m-d') ?? now()->toDateString();
            $this->adjustPickingList($listDate, $details, 1);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Gagal membatalkan status cancel resi.',
                'error' => $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => 'Status cancel resi berhasil dibatalkan.',
        ]);
    }

    private function rollbackProcessedResiForCancel(Resi $resi, $details): array
    {
        $summary = [
            'scan_out_deleted' => 0,
            'packer_scan_deleted' => 0,
            'qc_scan_deleted' => 0,
            'stock_mutations_rolled_back' => 0,
        ];

        $scanOuts = PackerScanOut::where('resi_id', $resi->id)
            ->lockForUpdate()
            ->get();

        foreach ($scanOuts as $scanOut) {
            $this->restoreScanOutTransit($scanOut, $details);
            $scanOut->delete();
            $summary['scan_out_deleted']++;
        }

        $summary['packer_scan_deleted'] = PackerResiScan::where('resi_id', $resi->id)
            ->lockForUpdate()
            ->delete();

        $qcScans = QcScanResi::with('items')
            ->where('resi_id', $resi->id)
            ->lockForUpdate()
            ->get();

        foreach ($qcScans as $qcScan) {
            $mutationCount = StockMutation::where('source_type', 'qc_resi')
                ->where('source_id', $qcScan->id)
                ->count();

            if ($mutationCount > 0) {
                StockService::rollbackBySource('qc_resi', $qcScan->id);
                StockMutation::where('source_type', 'qc_resi')
                    ->where('source_id', $qcScan->id)
                    ->delete();
                $summary['stock_mutations_rolled_back'] += $mutationCount;
            }

            $this->removeQcTransitForScan($qcScan);
            $qcScan->delete();
            $summary['qc_scan_deleted']++;
        }

        return $summary;
    }

    private function cancelRollbackDetail(array $summary): string
    {
        $scanOut = (int) ($summary['scan_out_deleted'] ?? 0);
        $packer = (int) ($summary['packer_scan_deleted'] ?? 0);
        $qc = (int) ($summary['qc_scan_deleted'] ?? 0);
        $mutations = (int) ($summary['stock_mutations_rolled_back'] ?? 0);

        if ($scanOut > 0) {
            return "Resi sudah scan out. Data scan out dihapus, stok transit dikembalikan, data scan packer/QC terkait dibersihkan, dan {$mutations} mutasi stok di-rollback.";
        }
        if ($packer > 0) {
            return 'Resi sudah scan packer. Data scan packer dibersihkan, data QC terkait dibersihkan, stok dikembalikan bila sudah ada mutasi, dan picking list disesuaikan.';
        }
        if ($qc > 0) {
            return "Resi sudah QC scan. Data QC scan dibersihkan, stok yang sempat keluar dikembalikan, dan {$mutations} mutasi stok di-rollback.";
        }

        return 'Resi belum QC scan. Status diubah menjadi cancel dan picking list dikurangi sesuai detail resi.';
    }

    private function restoreScanOutTransit(PackerScanOut $scanOut, $details): void
    {
        $scanDate = $scanOut->scan_date?->format('Y-m-d') ?? now()->toDateString();
        $skuTotals = $this->scanOutSkuTotals($details);

        foreach ($skuTotals as $sku => $qty) {
            $itemId = Item::whereRaw('LOWER(sku) = ?', [strtolower($sku)])->value('id');
            if (!$itemId || $qty <= 0) {
                continue;
            }

            $remainingToRestore = (int) $qty;
            $rows = QcTransitItem::where('item_id', $itemId)
                ->whereDate('transit_date', '<=', $scanDate)
                ->whereColumn('remaining_qty', '<', 'qty')
                ->orderBy('transit_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                if ($remainingToRestore <= 0) {
                    break;
                }

                $capacity = max(0, (int) $row->qty - (int) $row->remaining_qty);
                if ($capacity <= 0) {
                    continue;
                }

                $restore = min($capacity, $remainingToRestore);
                $row->remaining_qty += $restore;
                $row->save();
                $remainingToRestore -= $restore;
            }
        }
    }

    private function removeQcTransitForScan(QcScanResi $qcScan): void
    {
        $scanDate = $qcScan->scanned_at?->toDateString() ?? now()->toDateString();

        foreach ($qcScan->items as $itemRow) {
            $qty = (int) ($itemRow->scanned_qty ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $itemId = (int) ($itemRow->item_id ?: 0);
            if ($itemId <= 0 && !empty($itemRow->sku)) {
                $itemId = (int) Item::whereRaw('LOWER(sku) = ?', [strtolower((string) $itemRow->sku)])->value('id');
            }
            if ($itemId <= 0) {
                continue;
            }

            $transit = QcTransitItem::where('item_id', $itemId)
                ->whereDate('transit_date', $scanDate)
                ->lockForUpdate()
                ->first();

            if (!$transit) {
                continue;
            }

            $transit->qty = max(0, (int) $transit->qty - $qty);
            $transit->remaining_qty = max(0, (int) $transit->remaining_qty - $qty);

            if ($transit->qty <= 0 && $transit->remaining_qty <= 0) {
                $transit->delete();
            } else {
                if ($transit->remaining_qty > $transit->qty) {
                    $transit->remaining_qty = $transit->qty;
                }
                $transit->save();
            }
        }
    }

    private function scanOutSkuTotals($details): array
    {
        $exceptionLookup = PackerScanException::query()
            ->pluck('sku')
            ->map(fn ($sku) => strtolower(trim((string) $sku)))
            ->filter()
            ->flip()
            ->all();

        $totals = [];
        foreach ($details as $detail) {
            $sku = trim((string) ($detail['sku'] ?? $detail->sku ?? ''));
            $qty = (int) ($detail['qty'] ?? $detail->qty ?? 0);
            if ($sku === '' || $qty <= 0 || isset($exceptionLookup[strtolower($sku)])) {
                continue;
            }

            $totals[$sku] = ($totals[$sku] ?? 0) + $qty;
        }

        return $totals;
    }

    private function parseTanggalPesanan($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_numeric($raw)) {
            try {
                $dt = ExcelDate::excelToDateTimeObject($raw);
                return $dt->format('Y-m-d');
            } catch (\Throwable $e) {
                return null;
            }
        }
        try {
            return Carbon::parse($raw)->format('Y-m-d');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function generateBatchCode(): string
    {
        do {
            $code = 'RIB-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(4));
        } while (ResiImportBatch::where('batch_code', $code)->exists());

        return $code;
    }

    private function batchDeleteBlockers(ResiImportBatch $batch, array $resiIds): array
    {
        $resiIds = array_values(array_unique(array_map('intval', $resiIds)));
        $qcResiIds = empty($resiIds)
            ? []
            : QcScanResi::whereIn('resi_id', $resiIds)->pluck('resi_id')->map(fn ($id) => (int) $id)->all();
        $packerResiIds = empty($resiIds)
            ? []
            : PackerResiScan::whereIn('resi_id', $resiIds)->pluck('resi_id')->map(fn ($id) => (int) $id)->all();
        $scanOutResiIds = empty($resiIds)
            ? []
            : PackerScanOut::whereIn('resi_id', $resiIds)->pluck('resi_id')->map(fn ($id) => (int) $id)->all();

        $qcLookup = array_flip($qcResiIds);
        $packerLookup = array_flip($packerResiIds);
        $scanOutLookup = array_flip($scanOutResiIds);
        $resis = empty($resiIds)
            ? collect()
            : Resi::whereIn('id', $resiIds)->get(['id', 'id_pesanan', 'no_resi'])->keyBy('id');

        $blockers = [];
        foreach ($batch->items as $item) {
            $resiId = (int) ($item->resi_id ?? 0);
            $reasons = [];

            if (($item->action ?? 'created') !== 'created') {
                $reasons[] = 'Resi ini adalah update data lama, bukan resi baru dari batch ini.';
            }
            if ($resiId && isset($qcLookup[$resiId])) {
                $reasons[] = 'Sudah masuk QC scan.';
            }
            if ($resiId && isset($packerLookup[$resiId])) {
                $reasons[] = 'Sudah masuk scan packer.';
            }
            if ($resiId && isset($scanOutLookup[$resiId])) {
                $reasons[] = 'Sudah scan out.';
            }

            if (!empty($reasons)) {
                $resi = $resiId ? $resis->get($resiId) : null;
                $blockers[] = [
                    'resi_id' => $resiId ?: null,
                    'id_pesanan' => $resi?->id_pesanan ?? $item->id_pesanan,
                    'no_resi' => $resi?->no_resi ?? $item->no_resi,
                    'action' => $item->action,
                    'reasons' => $reasons,
                ];
            }
        }

        return $blockers;
    }

    private function adjustPickingList(string $date, $items, int $direction): void
    {
        $grouped = [];
        foreach ($items as $row) {
            $sku = trim((string) ($row['sku'] ?? $row->sku ?? ''));
            $qty = (int) ($row['qty'] ?? $row->qty ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $grouped[$sku] = ($grouped[$sku] ?? 0) + $qty;
        }

        foreach ($grouped as $sku => $qty) {
            $delta = $direction * $qty;
            $listRow = PickingList::where('list_date', $date)
                ->where('sku', $sku)
                ->lockForUpdate()
                ->first();

            $newQty = $listRow
                ? max(0, (int) $listRow->qty + $delta)
                : ($delta > 0 ? $delta : 0);
            $balances = $this->getPickingBalances($date, $sku, $newQty);

            if ($listRow) {
                $listRow->qty = $newQty;
                $listRow->remaining_qty = $balances['remaining'];
                if ($listRow->qty <= 0 && $listRow->remaining_qty <= 0) {
                    $listRow->delete();
                } else {
                    $listRow->save();
                }
            } elseif ($delta > 0) {
                PickingList::create([
                    'list_date' => $date,
                    'sku' => $sku,
                    'qty' => $delta,
                    'remaining_qty' => $balances['remaining'],
                ]);
            }
            $this->syncPickingException($date, $sku, $balances['exception']);
        }
    }

    private function getPickingBalances(string $date, string $sku, int $listQty): array
    {
        if ($listQty <= 0) {
            return [
                'remaining' => 0,
                'exception' => $this->getPickedQty($date, $sku),
            ];
        }

        $pickedQty = $this->getPickedQty($date, $sku);
        $remaining = $listQty - $pickedQty;
        if ($remaining < 0) {
            $remaining = 0;
        }
        $exception = $pickedQty - $listQty;
        if ($exception < 0) {
            $exception = 0;
        }

        return [
            'remaining' => $remaining,
            'exception' => $exception,
        ];
    }

    private function getPickedQty(string $date, string $sku): int
    {
        $itemId = Item::where('sku', $sku)->value('id');
        if (!$itemId) {
            return 0;
        }

        return (int) QcTransitItem::where('item_id', $itemId)
            ->where('transit_date', $date)
            ->value('qty');
    }

    private function syncPickingException(string $date, string $sku, int $exceptionQty): void
    {
        $exception = PickingListException::where('list_date', $date)
            ->where('sku', $sku)
            ->lockForUpdate()
            ->first();

        if ($exceptionQty > 0) {
            if ($exception) {
                $exception->qty = $exceptionQty;
                $exception->save();
            } else {
                PickingListException::create([
                    'list_date' => $date,
                    'sku' => $sku,
                    'qty' => $exceptionQty,
                ]);
            }
            return;
        }

        if ($exception) {
            $exception->delete();
        }
    }

    private function applySearch($query, string $search): void
    {
        if ($search === '') {
            return;
        }
        $query->where(function ($sub) use ($search) {
            $sub->where('no_resi', 'like', "%{$search}%")
                ->orWhere('id_pesanan', 'like', "%{$search}%")
                ->orWhere('catatan_pembeli', 'like', "%{$search}%")
                ->orWhereHas('kurir', function ($kurirQ) use ($search) {
                    $kurirQ->where('name', 'like', "%{$search}%");
                })
                ->orWhereHas('store', function ($storeQ) use ($search) {
                    $storeQ->where('name', 'like', "%{$search}%");
                })
                ->orWhereHas('details', function ($detailQ) use ($search) {
                    $detailQ->where('sku', 'like', "%{$search}%");
                });
        });
    }

    private function validateResiActionRequest(Request $request, bool $withReason = false): array
    {
        $rules = [
            'id_pesanan' => ['nullable', 'string', 'max:100', 'required_without:no_resi'],
            'no_resi' => ['nullable', 'string', 'max:100', 'required_without:id_pesanan'],
        ];

        if ($withReason) {
            $rules['reason'] = ['nullable', 'string', 'max:255'];
        }

        return $request->validate($rules);
    }

    private function findResiForAction(array $validated): ?Resi
    {
        $resiQuery = Resi::query();
        if (!empty($validated['id_pesanan'])) {
            $resiQuery->where('id_pesanan', trim((string) $validated['id_pesanan']));
        } else {
            $resiQuery->where('no_resi', trim((string) ($validated['no_resi'] ?? '')));
        }

        return $resiQuery->first();
    }

    private function applyStatusFilter($query, string $status): void
    {
        if ($status === '') {
            return;
        }

        $query->where('status', $status);
    }

    private function normalizeStatusFilter($status): string
    {
        $status = trim((string) $status);

        return in_array($status, ['active', 'canceled'], true) ? $status : '';
    }

    private function resolveDefaultKurirId(): ?int
    {
        $defaultName = 'Tidak ditemukan kurir';
        $existingId = Kurir::where('name', $defaultName)->value('id');
        if ($existingId) {
            return (int) $existingId;
        }

        $kurir = Kurir::create(['name' => $defaultName]);
        return $kurir->id;
    }

    /**
     * Map toko names in the file to store ids, matching existing stores case-insensitively
     * and creating the ones that do not exist yet (rolled back with the import on failure).
     *
     * @return array{0: array<string,int>, 1: array<int,string>} [ids by lowercase name, created names]
     */
    private function resolveStoreIds(array $groups): array
    {
        $names = collect($groups)
            ->pluck('toko')
            ->filter(fn ($name) => trim((string) $name) !== '')
            ->map(fn ($name) => trim((string) $name))
            ->unique(fn ($name) => mb_strtolower($name))
            ->values();
        if ($names->isEmpty()) {
            return [[], []];
        }

        $stores = Store::query()->get(['id', 'name'])->toBase()
            ->mapWithKeys(fn (Store $store) => [mb_strtolower(trim($store->name)) => (int) $store->id]);
        $created = [];
        foreach ($names as $name) {
            if (! $stores->has(mb_strtolower($name))) {
                $stores[mb_strtolower($name)] = (int) Store::create(['name' => $name])->id;
                $created[] = $name;
            }
        }

        return [$stores->only($names->map(fn ($name) => mb_strtolower($name))->all())->all(), $created];
    }

    private function resolveKurirId($rawName, ?int $defaultId): ?int
    {
        $name = trim((string) $rawName);
        if ($name === '') {
            return $defaultId;
        }

        $kurir = Kurir::firstOrCreate(['name' => $name]);
        return $kurir->id ?? $defaultId;
    }
}
