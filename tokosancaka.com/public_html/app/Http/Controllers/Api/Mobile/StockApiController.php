<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;

class StockApiController extends Controller
{
    private function actor(): mixed
    {
        return Auth::user() ?? auth('sanctum')->user();
    }

    private function storeId(object $user): int
    {
        return (int) ($user->parent_id ?? $user->id_pengguna ?? $user->id);
    }

    private function dateOnly(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return Carbon::parse((string) $value)->format('Y-m-d');
    }

    private function productPayload(Product $product): Product
    {
        $imagePath = $product->image_url ?? $product->image ?? $product->foto ?? null;
        $product->full_image_url = ($imagePath && strpos($imagePath, 'http') !== 0)
            ? asset('storage/' . ltrim($imagePath, '/'))
            : $imagePath;

        return $product;
    }

    private function movementPayload(StockMovement $movement): StockMovement
    {
        return $movement->load('product:id,name,sku,supplier,unit,stock,modal,price');
    }

    private function recordMovement(
        Product $product,
        string $type,
        int $quantity,
        int $before,
        int $after,
        ?float $unitCost,
        ?string $supplier,
        ?string $orderDate,
        ?string $note,
        ?int $createdBy,
        ?string $clientId = null,
        ?string $reference = null,
    ): StockMovement {
        return StockMovement::create([
            'product_id' => $product->id,
            'store_id' => $product->store_id,
            'type' => $type,
            'quantity' => $quantity,
            'stock_before' => $before,
            'stock_after' => $after,
            'unit_cost' => $unitCost,
            'supplier' => $supplier,
            'order_date' => $orderDate,
            'reference' => $reference,
            'note' => $note,
            'created_by' => $createdBy,
            'client_id' => $clientId,
        ]);
    }

    public function index(Request $request)
    {
        try {
            $user = $this->actor();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            $storeId = $this->storeId($user);
            $query = Product::where('store_id', $storeId);

            if ($request->filled('search')) {
                $keyword = trim((string) $request->search);
                $query->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', '%' . $keyword . '%')
                      ->orWhere('sku', 'like', '%' . $keyword . '%')
                      ->orWhere('supplier', 'like', '%' . $keyword . '%');
                });
            }

            if ($request->filled('status')) {
                $status = (string) $request->input('status');
                if ($status === 'low') {
                    $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'stock_min');
                } elseif ($status === 'out') {
                    $query->where('stock', 0);
                } elseif ($status === 'inactive') {
                    $query->where('status', '!=', 'active');
                }
            }

            $products = $query->latest()->get()->map(fn (Product $product) => $this->productPayload($product));

            return response()->json(['success' => true, 'data' => $products]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal memuat stok: ' . $e->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'modal' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'sku' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:255',
            'unit' => 'nullable|string|max:50',
            'supplier' => 'nullable|string|max:255',
            'last_order_date' => 'nullable|date',
            'stock_min' => 'nullable|integer|min:0',
            'image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
            'client_id' => 'nullable|string|max:64',
        ]);

        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);
        $clientId = (string) ($request->input('client_id') ?: Str::uuid());

        try {
            return DB::transaction(function () use ($request, $validated, $user, $storeId, $clientId) {
                $existing = Product::where('store_id', $storeId)->where('client_id', $clientId)->first();
                if ($existing) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Produk sudah terdaftar (idempoten)',
                        'data' => $this->productPayload($existing),
                    ]);
                }

                $imagePath = null;
                if ($request->hasFile('image')) {
                    $imagePath = $request->file('image')->store('products', 'public');
                }

                $lastOrderDate = $this->dateOnly($validated['last_order_date'] ?? null);

                $product = Product::create([
                    'store_id' => $storeId,
                    'seller_name' => $user->nama_lengkap ?? null,
                    'name' => $validated['name'],
                    'slug' => Str::slug($validated['name']) . '-' . Str::lower(Str::random(6)),
                    'sku' => $validated['sku'] ?? null,
                    'category' => $validated['category'] ?? null,
                    'price' => $validated['price'],
                    'modal' => $validated['modal'],
                    'stock' => $validated['stock'],
                    'stock_min' => $validated['stock_min'] ?? 0,
                    'unit' => $validated['unit'] ?? 'Pcs',
                    'supplier' => $validated['supplier'] ?? null,
                    'last_order_date' => $lastOrderDate,
                    'image_url' => $imagePath,
                    'status' => 'active',
                    'client_id' => $clientId,
                ]);

                if ($product->stock > 0) {
                    $this->recordMovement(
                        $product,
                        'IN',
                        (int) $product->stock,
                        0,
                        (int) $product->stock,
                        (float) $product->modal,
                        $product->supplier,
                        $lastOrderDate,
                        'Stok awal produk',
                        $user->id ?? null,
                        null,
                        'Stok awal',
                    );
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Produk berhasil ditambahkan',
                    'data' => $this->productPayload($product),
                ], 201);
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal menambahkan produk: ' . $e->getMessage()], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'modal' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'sku' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:255',
            'unit' => 'nullable|string|max:50',
            'supplier' => 'nullable|string|max:255',
            'last_order_date' => 'nullable|date',
            'stock_min' => 'nullable|integer|min:0',
            'image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);

        try {
            return DB::transaction(function () use ($request, $validated, $id, $storeId, $user) {
                $product = Product::where('id', $id)->where('store_id', $storeId)->first();
                if (!$product) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
                }

                $oldStock = (int) $product->stock;
                $newStock = (int) $validated['stock'];
                $lastOrderDate = $this->dateOnly($validated['last_order_date'] ?? null);
                $imagePath = $product->image_url;
                if ($request->hasFile('image')) {
                    $imagePath = $request->file('image')->store('products', 'public');
                }

                $product->update([
                    'name' => $validated['name'],
                    'sku' => $validated['sku'] ?? null,
                    'category' => $validated['category'] ?? null,
                    'price' => $validated['price'],
                    'modal' => $validated['modal'],
                    'stock' => $newStock,
                    'stock_min' => $validated['stock_min'] ?? 0,
                    'unit' => $validated['unit'] ?? 'Pcs',
                    'supplier' => $validated['supplier'] ?? null,
                    'last_order_date' => $lastOrderDate,
                    'image_url' => $imagePath,
                ]);

                if ($newStock !== $oldStock) {
                    $type = $newStock > $oldStock ? 'IN' : 'OUT';
                    $this->recordMovement(
                        $product,
                        $type,
                        abs($newStock - $oldStock),
                        $oldStock,
                        $newStock,
                        (float) $validated['modal'],
                        $validated['supplier'] ?? $product->supplier,
                        $lastOrderDate ?? $this->dateOnly($product->last_order_date),
                        'Penyesuaian stok melalui edit produk',
                        $user->id ?? null,
                        null,
                        'Edit produk',
                    );
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Produk berhasil diperbarui',
                    'data' => $this->productPayload($product),
                ]);
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal memperbarui produk: ' . $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);

        try {
            return DB::transaction(function () use ($id, $storeId) {
                $product = Product::where('id', $id)->where('store_id', $storeId)->first();
                if (!$product) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
                }

                StockMovement::where('product_id', $product->id)->delete();
                $product->delete();

                return response()->json(['success' => true, 'message' => 'Produk berhasil dihapus']);
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal menghapus produk: ' . $e->getMessage()], 500);
        }
    }

    public function bulkDestroy(Request $request)
    {
        $request->validate(['ids' => 'required|array', 'ids.*' => 'integer']);

        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);

        try {
            return DB::transaction(function () use ($request, $storeId) {
                $products = Product::where('store_id', $storeId)->whereIn('id', $request->ids)->get();
                if ($products->isEmpty()) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
                }

                StockMovement::whereIn('product_id', $products->pluck('id'))->delete();
                Product::whereIn('id', $products->pluck('id'))->delete();

                return response()->json([
                    'success' => true,
                    'message' => count($products) . ' produk berhasil dihapus',
                ]);
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal menghapus produk: ' . $e->getMessage()], 500);
        }
    }

    public function movements(Request $request)
    {
        $request->validate([
            'product_id' => 'nullable|integer',
            'type' => 'nullable|in:IN,OUT,ADJUST',
            'search' => 'nullable|string|max:100',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
        ]);

        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);

        try {
            $query = StockMovement::where('store_id', $storeId);

            if ($request->filled('product_id')) {
                $product = Product::where('id', (int) $request->input('product_id'))
                    ->where('store_id', $storeId)
                    ->first();
                if (!$product) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
                }
                $query->where('product_id', $product->id);
            }

            if ($request->filled('type')) {
                $query->where('type', $request->input('type'));
            }

            if ($request->filled('search')) {
                $keyword = trim((string) $request->input('search'));
                $query->whereHas('product', function ($q) use ($keyword) {
                    $q->where('name', 'like', '%' . $keyword . '%')
                      ->orWhere('sku', 'like', '%' . $keyword . '%')
                      ->orWhere('supplier', 'like', '%' . $keyword . '%');
                });
            }

            if ($request->filled('date_from')) {
                $query->where('order_date', '>=', $request->input('date_from'));
            }
            if ($request->filled('date_to')) {
                $query->where('order_date', '<=', $request->input('date_to'));
            }

            $data = $query->with('product:id,name,sku,supplier,unit,stock,modal,price')
                ->latest('created_at')
                ->limit(300)
                ->get();

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal memuat riwayat stok: ' . $e->getMessage()], 500);
        }
    }

    public function storeMovement(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer',
            'type' => 'required|in:IN,OUT,ADJUST',
            'quantity' => 'required|integer',
            'unit_cost' => 'nullable|numeric|min:0',
            'supplier' => 'nullable|string|max:255',
            'order_date' => 'nullable|date',
            'note' => 'nullable|string|max:1000',
            'reference' => 'nullable|string|max:100',
            'client_id' => 'nullable|string|max:64',
        ]);

        $user = $this->actor();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
        }

        $storeId = $this->storeId($user);
        $clientId = (string) ($request->input('client_id') ?: Str::uuid());
        $type = (string) $validated['type'];
        $qty = (int) $validated['quantity'];

        if ($type !== 'ADJUST' && $qty <= 0) {
            return response()->json(['success' => false, 'message' => 'Jumlah stok harus lebih dari 0'], 422);
        }
        if ($type === 'ADJUST' && $qty < 0) {
            return response()->json(['success' => false, 'message' => 'Stok akhir tidak valid'], 422);
        }

        try {
            return DB::transaction(function () use ($validated, $type, $qty, $storeId, $user, $clientId) {
                $existing = StockMovement::where('store_id', $storeId)
                    ->where('client_id', $clientId)
                    ->first();
                if ($existing) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Pergerakan stok sudah tercatat (idempoten)',
                        'data' => $this->movementPayload($existing),
                    ]);
                }

                $product = Product::where('id', (int) $validated['product_id'])
                    ->where('store_id', $storeId)
                    ->lockForUpdate()
                    ->first();

                if (!$product) {
                    return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan'], 404);
                }

                $before = (int) $product->stock;
                $supplier = $validated['supplier'] ?? $product->supplier;
                $orderDate = $this->dateOnly($validated['order_date'] ?? null);
                $unitCost = isset($validated['unit_cost']) && $validated['unit_cost'] !== null
                    ? (float) $validated['unit_cost']
                    : ($product->modal !== null ? (float) $product->modal : null);
                $note = $validated['note'] ?? null;
                $reference = $validated['reference'] ?? null;

                if ($type === 'IN') {
                    $after = $before + $qty;
                    $delta = $qty;
                } elseif ($type === 'OUT') {
                    if ($qty > $before) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Stok tidak mencukupi. Stok saat ini: ' . $before,
                        ], 422);
                    }
                    $after = $before - $qty;
                    $delta = -$qty;
                } else {
                    $after = $qty;
                    $delta = $after - $before;
                    if ($delta === 0) {
                        return response()->json([
                            'success' => true,
                            'message' => 'Stok tidak berubah',
                            'data' => null,
                        ]);
                    }
                }

                $movement = $this->recordMovement(
                    $product,
                    $type,
                    $type === 'ADJUST' ? $delta : $qty,
                    $before,
                    $after,
                    $unitCost,
                    $supplier,
                    $orderDate,
                    $note,
                    $user->id ?? null,
                    $clientId,
                    $reference,
                );

                $product->update(['stock' => $after]);

                if ($type === 'IN') {
                    $product->update([
                        'supplier' => $supplier,
                        'last_order_date' => $orderDate ?? $product->last_order_date,
                    ]);
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Pergerakan stok berhasil dicatat',
                    'data' => $this->movementPayload($movement->load('product')),
                ]);
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Gagal mencatat pergerakan stok: ' . $e->getMessage()], 500);
        }
    }
}