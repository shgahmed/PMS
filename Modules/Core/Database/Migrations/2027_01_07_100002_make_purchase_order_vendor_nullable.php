<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Purchase requisitions do not require a vendor at create time. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->dropForeign(['vendor_id']);
        });

        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('vendor_id')->nullable()->change();
            $table->foreign('vendor_id')->references('id')->on('core_vendors')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->dropForeign(['vendor_id']);
        });

        Schema::table('core_purchase_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('vendor_id')->nullable(false)->change();
            $table->foreign('vendor_id')->references('id')->on('core_vendors');
        });
    }
};
