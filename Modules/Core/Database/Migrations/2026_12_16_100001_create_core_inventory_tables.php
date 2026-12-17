<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A place that holds stock: one per building, plus optional head-office stores.
        Schema::create('core_stores', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();   // null = head office
            $table->foreignId('keeper_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('building_id');
        });

        // Catalogue of things we stock (cleaning liquid, bulbs, pipes, cement ...). Shared by both modules.
        Schema::create('core_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->nullable()->unique();
            $table->string('name', 150);
            $table->string('category', 60)->nullable();
            $table->string('unit', 20)->default('pcs');
            $table->decimal('min_stock', 14, 3)->default(0);     // alert level, applied per store
            $table->decimal('unit_cost', 14, 4)->default(0);     // last purchase price / estimate
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('name');
            $table->index('category');
        });

        // Current quantity and weighted-average cost per store and item.
        Schema::create('core_stock_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('core_stores')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('core_items')->cascadeOnDelete();
            $table->decimal('qty', 14, 3)->default(0);
            $table->decimal('avg_cost', 14, 4)->default(0);
            $table->timestamps();

            $table->unique(['store_id', 'item_id']);
        });

        // One document per receipt / issue / transfer / adjustment, with its lines.
        Schema::create('core_stock_docs', function (Blueprint $table) {
            $table->id();
            $table->string('doc_no', 30)->unique();
            $table->string('type', 15);                          // receipt | issue | transfer | adjustment
            $table->date('date');
            $table->foreignId('store_id')->constrained('core_stores');
            $table->foreignId('to_store_id')->nullable()->constrained('core_stores');
            $table->foreignId('vendor_id')->nullable()->constrained('core_vendors')->nullOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings')->nullOnDelete();   // where an issue was used
            $table->string('reference', 100)->nullable();        // challan / memo number
            $table->string('purpose', 255)->nullable();          // why issued / adjusted
            $table->text('notes')->nullable();
            $table->decimal('total_value', 14, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['type', 'date']);
            $table->index('store_id');
        });

        Schema::create('core_stock_doc_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doc_id')->constrained('core_stock_docs')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('core_items');
            $table->decimal('qty', 14, 3);                       // adjustments: negative = stock removed
            $table->decimal('unit_cost', 14, 4)->default(0);
        });

        // The ledger: every change of a balance, never edited afterwards.
        Schema::create('core_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('core_stores');
            $table->foreignId('item_id')->constrained('core_items');
            $table->foreignId('doc_id')->constrained('core_stock_docs')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('qty', 14, 3);                       // + in, - out
            $table->decimal('unit_cost', 14, 4)->default(0);
            $table->decimal('balance_after', 14, 3);
            $table->timestamp('created_at')->nullable();

            $table->index(['item_id', 'store_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_stock_movements');
        Schema::dropIfExists('core_stock_doc_lines');
        Schema::dropIfExists('core_stock_docs');
        Schema::dropIfExists('core_stock_balances');
        Schema::dropIfExists('core_items');
        Schema::dropIfExists('core_stores');
    }
};
