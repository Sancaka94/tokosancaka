<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use App\Http\Middleware\RoleMiddleware;
use App\Services\KiriminAjaService;
use App\Models\Post;
use App\Http\Controllers\Api\Mobile\AuthController;
use App\Http\Controllers\Rsud\AdminOrderObatController;
use App\Http\Controllers\PayPalController;
use App\Http\Controllers\AdminOrderOjekController;
use App\Http\Controllers\PesananAutokirimController;
use App\Http\Controllers\RegisterDriverOnlineController;
use App\Http\Controllers\Customer\TopupDanaController;
use App\Http\Controllers\RabItemController;
use App\Http\Controllers\ProyekController;

use App\Http\Controllers\Api\BotOrderController;
use App\Http\Controllers\Api\TemplateWhatsAppController;
use App\Http\Controllers\Api\AwbFollowupController;
use App\Http\Controllers\WhatsappController;

// =========================================================================
// 1. IMPORT CONTROLLER (LENGKAP)
// =========================================================================

// Auth & Users
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\ProfileSetupController;
use App\Http\Controllers\Customer\ProfileController as CustomerProfileController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\Customers\DataPenggunaController;
use App\Http\Controllers\PelangganController;
use App\Http\Controllers\PublicPelangganController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\DanaPpobDigitalGoodsController; // <-- TAMBAHKAN INI DI ATAS
use App\Http\Controllers\Admin\AutoKirimController;
// blok IP BOT
use App\Http\Controllers\Admin\BlockedIpController;
// Telegram Group
use App\Http\Controllers\TelegramGroupController;
// Kontak & Chat
use App\Http\Controllers\Customer\ProfileController;
use App\Http\Controllers\MarketplacePpobController;
// Pembayaran
use App\Http\Controllers\PembayaranController;
use App\Http\Controllers\GeneretBarcodeController;

// Core Logic
use App\Http\Controllers\AdminController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\WilayahController;
use App\Http\Controllers\KodePosController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\PondokController;
use App\Http\Controllers\Api\KontakController; // API
use App\Http\Controllers\Customer\KontakController as CustomerKontakController;
use App\Http\Controllers\SeminarController;

// Products & Marketplace
use App\Http\Controllers\EtalaseController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductReviewController;
use App\Http\Controllers\Customer\MarketplaceController as CustomerMarketplaceController;
use App\Http\Controllers\Admin\MarketplaceController as AdminMarketplaceController;
use App\Http\Controllers\Admin\MarketplaceController; // Alias jika dipakai
use App\Http\Controllers\Customer\CategoryController;
use App\Http\Controllers\Admin\CategoryAttributeController;
use App\Http\Controllers\Admin\SliderController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\CartController; // <--- TAMBAHKAN INI

// Orders & Shipping
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\Customer\CheckoutController as CustomerCheckoutController;
use App\Http\Controllers\CustomerOrderController;
use App\Http\Controllers\CekOngkirController;
use App\Http\Controllers\CourierController;
use App\Http\Controllers\Admin\PesananController as AdminPesananController;
use App\Http\Controllers\Admin\PesananController; // Alias
use App\Http\Controllers\Admin\AdminOrderController;
use App\Http\Controllers\Admin\SpxScanController;
use App\Http\Controllers\Admin\BarcodeController;
use App\Http\Controllers\Customer\KoliController;
use App\Http\Controllers\Admin\KoliController as AdminKoliController;
use App\Http\Controllers\KirimAjaController;

// ################ RSUD SOEROTO NGAWI ###################
use App\Http\Controllers\Rsud\BookingObatRsudController;

// ################ Deliveree ############################endregion
use App\Http\Controllers\DelivereeApiController;


// Payment
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\DanaController;
use App\Http\Controllers\DokuPaymentController;
use App\Http\Controllers\TestOrderController;
use App\Http\Controllers\Admin\WalletController;
use App\Http\Controllers\Admin\AdminSaldoTransferController;

// PPOB & Digital
use App\Http\Controllers\PpobController;
use App\Http\Controllers\PpobProductController;
use App\Http\Controllers\Customer\PpobCheckoutController;
use App\Http\Controllers\Customer\PpobHistoryController;
use App\Http\Controllers\Customer\AgentProductController;
use App\Http\Controllers\Customer\AgentRegistrationController;
use App\Http\Controllers\Customer\TopUpController;
use App\Http\Controllers\Customer\AgentTransactionController;
use App\Http\Controllers\Admin\AdminPpobController;
use App\Http\Controllers\DigiflazzWebhookController;

// Chat & Support
use App\Http\Controllers\Admin\ChatController as AdminChatController;
use App\Http\Controllers\CustomerChatController;
use App\Http\Controllers\Admin\EmailController;
use App\Http\Controllers\Admin\ImapController;
use App\Http\Controllers\NotifikasiCustomerController;
use App\Http\Controllers\ChatController;


// Admin Tools
use App\Http\Controllers\Admin\LaporanKeuanganController;
use App\Http\Controllers\Admin\CoaController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\PostController;
use App\Http\Controllers\Admin\ApiSettingsController;
use App\Http\Controllers\Admin\AdminReviewController;
use App\Http\Controllers\Admin\AdminLogController;
use App\Http\Controllers\SellerRegisterController;
use App\Http\Controllers\SellerReviewController;
use App\Http\Controllers\Admin\PerizinanController;
use App\Http\Controllers\Admin\SancakaExpressController;
use App\Http\Controllers\Admin\WhitelistController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoicePesananController;
use App\Http\Controllers\CashflowController;
use App\Http\Controllers\AdminPricelistController;
use App\Http\Controllers\Admin\ProdukController; // Pastikan namespace controller sesuai
use App\Http\Controllers\Auth\Customer\CustomerLoginController;
use App\Http\Controllers\ShortUrlController;

use Spatie\Honeypot\ProtectAgainstSpam;


Route::post('/v1/bot/create-order', [BotOrderController::class, 'createOrder']);

Route::post('/v1/bot/kirim-tombol-ongkir', [BotOrderController::class, 'botKirimTombolOngkir'])
    ->middleware('throttle:15,1')
    ->name('bot.kirim-tombol-ongkir');

Route::post('/v1/bot/whatsapp-interactive', [BotOrderController::class, 'botWhatsAppInteractive'])
    ->middleware('throttle:30,1')
    ->name('bot.whatsapp-interactive');

Route::post('/v1/bot/whatsapp-interactive', [BotOrderController::class, 'botWhatsAppInteractive'])
    ->middleware('throttle:30,1')
    ->name('bot.whatsapp-interactive');

Route::prefix('v1/bot/templates')->group(function () {
    Route::get('/', [TemplateWhatsAppController::class, 'index'])->name('bot.templates.index');
    Route::post('/', [TemplateWhatsAppController::class, 'store'])->name('bot.templates.store');
    Route::post('/create-sancaka-pembuka', [TemplateWhatsAppController::class, 'createSancakaPembuka'])->name('bot.templates.create_sancaka_pembuka');
    Route::get('/{id}', [TemplateWhatsAppController::class, 'show'])->name('bot.templates.show');
    Route::delete('/{id}', [TemplateWhatsAppController::class, 'destroy'])->name('bot.templates.destroy');
});

Route::post('/v1/bot/draft-status', [BotOrderController::class, 'botDraftStatus'])
    ->middleware('throttle:60,1')
    ->name('bot.draft-status');

Route::post('/v1/bot/cek-resi', [TrackingController::class, 'botCekResi'])
    ->middleware('throttle:20,1')
    ->name('bot.cek-resi');

Route::post('/v1/bot/tracking', [BotOrderController::class, 'botTracking'])
    ->middleware('throttle:20,1')
    ->name('bot.tracking');

Route::post('/v1/bot/ongkir-list', [BotOrderController::class, 'botShippingList'])
    ->middleware('throttle:20,1')
    ->name('bot.ongkir-list');

Route::post('/v1/bot/kirim-paket', [BotOrderController::class, 'botKirimPaket'])
    ->middleware('throttle:10,1')
    ->name('bot.kirim-paket');

Route::post('/v1/bot/cek-ongkir', [BotOrderController::class, 'checkShippingCost'])
    ->middleware('throttle:10,1')
    ->name('bot.cek-ongkir');

Route::post('/webhook/apicoid', [BotOrderController::class, 'botWhatsAppInbound'])
    ->name('webhook.apicoid');

Route::post('/webhook/whatsapp/apicoid', [BotOrderController::class, 'botWhatsAppInbound'])
    ->name('webhook.whatsapp.apicoid');


Route::post('/register', [CustomerRegisterController::class, 'register'])
    ->middleware(ProtectAgainstSpam::class);





// Website fontend WA Integration
//use App\Http\Controllers\WhatsappController;

// Komplain Chat dan Pencairan Dana Marketplace
use App\Http\Controllers\Customer\PesananActionController;

use App\Http\Controllers\Toko\DokuRegistrationController;

//Tools Broadcast Pesan WA
use App\Http\Controllers\BroadcastController;

//Aplikasi Python AI Detection
use App\Http\Controllers\DetectionController;

//Telegram Bot
use App\Http\Controllers\TelegramPpobController;

// Dashboard DANA Merchant
use App\Http\Controllers\Customer\DashboardController;

// DATA LAPORAN KEUANGAN
use App\Http\Controllers\Admin\KeuanganController;

use App\Http\Controllers\Admin\LabaRugiController;

use App\Http\Controllers\Admin\AkuntansiController;

use App\Http\Controllers\PushWaController;

use App\Http\Controllers\Auth\Customer\CustomerForgotPasswordController;

use App\Http\Controllers\Admin\EscrowController;

use App\Http\Controllers\PpobIakController;

use App\Http\Controllers\NotaController;

use App\Http\Controllers\Api\Mobile\TicketingController;

use App\Http\Controllers\DanaWebhookController;
use App\Http\Controllers\ApiMapboxController;
use App\Http\Controllers\Auth\Admin\AdminLoginController;

use App\Http\Controllers\OttoPaymentRedirectController;

// Redirect URLs untuk OttoPay Secure Page
Route::prefix('payment/otto')->name('otto.redirect.')->group(function () {
    Route::match(['get', 'post'], '/cancel', [OttoPaymentRedirectController::class, 'cancel'])->name('cancel');
    Route::match(['get', 'post'], '/success', [OttoPaymentRedirectController::class, 'success'])->name('success');
    Route::match(['get', 'post'], '/failed', [OttoPaymentRedirectController::class, 'failed'])->name('failed');
    Route::match(['get', 'post'], '/va-finish', [OttoPaymentRedirectController::class, 'vaFinish'])->name('va_finish');
});




Route::prefix('admin/wa-monitor')->name('admin.wa-monitor.')->middleware(['auth', 'admin'])->group(function () {

    Route::get('/', [\App\Http\Controllers\Api\BotOrderController::class, 'monitorIndex'])->name('index');

    Route::delete('/destroy-bulk', [\App\Http\Controllers\Api\BotOrderController::class, 'monitorDestroyBulk'])->name('destroy.bulk');

    Route::delete('/{id}', [\App\Http\Controllers\Api\BotOrderController::class, 'monitorDestroy'])->name('destroy');

    // TAMBAHKAN INI DI SINI
    Route::post('/check-payment/{invoice}', [
        \App\Http\Controllers\Api\BotOrderController::class,
        'checkDokuPayment'
    ])->name('check-payment');

    Route::post('/hit-doku/{id}', [
        \App\Http\Controllers\Api\BotOrderController::class,
        'hitDokuPayload'
    ])->name('hit-doku');

}); // JANGAN DIHAPUS



Route::get('/freeze', function () {
    return view('auth.freeze');
})->name('freeze');

Route::get('/sync-driver-lama', [RegisterDriverOnlineController::class, 'syncExistingDrivers']);

// Route untuk menampilkan form login admin
Route::get('/admin/login', [AdminLoginController::class, 'showLoginForm'])->name('admin.login');

// Route untuk memproses data dari form login admin
Route::post('/admin/login', [AdminLoginController::class, 'login']);

// API Mapbox Route
Route::get('/api/mapbox/calculate', [\App\Http\Controllers\ApiMapboxController::class, 'calculateRoute']);


// 1. Link untuk membuka halaman form login (Tetap sama)
Route::get('/auth/dharmawisata/login', function () {
    return view('auth.dharmawisata.login');
})->name('dharmawisata.login.view');

// 2. Link untuk memproses form (UBAH sessionLogin MENJADI handleFormLogin)
Route::post('/auth/dharmawisata/login-proses', [TicketingController::class, 'handleFormLogin'])
    ->name('api.dharmawisata.login');



Route::get('/cek-sistem-sancaka', function () {
    // 1. Cek Koneksi Database
    try {
        DB::connection()->getPdo();
        $dbStatus = "BERHASIL TERHUBUNG ✅";
        $dbName = DB::connection()->getDatabaseName();
    } catch (\Exception $e) {
        $dbStatus = "GAGAL TERHUBUNG ❌: " . $e->getMessage();
        $dbName = "-";
    }

    // 2. Ambil Data Sistem
    $data = [
        'Server IP (Shared/VPS)' => $_SERVER['SERVER_ADDR'] ?? 'Hidden',
        'Client IP (Anda)' => $_SERVER['REMOTE_ADDR'],
        'Hostname' => gethostname(),
        'PHP Version' => phpversion(),
        'Framework' => app()->version(),
        'Environment' => app()->environment(),
        '--- DATABASE INFO ---' => '----------------',
        'DB Connection Status' => $dbStatus,
        'DB Host (Config)' => Config::get('database.connections.mysql.host'),
        'DB Port' => Config::get('database.connections.mysql.port'),
        'DB Database Name' => $dbName,
        'DB Username' => Config::get('database.connections.mysql.username'),
        '--- PATH INFO ---' => '----------------',
        'Base Path' => base_path(),
        'Public Path' => public_path(),
    ];

    // Tampilkan
    echo "<pre style='background:#1a202c; color:#00ff00; padding:20px; font-family:monospace; font-size:14px;'>";
    echo "=== SANCAKA SYSTEM DIAGNOSTIC ===\n\n";
    foreach ($data as $key => $value) {
        echo str_pad($key, 25) . ": " . $value . "\n";
    }
    echo "</pre>";
});


Route::any('/telegram-webhook', [TelegramPpobController::class, 'handle']);

// 1. Jalur Utama AI (Menerima Gambar dari Kamera)
Route::post('/detect/process', [DetectionController::class, 'process'])->name('detection.process');

// 1. Route Halaman Utama Scanner
Route::get('/apps', function () {
    return view('apps');
})->name('apps.index');

Route::get('/about', function () {
    return view('about');
})->name('about');

Route::view('/doc/api/drive/sancaka/v1', 'docs.api-drive-sancaka-v1')
    ->name('docs.api.drive.sancaka.v1');


// ROUTE UTAMA CETAK THERMAL (Top Level)
// Menggunakan parameter {resi} agar bisa menangkap ID Transaksi/Resi secara dinamis
Route::get('/{resi}/cetak_thermal', [PesananController::class, 'cetakThermal'])
    ->name('cetak.thermal.clean');

// Route::get('/blog', [BlogController::class, 'blogIndex'])->name('blog.index');

// =========================================================================
// 2. PUBLIC ROUTES (GUEST / AKSES UMUM)
// =========================================================================

Route::get('/', function () { return view('home'); })->name('home');
Route::get('/ujiserver', [\App\Http\Controllers\UjicobaServerController::class, 'index'])->name('ujiserver.index');

// Route untuk memproses form Hubungi Kami (Publik)
// Menjadi seperti ini:
Route::post('/hubungi-kami/kirim', [\App\Http\Controllers\Admin\EmailController::class, 'submitContactForm'])
    ->middleware(\Spatie\Honeypot\ProtectAgainstSpam::class)
    ->name('contact.submit');

Route::get('/privacy-policy', function () { return view('privacy-policy'); })->name('privacy.policy');
Route::get('/terms-and-conditions', function () { return view('terms'); })->name('terms.conditions');

// Auth Files
require __DIR__.'/auth.php';
if(file_exists(__DIR__.'/web/auth.php')) require __DIR__.'/web/auth.php';
if(file_exists(__DIR__.'/web/public.php')) require __DIR__.'/web/public.php';
if(file_exists(__DIR__.'/web/pondok.php')) require __DIR__.'/web/pondok.php';

Route::get('/auth/google', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'redirectToGoogle'])->name('login.google');
Route::get('/auth/google/callback', [\App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'handleGoogleCallback']);

// =========================================================================
// TAMBAHAN: ROUTE REGISTER GOOGLE (SOCIALITE)
// =========================================================================
Route::get('/auth/google/register', [\App\Http\Controllers\Auth\Customer\CustomerRegisterController::class, 'redirectToGoogle'])->name('register.google');
Route::get('/auth/google/register/callback', [\App\Http\Controllers\Auth\Customer\CustomerRegisterController::class, 'handleGoogleCallback']);

Route::post('/dharmawisata/login', [App\Http\Controllers\Api\Mobile\TicketingController::class, 'sessionLogin'])->name('api.dharmawisata.login');

// Register Success
Route::get('/register/success/{no_wa}', function ($no_wa) {
    return view('auth.register-success', compact('no_wa'));
})->name('register.success');
// Route::get('customer/profile/setup/{token}', [CustomerProfileController::class, 'setup'])->name('customer.profile.setup');


// BENAR
Route::post('/webhook/fonnte', [WhatsappController::class, 'webhook']);

// ==========================
// WHATSAPP INTEGRATION
// ==========================

Route::get('/whatsapp', [WhatsappController::class, 'index'])->name('whatsapp.index');
Route::post('/whatsapp/send', [WhatsappController::class, 'sendMessage'])->name('whatsapp.send');


// Tracking & Ongkir (Public)
Route::get('/tracking', [TrackingController::class, 'showTrackingPage'])->name('tracking.index');
Route::get('/tracking/search', [TrackingController::class, 'showTrackingPage'])->name('tracking.search');
Route::get('/tracking/refresh', [TrackingController::class, 'refresh'])->name('tracking.refresh');
Route::get('/tracking/cetak-thermal/{resi}', [TrackingController::class, 'cetakThermal'])->name('tracking.cetak_thermal');
Route::get('/tracking/cetak-resi/{resi}', [TrackingController::class, 'cetakThermal'])->name('cetak_thermal');
// Route untuk mem-proxy gambar bukti pengiriman
Route::get('/tracking/image-proxy', [App\Http\Controllers\TrackingController::class, 'imageProxy'])->name('tracking.image_proxy');


Route::get('/kirimaja/cek-ongkir', [CustomerOrderController::class, 'cek_Ongkir'])->name('kirimaja.cekongkir');
Route::get('/koli/cek-ongkir', [KoliController::class, 'cekOngkirMulti'])->name('public.koli.cekOngkirMulti'); // Akses publik
Route::post('/koli/cek-ongkir', [KoliController::class, 'cekOngkirMulti'])->name('koli.cekOngkirMulti');

// KiriminAja API
Route::get('/kirimaja/set_callback', [KirimAjaController::class, 'setCallback']);
Route::get('/kiriminaja/search-address', function (Request $request, KiriminAjaService $kiriminAja) {
    $query = $request->get('q');
    if (!$query) return response()->json(['status' => false, 'text' => 'Query kosong', 'data' => []]);
    return response()->json($kiriminAja->searchAddress($query));
});

Route::get('/api/cari-alamat', [CustomerOrderController::class, 'searchAddressApi'])->name('api.address.search');
// Route API Pencarian Alamat (Global Auth)
Route::get('/api/cari-alamat-kontak', [App\Http\Controllers\Customer\KontakController::class, 'searchAddressApi'])
    ->name('api.alamat.search');

// ==========================================
// API PENCARIAN KONTAK (Dipanggil oleh Alpine.js Blade)
// ==========================================
Route::get('/api/search-kontak', function (\Illuminate\Http\Request $request) {
    $keyword = $request->query('q');

    if (!$keyword || strlen($keyword) < 2) {
        return response()->json([]);
    }

    $query = \App\Models\Kontak::query();

    // Jika yang login BUKAN Admin (User ID 4), batasi hanya kontaknya sendiri
    if (auth()->id() != 4) {
        $query->where('user_id', auth()->id());
    }

    $kontaks = $query->where(function($q) use ($keyword) {
            $q->where('nama', 'like', "%{$keyword}%")
              ->orWhere('no_hp', 'like', "%{$keyword}%");
        })
        ->limit(15) // Limit sedikit dilebarkan untuk admin
        ->get();

    return response()->json($kontaks);
})->middleware('auth');

// =========================================================================
// RUTE PESANAN PUBLIK (FIX ERROR ROUTE NOT FOUND)
// =========================================================================
Route::get('/pesanan/public/create', [\App\Http\Controllers\CustomerOrderController::class, 'create'])->name('pesanan.public.create');
Route::post('/pesanan/public/store', [\App\Http\Controllers\CustomerOrderController::class, 'store'])->name('pesanan.public.store');
Route::get('/pesanan/public/channels', [\App\Http\Controllers\CustomerOrderController::class, 'getTripayChannels'])->name('pesanan.public.get_channels');
Route::get('/pesanan/public/success', [\App\Http\Controllers\CustomerOrderController::class, 'success'])->name('pesanan.public.success');

// Marketplace Public
Route::get('/etalase', [EtalaseController::class, 'index'])->name('etalase.index');
Route::get('/etalase/category/{category:slug}', [EtalaseController::class, 'showCategory'])->name('public.categories.show');
Route::get('/etalase/kategori/{slug}', [EtalaseController::class, 'showCategory'])->name('etalase.category-show');
Route::get('/products/{product:slug}', [EtalaseController::class, 'show'])->name('products.show');
Route::get('/jasa/{id}/{slug?}', [\App\Http\Controllers\EtalaseController::class, 'showJasa'])->name('etalase.jasa-show');
Route::get('/toko/{name}', [EtalaseController::class, 'profileToko'])->name('toko.profile');
Route::get('/marketplace', [CustomerMarketplaceController::class, 'index'])->name('katalog.index'); // Nama route ini penting
Route::get('/marketplace/category/{category:slug}', [CategoryController::class, 'show'])->name('marketplace.categories.show');
Route::get('/pelanggan', [PublicPelangganController::class, 'index'])->name('pelanggan.public.index');

    // Fitur Multi Koli Admin (YANG BARU ANDA BUAT)
    Route::get('/admin/pesanan/buat-multi', [KoliController::class, 'create'])->name('admin.pesanan.create_multi');
    Route::post('/admin/pesanan/store-multi', [KoliController::class, 'store'])->name('admin.koli.store');
    Route::post('/pesanan/store-single', [KoliController::class, 'storeSingle'])->name('admin.koli.store_single');
    Route::post('/cek-ongkir', [KoliController::class, 'cek_Ongkir'])->name('admin.koli.cek_ongkir');

// PPOB Public
Route::get('/daftar-harga', [PublicController::class, 'pricelist'])->name('public.pricelist');
Route::get('/layanan/{slug}', [PublicController::class, 'showCategory'])->name('public.category');
Route::get('/debug-digi', [PpobController::class, 'debugDirect']);

// Group Etalase PPOB
Route::prefix('etalase/ppob')->name('ppob.')->group(function () {
    Route::get('/digital/{slug}', [PpobController::class, 'index'])->name('category');
    Route::post('/check-bill', [PpobController::class, 'checkBill'])->name('check.bill');
    Route::post('/check-pln-prabayar', [PpobController::class, 'checkPlnPrabayar'])->name('check.pln.prabayar');
    Route::post('/transaction', [PpobController::class, 'store'])->name('store');
});

// AJAX PPOB Public
Route::post('/ppob/check-bill', [PpobController::class, 'checkBill'])->name('ppob.check.bill');
Route::post('/ppob/check-pln-prabayar', [PpobController::class, 'checkPlnPrabayar'])->name('ppob.check.pln.prabayar');

// Blog & Content
Route::get('/feed', [BlogController::class, 'generateFeed'])->name('feed');
Route::get('/blog/posts/{post}', [BlogController::class, 'show']);
Route::get('/load-more-posts', [BlogController::class, 'loadMore'])->name('blog.posts.loadMore');
Route::get('/pondok', [PondokController::class, 'index'])->name('pondok.index');

// Utilities
Route::get('/cek-ip-hosting', function () {
    try {
        $response = \Illuminate\Support\Facades\Http::withoutVerifying()->get('https://api.ipify.org?format=json');
        return response()->json(['real_ip_hosting' => $response->json()['ip']]);
    } catch (\Exception $e) { return "Gagal: " . $e->getMessage(); }
});

// ==========================================
// SITEMAP XML (SEO)
// ==========================================
Route::get('/sitemap.xml', function () {
    // Pastikan memanggil model secara absolut agar aman
    $posts = \App\Models\Post::where('status', 'published')->latest()->get();

    return response()->view('sitemap', compact('posts'))
                     ->header('Content-Type', 'text/xml');
});

Route::get('/controllers-list', function () {
    $files = File::allFiles(app_path('Http/Controllers'));
    $controllers = collect($files)->map(function ($file) {
        $relativePath = str_replace(app_path('Http/Controllers') . '/', '', $file->getPathname());
        return 'App\\Http\\Controllers\\' . str_replace(['/', '.php'], ['\\', ''], $relativePath);
    });
    return view('controllers-list', compact('controllers'));
});

// Test Doku
Route::get('/test/doku/simple', [TestOrderController::class, 'testSimplePayment'])->name('test.doku.simple');
Route::get('/test/doku/marketplace', [TestOrderController::class, 'testMarketplacePayment'])->name('test.doku.marketplace');

// =========================================================================
// 3. WEBHOOKS & CALLBACKS (NO AUTH)
// =========================================================================
Route::post('/digiflazz/webhook', [DigiflazzWebhookController::class, 'handle'])->name('digiflazz.webhook');
Route::post('/dana/notification', [DanaController::class, 'handleNotification'])->name('dana.payment.notify');

// Webhook BCA SNAP API
Route::post('/api/bca/access-token/b2b', [\App\Http\Controllers\BcaController::class, 'generateB2bToken']);
Route::post('/api/bca/qr/qr-mpm-notify', [\App\Http\Controllers\BcaController::class, 'handleQrisNotify']);

// PPOB DANA
// --- AWAL RUTE DANA PPOB DIGITAL GOODS ---
// URL: tokosancaka.com/destination/inquiry
Route::post('/destination/inquiry', [DanaPpobDigitalGoodsController::class, 'destinationInquiry']);
// URL: tokosancaka.com/order/create
Route::post('/order/create', [DanaPpobDigitalGoodsController::class, 'createOrder']);
// URL: tokosancaka.com/order/detail
Route::post('/order/detail', [DanaPpobDigitalGoodsController::class, 'getOrderDetail']);

Route::post('/product', [DanaPpobDigitalGoodsController::class, 'getProductList']);
// --- AKHIR RUTE DANA PPOB DIGITAL GOODS ---


Route::post('/callback/tripay', [CheckoutController::class, 'TripayCallback'])->name('payment.callback.tripay');
Route::get('/pesanan/get-tripay-channels', [App\Http\Controllers\Admin\PesananController::class, 'getTripayChannels'])->name('admin.pesanan.get_channels');
Route::get('/customer/pesanan/get-channels', [App\Http\Controllers\Customer\PesananController::class, 'getTripayChannels'])->name('customer.pesanan.get_channels');

Route::prefix('payment')->group(function () {
    Route::post('/callback', [PaymentController::class, 'handleCallback'])->name('payment.callback');
    Route::post('/callback/refund', [PaymentController::class, 'handleRefundCallback'])->name('payment.callback.refund');
    Route::post('/callback/code', [PaymentController::class, 'handleCodeCallback'])->name('payment.callback.code');
});

// LOG LOG: Route halaman pembayaran murni dinamis berbasis database
Route::get('/googlepay', function () {
    // 1. Ambil Mode Aktif (sandbox / production)
    $mode = \App\Models\Api::getValue('PAYPAL_MODE', 'global', 'sandbox');

    // 2. Ambil Kredensial sesuai Mode yang aktif
    $paypalClientId = \App\Models\Api::getValue('PAYPAL_CLIENT_ID', $mode);

    // 3. Setup parameter transaksi secara dinamis (Bisa Anda hubungkan dengan data keranjang/invoice nanti)
    $transaction = [
        'amount'       => '100.00', // Contoh nominal dinamis
        'currency'     => 'USD',    // Mata uang dinamis
        'country_code' => 'US'      // Kode negara dinamis
    ];

    return view('googlepay', compact('paypalClientId', 'mode', 'transaction'));
})->name('googlepay.index');

// LOG LOG: API Endpoint internal untuk diakses SDK Google Pay & PayPal v6 Button dari Frontend
Route::prefix('paypal/orders')->name('paypal.orders.')->group(function () {
    Route::post('/create', [App\Http\Controllers\PayPalController::class, 'createOrder'])->name('create');
    Route::post('/{order}/capture', [App\Http\Controllers\PayPalController::class, 'captureOrder'])->name('capture');
});

// =========================================================================
// ✅ FIX ROUTE DASHBOARD (KONSOLIDASI AGAR TIDAK LOOPING REDIRECT)
// =========================================================================
Route::middleware(['auth', 'verified'])->group(function () {

    // 1. Rute Fallback Utama '/dashboard'
    Route::get('/dashboard', function () {
        $user = auth()->user();
        $role = strtolower(trim($user->role));

        if ($role === 'admin') {
            return redirect()->route('admin.dashboard');
        }
        if ($role === 'seller') {
            return redirect()->route('seller.dashboard');
        }

        // Pelanggan, Agent, maupun Driver semua diarahkan ke Customer Dashboard
        return redirect()->route('customer.dashboard');
    })->name('dashboard');

    // 2. Dashboard Customer (AMANKAN AGAR PELANGGAN, AGENT, & DRIVER BISA MASUK)
    Route::get('/customer/dashboard', function () {
        return view('dashboard');
    })->middleware(RoleMiddleware::class . ':Pelanggan,Agent,Seller,Driver')
      ->name('customer.dashboard');

    // 3. Dashboard Admin
    Route::get('/admin/dashboard', function () {
        return view('admin.dashboard');
    })->middleware(RoleMiddleware::class . ':Admin')
      ->name('admin.dashboard');

    // 4. Dashboard Seller
    Route::get('/seller/dashboard', function () {
        return view('seller.dashboard');
    })->middleware(RoleMiddleware::class . ':Seller,Admin')
      ->name('seller.dashboard');

});

// =========================================================================
// 4. AUTHENTICATED ROUTES (GENERAL)
// =========================================================================
Route::middleware(['auth', 'verified'])->group(function () {

Route::get('/api/cek-saldo-ajax', [\App\Http\Controllers\Customer\ProfileController::class, 'cekSaldoAjax'])->name('api.cek.saldo');

    // ✅ 1. ROUTE KHUSUS (WAJIB DI ATAS)
    // URL: /customer/pesanan/riwayat-belanja
    Route::get('/customer/pesanan/riwayat-belanja', [App\Http\Controllers\Customer\PesananController::class, 'riwayatBelanja'])
        ->name('customer.pesanan.riwayat_belanja');

    Route::get('/customer/pesanan/riwayat', [App\Http\Controllers\Customer\PesananController::class, 'riwayat'])
        ->name('customer.pesanan.riwayat');

    // Route Refresh Status DOKU
    Route::post('/seller/doku/refresh-status', [DokuRegistrationController::class, 'refreshDokuStatus'])
        ->name('seller.doku.refresh_status');

    // Seller Register
    Route::get('/seller/register', [SellerRegisterController::class, 'create'])->name('seller.register.form');
    Route::post('/seller/register', [SellerRegisterController::class, 'store'])->name('seller.register.submit');
    Route::get('customer/seller/register', [SellerRegisterController::class, 'create'])->name('customer.seller.register.form'); // Alias

    // User Profile
    Route::get('/user/profile', function () { return view('profile.show'); })->name('profile.show');

    Route::get('/user/profile/edit', [CustomerProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/user/profile/update', [CustomerProfileController::class, 'update'])->name('profile.update');

    // Reviews
    Route::post('/reviews', [ProductReviewController::class, 'store'])->name('reviews.store');

    // Payment Auth
    Route::get('/bayar/{orderId}', [PaymentController::class, 'createPayment'])->name('payment.create');
    Route::get('/payment/finish', [PaymentController::class, 'finishPage'])->name('payment.finish');
    Route::post('/payment/create-example', [DokuPaymentController::class, 'createPayment'])->name('doku.create.example');

    Route::get('/doku/return', [\App\Http\Controllers\Customer\TopUpController::class, 'dokuReturn'])->name('doku.return');

    Route::prefix('dana')->name('dana.')->group(function () {
        Route::get('/create-payment/{order}', [DanaController::class, 'createPayment'])->name('payment.create');
        Route::get('/payment-finish', [DanaController::class, 'handleFinishRedirect'])->name('payment.finish');
    });

    // PPOB Internal Checkout & Ajax
    Route::post('/checkout-ppob/prepare', [PpobCheckoutController::class, 'prepare'])->name('ppob.prepare');
    Route::get('/checkout-ppob', [PpobCheckoutController::class, 'index'])->name('ppob.checkout.index');
    Route::post('/checkout-ppob/process', [PpobCheckoutController::class, 'store'])->name('ppob.checkout.store');
    Route::get('/checkout-ppob/remove/{id}', [PpobCheckoutController::class, 'removeItem'])->name('ppob.cart.remove');
    Route::post('/checkout-ppob/clear', [PpobCheckoutController::class, 'clearCart'])->name('ppob.cart.clear');
    Route::get('/ppob/invoice/{invoice}', [PpobCheckoutController::class, 'invoice'])->name('ppob.invoice');

    Route::prefix('digital')->name('ppob.')->group(function () {
        Route::post('/checkout', [PpobController::class, 'store'])->name('store');
        Route::get('/status/{ref_id}', [PpobController::class, 'checkStatus'])->name('status');
        Route::get('/cek-saldo', [PpobController::class, 'cekSaldo'])->name('cek-saldo');
        // Ajax
        Route::post('/ajax/check-pln-prabayar', [PpobController::class, 'checkPlnPrabayar'])->name('check.pln.prabayar');
        Route::post('/ajax/check-bill', [PpobController::class, 'checkBill'])->name('check.bill');
        Route::get('/ajax/pdam-products', [PpobController::class, 'getPdamProducts'])->name('ajax.pdam-products');
        Route::get('/kategori/{slug}', [PpobController::class, 'category'])->name('category');
    });

    // Sync PPOB
    Route::prefix('ppob')->name('ppob.')->group(function () {
        Route::get('/sync/prepaid', [PpobProductController::class, 'syncPrepaid'])->name('sync.prepaid');
        Route::get('/sync/postpaid', [PpobProductController::class, 'syncPostpaid'])->name('sync.postpaid');
    });

    // Helper Address
    Route::get('/search-address', [CekOngkirController::class, 'searchAddress'])->name('customer.search.address');
    Route::post('/check-cost', [CekOngkirController::class, 'checkCost'])->name('customer.check.cost');

    // Seller Review Reply (Auth General)
    Route::get('/seller/reviews', [SellerReviewController::class, 'index'])->name('seller.reviews.index');
    Route::post('/seller/reviews/{review}/reply', [SellerReviewController::class, 'reply'])->name('seller.reviews.reply');
    Route::put('/seller/reviews/{review}/reply', [SellerReviewController::class, 'updateReply'])->name('seller.reviews.reply.update');
    Route::delete('/seller/reviews/{review}/reply', [SellerReviewController::class, 'deleteReply'])->name('seller.reviews.reply.delete');

    Route::get('/api/contacts/search', [App\Http\Controllers\Customer\KontakController::class, 'search'])->name('api.contacts.search');

    Route::resource('customer/pesanan', App\Http\Controllers\Customer\PesananController::class);
});



    // =========================================================================
    // RUTE VERIFIKASI OTP (Harus di luar middleware auth karena belum login)
    // =========================================================================
    Route::get('/customer/verifikasi-otp', [\App\Http\Controllers\Customer\ProfileController::class, 'showOtpForm'])->name('customer.otp.form');
    Route::post('/customer/verifikasi-otp', [\App\Http\Controllers\Customer\ProfileController::class, 'verifyOtp'])->name('customer.otp.process');

    // =========================================================================
// ROUTE RESET PASSWORD OTP
// =========================================================================
Route::get('/password/reset', [\App\Http\Controllers\Auth\Customer\CustomerForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
Route::post('/password/email', [\App\Http\Controllers\Auth\Customer\CustomerForgotPasswordController::class, 'sendResetLinkRequest'])->name('password.email');

Route::get('/password/reset/otp', [\App\Http\Controllers\Auth\Customer\CustomerResetPasswordController::class, 'showResetForm'])->name('password.reset');
Route::post('/password/reset/otp', [\App\Http\Controllers\Auth\Customer\CustomerResetPasswordController::class, 'reset'])->name('password.otp.submit');    // =========================================================================
    // RUTE VERIFIKASI OTP KHUSUS LOGIN (Terpisah dari Registrasi)
    // =========================================================================
    Route::get('/login/verifikasi-otp', [\App\Http\Controllers\Auth\Customer\OtpController::class, 'showOtpForm'])->name('login.otp.form');
    Route::post('/login/verifikasi-otp', [\App\Http\Controllers\Auth\Customer\OtpController::class, 'processOtp'])->name('login.otp.process');


// =========================================================================
// 5. CUSTOMER ROUTES (ROLE: PELANGGAN & MIXED)
// =========================================================================

Route::middleware(['auth', RoleMiddleware::class . ':Pelanggan'])->prefix('customer')->name('customer.')->group(function () {
    if(file_exists(__DIR__.'/web/customer.php')) require __DIR__.'/web/customer.php';


    // Rute Setup Profil Baru (Tanpa Token)
    Route::get('/profile/setup', [CustomerProfileController::class, 'setup'])->name('profile.setup');
    Route::post('/profile/setup', [CustomerProfileController::class, 'updateSetup'])->name('profile.update.setup');

    // Marketplace & Cart
    Route::get('/marketplace', [CustomerMarketplaceController::class, 'index'])->name('marketplace.index');

    // PPOB History
    Route::prefix('ppob')->name('ppob.')->group(function () {
        Route::get('/history', [PpobHistoryController::class, 'index'])->name('history');
        Route::get('/export/excel', [PpobHistoryController::class, 'exportExcel'])->name('export.excel');
        Route::get('/export/pdf', [PpobHistoryController::class, 'exportPdf'])->name('export.pdf');
    });

    // Kontak
    Route::get('/kontak/search', [CustomerKontakController::class, 'search'])->name('kontak.search');
    Route::prefix('kontak')->name('kontak.')->group(function () {
        Route::get('/', [CustomerKontakController::class, 'index'])->name('index');
        Route::post('/', [CustomerKontakController::class, 'store'])->name('store');
        Route::get('/{kontak}/edit', [CustomerKontakController::class, 'edit'])->name('edit');
        Route::put('/{kontak}', [CustomerKontakController::class, 'update'])->name('update');
        Route::delete('/{kontak}', [CustomerKontakController::class, 'destroy'])->name('destroy');
    });

    // =========================================================
    // ✅ CHAT CUSTOMER
    // =========================================================
    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ChatController::class, 'customerIndex'])->name('index');
        Route::get('/messages/{contactId}', [\App\Http\Controllers\ChatController::class, 'getMessages'])->name('fetchMessages');
        Route::post('/messages/{contactId}', [\App\Http\Controllers\ChatController::class, 'sendMessage'])->name('sendMessage');
    });

    // Notifikasi
    Route::get('/notifications/unread', [NotifikasiCustomerController::class, 'getUnread'])->name('notifications.unread');
    Route::get('/notifications', [NotifikasiCustomerController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{id}/read', [NotifikasiCustomerController::class, 'markAsRead'])->name('notifications.markAsRead');
    Route::post('/notifications/read-all', [NotifikasiCustomerController::class, 'markAllAsRead'])->name('notifications.markAllAsRead');

    // Address Search
    Route::get('/api/kiriminaja/address-search', [CustomerProfileController::class, 'searchKiriminAjaAddress'])->name('kiriminaja.address_search');
});

// SHARED ROUTES (Pelanggan & Seller)
Route::middleware(['auth', RoleMiddleware::class . ':Pelanggan|Seller'])->prefix('customer')->name('customer.')->group(function () {

    // --- [FIX 404 UTAMA] PESANAN MULTI KOLI ---
    // Definisikan semua kemungkinan URL yang Anda pakai
    Route::get('/pesanan/multi/create', [KoliController::class, 'create'])->name('koli.create');
    Route::get('/pesanan/create/multi-koli', [KoliController::class, 'create'])->name('koli.create_legacy'); // Fix jika view panggil URL ini
    Route::post('/pesanan/multi/store', [KoliController::class, 'store'])->name('koli.store');

    Route::post('/koli/cek-ongkir', [KoliController::class, 'cek_Ongkir'])->name('koli.cek_ongkir');
    Route::post('/koli/store-single', [KoliController::class, 'storeSingle'])->name('koli.store_single');

    // API DANA

    // Routes Merchant DANA
    // === ROUTE KHUSUS MERCHANT DANA ===
    Route::prefix('merchant')->name('merchant.')->group(function() {
        // 1. Halaman List Toko (Index)
        Route::get('/', [DashboardController::class, 'indexShop'])->name('index');

        // 2. Halaman Form Tambah Toko (Create)
        Route::get('/create', [DashboardController::class, 'createShopForm'])->name('create');

        // 3. Proses Simpan ke API (Store)
        Route::post('/store', [DashboardController::class, 'storeShop'])->name('store');

        // 4. Data CRUD Lainnya (Edit, Update) DANA SHOP
        Route::get('/edit/{id}', [DashboardController::class, 'editShopForm'])->name('edit');
        Route::post('/update/{id}', [DashboardController::class, 'updateShop'])->name('update');
    });


}); // Penutup Prefix Customer Shared

// Invoice (Sering diakses lintas role)
Route::get('/invoice/{invoice}', [CustomerCheckoutController::class, 'invoice'])->middleware('auth')->name('checkout.invoice');
Route::get('/customer/pesanan/export-pdf', [AdminPesananController::class, 'exportPdf'])->middleware('auth')->name('customer.pesanan.export_pdf');

// Helper Seller Register
Route::middleware('auth')->group(function() {
    Route::get('seller/address/search', [SellerRegisterController::class, 'searchAddressKiriminAja'])->name('seller.address.search');
    Route::post('seller/address/geocode', [SellerRegisterController::class, 'geocodeAddress'])->name('seller.address.geocode');


});

// Checkout Invoice (Auth General) Marketplace Etalase
Route::middleware('auth')->group(function() {
     Route::get('/invoice/{invoice}', [CheckoutController::class, 'invoice'])->name('checkout.invoice');
});

// Agent Routes
Route::middleware(['auth'])->group(function () {
    Route::get('/agent/register', [AgentRegistrationController::class, 'index'])->name('agent.register.index');
    //Route::post('/agent/register/process', [AgentRegistrationController::class, 'register'])->name('agent.register.process');

    Route::post('/agent/register/process', [AgentRegistrationController::class, 'register'])
    ->name('agent.register.process')
    ->middleware(\Spatie\Honeypot\ProtectAgainstSpam::class);

    Route::get('/topup', [TopUpController::class, 'index'])->name('topup.index');
    Route::post('/topup', [TopUpController::class, 'store'])->name('topup.store');
    Route::get('/topup/{topup}', [TopUpController::class, 'show'])->name('customer.topup.show');
    Route::post('/topup/{reference_id}/upload', [TopUpController::class, 'uploadProof'])->name('topup.upload_proof');
    Route::get('/agent/ppob/cities', [AgentTransactionController::class, 'getPbbCities'])->name('admin.ppob.get-pbb-cities');

    Route::middleware(['is_agent'])->prefix('agent')->name('agent.')->group(function () {
        Route::prefix('products')->name('products.')->group(function () {
            Route::get('/', [AgentProductController::class, 'index'])->name('index');
            Route::put('/update', [AgentProductController::class, 'update'])->name('update');
            Route::post('/bulk-update', [AgentProductController::class, 'bulkUpdate'])->name('bulk_update');
        });
        Route::get('/transaksi/create', [AgentTransactionController::class, 'create'])->name('transaction.create');
        Route::post('/transaksi/store', [AgentTransactionController::class, 'store'])->name('transaction.store');
    });
});

// Seller Group
Route::middleware(['auth', RoleMiddleware::class . ':Seller|Admin'])->prefix('seller')->name('seller.')->group(function () {
    if(file_exists(__DIR__.'/web/seller.php')) require __DIR__.'/web/seller.php';

    // FITUR AI GENERATE DESKRIPSI PRODUK (SELLER)
    Route::post('/produk/generate-description', [\App\Http\Controllers\Admin\ProdukController::class, 'generateDescription'])->name('produk.generateDescription');
});


// =========================================================================
// 6. ADMIN ROUTES (ROLE: ADMIN)
// =========================================================================

Route::prefix('broadcast')->name('broadcast.')->group(function () {

    // 1. Halaman Utama (Form Kirim & Tabel Riwayat)
    Route::get('/', [BroadcastController::class, 'index'])->name('index');

    // 2. Proses Kirim Pesan (Ke Fonnte)
    Route::post('/send', [BroadcastController::class, 'send'])->name('send');

    Route::post('/broadcast/generate-ai', [BroadcastController::class, 'generateAi'])->name('broadcast.ai');

    // 3. Fitur Export Laporan
    Route::get('/export-excel', [BroadcastController::class, 'exportExcel'])->name('export.excel');
    Route::get('/export-pdf', [BroadcastController::class, 'exportPdf'])->name('export.pdf');

    // 4. Hapus Riwayat
    Route::delete('/{id}', [BroadcastController::class, 'destroy'])->name('destroy');

    Route::post('/generate-ai', [BroadcastController::class, 'generateAi'])->name('ai');

    Route::delete('/history/clear-all', [BroadcastController::class, 'destroyAll'])->name('destroy.all');

});

Route::prefix('admin/akuntansi')->name('admin.akuntansi.')->group(function () {
    Route::get('/', [AkuntansiController::class, 'index'])->name('index');
    Route::get('/create', [AkuntansiController::class, 'create'])->name('create');
    Route::post('/store', [AkuntansiController::class, 'store'])->name('store');

    // Route Khusus Sinkronisasi
    Route::post('/sync', [AkuntansiController::class, 'syncData'])->name('sync');

    // Edit & Delete
    Route::get('/edit/{id}', [AkuntansiController::class, 'edit'])->name('edit');
    Route::put('/update/{id}', [AkuntansiController::class, 'update'])->name('update');
    Route::delete('/delete/{id}', [AkuntansiController::class, 'destroy'])->name('destroy');
});

Route::middleware(['auth', RoleMiddleware::class . ':Admin'])->prefix('admin')->name('admin.')->group(function () {

    // API Pencarian Pelanggan (Select2 Pagination)
    Route::get('/pesanan/search-customer-ajax', [\App\Http\Controllers\Admin\PesananController::class, 'searchCustomerAjax'])->name('pesanan.search_customer');

    // === 1. TARUH SEMUA ROUTE STATIC DI PALING ATAS ===
    Route::get('kontak/search-district', [\App\Http\Controllers\KontakController::class, 'searchDistrict'])->name('kontak.search-district');
    Route::get('kontak/api-search-pickup', [\App\Http\Controllers\KontakController::class, 'searchPickupApi'])->name('kontak.api.search_pickup');

    // === 2. TARUH SEMUA ROUTE DINAMIS ({id} / {kontak}) DI BAWAHNYA ===
    Route::get('kontak/{id}/check-pickup-api', [\App\Http\Controllers\KontakController::class, 'checkPickupApi'])->name('kontak.check_pickup_api');
    Route::post('kontak/{kontak}/api-insert', [\App\Http\Controllers\KontakController::class, 'syncApiInsert'])->name('kontak.api.insert');
    Route::post('kontak/{kontak}/api-update', [\App\Http\Controllers\KontakController::class, 'syncApiUpdate'])->name('kontak.api.update');
    Route::post('kontak/{kontak}/api-delete', [\App\Http\Controllers\KontakController::class, 'syncApiDelete'])->name('kontak.api.delete');

    Route::get('kontak/{kontak}/api-check', [\App\Http\Controllers\KontakController::class, 'syncApiCheck'])->name('kontak.api.check');

    if(file_exists(__DIR__.'/web/admin.php')) require __DIR__.'/web/admin.php';
    if(file_exists(__DIR__.'/admin/orders.php')) require __DIR__.'/admin/orders.php';

    // Settings
    Route::view('/setting', 'admin.setting')->name('settings');
    Route::get('/setting-info-pesanan', [AdminController::class, 'editInfoPesanan'])->name('info.edit');
    Route::post('/setting-info-pesanan', [AdminController::class, 'updateInfoPesanan'])->name('info.update');
    Route::get('/settings/api', [ApiSettingsController::class, 'index'])->name('settings.api.index');
    Route::put('/settings/api', [ApiSettingsController::class, 'update'])->name('settings.api.update');
    Route::post('/settings/api', [ApiSettingsController::class, 'toggle'])->name('settings.api.toggle');

    Route::get('customers/data/pengguna/', [DataPenggunaController::class, 'index'])->name('customers.pengguna.index');
    Route::get('customers/data/pengguna/export', [DataPenggunaController::class, 'export'])->name('customers.pengguna.export');

    // Users
    Route::resource('customers/data/pengguna', DataPenggunaController::class)->names('customers.data.pengguna');
    Route::post('/users/{user}/toggle-freeze', [UserController::class, 'toggleFreeze'])->name('users.toggle-freeze');

    Route::resource('pelanggan', PelangganController::class);
    Route::prefix('pelanggan')->name('pelanggan.')->group(function () {
        Route::post('/import-excel', [PelangganController::class, 'importExcel'])->name('import.excel');
        Route::get('/export-excel', [PelangganController::class, 'exportExcel'])->name('export.excel');
        Route::get('/export-pdf', [PelangganController::class, 'exportPdf'])->name('export.pdf');
    });
    // Route::get('/pengguna/export', [PelangganController::class, 'export'])->name('customers.pengguna.export');

    // Marketplace
    Route::resource('stores', AdminMarketplaceController::class)->names('stores');
    Route::get('/marketplace', [AdminMarketplaceController::class, 'index'])->name('marketplace.index');
    Route::post('/marketplace', [AdminMarketplaceController::class, 'store'])->name('marketplace.store');
    Route::get('/marketplace/{product}', [AdminMarketplaceController::class, 'show'])->name('marketplace.show');
    Route::put('/marketplace/{product}', [AdminMarketplaceController::class, 'update'])->name('marketplace.update');
    Route::delete('/marketplace/{product}', [AdminMarketplaceController::class, 'destroy'])->name('marketplace.destroy');

    // Product Specs
    Route::get('products/{slug}/specifications', [ProductController::class, 'editSpecifications'])->name('products.edit.specifications');
    Route::put('products/{slug}/specifications', [ProductController::class, 'updateSpecifications'])->name('products.update.specifications');
    Route::get('categories/{category}/attributes', [ProductController::class, 'getAttributes'])->name('categories.attributes');

    Route::prefix('category-attributes')->name('category-attributes.')->group(function () {
        Route::get('/', [CategoryAttributeController::class, 'index'])->name('index');
        Route::post('/{category}', [CategoryAttributeController::class, 'store'])->name('store');
        Route::get('/{attribute}/edit', [CategoryAttributeController::class, 'edit'])->name('edit');
        Route::put('/{attribute}', [CategoryAttributeController::class, 'update'])->name('update');
        Route::delete('/{attribute}', [CategoryAttributeController::class, 'destroy'])->name('destroy');
    });

    // Ajax Category
    Route::post('/categories/ajax-store', [App\Http\Controllers\Admin\CategoryController::class, 'storeAjax'])->name('categories.storeAjax');
    Route::delete('/categories/ajax-delete/{id}', [App\Http\Controllers\Admin\CategoryController::class, 'destroyAjax'])->name('categories.destroyAjax');

    // Orders & Koli Admin
    Route::get('/{resi}/cetak_thermal', [AdminPesananController::class, 'cetakResiThermal'])->name('cetak_thermal');
    Route::get('/pesanan/buat-multi', [AdminKoliController::class, 'create'])->name('pesanan.create_multi');
    Route::post('/pesanan/store-multi', [AdminKoliController::class, 'store'])->name('koli.store');
    Route::post('/pesanan/store-single', [AdminKoliController::class, 'storeSingle'])->name('koli.store_single');
    Route::post('/cek-ongkir', [AdminKoliController::class, 'cek_Ongkir'])->name('koli.cek_ongkir');

    // Couriers
    Route::get('/couriers/search', [CourierController::class, 'search'])->name('api.couriers.search');
    Route::get('couriers/{id}/scan', [CourierController::class, 'showScanPage'])->name('couriers.scan');
    Route::get('couriers/{id}/track', [CourierController::class, 'trackLocation'])->name('couriers.track');
    Route::get('couriers/{id}/print', [CourierController::class, 'printDeliveryOrder'])->name('couriers.print');
    Route::resource('couriers', CourierController::class);

    // SPX & Barcode
    Route::post('/spx_scans/{id}/mark-copied', [App\Http\Controllers\Admin\SpxScanController::class, 'markAsCopied'])->name('spx_scans.mark_copied');
    Route::resource('spx-scans', SpxScanController::class)->names('spx_scans');
    Route::get('/surat-jalan/monitor', [SpxScanController::class, 'showMonitorPage'])->name('suratjalan.monitor.index');
    Route::get('/surat-jalan/monitor/export-pdf', [SpxScanController::class, 'exportMonitorPdf'])->name('suratjalan.monitor.export_pdf');
    Route::get('/surat-jalan/{kode_surat_jalan}/download', [SpxScanController::class, 'downloadSuratJalan'])->name('suratjalan.download');
    Route::get('/spx-scans/create', [SpxScanController::class, 'create'])->name('spx_scans.create');
    Route::get('/generate-barcode-zoom', [BarcodeController::class, 'generateBarcode'])->name('barcode.generate');

    // Finance
    Route::get('/wallet', [WalletController::class, 'index'])->name('wallet.index');
    Route::post('/wallet/topup', [WalletController::class, 'topup'])->name('wallet.topup');
    Route::get('/wallet/search', [WalletController::class, 'search'])->name('wallet.search');

    // Laporan Keuangan Lengkap

    Route::prefix('laporan')->name('laporan.')->group(function () {
    // Pemasukan
    Route::get('pemasukan', [KeuanganController::class, 'pemasukan'])->name('pemasukan');
    Route::post('pemasukan', [KeuanganController::class, 'storePemasukan'])->name('pemasukan.store');

    // Pengeluaran
    Route::get('pengeluaran', [KeuanganController::class, 'pengeluaran'])->name('pengeluaran');
    Route::post('pengeluaran', [KeuanganController::class, 'storePengeluaran'])->name('pengeluaran.store');

    // Laporan Keuangan
    Route::get('laba-rugi', [KeuanganController::class, 'labaRugi'])->name('labaRugi');
    Route::get('neraca-saldo', [KeuanganController::class, 'neracaSaldo'])->name('neracaSaldo');
    Route::get('neraca', [KeuanganController::class, 'neraca'])->name('neraca');
    });

    Route::get('coa/export/excel', [CoaController::class, 'exportExcel'])->name('coa.export.excel');
    Route::get('coa/export/pdf', [CoaController::class, 'exportPdf'])->name('coa.export.pdf');
    Route::get('coa/import', [CoaController::class, 'showImportForm'])->name('coa.import.form');
    Route::post('coa/import', [CoaController::class, 'importExcel'])->name('coa.import.excel');
    Route::get('coa/import/template', [CoaController::class, 'downloadTemplate'])->name('coa.import.template');
    Route::resource('coa', CoaController::class)->except(['show']);

    // Content
    Route::get('/import/wordpress', [ImportController::class, 'showForm'])->name('import.wordpress.form');
    Route::post('/import/wordpress', [ImportController::class, 'handleImport'])->name('import.wordpress.handle');
    Route::get('/posts/{post}/edit', [PostController::class, 'edit'])->name('posts.edit');
    Route::put('/posts/{post}', [PostController::class, 'update'])->name('posts.update');
    Route::get('/post/{post:slug}', [PostController::class, 'show'])->name('posts.post-detail');

    Route::resource('banners', BannerController::class);
    Route::get('/sliders', [SliderController::class, 'index'])->name('sliders.index');
    Route::post('/sliders', [SliderController::class, 'store'])->name('sliders.store');
    Route::delete('/sliders/{slide}', [SliderController::class, 'destroy'])->name('sliders.destroy');

    Route::resource('reviews', AdminReviewController::class);
    Route::post('reviews/{review}/reply', [AdminReviewController::class, 'reply'])->name('reviews.reply');

    //Route::get('/logs', [AdminLogController::class, 'showLogs'])->name('logs.show');
    //Route::post('/logs/clear', [AdminLogController::class, 'clearLogs'])->name('logs.clear');

    // 1. Route Export (Wajib ditaruh DI ATAS resource)
    Route::get('keuangan/laba-rugi', [App\Http\Controllers\Admin\LabaRugiController::class, 'index'])->name('keuangan.laba_rugi');
    Route::get('keuangan/laba-rugi/export-excel', [App\Http\Controllers\Admin\LabaRugiController::class, 'exportExcel'])->name('keuangan.laba_rugi.export_excel');
    Route::get('keuangan/laba-rugi/export-pdf', [App\Http\Controllers\Admin\LabaRugiController::class, 'exportPdf'])->name('keuangan.laba_rugi.export_pdf');
    Route::get('keuangan/export-excel', [KeuanganController::class, 'exportExcel'])->name('keuangan.export_excel');
    Route::get('keuangan/export-pdf', [KeuanganController::class, 'exportPdf'])->name('keuangan.export_pdf');
    Route::post('keuangan/sync-today', [App\Http\Controllers\Admin\KeuanganController::class, 'syncHariIni'])->name('keuangan.sync');
    Route::get('keuangan/neraca', [App\Http\Controllers\Admin\KeuanganController::class, 'neraca'])->name('keuangan.neraca');

    // DATA LAPORAN KEUANGAN
    Route::resource('keuangan', KeuanganController::class)->except(['create', 'show', 'edit']);

    Route::resource('coa', CoaController::class);

    Route::resource('ekspedisi', \App\Http\Controllers\Admin\EkspedisiController::class)->except(['create', 'show', 'edit']);

    // Wilayah & Kode Pos
    Route::get('/wilayah', [WilayahController::class, 'index'])->name('wilayah.index');
    Route::prefix('wilayah')->name('wilayah.')->group(function() {
        Route::get('/', [WilayahController::class, 'index'])->name('index');
        Route::get('/api/provinces', [WilayahController::class, 'getProvinces'])->name('api.provinces');
        Route::get('/api/regencies/{province}', [WilayahController::class, 'getRegencies'])->name('api.regencies');
        Route::get('/api/districts/{regency}', [WilayahController::class, 'getDistricts'])->name('api.districts');
        Route::get('/api/villages/{district}', [WilayahController::class, 'getVillages'])->name('api.villages');
        Route::post('/', [WilayahController::class, 'store'])->name('store');
        Route::put('/{id}', [WilayahController::class, 'update'])->name('update');
        Route::delete('/{id}', [WilayahController::class, 'destroy'])->name('destroy');
        Route::get('/province/{province}/regencies', [WilayahController::class, 'getKabupaten'])->name('kabupaten');
        Route::get('/regency/{regency}/districts', [WilayahController::class, 'getKecamatan'])->name('kecamatan');
        Route::get('/district/{district}/villages', [WilayahController::class, 'getDesa'])->name('desa');
    });

    Route::get('/kode-pos', [KodePosController::class, 'index'])->name('kodepos.index');
    Route::post('/kode-pos/import', [KodePosController::class, 'import'])->name('kodepos.import');

    // Email & Chat
    // Route::get('/imap', [EmailController::class, 'index'])->name('imap.index');
    // Route::get('/imap/{id}', [EmailController::class, 'show'])->name('imap.show');
    // Route::delete('/imap/{id}', [EmailController::class, 'destroy'])->name('imap.destroy');

    // Email & Chat
    Route::get('/imap', [EmailController::class, 'index'])->name('imap.index'); // Untuk halaman view Blade

    // --- ROUTE API UNTUK APLIKASI EMAIL ---
    Route::prefix('api/email')->group(function () {
        Route::get('/', [EmailController::class, 'fetch'])->name('api.email.fetch'); // Get list email
        Route::post('/send', [EmailController::class, 'send'])->name('api.email.send'); // Kirim email
        Route::post('/destroy', [EmailController::class, 'destroy'])->name('api.email.destroy'); // Hapus pesan massal (Metode POST)
        Route::get('/{id}', [EmailController::class, 'show'])->name('api.email.show'); // Baca detail
        Route::patch('/{id}', [EmailController::class, 'update'])->name('api.email.update'); // Update bintang
    });

    Route::prefix('chat')->name('chat.')->group(function () {
        Route::get('/', [AdminChatController::class, 'index'])->name('index');
        Route::get('/start', [AdminChatController::class, 'start'])->name('start');
        Route::get('/search-users', [AdminChatController::class, 'searchUsers'])->name('searchUsers');
        Route::get('/messages/{user}', [AdminChatController::class, 'fetchMessages'])->name('messages');
        Route::post('/messages/{user}', [AdminChatController::class, 'sendMessage'])->name('send');
    });
    Route::get('/api/contacts/search', [AdminChatController::class, 'searchKontak'])->name('api.contacts.search');


    // =====================================================================
    // PPOB ADMIN (FIX FINAL: EXCEL & PDF - SUPPORT TITIK & STRIP)
    // =====================================================================
    Route::prefix('ppob')->name('ppob.')->group(function () {

        // 1. HALAMAN UTAMA
        Route::get('/produk', [PpobProductController::class, 'index'])->name('product.index');
        Route::get('/digital', [PpobProductController::class, 'index'])->name('index');
        Route::get('/data', [AdminPpobController::class, 'index'])->name('data.index');

        // 2. EXPORT DATA TRANSAKSI (AdminPpobController)
        // Kita beri 2 nama route sekaligus agar view manapun yang panggil tetap jalan

        // Excel
        Route::get('/data/export/excel', [AdminPpobController::class, 'exportExcel'])->name('data.export.excel'); // Versi Titik
        Route::get('/data/export-excel', [AdminPpobController::class, 'exportExcel'])->name('export-excel');      // Versi Strip
        Route::get('/data/export-excel-alias', [AdminPpobController::class, 'exportExcel'])->name('export.excel'); // Alias Titik Pendek

        // PDF (INI YANG ERROR TADI)
        Route::get('/data/export/pdf', [AdminPpobController::class, 'exportPdf'])->name('data.export.pdf');   // Versi Titik
        Route::get('/data/export-pdf', [AdminPpobController::class, 'exportPdf'])->name('export-pdf');        // Versi Strip (YANG DICARI ERROR)
        Route::get('/data/export-pdf-alias', [AdminPpobController::class, 'exportPdf'])->name('export.pdf');  // Alias Titik Pendek

        // 3. EXPORT DATA PRODUK (PpobProductController)
        Route::get('/product-export/excel', [PpobProductController::class, 'exportExcel'])->name('product.export.excel');
        Route::get('/product-export/pdf', [PpobProductController::class, 'exportPdf'])->name('product.export.pdf');

        // 4. HELPER & ACTIONS
        Route::post('/bulk-update', [PpobProductController::class, 'bulkUpdate'])->name('bulk-update');
        Route::put('/update-price/{id}', [PpobProductController::class, 'updatePrice'])->name('update-price');

        Route::post('/deposit', [AdminPpobController::class, 'requestDeposit'])->name('deposit');
        Route::get('/cek-saldo', [AdminPpobController::class, 'cekSaldo'])->name('cek-saldo');
        Route::post('/topup', [AdminPpobController::class, 'topup'])->name('topup');

        Route::get('/transaction/{id}', [AdminPpobController::class, 'show'])->name('transaction.show');
        Route::put('/transaction/{id}', [AdminPpobController::class, 'update'])->name('transaction.update');
        Route::delete('/transaction/{id}', [AdminPpobController::class, 'destroy'])->name('transaction.destroy');
        Route::get('/transaction/destroy/{id}', [AdminPpobController::class, 'destroy'])->name('transaction.destroy.get');

        Route::delete('/destroy/{id}', [PpobProductController::class, 'destroy'])->name('destroy');

        // Ubah PpobProductController menjadi AdminPpobController
        Route::get('/{id}', [AdminPpobController::class, 'show'])->name('show');
    });

    // ==========================================
    // ROUTE ESCROW / PENAHANAN DANA
    // ==========================================
    // 1. Menampilkan Halaman Tabel Escrow
    Route::get('/escrow', [EscrowController::class, 'index'])->name('escrow.index');

    // 2. Menampilkan Halaman Riwayat Escrow
    Route::get('/escrow/history', [EscrowController::class, 'history'])->name('escrow.history');

    // 3. Tombol Action: Cairkan Dana
    Route::post('/escrow/{id}/cairkan', [EscrowController::class, 'cairkan'])->name('escrow.cairkan');

    // 4. Tombol Action: Mediasi
    Route::get('/escrow/{id}/mediasi', [EscrowController::class, 'mediasi'])->name('escrow.mediasi');

    //Route::get('/produk', [ProdukController::class, 'index'])->name('produk.index');


});


// Route untuk Admin menyetujui pengiriman data ID ke Customer
Route::get('/admin/approve-data-request/{no_wa}', [TelegramPpobController::class, 'approveDataRequest'])
    ->name('admin.approve.data');


// Group Route untuk Blog Publik
Route::controller(BlogController::class)->group(function () {

    // Halaman Index Blog (Tempat Slider & List Berita berada)
    // Nama route ini PENTING karena dipanggil di view blade Anda
    Route::get('/blog', 'blogIndex')->name('blog.posts.index');

    // Halaman Detail Postingan
    Route::get('/blog/posts/{post:slug}', 'show')->name('blog.posts.show');
    // ATAU jika pakai logic manual di controller show($slug):
    // Route::get('/blog/posts/{slug}', 'show')->name('blog.posts.show');

    // Halaman About
    Route::get('/about', 'about')->name('about');

    // Feed RSS (Opsional)
    Route::get('/feed', 'generateFeed')->name('feed');
});

Route::post('/topup/consult-methods', [TopUpController::class, 'consultPaymentMethods'])
    ->name('topup.consult')
    ->middleware('auth'); // Pastikan user login

// Route untuk Halaman Return DANA
//Route::get('/dana/return', [TopUpController::class, 'returnPage'])->name('dana.return');

// Route untuk Cek Status Manual (Fix Error 'Route not defined')
Route::get('/dana/status/{orderId}', [TopUpController::class, 'checkDanaGatewayStatus'])->name('dana.status');

// Route Webhook (PENTING: Jangan lupa exclude dari CSRF di VerifyCsrfToken/app.php)
// Route::post('/dana/notify', [App\Http\Controllers\DanaWebhookController::class, 'handleNotify'])->name('dana.notify');
// Route::get('/dana/return', [App\Http\Controllers\DanaWebhookController::class, 'returnPage'])->name('dana.return');

// Route untuk cek manual (misal oleh Admin)
Route::get('/dana/check-gateway/{orderId}', [TopUpController::class, 'checkDanaGatewayStatus'])
    ->name('dana.check_gateway');

// Route UAT DANA - Cek Status Pembayaran (Sesuai Dokumentasi Gapura API)
Route::get('/uat-dana-status/{orderId}', [\App\Http\Controllers\Customer\TopUpController::class, 'checkDanaPaymentStatus'])->name('dana.uat_status');

// =========================================================================
// API ROUTE: DANA REGULER & WIDGET BINDING (CANCEL & REFUND)
// =========================================================================
Route::prefix('api/dana')->middleware(['auth'])->group(function () {

    // 1. DANA Biasa (Reguler)
    Route::post('/cancel/{orderId}', [\App\Http\Controllers\Customer\TopUpController::class, 'cancelDanaPayment'])
        ->name('api.dana.cancel_payment');

    Route::post('/refund/{orderId}', [\App\Http\Controllers\Customer\TopUpController::class, 'refundDanaPayment'])
        ->name('api.dana.refund_payment');

    // 2. DANA Binding (Widget / Express)
    Route::post('/widget/cancel/{orderId}', [\App\Http\Controllers\Customer\TopUpController::class, 'cancelDanaWidgetPayment'])
        ->name('api.dana.widget.cancel_payment');

    Route::post('/widget/refund/{orderId}', [\App\Http\Controllers\Customer\TopUpController::class, 'refundDanaWidgetPayment'])
        ->name('api.dana.widget.refund_payment');

});


// Route untuk halaman Pusat Bisnis
Route::get('/customer/business-center', function () {
    return view('customer.business.index');
})->middleware(['auth', 'verified'])->name('customer.business.index');

Route::get('/tembak-webhook-manual', function () {
    // Konfigurasi
    $token = 'ff78e56f84a91283cb2d46098f43677fc77a6470d13b510c502e1e2e4e927fd6';
    $urlWebhook = 'https://tokosancaka.com/api/webhook/kiriminaja';
    $endpointAPI = 'https://client.kiriminaja.com/api/mitra/set_callback';

    // Siapkan Data
    $data = ['url' => $urlWebhook];

    // Mulai CURL
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $endpointAPI);
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $token
    ]);

    // Eksekusi
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Tampilkan Hasil
    echo "<h1>Status Code: $httpCode</h1>";
    echo "<pre>";
    print_r(json_decode($response, true));
    echo "</pre>";

    return "Selesai eksekusi script pancingan.";
});

// -----------------------------------API PUSH WA-----------------------------------//

// Masukkan ke dalam group admin auth jika perlu
Route::group(['prefix' => 'admin', 'middleware' => ['auth']], function () {

    // Route untuk Scan WA
    Route::get('/wa/scan', [PushWaController::class, 'scan'])->name('admin.wa.scan');
    Route::get('/fonnte/scan', [App\Http\Controllers\FonnteController::class, 'scan'])->name('admin.fonnte.scan');

});

// ----------------------------Pentup PUSH WA--------------------------------------//

// Halaman Public (Formulir)
Route::get('/formulir-perizinan', [PerizinanController::class, 'create'])->name('perizinan.form');
Route::post('/formulir-perizinan', [PerizinanController::class, 'store'])->name('perizinan.store');

// Halaman Admin (CRUD) - Pastikan sudah ada middleware auth/admin jika perlu
Route::prefix('admin')->name('admin.')->group(function () {
    Route::resource('perizinan', PerizinanController::class);
});


// ====================================================
// 1. BAGIAN PUBLIC (Bisa Diakses Siapa Saja)
// ====================================================

// Halaman Formulir Pendaftaran
Route::get('/seminar/daftar', [SeminarController::class, 'create'])->name('seminar.form');

// Proses Simpan Data Pendaftaran
Route::post('/seminar/daftar', [SeminarController::class, 'store'])->name('seminar.store');

// Halaman E-Tiket (Setelah Daftar)
Route::get('/seminar/tiket/{ticket_number}', [SeminarController::class, 'showTicket'])->name('seminar.ticket');


// ====================================================
// 2. BAGIAN ADMIN (Hanya Panitia)
// ====================================================
// Sebaiknya dibungkus middleware auth/admin jika aplikasi sudah live
Route::prefix('admin')->name('admin.')->group(function () {


    // Dashboard Data Peserta & Statistik
    Route::get('/seminar/peserta', [SeminarController::class, 'index'])->name('seminar.index');

    // Halaman Scanner Kamera (Untuk Absensi)
    Route::get('/seminar/scan', [SeminarController::class, 'scanPage'])->name('seminar.scan');

    // Proses Logic Absensi (Dipanggil AJAX dari Scanner)
    Route::post('/seminar/process-scan', [SeminarController::class, 'processScan'])->name('seminar.process_scan');

    // Export Data ke PDF
    Route::get('/seminar/export/pdf', [SeminarController::class, 'exportPdf'])->name('seminar.export.pdf');

    // Export Data ke Excel
    Route::get('/seminar/export/excel', [SeminarController::class, 'exportExcel'])->name('seminar.export.excel');

});


// Halaman Public untuk Input
Route::get('/input-keuangan', [CashflowController::class, 'create'])->name('cashflow.public');
Route::post('/input-keuangan', [CashflowController::class, 'store'])->name('cashflow.store');

// Halaman Admin (Pastikan sudah dibungkus middleware auth jika perlu)
Route::prefix('admin')->group(function () {
    Route::get('/cashflow', [CashflowController::class, 'index'])->name('cashflow.index');
    Route::put('/cashflow/{id}', [CashflowController::class, 'update'])->name('cashflow.update');
    Route::delete('/cashflow/{id}', [CashflowController::class, 'destroy'])->name('cashflow.destroy');

    // Export Routes
    Route::get('/cashflow/export/excel', [CashflowController::class, 'exportExcel'])->name('cashflow.export.excel');
    Route::get('/cashflow/export/pdf', [CashflowController::class, 'exportPdf'])->name('cashflow.export.pdf');

    // Laporan Keuangan
    // Route Manajemen Kontak (Hutang Piutang)
    Route::get('/contacts', [App\Http\Controllers\CashflowContactController::class, 'index'])->name('contacts.index');
    Route::post('/contacts', [App\Http\Controllers\CashflowContactController::class, 'store'])->name('contacts.store');
    Route::put('/contacts/{id}', [App\Http\Controllers\CashflowContactController::class, 'update'])->name('contacts.update');
    Route::delete('/contacts/{id}', [App\Http\Controllers\CashflowContactController::class, 'destroy'])->name('contacts.destroy');
});

Route::prefix('admin/invoice')->name('invoice.')->group(function () {

    // Menampilkan halaman riwayat invoice (Tabel)
    Route::get('/', [InvoiceController::class, 'index'])->name('index');

    // Menampilkan form buat invoice baru
    Route::get('/create', [InvoiceController::class, 'create'])->name('create');

    // Proses simpan data ke database
    Route::post('/store', [InvoiceController::class, 'store'])->name('store');

    // Menampilkan halaman edit invoice
    Route::get('/{id}/edit', [InvoiceController::class, 'edit'])->name('edit');

    // Proses update data invoice
    Route::put('/{id}', [InvoiceController::class, 'update'])->name('update');

    // Proses hapus invoice
    Route::delete('/{id}', [InvoiceController::class, 'destroy'])->name('destroy');

    // Menampilkan dan mencetak PDF
    Route::get('/{id}/pdf', [InvoiceController::class, 'streamPDF'])->name('pdf');

    // UPDATE STATUS TRACKING VIA MODAL (Pindahkan ke sini, di dalam grup!)
    Route::patch('/{id}/status', [InvoiceController::class, 'updateStatus'])->name('update_status');

});

// ========================================================
// RUTE PUBLIK INVOICE & TRACKING (Akses Customer)
// ========================================================

Route::get('/invoice-pesanan/{nomor_invoice}', [InvoicePesananController::class, 'show'])->name('invoice.show');
Route::post('/invoice-pesanan/{nomor_invoice}/bayar', [InvoicePesananController::class, 'prosesPembayaran'])->name('invoice.proses_bayar');

// 1. Halaman Pencarian & Lacak Progress Invoice
Route::get('/cek-invoice', [App\Http\Controllers\InvoiceController::class, 'track'])->name('public.invoice.track');

// 2. Download PDF Invoice (Tanpa harus login admin)
Route::get('/invoice/{invoice_no}/download', [App\Http\Controllers\InvoiceController::class, 'publicDownloadPDF'])->name('public.invoice.download');

// 3. Proses Pembayaran via DOKU dari halaman tracking
Route::post('/invoice/{id}/pay', [App\Http\Controllers\InvoiceController::class, 'payWithDoku'])->name('public.invoice.pay');


// Route Publik untuk Monitor SPX
Route::get('/spx-monitor', [App\Http\Controllers\PublicMonitorController::class, 'index'])->name('public.monitor');

Route::post('/admin/spx_scans/mark-all-copied', [App\Http\Controllers\Admin\SpxScanController::class, 'markAllAsCopied'])->name('admin.spx_scans.mark_all_copied');

Route::get('/admin/spx_scans/api/unprocessed', [App\Http\Controllers\Admin\SpxScanController::class, 'getUnprocessedApi'])->name('admin.spx_scans.api_unprocessed');


// 1. Route untuk nampilin halaman input WA (yang linknya mas tuju tadi)
Route::get('/password/reset', [CustomerForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');

// 2. Route untuk memproses tombol "Kirim Link WA" (harus sama dengan action di form blade)
Route::post('/password/reset', [CustomerForgotPasswordController::class, 'sendResetLinkRequest'])->name('password.phone');


// Pencairan Dana Penjual Marketplace dan Komplain Chat
Route::post('/customer/pesanan/{id}/terima', [PesananActionController::class, 'terimaPaket'])->name('customer.pesanan.terima');
Route::get('/customer/komplain/chat/{invoice}', [PesananActionController::class, 'getChat'])->name('customer.komplain.get_chat');
Route::post('/customer/komplain/chat', [PesananActionController::class, 'sendChat'])->name('customer.komplain.send_chat');

// --- ROUTE CHAT ADMIN ESCROW ---
    Route::get('/escrow/chat/{invoice}', [\App\Http\Controllers\Admin\EscrowController::class, 'getChat'])->name('admin.escrow.get_chat');
    Route::post('/escrow/chat', [\App\Http\Controllers\Admin\EscrowController::class, 'sendChat'])->name('admin.escrow.send_chat');

// Kode komplain untuk penjual marketplace
// --- ROUTE KOMPLAIN SELLER ---
Route::get('/seller/komplain/chat/{invoice}', [\App\Http\Controllers\Toko\OrderController::class, 'getChat'])->name('seller.komplain.get_chat');
Route::post('/seller/komplain/chat', [\App\Http\Controllers\Toko\OrderController::class, 'sendChat'])->name('seller.komplain.send_chat');

// Retur paket marketplce
Route::post('/customer/komplain/selesai/{invoice}', [App\Http\Controllers\Customer\PesananActionController::class, 'selesaiKomplain'])->name('customer.komplain.selesai');
Route::post('/customer/komplain/retur/{invoice}', [App\Http\Controllers\Customer\PesananActionController::class, 'returPesanan'])->name('customer.komplain.retur');


// Kode Refund Produk Marketplace
Route::post('/seller/komplain/retur/{invoice}', [\App\Http\Controllers\Toko\OrderController::class, 'approveRetur'])->name('seller.komplain.approve_retur');
Route::post('/seller/komplain/refund/{invoice}', [\App\Http\Controllers\Toko\OrderController::class, 'approveRefund'])->name('seller.komplain.approve_refund');

// Admin setuju refund dana marketplace komplain
Route::post('/escrow/{id}/refund', [\App\Http\Controllers\Admin\EscrowController::class, 'refund'])->name('admin.escrow.refund');

// Admin setuju retur marketplace komplain
Route::post('/customer/pesanan/kirim-retur', [\App\Http\Controllers\Customer\PesananController::class, 'prosesKirimRetur'])->name('customer.pesanan.kirim_retur');

//download pdg invoice marketplace
Route::get('/invoice/{invoice}/pdf', [App\Http\Controllers\CheckoutController::class, 'downloadPDF'])->name('invoice.pdf');

// Pastikan route ini berada di dalam middleware admin Anda jika ada
Route::get('/admin/pricelist/upload', [AdminPricelistController::class, 'index'])->name('admin.pricelist.index');
Route::post('/admin/pricelist/upload', [AdminPricelistController::class, 'upload'])->name('admin.pricelist.upload');


// Grouping Route Admin
Route::prefix('admin')->middleware(['auth'])->name('admin.')->group(function () {

    // Menampilkan Halaman & Tabel Riwayat Top Up Corporate
    Route::get('/dana/topup-corporate', [App\Http\Controllers\Customer\TopUpController::class, 'topupCorporatePage'])
        ->name('dana.topup_corporate_form');

    Route::get('/dana/transfer-bank', [App\Http\Controllers\Customer\TopUpController::class, 'transferBankPage'])->name('dana.transfer_bank');

    // Route Utama untuk menampilkan Tabel (Index)
    Route::get('/produk', [ProdukController::class, 'index'])->name('produk.index');

    // Route untuk Proses Tambah Data (Create & Store)
    Route::get('/produk/create', [ProdukController::class, 'create'])->name('produk.create');
    Route::post('/produk', [ProdukController::class, 'store'])->name('produk.store');

    // Route untuk Proses Edit Data (Edit & Update)
    // Menggunakan {id} sebagai parameter unik produk
    Route::get('/produk/{id}/edit', [ProdukController::class, 'edit'])->name('produk.edit');
    Route::put('/produk/{id}', [ProdukController::class, 'update'])->name('produk.update');

    // Route untuk Proses Hapus Data (Delete)
    // LOG LOG: Pastikan method di Blade adalah @method('DELETE')
    Route::delete('/produk/{id}', [ProdukController::class, 'destroy'])->name('produk.destroy');

    Route::post('/iak/check-balance', [AdminPricelistController::class, 'checkBalance'])->name('iak.check_balance');
    Route::post('/iak/sync-pricelist', [AdminPricelistController::class, 'syncPricelistApi'])->name('iak.sync_pricelist');

    Route::get('/iak/live-balance', [AdminPricelistController::class, 'liveBalanceApi'])->name('iak.live_balance');
});


// ==========================================
// ROUTE KHUSUS PPOB IAK (NAMA UNIK)
// ==========================================

// --- TAMBAHKAN BARIS INI KEMBALI ---
Route::get('/ppob/get-products', [App\Http\Controllers\AdminPricelistController::class, 'getProductsByOperator'])->name('ppob.get_products');
// -----------------------------------

Route::get('/ppob', [PpobIakController::class, 'index'])->name('ppob.index');
Route::post('/ppob/store', [PpobIakController::class, 'store'])->name('ppob.iak.store');
Route::get('/ppob/struk/{ref_id}', [PpobIakController::class, 'invoice'])->name('ppob.iak.invoice');

// Pascabayar & Cek Status
Route::post('/ppob/pay-postpaid', [PpobIakController::class, 'payPostpaid'])->name('ppob.pay_postpaid');
Route::get('/ppob/check-status/{tr_id}', [PpobIakController::class, 'checkStatusPostpaid'])->name('ppob.check_status');
Route::post('/ppob/sync-pricelist', [PpobIakController::class, 'syncPricelist'])->name('ppob.sync_pricelist');
Route::get('/ppob/check-status-prepaid/{ref_id}', [PpobIakController::class, 'checkStatusPrepaid'])->name('ppob.check_status_prepaid');

Route::post('/ppob/iak/inquiry-pln', [\App\Http\Controllers\PpobIakController::class, 'inquiryPln'])->name('ppob.iak.inquiry_pln');
Route::post('/ppob/iak/inquiry-ovo', [\App\Http\Controllers\PpobIakController::class, 'inquiryOvo'])->name('ppob.iak.inquiry_ovo');
Route::post('/ppob/iak/inquiry-game-format', [\App\Http\Controllers\PpobIakController::class, 'inquiryGameFormat'])->name('ppob.iak.inquiry_game_format');
Route::post('/ppob/iak/inquiry-game-server', [\App\Http\Controllers\PpobIakController::class, 'inquiryGameServer'])->name('ppob.iak.inquiry_game_server');
Route::post('/ppob/iak/gamelist', [\App\Http\Controllers\PpobIakController::class, 'getGameList'])->name('ppob.iak.gamelist');
// Jika Anda ingin ini bisa diakses via GET (misal untuk fetch awal saat halaman load), Anda juga bisa mendefinisikannya sebagai Route::match(['get', 'post'], ... ) atau Route::get(...) sesuai kebutuhan frontend Anda.
Route::post('/admin/pricelist/sync-postpaid', [\App\Http\Controllers\AdminPricelistController::class, 'syncPricelistPostpaidApi'])->name('admin.pricelist.sync_postpaid');

Route::get('/ppob/riwayat', [App\Http\Controllers\PpobIakController::class, 'history'])->name('ppob.iak.history');

Route::get('/check-prepaid/{ref_id}', [PpobIakController::class, 'checkStatusPrepaid'])->name('ppob.iak.check_prepaid');
Route::get('/check-postpaid/{tr_id}', [PpobIakController::class, 'checkStatusPostpaid'])->name('ppob.iak.check_postpaid');

Route::post('/ppob/iak/send-wa/{ref_id}', [\App\Http\Controllers\PpobIakController::class, 'sendWa'])->name('ppob.iak.send_wa');

// Tambahkan baris ini di dalam group route admin Anda
Route::get('/admin/kontak/{id}/history', [\App\Http\Controllers\KontakController::class, 'history'])->name('admin.kontak.history');

//Tombol cencel order pesanan API KIRIMINAJA
Route::post('pesanan/{resi}/cancel', [PesananController::class, 'cancelOrder'])->name('admin.pesanan.cancel');

Route::delete('/admin/pesanan-massal/destroy', [\App\Http\Controllers\Admin\PesananController::class, 'bulkDestroy'])->name('admin.pesanan.bulk_destroy');

Route::get('/customer/chat/online-status', [ChatController::class, 'getOnlineStatus'])->name('chat.online-status');


// ==========================================
// RUTE PUBLIC (BOOTSTRAP 5)
// ==========================================
Route::get('/search', [TelegramGroupController::class, 'index'])->name('search.index');
Route::get('/search/do', [TelegramGroupController::class, 'search'])->name('search.do');

// ==========================================
// RUTE ADMIN (TAILWIND CSS)
// ==========================================
Route::get('/search-admin', [TelegramGroupController::class, 'adminView'])->name('search.admin');
Route::post('/search-admin/login', [TelegramGroupController::class, 'adminLogin'])->name('search.admin.login');
Route::post('/search-admin/logout', [TelegramGroupController::class, 'adminLogout'])->name('search.admin.logout');
Route::post('/search-admin/group', [TelegramGroupController::class, 'storeGroup'])->name('search.group.store');
Route::delete('/search-admin/group/{id}', [TelegramGroupController::class, 'destroyGroup'])->name('search.group.destroy');

Route::post('/customer/pesanan/cancel', [App\Http\Controllers\Customer\PesananController::class, 'cancelOrder'])->name('customer.pesanan.cancel');

// Route Public untuk Permohonan Hapus Akun
Route::get('/hapus-akun', [ProfileController::class, 'showDeleteAccountForm'])->name('customer.profile.request-delete');
Route::post('/hapus-akun', [ProfileController::class, 'submitDeleteAccountRequest'])->name('customer.profile.request-delete.submit');


// Route untuk pembayran marketlace via payment gateway (misal DOKU) di aplikasi HP
// ========================================================================
// PORTAL PEMBAYARAN PUBLIK SANCAKA EXPRESS
// ========================================================================

// 1. Halaman utama pencarian tagihan
Route::get('/pembayaran', [PembayaranController::class, 'index'])->name('pembayaran.index');

// 2. Endpoint saat form pencarian di-submit (Menggunakan GET agar parameter ?akun= muncul di URL)
Route::get('/pembayaran/cek', [PembayaranController::class, 'index'])->name('pembayaran.cek');

// 3. Endpoint saat tombol "Bayar Sekarang" diklik di tabel
Route::post('/pembayaran/{invoice_number}/proses', [PembayaranController::class, 'proses'])->name('pembayaran.proses');


// Generate Barcode 2D
Route::get('/generate-barcode', [GeneretBarcodeController::class, 'create'])->name('barcode.create');
Route::post('/generate-barcode', [GeneretBarcodeController::class, 'generate'])->name('barcode.generate');

// Route CRUD & Download Riwayat
Route::get('/generate-barcode/{id}/edit', [GeneretBarcodeController::class, 'edit'])->name('barcode.edit');
Route::put('/generate-barcode/{id}', [GeneretBarcodeController::class, 'update'])->name('barcode.update');
Route::delete('/generate-barcode/{id}', [GeneretBarcodeController::class, 'destroy'])->name('barcode.destroy');
Route::get('/generate-barcode/{id}/download', [GeneretBarcodeController::class, 'download'])->name('barcode.download');

// Nota ===========================================================================
// Route Export
Route::get('nota/export-pdf', [NotaController::class, 'exportPdf'])->name('nota.export-pdf');
Route::get('nota/export-excel', [NotaController::class, 'exportExcel'])->name('nota.export-excel');
Route::get('nota/{id}/download', [App\Http\Controllers\NotaController::class, 'downloadNota'])->name('nota.download');

// =========================================================================
// 🔥 ROUTE BARU UNTUK PAYMENT PAGE NOTA 🔥
// =========================================================================
// 1. Rute untuk membuka halaman pembayaran Nota (yang dikunci PIN)
Route::get('/nota/pay/{no_nota}', [\App\Http\Controllers\NotaController::class, 'paymentPage'])->name('nota.pay');

// 2. Rute untuk memproses tombol bayar (Redirect ke DOKU, Tripay, BCA, dll)
Route::post('/nota/proses-bayar/{no_nota}', [\App\Http\Controllers\NotaController::class, 'prosesBayar'])->name('nota.proses_bayar');
// =========================================================================
Route::post('/nota/send-email', [\App\Http\Controllers\NotaController::class, 'sendEmailInvoiceAjax'])->name('nota.send-email');

Route::resource('nota', NotaController::class);



Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {

    // --- Rute Halaman List Notifikasi (Yang Anda buat tadi) ---
    Route::get('/notifications', [DashboardController::class, 'index'])->name('notifications.index');

    // Rute untuk tombol "Tandai Semua Sudah Dibaca" di web
    Route::post('/notifications/mark-all-read', [DashboardController::class, 'markAllRead'])->name('notifications.markAllAsRead');

    // --- Rute Fitur Broadcast (Kirim Pesan ke Semua HP) ---

    // Menampilkan Form Create Broadcast (Tampilan Tailwind yang baru dibuat)
    Route::get('/broadcast/create', function() {
        return view('admin.broadcast.create');
    })->name('broadcast.create');

    // Proses kirim broadcast (Menembak API Expo)
    Route::post('/broadcast/send', [DashboardController::class, 'sendBroadcast'])->name('broadcast.send');

});

Route::get('/customer/dana/check-balance', [TopUpController::class, 'checkMyDanaBalance'])->name('customer.dana.check_balance');

Route::get('/customer/dana/bind', [TopUpController::class, 'startBinding'])->name('customer.dana.bind');

// Route untuk menangkap kembalian (Callback) dari DANA setelah user setuju
Route::get('/customer/dana/callback', [TopUpController::class, 'handleCallback'])->name('customer.dana.callback');

Route::post('/ppob/verify-saldo', [\App\Http\Controllers\PpobIakController::class, 'verifyPinAndBalance'])->name('ppob.verify_saldo');


Route::get('/debug/dana-status/{orderId}', [TopUpController::class, 'debugDanaStatus']);

Route::prefix('customer')->middleware(['auth'])->group(function () {

    // Pastikan ditaruh di dalam sini
    // Route::get('/dana/akun/transfer-bank', [App\Http\Controllers\Customer\TopUpController::class, 'transferBankPage'])->name('customer.dana.transfer_bank_page');

    // Route POST yang sudah ada sebelumnya
    Route::post('/dana/bank-inquiry', [App\Http\Controllers\Customer\TopUpController::class, 'bankAccountInquiry'])->name('customer.dana.bank_inquiry');
    Route::post('/dana/transfer_bank', [App\Http\Controllers\Customer\TopUpController::class, 'transferToBank'])->name('customer.dana.transfer_bank');
    Route::post('/dana/topup-corporate', [App\Http\Controllers\Customer\TopUpController::class, 'customerTopup'])->name('customer.dana.topup_corporate');
    Route::post('/dana/transfer-bank/{id}/cek-status', [App\Http\Controllers\Customer\TopUpController::class, 'checkTransferStatus'])->name('customer.dana.check_transfer_status');
    // 3. Tombol Cek Status API
    Route::post('/dana/topup-corporate/cek-status', [App\Http\Controllers\Customer\TopUpController::class, 'checkTopupStatus'])
        ->name('customer.dana.check_topup_status');

    // 4. Tombol Hapus Riwayat
    Route::delete('/dana/topup-corporate/{id}', [App\Http\Controllers\Customer\TopUpController::class, 'destroyTopupTransaction'])
        ->name('customer.dana.destroy_topup');

    // Rute untuk Ajax Pencarian User
    Route::get('/dana/topup-corporate/search-pengguna', [App\Http\Controllers\Customer\TopUpController::class, 'searchPengguna'])
    ->name('customer.dana.search_pengguna');


    });


Route::get('/verifikasi-email', [AuthController::class, 'verifyEmailFromLink']);

Route::prefix('admin/doku')->name('admin.doku.')->group(function () {
    // Route yang sudah ada (untuk melihat saldo utama)
    Route::get('/balance', [\App\Http\Controllers\Admin\DokuBalanceController::class, 'index'])->name('balance');
    Route::post('/transfer-to-store', [\App\Http\Controllers\Admin\DokuBalanceController::class, 'transferToStore'])->name('transfer.to.store');
    // TAMBAHKAN DUA ROUTE INI:
    Route::get('/transfer', [\App\Http\Controllers\Admin\DokuBalanceController::class, 'showTransferPage'])->name('transfer');
    Route::post('/transfer', [\App\Http\Controllers\Admin\DokuBalanceController::class, 'processTransfer'])->name('transfer.process');


    });

Route::get('/dana/callback', [TopUpController::class, 'handleCallback'])->name('callback');

// 1. WEBHOOK NOTIFY (Untuk menerima notifikasi sukses dari DANA)
Route::post(
    '/dana/notify', // Dihilangkan /api-nya agar sama dengan dashboard DANA
    [DanaWebhookController::class, 'handleNotify']
)->name('dana.webhook');

// 2. RETURN PAGE (Untuk kembalian / redirect setelah bayar dari DANA)
Route::get(
    '/dana/return', // Sesuaikan URL ini juga di Dashboard DANA kolom "Finish Redirect URL"
    [DanaWebhookController::class, 'returnPage']
)->name('dana.return');


// --- RUTE DANA BINDING & CALLBACK (TANPA PREFIX) ---
Route::middleware(['auth'])->group(function () {
    // URL: https://tokosancaka.com/dana/start-binding
    Route::get('/dana/start-binding', [\App\Http\Controllers\Customer\TopUpController::class, 'startBinding'])->name('dana.start_binding');

    // URL: https://tokosancaka.com/dana/callback
    Route::get('/dana/callback', [\App\Http\Controllers\Customer\TopUpController::class, 'handleCallback'])->name('dana.callback');
});

// RUTE KEMBALIAN (RETURN URL) DARI TRIPAY
Route::get('/pembayaran/sukses-tripay', function (\Illuminate\Http\Request $request) {
    // Tangkap referensi dari URL Tripay (jika ada), atau pakai fallback
    $refNo = $request->query('reference') ?? $request->query('merchant_ref') ?? 'Pesanan Anda';
    $jenisTransaksi = $request->query('jenis', 'ppob'); // Bisa ppob, topup, dll

    // Deteksi apakah dibuka di HP atau Laptop
    $userAgent = $request->header('User-Agent');
    $isMobile = preg_match('/Android|iPhone|iPad|Mobile/i', $userAgent);

    // Anggap sukses dibuat
    $statusPembayaran = 'sukses';

    return view('sukses_tripay', compact('refNo', 'isMobile', 'statusPembayaran', 'jenisTransaksi'));
})->name('tripay.return');


// Tambahkan baris ini di tempat kamu mendeklarasikan rute admin DANA
Route::delete('/admin/dana/bulk-destroy', [TopUpController::class, 'bulkDestroyTransaction'])->name('customer.dana.bulk_destroy_transaction');


/*
|--------------------------------------------------------------------------
| RUTE CUSTOMER (MEMBUTUHKAN LOGIN)
|--------------------------------------------------------------------------
*/
Route::prefix('customer')->name('customer.')->middleware(['auth'])->group(function () {

    Route::get('/topup-dana', [TopupDanaController::class, 'create'])->name('topupdana.create');
    Route::post('/topup-dana', [TopupDanaController::class, 'store'])->name('topupdana.store');

    // PERBAIKAN: Pindahkan route bulk-destroy ke ATAS route {id}
    Route::delete('/topup-dana/bulk-destroy', [TopupDanaController::class, 'bulkDestroyTransaction'])->name('topupdana.bulk_destroy');
    Route::delete('/topup-dana/{id}', [TopupDanaController::class, 'destroyTopupTransaction'])->name('topupdana.destroy');

    // Rute Halaman Sukses (Kembalian dari DOKU/Tripay setelah bayar)
    Route::get('/topup-dana/success/{invoice?}', function($invoice = null) {
        // Kamu bisa buat view 'customer.topup.success' sendiri nanti
        return redirect()->route('customer.topupdana.create')->with('success', 'Pembayaran berhasil! Saldo DANA sedang diproses untuk invoice: ' . $invoice);
    })->name('topupdana.success');

});

Route::post('/dana/topup-dana/cek-status', [App\Http\Controllers\Customer\TopupDanaController::class, 'checkStatus'])->name('topupdana.check_status');

// ########################### API APLIKASI MOBILE EXPO TOPUP DANA #############################endregion

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/api/topup-dana', [App\Http\Controllers\Customer\TopupDanaController::class, 'apiGetTransactions']);
    Route::post('/api/topup-dana', [App\Http\Controllers\Customer\TopupDanaController::class, 'apiStore']);
    Route::post('/api/topup-dana/cek-status', [App\Http\Controllers\Customer\TopupDanaController::class, 'apiCheckStatus']);
    Route::delete('/api/topup-dana/bulk-destroy', [App\Http\Controllers\Customer\TopupDanaController::class, 'apiBulkDestroyTransaction']);
    Route::delete('/api/topup-dana/{id}', [App\Http\Controllers\Customer\TopupDanaController::class, 'apiDestroyTopupTransaction']);

// Rute API Cek Rekening (Tahap 1)
    Route::post('/api/admin/dana/bank-inquiry', [App\Http\Controllers\Customer\TopUpController::class, 'apiBankAccountInquiry']);

    // Rute API Eksekusi Transfer (Tahap 2)
    Route::post('/api/admin/dana/transfer-bank', [App\Http\Controllers\Customer\TopUpController::class, 'apiTransferToBank']);

    Route::get('/api/admin/dana/transfer-bank/history', [App\Http\Controllers\Customer\TopUpController::class, 'apiTransferBankHistory']);

    Route::get('/api/admin/dana/search-pengguna', [App\Http\Controllers\Customer\TopUpController::class, 'apiSearchPengguna']);

    // Rute API Hapus Riwayat Transfer & Inquiry Bank
    Route::delete('/api/admin/dana/transfer-bank/bulk-destroy', [App\Http\Controllers\Customer\TopUpController::class, 'apiDestroyTransferBankHistory']);

    });

Route::get('/dana/debug-status/{orderId}', [\App\Http\Controllers\DanaWebhookController::class, 'debugDanaStatus']);


    //----------------------------- Redirect saat pembayaran sukses dari PayPal ------------------------------------------
    Route::get('/checkout/paypal/return/{invoice}', [App\Http\Controllers\CheckoutController::class, 'capturePaypalReturn'])->name('paypal.capture.return');

    Route::post('/pesanan/verify-pin', [CustomerOrderController::class, 'verifyPin'])->name('verify.pin');

    Route::get('/pesanan/paypal/return/{invoice}', [CustomerOrderController::class, 'capturePaypalReturn'])
        ->name('paypal.capture.return.public');

    Route::get('/customer/pesanan/paypal/return/{invoice}', [\App\Http\Controllers\Customer\PesananController::class, 'capturePaypalReturn'])
        ->name('paypal.capture.return.customer');

    Route::get('/customer/topup/paypal/return/{invoice}', [TopUpController::class, 'capturePaypalReturn'])
        ->name('paypal.capture.return.topup');

// ############################# Controller RSUD Soeroto Ngwi #############################endregion

Route::prefix('rsud')->name('rsud.')->group(function () {

    // Pencarian alamat ekspedisi (autocomplete)
    Route::get('/api/cari-alamat', [BookingObatRsudController::class, 'searchAddressApi'])
         ->name('api.address.search');

    // Cek ongkir
    Route::post('/cek-ongkir', [BookingObatRsudController::class, 'cek_Ongkir'])
         ->name('cek.ongkir');

    // Pencarian kontak untuk autocomplete nama/HP (FIX BUG #4)
    Route::get('/api/kontak/search', [BookingObatRsudController::class, 'searchKontak'])
         ->name('api.search.kontak');  // <-- dipanggil di blade sebagai route('rsud.api.search.kontak')
                                       //     ATAU tetap bisa pakai name('api.search.kontak') jika prefix tidak di-chain ke name

    // Form booking
    Route::get('/pesanan/buat', [BookingObatRsudController::class, 'create'])
         ->name('pesanan.create');     // rsud.pesanan.create

    // Submit booking
    Route::post('/pesanan/simpan', [BookingObatRsudController::class, 'store'])
         ->name('pesanan.store');      // rsud.pesanan.store

    // Halaman sukses / kode booking — NAMA BERBEDA dari route umum
    Route::get('/pesanan/sukses', [BookingObatRsudController::class, 'success'])
         ->name('booking.success');    // rsud.booking.success  ← ini yang dipakai di store()

    // Channel pembayaran Tripay
    Route::get('/pesanan/channels', [BookingObatRsudController::class, 'getTripayChannels'])
         ->name('pesanan.channels');

    // Verifikasi PIN saldo
    Route::post('/pesanan/verify-pin', [BookingObatRsudController::class, 'verifyPin'])
         ->name('pesanan.verify.pin');

    // Cek data pasien berdasarkan Nomor RM
    Route::get('/api/cek-rm/{rm}', [BookingObatRsudController::class, 'cekDataRM'])
         ->name('api.cek.rm');         // rsud.api.cek.rm

    // Return URL PayPal
    Route::get('/pesanan/paypal/return/{invoice}', [BookingObatRsudController::class, 'capturePaypalReturn'])
         ->name('pesanan.paypal.return');
});


Route::prefix('admin/rsud-order')->name('admin.rsud.')->middleware(['auth'])->group(function () {
    Route::get('/', [AdminOrderObatController::class, 'index'])->name('index');
    Route::post('/update-racik', [AdminOrderObatController::class, 'updateStatusRacik'])->name('update_racik');
    Route::post('/payload-kiriminaja', [AdminOrderObatController::class, 'adminPayloadKiriminAja'])->name('payload_kiriminaja');

    Route::get('/{kode_booking}', [AdminOrderObatController::class, 'show'])->name('show');
    Route::delete('/{kode_booking}', [AdminOrderObatController::class, 'destroy'])->name('destroy');

    });


// Grup Rute Deliveree
Route::prefix('deliveree')->group(function () {
    Route::get('/vehicle-types', [DelivereeApiController::class, 'getVehicleTypes']);
    Route::get('/vehicle-types/{id}/extra-services', [DelivereeApiController::class, 'getExtraServices']);
    Route::post('/quote', [DelivereeApiController::class, 'getQuote']);
    Route::post('/create', [DelivereeApiController::class, 'createDelivery']);
    Route::get('/list', [DelivereeApiController::class, 'getDeliveriesList']);
    Route::get('/details/{id}', [DelivereeApiController::class, 'getDeliveryDetails']);
    Route::post('/cancel/{id}', [DelivereeApiController::class, 'cancelDelivery']);
    Route::post('/profile', [DelivereeApiController::class, 'getUserProfile']);
});

Route::get('/api/deliveree/extra-services/{vehicle_id}', [\App\Http\Controllers\CustomerOrderController::class, 'getDelivereeExtraServices']);

Route::get('/api/kiriminaja/search', [\App\Http\Controllers\CheckoutController::class, 'searchAddressAjax']);

Route::get('/checkout/search-address-ajax', [\App\Http\Controllers\CheckoutController::class, 'searchAddressAjax']);

// Halaman History / Download Khusus Guest
Route::get('/guest/history-belanja/{invoice}', [App\Http\Controllers\CheckoutController::class, 'guestHistory'])
    ->name('guest.history_belanja');

// Ubah bagian ini di baris paling bawah web.php
Route::get('/checkout/download-pdf/{invoice}', [App\Http\Controllers\CheckoutController::class, 'downloadGuestPDF'])->name('guest.download_pdf');

Route::post('/guest/history-belanja/{invoice}/send-wa', [App\Http\Controllers\CheckoutController::class, 'sendGuestWA'])->name('guest.send_wa');

Route::post('/seller/pesanan/marketplace/send-digital', [PesananController::class, 'sendDigitalManual'])->name('seller.pesanan.marketplace.send_digital');

Route::post('/guest/order/{id}/complete', [App\Http\Controllers\CheckoutController::class, 'completeOrder'])->name('guest.order.complete');

Route::prefix('ppob')->group(function () {
    Route::get('/', [MarketplacePpobController::class, 'index'])->name('ppob.index');
    // Arahkan proses pembayarannya ke fungsi baru di CheckoutController
    Route::post('/pay', [CheckoutController::class, 'storePpobDanaPayment'])->name('ppob.pay');
});


Route::get('/ipaymu', function () {
    // 1. Masukkan VA dan API Key Sandbox kamu di sini
    $va     = '1179008819435180';
    $apiKey = 'AA05770D-0816-41AF-BD92-6914BF813C2D';

   // PERHATIKAN: Cek Area COD iPaymu V2 menggunakan GET, parameter di URL!
    $url    = 'https://my.ipaymu.com/api/v2/cod/area?area=surabaya';
    $method = 'GET';

    // 2. Karena GET, jsonBody dibiarkan kosong (aturan iPaymu v2)
    $jsonBody = '';

    // 3. Generate Signature Real-time
    $requestBody  = strtolower(hash('sha256', $jsonBody));
    $stringToSign = $method . ':' . $va . ':' . $requestBody . ':' . $apiKey;
    $signature    = hash_hmac('sha256', $stringToSign, $apiKey);
    $timestamp    = date('YmdHis');

    // 4. Eksekusi cURL Murni
    $ch = curl_init($url);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'va: ' . $va,
        'signature: ' . $signature,
        'timestamp: ' . $timestamp
    ];

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        return "Error cURL: " . $err;
    }
    // Tampilkan hasil mentah ke layar browser
    return response($res)->header('Content-Type', 'application/json');
});

// Pastikan ini berada di dalam group route Admin Anda
Route::prefix('admin')->name('admin.')->middleware(['auth'])->group(function () {


    // ==========================================
    // LOG BACKUP OTP PENGGUNA
    // ==========================================
    Route::get('/log-otp', [\App\Http\Controllers\Admin\DataOtpPenggunaController::class, 'index'])->name('otp.index');
    Route::delete('/log-otp/{id}', [\App\Http\Controllers\Admin\DataOtpPenggunaController::class, 'destroy'])->name('otp.destroy');
    Route::delete('/log-otp-clear/all', [\App\Http\Controllers\Admin\DataOtpPenggunaController::class, 'clearAll'])->name('otp.clearAll');


    // (Route untuk menampilkan halaman log Anda saat ini)
    Route::get('/logs', [AdminLogController::class, 'showLogs'])->name('logs.show');

    // Route untuk Hapus Semua Log (Clear All)
    Route::post('/logs/clear', [AdminLogController::class, 'clearLogs'])->name('logs.clear');

    // Route untuk Hapus Spesifik/Bulk (Hapus Permanen)
    Route::post('/logs/destroy-selected', [AdminLogController::class, 'destroySelected'])->name('logs.destroy.selected');

});

// Pastikan ini berada di dalam group route Admin Anda
Route::prefix('admin')->name('admin.')->middleware(['auth'])->group(function () {


    // ==========================================
    // MANAJEMEN MASTER JASA (HOME, CLEAN, HEALTH)
    // ==========================================
    Route::prefix('master-jasa')->name('master_jasa.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MasterJasaController::class, 'index'])->name('index');
        Route::post('/bulk-destroy', [\App\Http\Controllers\Admin\MasterJasaController::class, 'bulkDestroy'])->name('bulk_destroy');

        // CRUD Level 1: Bidang
        Route::post('/bidang', [\App\Http\Controllers\Admin\MasterJasaController::class, 'storeBidang'])->name('bidang.store');
        Route::put('/bidang/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'updateBidang'])->name('bidang.update');
        Route::delete('/bidang/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'destroyBidang'])->name('bidang.destroy');

        // CRUD Level 2: Sub Bidang
        Route::post('/sub-bidang', [\App\Http\Controllers\Admin\MasterJasaController::class, 'storeSubBidang'])->name('sub_bidang.store');
        Route::put('/sub-bidang/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'updateSubBidang'])->name('sub_bidang.update');
        Route::delete('/sub-bidang/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'destroySubBidang'])->name('sub_bidang.destroy');

        // CRUD Level 3: Layanan
        Route::post('/layanan', [\App\Http\Controllers\Admin\MasterJasaController::class, 'storeLayanan'])->name('layanan.store');
        Route::put('/layanan/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'updateLayanan'])->name('layanan.update');
        Route::delete('/layanan/{id}', [\App\Http\Controllers\Admin\MasterJasaController::class, 'destroyLayanan'])->name('layanan.destroy');
    });

});

Route::post('/admin/settings/api/toggle-debug', [ApiSettingsController::class, 'toggleAppDebug'])->name('admin.settings.api.toggleDebug');

// RUTE BARU UNTUK TOMBOL DEBUG BCA SANDBOX
Route::post('/admin/settings/api/bca-debug', [\App\Http\Controllers\BcaController::class, 'generateDebugTools'])->name('admin.settings.api.bcaDebug');

// =========================================================================
// FITUR HYBRID CHECKOUT & CART (BEBAS AKSES TANPA LOGIN)
// =========================================================================
Route::prefix('customer')->name('customer.')->group(function () {
    Route::get('/cart', [\App\Http\Controllers\CartController::class, 'index'])->name('cart.index');
    Route::post('/cart/add/{product}', [\App\Http\Controllers\CartController::class, 'add'])->name('cart.add');
    Route::post('/cart/add-ppob', [\App\Http\Controllers\CartController::class, 'addPpob'])->name('cart.addPpob');
    Route::patch('/cart/update', [\App\Http\Controllers\CartController::class, 'update'])->name('cart.update');
    Route::delete('/cart/remove', [\App\Http\Controllers\CartController::class, 'remove'])->name('cart.remove');

    Route::get('/checkout', [\App\Http\Controllers\Customer\CheckoutController::class, 'index'])->name('checkout.index');
    Route::post('/checkout', [\App\Http\Controllers\Customer\CheckoutController::class, 'store'])->name('checkout.store');
});

// Alias nama tanpa prefix (URL berbeda agar tidak menimpa nama di atas)
Route::get('/checkout-barang', [\App\Http\Controllers\Customer\CheckoutController::class, 'index'])->name('checkout.index');
Route::post('/checkout-barang', [\App\Http\Controllers\Customer\CheckoutController::class, 'store'])->name('checkout.store');
Route::get('/keranjang', [\App\Http\Controllers\CartController::class, 'index'])->name('cart.index');



Route::prefix('admin')->name('admin.')->middleware(['auth'])->group(function () {
    Route::get('/sancaka-express/setting', [\App\Http\Controllers\Admin\SancakaExpressController::class, 'index'])->name('sancaka_express.index');
    Route::put('/sancaka-express/setting', [\App\Http\Controllers\Admin\SancakaExpressController::class, 'update'])->name('sancaka_express.update');
});

// ==========================================
// 1. AREA PUBLIC (Form Pendaftaran Driver)
// ==========================================
// Rute ini bisa diakses oleh siapa saja tanpa perlu login
Route::get('/driver/register', [RegisterDriverOnlineController::class, 'create'])->name('driver.register.create');
// Route::post('/driver/register', [RegisterDriverOnlineController::class, 'store'])->name('driver.register.store');

// --- [TAMBAHKAN KEDUA ROUTE AJAX DI BAWAH INI] ---
Route::get('/get-sub-bidang/{id}', [\App\Http\Controllers\RegisterDriverOnlineController::class, 'getSubBidang']);
Route::get('/get-layanan/{id}', [\App\Http\Controllers\RegisterDriverOnlineController::class, 'getLayanan']);

Route::post('/driver/register', [RegisterDriverOnlineController::class, 'store'])
    ->name('driver.register.store')
    ->middleware(\Spatie\Honeypot\ProtectAgainstSpam::class);

// =========================================================================
// RUTE RIWAYAT PESANAN OJEK & EXPRESS (ADMIN)
// =========================================================================
Route::middleware(['auth'])->group(function () {

    // 1. Halaman Tabel Riwayat
    Route::get('/admin/pesanan-ojek/riwayat', [\App\Http\Controllers\AdminOrderOjekController::class, 'index'])
        ->name('admin.pesanan_ojek.riwayat');

    // 2. Hapus Massal (Bulk Delete) -> WAJIB diletakkan di ATAS route {id}
    Route::delete('/admin/pesanan-ojek/bulk-destroy', [\App\Http\Controllers\AdminOrderOjekController::class, 'bulkDestroy'])
        ->name('admin.pesanan_ojek.bulk_destroy');

    // 3. Hapus Satuan (Single Delete)
    Route::delete('/admin/pesanan-ojek/{id}', [\App\Http\Controllers\AdminOrderOjekController::class, 'destroy'])
        ->name('admin.pesanan_ojek.destroy');

});


// ==========================================
// 2. AREA ADMIN (Manajemen Driver Sancaka)
// ==========================================
// Sangat disarankan rute ini dibungkus dengan middleware 'auth' (atau middleware khusus admin Anda)
// agar tidak sembarang orang bisa mengaksesnya.
Route::prefix('admin')->middleware(['auth'])->group(function () {




    // Menampilkan halaman tabel manajemen driver
    Route::get('/drivers', [RegisterDriverOnlineController::class, 'index'])->name('admin.drivers.index');

    // Update data driver dari modal edit
    Route::put('/drivers/{id}', [RegisterDriverOnlineController::class, 'update'])->name('admin.drivers.update');

    // Update status (Approve / Reject)
    Route::patch('/drivers/{id}/status', [RegisterDriverOnlineController::class, 'updateStatus'])->name('admin.drivers.status');


    // === ROUTE TAMBAHAN UNTUK PROMOSI JABATAN ===
    // Update role operasional lapangan (Promosi Jabatan: Driver / Korwil / Manajer)
    Route::patch('/drivers/{id}/role', [RegisterDriverOnlineController::class, 'updateRole'])->name('admin.drivers.update_role');

    // Hapus satu data (Single Delete)
    Route::delete('/drivers/{id}', [RegisterDriverOnlineController::class, 'destroy'])->name('admin.drivers.destroy');

    // Hapus massal dari tombol checkbox (Bulk Delete)
    Route::post('/drivers/bulk-destroy', [RegisterDriverOnlineController::class, 'bulkDestroy'])->name('admin.drivers.bulk_destroy');

});

Route::prefix('admin')->middleware(['auth'])->group(function () {
    Route::get('/whitelist', [WhitelistController::class, 'index'])->name('admin.whitelist.index');
    Route::post('/whitelist/dummy', [WhitelistController::class, 'store'])->name('admin.dummy.store');
    Route::patch('/whitelist/toggle/{id}', [WhitelistController::class, 'toggle'])->name('admin.whitelist.toggle');
});


Route::get('auth/facebook', [App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'redirectToFacebook'])->name('login.facebook');
Route::get('auth/facebook/callback', [App\Http\Controllers\Auth\AuthenticatedSessionController::class, 'handleFacebookCallback']);

// =========================================================================
// API ROUTE: MOBILE AUTH (ANDROID/EXPO) - PUBLIC
// =========================================================================
Route::post('/api/mobile/auth/google', [\App\Http\Controllers\Api\Mobile\AuthController::class, 'loginGoogle']);
Route::post('/api/mobile/auth/facebook', [\App\Http\Controllers\Api\Mobile\AuthController::class, 'loginFacebook']);

Route::post('/kontak/{id}/lengkapi-profil', [\App\Http\Controllers\PublicScanController::class, 'updateKontakProfil'])->name('kontak.lengkapi_profil');




Route::prefix('admin')->name('admin.')->middleware(['auth'])->group(function () {

    // ==========================================
    // KHUSUS MANAJEMEN MEDALI & BINTANG DRIVER
    // ==========================================
    Route::get('/reward-driver', [\App\Http\Controllers\RewardDriverOnlineController::class, 'index'])->name('reward.index');
    Route::post('/reward-driver/{id}', [\App\Http\Controllers\RewardDriverOnlineController::class, 'update'])->name('reward.update');

    // =========================================================================
    // 1. RUTE BARU: PERSENTASE AGENT (DataAutoKirimController)
    // =========================================================================
    Route::post('data-autokirim/import', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'import'])->name('data-autokirim.import');
    Route::get('data-autokirim/export/excel', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'exportExcel'])->name('data-autokirim.export.excel');
    Route::get('data-autokirim/export/pdf', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'exportPdf'])->name('data-autokirim.export.pdf');
    // Tombol Download Template Excel
    Route::get('data-autokirim/template', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'downloadTemplate'])->name('data-autokirim.template');

    Route::post('data-autokirim/bulk-destroy', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'bulkDestroy'])->name('data-autokirim.bulk-destroy');
    Route::post('data-autokirim/bulk-update', [\App\Http\Controllers\Admin\DataAutoKirimController::class, 'bulkUpdate'])->name('data-autokirim.bulk-update');

    Route::resource('data-autokirim', \App\Http\Controllers\Admin\DataAutoKirimController::class);

    // =========================================================================
    // 2. RUTE LAMA: AREA AUTOKIRIM (AutoKirimController ASLI ANDA)
    // =========================================================================
    Route::post('autokirim/import', [\App\Http\Controllers\Admin\AutoKirimController::class, 'import'])->name('autokirim.import');
    Route::resource('autokirim', \App\Http\Controllers\Admin\AutoKirimController::class);

});



// ------------------------ AREA AUTOKIRIM -------------------------------


// --- GRUP CUSTOMER ---
Route::middleware(['auth'])->prefix('customer')->name('customer.')->group(function () {
    // Form Create & Store
    Route::get('/pesanan-autokirim/create', [PesananAutokirimController::class, 'createCustomer'])->name('pesanan-autokirim.create');
    Route::post('/pesanan-autokirim', [PesananAutokirimController::class, 'store'])->name('pesanan-autokirim.store');

    // Halaman Riwayat & Aksi Khusus Customer
    Route::get('/pesanan-autokirim', [PesananAutokirimController::class, 'indexCustomer'])->name('pesanan-autokirim.index');
    Route::get('/pesanan-autokirim/{id}/cetak', [PesananAutokirimController::class, 'cetakResi'])->name('pesanan-autokirim.cetak');
    Route::get('/pesanan-autokirim/{id}/invoice', [PesananAutokirimController::class, 'cetakInvoice'])->name('pesanan-autokirim.invoice');
    Route::post('/pesanan-autokirim/{id}/cancel', [PesananAutokirimController::class, 'cancelOrder'])->name('pesanan-autokirim.cancel');

    Route::get('/riwayat-pencairan', [\App\Http\Controllers\KomisiAgentController::class, 'riwayatPencairanCustomer'])->name('riwayat-pencairan');
    Route::post('/riwayat-pencairan/tarik', [\App\Http\Controllers\KomisiAgentController::class, 'tarikKomisiMandiri'])->name('riwayat-pencairan.tarik');

    });

    // --- GRUP ADMIN ---
    Route::middleware(['auth'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('/pesanan-autokirim', [PesananAutokirimController::class, 'indexAdmin'])->name('pesanan-autokirim.index');

        // --- MASUKKAN 3 BARIS INI ---
        Route::get('/pesanan-autokirim/create', [PesananAutokirimController::class, 'createAdmin'])->name('pesanan-autokirim.create');
        Route::post('/pesanan-autokirim', [PesananAutokirimController::class, 'store'])->name('pesanan-autokirim.store');
        Route::post('/pesanan-autokirim/ajax-pickup', [PesananAutokirimController::class, 'generatePickupPointAjax'])->name('pesanan-autokirim.ajax-pickup');
        // ----------------------------

        // 🌟🌟 TAMBAHKAN DUA BARIS INI UNTUK MENU MULTI KOLI 🌟🌟
        Route::get('/koli/create', [PesananAutokirimController::class, 'createMultiAdmin'])->name('koli.create');
        Route::post('/koli/store', [PesananAutokirimController::class, 'storeMulti'])->name('autokirim.koli.store');

        Route::post('/pesanan-autokirim/ajax-pickup', [PesananAutokirimController::class, 'generatePickupPointAjax'])->name('pesanan-autokirim.ajax-pickup');


        // ---> TAMBAHKAN 2 ROUTE INI UNTUK FITUR EDIT <---
        Route::get('/pesanan-autokirim/{id}/edit', [PesananAutokirimController::class, 'editAdmin'])->name('pesanan-autokirim.edit');
        Route::put('/pesanan-autokirim/{id}', [PesananAutokirimController::class, 'updateAdmin'])->name('pesanan-autokirim.update');

        // TAMBAHAN ROUTE AKSI BARU (Ini bawaan kode asli kamu)
        Route::get('/pesanan-autokirim/{id}/cetak', [PesananAutokirimController::class, 'cetakResi'])->name('pesanan-autokirim.cetak');
        Route::get('/pesanan-autokirim/{id}/invoice', [PesananAutokirimController::class, 'cetakInvoice'])->name('pesanan-autokirim.invoice');
        Route::post('/pesanan-autokirim/{id}/cancel', [PesananAutokirimController::class, 'cancelOrder'])->name('pesanan-autokirim.cancel');
        Route::delete('/pesanan-autokirim/{id}', [PesananAutokirimController::class, 'destroy'])->name('pesanan-autokirim.destroy');
        Route::post('/pesanan-autokirim/bulk-delete', [PesananAutokirimController::class, 'bulkDestroy'])->name('pesanan-autokirim.bulk_destroy');

        Route::get('/api/tracking-autokirim', [\App\Http\Controllers\TrackingController::class, 'apiTrackAutokirim'])->name('api.tracking-autokirim');


        });

    // --- GRUP AJAX/API INTERNAL ---
    Route::prefix('api/autokirim')->name('api.autokirim.')->group(function () {
        Route::get('/search-address', [PesananAutokirimController::class, 'searchAddressAjax'])->name('search_address');
        Route::post('/cek-ongkir', [PesananAutokirimController::class, 'cekOngkirAjax'])->name('cek_ongkir');
    });


Route::prefix('admin')->middleware(['auth'])->name('admin.')->group(function () {
    Route::get('/komisi-agent', [\App\Http\Controllers\KomisiAgentController::class, 'index'])->name('komisi-agent.index');
    Route::post('/komisi-agent/update/{id}', [\App\Http\Controllers\KomisiAgentController::class, 'update'])->name('komisi-agent.update');
    Route::delete('/komisi-agent/reset/{id}', [\App\Http\Controllers\KomisiAgentController::class, 'destroy'])->name('komisi-agent.destroy');

    Route::delete('/komisi-agent/delete/{id}', [\App\Http\Controllers\KomisiAgentController::class, 'deleteUser'])->name('komisi-agent.delete');
    Route::post('/komisi-agent/bulk-update', [\App\Http\Controllers\KomisiAgentController::class, 'bulkUpdate'])->name('komisi-agent.bulk-update');
    Route::post('/komisi-agent/bulk-destroy', [\App\Http\Controllers\KomisiAgentController::class, 'bulkDestroy'])->name('komisi-agent.bulk-destroy');

    Route::post('/komisi-agent/cairkan', [\App\Http\Controllers\KomisiAgentController::class, 'cairkanKomisi'])->name('komisi-agent.cairkan');
    Route::get('/riwayat-pencairan', [\App\Http\Controllers\KomisiAgentController::class, 'riwayatPencairan'])->name('riwayat-pencairan.index');

    });


    // Jika diletakkan di group route ber-auth (web)
Route::post('/customer/pesanan-autokirim/ajax-pickup', [PesananAutokirimController::class, 'generatePickupPointAjax'])->name('customer.pesanan-autokirim.ajax-pickup');


Route::prefix('admin')->middleware(['auth'])->group(function () {

    // Taruh route untuk blokir IP di sini
    Route::get('/blocked-ips', [BlockedIpController::class, 'index'])->name('admin.blocked-ips.index');
    Route::post('/blocked-ips', [BlockedIpController::class, 'store'])->name('admin.blocked-ips.store');
    Route::delete('/blocked-ips/{id}', [BlockedIpController::class, 'destroy'])->name('admin.blocked-ips.destroy');

});

Route::post('/admin/save-fcm-token', [\App\Http\Controllers\PesananAutokirimController::class, 'saveFcmTokenWeb']);

// =========================================================================
// FITUR RAB PROYEK (WAJIB DI ATAS WILDCARD SHORT URL)
// =========================================================================
// LOG LOG
Route::middleware(['auth'])->group(function () {
    // Route untuk Master Proyek
    Route::resource('proyek', ProyekController::class);

    Route::post('/proyek/{proyek}/catatan', [\App\Http\Controllers\ProyekController::class, 'simpanCatatan'])->name('proyek.catatan');

    // Ubah Route RAB agar menerima parameter ID proyek untuk Import/Export
    Route::post('/proyek/{proyek}/rab/import', [RabItemController::class, 'import'])->name('rab.import');
    Route::get('/proyek/{proyek}/rab/pdf', [RabItemController::class, 'exportPdf'])->name('rab.pdf');
    Route::resource('rab', RabItemController::class)->except(['index', 'show']);
});

// =========================================================================
// FITUR SHARE LINK PUBLIC RAB (TANPA LOGIN)
// =========================================================================
Route::get('/p/{proyek}/rab', [\App\Http\Controllers\ProyekController::class, 'sharePublic'])->name('proyek.public.share');

// LOG LOG: Route untuk memproses form update/simpan dari halaman public RAB
Route::put('/proyek/{proyek}/share-update', [\App\Http\Controllers\ProyekController::class, 'updateSharePublic'])->name('proyek.updateShare');


// 1. ROUTE UNTUK HALAMAN ADMIN
Route::prefix('admin/short-urls')->group(function () {
    Route::get('/', [ShortUrlController::class, 'index']);
    Route::get('/create', [ShortUrlController::class, 'create']);
    Route::post('/bulk-destroy', [ShortUrlController::class, 'bulkDestroy']); // Route Bulk Delete
    Route::get('/check-code', [ShortUrlController::class, 'checkCode']);
    Route::get('/{id}/edit', [ShortUrlController::class, 'edit']); // Route Edit Form
    Route::put('/{id}', [ShortUrlController::class, 'update']); // Route Update Action
    Route::delete('/{id}', [ShortUrlController::class, 'destroy']);
});

// 2. ROUTE UNTUK SUBMIT/GENERATE
Route::post('/shorten', [ShortUrlController::class, 'store']);

// 3. ROUTE UNTUK REDIRECT (WAJIB DI PALING BAWAH)
Route::get('/{short_code}', [ShortUrlController::class, 'redirect']);
