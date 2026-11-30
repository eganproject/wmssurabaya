<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Reads ID Pesanan + No Resi pairs for filling tracking numbers after QC (instant orders).
 *
 * Accepts the simple two-column template as well as the marketplace packing list itself once the
 * AWB is filled in: one order may span several rows (one per SKU), so rows are collapsed per
 * ID Pesanan, and rows without a tracking number are counted and ignored.
 */
class ResiAwbImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
{
    /** @var array<string,array{id_pesanan:string,no_resi:string,row:int}> */
    public array $pairs = [];

    /** @var array<int,array{row:int,id_pesanan:string,no_resi:string,message:string}> */
    public array $errors = [];

    public int $rowsWithoutResi = 0;

    public function collection(Collection $rows)
    {
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['file' => 'File kosong']);
        }

        $headers = array_map(
            fn ($h) => $this->normalizeKey((string) $h),
            array_keys($rows->first()?->toArray() ?? [])
        );
        if (! in_array('id_pesanan', $headers, true) || ! in_array('no_resi', $headers, true)) {
            $detected = implode(', ', array_filter($headers));
            throw ValidationException::withMessages([
                'file' => 'Header wajib: ID Pesanan dan No Resi (atau AWB/No. Tracking) di baris pertama. '
                    .($detected !== '' ? 'Header terdeteksi: '.$detected : ''),
            ]);
        }

        $rowIndex = 1;
        $previousId = '';
        foreach ($rows as $row) {
            $rowIndex++;
            $data = [];
            foreach (($row instanceof Collection ? $row->toArray() : (array) $row) as $key => $value) {
                $normKey = $this->normalizeKey((string) $key);
                if ($normKey !== '') {
                    $data[$normKey] = $value;
                }
            }

            $idPesanan = $this->cleanCode($data['id_pesanan'] ?? '');
            $noResi = $this->cleanCode($data['no_resi'] ?? '');
            // Merged ID Pesanan cells (multi-SKU orders) read as empty after the first row.
            if ($idPesanan === '') {
                $idPesanan = $previousId;
            }
            $previousId = $idPesanan;

            if ($idPesanan === '') {
                if ($noResi !== '') {
                    $this->errors[] = $this->error($rowIndex, '', $noResi, 'ID Pesanan kosong.');
                }
                continue;
            }
            if ($noResi === '') {
                $this->rowsWithoutResi++;
                continue;
            }
            if (mb_strlen($noResi) > 100) {
                $this->errors[] = $this->error($rowIndex, $idPesanan, $noResi, 'No resi terlalu panjang (maks 100 karakter).');
                continue;
            }

            if (isset($this->pairs[$idPesanan])) {
                if ($this->pairs[$idPesanan]['no_resi'] !== $noResi) {
                    $this->errors[] = $this->error($rowIndex, $idPesanan, $noResi, 'ID Pesanan muncul dengan no resi berbeda di file ('.$this->pairs[$idPesanan]['no_resi'].').');
                    $this->pairs[$idPesanan]['conflict'] = true;
                }
                continue;
            }

            $this->pairs[$idPesanan] = [
                'id_pesanan' => $idPesanan,
                'no_resi' => $noResi,
                'row' => $rowIndex,
            ];
        }

        // An order listed twice with different numbers is ambiguous: apply neither.
        $this->pairs = array_filter($this->pairs, fn ($pair) => empty($pair['conflict']));
    }

    private function error(int $row, string $idPesanan, string $noResi, string $message): array
    {
        return [
            'row' => $row,
            'id_pesanan' => $idPesanan,
            'no_resi' => $noResi,
            'message' => $message,
        ];
    }

    private function cleanCode($raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (is_float($raw) && floor($raw) === $raw) {
            $raw = number_format($raw, 0, '', '');
        }

        return trim((string) $raw);
    }

    private function normalizeKey(string $key): string
    {
        $key = trim(ltrim($key, "\xEF\xBB\xBF"));
        if ($key === '') {
            return '';
        }
        $key = mb_strtolower($key);
        $key = preg_replace('/[^\p{L}\p{N}]+/u', '_', $key);
        $key = trim($key, '_');
        if (in_array($key, ['id_pesanan', 'order_id', 'no_pesanan', 'nomor_pesanan'], true)) {
            return 'id_pesanan';
        }
        if (in_array($key, ['no_resi', 'nomor_resi', 'resi', 'awb', 'awb_no_tracking', 'awbno_tracking', 'no_tracking', 'tracking_number', 'no_awb'], true)) {
            return 'no_resi';
        }

        return $key;
    }
}
