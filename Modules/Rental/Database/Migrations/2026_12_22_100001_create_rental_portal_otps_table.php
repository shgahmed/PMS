<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per login code sent to a tenant. Only a hash of the code is kept.
        Schema::create('rental_portal_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('rental_tenants')->cascadeOnDelete();
            $table->string('phone', 20);                       // normalised, e.g. 8801712345678
            $table->string('code_hash', 64);
            $table->timestamp('expires_at');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['phone', 'created_at']);
        });

        Schema::table('rental_tenants', function (Blueprint $table) {
            $table->timestamp('portal_last_login_at')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('rental_tenants', fn (Blueprint $table) => $table->dropColumn('portal_last_login_at'));
        Schema::dropIfExists('rental_portal_otps');
    }
};
