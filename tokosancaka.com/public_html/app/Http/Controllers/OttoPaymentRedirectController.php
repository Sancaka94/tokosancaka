<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class OttoPaymentRedirectController extends Controller
{
    /**
     * Merchant URL: Customer klik tombol "Batal" di halaman OttoPay
     */
    public function cancel(Request $request)
    {
        Log::info('OttoPay Redirect - Cancel:', $request->all());

        return view('payment.otto.status', [
            'status'  => 'cancel',
            'title'   => 'Pembayaran Dibatalkan',
            'message' => 'Anda telah membatalkan proses pembayaran melalui OttoPay.',
            'data'    => $request->all(),
        ]);
    }

    /**
     * Success URL: Pembayaran QRIS & Card berhasil
     */
    public function success(Request $request)
    {
        Log::info('OttoPay Redirect - Success:', $request->all());

        return view('payment.otto.status', [
            'status'  => 'success',
            'title'   => 'Pembayaran Berhasil',
            'message' => 'Terima kasih, pembayaran Anda telah berhasil diproses.',
            'data'    => $request->all(),
        ]);
    }

    /**
     * Failed URL: Pembayaran QRIS & Card gagal
     */
    public function failed(Request $request)
    {
        Log::info('OttoPay Redirect - Failed:', $request->all());

        return view('payment.otto.status', [
            'status'  => 'failed',
            'title'   => 'Pembayaran Gagal',
            'message' => 'Maaf, transaksi pembayaran Anda gagal diproses. Silakan coba kembali.',
            'data'    => $request->all(),
        ]);
    }

    /**
     * VA URL: Customer memilih Virtual Account dan klik "Selesai"
     */
    public function vaFinish(Request $request)
    {
        Log::info('OttoPay Redirect - VA Finish:', $request->all());

        return view('payment.otto.status', [
            'status'  => 'pending_va',
            'title'   => 'Instruksi Virtual Account Selesai',
            'message' => 'Silakan selesaikan transfer ke nomor Virtual Account Anda. Status pesanan akan otomatis diperbarui setelah pembayaran diterima.',
            'data'    => $request->all(),
        ]);
    }
}
