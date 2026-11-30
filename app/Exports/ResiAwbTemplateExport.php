<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Template for filling tracking numbers in bulk, pre-filled with the orders that are still
 * waiting for one so the admin only types the No Resi column. Only ID Pesanan and No Resi are
 * read back; the other columns are there to help find the order.
 */
class ResiAwbTemplateExport extends DefaultValueBinder implements FromArray, WithHeadings, ShouldAutoSize, WithTitle, WithColumnFormatting, WithCustomValueBinder
{
    /** @param array<int,array<int,string>> $rows */
    public function __construct(private array $rows)
    {
    }

    public function headings(): array
    {
        return ['ID Pesanan', 'No Resi', 'Toko', 'Kurir', 'SKU', 'Tanggal Upload', 'Status QC'];
    }

    public function array(): array
    {
        return $this->rows ?: [['ORD-001', 'RESI001', 'Nama Toko', 'Grab', 'SKU-1 (1)', now()->toDateString(), 'Sudah QC']];
    }

    public function columnFormats(): array
    {
        // Keep long numeric IDs and tracking numbers as text so Excel does not round them.
        return [
            'A' => NumberFormat::FORMAT_TEXT,
            'B' => NumberFormat::FORMAT_TEXT,
        ];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (in_array($cell->getColumn(), ['A', 'B'], true) && $value !== null) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'Input Resi';
    }
}
