<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ErpAkuntansiJournalService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ErpController extends Controller
{
    public function __construct(
        protected ErpAkuntansiJournalService $journalService
    ) {}

    /**
     * Menentukan owner_id secara dinamis dari user login.
     * Jika parent_id terisi (kasir/karyawan), pakai parent_id sebagai induk toko.
     */
    private function ownerContext(Request $request): array
    {
        $user = $request->user();

        if (!$user) {
            throw new AuthenticationException('Autentikasi wajib diisi untuk endpoint ERP.');
        }

        $ownerId = $user->parent_id ?: ($user->id_pengguna ?? null);

        if (!$ownerId) {
            throw new AuthenticationException('Identitas pemilik toko tidak ditemukan pada tabel Pengguna.');
        }

        $owner = DB::table('Pengguna')->where('id_pengguna', $ownerId)->first();

        if (!$owner) {
            throw new AuthenticationException('Identitas pemilik toko tidak ditemukan pada tabel Pengguna.');
        }

        $resolvedId = (string) ($owner->id_pengguna ?? $ownerId);

        return [
            'owner_id' => $resolvedId,
            'owner' => $owner,
            'profile' => [
                'id_pengguna' => (int) ($owner->id_pengguna ?? $ownerId ?? 0),
                'parent_id' => $owner->parent_id ?? ($user->parent_id ?? null),
                'nama_lengkap' => $owner->nama_lengkap ?? $user?->name ?? null,
                'email' => $owner->email ?? $user?->email ?? null,
                'no_wa' => $owner->no_wa ?? null,
                'store_name' => $owner->store_name ?? $user?->store_name ?? $user?->name ?? 'Toko',
                'store_logo_path' => $owner->store_logo_path ?? null,
                'province' => $owner->province ?? null,
                'regency' => $owner->regency ?? null,
                'district' => $owner->district ?? null,
                'village' => $owner->village ?? null,
                'address_detail' => $owner->address_detail ?? null,
                'bank_name' => $owner->bank_name ?? null,
                'bank_account_name' => $owner->bank_account_name ?? null,
                'bank_account_number' => $owner->bank_account_number ?? null,
                'role' => $owner->role ?? null,
                'akses_menu' => $owner->akses_menu ?? null,
                'saldo' => (float) ($owner->saldo ?? 0),
                'status' => $owner->status ?? null,
            ],
        ];
    }

    private function withOwner(array $data, array $ctx): array
    {
        $data['kode_toko'] = $ctx['owner_id'];
        $data['nama_toko'] = $ctx['profile']['store_name'];
        $data['owner'] = $ctx['profile'];
        $data['periode'] = $data['periode'] ?: $this->currentPeriod();
        if (empty($data['bank_ac'])) {
            $data['bank_ac'] = $this->bankDescription($ctx['profile']);
        }
        return $data;
    }

    private function bankDescription(array $profile): string
    {
        $bank = trim(
            (string) ($profile['bank_name'] ?? '')
            . ' '
            . (string) ($profile['bank_account_name'] ?? '')
            . ' '
            . (string) ($profile['bank_account_number'] ?? '')
        );

        return $bank !== '' ? strtoupper($bank) : 'BANK TANPA RINGKASAN';
    }

    private function currentPeriod(): string
    {
        return $this->periodLabel(now());
    }

    private function periodLabel(\DateTimeInterface $date): string
    {
        $months = [
            'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN',
            'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC',
        ];

        return $months[(int) $date->format('n') - 1] . '-' . $date->format('Y');
    }

    private function normalizePeriod(?string $period): ?string
    {
        $period = trim((string) $period);
        if (preg_match('/^(\d{4})-(\d{2})$/', $period, $m)) {
            $months = ['JAN','FEB','MAR','APR','MAY','JUN','JUL','AUG','SEP','OCT','NOV','DEC'];
            return $months[(int) $m[2] - 1] . '-' . $m[1];
        }
        if (preg_match('/^([A-Z]{3})-(\d{4})$/', $period, $m)) {
            return $m[1] . '-' . $m[2];
        }
        return null;
    }

    private function availablePeriods(string $ownerId): array
    {
        $tables = [
            'erp_rd_pembelian',
            'erp_rd_retur',
            'erp_rd_penjualan_kasir',
            'erp_rd_persediaan',
            'erp_bkl_vouchers',
            'erp_hutang',
            'erp_karyawan',
            'erp_royalti',
            'erp_aktiva',
            'erp_mutasi_bank',
        ];

        $periods = [];
        foreach ($tables as $table) {
            if (!Schema::hasColumn($table, 'periode')) {
                Log::info('[ERP_API] Tabel tidak punya kolom periode, dilewati saat daftar periode', [
                    'table' => $table,
                ]);
                continue;
            }

            $rows = DB::table($table)
                ->where('kode_toko', $ownerId)
                ->distinct()
                ->pluck('periode');
            foreach ($rows as $row) {
                $normalized = $this->normalizePeriod($row);
                if ($normalized) {
                    $periods[] = $normalized;
                }
            }
        }

        try {
            $posPeriods = DB::select(
                "SELECT DISTINCT DATE_FORMAT(created_at, '%Y-%m') AS my
                 FROM orders
                 WHERE user_id = ?
                   AND shipping_method = 'Di Tempat (POS)'
                   AND status = 'paid'
                   AND deleted_at IS NULL",
                [$ownerId],
            );
            foreach ($posPeriods as $row) {
                $normalized = $this->normalizePeriod((string) ($row->my ?? ''));
                if ($normalized) {
                    $periods[] = $normalized;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[ERP_API] Gagal membaca periode transaksi POS', [
                'owner_id' => $ownerId,
                'error' => $e->getMessage(),
            ]);
        }

        $all = array_values(array_unique(array_merge($periods, [$this->currentPeriod()])));
        sort($all);

        return $all;
    }

    private function periodToMy(string $period): ?string
    {
        $normalized = $this->normalizePeriod($period);
        if (!$normalized) {
            return null;
        }
        $months = [
            'JAN' => '01', 'FEB' => '02', 'MAR' => '03', 'APR' => '04',
            'MAY' => '05', 'JUN' => '06', 'JUL' => '07', 'AUG' => '08',
            'SEP' => '09', 'OCT' => '10', 'NOV' => '11', 'DEC' => '12',
            // Alias tambahan untuk ketersediaan lama
            'MEI' => '05', 'AGS' => '08', 'OKT' => '10', 'DES' => '12',
        ];
        $parts = explode('-', $normalized);
        return ($parts[1] ?? '') . '-' . ($months[$parts[0]] ?? '');
    }

    private function posSalesAggregate(string $ownerId, string $periode): array
    {
        $my = $this->periodToMy($periode);
        Log::info('[ERP_API] POS_AGGREGATE_META', [
            'owner_id' => $ownerId,
            'periode' => $periode,
            'my' => $my,
        ]);
        if (!$my) {
            return ['total' => 0, 'count' => 0];
        }

        try {
            $row = DB::selectOne(
                "SELECT COALESCE(SUM(total_amount), 0) AS total, COUNT(*) AS count
                 FROM orders
                 WHERE user_id = ?
                   AND shipping_method = 'Di Tempat (POS)'
                   AND status = 'paid'
                   AND deleted_at IS NULL
                   AND DATE_FORMAT(created_at, '%Y-%m') = ?",
                [$ownerId, $my],
            );
            Log::info('[ERP_API] POS_AGGREGATE_ROW', [
                'owner_id' => $ownerId,
                'my' => $my,
                'row' => $row,
            ]);

            return [
                'total' => (float) ($row->total ?? 0),
                'count' => (int) ($row->count ?? 0),
            ];
        } catch (\Throwable $e) {
            Log::warning('[ERP_API] Gagal agregat transaksi POS orders', [
                'owner_id' => $ownerId,
                'periode' => $periode,
                'error' => $e->getMessage(),
            ]);

            return ['total' => 0, 'count' => 0];
        }
    }

    private function posStockAggregate(string $ownerId): array
    {
        try {
            $row = DB::selectOne(
                "SELECT COUNT(*) AS items,
                        COALESCE(SUM(CASE WHEN stock <= 10 THEN 1 ELSE 0 END), 0) AS low_stock,
                        COALESCE(SUM(stock * price), 0) AS nilai
                 FROM products
                 WHERE store_id = ? AND status = 'active'",
                [$ownerId],
            );

            return [
                'items' => (int) ($row->items ?? 0),
                'low_stock' => (int) ($row->low_stock ?? 0),
                'nilai' => round((float) ($row->nilai ?? 0), 2),
            ];
        } catch (\Throwable $e) {
            Log::warning('[ERP_API] Gagal agregat produk POS', [
                'owner_id' => $ownerId,
                'error' => $e->getMessage(),
            ]);

            return ['items' => 0, 'low_stock' => 0, 'nilai' => 0];
        }
    }

    /**
     * Endpoint utama sinkronisasi batch offline-to-online dari erpEngine.ts (syncPendingErpQueue).
     * POST /api/mobile/erp/sync-batch
     */
    public function syncBatch(Request $request): JsonResponse
    {
        $items = $request->input('queue', $request->input('items', []));
        Log::info('[ERP_API] Menerima sync-batch', ['count' => count($items)]);

        try {
            $ctx = $this->ownerContext($request);
        } catch (AuthenticationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 401);
        }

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
                    $this->dispatchEntitySync($entity, $action, $payload, $ctx);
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

    protected function dispatchEntitySync(string $entity, string $action, array $payload, array $ctx): void
    {
        $payload['kode_toko'] = $ctx['owner_id'];
        $payload['nama_toko'] = $ctx['profile']['store_name'];
        $payload['owner'] = $ctx['profile'];

        if ($entity === 'BKL' && empty($payload['bank_ac'])) {
            $payload['bank_ac'] = $this->bankDescription($ctx['profile']);
        }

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
                DB::table($tableMap[$entity])
                    ->where('kode_toko', $ctx['owner_id'])
                    ->where('client_id', $clientId)
                    ->delete();
            }
            return;
        }

        match ($entity) {
            'BKL' => $this->upsertBklInternal($payload),
            'HUTANG' => $this->upsertHutangInternal($payload, $ctx),
            'KARYAWAN' => $this->upsertKaryawanInternal($payload, $ctx),
            'ROYALTI' => $this->upsertRoyaltiInternal($payload, $ctx),
            'AKTIVA' => $this->upsertAktivaInternal($payload, $ctx),
            'MUTASI_BANK' => $this->upsertMutasiBankInternal($payload, $ctx),
            default => null,
        };
    }

    /**
     * Ringkasan Executive Summary untuk tab ES di app/pos/erp/index.tsx.
     * GET /api/mobile/erp/summary
     */
    public function summary(Request $request): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $kodeToko = $ctx['owner_id'];
        $periode = $request->query('periode') ?: $this->currentPeriod();
        $pos = $this->posSalesAggregate($kodeToko, $periode);
        $persediaan = $this->posStockAggregate($kodeToko);
        $karyawan = DB::table('Pengguna')
            ->where('parent_id', $kodeToko)
            ->get(['id_pengguna', 'nama_lengkap', 'role', 'status']);

        $totalPenjualanErp = (float) DB::table('erp_rd_penjualan_kasir')
            ->where('kode_toko', $kodeToko)
            ->where('periode', $periode)
            ->sum('total');

        $data = [
            'totalPenjualan' => $totalPenjualanErp + (float) ($pos['total'] ?? 0),
            'totalPembelian' => (float) DB::table('erp_rd_pembelian')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('total'),
            'totalRetur' => (float) DB::table('erp_rd_retur')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('total'),
            'totalHutang' => (float) DB::table('erp_hutang')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('nominal'),
            'totalBkl' => (float) DB::table('erp_bkl_vouchers')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('total_jumlah'),
            'totalGajiKaryawan' => (float) DB::table('erp_karyawan')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('total_gaji'),
            'totalRoyalti' => (float) DB::table('erp_royalti')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->sum('nominal'),
            'nilaiAktivaBersih' => (float) DB::table('erp_aktiva')
                ->where('kode_toko', $kodeToko)
                ->sum('nilai_buku'),
            'saldoBank' => (float) DB::table('erp_mutasi_bank')
                ->where('kode_toko', $kodeToko)
                ->where('periode', $periode)
                ->selectRaw("COALESCE(SUM(CASE WHEN tipe = 'DEBIT' THEN nominal ELSE -nominal END), 0) as saldo")
                ->value('saldo'),
        ];

        return response()->json([
            'success' => true,
            'periode' => $periode,
            'kode_toko' => $kodeToko,
            'store_profile' => $ctx['profile'],
            'available_periods' => $this->availablePeriods($kodeToko),
            'pos_aggregate' => $pos,
            'persediaan' => $persediaan,
            'karyawan' => [
                'total' => $karyawan->count(),
                'aktif' => $karyawan->where('status', 'Aktif')->count(),
                'items' => $karyawan->values(),
            ],
            'data' => $data,
        ]);
    }

    // =========================================================
    // MODUL 1: BANK KELUAR LAINNYA (BKL)
    // =========================================================
    public function indexBkl(Request $request): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $kodeToko = $ctx['owner_id'];
        $periode = $request->query('periode') ?: $this->currentPeriod();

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

        return response()->json([
            'success' => true,
            'store_profile' => $ctx['profile'],
            'available_periods' => $this->availablePeriods($kodeToko),
            'data' => $result,
        ]);
    }

    public function storeBkl(Request $request): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $data = $this->withOwner($request->all(), $ctx);
        $id = $this->upsertBklInternal($data);
        return response()->json(['success' => true, 'id' => $id], 201);
    }

    public function updateBkl(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $data = $this->withOwner(array_merge($request->all(), ['id' => $id]), $ctx);
        $dbId = $this->upsertBklInternal($data);
        return response()->json(['success' => true, 'id' => $dbId]);
    }

    public function destroyBkl(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $kodeToko = $ctx['owner_id'];

        DB::transaction(function () use ($id, $kodeToko) {
            $voucherIds = DB::table('erp_bkl_vouchers')
                ->where('kode_toko', $kodeToko)
                ->where(function ($query) use ($id) {
                    $query->where('client_id', $id)
                        ->orWhere('id', is_numeric($id) ? (int) $id : 0);
                })
                ->pluck('id');

            if ($voucherIds->isNotEmpty()) {
                DB::table('erp_bkl_items')
                    ->whereIn('bkl_voucher_id', $voucherIds->all())
                    ->delete();

                DB::table('erp_bkl_vouchers')
                    ->whereIn('id', $voucherIds->all())
                    ->delete();
            }
        });

        return response()->json(['success' => true]);
    }

    protected function upsertBklInternal(array $data): int
    {
        $clientId = $data['id'] ?? ('bkl-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?? '');
        if ($kodeToko === '') {
            throw new \RuntimeException('kode_toko wajib tersedia pada voucher BKL.');
        }

        $items = $data['items'] ?? [];
        $totalJumlah = (float) ($data['total_jumlah'] ?? array_sum(array_column($items, 'rp')));

        return DB::transaction(function () use ($data, $clientId, $kodeToko, $items, $totalJumlah) {
            $existing = DB::table('erp_bkl_vouchers')
                ->where('kode_toko', $kodeToko)
                ->where('client_id', $clientId)
                ->first();

            $row = [
                'client_id' => $clientId,
                'kode_toko' => $kodeToko,
                'nama_toko' => (string) ($data['nama_toko'] ?? ''),
                'periode' => (string) ($data['periode'] ?: now()->format('M-Y')),
                'nomor' => (string) ($data['nomor'] ?? '1'),
                'tanggal' => (string) ($data['tanggal'] ?? now()->format('d-m-Y')),
                'dibayarkan_kepada' => strtoupper((string) ($data['dibayarkan_kepada'] ?? 'UMUM')),
                'no_cek_giro' => strtoupper((string) ($data['no_cek_giro'] ?? 'KLIK BCA')),
                'bank_ac' => strtoupper((string) ($data['bank_ac'] ?? 'BANK TANPA RINGKASAN')),
                'hal' => (string) ($data['hal'] ?? '1/1'),
                'total_jumlah' => $totalJumlah,
                'terbilang' => (string) ($data['terbilang'] ?? ''),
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
                array_merge($row, ['id' => $clientId, 'owner' => $data['owner'] ?? []]),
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
        $ctx = $this->ownerContext($request);
        $kodeToko = $ctx['owner_id'];
        $type = strtolower($request->query('type', 'pembelian'));
        $periode = $request->query('periode') ?: $this->currentPeriod();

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

        $payload = [
            'success' => true,
            'type' => $type,
            'store_profile' => $ctx['profile'],
            'available_periods' => $this->availablePeriods($kodeToko),
            'data' => $rows,
        ];

        if ($type === 'persediaan') {
            $payload['pos_stok'] = $this->posStockAggregate($kodeToko);
        }

        return response()->json($payload);
    }

    public function storeRincianDagang(Request $request): JsonResponse
    {
        $ctx = $this->ownerContext($request);
        $kodeToko = $ctx['owner_id'];
        $type = strtolower($request->input('type', 'pembelian'));
        $periode = $request->input('periode') ?: $this->currentPeriod();
        $clientId = $request->input('id', 'rd-' . uniqid());

        if ($type === 'pembelian') {
            $dpp = (float) $request->input('pembelian', 0);
            $ppn = (float) $request->input('ppn', 0);
            $total = $dpp + $ppn;

            DB::table('erp_rd_pembelian')->updateOrInsert(
                ['client_id' => $clientId, 'kode_toko' => $kodeToko],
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
                ['client_id' => $clientId, 'kode_toko' => $kodeToko],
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
                ['client_id' => $clientId, 'kode_toko' => $kodeToko],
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
                ['client_id' => $clientId, 'kode_toko' => $kodeToko],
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
    protected function upsertHutangInternal(array $data, array $ctx): void
    {
        $clientId = $data['id'] ?? ('hd-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?: $ctx['owner_id']);
        DB::table('erp_hutang')->updateOrInsert(
            ['client_id' => $clientId, 'kode_toko' => $kodeToko],
            [
                'kode_toko' => $kodeToko,
                'periode' => $data['periode'] ?: $this->currentPeriod(),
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

    protected function upsertKaryawanInternal(array $data, array $ctx): void
    {
        $clientId = $data['id'] ?? ('kr-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?: $ctx['owner_id']);
        $totalGaji = (float) ($data['total_gaji'] ?? 0);
        DB::table('erp_karyawan')->updateOrInsert(
            ['client_id' => $clientId, 'kode_toko' => $kodeToko],
            [
                'kode_toko' => $kodeToko,
                'periode' => $data['periode'] ?: $this->currentPeriod(),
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

    protected function upsertRoyaltiInternal(array $data, array $ctx): void
    {
        $clientId = $data['id'] ?? ('fe-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?: $ctx['owner_id']);
        DB::table('erp_royalti')->updateOrInsert(
            ['client_id' => $clientId, 'kode_toko' => $kodeToko],
            [
                'kode_toko' => $kodeToko,
                'periode' => $data['periode'] ?: $this->currentPeriod(),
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

    protected function upsertAktivaInternal(array $data, array $ctx): void
    {
        $clientId = $data['id'] ?? ('ak-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?: $ctx['owner_id']);
        DB::table('erp_aktiva')->updateOrInsert(
            ['client_id' => $clientId, 'kode_toko' => $kodeToko],
            [
                'kode_toko' => $kodeToko,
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

    protected function upsertMutasiBankInternal(array $data, array $ctx): void
    {
        $clientId = $data['id'] ?? ('sb-' . uniqid());
        $kodeToko = (string) ($data['kode_toko'] ?: $ctx['owner_id']);
        DB::table('erp_mutasi_bank')->updateOrInsert(
            ['client_id' => $clientId, 'kode_toko' => $kodeToko],
            [
                'kode_toko' => $kodeToko,
                'periode' => $data['periode'] ?: $this->currentPeriod(),
                'rekening' => (string) ($data['rekening'] ?? $this->bankDescription($ctx['profile'])),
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
