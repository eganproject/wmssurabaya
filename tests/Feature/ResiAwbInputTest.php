<?php

namespace Tests\Feature;

use App\Models\PickingList;
use App\Models\QcScanResi;
use App\Models\Resi;
use App\Models\ResiDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ResiAwbInputTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    private function xlsx(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                // Write as text, the way marketplace exports store long order ids.
                $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, is_int($value)
                    ? \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC
                    : \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'resi-awb-').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'file.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function makeResi(string $idPesanan, ?string $noResi = null, string $status = 'active'): Resi
    {
        $resi = Resi::create([
            'id_pesanan' => $idPesanan,
            'no_resi' => $noResi,
            'tanggal_pesanan' => now()->toDateString(),
            'tanggal_upload' => now()->toDateString(),
            'uploader_id' => $this->user->id,
            'status' => $status,
        ]);
        ResiDetail::create(['resi_id' => $resi->id, 'sku' => 'SKU-A', 'qty' => 2]);

        return $resi;
    }

    private function completeQc(Resi $resi): void
    {
        QcScanResi::create([
            'resi_id' => $resi->id,
            'status' => 'completed',
            'scanned_by' => $this->user->id,
            'scanned_at' => now(),
            'completed_at' => now(),
            'completed_by' => $this->user->id,
        ]);
    }

    public function test_instant_packing_list_without_tanggal_pembuatan_imports_without_resi(): void
    {
        // No stores exist yet: the toko from the file is created on the fly.
        $resp = $this->actingAs($this->user)->postJson(route('admin.inventory.resi-import.import'), [
            'file' => $this->xlsx([
                ['NO.', 'ID Pesanan', 'Status', 'SKU', 'MSKU', 'Jumlah', 'Nama Toko', 'Kurir', 'AWB/No. Tracking', 'Kirim Sebelum', 'Metode Pengiriman'],
                [1, '587473315656664407', 'Lunas', 'TRIP1', 'TRIP1', 10, 'Media Gudang Acc - Surabaya', 'Grab', '', '28-11-2026 10:48', 'Instant'],
                [2, '261130MK4HAHWT', 'Lunas', 'FRAM17', 'FRAM17', 2, 'Media Gudang Acc - Surabaya', 'SPX Instant', '', '', ''],
            ]),
        ]);
        $resp->assertOk();
        $first = Resi::where('id_pesanan', '587473315656664407')->with('details', 'kurir', 'store')->firstOrFail();
        $this->assertNull($first->no_resi);
        $this->assertSame('2026-11-28', $first->tanggal_pesanan->format('Y-m-d'));
        $this->assertSame('Grab', $first->kurir->name);
        $this->assertSame('Media Gudang Acc - Surabaya', $first->store->name);
        $this->assertSame(10, (int) $first->details->firstWhere('sku', 'TRIP1')->qty);

        // No Kirim Sebelum either: the upload date is used.
        $second = Resi::where('id_pesanan', '261130MK4HAHWT')->firstOrFail();
        $this->assertSame(now()->toDateString(), $second->tanggal_pesanan->format('Y-m-d'));
        $this->assertSame(2, (int) PickingList::whereDate('list_date', now()->toDateString())->where('sku', 'FRAM17')->value('qty'));
    }

    public function test_file_with_tanggal_pembuatan_column_still_requires_it_per_row(): void
    {
        $this->actingAs($this->user)->postJson(route('admin.inventory.resi-import.import'), [
            'file' => $this->xlsx([
                ['ID Pesanan', 'SKU', 'Jumlah', 'Tanggal Pembuatan'],
                ['ORD-1', 'SKU-A', 1, ''],
            ]),
        ])->assertStatus(422)->assertJsonPath('errors.file.0', 'Baris 2: ID Pesanan, SKU, dan Tanggal Pembuatan wajib diisi');

        $this->assertSame(0, Resi::count());
    }

    public function test_pending_list_shows_active_orders_without_resi_filtered_by_qc(): void
    {
        $done = $this->makeResi('ORD-DONE');
        $this->completeQc($done);
        $this->makeResi('ORD-NEW');
        $this->makeResi('ORD-HAS', 'RESI-HAS');
        $this->makeResi('ORD-CANCEL', null, 'canceled');

        $this->actingAs($this->user)
            ->getJson(route('admin.inventory.resi-import.awb.data', ['qc_status' => 'qc_done']))
            ->assertOk()
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.id_pesanan', 'ORD-DONE')
            ->assertJsonPath('data.0.qc_status', 'qc_done')
            ->assertJsonPath('counts.qc_done', 1)
            ->assertJsonPath('counts.qc_pending', 1)
            ->assertJsonPath('counts.all', 2);
    }

    public function test_single_input_fills_only_empty_resi_and_keeps_details(): void
    {
        $resi = $this->makeResi('ORD-1');
        $this->completeQc($resi);
        $this->makeResi('ORD-2', 'RESI-TAKEN');

        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.resi-import.awb.update', $resi), ['no_resi' => 'RESI-TAKEN'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'No resi RESI-TAKEN sudah dipakai ID Pesanan ORD-2.');

        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.resi-import.awb.update', $resi), ['no_resi' => ' SPXID001 '])
            ->assertOk();

        $resi->refresh();
        $this->assertSame('SPXID001', $resi->no_resi);
        $this->assertSame(1, ResiDetail::where('resi_id', $resi->id)->count());
        $this->assertSame('completed', QcScanResi::where('resi_id', $resi->id)->value('status'));

        // An existing number is never overwritten from this tab.
        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.resi-import.awb.update', $resi), ['no_resi' => 'SPXID999'])
            ->assertStatus(422);
        $this->assertSame('SPXID001', $resi->fresh()->no_resi);
    }

    public function test_single_input_rejects_canceled_order(): void
    {
        $resi = $this->makeResi('ORD-C', null, 'canceled');

        $this->actingAs($this->user)
            ->postJson(route('admin.inventory.resi-import.awb.update', $resi), ['no_resi' => 'R1'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pesanan sudah dibatalkan.');
        $this->assertNull($resi->fresh()->no_resi);
    }

    public function test_bulk_upload_applies_valid_rows_and_reports_the_rest(): void
    {
        $this->makeResi('587473315656664407');
        $this->makeResi('ORD-B');
        $this->makeResi('ORD-C', 'OLD-C');
        $this->makeResi('ORD-D');
        $this->makeResi('ORD-E', 'DUP-1');

        $response = $this->actingAs($this->user)->postJson(route('admin.inventory.resi-import.awb.import'), [
            'file' => $this->xlsx([
                ['ID Pesanan', 'SKU', 'AWB/No. Tracking'],
                ['587473315656664407', 'TRIP1', 'GRAB-1'],
                ['587473315656664407', 'TRIP2', 'GRAB-1'],
                ['ORD-B', 'SKU', ''],
                ['ORD-C', 'SKU', 'NEW-C'],
                ['ORD-D', 'SKU', 'DUP-1'],
                ['ORD-X', 'SKU', 'R-X'],
            ]),
        ])->assertOk();

        $response->assertJsonPath('assigned', 1)
            ->assertJsonPath('skipped_without_resi', 1)
            ->assertJsonCount(3, 'errors');

        $this->assertSame('GRAB-1', Resi::where('id_pesanan', '587473315656664407')->value('no_resi'));
        $this->assertNull(Resi::where('id_pesanan', 'ORD-B')->value('no_resi'));
        $this->assertSame('OLD-C', Resi::where('id_pesanan', 'ORD-C')->value('no_resi'));
        $this->assertNull(Resi::where('id_pesanan', 'ORD-D')->value('no_resi'));
    }

    public function test_bulk_upload_rejects_order_listed_with_two_numbers(): void
    {
        $this->makeResi('ORD-1');

        $this->actingAs($this->user)->postJson(route('admin.inventory.resi-import.awb.import'), [
            'file' => $this->xlsx([
                ['ID Pesanan', 'No Resi'],
                ['ORD-1', 'R-1'],
                ['ORD-1', 'R-2'],
            ]),
        ])->assertOk()->assertJsonPath('assigned', 0)->assertJsonCount(1, 'errors');

        $this->assertNull(Resi::where('id_pesanan', 'ORD-1')->value('no_resi'));
    }

    public function test_template_lists_pending_orders(): void
    {
        $resi = $this->makeResi('587473315656664407');
        $this->completeQc($resi);

        $response = $this->actingAs($this->user)
            ->get(route('admin.inventory.resi-import.awb.template', ['qc_status' => 'qc_done']))
            ->assertOk();

        $path = tempnam(sys_get_temp_dir(), 'awb-tpl-').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $this->assertSame('ID Pesanan', $sheet->getCell('A1')->getValue());
        $this->assertSame('587473315656664407', (string) $sheet->getCell('A2')->getValue());
    }

    public function test_import_page_renders_tabs(): void
    {
        $this->actingAs($this->user)
            ->get(route('admin.inventory.resi-import.index'))
            ->assertOk()
            ->assertSee('Daftar Resi')
            ->assertSee('Batch Import')
            ->assertSee('Input Resi')
            ->assertSee('Pesanan Menunggu No Resi');
    }
}
