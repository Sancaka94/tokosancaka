<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Api;
use App\Models\User;
use App\Models\ShiftKas;
use App\Models\ShiftFlow;
use App\Services\DanaSignatureService;
use App\Services\PosAccountingCalculator;
use App\Services\ErpAkuntansiJournalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class PosApiController extends Controller
{
    protected $danaSignature;

    public function __construct(DanaSignatureService $danaSignature)
    {
        $this->danaSignature = $danaSignature;
        // Inisialisasi Config DANA saat controller dipanggil
        $this->applyDynamicConfig();
    }

    public function getProducts(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized - Token tidak valid'], 401);
            }

            // 🔥 KUNCI PERBAIKAN: Gunakan parent_id jika yang login adalah Karyawan
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            // Fokus pencarian berdasarkan store_id pemilik
            $query = Product::where('store_id', $storeId)
                            ->where('status', 'active');

            if ($request->filled('search')) {
                $keyword = trim($request->search);
                $query->where(function($q) use ($keyword) {
                    $q->where('name', 'like', '%' . $keyword . '%')
                      ->orWhere('sku', 'like', '%' . $keyword . '%');
                });
            }

            $products = $query->latest()->get();

            $products->map(function ($item) {
                $imagePath = $item->image_url ?? $item->image ?? $item->foto ?? null;
                if ($imagePath && strpos($imagePath, 'http') !== 0) {
                    $item->full_image_url = asset('storage/' . ltrim($imagePath, '/'));
                } else {
                    $item->full_image_url = $imagePath;
                }
                return $item;
            });

            return response()->json(['success' => true, 'data' => $products]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'ERROR ASLI: ' . $e->getMessage() . ' | Baris: ' . $e->getLine()], 500);
        }
    }

    public function processTransaction(Request $request)
    {
        $request->validate([
            'payment_method'  => 'required|string',
            'amount_paid'     => 'required|numeric',
            'items'           => 'required|array|min:1',
            'subtotal'        => 'nullable|numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'promo_code'      => 'nullable|string|max:50',
            'customer_name'   => 'nullable|string|max:150',
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        DB::beginTransaction();
        try {
            $invoiceNumber = 'POS-' . date('YmdHis') . rand(10, 99);

            // Hitung ulang subtotal dari item untuk mencegah manipulasi nominal
            $calculatedSubtotal = collect($request->items)->sum(function ($item) {
                return $item['price'] * $item['qty'];
            });

            $discountAmount = max(0, min((float) ($request->discount_amount ?? 0), $calculatedSubtotal));
            $grandTotal     = max(0, $calculatedSubtotal - $discountAmount);

            // Snapshot pajak/HPP per item agar jurnal otomatis tidak menebak nilai saat posting.
            $productIds = collect($request->items)->pluck('id')->unique()->values();
            $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

            $calcItems = collect($request->items)->map(function ($item) use ($products) {
                $product = $products->get((int) $item['id']);
                $cost = $product ? (float) ($product->modal ?? $product->harga_beli ?? 0) : 0;

                return [
                    'id' => (int) $item['id'],
                    'qty' => (int) $item['qty'],
                    'price' => (float) $item['price'],
                    'taxable' => filter_var($item['taxable'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    'cost_price' => $cost,
                ];
            })->all();

            $posCalc = app(PosAccountingCalculator::class)->calculate(
                $calcItems,
                $calculatedSubtotal,
                $discountAmount
            );

            $customerName = trim((string) ($request->customer_name ?? ''));
            if ($customerName === '') {
                $customerName = 'Pelanggan Umum';
            }

            $promoCode = trim((string) ($request->promo_code ?? ''));
            $promoCode = $promoCode !== '' ? strtoupper($promoCode) : null;

            $isQris = strtoupper($request->payment_method) === 'QRIS';
            $status = $isQris ? 'pending' : 'paid';

            // ID Pemilik Toko (Owner)
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            // Nama Kasir / Operator yang login
            $operatorName = $user->nama_lengkap ?? 'Kasir';

            $order = Order::create([
                'invoice_number'   => $invoiceNumber,
                'user_id'          => $storeId,
                'subtotal'         => $calculatedSubtotal,
                'discount_amount'  => $discountAmount,
                'shipping_cost'    => 0,
                'shipping_method'  => 'Di Tempat (POS)',
                'shipping_address' => $operatorName,
                'customer_name'    => $customerName,
                'promo_code'       => $promoCode,
                'total_amount'     => $grandTotal,
                'payment_method'   => $request->payment_method,
                'status'           => $status,
                'type'             => 'pos',
                'tax_amount'       => $posCalc['ppn'],
                'ppn_amount'       => $posCalc['ppn'],
                'cost_total'       => $posCalc['cost_total'],
                'journal_status'   => 'none',
                'journal_revision' => 0,
            ]);

            foreach ($posCalc['items'] as $snapshot) {
                OrderItem::create([
                    'order_id'            => $order->id,
                    'product_id'          => $snapshot['id'],
                    'quantity'            => $snapshot['qty'],
                    'price'               => $snapshot['price'],
                    'cost_price'          => $snapshot['cost_price'],
                    'taxable'             => $snapshot['taxable'],
                    'ppn_amount'          => $snapshot['ppn_amount'],
                    'net_amount'          => $snapshot['net_amount'],
                    'discount_allocated'  => $snapshot['discount_allocated'],
                ]);

                // Kurangi stok produk secara langsung
                Product::where('id', $snapshot['id'])->decrement('stock', $snapshot['qty']);
            }

            // Sinkronkan statistik pelanggan jika bukan "Pelanggan Umum" & terdaftar di pos_customers
            if (strtolower($customerName) !== 'pelanggan umum') {
                $customer = \App\Models\PosCustomer::where('store_id', $storeId)
                    ->whereRaw('LOWER(name) = ?', [strtolower($customerName)])
                    ->first();

                if ($customer) {
                    $customer->increment('total_transactions', 1);
                    $customer->increment('total_spent', $grandTotal);
                }
            }

            $paymentUrl = null;

            // Jika QRIS, request ke DANA MPM Generate API menggunakan $grandTotal setelah diskon
            if ($isQris) {
                $danaRes = $this->generateDanaQrisMpm($invoiceNumber, $grandTotal);

                if (!$danaRes['success']) {
                    throw new \Exception($danaRes['message']);
                }

                $paymentUrl = $danaRes['qr_content'] ?? $danaRes['qr_image'];

                $order->payment_url = $paymentUrl;
                $order->save();
            }

            DB::commit();

            $journalResult = [
                'success' => false,
                'message' => 'Jurnal POS akan diposting saat pembayaran terkonfirmasi.',
            ];
            if (!$isQris) {
                $journalResult = app(ErpAkuntansiJournalService::class)->postPosSale($order->id);
            }

            return response()->json([
                'success' => true,
                'message' => $isQris ? 'Menunggu Pembayaran QRIS DANA' : 'Transaksi berhasil!',
                'data'    => [
                    'invoice'         => $invoiceNumber,
                    'customer_name'   => $customerName,
                    'promo_code'      => $promoCode,
                    'subtotal'        => $calculatedSubtotal,
                    'discount_amount' => $discountAmount,
                    'total'           => $grandTotal,
                    'payment_url'     => $paymentUrl,
                    'journal_status'  => $isQris ? 'pending' : ($journalResult['success'] ? 'posted' : 'failed'),
                    'journal_message' => $journalResult['message'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Mencoba posting jurnal POS yang belum terposting / gagal (retry).
     * POST /api/mobile/pos/journal/sync
     */
    public function syncPosJournals(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $orders = Order::where('user_id', $storeId)
                ->where('shipping_method', 'Di Tempat (POS)')
                ->where('status', 'paid')
                ->orderBy('id')
                ->limit(100)
                ->get();

            $results = $orders->map(fn ($order) => app(ErpAkuntansiJournalService::class)->postPosSale($order->id))->values();

            return response()->json([
                'success' => true,
                'processed' => $results->count(),
                'posted' => $results->where('success', true)->count(),
                'failed' => $results->where('success', false)->count(),
                'results' => $results,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function getHistory(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $userId = $user->id_pengguna ?? $user->id;

            $history = Order::with(['items.product'])
                ->where(function ($q) use ($storeId, $userId) {
                    $q->where('user_id', $storeId)
                        ->orWhere('user_id', $userId);
                })
                ->where('shipping_method', 'Di Tempat (POS)')
                ->orderBy('created_at', 'desc')
                ->get();

            $history->map(function ($order) {
                // Pastikan field pelanggan, promo, subtotal & diskon selalu eksplisit dan aman dari NULL
                $order->customer_name   = !empty(trim((string) $order->customer_name)) ? $order->customer_name : 'Pelanggan Umum';
                $order->promo_code      = !empty(trim((string) $order->promo_code)) ? strtoupper($order->promo_code) : null;
                $order->subtotal        = (float) ($order->subtotal ?? $order->total_amount ?? 0);
                $order->discount_amount = (float) ($order->discount_amount ?? 0);
                $order->operator_name   = $order->shipping_address ?? 'Admin';

                if ($order->items) {
                    $order->items->map(function ($item) {
                        if ($item->product) {
                            $imagePath = $item->product->image_url ?? $item->product->image ?? $item->product->foto ?? null;
                            if ($imagePath && strpos($imagePath, 'http') !== 0) {
                                $item->product->full_image_url = asset('storage/' . ltrim($imagePath, '/'));
                            } else {
                                $item->product->full_image_url = $imagePath;
                            }
                        }
                        return $item;
                    });
                }
                return $order;
            });

            return response()->json(['success' => true, 'data' => $history]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Daftar user/akses POS untuk sync offline (login PIN offline).
     * GET /api/mobile/pos/users
     */
    public function getUsers(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $users = \App\Models\Pengguna::where(function ($q) use ($user, $storeId) {
                $q->where('id_pengguna', $user->id_pengguna ?? $user->id)
                    ->orWhere('parent_id', $storeId);
            })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'Nonaktif');
                })
                ->get([
                    'id_pengguna',
                    'parent_id',
                    'nama_lengkap',
                    'email',
                    'no_wa',
                    'password_hash',
                    'pin',
                    'role',
                    'status',
                    'store_name',
                    'created_at',
                ]);

            $data = $users->map(function ($u) use ($user) {
                return [
                    'id_pengguna' => (int) $u->id_pengguna,
                    'email' => $u->email,
                    'no_wa' => $u->no_wa,
                    'password_hash' => $u->password_hash,
                    'pin_hash' => $u->pin,
                    'role' => $u->role,
                    'status' => $u->status,
                    'store_id' => $u->parent_id ?: ($u->id_pengguna ?? $user->id),
                    'store_name' => $u->store_name ?: ($user->store_name ?? ''),
                    'created_at' => $u->created_at,
                ];
            })->values();

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            Log::error('[POS_API] Gagal ambil user POS', [
                'message' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Daftar pengeluaran POS (sync dua arah dengan SQLite lokal).
     * GET /api/mobile/pos/expenses
     */
    public function getExpenses(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $kodeToko = (string) ($user->parent_id ?? $user->id_pengguna ?? $user->id);
            $rows = DB::table('pos_expenses')
                ->where('kode_toko', $kodeToko)
                ->orderByDesc('created_at')
                ->get();

            $data = $rows->map(function ($row) {
                return [
                    'id' => (int) $row->client_id,
                    'expense_type' => $row->expense_type,
                    'description' => $row->description,
                    'amount' => (float) $row->amount,
                    'kasir_name' => $row->kasir_name,
                    'category' => $row->category,
                    'receipt_url' => $row->receipt_url,
                    'status' => $row->status,
                    'created_at' => date('c', strtotime($row->created_at)),
                    'notes' => $row->notes,
                    'synced' => 1,
                    'source' => 'server',
                ];
            })->values();

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            Log::error('[POS_API] Gagal ambil pengeluaran', [
                'message' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Simpan/upsert satu pengeluaran POS dari antrean SQLite.
     * POST /api/mobile/pos/expenses
     */
    public function syncExpenses(Request $request)
    {
        try {
            $validated = $request->validate([
                'id' => 'required|integer|min:1',
                'expense_type' => 'nullable|string|max:64',
                'description' => 'required|string',
                'amount' => 'required|numeric',
                'kasir_name' => 'nullable|string|max:120',
                'category' => 'nullable|string|max:64',
                'receipt_url' => 'nullable|string|max:500',
                'status' => 'nullable|string|max:16',
                'created_at' => 'nullable|date',
                'notes' => 'nullable|string',
            ]);

            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $kodeToko = (string) ($user->parent_id ?? $user->id_pengguna ?? $user->id);
            $clientId = (string) $validated['id'];
            $createdAt = date('Y-m-d H:i:s', strtotime($validated['created_at'] ?? now()));
            $payload = [
                'kode_toko' => $kodeToko,
                'client_id' => $clientId,
                'expense_type' => $validated['expense_type'] ?? 'operasional',
                'description' => $validated['description'],
                'amount' => (float) $validated['amount'],
                'kasir_name' => $validated['kasir_name'] ?? 'Kasir',
                'category' => $validated['category'] ?? ($validated['expense_type'] ?? 'operasional'),
                'receipt_url' => $validated['receipt_url'] ?? '',
                'status' => $validated['status'] ?? 'paid',
                'notes' => $validated['notes'] ?? '',
                'created_at' => $createdAt,
                'updated_at' => now(),
            ];

            $existing = DB::table('pos_expenses')
                ->where('kode_toko', $kodeToko)
                ->where('client_id', $clientId)
                ->first();

            if ($existing) {
                DB::table('pos_expenses')->where('id', $existing->id)->update($payload);
            } else {
                DB::table('pos_expenses')->insert($payload);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => (int) $clientId,
                    'expense_type' => $payload['expense_type'],
                    'description' => $payload['description'],
                    'amount' => $payload['amount'],
                    'kasir_name' => $payload['kasir_name'],
                    'category' => $payload['category'],
                    'receipt_url' => $payload['receipt_url'],
                    'status' => $payload['status'],
                    'created_at' => $createdAt,
                    'notes' => $payload['notes'],
                    'synced' => 1,
                    'source' => 'server',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[POS_API] Gagal sinkron pengeluaran', [
                'message' => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

   // ==============================================
    // CRUD STOK PRODUK
    // ==============================================
    public function storeProduct(Request $request)
    {
        $request->validate([
            'name'  => 'required|string|max:255',
            'price' => 'required|numeric', // Harga Jual
            'modal' => 'required|numeric', // 🔥 Harga Beli (Modal)
            'stock' => 'required|numeric',
            'sku'   => 'nullable|string|max:100',
            'image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $slug = \Illuminate\Support\Str::slug($request->name) . '-' . uniqid();
            $imagePath = null;
            if ($request->hasFile('image')) {
                $imagePath = $request->file('image')->store('products', 'public');
            }

            $product = Product::create([
                'store_id'    => $user->id_pengguna ?? $user->id,
                'seller_name' => $user->nama_lengkap,
                'name'        => $request->name,
                'price'       => $request->price,
                'modal'       => $request->modal, // 🔥 Simpan modal
                'stock'       => $request->stock,
                'sku'         => $request->sku,
                'image_url'   => $imagePath,
                'status'      => 'active',
                'slug'        => $slug
            ]);

            return response()->json(['success' => true, 'message' => 'Produk berhasil ditambahkan', 'data' => $product]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function updateProduct(Request $request, $id)
    {
        $request->validate([
            'name'  => 'required|string|max:255',
            'price' => 'required|numeric', // Harga Jual
            'modal' => 'required|numeric', // 🔥 Harga Beli (Modal)
            'stock' => 'required|numeric',
            'sku'   => 'nullable|string|max:100',
            'image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $product = Product::find($id);
            if (!$product) return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);

            $updateData = [
                'name'  => $request->name,
                'price' => $request->price,
                'modal' => $request->modal, // 🔥 Update modal
                'stock' => $request->stock,
                'sku'   => $request->sku
            ];

            if ($request->hasFile('image')) {
                $updateData['image_url'] = $request->file('image')->store('products', 'public');
            }

            $product->update($updateData);

            return response()->json(['success' => true, 'message' => 'Produk berhasil diperbarui', 'data' => $product]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function destroyProduct($id)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $product = Product::find($id);
            if (!$product) return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);

            $product->delete();
            return response()->json(['success' => true, 'message' => 'Produk berhasil dihapus']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function bulkDestroyProducts(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            Product::whereIn('id', $request->ids)->delete();
            return response()->json(['success' => true, 'message' => count($request->ids) . ' produk berhasil dihapus']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

   // ==============================================
    // HELPER: DANA GATEWAY (GAPURA IPG FULL)
    // ==============================================
    private function createDanaPaymentGateway($invoiceNumber, $amount, $user, $paymentMethod = 'ALL')
    {
        Log::info('[API MOBILE - POS] Memulai request DANA untuk POS: ' . $invoiceNumber);

        $timestamp = \Carbon\Carbon::now('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
        $validUpTo = \Carbon\Carbon::now('Asia/Jakarta')->addMinutes(30)->format('Y-m-d\TH:i:sP');
        $amountValue = number_format((float)$amount, 2, '.', '');

        $path = '/payment-gateway/v1.0/debit/payment-host-to-host.htm';

        $body = [
            "partnerReferenceNo" => (string) $invoiceNumber,
            "merchantId"         => config('services.dana.merchant_id'),
            "amount"             => [
                "value"    => $amountValue,
                "currency" => "IDR"
            ],
            "validUpTo"          => $validUpTo,
            "urlParams"          => [
                [
                    "url"        => url('/pos/success?trx_id='.$invoiceNumber),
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
                "order"   => [
                    "orderTitle"        => substr("POS - " . $invoiceNumber, 0, 64),
                    "merchantTransType" => "01",
                    "scenario"          => "REDIRECT",
                    "buyer"             => [
                        "externalUserId"   => (string) ($user->id_pengguna ?? 'GUEST' . rand(100,999)),
                        "externalUserType" => "MERCHANT_USER",
                        "nickname"         => substr($user->nama_lengkap ?? 'Customer', 0, 40)
                    ]
                ],
                "mcc"     => "5732",
                "envInfo" => [
                    "sourcePlatform"    => "IPG",
                    "terminalType"      => "SYSTEM",
                    "orderTerminalType" => "WEB"
                ]
            ]
        ];

        // WAJIB UNTUK QRIS: Tambahkan externalStoreId dan tentukan payMethod
        if (strtoupper($paymentMethod) === 'QRIS') {
            // Gunakan Store ID dari DANA Sandbox/Production Anda
            $body['externalStoreId'] = config('services.dana.external_store_id', '216620010023027154781');
            $body['payOptionDetails'] = [
                [
                    "payMethod" => "QR_CODE"
                ]
            ];
        }

        $jsonBody = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $accessToken = $this->danaSignature->getAccessToken();
            $signature   = $this->danaSignature->generateSignature('POST', $path, $jsonBody, $timestamp);
            $baseUrl     = config('services.dana.base_url');

            $headers = [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'X-TIMESTAMP'   => $timestamp,
                'X-SIGNATURE'   => $signature,
                'ORIGIN'        => config('services.dana.origin'),
                'X-PARTNER-ID'  => config('services.dana.x_partner_id'),
                'X-EXTERNAL-ID' => (string) time() . \Illuminate\Support\Str::random(6),
                'CHANNEL-ID'    => '95221'
            ];

            $response = Http::withHeaders($headers)
                ->withBody($jsonBody, 'application/json')
                ->post($baseUrl . $path);

            $result = $response->json();

            if (isset($result['responseCode']) && $result['responseCode'] === '2005400') {

                // 1. Tangkap Raw String QRIS (Jika metode = QRIS)
                if (isset($result['additionalInfo']['paymentCode'])) {
                    return [
                        'success' => true,
                        'redirect_url' => $result['additionalInfo']['paymentCode'], // Berisi String QRIS (000201010212...)
                        'is_qris' => true
                    ];
                }

                // 2. Tangkap URL Web (Jika metode = ALL / E-Wallet)
                $redirectUrl = $result['appLinkUrl'] ?? $result['webRedirectUrl'] ?? null;
                if (!empty($redirectUrl)) {
                    return [
                        'success' => true,
                        'redirect_url' => $redirectUrl,
                        'is_qris' => false
                    ];
                }
            }

            return ['success' => false, 'message' => $result['responseMessage'] ?? 'Terjadi kesalahan sistem DANA'];

        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'Koneksi DANA Error: ' . $e->getMessage()];
        }
    }

    private function applyDynamicConfig()
    {
        $settings = Api::pluck('value', 'key')->toArray();
        $isProduction = ($settings['dana_production_mode'] ?? '0') == '1';

        if ($isProduction) {
            config([
                'services.dana.dana_env'      => 'PRODUCTION',
                'services.dana.base_url'      => 'https://api.saas.dana.id',
                'services.dana.merchant_id'   => $settings['dana_prod_merchant_id'] ?? env('DANA_PROD_MERCHANT_ID'),
                'services.dana.external_store_id' => $settings['dana_prod_store_id'] ?? env('DANA_PROD_STORE_ID'), // Tambahkan baris ini
                'services.dana.client_id'     => $settings['dana_prod_client_id'] ?? env('DANA_PROD_CLIENT_ID'),
                'services.dana.x_partner_id'  => $settings['dana_prod_client_id'] ?? env('DANA_PROD_CLIENT_ID'),
                'services.dana.private_key'   => $settings['dana_prod_private_key'] ?? env('DANA_PROD_PRIVATE_KEY'),
                'services.dana.client_secret' => $settings['dana_prod_client_secret'] ?? env('DANA_PROD_CLIENT_SECRET'),
                'services.dana.origin'        => env('DANA_ORIGIN', 'https://tokosancaka.com'),
            ]);
        } else {
            config([
                'services.dana.dana_env'      => 'SANDBOX',
                'services.dana.base_url'      => 'https://api.sandbox.dana.id',
                'services.dana.merchant_id'   => $settings['dana_sandbox_merchant_id'] ?? env('DANA_MERCHANT_ID'),
                'services.dana.external_store_id' => $settings['dana_sandbox_store_id'] ?? env('DANA_STORE_ID'), // Tambahkan baris ini
                'services.dana.client_id'     => $settings['dana_sandbox_client_id'] ?? env('DANA_X_PARTNER_ID'),
                'services.dana.x_partner_id'  => $settings['dana_sandbox_client_id'] ?? env('DANA_X_PARTNER_ID'),
                'services.dana.private_key'   => $settings['dana_sandbox_private_key'] ?? env('DANA_PRIVATE_KEY'),
                'services.dana.client_secret' => $settings['dana_sandbox_client_secret'] ?? env('DANA_CLIENT_SECRET'),
                'services.dana.origin'        => env('DANA_ORIGIN', 'https://tokosancaka.com'),
            ]);
        }
    }

    // ==============================================
    // HELPER: DANA GATEWAY (QRIS MPM GENERATE)
    // ==============================================
    private function generateDanaQrisMpm($invoiceNumber, $amount)
    {
        Log::info('[API MOBILE - POS] === MULAI REQUEST DANA MPM ===');
        Log::info('Invoice: ' . $invoiceNumber . ' | Amount: ' . $amount);

        $timestamp = \Carbon\Carbon::now('Asia/Jakarta')->format('Y-m-d\TH:i:sP');
        $validityPeriod = \Carbon\Carbon::now('Asia/Jakarta')->addMinutes(30)->format('Y-m-d\TH:i:sP');
        $amountValue = number_format((float)$amount, 2, '.', '');

        $path = '/v1.0/qr/qr-mpm-generate.htm';

        // Ambil konfigurasi
        $merchantId = config('services.dana.merchant_id');
        $storeId = config('services.dana.external_store_id', '216620010023027154781');

        $body = [
            "merchantId"         => $merchantId,
            "storeId"            => $storeId,
            "partnerReferenceNo" => (string) $invoiceNumber,
            "amount"             => [
                "value"    => $amountValue,
                "currency" => "IDR"
            ],
            "validityPeriod"     => $validityPeriod,
            "additionalInfo"     => [
                "envInfo" => [
                    "sourcePlatform"    => "IPG",
                    "terminalType"      => "SYSTEM",
                    "orderTerminalType" => "APP"
                ]
            ]
        ];

        $jsonBody = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            $accessToken = $this->danaSignature->getAccessToken();
            $signature   = $this->danaSignature->generateSignature('POST', $path, $jsonBody, $timestamp);
            $baseUrl     = config('services.dana.base_url');

            $headers = [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'X-TIMESTAMP'   => $timestamp,
                'X-SIGNATURE'   => $signature,
                'ORIGIN'        => config('services.dana.origin'),
                'X-PARTNER-ID'  => config('services.dana.x_partner_id'),
                'X-EXTERNAL-ID' => (string) time() . \Illuminate\Support\Str::random(6),
                'CHANNEL-ID'    => '95221'
            ];

            // LOG PAYLOAD & HEADERS SEBELUM KIRIM
            Log::info('DANA_REQUEST_URL: ' . $baseUrl . $path);
            Log::info('DANA_REQUEST_HEADERS: ', $headers);
            Log::info('DANA_REQUEST_BODY: ' . $jsonBody);

            $response = Http::withHeaders($headers)
                ->withBody($jsonBody, 'application/json')
                ->post($baseUrl . $path);

            // LOG RAW RESPONSE DARI DANA
            Log::info('DANA_RESPONSE_STATUS: ' . $response->status());
            Log::info('DANA_RESPONSE_BODY: ' . $response->body());
            Log::info('[API MOBILE - POS] === SELESAI REQUEST DANA MPM ===');

            $result = $response->json();

            if (isset($result['responseCode']) && $result['responseCode'] === '2004700') {
                return [
                    'success' => true,
                    'qr_content' => $result['qrContent'] ?? null,
                    'qr_image'   => $result['qrImage'] ?? null,
                    'qr_url'     => $result['qrUrl'] ?? null
                ];
            }

            return ['success' => false, 'message' => $result['responseMessage'] ?? 'Gagal generate QRIS DANA'];

        } catch (\Exception $e) {
            Log::error('DANA_EXCEPTION: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Koneksi DANA Error: ' . $e->getMessage()];
        }
    }

    public function downloadQris($invoice)
    {
        $order = \App\Models\Order::where('invoice_number', $invoice)->first();

        if (!$order || !$order->payment_url) {
            return response('QRIS tidak ditemukan', 404);
        }

        // 🔥 1. BERSIHKAN SAMPAH SPASI (Ini yang sering bikin gambar rusak/corrupt)
        if (ob_get_level()) {
            ob_end_clean();
        }

        try {
            // 🔥 2. Coba Generate dalam bentuk PNG
            $image = QrCode::format('png')
                           ->size(400)
                           ->margin(2)
                           ->generate($order->payment_url);

            return response($image)
                    ->header('Content-type', 'image/png')
                    ->header('Content-Disposition', 'attachment; filename="QRIS_'.$invoice.'.png"');

        } catch (\Exception $e) {
            // 🔥 3. JIKA GAGAL (karena ekstensi Imagick di hosting mati), OTOMATIS GANTI KE SVG
            // SVG adalah format gambar vektor web yang pasti jalan di semua server tanpa ekstensi tambahan

            $image = QrCode::size(400)
                           ->margin(2)
                           ->generate($order->payment_url);

            return response($image)
                    ->header('Content-type', 'image/svg+xml')
                    ->header('Content-Disposition', 'attachment; filename="QRIS_'.$invoice.'.svg"');
        }
    }

  public function getReport(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $filter = $request->query('filter', 'Minggu Ini');

            $query = Order::with('items.product')
                ->where('user_id', $storeId)
                ->where('shipping_method', 'Di Tempat (POS)')
                ->where('status', 'paid');

            $now = \Carbon\Carbon::now('Asia/Jakarta');

            if ($filter === 'Hari Ini') {
                $query->whereDate('created_at', $now->toDateString());
            } elseif ($filter === 'Minggu Ini') {
                $query->whereBetween('created_at', [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()]);
            } elseif ($filter === 'Bulan Ini') {
                $query->whereMonth('created_at', $now->month)->whereYear('created_at', $now->year);
            }

            $orders = $query->get();

            $totalPendapatan = 0;
            $totalDiskon = 0;
            $totalProfit = 0;
            $productSales = [];

            // 1. Hitung Summary Card & Profit (memperhitungkan discount_amount)
            foreach ($orders as $order) {
                $orderTotal = (float) ($order->total_amount ?? 0);
                $orderDiscount = (float) ($order->discount_amount ?? 0);

                $totalPendapatan += $orderTotal;
                $totalDiskon += $orderDiscount;

                $orderGrossProfit = 0;

                foreach ($order->items as $item) {
                    $modal = $item->product->modal ?? $item->product->harga_beli ?? ($item->price * 0.8);
                    $orderGrossProfit += ($item->price - $modal) * $item->quantity;

                    $prodName = $item->product ? substr($item->product->name, 0, 15) : 'Produk';
                    if (!isset($productSales[$prodName])) {
                        $productSales[$prodName] = 0;
                    }
                    $productSales[$prodName] += $item->quantity;
                }

                // Profit bersih transaksi = profit kotor seluruh item dikurangi diskon transaksi
                $totalProfit += ($orderGrossProfit - $orderDiscount);
            }

            $totalTransaksi = $orders->count();
            $rataRata = $totalTransaksi > 0 ? $totalPendapatan / $totalTransaksi : 0;

            // 2. Siapkan Data Line Chart (Grafik Garis Pendapatan)
            $labels = [];
            $data = [];

            if ($filter === 'Hari Ini') {
                $labels = ['08:00', '12:00', '16:00', '20:00', '23:59'];
                $data = [0, 0, 0, 0, 0];
                foreach ($orders as $o) {
                    $hour = \Carbon\Carbon::parse($o->created_at)->timezone('Asia/Jakarta')->hour;
                    if ($hour < 12) {
                        $data[0] += $o->total_amount;
                    } elseif ($hour < 16) {
                        $data[1] += $o->total_amount;
                    } elseif ($hour < 20) {
                        $data[2] += $o->total_amount;
                    } elseif ($hour < 24) {
                        $data[3] += $o->total_amount;
                    } else {
                        $data[4] += $o->total_amount;
                    }
                }
            } elseif ($filter === 'Bulan Ini') {
                $labels = ['Mg 1', 'Mg 2', 'Mg 3', 'Mg 4'];
                $data = [0, 0, 0, 0];
                foreach ($orders as $o) {
                    $day = \Carbon\Carbon::parse($o->created_at)->timezone('Asia/Jakarta')->day;
                    if ($day <= 7) {
                        $data[0] += $o->total_amount;
                    } elseif ($day <= 14) {
                        $data[1] += $o->total_amount;
                    } elseif ($day <= 21) {
                        $data[2] += $o->total_amount;
                    } else {
                        $data[3] += $o->total_amount;
                    }
                }
            } else {
                $labels = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'];
                $data = [0, 0, 0, 0, 0, 0, 0];
                foreach ($orders as $o) {
                    $dayIdx = \Carbon\Carbon::parse($o->created_at)->timezone('Asia/Jakarta')->dayOfWeekIso - 1;
                    $data[$dayIdx] += $o->total_amount;
                }
            }

            if (empty($data) || max($data) == 0) {
                $data = array_fill(0, count($labels), 0);
            }

            // 3. Siapkan Data Pie Chart (Produk Terlaris)
            arsort($productSales);
            $topProducts = array_slice($productSales, 0, 4, true);
            $pieData = [];
            $colors = ["#2563EB", "#10B981", "#F59E0B", "#EF4444", "#8B5CF6"];
            $i = 0;

            foreach ($topProducts as $name => $qty) {
                $pieData[] = [
                    "name" => $name,
                    "population" => $qty,
                    "color" => $colors[$i % count($colors)],
                    "legendFontColor" => "#374151",
                    "legendFontSize" => 11,
                ];
                $i++;
            }

            if (empty($pieData)) {
                $pieData[] = [
                    "name" => "Belum ada",
                    "population" => 1,
                    "color" => "#E5E7EB",
                    "legendFontColor" => "#9CA3AF",
                    "legendFontSize" => 11,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'totalPendapatan' => $totalPendapatan,
                    'totalDiskon'     => $totalDiskon,
                    'totalProfit'     => $totalProfit,
                    'totalTransaksi'  => $totalTransaksi,
                    'rataRata'        => $rataRata,
                    'grafik'          => [
                        'labels'   => $labels,
                        'datasets' => [['data' => $data]],
                    ],
                    'pieData'         => $pieData,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function getKaryawanShifts(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

            $storeId = $user->id_pengguna ?? $user->id;
            $now = \Carbon\Carbon::now('Asia/Jakarta')->toDateString();

            // 1. Ambil data karyawan yang terikat dengan toko ini
            $karyawans = User::where('parent_id', $storeId)->get();
            $data = [];

            foreach ($karyawans as $k) {
                // Hitung Penjualan Tunai Karyawan berdasarkan nama di shipping_address
                $penjualanTunai = Order::where('user_id', $storeId)
                    ->where('shipping_address', $k->nama_lengkap)
                    ->where(function($q) {
                        $q->where('payment_method', 'like', '%tunai%')
                          ->orWhere('payment_method', 'like', '%cash%');
                    })
                    ->where('status', 'paid')
                    ->whereDate('created_at', $now)
                    ->sum('total_amount');

                $data[] = [
                    'id' => $k->id_pengguna ?? $k->id,
                    'nama_lengkap' => $k->nama_lengkap,
                    'total_cash' => $penjualanTunai
                ];
            }

            // 2. Tambahkan juga diri sendiri (Pemilik) jika ada transaksi kasir atas nama sendiri
            $penjualanOwner = Order::where('user_id', $storeId)
                    ->where('shipping_address', $user->nama_lengkap)
                    ->where(function($q) {
                        $q->where('payment_method', 'like', '%tunai%')
                          ->orWhere('payment_method', 'like', '%cash%');
                    })
                    ->where('status', 'paid')
                    ->whereDate('created_at', $now)
                    ->sum('total_amount');

            // Selalu munculkan owner di urutan pertama
            array_unshift($data, [
                'id' => $storeId,
                'nama_lengkap' => $user->nama_lengkap . ' (Anda)',
                'total_cash' => $penjualanOwner
            ]);

            return response()->json(['success' => true, 'data' => $data]);

        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

 public function getShiftStatus(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $userId = $user->id_pengguna ?? $user->id;
            $operatorName = $user->nama_lengkap;

            // Cek apakah ada Shift Aktif di tabel
            $activeShift = \App\Models\ShiftKas::where('user_id', $userId)->where('status', 'open')->first();

            // 🔥 PERBAIKAN 1: Jika SHIFT TUTUP, kembalikan semua saldo jadi 0
            if (!$activeShift) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'is_open' => false,
                        'modal_awal' => 0,
                        'penjualan_tunai' => 0,
                        'kas_masuk' => 0,
                        'kas_keluar' => 0,
                        'riwayat' => []
                    ]
                ]);
            }

            // 🔥 PERBAIKAN 2: Jika BUKA, hitung HANYA sejak shift dibuka (bukan dari jam 00:00)
            $penjualanTunai = \App\Models\Order::where(function($q) use ($storeId, $operatorName, $userId) {
                    $q->where(function($q2) use ($storeId, $operatorName) {
                        $q2->where('user_id', $storeId)
                           ->where('shipping_address', $operatorName);
                    })
                    ->orWhere('user_id', $userId);
                })
                ->where(function($q) {
                    $q->where('payment_method', 'like', '%CASH%')
                      ->orWhere('payment_method', 'like', '%cash%')
                      ->orWhere('payment_method', 'like', '%tunai%');
                })
                ->where('status', 'paid')
                ->where('created_at', '>=', $activeShift->created_at) // <--- Kunci Perbaikan
                ->sum('total_amount');

            $kasMasuk = \App\Models\ShiftFlow::where('shift_id', $activeShift->id)->where('type', 'masuk')->sum('nominal');
            $kasKeluar = \App\Models\ShiftFlow::where('shift_id', $activeShift->id)->where('type', 'keluar')->sum('nominal');

            $riwayat = \App\Models\ShiftFlow::where('shift_id', $activeShift->id)
                ->orderBy('created_at', 'desc')
                ->get()
                ->map(function($r) {
                    return [
                        'id' => $r->id,
                        'type' => $r->type,
                        'nominal' => $r->nominal,
                        'ket' => $r->keterangan,
                        'time' => $r->created_at->format('H:i'),
                        'foto' => $r->foto ? asset('storage/' . $r->foto) : null,
                        'latitude' => $r->latitude,
                        'longitude' => $r->longitude,
                        'waktu_capture' => $r->waktu_capture,
                    ];
                });

            // Sisipkan Modal Awal ke Riwayat agar tampil di UI aplikasi
            $riwayat->prepend([
                'id' => 'modal_awal_flow',
                'type' => 'masuk',
                'nominal' => $activeShift->modal_awal,
                'ket' => 'Modal Awal Laci',
                'time' => $activeShift->created_at->format('H:i')
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'is_open' => true,
                    'modal_awal' => $activeShift->modal_awal,
                    'penjualan_tunai' => (int) $penjualanTunai,
                    'kas_masuk' => $kasMasuk,
                    'kas_keluar' => $kasKeluar,
                    'riwayat' => $riwayat
                ]
            ]);

        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

   public function openShift(Request $request)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
        $userId = $user->id_pengguna ?? $user->id;

        // Tutup paksa shift lama yang menggantung (jika ada) agar bersih
        ShiftKas::where('user_id', $userId)->where('status', 'open')->update(['status' => 'closed']);

        $shift = ShiftKas::create([
            'store_id' => $storeId,
            'user_id' => $userId,
            'status' => 'open',
            'modal_awal' => $request->modal_awal ?? 0
        ]);

        return response()->json(['success' => true, 'message' => 'Shift berhasil dibuka']);
    }

   public function cashFlowShift(Request $request)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $request->validate([
            'type' => 'required|in:masuk,keluar',
            'nominal' => 'required|numeric',
            'keterangan' => 'required|string',
            // Wajib foto jika tipe = keluar
            'foto' => 'required_if:type,keluar|image|mimes:jpeg,png,jpg|max:3072'
        ], [
            'foto.required_if' => 'Foto nota / bukti pengeluaran wajib dilampirkan!'
        ]);

        $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
        $userId = $user->id_pengguna ?? $user->id;

        $activeShift = ShiftKas::where('user_id', $userId)->where('status', 'open')->first();
        if (!$activeShift) {
            $activeShift = ShiftKas::create([
                'store_id' => $storeId,
                'user_id' => $userId,
                'status' => 'open',
                'modal_awal' => 0
            ]);
        }

        // Proses Upload Foto
        $fotoPath = null;
        if ($request->hasFile('foto')) {
            $fotoPath = $request->file('foto')->store('bukti_kas', 'public');
        }

        ShiftFlow::create([
            'shift_id' => $activeShift->id,
            'type' => $request->type,
            'nominal' => $request->nominal,
            'keterangan' => $request->keterangan,
            'foto' => $fotoPath,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'waktu_capture' => $request->waktu_capture,
        ]);

        return response()->json(['success' => true, 'message' => 'Data kas berhasil dicatat.']);
    }

    public function closeShift(Request $request)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        $userId = $user->id_pengguna ?? $user->id;

        $activeShift = ShiftKas::where('user_id', $userId)->where('status', 'open')->first();

        if ($activeShift) {
            $activeShift->update([
                'status' => 'closed',
                'uang_fisik' => $request->uang_fisik ?? 0
            ]);
        }

        return response()->json(['success' => true, 'message' => 'Shift berhasil ditutup']);
    }

    // ==============================================
    // CRUD KATEGORI PRODUK POS
    // ==============================================
    public function getCategories(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $categories = \App\Models\PosCategory::where('store_id', $storeId)
                ->orderBy('name', 'asc')
                ->get();

            return response()->json(['success' => true, 'data' => $categories]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function storeCategory(Request $request)
    {
        $request->validate([
            'name'        => 'required|string|max:150',
            'description' => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $category = \App\Models\PosCategory::create([
                'store_id'    => $storeId,
                'name'        => $request->name,
                'description' => $request->description,
            ]);

            return response()->json(['success' => true, 'message' => 'Kategori berhasil ditambahkan', 'data' => $category]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function updateCategory(Request $request, $id)
    {
        $request->validate([
            'name'        => 'required|string|max:150',
            'description' => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $category = \App\Models\PosCategory::where('store_id', $storeId)->find($id);
            if (!$category) return response()->json(['success' => false, 'message' => 'Kategori tidak ditemukan'], 404);

            $category->update([
                'name'        => $request->name,
                'description' => $request->description,
            ]);

            return response()->json(['success' => true, 'message' => 'Kategori berhasil diperbarui', 'data' => $category]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function destroyCategory($id)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $category = \App\Models\PosCategory::where('store_id', $storeId)->find($id);
            if (!$category) return response()->json(['success' => false, 'message' => 'Kategori tidak ditemukan'], 404);

            $category->delete();
            return response()->json(['success' => true, 'message' => 'Kategori berhasil dihapus']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    // ==============================================
    // CRUD PROMO & DISKON POS
    // ==============================================
    public function getPromos(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $promos = \App\Models\PosPromo::where('store_id', $storeId)
                ->orderBy('id', 'desc')
                ->get();

            return response()->json(['success' => true, 'data' => $promos]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function storePromo(Request $request)
    {
        $request->validate([
            'name'         => 'required|string|max:150',
            'code'         => 'nullable|string|max:50',
            'type'         => 'required|in:percentage,fixed',
            'value'        => 'required|numeric|min:1',
            'min_purchase' => 'nullable|numeric|min:0',
            'is_active'    => 'nullable',
            'description'  => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $promo = \App\Models\PosPromo::create([
                'store_id'     => $storeId,
                'name'         => $request->name,
                'code'         => $request->code,
                'type'         => $request->type,
                'value'        => $request->value,
                'min_purchase' => $request->min_purchase ?? 0,
                'is_active'    => $request->is_active ?? 1,
                'description'  => $request->description,
            ]);

            return response()->json(['success' => true, 'message' => 'Promo berhasil dibuat', 'data' => $promo]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function updatePromo(Request $request, $id)
    {
        $request->validate([
            'name'         => 'required|string|max:150',
            'code'         => 'nullable|string|max:50',
            'type'         => 'required|in:percentage,fixed',
            'value'        => 'required|numeric|min:1',
            'min_purchase' => 'nullable|numeric|min:0',
            'is_active'    => 'nullable',
            'description'  => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $promo = \App\Models\PosPromo::where('store_id', $storeId)->find($id);
            if (!$promo) return response()->json(['success' => false, 'message' => 'Promo tidak ditemukan'], 404);

            $promo->update([
                'name'         => $request->name,
                'code'         => $request->code,
                'type'         => $request->type,
                'value'        => $request->value,
                'min_purchase' => $request->min_purchase ?? 0,
                'is_active'    => $request->is_active ?? 1,
                'description'  => $request->description,
            ]);

            return response()->json(['success' => true, 'message' => 'Promo berhasil diperbarui', 'data' => $promo]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function destroyPromo($id)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $promo = \App\Models\PosPromo::where('store_id', $storeId)->find($id);
            if (!$promo) return response()->json(['success' => false, 'message' => 'Promo tidak ditemukan'], 404);

            $promo->delete();
            return response()->json(['success' => true, 'message' => 'Promo berhasil dihapus']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    // ==============================================
    // CRUD PELANGGAN POS
    // ==============================================
    public function getCustomers(Request $request)
    {
        try {
            $user = Auth::user() ?? auth('sanctum')->user();
            if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $customers = \App\Models\PosCustomer::where('store_id', $storeId)
                ->orderBy('name', 'asc')
                ->get();

            return response()->json(['success' => true, 'data' => $customers]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function storeCustomer(Request $request)
    {
        $request->validate([
            'name'    => 'required|string|max:150',
            'phone'   => 'nullable|string|max:30',
            'email'   => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'notes'   => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;

            $customer = \App\Models\PosCustomer::create([
                'store_id' => $storeId,
                'name'     => $request->name,
                'phone'    => $request->phone,
                'email'    => $request->email,
                'address'  => $request->address,
                'notes'    => $request->notes,
            ]);

            return response()->json(['success' => true, 'message' => 'Pelanggan berhasil ditambahkan', 'data' => $customer]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function updateCustomer(Request $request, $id)
    {
        $request->validate([
            'name'    => 'required|string|max:150',
            'phone'   => 'nullable|string|max:30',
            'email'   => 'nullable|email|max:150',
            'address' => 'nullable|string',
            'notes'   => 'nullable|string'
        ]);

        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $customer = \App\Models\PosCustomer::where('store_id', $storeId)->find($id);
            if (!$customer) return response()->json(['success' => false, 'message' => 'Pelanggan tidak ditemukan'], 404);

            $customer->update([
                'name'    => $request->name,
                'phone'   => $request->phone,
                'email'   => $request->email,
                'address' => $request->address,
                'notes'   => $request->notes,
            ]);

            return response()->json(['success' => true, 'message' => 'Data pelanggan berhasil diperbarui', 'data' => $customer]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function destroyCustomer($id)
    {
        $user = Auth::user() ?? auth('sanctum')->user();
        if (!$user) return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);

        try {
            $storeId = $user->parent_id ?? $user->id_pengguna ?? $user->id;
            $customer = \App\Models\PosCustomer::where('store_id', $storeId)->find($id);
            if (!$customer) return response()->json(['success' => false, 'message' => 'Pelanggan tidak ditemukan'], 404);

            $customer->delete();
            return response()->json(['success' => true, 'message' => 'Pelanggan berhasil dihapus']);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal: ' . $e->getMessage()], 500);
        }
    }

    public function downloadInvoicePdf($invoice)
{
    $order = \App\Models\PosOrder::with(['items.product', 'user'])
        ->where('invoice_number', $invoice)
        ->firstOrFail();

    $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.pos_invoice', compact('order'))
        ->setPaper([0, 0, 226.77, 600], 'portrait'); // Ukuran kertas thermal 80mm

    return $pdf->download("Invoice-{$order->invoice_number}.pdf");
}

}
