<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ErpAkuntansiJournalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AkuntansiController extends Controller
{
    public function __construct(
        protected ErpAkuntansiJournalService $journalService
    ) {}

    /**
     * Daftar 25 Chart of Accounts (COA SAK EMKM).
     * GET /api/mobile/akuntansi/akun?kode_toko=2A5V
     */
    public function indexAkun(Request $request): JsonResponse
    {
        $kodeToko = $request->query('kode_toko', '2A5V');
        $this->journalService->ensureDefaultCoa($kodeToko);

        $accounts = DB::table('akuntansi_akun')
            ->where('kode_toko', $kodeToko)
            ->orderBy('kode_akun')
            ->get();

        return response()->json([
            'success' => true,
            'total_akun' => $accounts->count(),
            'data' => $accounts,
        ]);
    }

    /**
     * Daftar Jurnal Umum (Header + Detail Debit/Kredit).
     * GET /api/mobile/akuntansi/jurnal?periode=OCT-2026&kode_toko=2A5V
     */
    public function indexJurnal(Request $request): JsonResponse
    {
        $kodeToko = $request->query('kode_toko', '2A5V');
        $periode = $request->query('periode', 'OCT-2026');

        $jurnals = DB::table('akuntansi_jurnal')
            ->where('kode_toko', $kodeToko)
            ->where('periode', $periode)
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get();

        $details = DB::table('akuntansi_jurnal_detail')
            ->whereIn('jurnal_id', $jurnals->pluck('id')->all())
            ->get()
            ->groupBy('jurnal_id');

        $data = $jurnals->map(function ($j) use ($details) {
            $j->details = ($details[$j->id] ?? collect())->values();
            return $j;
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * Simpan Jurnal Umum Manual (Validasi Debit == Kredit).
     * POST /api/mobile/akuntansi/jurnal
     */
    public function storeJurnal(Request $request): JsonResponse
    {
        $request->validate([
            'tanggal' => 'required|date',
            'keterangan' => 'required|string',
            'details' => 'required|array|min:2',
            'details.*.kode_akun' => 'required|string',
            'details.*.nama_akun' => 'required|string',
        ]);

        try {
            $jurnalId = DB::transaction(fn () => $this->journalService->postJournal(
                [
                    'kode_toko' => $request->input('kode_toko', '2A5V'),
                    'periode' => $request->input('periode', 'OCT-2026'),
                    'tanggal' => $request->input('tanggal'),
                    'sumber_modul' => 'MANUAL',
                    'ref_kode' => $request->input('ref_kode'),
                    'keterangan' => $request->input('keterangan'),
                ],
                $request->input('details')
            ));

            return response()->json(['success' => true, 'id' => $jurnalId], 201);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Laporan Buku Besar (General Ledger) per Akun + Saldo Berjalan.
     * GET /api/mobile/akuntansi/buku-besar?kode_akun=1102&periode=OCT-2026
     */
    public function bukuBesar(Request $request): JsonResponse
    {
        $kodeToko = $request->query('kode_toko', '2A5V');
        $periode = $request->query('periode', 'OCT-2026');
        $kodeAkun = $request->query('kode_akun', '1102');

        $this->journalService->ensureDefaultCoa($kodeToko);

        $akun = DB::table('akuntansi_akun')
            ->where('kode_toko', $kodeToko)
            ->where('kode_akun', $kodeAkun)
            ->first();

        if (!$akun) {
            return response()->json(['success' => false, 'message' => 'Akun tidak ditemukan'], 404);
        }

        $mutasi = DB::table('akuntansi_jurnal_detail as d')
            ->join('akuntansi_jurnal as j', 'j.id', '=', 'd.jurnal_id')
            ->where('j.kode_toko', $kodeToko)
            ->where('j.periode', $periode)
            ->where('d.kode_akun', $kodeAkun)
            ->orderBy('j.tanggal')
            ->orderBy('j.id')
            ->select([
                'j.tanggal',
                'j.no_jurnal',
                'j.sumber_modul',
                'j.keterangan',
                'd.debit',
                'd.kredit',
            ])
            ->get();

        $saldo = (float) $akun->saldo_awal;
        $ledger = $mutasi->map(function ($m) use (&$saldo, $akun) {
            $debit = (float) $m->debit;
            $kredit = (float) $m->kredit;
            if ($akun->saldo_normal === 'DEBIT') {
                $saldo += ($debit - $kredit);
            } else {
                $saldo += ($kredit - $debit);
            }
            $m->saldo_berjalan = round($saldo, 2);
            return $m;
        });

        return response()->json([
            'success' => true,
            'akun' => $akun,
            'saldo_awal' => (float) $akun->saldo_awal,
            'saldo_akhir' => round($saldo, 2),
            'mutasi' => $ledger,
        ]);
    }

    /**
     * Laporan Laba Rugi (Income Statement) + Rasio Pajak UMKM 0.5% & NPM.
     * GET /api/mobile/akuntansi/laba-rugi?periode=OCT-2026&kode_toko=2A5V
     */
    public function labaRugi(Request $request): JsonResponse
    {
        $kodeToko = $request->query('kode_toko', '2A5V');
        $periode = $request->query('periode', 'OCT-2026');
        $this->journalService->ensureDefaultCoa($kodeToko);

        $rows = DB::table('akuntansi_akun as a')
            ->leftJoin('akuntansi_jurnal_detail as d', 'd.kode_akun', '=', 'a.kode_akun')
            ->leftJoin('akuntansi_jurnal as j', function ($join) use ($kodeToko, $periode) {
                $join->on('j.id', '=', 'd.jurnal_id')
                    ->where('j.kode_toko', '=', $kodeToko)
                    ->where('j.periode', '=', $periode);
            })
            ->where('a.kode_toko', $kodeToko)
            ->whereIn('a.kategori', ['PENDAPATAN', 'BEBAN'])
            ->groupBy('a.kode_akun', 'a.nama_akun', 'a.kategori', 'a.saldo_normal')
            ->orderBy('a.kode_akun')
            ->selectRaw('
                a.kode_akun,
                a.nama_akun,
                a.kategori,
                a.saldo_normal,
                COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN d.debit ELSE 0 END), 0) as total_debit,
                COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN d.kredit ELSE 0 END), 0) as total_kredit
            ')
            ->get();

        $pendapatanItems = [];
        $hppItems = [];
        $bebanItems = [];
        $totalPendapatan = 0;
        $totalHpp = 0;
        $totalBebanOps = 0;

        foreach ($rows as $r) {
            $saldo = $r->saldo_normal === 'KREDIT'
                ? ((float) $r->total_kredit - (float) $r->total_debit)
                : ((float) $r->total_debit - (float) $r->total_kredit);

            $item = [
                'kode_akun' => $r->kode_akun,
                'nama_akun' => $r->nama_akun,
                'nominal' => round($saldo, 2),
            ];

            if ($r->kategori === 'PENDAPATAN') {
                // Akun 4103 Retur Penjualan bersaldo normal DEBIT (mengurangi pendapatan)
                $kontribusi = $r->saldo_normal === 'KREDIT' ? $saldo : -$saldo;
                $totalPendapatan += $kontribusi;
                $pendapatanItems[] = $item;
            } elseif (str_starts_with($r->kode_akun, '51')) {
                $kontribusi = $r->saldo_normal === 'DEBIT' ? $saldo : -$saldo;
                $totalHpp += $kontribusi;
                $hppItems[] = $item;
            } else {
                $totalBebanOps += $saldo;
                $bebanItems[] = $item;
            }
        }

        $labaKotor = $totalPendapatan - $totalHpp;
        $labaSebelumPajak = $labaKotor - $totalBebanOps;
        $estimasiPphUmkm = $totalPendapatan > 0 ? round($totalPendapatan * 0.005, 2) : 0; // PPh Final 0.5%
        $labaBersih = $labaSebelumPajak - $estimasiPphUmkm;
        $npmPercent = $totalPendapatan > 0 ? round(($labaBersih / $totalPendapatan) * 100, 2) : 0;

        return response()->json([
            'success' => true,
            'periode' => $periode,
            'pendapatan' => $pendapatanItems,
            'hpp' => $hppItems,
            'beban_operasional' => $bebanItems,
            'summary' => [
                'total_pendapatan' => round($totalPendapatan, 2),
                'total_hpp' => round($totalHpp, 2),
                'laba_kotor' => round($labaKotor, 2),
                'total_beban_operasional' => round($totalBebanOps, 2),
                'laba_sebelum_pajak' => round($labaSebelumPajak, 2),
                'estimasi_pph_umkm_05' => $estimasiPphUmkm,
                'laba_bersih' => round($labaBersih, 2),
                'net_profit_margin_persen' => $npmPercent,
            ],
        ]);
    }

    /**
     * Laporan Neraca (Balance Sheet): Aktiva == Kewajiban + Modal + Laba Berjalan.
     * GET /api/mobile/akuntansi/neraca?periode=OCT-2026&kode_toko=2A5V
     */
    public function neraca(Request $request): JsonResponse
    {
        $kodeToko = $request->query('kode_toko', '2A5V');
        $periode = $request->query('periode', 'OCT-2026');
        $this->journalService->ensureDefaultCoa($kodeToko);

        $rows = DB::table('akuntansi_akun as a')
            ->leftJoin('akuntansi_jurnal_detail as d', 'd.kode_akun', '=', 'a.kode_akun')
            ->leftJoin('akuntansi_jurnal as j', function ($join) use ($kodeToko, $periode) {
                $join->on('j.id', '=', 'd.jurnal_id')
                    ->where('j.kode_toko', '=', $kodeToko)
                    ->where('j.periode', '=', $periode);
            })
            ->where('a.kode_toko', $kodeToko)
            ->groupBy('a.kode_akun', 'a.nama_akun', 'a.kategori', 'a.saldo_normal', 'a.saldo_awal')
            ->orderBy('a.kode_akun')
            ->selectRaw('
                a.kode_akun,
                a.nama_akun,
                a.kategori,
                a.saldo_normal,
                a.saldo_awal,
                COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN d.debit ELSE 0 END), 0) as total_debit,
                COALESCE(SUM(CASE WHEN j.id IS NOT NULL THEN d.kredit ELSE 0 END), 0) as total_kredit
            ')
            ->get();

        $aset = [];
        $kewajiban = [];
        $modal = [];
        $totalAset = 0;
        $totalKewajiban = 0;
        $totalModal = 0;
        $labaBerjalan = 0;

        foreach ($rows as $r) {
            $mutasi = $r->saldo_normal === 'DEBIT'
                ? ((float) $r->total_debit - (float) $r->total_kredit)
                : ((float) $r->total_kredit - (float) $r->total_debit);
            $saldoAkhir = (float) $r->saldo_awal + $mutasi;

            if ($r->kategori === 'ASET') {
                // Akun kontra 1202 (Akumulasi Penyusutan) bersaldo normal KREDIT
                $nilaiAset = $r->saldo_normal === 'DEBIT' ? $saldoAkhir : -$saldoAkhir;
                $totalAset += $nilaiAset;
                $aset[] = [
                    'kode_akun' => $r->kode_akun,
                    'nama_akun' => $r->nama_akun,
                    'saldo' => round($nilaiAset, 2),
                ];
            } elseif ($r->kategori === 'KEWAJIBAN') {
                $totalKewajiban += $saldoAkhir;
                $kewajiban[] = [
                    'kode_akun' => $r->kode_akun,
                    'nama_akun' => $r->nama_akun,
                    'saldo' => round($saldoAkhir, 2),
                ];
            } elseif ($r->kategori === 'MODAL') {
                $nilaiModal = $r->saldo_normal === 'KREDIT' ? $saldoAkhir : -$saldoAkhir;
                $totalModal += $nilaiModal;
                $modal[] = [
                    'kode_akun' => $r->kode_akun,
                    'nama_akun' => $r->nama_akun,
                    'saldo' => round($nilaiModal, 2),
                ];
            } elseif ($r->kategori === 'PENDAPATAN') {
                $labaBerjalan += ($r->saldo_normal === 'KREDIT' ? $mutasi : -$mutasi);
            } elseif ($r->kategori === 'BEBAN') {
                $labaBerjalan -= ($r->saldo_normal === 'DEBIT' ? $mutasi : -$mutasi);
            }
        }

        $totalPasiva = $totalKewajiban + $totalModal + $labaBerjalan;

        return response()->json([
            'success' => true,
            'periode' => $periode,
            'aset' => $aset,
            'kewajiban' => $kewajiban,
            'modal' => $modal,
            'laba_tahun_berjalan' => round($labaBerjalan, 2),
            'total_aset' => round($totalAset, 2),
            'total_pasiva' => round($totalPasiva, 2),
            'is_balanced' => abs($totalAset - $totalPasiva) < 1,
        ]);
    }

    /**
     * Sinkronisasi transaksi POS Kasir & Jurnal Offline dari SyncEngine (app/pos/akuntansi/).
     * POST /api/mobile/akuntansi/sync
     */
    public function syncFromPos(Request $request): JsonResponse
    {
        $kodeToko = $request->input('kode_toko', '2A5V');
        $periode = $request->input('periode', 'OCT-2026');
        $transactions = $request->input('transactions', []);

        Log::info('[AKUNTANSI_API] Sync POS ke Jurnal Akuntansi', [
            'kode_toko' => $kodeToko,
            'count' => count($transactions),
        ]);

        $syncedIds = [];

        DB::transaction(function () use ($transactions, $kodeToko, $periode, &$syncedIds) {
            foreach ($transactions as $trx) {
                $trxId = $trx['id'] ?? $trx['invoice_no'] ?? null;
                if (!$trxId) {
                    continue;
                }

                $total = (float) ($trx['total_amount'] ?? 0);
                $ppn = (float) ($trx['tax_amount'] ?? 0);
                $dpp = max(0, $total - $ppn);
                $hpp = (float) ($trx['total_cost'] ?? round($dpp * 0.78, 2));
                $metode = strtoupper($trx['payment_method'] ?? 'CASH');

                $akunKasBank = $metode === 'CASH'
                    ? ['1101', 'Kas Tunai Toko']
                    : ['1102', 'Bank BCA KCU Madiun (1772393703)'];

                $lines = [
                    ['kode_akun' => $akunKasBank[0], 'nama_akun' => $akunKasBank[1], 'debit' => $total, 'kredit' => 0],
                    ['kode_akun' => '4101', 'nama_akun' => 'Penjualan Barang Dagang (BKP)', 'debit' => 0, 'kredit' => $dpp],
                ];

                if ($ppn > 0) {
                    $lines[] = ['kode_akun' => '2103', 'nama_akun' => 'PPN Keluaran', 'debit' => 0, 'kredit' => $ppn];
                }

                if ($hpp > 0) {
                    $lines[] = ['kode_akun' => '5101', 'nama_akun' => 'Harga Pokok Penjualan (HPP)', 'debit' => $hpp, 'kredit' => 0];
                    $lines[] = ['kode_akun' => '1104', 'nama_akun' => 'Persediaan Barang Dagang', 'debit' => 0, 'kredit' => $hpp];
                }

                $this->journalService->postJournal([
                    'kode_toko' => $kodeToko,
                    'periode' => $periode,
                    'tanggal' => substr((string) ($trx['created_at'] ?? now()->toDateString()), 0, 10),
                    'sumber_modul' => 'POS',
                    'ref_kode' => 'POS-' . $trxId,
                    'keterangan' => "Penjualan POS #{$trxId} ({$metode})",
                ], $lines);

                $syncedIds[] = $trxId;
            }
        });

        return response()->json([
            'success' => true,
            'synced_ids' => $syncedIds,
        ]);
    }
}
