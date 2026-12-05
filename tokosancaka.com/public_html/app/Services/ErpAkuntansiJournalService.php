<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ErpAkuntansiJournalService
{
    /**
     * Memastikan 25 akun standar SAK EMKM tersedia untuk kode_toko tertentu.
     */
    public function ensureDefaultCoa(string $kodeToko = '2A5V'): void
    {
        $exists = DB::table('akuntansi_akun')->where('kode_toko', $kodeToko)->exists();
        if ($exists) {
            return;
        }

        $now = now();
        $accounts = [
            // 1xxx - ASET
            ['1101', 'Kas Tunai Toko', 'ASET', 'DEBIT', 0],
            ['1102', 'Bank BCA KCU Madiun (1772393703)', 'ASET', 'DEBIT', 0],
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
        ];

        $rows = array_map(fn ($a) => [
            'kode_toko' => $kodeToko,
            'kode_akun' => $a[0],
            'nama_akun' => $a[1],
            'kategori' => $a[2],
            'saldo_normal' => $a[3],
            'saldo_awal' => $a[4],
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $accounts);

        DB::table('akuntansi_akun')->insert($rows);
        Log::info('[AKUNTANSI_SERVICE] Seed 25 akun COA SAK EMKM selesai', ['kode_toko' => $kodeToko]);
    }

    /**
     * Posting jurnal berpasangan secara idempoten (otomatis hapus & tulis ulang jika ref_kode sama).
     */
    public function postJournal(array $header, array $lines): int
    {
        $kodeToko = $header['kode_toko'] ?? '2A5V';
        $this->ensureDefaultCoa($kodeToko);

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
            'periode' => $header['periode'] ?? 'OCT-2026',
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
     * Auto-jurnal khusus Voucher Bank Keluar Lainnya (BKL).
     */
    public function syncBklVoucherJournal(array $voucher, array $items): void
    {
        $totalKeluar = (float) ($voucher['total_jumlah'] ?? 0);
        if ($totalKeluar <= 0) {
            return;
        }

        $penerima = strtoupper($voucher['dibayarkan_kepada'] ?? '');
        $akunBeban = match (true) {
            str_contains($penerima, 'KAS NEGARA') => ['2104', 'Hutang PPh 21 / PPh 23 / PPh Final'],
            str_contains($penerima, 'MANFEE') || str_contains($penerima, 'ROYALTI') => ['5202', 'Beban Royalti & Management Fee'],
            str_contains($penerima, 'ALFATH') || str_contains($penerima, 'SURPLUS') => ['3102', 'Prive / Penarikan Pemilik'],
            default => ['5203', 'Beban Administrasi Bank & Operasional'],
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
                'nama_akun' => 'Hutang PPh 21 / PPh 23 / PPh Final',
                'debit' => 0,
                'kredit' => $totalPotonganPph,
                'catatan' => 'Potongan PPh BKL',
            ];
        }

        $lines[] = [
            'kode_akun' => '1102',
            'nama_akun' => 'Bank BCA KCU Madiun (1772393703)',
            'debit' => 0,
            'kredit' => $totalKeluar,
            'catatan' => $voucher['no_cek_giro'] ?? 'KLIK BCA',
        ];

        $this->postJournal([
            'kode_toko' => $voucher['kode_toko'] ?? '2A5V',
            'periode' => $voucher['periode'] ?? 'OCT-2026',
            'tanggal' => now()->toDateString(),
            'sumber_modul' => 'BKL',
            'ref_kode' => 'BKL-' . ($voucher['id'] ?? $voucher['nomor']),
            'keterangan' => "BKL #{$voucher['nomor']} kepada {$penerima} ({$voucher['no_cek_giro']})",
        ], $lines);
    }
}
