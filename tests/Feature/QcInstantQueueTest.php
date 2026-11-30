<?php

namespace Tests\Feature;

use App\Models\QcScanResi;
use App\Models\Resi;
use App\Models\ResiDetail;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QcInstantQueueTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['email_verified_at' => now()]);
    }

    private function makeResi(string $idPesanan, ?string $noResi = null, array $extra = []): Resi
    {
        $resi = Resi::create(array_merge([
            'id_pesanan' => $idPesanan,
            'no_resi' => $noResi,
            'tanggal_pesanan' => now()->toDateString(),
            'tanggal_upload' => now()->toDateString(),
            'uploader_id' => $this->user->id,
            'status' => 'active',
        ], $extra));
        ResiDetail::create(['resi_id' => $resi->id, 'sku' => 'SKU-A', 'qty' => 2]);

        return $resi;
    }

    private function qc(Resi $resi, string $status, ?User $by = null): void
    {
        $by ??= $this->user;
        QcScanResi::create([
            'resi_id' => $resi->id,
            'status' => $status,
            'scanned_by' => $by->id,
            'scanned_at' => now(),
            'completed_at' => $status === 'completed' ? now() : null,
            'completed_by' => $status === 'completed' ? $by->id : null,
        ]);
    }

    public function test_queue_lists_instant_orders_waiting_for_qc(): void
    {
        $store = Store::create(['name' => 'Media Gudang Acc - Surabaya']);
        $waiting = $this->makeResi('587473315656664407', null, ['store_id' => $store->id]);
        $mine = $this->makeResi('INST-MINE');
        $this->qc($mine, 'in_progress');
        $other = User::factory()->create(['name' => 'Budi']);
        $theirs = $this->makeResi('INST-OTHER');
        $this->qc($theirs, 'in_progress', $other);
        $done = $this->makeResi('INST-DONE');
        $this->qc($done, 'completed');

        $this->makeResi('REG-1', 'JNE001');                     // regular order: has a tracking number
        $this->makeResi('INST-CANCEL', null, ['status' => 'canceled']);
        $this->makeResi('INST-OLD', null, ['tanggal_upload' => now()->subDays(10)->toDateString()]);

        $response = $this->actingAs($this->user)
            ->getJson(route('qc.instant-queue'))
            ->assertOk()
            ->assertJsonPath('waiting_resi', 1)
            ->assertJsonCount(3, 'data');

        $this->assertSame(['587473315656664407', 'INST-MINE', 'INST-OTHER'], collect($response->json('data'))->pluck('id_pesanan')->all());
        $rows = collect($response->json('data'))->keyBy('id_pesanan');
        $this->assertSame('Media Gudang Acc - Surabaya', $rows['587473315656664407']['toko']);
        $this->assertSame('SKU-A (2)', $rows['587473315656664407']['sku']);
        $this->assertNull($rows['587473315656664407']['in_progress_by']);
        $this->assertTrue($rows['INST-MINE']['mine']);
        $this->assertSame('Budi', $rows['INST-OTHER']['in_progress_by']);
        $this->assertFalse($rows['INST-OTHER']['mine']);
    }

    public function test_instant_order_is_found_by_id_pesanan_for_qc(): void
    {
        $resi = $this->makeResi('261130MK4HAHWT');

        $this->actingAs($this->user)
            ->getJson(route('qc.resi-lookup', ['type' => 'id_pesanan', 'code' => '261130MK4HAHWT']))
            ->assertOk()
            ->assertJsonPath('resi.id', $resi->id)
            ->assertJsonPath('resi.no_resi', null);
    }

    public function test_qc_pages_render_both_tabs(): void
    {
        $this->actingAs($this->user)
            ->get(route('admin.outbound.qc-scan.index'))
            ->assertOk()
            ->assertSee('Resi Reguler')
            ->assertSee('Pesanan Instan')
            ->assertSee('Antrean Pesanan Instan')
            ->assertSee('qc\/instant-queue', false);

        $this->actingAs($this->user)
            ->get(route('picker.index'))
            ->assertOk()
            ->assertSee('Resi Reguler')
            ->assertSee('Antrean Pesanan Instan')
            ->assertSee('qc\/instant-queue', false);
    }
}
