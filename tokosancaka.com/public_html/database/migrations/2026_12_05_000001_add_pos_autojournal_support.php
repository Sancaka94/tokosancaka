<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Tambahan untuk auto-jurnal POS yang idempotent dan bisa dibatalkan.
     *
     * Semua penambahan bersifat additif dan aman dijalankan ulang
     * (kolom yang sudah ada dilewati).
     */
    public function up(): void
    {
        // Di test, skema final dibuat langsung oleh PosAutoJournalTest agar
        // :memory: tidak terpaksa menjalankan migrasi sebelum tabel base ada.
        if (app()->environment('testing') && !Schema::hasTable('akuntansi_jurnal')) {
            return;
        }

        if (!Schema::hasTable('akuntansi_jurnal')) {
            throw new \RuntimeException(
                'Tabel akuntansi_jurnal belum ada. Jalankan instalasi/schema backend sebelum migrasi POS ini.'
            );
        }

        $ordersAdding = [];
        if (!Schema::hasColumn('orders', 'tax_amount')) {
            $ordersAdding['tax_amount'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('orders', 'ppn_amount')) {
            $ordersAdding['ppn_amount'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('orders', 'cost_total')) {
            $ordersAdding['cost_total'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('orders', 'journal_status')) {
            $ordersAdding['journal_status'] = fn (Blueprint $t) => $t->string('journal_status', 20)->default('none');
        }
        if (!Schema::hasColumn('orders', 'journal_id')) {
            $ordersAdding['journal_id'] = fn (Blueprint $t) => $t->unsignedBigInteger()->nullable();
        }
        if (!Schema::hasColumn('orders', 'journal_revision')) {
            $ordersAdding['journal_revision'] = fn (Blueprint $t) => $t->unsignedInteger()->default(0);
        }
        if (!Schema::hasColumn('orders', 'journal_error')) {
            $ordersAdding['journal_error'] = fn (Blueprint $t) => $t->text()->nullable();
        }
        if (!Schema::hasColumn('orders', 'posted_at')) {
            $ordersAdding['posted_at'] = fn (Blueprint $t) => $t->timestamp()->nullable();
        }
        if (!Schema::hasColumn('orders', 'reversed_at')) {
            $ordersAdding['reversed_at'] = fn (Blueprint $t) => $t->timestamp()->nullable();
        }
        if ($ordersAdding !== []) {
            Schema::table('orders', $ordersAdding);
            Log::info('[MIGRASI_POS] Kolom jurnal POS ditambahkan ke tabel orders', [
                'kolom' => array_keys($ordersAdding),
            ]);
        }

        $itemsAdding = [];
        if (!Schema::hasColumn('order_items', 'cost_price')) {
            $itemsAdding['cost_price'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('order_items', 'taxable')) {
            $itemsAdding['taxable'] = fn (Blueprint $t) => $t->boolean()->default(true);
        }
        if (!Schema::hasColumn('order_items', 'ppn_amount')) {
            $itemsAdding['ppn_amount'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('order_items', 'net_amount')) {
            $itemsAdding['net_amount'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if (!Schema::hasColumn('order_items', 'discount_allocated')) {
            $itemsAdding['discount_allocated'] = fn (Blueprint $t) => $t->decimal(15, 2)->nullable();
        }
        if ($itemsAdding !== []) {
            Schema::table('order_items', $itemsAdding);
            Log::info('[MIGRASI_POS] Kolom snapshot pajak/HPP ditambahkan ke order_items', [
                'kolom' => array_keys($itemsAdding),
            ]);
        }

        $journalAdding = [];
        if (!Schema::hasColumn('akuntansi_jurnal', 'source_type')) {
            $journalAdding['source_type'] = fn (Blueprint $t) => $t->string('source_type', 32)->nullable();
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'source_id')) {
            $journalAdding['source_id'] = fn (Blueprint $t) => $t->string('source_id', 64)->nullable();
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'revision')) {
            $journalAdding['revision'] = fn (Blueprint $t) => $t->unsignedInteger()->default(0);
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'status')) {
            $journalAdding['status'] = fn (Blueprint $t) => $t->string('status', 20)->default('posted');
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'reverses_journal_id')) {
            $journalAdding['reverses_journal_id'] = fn (Blueprint $t) => $t->unsignedBigInteger()->nullable();
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'posted_by')) {
            $journalAdding['posted_by'] = fn (Blueprint $t) => $t->string('posted_by', 100)->nullable();
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'posted_at')) {
            $journalAdding['posted_at'] = fn (Blueprint $t) => $t->timestamp()->nullable();
        }
        if (!Schema::hasColumn('akuntansi_jurnal', 'correlation_id')) {
            $journalAdding['correlation_id'] = fn (Blueprint $t) => $t->string('correlation_id', 64)->nullable();
        }
        if ($journalAdding !== []) {
            Schema::table('akuntansi_jurnal', $journalAdding);
        }

        // Idempotency per transaksi POS. Kolom source boleh NULL (jurnal lama),
        // dan MySQL mengizinkan banyak NULL pada unique index.
        try {
            $indexNames = collect(Schema::getIndexes('akuntansi_jurnal'))->pluck('name')->all();
            if (!in_array('akuntansi_journal_source_unique', $indexNames, true)) {
                Schema::table('akuntansi_jurnal', function (Blueprint $t) {
                    $t->unique(
                        ['kode_toko', 'source_type', 'source_id', 'revision'],
                        'akuntansi_journal_source_unique'
                    );
                });
            }
        } catch (\Throwable $e) {
            Log::warning('[MIGRASI_POS] Gagal membuat unique index source jurnal', [
                'message' => $e->getMessage(),
            ]);
        }

        if (!Schema::hasTable('akuntansi_journal_audit')) {
            Schema::create('akuntansi_journal_audit', function (Blueprint $table) {
                $table->id();
                $table->string('kode_toko', 50);
                $table->unsignedBigInteger('jurnal_id');
                $table->string('action', 20); // POST / REVERSAL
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
            Log::info('[MIGRASI_POS] Tabel akuntansi_journal_audit dibuat');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('akuntansi_journal_audit')) {
            Schema::drop('akuntansi_journal_audit');
        }

        if (Schema::hasTable('akuntansi_jurnal')) {
            Schema::table('akuntansi_jurnal', function (Blueprint $t) {
                $columns = [
                    'correlation_id', 'posted_at', 'posted_by', 'reverses_journal_id',
                    'status', 'revision', 'source_id', 'source_type',
                ];
                $existing = array_values(array_filter($columns, fn ($c) => Schema::hasColumn('akuntansi_jurnal', $c)));
                if ($existing !== []) {
                    $t->dropColumn($existing);
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $t) {
                $columns = [
                    'reversed_at', 'posted_at', 'journal_error', 'journal_revision',
                    'journal_id', 'journal_status', 'cost_total', 'ppn_amount', 'tax_amount',
                ];
                $existing = array_values(array_filter($columns, fn ($c) => Schema::hasColumn('orders', $c)));
                if ($existing !== []) {
                    $t->dropColumn($existing);
                }
            });
        }

        if (Schema::hasTable('order_items')) {
            Schema::table('order_items', function (Blueprint $t) {
                $columns = [
                    'discount_allocated', 'net_amount', 'ppn_amount', 'taxable', 'cost_price',
                ];
                $existing = array_values(array_filter($columns, fn ($c) => Schema::hasColumn('order_items', $c)));
                if ($existing !== []) {
                    $t->dropColumn($existing);
                }
            });
        }
    }
};