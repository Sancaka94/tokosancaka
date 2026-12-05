<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ErpAkuntansiJournalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ErpController extends Controller
{
    public function __construct(
        protected ErpAkuntansiJournalService $journalService
    ) {}

    /**
     * Endpoint utama sinkronisasi batch offline-to-online dari erpEngine.ts (syncPendingErpQueue).
     * POST /api/mobile/erp/sync-batch
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $items = $request->input('queue', $request->input('items', []));
        Log::info('[ERP_API] Menerima sync-batch', ['count' => count($items)]);

        $syncedIds = [];
        $errors = [];

        DB::beginTransaction();
        try {
            foreach ($items as $entry) {
                $queueId = $entry['id'] ?? null;
                $entity = strtoupper($entry['entity'] ?? '');
                $action = strtoupper($entry['action'] ?? 'UPSERT');
                $payload = is_string($entry['payload'] ?? null)
                    ? json_decode($entry['payload'], true)
                    : ($entry['payload'] ?? []);

                try {
                    $this->dispatchEntitySync($entity, $action, $payload);
                    if ($queueId !== null) {
                        $syncedIds[] = $queueId;
                    }
                } catch (\Throwable $e) {
                    Log::error('[ERP_API] Gagal proses item queue', [
                        'queue_id' => $queueId,
                        'entity' => $entity,
                        'error' => $e->getMessage(),
                    ]);
                    $errors[] = [
                        'id' => $queueId,
                        'entity' => $entity,
                        'message' => $e->getMessage(),
                    ];
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal transaksi sync-batch: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'synced_ids' => $syncedIds,
            'errors' => $errors,
        ]);
    }

    protected function dispatchEntitySync(string $entity, string $action, array $payload): void
    {
        $clientId = $payload['id'] ?? $payload['client_id'] ?? null;

        if ($action === 'DELETE' && $clientId) {
            $tableMap = [
                'BKL' => 'erp_bkl_vouchers',
                'RD_PEMBELIAN' => 'erp_rd_pembelian',
                'RD_RETUR' => 'erp_rd_retur',
                'RD_PENJUALAN' => 'erp_rd_penjualan_kasir',
                'RD_PERSEDIAAN' => 'erp_rd_persediaan',
                'HUTANG' => 'erp_hutang',
                'KARYAWAN' => 'erp_karyawan',
                'ROYALTI' => 'erp_royalti',
                'AKTIVA' => 'erp_aktiva',
                'MUTASI_BANK' => 'erp_mutasi_bank',
            ];
            if (isset($tableMap[$entity])) {
                DB::table($tableMap[$entity])->where('client_id', $clientId)->delete();
            }
            return;
        }

        match ($entity) {
            'BKL' => $this->upsertBklInternal($payload),
            'HUTANG' => $this->upsertHutangInternal($payload),
            'KARYAWAN' => $this->upsertKaryawanInternal($payload),
            'ROYALTI' => $this->upsertRoyaltiInternal($payload),
            'AKTIVA' => $this->upsertAktivaInternal($payload),
            'MUTASI_BANK' => $this->upsertMutasiBankInternal($payload),
            default => null,
        };
    }

    /**
     * Ringkasan Executive Summary untuk tab ES di app/pos/erp/index.tsx.
     * GET /api/mobile/erp/summary?periode=OCT-2026&kode_toko=2A5V
     */
    public function summary(Request $request): JsonResponse
    {
        $periode = $request->query('periode', 'OCT-2026');
        $kodeToko = $request->query('kode_toko', '2A5V');

        return response()->json([
            'success' => true,
            'periode' => $periode,
            'kode_toko' => $kodeToko,
            'data' => [
                'totalPenjualan' => (float) DB::table('erp_rd_penjualan_kasir')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('total'),
                'totalPembelian' => (float) DB::table('erp_rd_pembelian')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('total'),
                'totalRetur' => (float) DB::table('erp_rd_retur')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('total'),
                'totalHutang' => (float) DB::table('erp_hutang')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('nominal'),
                'totalBkl' => (float) DB::table('erp_bkl_vouchers')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('total_jumlah'),
                'totalGajiKaryawan' => (float) DB::table('erp_karyawan')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('total_gaji'),
                'totalRoyalti' => (float) DB::table('erp_royalti')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)->sum('nominal'),
                'nilaiAktivaBersih' => (float) DB::table('erp_aktiva')
                    ->where('kode_toko', $kodeToko)->sum('nilai_buku'),
                'saldoBank' => (float) DB::table('erp_mutasi_bank')
                    ->where('kode_toko', $kodeToko)->where('periode', $periode)
                    ->selectRaw("COALESCE(SUM(CASE WHEN tipe = 'DEBIT' THEN nominal ELSE -nominal END), 0) as saldo")
                    ->value('saldo'),
            ],
        ]);
    }

    // =========================================================
    // MODUL 1: BANK KELUAR LAINNYA (BKL)
    // =========================================================
    public function indexBkl(Request $request): JsonResponse
    {
        $periode = $request->query('periode', 'OCT-2026');
        $kodeToko = $request->query('kode_toko', '2A5V');

        $vouchers = DB::table('erp_bkl_vouchers')
            ->where('kode_toko', $kodeToko)
            ->where('periode', $periode)
            ->orderByDesc('id')
            ->get();

        $voucherIds = $vouchers->pluck('id')->all();
        $itemsByVoucher = DB::table('erp_bkl_items')
            ->whereIn('bkl_voucher_id', $voucherIds)
            ->orderBy('no')
            ->get()
            ->groupBy('bkl_voucher_id');

        $result = $vouchers->map(function ($v) use ($itemsByVoucher) {
            return [
                'id' => $v->client_id ?: (string) $v->id,
                'db_id' => $v->id,
                'kode_toko' => $v->kode_toko,
                'nama_toko' => $v->nama_toko,
                'nomor' => $v->nomor,
                'tanggal' => $v->tanggal,
                'dibayarkan_kepada' => $v->dibayarkan_kepada,
                'no_cek_giro' => $v->no_cek_giro,
                'bank_ac' => $v->bank_ac,
                'hal' => $v->hal,
                'total_jumlah' => (float) $v->total_jumlah,
                'terbilang' => $v->terbilang,
                'items' => ($itemsByVoucher[$v->id] ?? collect())->map(fn ($it) => [
                    'id' => (string) $it->id,
                    'no' => (int) $it->no,
                    'uraian' => $it->uraian,
                    'rp' => (float) $it->rp,
                ])->values(),
            ];
        });

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function storeBkl(Request $request): JsonResponse
    {
        $data = $request->all();
        $id = $this->upsertBklInternal($data);
        return response()->json(['success' => true, 'id' => $id], 201);
    }

    public function updateBkl(Request $request, string $id): JsonResponse
    {
        $data = array_merge($request->all(), ['id' => $id]);
        $dbId = $this->upsertBklInternal($data);
        return response()->json(['success' => true, 'id' => $dbId]);
    }

    public function destroyBkl(string $id): JsonResponse
    {
        DB::table('erp_bkl_vouchers')
            ->where('client_id', $id)
            ->orWhere('id', is_numeric($id) ? (int) $id : 0)
            ->delete();

        return response()->json(['success' => true]);
    }

    protected function upsertBklInternal(array $data): int
    {
        $clientId = $data['id'] ?? ('bkl-' . uniqid());
        $items = $data['items'] ?? [];
        $totalJumlah = (float) ($data['total_jumlah'] ?? array_sum(array_column($items, 'rp')));

        return DB::transaction(function () use ($data, $clientId, $items, $totalJumlah) {
            $existing = DB::table('erp_bkl_vouchers')->where('client_id', $clientId)->first();

            $row = [
                'client_id' => $clientId,
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'nama_toko' => $data['nama_toko'] ?? '2A5V JURUREJO NGAWI (F)',
                'periode' => $data['periode'] ?? 'OCT-2026',
                'nomor' => $data['nomor'] ?? '1',
                'tanggal' => $data['tanggal'] ?? date('d-m-Y'),
                'dibayarkan_kepada' => strtoupper($data['dibayarkan_kepada'] ?? 'UMUM'),
                'no_cek_giro' => strtoupper($data['no_cek_giro'] ?? 'KLIK BCA'),
                'bank_ac' => strtoupper($data['bank_ac'] ?? 'BCA KCU MADIUN 1772393703'),
                'hal' => $data['hal'] ?? '1/1',
                'total_jumlah' => $totalJumlah,
                'terbilang' => $data['terbilang'] ?? '',
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('erp_bkl_vouchers')->where('id', $existing->id)->update($row);
                $voucherId = $existing->id;
                DB::table('erp_bkl_items')->where('bkl_voucher_id', $voucherId)->delete();
            } else {
                $row['created_at'] = now();
                $voucherId = DB::table('erp_bkl_vouchers')->insertGetId($row);
            }

            foreach ($items as $idx => $item) {
                DB::table('erp_bkl_items')->insert([
                    'bkl_voucher_id' => $voucherId,
                    'no' => $item['no'] ?? ($idx + 1),
                    'uraian' => $item['uraian'] ?? '-',
                    'rp' => (float) ($item['rp'] ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->journalService->syncBklVoucherJournal(
                array_merge($row, ['id' => $clientId]),
                $items
            );

            return $voucherId;
        });
    }

    // =========================================================
    // MODUL 2: RINCIAN DAGANG (PEMBELIAN, RETUR, PENJUALAN, PERSEDIAAN)
    // =========================================================
    public function indexRincianDagang(Request $request): JsonResponse
    {
        $type = strtolower($request->query('type', 'pembelian'));
        $periode = $request->query('periode', 'OCT-2026');
        $kodeToko = $request->query('kode_toko', '2A5V');

        $table = match ($type) {
            'retur' => 'erp_rd_retur',
            'penjualan' => 'erp_rd_penjualan_kasir',
            'persediaan' => 'erp_rd_persediaan',
            default => 'erp_rd_pembelian',
        };

        $rows = DB::table($table)
            ->where('kode_toko', $kodeToko)
            ->where('periode', $periode)
            ->orderBy('no')
            ->get()
            ->map(function ($r) {
                $arr = (array) $r;
                $arr['id'] = $r->client_id ?: (string) $r->id;
                return $arr;
            });

        return response()->json(['success' => true, 'type' => $type, 'data' => $rows]);
    }

    public function storeRincianDagang(Request $request): JsonResponse
    {
        $type = strtolower($request->input('type', 'pembelian'));
        $kodeToko = $request->input('kode_toko', '2A5V');
        $periode = $request->input('periode', 'OCT-2026');
        $clientId = $request->input('id', 'rd-' . uniqid());

        if ($type === 'pembelian') {
            $dpp = (float) $request->input('pembelian', 0);
            $ppn = (float) $request->input('ppn', 0);
            $total = $dpp + $ppn;

            DB::table('erp_rd_pembelian')->updateOrInsert(
                ['client_id' => $clientId],
                [
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'no' => (int) $request->input('no', 1),
                    'no_faktur' => strtoupper($request->input('no_faktur')),
                    'tanggal' => $request->input('tanggal'),
                    'qty' => (int) $request->input('qty', 0),
                    'pembelian' => $dpp,
                    'ppn' => $ppn,
                    'total' => $total,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );

            // Auto-Jurnal Pembelian Barang Dagang
            if ($total > 0) {
                $this->journalService->postJournal([
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'sumber_modul' => 'RD_PEMBELIAN',
                    'ref_kode' => 'PB-' . $request->input('no_faktur'),
                    'keterangan' => 'Pembelian Faktur ' . $request->input('no_faktur'),
                ], [
                    ['kode_akun' => '1104', 'nama_akun' => 'Persediaan Barang Dagang', 'debit' => $dpp, 'kredit' => 0],
                    ['kode_akun' => '1105', 'nama_akun' => 'PPN Masukan', 'debit' => $ppn, 'kredit' => 0],
                    ['kode_akun' => '2101', 'nama_akun' => 'Hutang Dagang Supplier', 'debit' => 0, 'kredit' => $total],
                ]);
            }
        } elseif ($type === 'retur') {
            $dpp = (float) $request->input('retur', 0);
            $ppn = (float) $request->input('ppn', 0);
            $total = $dpp + $ppn;

            DB::table('erp_rd_retur')->updateOrInsert(
                ['client_id' => $clientId],
                [
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'no' => (int) $request->input('no', 1),
                    'no_faktur' => strtoupper($request->input('no_faktur')),
                    'tanggal' => $request->input('tanggal'),
                    'qty' => (int) $request->input('qty', 0),
                    'retur' => $dpp,
                    'ppn' => $ppn,
                    'total' => $total,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        } elseif ($type === 'penjualan') {
            $bkp = (float) $request->input('bkp', 0);
            $btkp = (float) $request->input('btkp', 0);
            $total = $bkp + $btkp;
            $ppn = (float) $request->input('ppn', round($bkp * 0.11));

            DB::table('erp_rd_penjualan_kasir')->updateOrInsert(
                ['client_id' => $clientId],
                [
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'no' => (int) $request->input('no', 1),
                    'tanggal_penjualan' => $request->input('tanggal_penjualan'),
                    'kode_kasir' => $request->input('kode_kasir'),
                    'qty' => (int) $request->input('qty', 0),
                    'bkp' => $bkp,
                    'btkp' => $btkp,
                    'total' => $total,
                    'ppn' => $ppn,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        } else {
            DB::table('erp_rd_persediaan')->updateOrInsert(
                ['client_id' => $clientId],
                [
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'no' => (int) $request->input('no', 1),
                    'plu' => $request->input('plu'),
                    'nama_barang' => strtoupper($request->input('nama_barang')),
                    'qty' => (int) $request->input('qty', 0),
                    'nilai_persediaan' => (float) $request->input('nilai_persediaan', 0),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }

        return response()->json(['success' => true, 'id' => $clientId], 201);
    }

    // =========================================================
    // HELPER UPSERT MODUL ERP EKSISTING (HD, KR, FE, AK, SB)
    // =========================================================
    protected function upsertHutangInternal(array $data): void
    {
        $clientId = $data['id'] ?? ('hd-' . uniqid());
        DB::table('erp_hutang')->updateOrInsert(
            ['client_id' => $clientId],
            [
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'periode' => $data['periode'] ?? 'OCT-2026',
                'no_faktur' => $data['no_faktur'] ?? '-',
                'supplier' => $data['supplier'] ?? '-',
                'no_giro' => $data['no_giro'] ?? null,
                'jatuh_tempo' => $data['jatuh_tempo'] ?? null,
                'nominal' => (float) ($data['nominal'] ?? 0),
                'status' => $data['status'] ?? 'BELUM_LUNAS',
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    protected function upsertKaryawanInternal(array $data): void
    {
        $clientId = $data['id'] ?? ('kr-' . uniqid());
        $totalGaji = (float) ($data['total_gaji'] ?? 0);
        DB::table('erp_karyawan')->updateOrInsert(
            ['client_id' => $clientId],
            [
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'periode' => $data['periode'] ?? 'OCT-2026',
                'nik' => $data['nik'] ?? '-',
                'nama' => $data['nama'] ?? '-',
                'jabatan' => $data['jabatan'] ?? 'Crew Toko',
                'gaji_pokok' => (float) ($data['gaji_pokok'] ?? 0),
                'tunjangan' => (float) ($data['tunjangan'] ?? 0),
                'potongan' => (float) ($data['potongan'] ?? 0),
                'total_gaji' => $totalGaji,
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    protected function upsertRoyaltiInternal(array $data): void
    {
        $clientId = $data['id'] ?? ('fe-' . uniqid());
        DB::table('erp_royalti')->updateOrInsert(
            ['client_id' => $clientId],
            [
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'periode' => $data['periode'] ?? 'OCT-2026',
                'jenis_fee' => $data['jenis_fee'] ?? 'ROYALTI',
                'no_referensi' => $data['no_referensi'] ?? null,
                'dpp' => (float) ($data['dpp'] ?? 0),
                'ppn' => (float) ($data['ppn'] ?? 0),
                'pph23' => (float) ($data['pph23'] ?? 0),
                'nominal' => (float) ($data['nominal'] ?? 0),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    protected function upsertAktivaInternal(array $data): void
    {
        $clientId = $data['id'] ?? ('ak-' . uniqid());
        DB::table('erp_aktiva')->updateOrInsert(
            ['client_id' => $clientId],
            [
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'kode_aktiva' => $data['kode_aktiva'] ?? '-',
                'nama_aktiva' => $data['nama_aktiva'] ?? '-',
                'kategori' => $data['kategori'] ?? 'PERALATAN TOKO',
                'tanggal_perolehan' => $data['tanggal_perolehan'] ?? null,
                'harga_perolehan' => (float) ($data['harga_perolehan'] ?? 0),
                'akumulasi_penyusutan' => (float) ($data['akumulasi_penyusutan'] ?? 0),
                'nilai_buku' => (float) ($data['nilai_buku'] ?? 0),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }

    protected function upsertMutasiBankInternal(array $data): void
    {
        $clientId = $data['id'] ?? ('sb-' . uniqid());
        DB::table('erp_mutasi_bank')->updateOrInsert(
            ['client_id' => $clientId],
            [
                'kode_toko' => $data['kode_toko'] ?? '2A5V',
                'periode' => $data['periode'] ?? 'OCT-2026',
                'rekening' => $data['rekening'] ?? 'BCA KCU MADIUN 1772393703',
                'tanggal' => $data['tanggal'] ?? now()->toDateString(),
                'uraian' => $data['uraian'] ?? '-',
                'tipe' => strtoupper($data['tipe'] ?? 'DEBIT'),
                'nominal' => (float) ($data['nominal'] ?? 0),
                'saldo_akhir' => (float) ($data['saldo_akhir'] ?? 0),
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );
    }
}
