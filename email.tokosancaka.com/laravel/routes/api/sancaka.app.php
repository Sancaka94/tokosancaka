<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Mobile\EmailController;
use App\Http\Middleware\VerifyMobileAppClient;

// Dilindungi Sanctum Token + Validasi Klien Mobile + Rate Limiter Bertingkat
Route::middleware(['auth:sanctum', VerifyMobileAppClient::class])
    ->prefix('mobile/email')
    ->group(function () {

        // Jalur Baca & Update (Maks 60 request per menit per user)
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('/status', [EmailController::class, 'status']);
            Route::get('/fetch', [EmailController::class, 'fetch']);
            Route::get('/search-users', [EmailController::class, 'searchUsers']);

            // Kunci {id} hanya angka agar path lain tidak salah masuk ke show() & membuka koneksi IMAP
            Route::get('/{id}', [EmailController::class, 'show'])->whereNumber('id');
            Route::put('/{id}', [EmailController::class, 'update'])->whereNumber('id');

            // Menggunakan POST agar aman menerima array `ids` dari React Native
            Route::post('/delete', [EmailController::class, 'destroy']);
        });

        // Jalur Registrasi Akun Webmail Baru (Maks 5 percobaan per menit per user)
        Route::middleware('throttle:5,1')
            ->post('/register', [EmailController::class, 'register']);

        // Jalur Kirim Email SMTP (Maks 15 email per menit per user agar reputasi IP server aman)
        Route::middleware('throttle:15,1')
            ->post('/send', [EmailController::class, 'send']);
    });
