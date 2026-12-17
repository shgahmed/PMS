<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core_petty_cash_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->nullable()->constrained('core_buildings');   // null = head office
            $table->foreignId('holder_id')->constrained('users');
            $table->decimal('float_amount', 12, 2)->default(0);                           // the agreed imprest float
            $table->decimal('balance', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['building_id', 'is_active']);
            $table->index('holder_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('core_petty_cash_accounts');
    }
};
