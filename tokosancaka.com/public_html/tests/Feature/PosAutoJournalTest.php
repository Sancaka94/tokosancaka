<?php

namespace Tests\Feature;

use App\Services\ErpAkuntansiJournalService;
use App\Services\PosAccountingCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Tests\TestCase;

class PosAutoJournalTest extends TestCase
{
    protected function setUp(): void
    {
        $testDb = __DIR__ . '/../../storage/testing.sqlite';
        @touch($testDb);

        parent::setUp();

        $this->resetTestSchema();
        $this->createBaseSchema();
        app(ErpAkuntansiJournalService::class)->ensureDefaultCoa('1', []);
    }

    private function resetTestSchema(): void
    {
        $this->schema()->dropIfExists('akuntansi_journal_audit');
        $this->schema()->dropIfExists('order_items');
        $this->schema()->dropIfExists('orders');
        $this->schema()->dropIfExists('akuntansi_journal_detail');
        $this->schema()->dropIfExists('akuntansi_journal');
        $this->schema()->dropIfExists('akuntansi_akun');
    }

    private function schema(): \Illuminate\Database\Schema\Builder
    {
        return DB::connection()->getSchemaBuilder();
    }

    private function createBaseSchema(): void
    {
        $this->schema()->create('akuntansi_akun', function (Blueprint $table) {
            $table->id();
            $table->string('kode_toko', 50);
            $table->string('kode_akun', 20);
            $table->string('nama_akun', 255);
            $table->string('kategori', 50);
            $table->string('saldo_normal', 10);
            $table->decimal('saldo_awal', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['kode_toko', 'kode_akun']);
        });

        $this->schema()->create('akuntansi_journal', function (Blueprint $table) {
            $table->id();
            $table->string('kode_toko', 50);
            $table->string('periode', 20);
            $table->string('no_jurnal', 100)->unique();
            $table->date('tanggal');
            $table->string('sumber_modul', 32)->default('ERP');
            $table->string('ref_kode', 100)->nullable();
            $table->text('keterangan')->nullable();
            $table->decimal('total_debit', 15, 2)->default(0);
            $table->decimal('total_kredit', 15, 2)->default(0);
            $table->string('source_type', 32)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->string('status', 20)->default('posted');
            $table->unsignedBigInteger('reverses_journal_id')->nullable();
            $table->string('posted_by', 100)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->timestamps();
            $table->unique(
                ['kode_toko', 'source_type', 'source_id', 'revision'],
                'akuntansi_journal_source_unique'
            );
        });

        $this->schema()->create('akuntansi_journal_detail', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jurnal_id')->constrained('akuntansi_journal')->cascadeOnDelete();
            $table->string('kode_akun', 20);
            $table->string('nama_akun', 255)->nullable();
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('kredit', 15, 2)->default(0);
            $table->text('catatan')->nullable();
            $table->timestamps();
        });

        $this->schema()->create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 100)->unique();
            $table->unsignedBigInteger('user_id');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('shipping_cost', 15, 2)->default(0);
            $table->string('shipping_method', 100)->nullable();
            $table->string('shipping_address', 255)->nullable();
            $table->string('customer_name', 150)->nullable();
            $table->string('promo_code', 50)->nullable();
            $table->decimal('total_amount', 15, 2)->default(0);
            $table->string('payment_method', 50)->nullable();
            $table->string('status', 50)->default('pending');
            $table->string('type', 50)->nullable();
            $table->decimal('tax_amount', 15, 2)->nullable();
            $table->decimal('ppn_amount', 15, 2)->nullable();
            $table->decimal('cost_total', 15, 2)->nullable();
            $table->string('journal_status', 20)->default('none');
            $table->unsignedBigInteger('journal_id')->nullable();
            $table->unsignedInteger('journal_revision')->default(0);
            $table->text('journal_error')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('payment_url')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->schema()->create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedInteger('quantity')->default(0);
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('cost_price', 15, 2)->nullable();
            $table->boolean('taxable')->default(true);
            $table->decimal('ppn_amount', 15, 2)->nullable();
            $table->decimal('net_amount', 15, 2)->nullable();
            $table->decimal('discount_allocated', 15, 2)->nullable();
        });

        $this->schema()->create('akuntansi_journal_audit', function (Blueprint $table) {
            $table->id();
            $table->string('kode_toko', 50);
            $table->unsignedBigInteger('jurnal_id');
            $table->string('action', 20);
            $table->string('source_type', 32)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->string('ref_kode', 100)->nullable();
            $table->text('before_json')->nullable();
            $table->text('after_json')->nullable();
            $table->string('user_id', 100)->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['kode_toko', 'jurnal_id'], 'akuntansi_audit_toko_jurnal_idx');
            $table->index(['source_type', 'source_id', 'revision'], 'akuntansi_audit_source_idx');
        });
    }

    private function createOrder(array $overrides = []): int
    {
        $subtotal = (float) ($overrides['subtotal'] ?? 220000);
        $discount = (float) ($overrides['discount'] ?? 0);
        $total = (float) ($overrides['total'] ?? ($subtotal - $discount));
        $ppn = (float) ($overrides['ppn'] ?? 0);
        $cost = (float) ($overrides['cost'] ?? 0);

        return DB::table('orders')->insertGetId([
            'invoice_number'   => 'POS-TEST-' . uniqid(),
            'user_id'          => 1,
            'subtotal'         => $subtotal,
            'discount_amount'  => $discount,
            'shipping_cost'    => 0,
            'shipping_method'  => 'Di Tempat (POS)',
            'customer_name'    => 'Pelanggan Test',
            'total_amount'     => $total,
            'payment_method'   => $overrides['payment'] ?? 'Tunai',
            'status'           => 'paid',
            'type'             => 'pos',
            'tax_amount'       => $ppn,
            'ppn_amount'       => $ppn,
            'cost_total'       => $cost,
            'journal_status'   => 'none',
            'journal_revision' => 0,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    private function addItem(int $orderId, array $item): void
    {
        DB::table('order_items')->insert([
            'order_id'            => $orderId,
            'product_id'          => $item['product_id'] ?? 1,
            'quantity'            => $item['qty'],
            'price'               => $item['price'],
            'cost_price'          => $item['cost_price'] ?? 0,
            'taxable'             => $item['taxable'] ?? true,
            'ppn_amount'          => $item['ppn_amount'] ?? 0,
            'net_amount'          => $item['net_amount'],
            'discount_allocated'  => $item['discount_allocated'] ?? 0,
        ]);
    }

    public function test_penjualan_pos_tersimpan_sebagai_jurnal_seimbang_dan_idempoten(): void
    {
        $orderId = $this->createOrder([
            'subtotal' => 220000,
            'total'    => 220000,
            'ppn'      => 21622,
            'cost'     => 100000,
        ]);
        $this->addItem($orderId, [
            'qty' => 2,
            'price' => 110000,
            'cost_price' => 50000,
            'taxable' => true,
            'ppn_amount' => 21622,
            'net_amount' => 220000,
        ]);

        $service = app(ErpAkuntansiJournalService::class);
        $result = $service->postPosSale($orderId);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(1, (int) $result['revision']);
        $this->assertSame(0, (int) ($result['hpp_missing'] ?? 0));

        $jurnal = DB::table('akuntansi_journal')->where('source_type', 'POS')->first();
        $this->assertNotNull($jurnal);
        $this->assertSame('POS-' . $orderId, $jurnal->ref_kode);
        $this->assertSame('POS', $jurnal->source_type);
        $this->assertSame((string) $orderId, $jurnal->source_id);
        $this->assertSame(1, (int) $jurnal->revision);
        $this->assertSame('posted', $jurnal->status);
        $this->assertEqualsWithDelta(320000, (float) $jurnal->total_debit, 0.01);
        $this->assertEqualsWithDelta(320000, (float) $jurnal->total_kredit, 0.01);

        $lines = DB::table('akuntansi_journal_detail')->where('jurnal_id', $jurnal->id)->get();
        $this->assertSame(5, $lines->count());
        $this->assertSame(198378, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '4101')->value('kredit'));
        $this->assertSame(21622, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '2103')->value('kredit'));
        $this->assertSame(100000, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '5101')->value('debit'));
        $this->assertSame(100000, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '1104')->value('kredit'));

        $order = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame('posted', $order->journal_status);
        $this->assertSame((int) $jurnal->id, (int) $order->journal_id);
        $this->assertSame(1, (int) $order->journal_revision);
        $this->assertSame(1, DB::table('akuntansi_journal_audit')->where('action', 'POST')->count());

        $second = $service->postPosSale($orderId);
        $this->assertTrue($second['success']);
        $this->assertTrue($second['idempotent']);
        $this->assertSame((int) $jurnal->id, (int) $second['jurnal_id']);
        $this->assertSame(1, DB::table('akuntansi_journal')->where('source_type', 'POS')->count());
    }

    public function test_penjualan_mixed_taxable_non_taxable_hanya_ppn_pada_bkp(): void
    {
        $orderId = $this->createOrder([
            'subtotal' => 100000,
            'total'    => 100000,
            'ppn'      => 7928,
            'cost'     => 0,
        ]);
        $this->addItem($orderId, [
            'qty' => 1,
            'price' => 80000,
            'cost_price' => 0,
            'taxable' => true,
            'ppn_amount' => 7928,
            'net_amount' => 80000,
        ]);
        $this->addItem($orderId, [
            'qty' => 1,
            'price' => 20000,
            'cost_price' => 0,
            'taxable' => false,
            'ppn_amount' => 0,
            'net_amount' => 20000,
        ]);

        $result = app(ErpAkuntansiJournalService::class)->postPosSale($orderId);
        $this->assertTrue($result['success'], $result['message']);

        $jurnal = DB::table('akuntansi_journal')->where('source_type', 'POS')->first();
        $this->assertSame(72072, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '4101')->value('kredit'));
        $this->assertSame(20000, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '4102')->value('kredit'));
        $this->assertSame(7928, (int) DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '2103')->value('kredit'));
        $this->assertSame(0, DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '5101')->count());
    }

    public function test_item_ada_biaya_nol_hanya_post_revenue_dan_balanced(): void
    {
        $orderId = $this->createOrder([
            'subtotal' => 50000,
            'total'    => 50000,
            'ppn'      => 0,
            'cost'     => 0,
        ]);
        $this->addItem($orderId, [
            'qty' => 1,
            'price' => 50000,
            'cost_price' => 0,
            'taxable' => true,
            'ppn_amount' => 0,
            'net_amount' => 50000,
        ]);

        $result = app(ErpAkuntansiJournalService::class)->postPosSale($orderId);
        $this->assertTrue($result['success'], $result['message']);
        $this->assertTrue($result['hpp_missing']);

        $jurnal = DB::table('akuntansi_journal')->where('source_type', 'POS')->first();
        $this->assertSame(0, DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '5101')->count());
        $this->assertSame(0, DB::table('akuntansi_journal_detail')
            ->where('jurnal_id', $jurnal->id)->where('kode_akun', '1104')->count());
        $this->assertEqualsWithDelta(50000, (float) $jurnal->total_debit, 0.01);
        $this->assertEqualsWithDelta(50000, (float) $jurnal->total_kredit, 0.01);
    }

    public function test_pembatalan_membuat_reversal_dan_menandai_jurnal_lama_reversed(): void
    {
        $orderId = $this->createOrder([
            'subtotal' => 100000,
            'total'    => 100000,
            'ppn'      => 9910,
            'cost'     => 40000,
        ]);
        $this->addItem($orderId, [
            'qty' => 1,
            'price' => 100000,
            'cost_price' => 40000,
            'taxable' => true,
            'ppn_amount' => 9910,
            'net_amount' => 100000,
        ]);

        $service = app(ErpAkuntansiJournalService::class);
        $post = $service->postPosSale($orderId);
        $this->assertTrue($post['success']);

        $reverse = $service->reversePosSale($orderId, 'Test pembatalan');
        $this->assertTrue($reverse['success'], $reverse['message']);

        $old = DB::table('akuntansi_journal')->where('source_type', 'POS')->first();
        $reversal = DB::table('akuntansi_journal')->where('source_type', 'POS_REVERSAL')->first();
        $this->assertNotNull($old);
        $this->assertNotNull($reversal);
        $this->assertSame('reversed', $old->status);
        $this->assertSame((int) $old->id, (int) $reversal->reverses_journal_id);
        $this->assertSame((int) $old->id, (int) $reverse['reversed_jurnal_id']);

        $oldLines = DB::table('akuntansi_journal_detail')->where('jurnal_id', $old->id)->get();
        $revLines = DB::table('akuntansi_journal_detail')->where('jurnal_id', $reversal->id)->get();
        $this->assertSame($oldLines->count(), $revLines->count());
        foreach ($oldLines as $line) {
            $mirror = $revLines->firstWhere('kode_akun', $line->kode_akun);
            $this->assertNotNull($mirror);
            $this->assertEqualsWithDelta((float) $line->kredit, (float) $mirror->debit, 0.01);
            $this->assertEqualsWithDelta((float) $line->debit, (float) $mirror->kredit, 0.01);
        }

        $order = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame('reversed', $order->journal_status);
        $this->assertSame((int) $reversal->id, (int) $order->journal_id);
        $this->assertSame(2, DB::table('akuntansi_journal_audit')->count());
    }

    public function test_kalkulator_ppn_dan_diskon(): void
    {
        $calc = (new PosAccountingCalculator())->calculate([
            ['id' => 1, 'qty' => 1, 'price' => 100000, 'taxable' => true, 'cost_price' => 40000],
            ['id' => 2, 'qty' => 1, 'price' => 50000, 'taxable' => false, 'cost_price' => 20000],
        ], 150000, 10000);

        $this->assertSame(140000, (int) $calc['total']);
        $this->assertSame(10000, (int) $calc['discount_amount']);
        $this->assertEqualsWithDelta(9249.25, (float) $calc['ppn'], 0.01);
        $this->assertEqualsWithDelta(130750.75, (float) $calc['revenue'], 0.01);
        $this->assertSame(60000, (int) $calc['cost_total']);
        $this->assertSame(10000, (int) array_sum(array_column($calc['items'], 'discount_allocated')));
        $this->assertSame(140000, (int) array_sum(array_column($calc['items'], 'net_amount')));
        $this->assertFalse($calc['missing_cost']);
    }
}