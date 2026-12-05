<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PosStockController extends Controller
{
    private function resolveStoreId(Request $request): int
    {
        $user = $request->user();
        if (!$user) {
            return 0;
        }
        return (int) ($user->parent_id ?: ($user->id_pengguna ?? $user->id));
    }

    private function resolveUserId(Request $request): ?int
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }
        return (int) ($user->id_pengguna ?? $user->id);
    }

    public function index(Request $request)
    {
        $storeId = $this->resolveStoreId($request);

        $products = Product::where('store_id', $storeId)
            ->orderBy('name')
            ->get();

        $movements = DB::table('pos_stock_movements')
            ->where('store_id', $storeId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json([
            'success' => true,
            'products' => $products,
            'movements' => $movements,
        ]);
    }

    public function products(Request $request)
    {
        $storeId = $this->resolveStoreId($request);
        $query = Product::where('store_id', $storeId);

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        $products = $query->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $products,
        ]);
    }

    public function storeProduct(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'modal' => 'nullable|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'sku' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'unit' => 'nullable|string|max:30',
            'supplier' => 'nullable|string|max:255',
            'last_order_date' => 'nullable|date',
            'stock_min' => 'nullable|integer|min:0',
        ]);

        $storeId = $this->resolveStoreId($request);
        $userId = $this->resolveUserId($request);

        return DB::transaction(function () use ($validated, $storeId, $userId) {
            $data = [
                'store_id' => $storeId,
                'name' => $validated['name'],
                'price' => $validated['price'],
                'stock' => $validated['stock'],
                'sku' => $validated['sku'] ?? null,
            ];

            if (Schema::hasColumn('products', 'slug')) {
                $data['slug'] = Str::slug($validated['name']) . '-' . Str::lower(Str::random(10));
            }
            if (Schema::hasColumn('products', 'status')) {
                $data['status'] = 'active';
            }
            if (Schema::hasColumn('products', 'modal')) {
                $data['modal'] = $validated['modal'] ?? 0;
            }
            if (Schema::hasColumn('products', 'unit')) {
                $data['unit'] = $validated['unit'] ?? 'Pcs';
            }
            if (Schema::hasColumn('products', 'supplier')) {
                $data['supplier'] = $validated['supplier'] ?? null;
            }
            if (Schema::hasColumn('products', 'last_order_date')) {
                $data['last_order_date'] = $validated['last_order_date'] ?? null;
            }
            if (Schema::hasColumn('products', 'stock_min')) {
                $data['stock_min'] = $validated['stock_min'] ?? 0;
            }

            $product = Product::create($data);

            // Catat pergerakan stok awal otomatis jika stok > 0
            if ((int) $validated['stock'] > 0) {
                DB::table('pos_stock_movements')->insert([
                    'store_id' => $storeId,
                    'product_id' => $product->id,
                    'type' => 'IN',
                    'quantity' => (int) $validated['stock'],
                    'stock_before' => 0,
                    'stock_after' => (int) $validated['stock'],
                    'unit_cost' => $validated['modal'] ?? 0,
                    'supplier' => $validated['supplier'] ?? null,
                    'order_date' => $validated['last_order_date'] ?? now()->toDateString(),
                    'note' => 'Stok awal produk',
                    'created_by' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Produk berhasil ditambahkan.',
                'data' => $product->fresh(),
            ], 201);
        });
    }

    public function updateProduct(Request $request, $id)
    {
        $storeId = $this->resolveStoreId($request);
        $product = Product::where('store_id', $storeId)->findOrFail($id);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'price' => 'sometimes|required|numeric|min:0',
            'modal' => 'nullable|numeric|min:0',
            'stock' => 'sometimes|required|integer|min:0',
            'sku' => 'nullable|string|max:100',
            'unit' => 'nullable|string|max:30',
            'supplier' => 'nullable|string|max:255',
            'last_order_date' => 'nullable|date',
            'stock_min' => 'nullable|integer|min:0',
        ]);

        $updateData = [
            'name' => $validated['name'] ?? $product->name,
            'price' => $validated['price'] ?? $product->price,
            'stock' => $validated['stock'] ?? $product->stock,
            'sku' => array_key_exists('sku', $validated) ? $validated['sku'] : $product->sku,
        ];

        foreach (['modal', 'unit', 'supplier', 'last_order_date', 'stock_min'] as $col) {
            if (array_key_exists($col, $validated) && Schema::hasColumn('products', $col)) {
                $updateData[$col] = $validated[$col];
            }
        }

        $product->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil diperbarui.',
            'data' => $product->fresh(),
        ]);
    }

    public function destroyProduct(Request $request, $id)
    {
        $storeId = $this->resolveStoreId($request);
        $product = Product::where('store_id', $storeId)->findOrFail($id);

        DB::transaction(function () use ($product, $storeId) {
            DB::table('pos_stock_movements')
                ->where('store_id', $storeId)
                ->where('product_id', $product->id)
                ->delete();

            $product->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil dihapus.',
        ]);
    }

    public function movements(Request $request)
    {
        $storeId = $this->resolveStoreId($request);

        $movements = DB::table('pos_stock_movements')
            ->where('store_id', $storeId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(300)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $movements,
        ]);
    }

    public function storeMovement(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer',
            'type' => 'required|in:IN,OUT,ADJUST',
            'quantity' => 'required|integer|min:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'supplier' => 'nullable|string|max:255',
            'order_date' => 'nullable|date',
            'note' => 'nullable|string',
            'reference' => 'nullable|string|max:100',
            'client_id' => 'nullable|string|max:100',
        ]);

        // Idempotency check agar retry offline tidak menggandakan mutasi stok
        if (!empty($validated['client_id'])) {
            $existing = DB::table('pos_stock_movements')
                ->where('client_id', $validated['client_id'])
                ->first();

            if ($existing) {
                return response()->json([
                    'success' => true,
                    'message' => 'Pergerakan stok sudah tercatat.',
                    'data' => $existing,
                ]);
            }
        }

        $storeId = $this->resolveStoreId($request);
        $userId = $this->resolveUserId($request);

        return DB::transaction(function () use ($validated, $storeId, $userId) {
            $product = Product::where('store_id', $storeId)
                ->where('id', $validated['product_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $before = (int) $product->stock;
            $qty = (int) $validated['quantity'];
            $type = $validated['type'];

            if ($type === 'IN') {
                if ($qty <= 0) {
                    return response()->json(['success' => false, 'message' => 'Jumlah masuk harus > 0'], 422);
                }
                $after = $before + $qty;
            } elseif ($type === 'OUT') {
                if ($qty <= 0) {
                    return response()->json(['success' => false, 'message' => 'Jumlah keluar harus > 0'], 422);
                }
                $after = $before - $qty;
                if ($after < 0) {
                    return response()->json([
                        'success' => false,
                        'message' => "Stok tidak mencukupi (tersedia: {$before}).",
                    ], 422);
                }
            } else {
                // ADJUST: quantity adalah stok akhir
                $after = $qty;
            }

            $productUpdate = ['stock' => $after];
            if ($type === 'IN') {
                if (!empty($validated['unit_cost']) && Schema::hasColumn('products', 'modal')) {
                    $productUpdate['modal'] = $validated['unit_cost'];
                }
                if (!empty($validated['supplier']) && Schema::hasColumn('products', 'supplier')) {
                    $productUpdate['supplier'] = $validated['supplier'];
                }
                if (!empty($validated['order_date']) && Schema::hasColumn('products', 'last_order_date')) {
                    $productUpdate['last_order_date'] = $validated['order_date'];
                }
            }

            $product->update($productUpdate);

            $movementId = DB::table('pos_stock_movements')->insertGetId([
                'store_id' => $storeId,
                'product_id' => $product->id,
                'client_id' => $validated['client_id'] ?? null,
                'type' => $type,
                'quantity' => $qty,
                'stock_before' => $before,
                'stock_after' => $after,
                'unit_cost' => $validated['unit_cost'] ?? 0,
                'supplier' => $validated['supplier'] ?? null,
                'order_date' => $validated['order_date'] ?? now()->toDateString(),
                'note' => $validated['note'] ?? null,
                'reference' => $validated['reference'] ?? null,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $movement = DB::table('pos_stock_movements')->where('id', $movementId)->first();

            return response()->json([
                'success' => true,
                'message' => 'Pergerakan stok berhasil disimpan.',
                'data' => $movement,
            ], 201);
        });
    }
}
