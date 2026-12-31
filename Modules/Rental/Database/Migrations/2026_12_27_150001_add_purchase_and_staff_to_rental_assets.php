<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->decimal('purchase_price', 14, 2)->nullable()->after('installed_on');
            $table->foreignId('purchase_order_id')->nullable()->after('purchase_price')->constrained('core_purchase_orders')->nullOnDelete();
            $table->foreignId('staff_id')->nullable()->after('vendor_id')->constrained('core_staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rental_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_order_id');
            $table->dropConstrainedForeignId('staff_id');
            $table->dropColumn('purchase_price');
        });
    }
};
