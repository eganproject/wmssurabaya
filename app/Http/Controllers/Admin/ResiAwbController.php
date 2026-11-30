<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ResiAwbTemplateExport;
use App\Http\Controllers\Controller;
use App\Imports\ResiAwbImport;
use App\Models\Resi;
use App\Support\Permission;
use App\Support\ResiStoreFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * "Input Resi" tab on the Import Resi page: orders imported without a tracking number (instant
 * orders) get their No Resi here, usually after QC. It only ever fills an empty no_resi on an
 * active order; SKU details, picking list, QC and stock are not touched.
 */
class ResiAwbController extends Controller
{
    private const MENU_ROUTE = 'admin.inventory.resi-import.index';

    public function data(Request $request)
    {
        $this->authorizeAction($request, 'view');
        $qcFilter = $this->normalizeQcFilter($request->input('qc_status'));
        $search = trim((string) $request->input('q', ''));
        $storeFilter = ResiStoreFilter::normalize($request->input('store_id'));

        $base = $this->pendingQuery();
        ResiStoreFilter::apply($base, $storeFilter);
        $counts = [
            'all' => (clone $base)->count(),
            'qc_done' => $this->applyQcFilter(clone $base, 'qc_done')->count(),
            'qc_pending' => $this->applyQcFilter(clone $base, 'qc_pending')->count(),
        ];

        $filtered = clone $base;
        $this->applyQcFilter($filtered, $qcFilter);
        if ($search !== '') {
            $filtered->where(function ($q) use ($search) {
                $q->where('id_pesanan', 'like', "%{$search}%")
                    ->orWhereHas('details', fn ($d) => $d->where('sku', 'like', "%{$search}%"))
                    ->orWhereHas('kurir', fn ($k) => $k->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('store', fn ($s) => $s->where('name', 'like', "%{$search}%"));
            });
        }
        $recordsFiltered = (clone $filtered)->count();

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        $query = $filtered
            ->with(['details:id,resi_id,sku,qty', 'kurir:id,name', 'store:id,name', 'qcScan:id,resi_id,status,completed_at'])
            ->orderBy('tanggal_upload')
            ->orderBy('id');
        if ($length > 0) {
            $query->skip($start)->take(min($length, 200));
        }

        $data = $query->get()->map(fn (Resi $resi) => $this->serialize($resi));

        return response()->json([
            'draw' => (int) $request->input('draw'),
            'recordsTotal' => $counts['all'],
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
            'counts' => $counts,
        ]);
    }

    public function update(Request $request, Resi $resi)
    {
        $this->authorizeAction($request, 'update');
        $validated = $request->validate([
            'no_resi' => ['required', 'string', 'max:100'],
        ], [
            'no_resi.required' => 'No resi wajib diisi.',
        ]);
        $noResi = trim($validated['no_resi']);
        if ($noResi === '') {
            throw ValidationException::withMessages(['no_resi' => 'No resi wajib diisi.']);
        }

        $result = DB::transaction(function () use ($resi, $noResi) {
            $locked = Resi::whereKey($resi->id)->lockForUpdate()->first();

            return $this->assign($locked, $noResi);
        });

        if ($result['status'] !== 'assigned') {
            return response()->json(['message' => $result['message']], 422);
        }

        return response()->json([
            'message' => "No resi {$noResi} tersimpan untuk ID Pesanan {$resi->id_pesanan}.",
        ]);
    }

    public function import(Request $request)
    {
        $this->authorizeAction($request, 'update');
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:5120'],
        ]);

        $import = new ResiAwbImport();
        Excel::import($import, $request->file('file'));
        if (empty($import->pairs) && empty($import->errors)) {
            throw ValidationException::withMessages([
                'file' => 'Tidak ada pasangan ID Pesanan dan No Resi yang terisi di file.',
            ]);
        }

        $assigned = 0;
        $unchanged = 0;
        $errors = $import->errors;
        // Each order is its own small transaction: a bad row is reported, the good ones are saved.
        foreach ($import->pairs as $pair) {
            $result = DB::transaction(function () use ($pair) {
                $matches = Resi::where('id_pesanan', $pair['id_pesanan'])->lockForUpdate()->get();
                if ($matches->isEmpty()) {
                    return ['status' => 'error', 'message' => 'ID Pesanan tidak ditemukan.'];
                }
                if ($matches->count() > 1) {
                    return ['status' => 'error', 'message' => 'ID Pesanan ini ada lebih dari satu, isi lewat tombol Input Resi.'];
                }

                return $this->assign($matches->first(), $pair['no_resi']);
            });

            if ($result['status'] === 'assigned') {
                $assigned++;
            } elseif ($result['status'] === 'unchanged') {
                $unchanged++;
            } else {
                $errors[] = [
                    'row' => $pair['row'],
                    'id_pesanan' => $pair['id_pesanan'],
                    'no_resi' => $pair['no_resi'],
                    'message' => $result['message'],
                ];
            }
        }
        usort($errors, fn ($a, $b) => $a['row'] <=> $b['row']);

        $parts = ["{$assigned} no resi tersimpan"];
        if ($unchanged > 0) {
            $parts[] = "{$unchanged} sudah sama sebelumnya";
        }
        if (! empty($errors)) {
            $parts[] = count($errors).' gagal';
        }
        if ($import->rowsWithoutResi > 0) {
            $parts[] = "{$import->rowsWithoutResi} baris tanpa no resi dilewati";
        }

        return response()->json([
            'message' => implode(', ', $parts).'.',
            'assigned' => $assigned,
            'unchanged' => $unchanged,
            'skipped_without_resi' => $import->rowsWithoutResi,
            'errors' => $errors,
        ]);
    }

    public function template(Request $request)
    {
        $this->authorizeAction($request, 'view');
        $query = $this->pendingQuery()
            ->with(['details:id,resi_id,sku,qty', 'kurir:id,name', 'store:id,name', 'qcScan:id,resi_id,status,completed_at'])
            ->orderBy('tanggal_upload')
            ->orderBy('id');
        ResiStoreFilter::apply($query, ResiStoreFilter::normalize($request->input('store_id')));
        $this->applyQcFilter($query, $this->normalizeQcFilter($request->input('qc_status')));

        $rows = $query->limit(5000)->get()->map(function (Resi $resi) {
            $row = $this->serialize($resi);

            return [
                $row['id_pesanan'],
                '',
                $row['toko'],
                $row['kurir'],
                $row['sku'],
                $row['tanggal_upload'],
                $row['qc_label'],
            ];
        })->all();

        return Excel::download(new ResiAwbTemplateExport($rows), 'input_resi_'.now()->format('Ymd_His').'.xlsx');
    }

    /**
     * @return array{status:string,message:string}
     */
    private function assign(?Resi $resi, string $noResi): array
    {
        if (! $resi) {
            return ['status' => 'error', 'message' => 'Pesanan tidak ditemukan.'];
        }
        if (($resi->status ?? 'active') === 'canceled') {
            return ['status' => 'error', 'message' => 'Pesanan sudah dibatalkan.'];
        }
        $current = trim((string) $resi->no_resi);
        if ($current === $noResi) {
            return ['status' => 'unchanged', 'message' => 'No resi sudah sama.'];
        }
        if ($current !== '') {
            return ['status' => 'error', 'message' => "Pesanan sudah punya no resi {$current}. No resi yang sudah terisi tidak diubah dari sini."];
        }

        $usedBy = Resi::where('no_resi', $noResi)->where('id', '<>', $resi->id)->value('id_pesanan');
        if ($usedBy !== null) {
            return ['status' => 'error', 'message' => "No resi {$noResi} sudah dipakai ID Pesanan {$usedBy}."];
        }

        $resi->no_resi = $noResi;
        $resi->save();

        return ['status' => 'assigned', 'message' => 'Tersimpan.'];
    }

    private function serialize(Resi $resi): array
    {
        $qcStatus = $resi->qcScan?->status;
        [$qcKey, $qcLabel] = match (true) {
            $qcStatus === 'completed' => ['qc_done', 'Sudah QC'],
            $qcStatus !== null => ['qc_progress', 'Sedang QC'],
            default => ['qc_pending', 'Belum QC'],
        };
        $sku = $resi->details
            ->groupBy('sku')
            ->map(fn ($items, $sku) => $sku.' ('.$items->sum('qty').')')
            ->values()
            ->implode(', ');

        return [
            'id' => $resi->id,
            'id_pesanan' => $resi->id_pesanan,
            'kurir' => $resi->kurir?->name ?? '-',
            'toko' => ResiStoreFilter::label($resi->store),
            'sku' => $sku !== '' ? $sku : '-',
            'tanggal_upload' => $resi->tanggal_upload?->format('Y-m-d') ?? '-',
            'qc_status' => $qcKey,
            'qc_label' => $qcLabel,
            'qc_completed_at' => $resi->qcScan?->completed_at?->format('Y-m-d H:i'),
        ];
    }

    private function pendingQuery(): Builder
    {
        return Resi::query()
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'canceled'))
            ->where(fn ($q) => $q->whereNull('no_resi')->orWhere('no_resi', ''));
    }

    private function applyQcFilter(Builder $query, string $filter): Builder
    {
        if ($filter === 'qc_done') {
            $query->whereHas('qcScan', fn ($q) => $q->where('status', 'completed'));
        } elseif ($filter === 'qc_pending') {
            $query->whereDoesntHave('qcScan', fn ($q) => $q->where('status', 'completed'));
        }

        return $query;
    }

    private function normalizeQcFilter($value): string
    {
        $value = trim((string) $value);

        return in_array($value, ['qc_done', 'qc_pending'], true) ? $value : '';
    }

    /**
     * These routes are named resi-import.awb.*, which the menu middleware does not map back to the
     * Import Resi menu, so the permission is checked here against that menu explicitly.
     */
    private function authorizeAction(Request $request, string $action): void
    {
        $user = $request->user();
        if ($user && ! Permission::can($user, self::MENU_ROUTE, $action)) {
            abort(403, $action === 'update'
                ? 'Anda tidak memiliki akses untuk mengisi no resi.'
                : 'Anda tidak memiliki akses ke halaman ini');
        }
    }
}
