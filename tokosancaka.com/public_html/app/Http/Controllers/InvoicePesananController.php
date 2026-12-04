<?php

namespace App\Http\Controllers;

use App\Models\Pesanan;
use App\Models\PesananAutokirim; // Tambahkan ini
use App\Models\AutoKirim; // Tambahkan ini
use App\Models\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class InvoicePesananController extends Controller
{
    public function show(Request $request, $nomor_invoice)
    {
        // 1. CARI DI PESANAN REGULER DULU
        $pesanan = Pesanan::where('nomor_invoice', $nomor_invoice)
            ->orWhere('resi', $nomor_invoice)
            ->orWhere('resi_aktual', $nomor_invoice)
            ->first();

        // 2. JIKA TIDAK KETEMU, CARI DI PESANAN AUTOKIRIM
        $isAutokirim = false;
        $autokirim = null;
        if (!$pesanan) {
            $autokirim = PesananAutokirim::where('order_id', $nomor_invoice)
                ->orWhere('awb_number', $nomor_invoice)
                ->firstOrFail(); // Jika di Autokirim juga tidak ada, baru 404

            $isAutokirim = true;
        }

        // =========================================================================
        // 3. AUTO-CAPTURE PAYPAL SAAT CUSTOMER REDIRECT BALIK DARI HALAMAN PAYPAL
        // =========================================================================
        if ($request->filled('token') && $request->filled('PayerID')) {
            $paypalOrderId = $request->query('token');
            $this->_captureAndProcessPayPal($paypalOrderId, $pesanan, $autokirim, $isAutokirim);

            if (!$isAutokirim && $pesanan) {
                $pesanan->refresh();
            } elseif ($isAutokirim && $autokirim) {
                $autokirim->refresh();
            }
        }

        // =========================================================================
        // 4. AUTO-INQUIRY BCA QRIS SAAT HALAMAN INVOICE DIBUKA / DI-REFRESH
        // =========================================================================
        if (!$isAutokirim && $pesanan && strtoupper($pesanan->payment_method) === 'BCA_QRIS' && $pesanan->status === 'Menunggu Pembayaran') {
            try {
                $bcaService = app(\App\Http\Controllers\BcaController::class);
                $bcaReference = date('Ymd', strtotime($pesanan->tanggal_pesanan)) . str_pad($pesanan->id, 8, '0', STR_PAD_LEFT);

                $inquiry = $bcaService->queryQrisMpm([
                    'originalPartnerReferenceNo' => $bcaReference,
                    'originalReferenceNo'        => $pesanan->shipping_ref,
                    'merchantId'                 => '123456789',
                    'terminalId'                 => 'A1234567'
                ]);

                if (isset($inquiry['latestTransactionStatus']) && $inquiry['latestTransactionStatus'] === '00') {
                    \App\Http\Controllers\Admin\PesananController::processPesananCallback(
                        $pesanan->nomor_invoice,
                        'PAID',
                        $inquiry
                    );
                    $pesanan->refresh();
                }
            } catch (\Exception $e) {
                Log::error("Gagal inquiry BCA QRIS di Invoice: " . $e->getMessage());
            }
        }

        // =========================================================================
        // 4.5. AUTO-CHECK STATUS OTTOPAY SAAT HALAMAN INVOICE DIBUKA / DI-REFRESH
        // =========================================================================
        $currentMethod = strtoupper($isAutokirim ? ($autokirim->metode_pembayaran ?? '') : ($pesanan->payment_method ?? ''));
        $currentStatus = strtoupper($isAutokirim ? ($autokirim->status ?? '') : ($pesanan->status_pesanan ?? ''));

        if ($currentMethod === 'OTTOPAY' && in_array($currentStatus, ['MENUNGGU PEMBAYARAN', 'PENDING', 'UNPAID', ''])) {
            try {
                $merchantId = config('services.ottopay.merchant_id');
                $apiKey     = config('services.ottopay.api_key');
                $baseUrl    = rtrim(config('services.ottopay.base_url', 'https://dev-secure.ottopay.id'), '/');

                if ($merchantId && $apiKey) {
                    $trxRef = $isAutokirim ? $autokirim->order_id : $pesanan->nomor_invoice;
                    $bodyCheck = ['trxRef' => (string) $trxRef];

                    $timestamp = (string) time();
                    $ottoCtrl  = app(\App\Http\Controllers\Api\OttoPayWebhookController::class);
                    $signature = $ottoCtrl->generateOttoSignature($bodyCheck, $timestamp, $apiKey);

                    $checkRes = Http::withHeaders([
                        'Timestamp'     => $timestamp,
                        'Authorization' => 'Basic ' . base64_encode($merchantId),
                        'Signature'     => $signature,
                        'Content-Type'  => 'application/json',
                    ])->timeout(15)->post($baseUrl . '/sp/service/v3.0.0/api/checkstatus', $bodyCheck);

                    $checkData = $checkRes->json();

                    if (($checkData['responseCode'] ?? '') === '00' && ($checkData['transactionStatusCode'] ?? '') === 'S') {
                        if (!$isAutokirim && $pesanan) {
                            \App\Http\Controllers\Admin\PesananController::processPesananCallback(
                                $pesanan->nomor_invoice,
                                'PAID',
                                $checkData
                            );
                            $pesanan->refresh();
                        } elseif ($isAutokirim && $autokirim && empty($autokirim->awb_number)) {
                            $origin = AutoKirim::where('district_id', $autokirim->pengirim_district_id)
                                ->orWhere('zip', trim($autokirim->pengirim_kodepos))->first();
                            $destination = AutoKirim::where('district_id', $autokirim->penerima_district_id)
                                ->orWhere('zip', trim($autokirim->penerima_kodepos))->first();

                            if ($origin && $destination) {
                                $autokirimCtrl = new \App\Http\Controllers\PesananAutokirimController();
                                $awbResult = $autokirimCtrl->_executeAutokirimApi($autokirim, $origin, $destination, null);
                                $autokirim->awb_number = $awbResult['awb'] ?? null;
                                $autokirim->tlc_code = $awbResult['reff_2'] ?? null;
                                $autokirim->reff_1 = $awbResult['reff_1'] ?? null;
                                $autokirim->pickup_point_code = $awbResult['pickup'] ?? null;
                                $autokirim->status = 'booking_created';
                                $autokirim->save();
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::error("Gagal checkstatus OttoPay di Invoice: " . $e->getMessage());
            }
        }

        // LAKUKAN MAPPING JIKA PESANAN AUTOKIRIM
        if ($isAutokirim && $autokirim) {
            // LAKUKAN MAPPING (Persis seperti di PesananAutokirimController@cetakInvoice)
            // Agar view tidak error dan nama, alamat, dsb bisa dirender dengan sempurna
            $pesanan = (object)[
                'id'                    => $autokirim->id,
                'is_autokirim'          => true,
                'nomor_invoice'         => $autokirim->order_id,
                'resi'                  => $autokirim->awb_number ?? $autokirim->order_id,
                'resi_aktual'           => $autokirim->awb_number,
                'status'                => $autokirim->status,
                'status_pesanan'        => $autokirim->status,
                'tanggal_pesanan'       => $autokirim->created_at,
                'updated_at'            => $autokirim->updated_at,

                'sender_name'           => $autokirim->pengirim_nama,
                'sender_phone'          => $autokirim->pengirim_hp,
                'sender_address'        => $autokirim->pengirim_alamat,
                'sender_village'        => '',
                'sender_district'       => '',
                'sender_regency'        => '',
                'sender_province'       => '',
                'sender_postal_code'    => $autokirim->pengirim_kodepos,

                'receiver_name'         => $autokirim->penerima_nama,
                'receiver_phone'        => $autokirim->penerima_hp,
                'receiver_address'      => $autokirim->penerima_alamat,
                'receiver_village'      => '',
                'receiver_district'     => '',
                'receiver_regency'      => '',
                'receiver_province'     => '',
                'receiver_postal_code'  => $autokirim->penerima_kodepos,

                'expedition'            => $autokirim->kurir,
                'jasa_ekspedisi_aktual' => $autokirim->kurir,
                'service_type'          => $autokirim->layanan,
                'item_description'      => $autokirim->deskripsi_barang ?? $autokirim->kategori_barang,
                'weight'                => $autokirim->berat_gram,
                'length'                => $autokirim->panjang_cm ?? 0,
                'width'                 => $autokirim->lebar_cm ?? 0,
                'height'                => $autokirim->tinggi_cm ?? 0,

                'item_price'            => $autokirim->nilai_barang,
                'shipping_cost'         => $autokirim->ongkir,
                'insurance_cost'        => $autokirim->asuransi ? round($autokirim->nilai_barang * 0.002) : 0,
                'cod_fee'               => 0,
                'price'                 => $autokirim->grand_total,
                'payment_method'        => str_replace('_', ' ', strtoupper($autokirim->metode_pembayaran)),
                'payment_url'           => $autokirim->payment_url ?? null,
                'ansuransi'             => $autokirim->asuransi ? 'Iya' : 'Tidak',
            ];
        }

        // Tentukan status lunas atau belum (termasuk jika sudah lunas namun resi perlu retry admin)
        $statusLunas = in_array(strtoupper($isAutokirim ? $pesanan->status : $pesanan->status_pesanan), [
            'PAID', 'LUNAS', 'SELESAI', 'TERKIRIM', 'BOOKING_CREATED',
            'MENUNGGU PICKUP', 'PESANAN DIBUAT', 'DIPROSES', 'SEDANG DIKIRIM',
            'PICKUP', 'ON SHIPMENT', 'DELIVERED', 'SUCCESS',
            'PEMBAYARAN LUNAS (GAGAL AUTO-RESI)', 'PEMBAYARAN LUNAS (ERROR KIRIM API)'
        ]);

        // Tarik daftar Tripay Channels
        $tripayChannels = [];
        if (!$statusLunas && empty($pesanan->payment_url) && !in_array($pesanan->payment_method, ['COD', 'CODBARANG', 'Cash', 'Cash / Tunai', 'Potong Saldo'])) {
            $mode = Api::getValue('TRIPAY_MODE', 'global', 'sandbox');
            $apiKey = Api::getValue('TRIPAY_API_KEY', $mode);
            $baseUrl = $mode === 'production' ? 'https://tripay.co.id/api/merchant/payment-channel' : 'https://tripay.co.id/api-sandbox/merchant/payment-channel';

            try {
                $response = Http::withToken($apiKey)->timeout(10)->get($baseUrl);
                if ($response->successful()) {
                    $tripayChannels = $response->json()['data'] ?? [];
                }
            } catch (\Exception $e) {
                Log::error("Gagal load channel Tripay di Invoice: " . $e->getMessage());
            }
        }

        return view('invoice_pesanan.show', compact('pesanan', 'statusLunas', 'tripayChannels'));
    }

    public function prosesPembayaran(Request $request, $nomor_invoice)
    {
        $request->validate(['payment_method' => 'required|string']);

        // 1. CARI DI PESANAN REGULER DULU
        $pesanan = Pesanan::where('nomor_invoice', $nomor_invoice)
            ->orWhere('resi', $nomor_invoice)
            ->orWhere('resi_aktual', $nomor_invoice)
            ->first();

        // 2. JIKA TIDAK KETEMU, CARI DI PESANAN AUTOKIRIM
        $isAutokirim = false;
        if (!$pesanan) {
            $pesanan = PesananAutokirim::where('order_id', $nomor_invoice)
                ->orWhere('awb_number', $nomor_invoice)
                ->firstOrFail(); // Jika di Autokirim juga tidak ada, baru 404

            $isAutokirim = true;
        }

        // Cegah proses ulang jika pesanan sudah lunas / sudah terbit booking
        $currentStatusUpper = strtoupper($isAutokirim ? $pesanan->status : $pesanan->status_pesanan);
        if (in_array($currentStatusUpper, ['PAID', 'LUNAS', 'BOOKING_CREATED', 'PESANAN DIBUAT', 'MENUNGGU PICKUP', 'DIPROSES', 'TERKIRIM', 'SELESAI'])) {
            $nomorInvoiceRedirect = $isAutokirim ? $pesanan->order_id : $pesanan->nomor_invoice;
            return redirect()->route('invoice.show', ['nomor_invoice' => $nomorInvoiceRedirect])
                ->with('success', 'Pesanan ini sudah lunas dan diproses.');
        }

        $gateway = $request->input('payment_method');

        // 🔥 PERBAIKAN: Pisahkan penamaan kolom berdasarkan jenis tabel
        if ($isAutokirim) {
            $pesanan->metode_pembayaran = $gateway;
        } else {
            $pesanan->payment_method = $gateway;
        }
        $pesanan->save();

        // NORMALISASI VARIABEL KARENA NAMA KOLOMNYA BEDA
        $totalTagihan = $isAutokirim ? $pesanan->grand_total : $pesanan->price;
        $receiverName = $isAutokirim ? $pesanan->penerima_nama : $pesanan->receiver_name;
        $receiverPhone = $isAutokirim ? $pesanan->penerima_hp : $pesanan->receiver_phone;
        $tanggalPesanan = $isAutokirim ? $pesanan->created_at : $pesanan->tanggal_pesanan;
        $nomorInvoiceFix = $isAutokirim ? $pesanan->order_id : $pesanan->nomor_invoice;
        $pesananId = $pesanan->id;

        $paymentUrl = null;

        // INI URL KEMBALIAN AGAR DOKU/PAYPAL BALIK KE HALAMAN INVOICE
        $returnUrl = route('invoice.show', ['nomor_invoice' => $nomorInvoiceFix]);

        // ====================================================
        // INTERCEPTOR: KHUSUS METODE CASH (HANYA ADMIN)
        // ====================================================
        if (strtolower($gateway) === 'cash') {
            if (auth()->check() && (auth()->id() == 4 || optional(auth()->user())->id_pengguna == 4 || strtolower(optional(auth()->user())->role) == 'admin')) {

                if ($isAutokirim) {
                    try {
                        // ========================================================
                        // 1. CARI DATA ORIGIN (PENGIRIM)
                        // ========================================================
                        Log::info("LOG LOG: [INVOICE - CASH] Mencari Origin. District ID: {$pesanan->pengirim_district_id}, Kodepos: {$pesanan->pengirim_kodepos}");

                        $origin = AutoKirim::where('district_id', $pesanan->pengirim_district_id)
                                    ->orWhere('zip', trim($pesanan->pengirim_kodepos))
                                    ->first();

                        // ========================================================
                        // 2. CARI DATA DESTINATION (PENERIMA)
                        // ========================================================
                        Log::info("LOG LOG: [INVOICE - CASH] Mencari Destination. District ID: {$pesanan->penerima_district_id}, Kodepos: {$pesanan->penerima_kodepos}");

                        $destination = AutoKirim::where('district_id', $pesanan->penerima_district_id)
                                    ->orWhere('zip', trim($pesanan->penerima_kodepos))
                                    ->first();

                        Log::info("LOG LOG: [INVOICE - CASH] Hasil Pencarian -> Origin ID: " . ($origin->id ?? 'NULL') . ", Destination ID: " . ($destination->id ?? 'NULL'));

                        // ========================================================
                        // 3. VALIDASI FINAL (Cegah Crash "Attempt to read property")
                        // ========================================================
                        if (!$origin) {
                            throw new \Exception("Kodepos Pengirim ({$pesanan->pengirim_kodepos}) tidak dikenali server logistik. Solusi: Buka menu Edit Pesanan, ketik ulang dan pilih Kecamatan Pengirim dari dropdown, lalu Simpan.");
                        }
                        if (!$destination) {
                            throw new \Exception("Kodepos Penerima ({$pesanan->penerima_kodepos}) tidak dikenali server logistik. Solusi: Buka menu Edit Pesanan, ketik ulang dan pilih Kecamatan Penerima dari dropdown, lalu Simpan.");
                        }

                        // Jika aman, eksekusi API Autokirim
                        $autokirimCtrl = new \App\Http\Controllers\PesananAutokirimController();
                        $awbResult = $autokirimCtrl->_executeAutokirimApi($pesanan, $origin, $destination, null);

                        $pesanan->awb_number = $awbResult['awb'] ?? null;
                        $pesanan->tlc_code = $awbResult['reff_2'] ?? null;
                        $pesanan->reff_1 = $awbResult['reff_1'] ?? null;
                        $pesanan->pickup_point_code = $awbResult['pickup'] ?? null;
                        $pesanan->status = 'booking_created';

                        // 🔥 Gunakan metode_pembayaran
                        $pesanan->metode_pembayaran = 'cash';
                        $pesanan->save();

                        return redirect($returnUrl)->with('success', 'Pembayaran tunai berhasil diverifikasi oleh Admin & Resi diterbitkan.');

                    } catch (\Exception $e) {
                        // Menangkap error dengan rapi tanpa membuat halaman blank
                        return back()->with('error', 'Gagal memproses API: ' . $e->getMessage());
                    }
                } else {
                    $pesanan->payment_method = 'Cash / Tunai';
                    $pesanan->save();

                    // Otomatis tembak KiriminAja + catat keuangan lewat callback processor
                    \App\Http\Controllers\Admin\PesananController::processPesananCallback(
                        $pesanan->nomor_invoice,
                        'PAID',
                        ['source' => 'INVOICE_CASH_ADMIN']
                    );

                    return redirect($returnUrl)->with('success', 'Pembayaran tunai berhasil diverifikasi oleh Admin & Resi diterbitkan.');
                }
            } else {
                return back()->with('error', 'Akses ditolak! Metode Cash hanya dapat digunakan oleh Admin.');
            }
        }
        // ====================================================

        try {
            // 1. JIKA PILIH DOKU
            if ($gateway === 'DOKU_JOKUL') {
                $dokuService = new \App\Services\DokuJokulService();

                $customerData = [
                    'name' => $receiverName,
                    'email' => 'customer@tokosancaka.com',
                    'phone' => $receiverPhone
                ];

                $resDoku = $dokuService->createSpecificCheckoutPayment(
                    $nomorInvoiceFix,
                    $totalTagihan,
                    $customerData,
                    'DOKU_JOKUL',
                    null,
                    $returnUrl
                );

                if (isset($resDoku['success']) && $resDoku['success'] === true) {
                    $paymentUrl = $resDoku['payment_url'];
                } else {
                    return back()->with('error', 'Gagal membuat tagihan DOKU: ' . ($resDoku['message'] ?? 'Unknown Error'));
                }
            }
            // 2. JIKA PILIH BCA QRIS
            elseif ($gateway === 'BCA_QRIS') {
                $bcaService = app(\App\Http\Controllers\BcaController::class);
                $bcaReference = date('Ymd', strtotime($tanggalPesanan)) . str_pad($pesananId, 8, '0', STR_PAD_LEFT);
                $bcaResponse = $bcaService->generateQrisMpm([
                    'partnerReferenceNo' => $bcaReference,
                    'amount'             => $totalTagihan,
                    'merchantId'         => '123456789',
                    'terminalId'         => 'A1234567',
                    'qrOption'           => 'A'
                ]);
                if (!empty($bcaResponse) && ($bcaResponse['responseCode'] ?? '') === '2004700') {
                    if (!$isAutokirim) {
                        $pesanan->shipping_ref = $bcaResponse['referenceNo'];
                        $pesanan->payment_url = $bcaResponse['qrContent'];
                    } else {
                        // Cek apakah tabel autokirim punya kolom payment_url agar tidak error 1054 lagi
                        if (Schema::hasColumn('pesanan_autokirims', 'payment_url')) {
                            $pesanan->payment_url = $bcaResponse['qrContent'];
                        }
                    }
                    $paymentUrl = $returnUrl; // Refresh halaman
                } else {
                    return back()->with('error', 'Gagal membuat QRIS BCA: ' . ($bcaResponse['responseMessage'] ?? 'Unknown Error'));
                }
            }
            // 3. JIKA PILIH PAYPAL
            elseif ($gateway === 'PAYPAL') {
                $mode = Api::getValue('PAYPAL_MODE', 'global', 'sandbox');
                $clientId = Api::getValue('PAYPAL_CLIENT_ID', $mode);
                $secret = Api::getValue('PAYPAL_SECRET_1', $mode) ?: Api::getValue('PAYPAL_SECRET', $mode);
                $baseUrl = $mode === 'production' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

                $usdAmount = max(0.01, round($totalTagihan / 15000, 2));

                $response = Http::withBasicAuth($clientId, $secret)
                    ->asForm()->post($baseUrl . '/v1/oauth2/token', ['grant_type' => 'client_credentials']);

                if ($response->successful()) {
                    $token = $response->json()['access_token'];

                    $orderRes = Http::withToken($token)->post($baseUrl . '/v2/checkout/orders', [
                        'intent' => 'CAPTURE',
                        'purchase_units' => [[
                            'reference_id' => $nomorInvoiceFix,
                            'custom_id'    => $nomorInvoiceFix,
                            'amount'       => ['currency_code' => 'USD', 'value' => number_format($usdAmount, 2, '.', '')]
                        ]],
                        'payment_source' => [
                            'paypal' => [
                                'experience_context' => [
                                    'return_url' => $returnUrl,
                                    'cancel_url' => $returnUrl
                                ]
                            ]
                        ]
                    ]);

                    if ($orderRes->successful()) {
                        foreach ($orderRes->json()['links'] as $link) {
                            if ($link['rel'] === 'payer-action' || $link['rel'] === 'approve') {
                                $paymentUrl = $link['href'];
                                break;
                            }
                        }
                    } else {
                        return back()->with('error', 'Gagal memproses PayPal: ' . $orderRes->body());
                    }
                } else {
                    return back()->with('error', 'Kredensial PayPal tidak valid atau belum diatur di sistem.');
                }
            }
            // 4. JIKA PILIH DANA REGULER BINDING (API DIRECT SEPERTI TOPUP CONTROLLER)
            elseif ($gateway === 'DANA') {
                Log::info('DANA START for Invoice Table: ' . $nomorInvoiceFix);

                $danaSignature = app(\App\Services\DanaSignatureService::class);

                // Set config dinamis DANA agar signature dan request tidak gagal
                $danaMode = Api::getValue('dana_production_mode', 'global', '0');
                $isProduction = ($danaMode == '1');

                if ($isProduction) {
                    $merchantIdConf = Api::getValue('dana_prod_merchant_id', 'production', env('DANA_PROD_MERCHANT_ID'));
                    $partnerIdConf  = Api::getValue('dana_prod_client_id', 'production', env('DANA_PROD_CLIENT_ID'));
                    $baseUrl        = 'https://api.saas.dana.id';

                    config([
                        'services.dana.merchant_id'   => $merchantIdConf,
                        'services.dana.x_partner_id'  => $partnerIdConf,
                        'services.dana.private_key'   => Api::getValue('dana_prod_private_key', 'production', env('DANA_PROD_PRIVATE_KEY')),
                        'services.dana.client_secret' => Api::getValue('dana_prod_client_secret', 'production', env('DANA_PROD_CLIENT_SECRET')),
                        'services.dana.base_url'      => $baseUrl,
                        'services.dana.dana_env'      => 'PRODUCTION'
                    ]);
                } else {
                    $merchantIdConf = Api::getValue('dana_sandbox_merchant_id', 'sandbox', env('DANA_MERCHANT_ID'));
                    $partnerIdConf  = Api::getValue('dana_sandbox_client_id', 'sandbox', env('DANA_X_PARTNER_ID'));
                    $baseUrl        = 'https://api.sandbox.dana.id';

                    config([
                        'services.dana.merchant_id'   => $merchantIdConf,
                        'services.dana.x_partner_id'  => $partnerIdConf,
                        'services.dana.private_key'   => Api::getValue('dana_sandbox_private_key', 'sandbox', env('DANA_PRIVATE_KEY')),
                        'services.dana.client_secret' => Api::getValue('dana_sandbox_client_secret', 'sandbox', env('DANA_CLIENT_SECRET')),
                        'services.dana.base_url'      => $baseUrl,
                        'services.dana.dana_env'      => 'SANDBOX'
                    ]);
                }

                $timestamp = \Carbon\Carbon::now('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
                $expiryTime = \Carbon\Carbon::now('Asia/Jakarta')->addMinutes(30)->format('Y-m-d\TH:i:sP');

                $amountValue = number_format((float)$totalTagihan, 2, '.', '');

                $user = auth()->user();
                $userId = $user ? (string) $user->id_pengguna : 'GUEST' . rand(100, 999);
                $nickname = $user ? substr(preg_replace('/[^a-zA-Z0-9 ]/', '', $user->nama_lengkap), 0, 40) : 'Customer Sancaka';

                $bodyArray = [
                    "partnerReferenceNo" => (string) $nomorInvoiceFix,
                    "merchantId"         => $merchantIdConf,
                    "amount"             => [
                        "value"    => $amountValue,
                        "currency" => "IDR"
                    ],
                    "validUpTo"          => $expiryTime,
                    "urlParams"          => [
                        [
                            "url"        => $returnUrl, // KEMBALI KE INVOICE BILA SUKSES
                            "type"       => "PAY_RETURN",
                            "isDeeplink" => "N"
                        ],
                        [
                            "url"        => url('/dana/notify'),
                            "type"       => "NOTIFICATION",
                            "isDeeplink" => "N"
                        ]
                    ],
                    "additionalInfo"     => [
                        "mcc"     => "5732",
                        "envInfo" => [
                            "sourcePlatform"    => "IPG",
                            "terminalType"      => "SYSTEM",
                            "orderTerminalType" => "WEB"
                        ],
                        "order"   => [
                            "orderTitle"        => "Pembayaran " . $nomorInvoiceFix,
                            "scenario"          => "REDIRECT",
                            "merchantTransType" => "01",
                            "buyer"             => [
                                "externalUserId"   => $userId,
                                "externalUserType" => "MERCHANT_USER",
                                "nickname"         => $nickname
                            ],
                            "goods"             => [
                                [
                                    "name"            => "Pembayaran Pesanan",
                                    "merchantGoodsId" => "ITEM" . $nomorInvoiceFix,
                                    "description"     => "Pembayaran Tagihan Invoice",
                                    "category"        => "DIGITAL_GOODS",
                                    "price"           => [
                                        "value"    => $amountValue,
                                        "currency" => "IDR"
                                    ],
                                    "unit"            => "pcs",
                                    "quantity"        => "1"
                                ]
                            ]
                        ]
                    ]
                ];

                $jsonBody = json_encode($bodyArray, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                $accessToken = $danaSignature->getAccessToken();
                $path = '/payment-gateway/v1.0/debit/payment-host-to-host.htm';
                $signature = $danaSignature->generateSignature('POST', $path, $jsonBody, $timestamp);

                $headers = [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'X-PARTNER-ID'  => $partnerIdConf,
                    'X-EXTERNAL-ID' => Str::random(32),
                    'X-TIMESTAMP'   => $timestamp,
                    'X-SIGNATURE'   => $signature,
                    'Content-Type'  => 'application/json',
                    'CHANNEL-ID'    => '95221',
                    'ORIGIN'        => url('/'),
                ];

                $response = Http::withHeaders($headers)
                    ->withBody($jsonBody, 'application/json')
                    ->post($baseUrl . $path);

                $result = $response->json();
                Log::info('DANA Create Payment Result (Invoice):', $result ?? []);

                if (isset($result['responseCode']) && $result['responseCode'] == '2005400') {
                    $redirectUrl = $result['webRedirectUrl'] ?? $result['appLinkUrl'] ?? null;
                    if ($redirectUrl) {
                        $paymentUrl = $redirectUrl;
                    } else {
                        return back()->with('error', 'Gagal memproses DANA: URL Pembayaran tidak diterbitkan.');
                    }
                } else {
                    $errorCode = $result['responseCode'] ?? 'N/A';
                    return back()->with('error', 'Gagal dari DANA: ' . ($result['responseMessage'] ?? 'Unknown Error') . ' (Code: ' . $errorCode . ')');
                }
            }

            // 4.5. JIKA PILIH OTTOPAY (HOSTED SECURE PAGE v3.0.5)
            elseif ($gateway === 'OTTOPAY') {
                Log::info('OTTOPAY START for Invoice: ' . $nomorInvoiceFix);

                $merchantId = config('services.ottopay.merchant_id');
                $apiKey     = config('services.ottopay.api_key');
                $baseUrl    = rtrim(config('services.ottopay.base_url', 'https://dev-secure.ottopay.id'), '/');

                if (!$merchantId || !$apiKey) {
                    return back()->with('error', 'Kredensial OttoPay (Merchant ID / API Key) belum diatur di .env.');
                }

                // Format nomor HP ke 628xxx (sesuai contoh dokumen OttoPay: 6283833507372)
                $cleanPhone = preg_replace('/[^0-9]/', '', (string) $receiverPhone);
                if (str_starts_with($cleanPhone, '0')) {
                    $cleanPhone = '62' . substr($cleanPhone, 1);
                } elseif (!str_starts_with($cleanPhone, '62')) {
                    $cleanPhone = '6285745808809';
                }

                // OrderId OttoPay wajib unik & panjang 7 - 32 karakter (Halaman 7 PDF)
                $ottoOrderId = substr(preg_replace('/[^a-zA-Z0-9\-]/', '', $nomorInvoiceFix), 0, 32);
                if (strlen($ottoOrderId) < 7) {
                    $ottoOrderId = str_pad($ottoOrderId, 7, '0', STR_PAD_LEFT);
                }

                // Pisahkan firstName dan lastName
                $nameParts = explode(' ', trim($receiverName ?: 'Customer Sancaka'), 2);
                $firstName = $nameParts[0];
                $lastName  = $nameParts[1] ?? $firstName;

                // Body Request sesuai Section 1.1 Request Payment Url (Halaman 7-9 PDF)
                // Catatan: Jangan kirim promoCode jika kosong (Halaman 7 PDF)
                $bodyArray = [
                    'customerDetails' => [
                        'email'     => 'customer@tokosancaka.com',
                        'firstName' => $firstName,
                        'lastName'  => $lastName,
                        'phone'     => $cleanPhone,
                    ],
                    'expiryDuration' => '1h',
                    'transactionDetails' => [
                        'amount'        => (int) round($totalTagihan),
                        'currency'      => 'IDR',
                        'merchantName'  => 'SANCAKA EXPRESS 01',
                        'orderId'       => $ottoOrderId,
                        'paymentMethod' => 0, // 0 = Show All (QRIS, VA, Card)
                    ],
                ];

                // Generate Signature HMAC-SHA512 sesuai Appendix E OttoPay v3.0.5
                $timestamp = (string) time();
                $ottoCtrl  = app(\App\Http\Controllers\Api\OttoPayWebhookController::class);
                $signature = $ottoCtrl->generateOttoSignature($bodyArray, $timestamp, $apiKey);

                $headers = [
                    'Timestamp'     => $timestamp,
                    'Authorization' => 'Basic ' . base64_encode($merchantId),
                    'Signature'     => $signature,
                    'Content-Type'  => 'application/json',
                ];

                $response = Http::withHeaders($headers)
                    ->timeout(20)
                    ->post($baseUrl . '/payment-services/v2.2.0/api/token', $bodyArray);

                $resData = $response->json();
                Log::info('OTTOPAY Create Payment Response:', $resData ?? []);

                if (($resData['responseData']['statusCode'] ?? '') === '00' && !empty($resData['responseData']['endpointUrl'])) {
                    $paymentUrl = $resData['responseData']['endpointUrl'];
                } else {
                    $errMsg = $resData['responseDesc']
                        ?? ($resData['responseData']['statusMessage'] ?? 'Unknown Error dari OttoPay');
                    return back()->with('error', 'Gagal membuat tagihan OttoPay: ' . $errMsg);
                }
            }
            // 5. JIKA PILIH TRIPAY (OVO, DANA, VA MANDIRI, BNI, DLL)
            else {
                $mode = Api::getValue('TRIPAY_MODE', 'global', 'sandbox');
                $apiKey = Api::getValue('TRIPAY_API_KEY', $mode);
                $privateKey = Api::getValue('TRIPAY_PRIVATE_KEY', $mode);
                $merchantCode = Api::getValue('TRIPAY_MERCHANT_CODE', $mode);
                $baseUrl = $mode === 'production' ? 'https://tripay.co.id/api/transaction/create' : 'https://tripay.co.id/api-sandbox/transaction/create';

                $payload = [
                    'method' => $gateway,
                    'merchant_ref' => $nomorInvoiceFix,
                    'amount' => $totalTagihan,
                    'customer_name' => $receiverName,
                    'customer_email' => 'customer+'.Str::random(5).'@tokosancaka.com',
                    'customer_phone' => $receiverPhone,
                    'order_items' => [['sku' => 'SHIPPING', 'name' => 'Ongkos Kirim & Layanan', 'price' => $totalTagihan, 'quantity' => 1]],
                    'return_url' => $returnUrl, // KEMBALI KE INVOICE BILA SUKSES
                    'expired_time' => time() + (24 * 60 * 60),
                    'signature' => hash_hmac('sha256', $merchantCode . $nomorInvoiceFix . $totalTagihan, $privateKey),
                ];

                $response = Http::withHeaders(['Authorization' => 'Bearer ' . $apiKey])->post($baseUrl, $payload);
                $resData = $response->json();

                if (isset($resData['success']) && $resData['success'] === true) {
                    $paymentUrl = $resData['data']['checkout_url'];
                } else {
                    return back()->with('error', 'Gagal memproses metode pembayaran ini: ' . ($resData['message'] ?? 'Unknown Error'));
                }
            }

            // Simpan Link Pembayaran & Redirect Customer
            if ($paymentUrl) {
                if ($gateway !== 'BCA_QRIS') {
                    if (!$isAutokirim) {
                        $pesanan->payment_url = $paymentUrl;
                    } elseif (Schema::hasColumn('pesanan_autokirims', 'payment_url')) {
                        $pesanan->payment_url = $paymentUrl;
                    }
                }
                $pesanan->save();
                return redirect()->away($paymentUrl);
            }

        } catch (\Exception $e) {
            Log::error("Invoice Payment Error: " . $e->getMessage());
            return back()->with('error', 'Terjadi kesalahan sistem saat memuat metode pembayaran.');
        }

        return back()->with('error', 'Gagal mengarahkan ke halaman pembayaran.');
    }

    /**
     * Capture pembayaran PayPal & langsung tembak API KiriminAja / Autokirim
     */
    private function _captureAndProcessPayPal(string $paypalOrderId, ?Pesanan $pesanan, ?PesananAutokirim $autokirim, bool $isAutokirim): void
    {
        try {
            $mode = Api::getValue('PAYPAL_MODE', 'global', 'sandbox');
            $clientId = Api::getValue('PAYPAL_CLIENT_ID', $mode);
            $secret = Api::getValue('PAYPAL_SECRET_1', $mode) ?: Api::getValue('PAYPAL_SECRET', $mode);
            $baseUrl = $mode === 'production' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';

            $tokenRes = Http::withBasicAuth($clientId, $secret)
                ->asForm()->post($baseUrl . '/v1/oauth2/token', ['grant_type' => 'client_credentials']);

            if (!$tokenRes->successful()) {
                Log::error('PayPal Auto-Capture gagal ambil token: ' . $tokenRes->body());
                return;
            }

            $token = $tokenRes->json()['access_token'];

            $captureRes = Http::withToken($token)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->withBody('{}', 'application/json')
                ->post($baseUrl . "/v2/checkout/orders/{$paypalOrderId}/capture");

            $data = $captureRes->json();

            // Jika order sudah ter-capture sebelumnya, cek detail statusnya
            if (($data['details'][0]['issue'] ?? '') === 'ORDER_ALREADY_CAPTURED') {
                $checkRes = Http::withToken($token)->get($baseUrl . "/v2/checkout/orders/{$paypalOrderId}");
                $data = $checkRes->json();
            }

            if (($data['status'] ?? '') === 'COMPLETED') {
                if (!$isAutokirim && $pesanan) {
                    if (strtoupper($pesanan->payment_method) !== 'PAYPAL') {
                        $pesanan->payment_method = 'PAYPAL';
                        $pesanan->save();
                    }

                    \App\Http\Controllers\Admin\PesananController::processPesananCallback(
                        $pesanan->nomor_invoice,
                        'PAID',
                        [
                            'source'          => 'PAYPAL_INVOICE_RETURN',
                            'paypal_order_id' => $paypalOrderId
                        ]
                    );
                } elseif ($isAutokirim && $autokirim && empty($autokirim->awb_number) && strtolower($autokirim->status) !== 'booking_created') {
                    $origin = AutoKirim::where('district_id', $autokirim->pengirim_district_id)
                        ->orWhere('zip', trim($autokirim->pengirim_kodepos))
                        ->first();
                    $destination = AutoKirim::where('district_id', $autokirim->penerima_district_id)
                        ->orWhere('zip', trim($autokirim->penerima_kodepos))
                        ->first();

                    if ($origin && $destination) {
                        $autokirimCtrl = new \App\Http\Controllers\PesananAutokirimController();
                        $awbResult = $autokirimCtrl->_executeAutokirimApi($autokirim, $origin, $destination, null);

                        $autokirim->awb_number = $awbResult['awb'] ?? null;
                        $autokirim->tlc_code = $awbResult['reff_2'] ?? null;
                        $autokirim->reff_1 = $awbResult['reff_1'] ?? null;
                        $autokirim->pickup_point_code = $awbResult['pickup'] ?? null;
                        $autokirim->status = 'booking_created';
                        $autokirim->metode_pembayaran = 'PAYPAL';
                        $autokirim->save();
                    }
                }
            }
        } catch (\Exception $e) {
            Log::error("PayPal Auto-Capture Exception ({$paypalOrderId}): " . $e->getMessage());
        }
    }
}
