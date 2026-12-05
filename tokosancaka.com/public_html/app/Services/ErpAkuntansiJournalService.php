<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ErpAkuntansiJournalService
{
    /**
     * Memastikan 25 akun standar SAK EMKM tersedia untuk kode_toko tertentu.
     * Nama rekening bank utama diambil dari profil owner (tabel Pengguna).
     */
    public function ensureDefaultCoa(string $kodeToko, array $owner = []): void
    {
        $kodeToko = trim($kodeToko);
        if ($kodeToko === '') {
            throw new \InvalidArgumentException('kode_toko wajib diisi untuk menginisialisasi COA.');
        }

        $bankName = trim(
            (string) ($owner['bank_name'] ?? '')
            . ' '
            . (string) ($owner['bank_account_name'] ?? '')
            . ' '
            . (string) ($owner['bank_account_number'] ?? '')
        );
        $bankName = $bankName !== '' ? $bankName : 'Bank Utama';
        $prefixBank = stripos($bankName, 'bank') === 0 ? '' : 'Bank ';
        $namaBank = $prefixBank . $bankName;

        $accounts = [
            // 1xxx - ASET
            ['1101', 'Kas Tunai Toko', 'ASET', 'DEBIT', 0],
            ['1102', $namaBank, 'ASET', 'DEBIT', 0],
            ['1103', 'Piutang Usaha / QRIS & Payment Gateway', 'ASET', 'DEBIT', 0],
            ['1104', 'Persediaan Barang Dagang', 'ASET', 'DEBIT', 0],
            ['1105', 'PPN Masukan', 'ASET', 'DEBIT', 0],
            ['1106', 'Uang Muka / Sewa Dibayar Dimuka', 'ASET', 'DEBIT', 0],
            ['1201', 'Peralatan & Inventaris Toko', 'ASET', 'DEBIT', 0],
            ['1202', 'Akumulasi Penyusutan Aktiva', 'ASET', 'KREDIT', 0],
            // 2xxx - KEWAJIBAN
            ['2101', 'Hutang Dagang Supplier', 'KEWAJIBAN', 'KREDIT', 0],
            ['2102', 'Hutang Giro Mundur', 'KEWAJIBAN', 'KREDIT', 0],
            ['2103', 'PPN Keluaran', 'KEWAJIBAN', 'KREDIT', 0],
            ['2104', 'Hutang PPh 21 / PPh 23 / PPh Final', 'KEWAJIBAN', 'KREDIT', 0],
            ['2105', 'Hutang Gaji & Beban YMH Dibayar', 'KEWAJIBAN', 'KREDIT', 0],
            // 3xxx - MODAL
            ['3101', 'Modal Disetor Pemilik', 'MODAL', 'KREDIT', 0],
            ['3102', 'Prive / Penarikan Pemilik', 'MODAL', 'DEBIT', 0],
            ['3201', 'Laba Ditahan', 'MODAL', 'KREDIT', 0],
            // 4xxx - PENDAPATAN
            ['4101', 'Penjualan Barang Dagang (BKP)', 'PENDAPATAN', 'KREDIT', 0],
            ['4102', 'Penjualan Barang Non-Pajak (BTKP)', 'PENDAPATAN', 'KREDIT', 0],
            ['4103', 'Retur Penjualan', 'PENDAPATAN', 'DEBIT', 0],
            ['4201', 'Pendapatan Fee Jasa & Logistik', 'PENDAPATAN', 'KREDIT', 0],
            // 5xxx - HPP & BEBAN
            ['5101', 'Harga Pokok Penjualan (HPP)', 'BEBAN', 'DEBIT', 0],
            ['5102', 'Retur Pembelian', 'BEBAN', 'KREDIT', 0],
            ['5201', 'Beban Gaji & Penempatan Karyawan', 'BEBAN', 'DEBIT', 0],
            ['5202', 'Beban Royalti & Management Fee', 'BEBAN', 'DEBIT', 0],
            ['5203', 'Beban Administrasi Bank & Operasional', 'BEBAN', 'DEBIT', 0],
            ['5204', 'Beban Penyusutan & Amortisasi', 'BEBAN', 'DEBIT', 0],
        ];

        $now = now();
        $seeded = 0;

        foreach ($accounts as $a) {
            $exists = DB::table('akuntansi_akun')
                ->where('kode_toko', $kodeToko)
                ->where('kode_akun', $a[0])
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('akuntansi_akun')->insert([
                'kode_toko' => $kodeToko,
                'kode_akun' => $a[0],
                'nama_akun' => $a[1],
                'kategori' => $a[2],
                'saldo_normal' => $a[3],
                'saldo_awal' => $a[4],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $seeded++;
        }

        if ($seeded > 0) {
            Log::info('[AKUNTANSI_SERVICE] Seed akun COA SAK EMKM selesai', [
                'kode_toko' => $kodeToko,
                'jumlah' => $seeded,
                'total_target' => count($accounts),
                'bank_utama' => $bankName,
            ]);
        }

        // Pastikan nama rekening bank utama selalu mengikuti profil owner (tidak hardcode).
        DB::table('akuntansi_akun')
            ->where('kode_toko', $kodeToko)
            ->where('kode_akun', '1102')
            ->update([
                'nama_akun' => $namaBank,
                'updated_at' => $now,
            ]);
    }

    /**
     * Posting jurnal berpasangan secara idempoten (otomatis hapus & tulis ulang jika ref_kode sama).
     */
    public function postJournal(array $header, array $lines): int
    {
        $kodeToko = trim((string) ($header['kode_toko'] ?? ''));
        if ($kodeToko === '') {
            throw new \RuntimeException('kode_toko wajib diisi pada header jurnal.');
        }

        $periode = $header['periode'] ?? $this->currentPeriod();
        $this->ensureDefaultCoa($kodeToko, $header['owner'] ?? []);

        $kodeAkun = array_values(array_unique(array_map(
            fn ($line) => (string) ($line['kode_akun'] ?? ''),
            $lines
        )));

        foreach ($kodeAkun as $code) {
            if ($code === '') {
                throw new \RuntimeException('Setiap baris jurnal wajib memiliki kode_akun.');
            }
            $exists = DB::table('akuntansi_akun')
                ->where('kode_toko', $kodeToko)
                ->where('kode_akun', $code)
                ->exists();

            if (!$exists) {
                throw new \RuntimeException("Akun {$code} tidak ditemukan untuk kode_toko {$kodeToko}.");
            }
        }

        $totalDebit = round(array_sum(array_column($lines, 'debit')), 2);
        $totalKredit = round(array_sum(array_column($lines, 'kredit')), 2);

        if (abs($totalDebit - $totalKredit) > 1) {
            throw new \RuntimeException(
                "Jurnal tidak seimbang (Debit: {$totalDebit}, Kredit: {$totalKredit}) pada ref {$header['ref_kode']}"
            );
        }

        if (!empty($header['ref_kode'])) {
            DB::table('akuntansi_jurnal')
                ->where('kode_toko', $kodeToko)
                ->where('ref_kode', $header['ref_kode'])
                ->delete();
        }

        $noJurnal = $header['no_jurnal'] ?? ('JRN-' . date('YmdHis') . '-' . random_int(100, 999));

        $jurnalId = DB::table('akuntansi_jurnal')->insertGetId([
            'kode_toko' => $kodeToko,
            'periode' => $periode,
            'no_jurnal' => $noJurnal,
            'tanggal' => $header['tanggal'] ?? now()->toDateString(),
            'sumber_modul' => $header['sumber_modul'] ?? 'ERP',
            'ref_kode' => $header['ref_kode'] ?? null,
            'keterangan' => $header['keterangan'] ?? 'Posting Otomatis ERP',
            'total_debit' => $totalDebit,
            'total_kredit' => $totalKredit,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $detailRows = [];
        foreach ($lines as $line) {
            if (($line['debit'] ?? 0) == 0 && ($line['kredit'] ?? 0) == 0) {
                continue;
            }
            $detailRows[] = [
                'jurnal_id' => $jurnalId,
                'kode_akun' => $line['kode_akun'],
                'nama_akun' => $line['nama_akun'],
                'debit' => round((float) ($line['debit'] ?? 0), 2),
                'kredit' => round((float) ($line['kredit'] ?? 0), 2),
                'catatan' => $line['catatan'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if (!empty($detailRows)) {
            DB::table('akuntansi_jurnal_detail')->insert($detailRows);
        }

        Log::info('[AKUNTANSI_SERVICE] Jurnal berhasil diposting', [
            'jurnal_id' => $jurnalId,
            'ref_kode' => $header['ref_kode'] ?? null,
            'total' => $totalDebit,
        ]);

        return $jurnalId;
    }

    /**
     * Posting otomatis jurnal penjualan POS (P0-1).
     *
     * - Idempoten per order: pemanggilan ulang tidak membuat jurnal ganda.
     * - PPN 11% ditarik dari bagian penjualan kena pajak (11/111).
     * - HPP dicatat dari snapshot cost_price per item; jika ada item tanpa
     *   biaya modal, pasangan HPP/Persediaan tidak ditulis (bukan menebak).
     * - Perubahan/revisi membuat jurnal baru; pencatatan lama ditandai reversed.
     */
    public function postPosSale(int $orderId, ?string $reason = null): array
    {
        try {
            return DB::transaction(function () use ($orderId, $reason) {
                $order = DB::table('orders')->where('id', $orderId)->first();
                if (!$order) {
                    return ['success' => false, 'message' => 'Order POS tidak ditemukan.'];
                }
                if ((string) $order->status !== 'paid') {
                    return ['success' => false, 'message' => 'Order POS belum status paid.'];
                }

                $kodeToko = (string) $order->user_id;
                $latestSale = DB::table('akuntansi_journal')
                    ->where('kode_toko', $kodeToko)
                    ->where('source_type', 'POS')
                    ->where('source_id', (string) $orderId)
                    ->orderByDesc('revision')
                    ->first();

                if ($latestSale && $latestSale->status === 'posted') {
                    DB::table('orders')->where('id', $orderId)->update([
                        'journal_status' => 'posted',
                        'journal_id' => $latestSale->id,
                        'journal_revision' => (int) $latestSale->revision,
                        'journal_error' => null,
                        'posted_at' => $latestSale->posted_at ?? now(),
                        'updated_at' => now(),
                    ]);

                    return [
                        'success' => true,
                        'jurnal_id' => (int) $latestSale->id,
                        'revision' => (int) $latestSale->revision,
                        'message' => 'Jurnal POS sudah ada; order disinkronkan ulang (idempoten).',
                        'idempotent' => true,
                    ];
                }

                $items = DB::table('order_items')->where('order_id', $orderId)->get();
                if ($items->isEmpty()) {
                    throw new \RuntimeException('Order POS tidak memiliki item.');
                }

                $hasSnapshots = $items->every(function ($item) {
                    return array_key_exists('net_amount', (array) $item)
                        && $item->net_amount !== null
                        && $item->ppn_amount !== null;
                });

                $total = round((float) ($order->total_amount ?? 0), 2);

                if (!$hasSnapshots) {
                    $ppn = round((float) ($order->ppn_amount ?? 0), 2);
                    $taxableNet = round($total - $ppn, 2);
                    $nonTaxableNet = 0.0;
                    $hpp = 0.0;
                    $missingCost = true;
                } else {
                    $taxableNet = round((float) $items->where('taxable', 1)->sum('net_amount'), 2);
                    $nonTaxableNet = round((float) $items->where('taxable', 0)->sum('net_amount'), 2);
                    $ppn = round((float) $items->sum('ppn_amount'), 2);
                    $hpp = round((float) $items->sum(
                        fn ($item) => round((float) $item->cost_price * (int) $item->quantity, 2)
                    ), 2);
                    $missingCost = $items->where('quantity', '>', 0)->contains(
                        fn ($item) => (float) $item->cost_price <= 0
                    );
                }

                if (abs(($taxableNet + $nonTaxableNet) - $total) > 0.01) {
                    throw new \RuntimeException(
                        'Snapshot item tidak cocok dengan total order (net item '
                        .round($taxableNet + $nonTaxableNet, 2).', total '.$total.').'
                    );
                }
                if ($taxableNet - $ppn < -0.01) {
                    throw new \RuntimeException('PPN melebihi nilai penjualan kena pajak.');
                }

                $revenueTaxable = round($taxableNet - $ppn, 2);
                $revenueNonTaxable = round($nonTaxableNet, 2);
                $revision = max((int) ($order->journal_revision ?? 0), (int) ($latestSale?->revision ?? 0)) + 1;

                $tanggal = $order->created_at
                    ? date('Y-m-d', strtotime((string) $order->created_at))
                    : now()->toDateString();
                $periode = $this->periodLabel(new \DateTimeImmutable($tanggal));

                $paymentMethod = strtoupper(trim((string) ($order->payment_method ?? '')));
                if (str_contains($paymentMethod, 'KREDIT')
                    || str_contains($paymentMethod, 'TEMPO')
                    || str_contains($paymentMethod, 'BAYAR')) {
                    $assetAccount = '1103';
                    $assetLabel = 'Piutang Usaha / QRIS & Payment Gateway';
                } elseif (
                    str_contains($paymentMethod, 'QRIS')
                    || str_contains($paymentMethod, 'E-WALLET')
                    || str_contains($paymentMethod, 'EWALLET')
                    || str_contains($paymentMethod, 'TRANSFER')
                    || str_contains($paymentMethod, 'BANK')
                    || str_contains($paymentMethod, 'VA')
                ) {
                    $assetAccount = '1102';
                    $assetLabel = 'Bank Utama';
                } else {
                    $assetAccount = '1101';
                    $assetLabel = 'Kas Tunai Toko';
                }

                $lines = [];
                $lines[] = $this->posLine(
                    $assetAccount,
                    $assetLabel,
                    $total,
                    0,
                    'Penerimaan penjualan POS '.$order->invoice_number
                );

                if ($revenueTaxable > 0) {
                    $lines[] = $this->posLine(
                        '4101',
                        'Penjualan Barang Dagang (BKP)',
                        0,
                        $revenueTaxable,
                        'Penjualan POS '.$order->invoice_number
                    );
                }
                if ($revenueNonTaxable > 0) {
                    $lines[] = $this->posLine(
                        '4102',
                        'Penjualan Barang Non-Pajak (BTKP)',
                        0,
                        $revenueNonTaxable,
                        'Penjualan POS '.$order->invoice_number.' (BTKP)'
                    );
                }
                if ($ppn > 0) {
                    $lines[] = $this->posLine(
                        '2103',
                        'PPN Keluaran',
                        0,
                        $ppn,
                        'PPN 11% penjualan POS '.$order->invoice_number
                    );
                }
                if (!$missingCost && $hpp > 0) {
                    $lines[] = $this->posLine(
                        '5101',
                        'Harga Pokok Penjualan (HPP)',
                        $hpp,
                        0,
                        'HPP POS '.$order->invoice_number
                    );
                    $lines[] = $this->posLine(
                        '1104',
                        'Persediaan Barang Dagang',
                        0,
                        $hpp,
                        'Persediaan keluar POS '.$order->invoice_number
                    );
                }

                $header = [
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'tanggal' => $tanggal,
                    'sumber_modul' => 'POS',
                    'ref_kode' => 'POS-' . $orderId,
                    'keterangan' => 'Penjualan POS '.$order->invoice_number.' ('.($order->payment_method ?? '-').')',
                    'no_jurnal' => 'JRN-POS-' . $orderId . '-' . $revision,
                ];
                $meta = [
                    'source_type' => 'POS',
                    'source_id' => (string) $orderId,
                    'revision' => $revision,
                    'status' => 'posted',
                    'reverses_journal_id' => null,
                    'posted_by' => auth()->user()?->id ?? request()->user()?->id ?? null,
                    'posted_at' => now(),
                    'correlation_id' => $order->invoice_number,
                ];

                $jurnalId = $this->insertJournalInternal($header, $lines, $meta);

                DB::table('orders')->where('id', $orderId)->update([
                    'journal_status' => 'posted',
                    'journal_id' => $jurnalId,
                    'journal_revision' => $revision,
                    'journal_error' => null,
                    'posted_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->insertJournalAudit($order, $jurnalId, 'POST', $header, $lines, $meta, null, 'Posting otomatis POS.');

                return [
                    'success' => true,
                    'jurnal_id' => $jurnalId,
                    'revision' => $revision,
                    'message' => $missingCost
                        ? 'Jurnal POS terkirim; HPP tidak dicatat karena ada item tanpa biaya modal.'
                        : 'Jurnal POS berhasil diposting.',
                    'idempotent' => false,
                    'hpp_missing' => $missingCost,
                ];
            });
        } catch (\Throwable $e) {
            Log::error('[POS_AUTO_JOURNAL] Gagal posting jurnal POS', [
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);

            try {
                DB::table('orders')->where('id', $orderId)->update([
                    'journal_status' => 'failed',
                    'journal_error' => $e->getMessage(),
                    'updated_at' => now(),
                ]);
            } catch (\Throwable $ignored) {
                // jangan menutupi error asli
            }

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'idempotent' => false,
            ];
        }
    }

    /**
     * Membatalkan jurnal penjualan POS dengan jurnal reversal.
     * Jurnal asli ditandai 'reversed' sehingga otomatis hilang dari laporan.
     */
    public function reversePosSale(int $orderId, string $reason = 'Pembatalan transaksi POS'): array
    {
        try {
            return DB::transaction(function () use ($orderId, $reason) {
                $order = DB::table('orders')->where('id', $orderId)->first();
                if (!$order) {
                    return ['success' => false, 'message' => 'Order POS tidak ditemukan.'];
                }

                $kodeToko = (string) $order->user_id;
                $sale = DB::table('akuntansi_journal')
                    ->where('kode_toko', $kodeToko)
                    ->where('source_type', 'POS')
                    ->where('source_id', (string) $orderId)
                    ->where('status', 'posted')
                    ->orderByDesc('revision')
                    ->first();

                if (!$sale) {
                    return ['success' => false, 'message' => 'Tidak ada jurnal POS posted yang bisa dibatalkan.'];
                }

                $details = DB::table('akuntansi_jurnal_detail')
                    ->where('jurnal_id', $sale->id)
                    ->get();

                $reversalLines = $details->map(function ($detail) {
                    return [
                        'kode_akun' => $detail->kode_akun,
                        'nama_akun' => $detail->nama_akun,
                        'debit' => round((float) $detail->kredit, 2),
                        'kredit' => round((float) $detail->debit, 2),
                        'catatan' => 'Reversal: '.($detail->catatan ?? ''),
                    ];
                })->values()->all();

                $header = [
                    'kode_toko' => $kodeToko,
                    'periode' => $this->currentPeriod(),
                    'tanggal' => now()->toDateString(),
                    'sumber_modul' => 'POS_REVERSAL',
                    'ref_kode' => 'POS-' . $orderId . '-REV-' . $sale->revision,
                    'keterangan' => 'Reversal Penjualan POS ' . $order->invoice_number . ': ' . $reason,
                    'no_jurnal' => 'JRN-POS-REV-' . $sale->id,
                ];
                $meta = [
                    'source_type' => 'POS_REVERSAL',
                    'source_id' => (string) $sale->id,
                    'revision' => 1,
                    'status' => 'posted',
                    'reverses_journal_id' => (int) $sale->id,
                    'posted_by' => auth()->user()?->id ?? request()->user()?->id ?? null,
                    'posted_at' => now(),
                    'correlation_id' => $order->invoice_number,
                ];

                $reversalId = $this->insertJournalInternal($header, $reversalLines, $meta);

                DB::table('akuntansi_journal')->where('id', $sale->id)->update([
                    'status' => 'reversed',
                    'updated_at' => now(),
                ]);

                DB::table('orders')->where('id', $orderId)->update([
                    'journal_status' => 'reversed',
                    'journal_id' => $reversalId,
                    'reversed_at' => now(),
                    'journal_error' => null,
                    'updated_at' => now(),
                ]);

                $before = [
                    'jurnal_id' => (int) $sale->id,
                    'ref_kode' => $sale->ref_kode,
                    'lines' => $details->toArray(),
                ];

                $this->insertJournalAudit(
                    $order,
                    $reversalId,
                    'REVERSAL',
                    $header,
                    $reversalLines,
                    $meta,
                    $before,
                    $reason
                );

                return [
                    'success' => true,
                    'jurnal_id' => $reversalId,
                    'reversed_jurnal_id' => (int) $sale->id,
                    'message' => 'Pembatalan jurnal POS berhasil diposting.',
                    'idempotent' => false,
                ];
            });
        } catch (\Throwable $e) {
            Log::error('[POS_AUTO_JOURNAL] Gagal membatalkan jurnal POS', [
                'order_id' => $orderId,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $e->getMessage(),
                'idempotent' => false,
            ];
        }
    }

    private function posLine(
        string $kodeAkun,
        string $namaAkun,
        float $debit,
        float $kredit,
        string $catatan
    ): array {
        return [
            'kode_akun' => $kodeAkun,
            'nama_akun' => $namaAkun,
            'debit' => round($debit, 2),
            'kredit' => round($kredit, 2),
            'catatan' => $catatan,
        ];
    }

    /**
     * Insert header + detail jurnal dengan metadata idempotency/audit.
     * Validasi akun per tenant dan debit == kredit dilakukan di sini.
     */
    private function insertJournalInternal(array $header, array $lines, array $meta = []): int
    {
        $kodeToko = trim((string) ($header['kode_toko'] ?? ''));
        if ($kodeToko === '') {
            throw new \RuntimeException('kode_toko wajib diisi pada header jurnal.');
        }

        $this->ensureDefaultCoa($kodeToko, []);

        $kodeAkun = array_values(array_unique(array_map(
            fn ($line) => (string) ($line['kode_akun'] ?? ''),
            $lines
        )));

        foreach ($kodeAkun as $code) {
            if ($code === '') {
                throw new \RuntimeException('Setiap baris jurnal wajib memiliki kode_akun.');
            }
            if (!DB::table('akuntansi_akun')
                ->where('kode_toko', $kodeToko)
                ->where('kode_akun', $code)
                ->exists()) {
                throw new \RuntimeException("Akun {$code} tidak ditemukan untuk kode_toko {$kodeToko}.");
            }
        }

        $totalDebit = round(array_sum(array_map(fn ($line) => (float) ($line['debit'] ?? 0), $lines)), 2);
        $totalKredit = round(array_sum(array_map(fn ($line) => (float) ($line['kredit'] ?? 0), $lines)), 2);

        if (abs($totalDebit - $totalKredit) > 0.01) {
            throw new \RuntimeException(
                "Jurnal tidak seimbang (Debit: {$totalDebit}, Kredit: {$totalKredit}) pada ref "
                .($header['ref_kode'] ?? '-')
            );
        }

        $jurnalId = DB::table('akuntansi_jurnal')->insertGetId([
            'kode_toko' => $kodeToko,
            'periode' => $header['periode'] ?? $this->currentPeriod(),
            'no_jurnal' => $header['no_jurnal'] ?? ('JRN-' . date('YmdHis') . '-' . random_int(1000, 9999)),
            'tanggal' => $header['tanggal'] ?? now()->toDateString(),
            'sumber_modul' => $header['sumber_modul'] ?? 'POS',
            'ref_kode' => $header['ref_kode'] ?? null,
            'keterangan' => $header['keterangan'] ?? 'Posting Otomatis POS',
            'total_debit' => $totalDebit,
            'total_kredit' => $totalKredit,
            'source_type' => $meta['source_type'] ?? null,
            'source_id' => $meta['source_id'] ?? null,
            'revision' => (int) ($meta['revision'] ?? 0),
            'status' => $meta['status'] ?? 'posted',
            'reverses_journal_id' => $meta['reverses_journal_id'] ?? null,
            'posted_by' => $meta['posted_by'] ?? null,
            'posted_at' => $meta['posted_at'] ?? now(),
            'correlation_id' => $meta['correlation_id'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $detailRows = [];
        foreach ($lines as $line) {
            if ((float) ($line['debit'] ?? 0) == 0 && (float) ($line['kredit'] ?? 0) == 0) {
                continue;
            }
            $detailRows[] = [
                'jurnal_id' => $jurnalId,
                'kode_akun' => $line['kode_akun'],
                'nama_akun' => $line['nama_akun'],
                'debit' => round((float) ($line['debit'] ?? 0), 2),
                'kredit' => round((float) ($line['kredit'] ?? 0), 2),
                'catatan' => $line['catatan'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($detailRows !== []) {
            DB::table('akuntansi_jurnal_detail')->insert($detailRows);
        }

        return $jurnalId;
    }

    private function insertJournalAudit(
        object $order,
        int $jurnalId,
        string $action,
        array $header,
        array $lines,
        array $meta,
        ?array $before,
        ?string $reason = null
    ): void {
        $payload = [
            'header' => $header,
            'lines' => $lines,
            'total_debit' => round(array_sum(array_map(fn ($line) => (float) ($line['debit'] ?? 0), $lines)), 2),
            'total_kredit' => round(array_sum(array_map(fn ($line) => (float) ($line['kredit'] ?? 0), $lines)), 2),
        ];

        DB::table('akuntansi_journal_audit')->insert([
            'kode_toko' => (string) ($order->user_id ?? ''),
            'jurnal_id' => $jurnalId,
            'action' => $action,
            'source_type' => $meta['source_type'] ?? null,
            'source_id' => $meta['source_id'] ?? null,
            'revision' => (int) ($meta['revision'] ?? 0),
            'ref_kode' => $header['ref_kode'] ?? null,
            'before_json' => $before ? json_encode($before, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'after_json' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'user_id' => auth()->user()?->id ?? request()->user()?->id ?? null,
            'reason' => $reason,
            'ip_address' => request()->ip(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Auto-jurnal khusus Voucher Bank Keluar Lainnya (BKL).
     */
    public function syncBklVoucherJournal(array $voucher, array $items): void
    {
        $kodeToko = trim((string) ($voucher['kode_toko'] ?? ''));
        if ($kodeToko === '') {
            throw new \RuntimeException('kode_toko wajib tersedia pada voucher BKL.');
        }

        $totalKeluar = (float) ($voucher['total_jumlah'] ?? 0);
        if ($totalKeluar <= 0) {
            return;
        }

        $this->ensureDefaultCoa($kodeToko, $voucher['owner'] ?? []);

        $penerima = strtoupper($voucher['dibayarkan_kepada'] ?? '');
        $bankAc = strtoupper((string) ($voucher['bank_ac'] ?? 'BANK'));
        $periode = $voucher['periode'] ?? $this->currentPeriod();
        $akunBeban = match (true) {
            str_contains($penerima, 'KAS NEGARA') => ['2104', $this->accountName($kodeToko, '2104', 'Hutang PPh 21 / PPh 23 / PPh Final')],
            str_contains($penerima, 'MANFEE') || str_contains($penerima, 'ROYALTI') => ['5202', $this->accountName($kodeToko, '5202', 'Beban Royalti & Management Fee')],
            str_contains($penerima, 'ALFATH') || str_contains($penerima, 'SURPLUS') => ['3102', $this->accountName($kodeToko, '3102', 'Prive / Penarikan Pemilik')],
            default => ['5203', $this->accountName($kodeToko, '5203', 'Beban Administrasi Bank & Operasional')],
        };

        $lines = [];
        $totalPotonganPph = 0;

        foreach ($items as $it) {
            $rp = (float) ($it['rp'] ?? 0);
            if ($rp < 0) {
                // Item negatif seperti potongan PPh masuk ke Kredit Hutang PPh
                $totalPotonganPph += abs($rp);
            }
        }

        $grossDebit = $totalKeluar + $totalPotonganPph;
        $lines[] = [
            'kode_akun' => $akunBeban[0],
            'nama_akun' => $akunBeban[1],
            'debit' => $grossDebit,
            'kredit' => 0,
            'catatan' => "BKL #{$voucher['nomor']} - {$penerima}",
        ];

        if ($totalPotonganPph > 0) {
            $lines[] = [
                'kode_akun' => '2104',
                'nama_akun' => $this->accountName($kodeToko, '2104', 'Hutang PPh 21 / PPh 23 / PPh Final'),
                'debit' => 0,
                'kredit' => $totalPotonganPph,
                'catatan' => 'Potongan PPh BKL',
            ];
        }

        $lines[] = [
            'kode_akun' => '1102',
            'nama_akun' => $bankAc,
            'debit' => 0,
            'kredit' => $totalKeluar,
            'catatan' => $voucher['no_cek_giro'] ?? 'KLIK BCA',
        ];

        $this->postJournal([
            'kode_toko' => $kodeToko,
            'periode' => $periode,
            'tanggal' => now()->toDateString(),
            'sumber_modul' => 'BKL',
            'ref_kode' => 'BKL-' . ($voucher['id'] ?? $voucher['nomor']),
            'keterangan' => "BKL #{$voucher['nomor']} kepada {$penerima} ({$voucher['no_cek_giro']})",
            'owner' => $voucher['owner'] ?? [],
        ], $lines);
    }

    private function accountName(string $kodeToko, string $code, string $fallback): string
    {
        return (string) (DB::table('akuntansi_akun')
            ->where('kode_toko', $kodeToko)
            ->where('kode_akun', $code)
            ->value('nama_akun') ?? $fallback);
    }

    private function currentPeriod(): string
    {
        return $this->periodLabel(now());
    }

    private function periodLabel(\DateTimeInterface $date): string
    {
        $months = [
            'JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN',
            'JUL', 'AGS', 'SEP', 'OKT', 'NOV', 'DES',
        ];

        return $months[(int) $date->format('n') - 1] . '-' . $date->format('Y');
    }
}
