<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'supplier')) {
                $table->string('supplier', 255)->nullable()->after('modal');
            }
            if (!Schema::hasColumn('products', 'last_order_date')) {
                $table->date('last_order_date')->nullable()->after('supplier');
            }
            if (!Schema::hasColumn('products', 'stock_min')) {
                $table->unsignedInteger('stock_min')->default(0)->after('stock');
            }
            if (!Schema::hasColumn('products', 'unit')) {
                $table->string('unit', 50)->default('Pcs')->after('stock_min');
            }
            if (!Schema::hasColumn('products', 'client_id')) {
                $table->string('client_id', 64)->nullable()->unique()->after('stock_min');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'client_id')) {
                $table->dropColumn('client_id');
            }
            if (Schema::hasColumn('products', 'unit')) {
                $table->dropColumn('unit');
            }
            if (Schema::hasColumn('products', 'stock_min')) {
                $table->dropColumn('stock_min');
            }
            if (Schema::hasColumn('products', 'last_order_date')) {
                $table->dropColumn('last_order_date');
            }
            if (Schema::hasColumn('products', 'supplier')) {
                $table->dropColumn('supplier');
            }
        });
    }
};